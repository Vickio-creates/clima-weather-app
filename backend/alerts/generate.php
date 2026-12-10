<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../helpers/response.php';
climaApplyNoStoreHeaders();
require_once __DIR__ . '/../helpers/user.php';
require_once __DIR__ . '/../helpers/auth_security.php';
require_once __DIR__ . '/../helpers/api_rate_limits.php';
require_once __DIR__ . '/../helpers/recommendation_weather.php';
require_once __DIR__ . '/../helpers/python_process.php';
require_once __DIR__ . '/../config/dbconnection.php';

if (!defined('CLIMA_API_LIBRARY_MODE')) {
    define('CLIMA_API_LIBRARY_MODE', true);
}
require_once __DIR__ . '/../../api.php';

const CLIMA_ALERT_REQUEST_MAX_BYTES = 4096;
const CLIMA_ALERT_PYTHON_INPUT_MAX_BYTES = 8192;
const CLIMA_ALERT_PYTHON_BINARY = '/usr/bin/python3';
const CLIMA_ALERT_PYTHON_TIMEOUT_SECONDS = 5;
const CLIMA_ALERT_OUTPUT_MAX_BYTES = 65536;

final class ClimaAlertRequestException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus)
    {
        parent::__construct($message);
    }
}

final class ClimaAlertPythonException extends RuntimeException
{
}

/** Use the shared origin check so trusted TLS-terminating proxies are handled consistently. */
function climaAlertHasValidRequestOrigin(array $server): bool
{
    return climaAuthHasValidRequestOrigin($server);
}

/** Validate a small location-only request and reuse the recommendation location contract. */
function climaAlertDecodeLocationRequest(string $raw): array
{
    if (strlen($raw) > CLIMA_ALERT_REQUEST_MAX_BYTES) {
        throw new ClimaAlertRequestException('The request body is too large.', 413);
    }

    try {
        return climaRecommendationDecodeRequest($raw);
    } catch (ClimaRecommendationRequestException $error) {
        throw new ClimaAlertRequestException($error->getMessage(), $error->httpStatus);
    }
}

/** Apply the endpoint boundary before reading profile data or accessing the weather pipeline. */
function climaAlertValidateRequestMetadata(array $server): void
{
    if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
        throw new ClimaAlertRequestException('Only POST requests are allowed.', 405);
    }
    if (!climaAlertHasValidRequestOrigin($server)) {
        throw new ClimaAlertRequestException('The request origin could not be verified.', 403);
    }

    $contentType = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        throw new ClimaAlertRequestException('Send the request as JSON.', 415);
    }

    $contentLength = $server['CONTENT_LENGTH'] ?? null;
    if ($contentLength !== null && $contentLength !== '') {
        if (!is_scalar($contentLength) || !ctype_digit((string) $contentLength)) {
            throw new ClimaAlertRequestException('The request size is invalid.', 400);
        }
        if ((int) $contentLength > CLIMA_ALERT_REQUEST_MAX_BYTES) {
            throw new ClimaAlertRequestException('The request body is too large.', 413);
        }
    }
}

/** The current API endpoint remains the only provider fetcher and cache writer. */
function climaAlertLoadTrustedWeather(PDO $pdo, array $location): array
{
    $parameters = climaRecommendationCacheParameters($location);
    $requestedCity = is_string($location['city'] ?? null) ? $location['city'] : '';
    $currentData = apiLoadCurrentWeatherForQuery(
        $pdo,
        $parameters['weather_query'],
        $requestedCity,
        static function () use ($pdo): void {
            // A cache miss can reach OpenWeather only after the shared weather limits pass.
            $identity = climaResolveRequestIdentity();
            if (!climaRateLimitConsume($pdo, climaRateLimitRulesForRequest('weather', $identity))) {
                throw new ClimaAlertRequestException('Too many weather requests. Please try again later.', 429);
            }
        }
    );

    return climaAlertWeatherFromCurrentData($currentData);
}

/** Convert the validated server response to only the measurements used by alert rules. */
function climaAlertWeatherFromCurrentData(array $currentData): array
{
    $main = $currentData['main'] ?? null;
    $wind = $currentData['wind'] ?? [];
    $weatherEntries = $currentData['weather'] ?? [];
    if (!is_array($main) || !is_array($wind) || !is_array($weatherEntries)) {
        throw new ClimaRecommendationWeatherUnavailableException('Current weather data is malformed.');
    }

    $weather = ['available' => true];
    $temperature = climaRecommendationCachedNumber($main['temp'] ?? null, null, null);
    $windSpeed = climaRecommendationCachedNumber($wind['speed'] ?? null, 0, null);
    $conditionEntry = $weatherEntries[0] ?? [];
    if (!is_array($conditionEntry)) {
        throw new ClimaRecommendationWeatherUnavailableException('Current weather data is malformed.');
    }

    if ($temperature !== null) $weather['temperature'] = $temperature;
    if ($windSpeed !== null) $weather['windSpeed'] = $windSpeed;
    $condition = climaRecommendationCachedText($conditionEntry['main'] ?? null);
    if ($condition !== null) $weather['condition'] = $condition;

    if (!isset($weather['temperature']) && !isset($weather['windSpeed']) && !isset($weather['condition'])) {
        throw new ClimaRecommendationWeatherUnavailableException('Current weather measurements are unavailable.');
    }

    return $weather;
}

/**
 * Build the Python input from validated weather and the authenticated profile.
 * Browser-supplied notification settings are never accepted by this endpoint.
 */
function climaAlertBuildPythonPayload(array $weather, array $user): array
{
    $notifications = $user['notifications'] ?? null;
    return [
        'weather' => $weather,
        'notifications' => is_array($notifications) ? $notifications : null,
    ];
}

/** Run the fixed local alert module with bounded time and captured output. */
function climaAlertRunPython(array $payload): array
{
    $scriptPath = realpath(__DIR__ . '/../python/alert_rules.py');
    if (
        !is_string($scriptPath) || !is_file($scriptPath) ||
        !is_executable(CLIMA_ALERT_PYTHON_BINARY) || !function_exists('proc_open')
    ) {
        throw new ClimaAlertPythonException('The alert rules runtime is unavailable.');
    }

    try {
        $inputJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ClimaAlertPythonException('Could not prepare the alert evaluation.');
    }

    $output = climaAlertExecuteProcess(
        [CLIMA_ALERT_PYTHON_BINARY, '-B', $scriptPath],
        $inputJson,
        CLIMA_ALERT_PYTHON_TIMEOUT_SECONDS,
        CLIMA_ALERT_OUTPUT_MAX_BYTES,
        dirname($scriptPath)
    );

    try {
        $result = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ClimaAlertPythonException('Alert evaluation returned invalid data.');
    }

    return climaAlertValidatePythonResult($result);
}

/** Preserve the alert runner's error contract while sharing bounded process controls. */
function climaAlertExecuteProcess(
    array $command,
    string $input,
    int $timeoutSeconds,
    int $maxOutputBytes,
    ?string $workingDirectory = null
): string {
    try {
        return climaRunBoundedProcess(
            $command,
            $input,
            $timeoutSeconds,
            CLIMA_ALERT_PYTHON_INPUT_MAX_BYTES,
            $maxOutputBytes,
            $workingDirectory
        );
    } catch (ClimaPythonProcessException $error) {
        throw new ClimaAlertPythonException('Alert evaluation could not complete.');
    }
}

/** Reject unexpected Python output before returning it to the browser. */
function climaAlertValidatePythonResult(mixed $result): array
{
    $statuses = ['complete', 'incomplete', 'disabled'];
    $listFields = [
        'advisories', 'unavailableMeasurements', 'unavailablePreferences',
        'unsupportedAlertTypes', 'unsupportedConditions',
    ];

    if (!is_array($result) || !in_array($result['evaluationStatus'] ?? null, $statuses, true)) {
        throw new ClimaAlertPythonException('Alert evaluation returned an unexpected result.');
    }

    foreach ($listFields as $field) {
        if (!isset($result[$field]) || !is_array($result[$field]) || !array_is_list($result[$field])) {
            throw new ClimaAlertPythonException('Alert evaluation returned an unexpected result.');
        }
    }

    $supportedTypes = ['strong_wind', 'cold_warning', 'extreme_heat'];
    foreach ($result['advisories'] as $advisory) {
        if (!is_array($advisory)) {
            throw new ClimaAlertPythonException('Alert evaluation returned an unexpected result.');
        }
        $measurement = $advisory['measurement'] ?? null;
        if (
            !in_array($advisory['type'] ?? null, $supportedTypes, true) ||
            !in_array($advisory['severity'] ?? null, ['moderate', 'high'], true) ||
            !is_string($advisory['title'] ?? null) || !is_string($advisory['description'] ?? null) ||
            !is_array($measurement) ||
            !is_string($measurement['name'] ?? null) ||
            (!is_int($measurement['value'] ?? null) && !is_float($measurement['value'] ?? null)) ||
            !is_finite((float) ($measurement['value'] ?? NAN)) ||
            !is_string($measurement['unit'] ?? null) ||
            ($advisory['timeContext'] ?? null) !== 'current_observation' ||
            ($advisory['sourceClassification'] ?? null) !== 'clima_generated_advisory'
        ) {
            throw new ClimaAlertPythonException('Alert evaluation returned an unexpected result.');
        }
    }

    foreach (array_slice($listFields, 1) as $field) {
        foreach ($result[$field] as $item) {
            if (!is_string($item)) {
                throw new ClimaAlertPythonException('Alert evaluation returned an unexpected result.');
            }
        }
    }

    return $result;
}

function climaAlertReadRequestBody(): string
{
    $stream = @fopen('php://input', 'rb');
    if ($stream === false) {
        throw new ClimaAlertRequestException('The request body could not be read.', 400);
    }

    $raw = stream_get_contents($stream, CLIMA_ALERT_REQUEST_MAX_BYTES + 1);
    fclose($stream);
    if (!is_string($raw)) {
        throw new ClimaAlertRequestException('The request body could not be read.', 400);
    }
    if (strlen($raw) > CLIMA_ALERT_REQUEST_MAX_BYTES) {
        throw new ClimaAlertRequestException('The request body is too large.', 413);
    }
    return $raw;
}

/** Fail closed when request-rate protection is unavailable or exhausted. */
function climaAlertConsumeRequestLimits(PDO $pdo): void
{
    $identity = climaResolveRequestIdentity();
    $rules = climaRateLimitRulesForRequest('alerts', $identity);
    climaAlertAssertRequestAllowed(climaRateLimitConsume($pdo, $rules));
}

/** Keep an exhausted limit distinct from a protection-storage failure. */
function climaAlertAssertRequestAllowed(bool $allowed): void
{
    if (!$allowed) {
        throw new ClimaAlertRequestException('Too many alert checks. Please try again later.', 429);
    }
}

function climaHandleAlertGenerationRequest(): void
{
    try {
        climaAlertValidateRequestMetadata($_SERVER);
        startClimaSession();
        $userId = requireLoggedInUserId();
        $locationRequest = climaAlertDecodeLocationRequest(climaAlertReadRequestBody());

        // Consume both user and IP limits before profile, cache, provider, or Python work.
        $pdo = climaGetProtectionPdo();
        climaAlertConsumeRequestLimits($pdo);

        $user = fetchUserPayload($pdo, $userId);
        if (!$user) {
            jsonResponse(['success' => false, 'error' => 'User profile could not be loaded.'], 404);
        }

        $location = $locationRequest['source'] === 'profile'
            ? climaRecommendationResolveProfileLocation($user)
            : $locationRequest;

        // The user profile supplies the preferences, while api.php supplies validated current weather.
        $weather = climaAlertLoadTrustedWeather($pdo, $location);
        $evaluation = climaAlertRunPython(climaAlertBuildPythonPayload($weather, $user));
        jsonResponse([
            'success' => true,
            'evaluation' => $evaluation,
            'sourceClassification' => 'clima_generated_advisory',
        ]);
    } catch (ClimaAlertRequestException $error) {
        jsonResponse(['success' => false, 'error' => $error->getMessage()], $error->httpStatus);
    } catch (ClimaRecommendationRequestException $error) {
        jsonResponse(['success' => false, 'error' => $error->getMessage()], $error->httpStatus);
    } catch (ClimaRecommendationWeatherUnavailableException) {
        jsonResponse(['success' => false, 'error' => 'Weather data is temporarily unavailable. Please try again.'], 503);
    } catch (ApiEndpointException $error) {
        if ($error->httpStatus === 429) {
            jsonResponse(['success' => false, 'error' => 'Too many weather requests. Please try again later.'], 429);
        }
        error_log('Clima alert weather retrieval failed (' . $error->httpStatus . ').');
        jsonResponse(['success' => false, 'error' => 'Weather data is temporarily unavailable. Please try again.'], 503);
    } catch (ClimaApiProtectionException $error) {
        error_log('Clima alert protection or weather cache is unavailable.');
        jsonResponse(['success' => false, 'error' => 'Alert evaluation is temporarily unavailable. Please try again.'], 503);
    } catch (ClimaAlertPythonException $error) {
        error_log('Clima alert rules execution failed.');
        jsonResponse(['success' => false, 'error' => 'Alert evaluation is temporarily unavailable.'], 503);
    } catch (Throwable $error) {
        error_log('Clima alert generation failed (' . get_class($error) . ').');
        jsonResponse(['success' => false, 'error' => 'Could not evaluate weather advisories.'], 500);
    }
}

// The test flag exposes pure validation helpers without starting an HTTP request.
if (!defined('CLIMA_ALERT_ENDPOINT_TESTING')) {
    climaHandleAlertGenerationRequest();
}
