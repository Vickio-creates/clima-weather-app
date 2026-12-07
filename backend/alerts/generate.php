<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/user.php';
require_once __DIR__ . '/../config/dbconnection.php';

const CLIMA_ALERT_REQUEST_MAX_BYTES = 8192;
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

/**
 * Require a browser POST from this exact origin. The shared session cookie is
 * SameSite=Lax, and this check adds an explicit CSRF boundary for this endpoint.
 */
function climaAlertHasValidRequestOrigin(array $server): bool
{
    $origin = $server['HTTP_ORIGIN'] ?? null;
    $host = $server['HTTP_HOST'] ?? null;

    if (!is_string($origin) || !is_string($host) || $origin === '' || $host === '') {
        return false;
    }

    $https = isset($server['HTTPS']) && $server['HTTPS'] !== '' && $server['HTTPS'] !== 'off';
    $expectedScheme = $https ? 'https' : 'http';
    $originParts = parse_url($origin);
    $requestParts = parse_url($expectedScheme . '://' . $host);

    if (!is_array($originParts) || !is_array($requestParts)) {
        return false;
    }

    // Origin values must contain only a scheme and authority, with no path or credentials.
    if (
        isset($originParts['user']) || isset($originParts['pass']) ||
        isset($originParts['path']) || isset($originParts['query']) || isset($originParts['fragment']) ||
        strtolower((string) ($originParts['scheme'] ?? '')) !== $expectedScheme
    ) {
        return false;
    }

    $originHost = strtolower((string) ($originParts['host'] ?? ''));
    $requestHost = strtolower((string) ($requestParts['host'] ?? ''));
    $defaultPort = $expectedScheme === 'https' ? 443 : 80;
    $originPort = (int) ($originParts['port'] ?? $defaultPort);
    $requestPort = (int) ($requestParts['port'] ?? $defaultPort);

    if ($originHost === '' || $originHost !== $requestHost || $originPort !== $requestPort) {
        return false;
    }

    if (array_key_exists('HTTP_SEC_FETCH_SITE', $server)) {
        return $server['HTTP_SEC_FETCH_SITE'] === 'same-origin';
    }

    return true;
}

/**
 * Decode only the small weather subset used by the rules. Missing measurements
 * remain missing so the evaluator can report an incomplete assessment.
 */
function climaAlertValidateRequestJson(string $raw): array
{
    if (strlen($raw) > CLIMA_ALERT_REQUEST_MAX_BYTES) {
        throw new ClimaAlertRequestException('The request body is too large.', 413);
    }

    try {
        $decoded = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ClimaAlertRequestException('The request body must contain valid JSON.', 400);
    }

    if (!$decoded instanceof stdClass) {
        throw new ClimaAlertRequestException('The request body must be a JSON object.', 400);
    }

    $request = get_object_vars($decoded);
    if (array_diff(array_keys($request), ['weather']) || !array_key_exists('weather', $request)) {
        throw new ClimaAlertRequestException('Send only a weather object for evaluation.', 422);
    }

    if (!$request['weather'] instanceof stdClass) {
        throw new ClimaAlertRequestException('Weather measurements must be an object.', 422);
    }

    $weather = get_object_vars($request['weather']);
    $allowedFields = ['temperature', 'windSpeed', 'condition', 'available'];
    if (array_diff(array_keys($weather), $allowedFields)) {
        throw new ClimaAlertRequestException('The weather object contains unsupported fields.', 422);
    }

    foreach (['temperature', 'windSpeed'] as $measurement) {
        if (!array_key_exists($measurement, $weather) || $weather[$measurement] === null) {
            continue;
        }

        $value = $weather[$measurement];
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
            throw new ClimaAlertRequestException('Weather measurements must be finite JSON numbers or null.', 422);
        }

        if ($measurement === 'windSpeed' && $value < 0) {
            throw new ClimaAlertRequestException('Wind speed cannot be negative.', 422);
        }
    }

    if (array_key_exists('condition', $weather) && $weather['condition'] !== null) {
        if (!is_string($weather['condition']) || strlen($weather['condition']) > 100) {
            throw new ClimaAlertRequestException('Weather condition must be a short string or null.', 422);
        }
        $weather['condition'] = trim($weather['condition']);
    }

    if (array_key_exists('available', $weather) && !is_bool($weather['available'])) {
        throw new ClimaAlertRequestException('Weather availability must be true or false.', 422);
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

/**
 * Run an argument-list command without a shell. Production callers supply only
 * the fixed interpreter and script paths above; request data is stdin only.
 */
function climaAlertExecuteProcess(
    array $command,
    string $input,
    int $timeoutSeconds,
    int $maxOutputBytes,
    ?string $workingDirectory = null
): string {
    if (
        !$command || !array_is_list($command) || $timeoutSeconds < 1 || $maxOutputBytes < 1 ||
        count(array_filter($command, 'is_string')) !== count($command)
    ) {
        throw new ClimaAlertPythonException('The alert runtime configuration is invalid.');
    }

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = @proc_open($command, $descriptors, $pipes, $workingDirectory);
    if (!is_resource($process)) {
        throw new ClimaAlertPythonException('Could not start the alert rules runtime.');
    }

    $output = '';
    $errorOutput = '';
    $timedOut = false;
    $tooMuchOutput = false;
    $observedExitCode = null;

    try {
        $written = 0;
        $inputLength = strlen($input);
        while ($written < $inputLength) {
            $count = fwrite($pipes[0], substr($input, $written));
            if (!is_int($count) || $count <= 0) {
                throw new ClimaAlertPythonException('Could not send alert evaluation input.');
            }
            $written += $count;
        }
        fclose($pipes[0]);

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $startedAt = microtime(true);

        while (true) {
            $readPipes = [$pipes[1], $pipes[2]];
            $writePipes = null;
            $exceptPipes = null;
            @stream_select($readPipes, $writePipes, $exceptPipes, 0, 100000);

            foreach ($readPipes as $pipe) {
                $chunk = fread($pipe, 8192);
                if (!is_string($chunk) || $chunk === '') {
                    continue;
                }
                if ($pipe === $pipes[1]) {
                    $output .= $chunk;
                } else {
                    $errorOutput .= $chunk;
                }
            }

            if (strlen($output) + strlen($errorOutput) > $maxOutputBytes) {
                $tooMuchOutput = true;
                proc_terminate($process, 9);
                break;
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                $observedExitCode = $status['exitcode'];
                foreach ([1, 2] as $pipeIndex) {
                    while (!feof($pipes[$pipeIndex])) {
                        $remaining = $maxOutputBytes + 1 - strlen($output) - strlen($errorOutput);
                        if ($remaining <= 0) {
                            $tooMuchOutput = true;
                            break 2;
                        }
                        $chunk = fread($pipes[$pipeIndex], min(8192, $remaining));
                        if (!is_string($chunk) || $chunk === '') {
                            break;
                        }
                        if ($pipeIndex === 1) {
                            $output .= $chunk;
                        } else {
                            $errorOutput .= $chunk;
                        }
                    }
                }
                break;
            }

            if ((microtime(true) - $startedAt) >= $timeoutSeconds) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }
        }
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $closedExitCode = proc_close($process);
    }

    if ($timedOut) {
        throw new ClimaAlertPythonException('Alert evaluation timed out.');
    }
    if ($tooMuchOutput) {
        throw new ClimaAlertPythonException('Alert evaluation returned too much data.');
    }

    $exitCode = is_int($observedExitCode) && $observedExitCode >= 0
        ? $observedExitCode
        : $closedExitCode;
    if ($exitCode !== 0 || trim($output) === '') {
        throw new ClimaAlertPythonException('Alert evaluation failed.');
    }

    return $output;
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

function climaHandleAlertGenerationRequest(): void
{
    try {
        requirePost();
        startClimaSession();
        $userId = requireLoggedInUserId();

        if (!climaAlertHasValidRequestOrigin($_SERVER)) {
            jsonResponse(['success' => false, 'error' => 'The request origin could not be verified.'], 403);
        }

        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') {
            jsonResponse(['success' => false, 'error' => 'Send the request as JSON.'], 415);
        }

        $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
        if ($contentLength !== null && $contentLength !== '') {
            if (!ctype_digit((string) $contentLength)) {
                jsonResponse(['success' => false, 'error' => 'The request size is invalid.'], 400);
            }
            if ((int) $contentLength > CLIMA_ALERT_REQUEST_MAX_BYTES) {
                jsonResponse(['success' => false, 'error' => 'The request body is too large.'], 413);
            }
        }

        $raw = file_get_contents('php://input', false, null, 0, CLIMA_ALERT_REQUEST_MAX_BYTES + 1);
        if (!is_string($raw)) {
            jsonResponse(['success' => false, 'error' => 'The request body could not be read.'], 400);
        }

        $weather = climaAlertValidateRequestJson($raw);
        $pdo = getPDO();
        $user = fetchUserPayload($pdo, $userId);
        if (!$user) {
            jsonResponse(['success' => false, 'error' => 'User profile could not be loaded.'], 404);
        }

        $evaluation = climaAlertRunPython(climaAlertBuildPythonPayload($weather, $user));
        jsonResponse([
            'success' => true,
            'evaluation' => $evaluation,
            'sourceClassification' => 'clima_generated_advisory',
        ]);
    } catch (ClimaAlertRequestException $error) {
        jsonResponse(['success' => false, 'error' => $error->getMessage()], $error->httpStatus);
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
