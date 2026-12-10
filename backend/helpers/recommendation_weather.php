<?php

declare(strict_types=1);

require_once __DIR__ . '/weather_api_cache.php';
require_once __DIR__ . '/weather_forecast.php';

const CLIMA_RECOMMENDATION_REQUEST_MAX_BYTES = 4096;
const CLIMA_RECOMMENDATION_PYTHON_TIMEOUT_SECONDS = 5;
const CLIMA_RECOMMENDATION_OUTPUT_MAX_BYTES = 65536;

final class ClimaRecommendationWeatherValidationException extends InvalidArgumentException
{
}

/**
 * Keep only the measurements used by the recommendation rules, while preserving
 * absent and null values so Python can distinguish them from numeric zero.
 */
function climaValidateRecommendationWeatherPayload(mixed $weather): array
{
    if (!is_array($weather)) {
        throw new ClimaRecommendationWeatherValidationException('Weather data must be an object.');
    }

    foreach (array_keys($weather) as $key) {
        if (!is_string($key)) {
            throw new ClimaRecommendationWeatherValidationException('Weather data has an invalid structure.');
        }
    }

    $validated = [];
    $numericFields = [
        'temperature' => [null, null],
        'feelsLike' => [null, null],
        'humidity' => [0, 100],
        'windSpeed' => [0, null],
    ];

    foreach ($numericFields as $field => [$minimum, $maximum]) {
        if (!array_key_exists($field, $weather)) {
            continue;
        }

        $value = $weather[$field];
        if ($value === null) {
            $validated[$field] = null;
            continue;
        }

        if (!is_int($value) && !is_float($value)) {
            throw new ClimaRecommendationWeatherValidationException("{$field} must be a finite number or null.");
        }

        $number = (float) $value;
        if (!is_finite($number)) {
            throw new ClimaRecommendationWeatherValidationException("{$field} must be a finite number or null.");
        }
        if ($minimum !== null && $number < $minimum) {
            throw new ClimaRecommendationWeatherValidationException("{$field} is outside its supported range.");
        }
        if ($maximum !== null && $number > $maximum) {
            throw new ClimaRecommendationWeatherValidationException("{$field} is outside its supported range.");
        }

        $validated[$field] = $value;
    }

    foreach (['condition', 'description'] as $field) {
        if (!array_key_exists($field, $weather)) {
            continue;
        }
        $validated[$field] = climaRecommendationOptionalCondition($weather[$field], $field);
    }

    if (array_key_exists('localDate', $weather)) {
        $validated['localDate'] = climaRecommendationOptionalDate($weather['localDate'], 'localDate');
    }

    if (array_key_exists('dailyForecast', $weather)) {
        $dailyForecast = $weather['dailyForecast'];
        if ($dailyForecast === null) {
            $validated['dailyForecast'] = null;
        } elseif (!is_array($dailyForecast) || !climaRecommendationIsList($dailyForecast)) {
            throw new ClimaRecommendationWeatherValidationException('dailyForecast must be a list.');
        } else {
            $validated['dailyForecast'] = [];
            foreach ($dailyForecast as $record) {
                if (!is_array($record)) {
                    throw new ClimaRecommendationWeatherValidationException('A daily forecast entry has an invalid structure.');
                }
                foreach (array_keys($record) as $key) {
                    if (!is_string($key)) {
                        throw new ClimaRecommendationWeatherValidationException('A daily forecast entry has an invalid structure.');
                    }
                }

                $validatedRecord = [];
                if (array_key_exists('date', $record)) {
                    $validatedRecord['date'] = climaRecommendationOptionalDate($record['date'], 'forecast date');
                }
                foreach (['condition', 'description'] as $field) {
                    if (array_key_exists($field, $record)) {
                        $validatedRecord[$field] = climaRecommendationOptionalCondition($record[$field], $field);
                    }
                }
                if (array_key_exists('coverage', $record)) {
                    if (!in_array($record['coverage'], ['complete', 'partial'], true)) {
                        throw new ClimaRecommendationWeatherValidationException('Daily forecast coverage is invalid.');
                    }
                    $validatedRecord['coverage'] = $record['coverage'];
                }

                foreach (['precipitationProbability' => [0, 100], 'rainAmount' => [0, null]] as $field => [$minimum, $maximum]) {
                    if (!array_key_exists($field, $record)) {
                        continue;
                    }
                    $value = $record[$field];
                    if ($value === null) {
                        $validatedRecord[$field] = null;
                        continue;
                    }
                    if (!is_int($value) && !is_float($value)) {
                        throw new ClimaRecommendationWeatherValidationException("Daily {$field} must be a finite number or null.");
                    }

                    $number = (float) $value;
                    if (!is_finite($number) || $number < $minimum || ($maximum !== null && $number > $maximum)) {
                        throw new ClimaRecommendationWeatherValidationException("Daily {$field} is outside its supported range.");
                    }
                    $validatedRecord[$field] = $value;
                }

                $validated['dailyForecast'][] = $validatedRecord;
            }
        }
    }

    return $validated;
}

function climaRecommendationOptionalCondition(mixed $value, string $field): ?string
{
    if ($value === null) {
        return null;
    }
    if (!is_string($value) || strlen($value) > 100) {
        throw new ClimaRecommendationWeatherValidationException("{$field} must be a short string or null.");
    }

    $value = trim($value);
    if ($value === '' || in_array(strtolower($value), ['unknown', 'unavailable', 'none', 'null'], true)) {
        return null;
    }

    return $value;
}

function climaRecommendationOptionalDate(mixed $value, string $field): ?string
{
    if ($value === null) return null;
    if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
        throw new ClimaRecommendationWeatherValidationException("{$field} must use YYYY-MM-DD or be null.");
    }

    [$year, $month, $day] = array_map('intval', explode('-', $value));
    if (!checkdate($month, $day, $year)) {
        throw new ClimaRecommendationWeatherValidationException("{$field} is not a valid calendar date.");
    }
    return $value;
}

/** Use a PHP-version-neutral check because the app may run on PHP 8.0 hosts. */
function climaRecommendationIsList(array $value): bool
{
    return $value === [] || array_keys($value) === range(0, count($value) - 1);
}

final class ClimaRecommendationRequestException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}

final class ClimaRecommendationWeatherUnavailableException extends RuntimeException
{
}

final class ClimaRecommendationPythonException extends RuntimeException
{
}

/** Use a small request cap because the revised contract contains location identity only. */
function climaRecommendationValidateRequestMetadata(array $server): void
{
    if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
        throw new ClimaRecommendationRequestException('Only POST requests are allowed.', 405);
    }
    if (!climaRecommendationHasValidRequestOrigin($server)) {
        throw new ClimaRecommendationRequestException('The request origin could not be verified.', 403);
    }

    $contentType = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        throw new ClimaRecommendationRequestException('Send recommendation requests as JSON.', 415);
    }

    $contentLength = $server['CONTENT_LENGTH'] ?? null;
    if ($contentLength !== null) {
        if (!is_scalar($contentLength) || !ctype_digit((string) $contentLength)) {
            throw new ClimaRecommendationRequestException('The request size is invalid.', 400);
        }
        if ((int) $contentLength > CLIMA_RECOMMENDATION_REQUEST_MAX_BYTES) {
            throw new ClimaRecommendationRequestException('The request body is too large.', 413);
        }
    }
}

/** Compare Origin to the direct request authority; forwarded headers are not trusted here. */
function climaRecommendationHasValidRequestOrigin(array $server): bool
{
    $origin = $server['HTTP_ORIGIN'] ?? null;
    $host = $server['HTTP_HOST'] ?? null;
    if (!is_string($origin) || !is_string($host) || $origin === '' || $host === '') return false;

    $isHttps = isset($server['HTTPS']) && $server['HTTPS'] !== '' && $server['HTTPS'] !== 'off';
    $scheme = $isHttps ? 'https' : 'http';
    $originParts = parse_url($origin);
    $requestParts = parse_url($scheme . '://' . $host);
    if (!is_array($originParts) || !is_array($requestParts)) return false;

    if (
        isset($originParts['user']) || isset($originParts['pass']) || isset($originParts['path']) ||
        isset($originParts['query']) || isset($originParts['fragment']) ||
        isset($requestParts['user']) || isset($requestParts['pass']) || isset($requestParts['path']) ||
        isset($requestParts['query']) || isset($requestParts['fragment']) ||
        strtolower((string) ($originParts['scheme'] ?? '')) !== $scheme
    ) return false;

    $originHost = strtolower((string) ($originParts['host'] ?? ''));
    $requestHost = strtolower((string) ($requestParts['host'] ?? ''));
    $defaultPort = $isHttps ? 443 : 80;
    if (
        $originHost === '' || $originHost !== $requestHost ||
        (int) ($originParts['port'] ?? $defaultPort) !== (int) ($requestParts['port'] ?? $defaultPort)
    ) return false;

    return !array_key_exists('HTTP_SEC_FETCH_SITE', $server)
        || $server['HTTP_SEC_FETCH_SITE'] === 'same-origin';
}

function climaRecommendationReadRequestBody(): string
{
    $stream = @fopen('php://input', 'rb');
    if ($stream === false) throw new ClimaRecommendationRequestException('The request body could not be read.', 400);

    $raw = stream_get_contents($stream, CLIMA_RECOMMENDATION_REQUEST_MAX_BYTES + 1);
    fclose($stream);
    if (!is_string($raw)) throw new ClimaRecommendationRequestException('The request body could not be read.', 400);
    if (strlen($raw) > CLIMA_RECOMMENDATION_REQUEST_MAX_BYTES) {
        throw new ClimaRecommendationRequestException('The request body is too large.', 413);
    }
    return $raw;
}

/**
 * Parse the small location-only contract. Browser weather measurements are not
 * accepted because the server cache is the trusted source for recommendations.
 */
function climaRecommendationDecodeRequest(string $raw): array
{
    if (strlen($raw) > CLIMA_RECOMMENDATION_REQUEST_MAX_BYTES) {
        throw new ClimaRecommendationRequestException('The request body is too large.', 413);
    }

    try {
        $decoded = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ClimaRecommendationRequestException('The request body must contain valid JSON.', 400);
    }

    if (!$decoded instanceof stdClass) {
        throw new ClimaRecommendationRequestException('The request body must be a JSON object.', 400);
    }

    $request = get_object_vars($decoded);
    if (array_diff(array_keys($request), ['locationSource', 'location']) || !array_key_exists('locationSource', $request)) {
        throw new ClimaRecommendationRequestException('Send a supported location identity.', 422);
    }

    if ($request['locationSource'] === 'profile') {
        if (array_key_exists('location', $request)) {
            throw new ClimaRecommendationRequestException('Profile location is resolved from the authenticated account.', 422);
        }
        return ['source' => 'profile'];
    }

    if ($request['locationSource'] !== 'active' || !($request['location'] ?? null) instanceof stdClass) {
        throw new ClimaRecommendationRequestException('An active location must be provided explicitly.', 422);
    }

    $location = get_object_vars($request['location']);
    if (array_diff(array_keys($location), ['city', 'lat', 'lon'])) {
        throw new ClimaRecommendationRequestException('The location contains unsupported fields.', 422);
    }

    $city = '';
    if (array_key_exists('city', $location)) {
        if (!is_string($location['city'])) {
            throw new ClimaRecommendationRequestException('City must be provided as text.', 422);
        }
        $city = trim($location['city']);
        if ($city !== '' && !climaRecommendationIsValidCity($city)) {
            throw new ClimaRecommendationRequestException('Please provide a valid city name.', 422);
        }
    }

    $hasLatitude = array_key_exists('lat', $location);
    $hasLongitude = array_key_exists('lon', $location);
    if ($hasLatitude !== $hasLongitude) {
        throw new ClimaRecommendationRequestException('Both GPS coordinates are required.', 422);
    }

    $latitude = null;
    $longitude = null;
    if ($hasLatitude) {
        $latitude = climaRecommendationCoordinate($location['lat'], -90, 90);
        $longitude = climaRecommendationCoordinate($location['lon'], -180, 180);
        if ($latitude === null || $longitude === null) {
            throw new ClimaRecommendationRequestException('Please provide valid GPS coordinates.', 422);
        }
    }

    if ($latitude === null && $city === '') {
        throw new ClimaRecommendationRequestException('The active location cannot be resolved.', 422);
    }

    return [
        'source' => 'active',
        'city' => $city,
        'latitude' => $latitude,
        'longitude' => $longitude,
    ];
}

function climaRecommendationIsValidCity(string $city): bool
{
    return mb_strlen($city, 'UTF-8') <= 60
        && preg_match("/^[\\p{L}\\p{M}\\p{Zs}.'’-]+$/u", $city) === 1;
}

function climaRecommendationCoordinate(mixed $value, float $minimum, float $maximum): ?float
{
    if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
        return null;
    }

    $coordinate = (float) $value;
    return $coordinate >= $minimum && $coordinate <= $maximum ? $coordinate : null;
}

/** Resolve profile locations only from the authenticated database payload. */
function climaRecommendationResolveProfileLocation(array $user): array
{
    $savedLocation = $user['location'] ?? null;
    if (!is_string($savedLocation) || trim($savedLocation) === '') {
        throw new ClimaRecommendationRequestException('Select a location before requesting recommendations.', 422);
    }

    $city = trim(explode(',', trim($savedLocation), 2)[0]);
    if ($city === '' || !climaRecommendationIsValidCity($city)) {
        throw new ClimaRecommendationRequestException('The saved primary location is unavailable.', 422);
    }

    return ['source' => 'profile', 'city' => $city, 'latitude' => null, 'longitude' => null];
}

/** Match api.php's query bytes, parameter order, units, and shared cache types. */
function climaRecommendationCacheParameters(array $location): array
{
    if (($location['latitude'] ?? null) !== null && ($location['longitude'] ?? null) !== null) {
        $weatherQuery = 'lat=' . urlencode((string) (float) $location['latitude'])
            . '&lon=' . urlencode((string) (float) $location['longitude']);
    } else {
        $city = $location['city'] ?? null;
        if (!is_string($city) || !climaRecommendationIsValidCity($city)) {
            throw new ClimaRecommendationRequestException('The selected location is unavailable.', 422);
        }
        $weatherQuery = 'q=' . urlencode($city);
    }

    return ['weather_query' => $weatherQuery, 'units' => 'metric'];
}

/**
 * Read current and forecast payloads only from fresh shared cache entries.
 * Current conditions are required; a missing forecast remains partial data so
 * independent recommendation categories can still use valid observations.
 */
function climaRecommendationReadCachedWeather(
    callable $cacheReader,
    array $location,
    ?int $referenceTimestamp = null
): array
{
    $parameters = climaRecommendationCacheParameters($location);
    $currentKey = climaBuildWeatherCacheKey('current_weather', $parameters);
    $forecastKey = climaBuildWeatherCacheKey('forecast', $parameters);

    $cachedCurrent = $cacheReader('current_weather', $currentKey);
    if (!is_array($cachedCurrent) || !isset($cachedCurrent['main']) || !is_array($cachedCurrent['main'])) {
        throw new ClimaRecommendationWeatherUnavailableException('Fresh current weather is unavailable.');
    }

    $weatherList = $cachedCurrent['weather'] ?? [];
    $wind = $cachedCurrent['wind'] ?? [];
    if (!is_array($weatherList) || !is_array($wind)) {
        throw new ClimaRecommendationWeatherUnavailableException('Cached current weather is malformed.');
    }
    $weatherEntry = $weatherList[0] ?? [];
    if (!is_array($weatherEntry)) {
        throw new ClimaRecommendationWeatherUnavailableException('Cached current weather is malformed.');
    }

    $main = $cachedCurrent['main'];
    $temperature = climaRecommendationCachedNumber($main['temp'] ?? null, null, null);
    if ($temperature === null) {
        throw new ClimaRecommendationWeatherUnavailableException('Cached current temperature is unavailable.');
    }
    $weather = [
        'temperature' => $temperature,
        'feelsLike' => climaRecommendationCachedNumber($main['feels_like'] ?? null, null, null),
        'humidity' => climaRecommendationCachedNumber($main['humidity'] ?? null, 0, 100),
        'windSpeed' => climaRecommendationCachedNumber($wind['speed'] ?? null, 0, null),
        'condition' => climaRecommendationCachedText($weatherEntry['main'] ?? null),
        'description' => climaRecommendationCachedText($weatherEntry['description'] ?? null),
    ];

    $timezoneOffset = climaRecommendationCachedInteger($cachedCurrent['timezone'] ?? null, -86400, 86400);
    $cachedForecast = $cacheReader('forecast', $forecastKey);
    $weather['localDate'] = climaRecommendationLocalDate($timezoneOffset, $referenceTimestamp);
    $weather['dailyForecast'] = climaRecommendationBuildDailyForecast(
        $cachedForecast,
        $timezoneOffset
    );

    // Apply the same field allowlist and bounds used by R1 after extracting cache data.
    return climaValidateRecommendationWeatherPayload($weather);
}

function climaRecommendationCachedNumber(
    mixed $value,
    ?float $minimum,
    ?float $maximum
): ?float {
    if ($value === null) return null;
    if (is_bool($value) || (!is_int($value) && !is_float($value) && !is_numeric($value))) {
        return null;
    }

    $number = (float) $value;
    if (!is_finite($number) || ($minimum !== null && $number < $minimum) || ($maximum !== null && $number > $maximum)) {
        return null;
    }
    return $number;
}

function climaRecommendationCachedInteger(mixed $value, int $minimum, int $maximum): ?int
{
    $number = climaRecommendationCachedNumber($value, $minimum, $maximum);
    return $number === null || floor($number) !== $number ? null : (int) $number;
}

function climaRecommendationCachedText(mixed $value): ?string
{
    if (!is_string($value) || strlen($value) > 100) return null;
    $value = trim($value);
    if ($value === '' || in_array(strtolower($value), ['unknown', 'unavailable', 'none', 'null'], true)) return null;
    return $value;
}

/** Convert cached provider intervals to the same local-day summary used by api.php. */
function climaRecommendationLocalDate(?int $timezoneOffset, ?int $referenceTimestamp = null): ?string
{
    if ($timezoneOffset === null || $timezoneOffset < -86400 || $timezoneOffset > 86400) return null;

    // Applying the location offset to a UTC timestamp avoids dependence on server timezone.
    $timestamp = $referenceTimestamp ?? time();
    return gmdate('Y-m-d', $timestamp + $timezoneOffset);
}

function climaRecommendationBuildDailyForecast(
    mixed $items,
    ?int $timezoneOffset
): ?array
{
    if (!is_array($items) || !climaRecommendationIsList($items) || !$items || $timezoneOffset === null) {
        return null;
    }

    $normalizedItems = [];
    foreach ($items as $item) {
        if (!is_array($item) || !is_array($item['main'] ?? null)) return null;
        $timestamp = climaRecommendationCachedInteger($item['dt'] ?? null, 1, PHP_INT_MAX);
        if ($timestamp === null) return null;

        $main = [];
        foreach (['temp', 'temp_max', 'temp_min'] as $field) {
            $number = climaRecommendationCachedNumber($item['main'][$field] ?? null, null, null);
            if ($number !== null) $main[$field] = $number;
        }

        $weatherEntry = [];
        $weatherList = $item['weather'] ?? [];
        if (!is_array($weatherList)) return null;
        if (isset($weatherList[0])) {
            if (!is_array($weatherList[0])) return null;
            foreach (['main', 'description'] as $field) {
                $text = climaRecommendationCachedText($weatherList[0][$field] ?? null);
                if ($text !== null) $weatherEntry[$field] = $text;
            }
        }

        $normalized = ['dt' => $timestamp, 'main' => $main, 'weather' => [$weatherEntry]];
        if (array_key_exists('pop', $item)) {
            $probability = climaRecommendationCachedNumber($item['pop'], 0, 1);
            if ($probability !== null) $normalized['pop'] = $probability;
        }
        if (array_key_exists('rain', $item)) {
            if (!is_array($item['rain'])) return null;
            if (array_key_exists('3h', $item['rain'])) {
                $rain = climaRecommendationCachedNumber($item['rain']['3h'], 0, null);
                if ($rain !== null) $normalized['rain'] = ['3h' => $rain];
            }
        }
        $normalizedItems[] = $normalized;
    }

    $summaries = climaAggregateDailyForecast($normalizedItems, $timezoneOffset);
    if (!$summaries) return null;

    // Keep dates on all summaries so Python can select the selected location's actual local day.
    $result = [];
    foreach ($summaries as $summary) {
        if (!is_array($summary) || !is_string($summary['date'] ?? null)) continue;
        $result[] = [
            'date' => $summary['date'],
            'condition' => climaRecommendationCachedText($summary['condition'] ?? null),
            'description' => climaRecommendationCachedText($summary['description'] ?? null),
            'coverage' => in_array($summary['coverage'] ?? null, ['complete', 'partial'], true)
                ? $summary['coverage']
                : 'partial',
            'precipitationProbability' => array_key_exists('pop', $summary) ? (float) $summary['pop'] : null,
            'rainAmount' => array_key_exists('rainAmount', $summary) ? (float) $summary['rainAmount'] : null,
        ];
    }
    if (!$result) return null;
    return $result;
}

/** Keep private account fields out of the Python subprocess input. */
function climaRecommendationBuildPythonPayload(array $weather, array $user): array
{
    $sourcePreferences = $user['preferences'] ?? [];
    $sourcePreferences = is_array($sourcePreferences) ? $sourcePreferences : [];
    $preferences = [];
    foreach (['activities', 'weatherFocus', 'weatherSensitivities', 'clothingStyle', 'assistantTone'] as $key) {
        $values = $sourcePreferences[$key] ?? null;
        if (is_array($values) && climaRecommendationIsList($values)) {
            $preferences[$key] = array_values(array_filter(
                $values,
                static fn (mixed $value): bool => is_string($value) && strlen($value) <= 100
            ));
        }
    }

    $payload = ['weather' => $weather, 'user' => ['preferences' => $preferences]];
    if (isset($user['activity']) && is_string($user['activity'])) {
        $payload['user']['activity'] = $user['activity'];
    }
    return $payload;
}

/** Bound Python runtime, captured output, and input size; no shell is involved. */
function climaRecommendationExecuteProcess(
    array $command,
    string $input,
    int $timeoutSeconds,
    int $maxOutputBytes,
    ?string $workingDirectory = null
): string {
    if (
        !$command || !climaRecommendationIsList($command) ||
        count(array_filter($command, 'is_string')) !== count($command) ||
        strlen($input) > 32768 || $timeoutSeconds < 1 || $maxOutputBytes < 1
    ) {
        throw new ClimaRecommendationPythonException('Invalid recommendation runtime configuration.');
    }

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = @proc_open($command, $descriptors, $pipes, $workingDirectory);
    if (!is_resource($process)) {
        throw new ClimaRecommendationPythonException('Recommendation runtime could not start.');
    }

    $stdout = '';
    $stderr = '';
    $timedOut = false;
    $outputExceeded = false;
    $observedExitCode = null;
    try {
        $written = 0;
        while ($written < strlen($input)) {
            $count = @fwrite($pipes[0], substr($input, $written));
            if (!is_int($count) || $count <= 0) {
                throw new ClimaRecommendationPythonException('Recommendation input could not be sent.');
            }
            $written += $count;
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $startedAt = microtime(true);

        while (true) {
            $read = array_values(array_filter([$pipes[1], $pipes[2]], 'is_resource'));
            if ($read) {
                $write = null;
                $except = null;
                @stream_select($read, $write, $except, 0, 100000);
                foreach ($read as $pipe) {
                    $chunk = @fread($pipe, 8192);
                    if (!is_string($chunk) || $chunk === '') continue;
                    if ($pipe === $pipes[1]) $stdout .= $chunk;
                    else $stderr .= $chunk;
                }
            } else {
                usleep(10000);
            }

            if (strlen($stdout) + strlen($stderr) > $maxOutputBytes) {
                $outputExceeded = true;
                @proc_terminate($process, 9);
                break;
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                $observedExitCode = $status['exitcode'];
                foreach ([1, 2] as $index) {
                    while (is_resource($pipes[$index]) && !feof($pipes[$index])) {
                        $remaining = $maxOutputBytes + 1 - strlen($stdout) - strlen($stderr);
                        if ($remaining <= 0) {
                            $outputExceeded = true;
                            break 2;
                        }
                        $chunk = @fread($pipes[$index], min(8192, $remaining));
                        if (!is_string($chunk) || $chunk === '') break;
                        if ($index === 1) $stdout .= $chunk;
                        else $stderr .= $chunk;
                    }
                }
                break;
            }

            if (microtime(true) - $startedAt >= $timeoutSeconds) {
                $timedOut = true;
                @proc_terminate($process, 9);
                break;
            }
        }
    } finally {
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        $closedExitCode = proc_close($process);
    }

    if ($timedOut) throw new ClimaRecommendationPythonException('Recommendation runtime timed out.');
    if ($outputExceeded) throw new ClimaRecommendationPythonException('Recommendation runtime output exceeded its limit.');
    $exitCode = is_int($observedExitCode) && $observedExitCode >= 0 ? $observedExitCode : $closedExitCode;
    if ($exitCode !== 0 || trim($stdout) === '') {
        throw new ClimaRecommendationPythonException('Recommendation runtime failed.');
    }
    return $stdout;
}

function climaRecommendationValidatePythonResult(mixed $result): array
{
    if (!is_array($result) || climaRecommendationIsList($result)) {
        throw new ClimaRecommendationPythonException('Recommendation output has an invalid structure.');
    }

    foreach (['assistant', 'explanation'] as $field) {
        if (!isset($result[$field]) || !is_string($result[$field]) || strlen($result[$field]) > 12000) {
            throw new ClimaRecommendationPythonException('Recommendation output has an invalid structure.');
        }
    }
    if (!isset($result['cards'], $result['reasons']) || !is_array($result['cards']) || !is_array($result['reasons'])) {
        throw new ClimaRecommendationPythonException('Recommendation output has an invalid structure.');
    }
    foreach (['temperature', 'rain', 'profile', 'humidity'] as $reason) {
        if (!is_string($result['reasons'][$reason] ?? null) || strlen($result['reasons'][$reason]) > 4000) {
            throw new ClimaRecommendationPythonException('Recommendation output has an invalid structure.');
        }
    }

    foreach (['clothing', 'rain', 'outdoor', 'focus'] as $category) {
        $card = $result['cards'][$category] ?? null;
        if (!is_array($card) || climaRecommendationIsList($card)) {
            throw new ClimaRecommendationPythonException('Recommendation output has an invalid structure.');
        }
        foreach (['title', 'detail', 'reason'] as $field) {
            if (!isset($card[$field]) || !is_string($card[$field]) || strlen($card[$field]) > 4000) {
                throw new ClimaRecommendationPythonException('Recommendation output has an invalid structure.');
            }
        }
        if (array_key_exists('items', $card)) {
            if (!is_array($card['items']) || !climaRecommendationIsList($card['items']) || count($card['items']) > 30) {
                throw new ClimaRecommendationPythonException('Recommendation output has an invalid structure.');
            }
            foreach ($card['items'] as $item) {
                if (
                    !is_array($item) || !is_string($item['category'] ?? null) ||
                    !is_string($item['label'] ?? null) || strlen($item['category']) > 100 ||
                    strlen($item['label']) > 500
                ) {
                    throw new ClimaRecommendationPythonException('Recommendation output has an invalid structure.');
                }
            }
        }
    }

    return $result;
}

function climaRecommendationDecodePythonOutput(string $output): array
{
    try {
        $decoded = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ClimaRecommendationPythonException('Recommendation output is not valid JSON.');
    }
    return climaRecommendationValidatePythonResult($decoded);
}

function climaRecommendationRunPython(array $payload): array
{
    $pythonPath = '/usr/bin/python3';
    $scriptPath = realpath(__DIR__ . '/../python/recommendation_engine.py');
    if (!is_string($scriptPath) || !is_file($scriptPath) || !is_executable($pythonPath) || !function_exists('proc_open')) {
        throw new ClimaRecommendationPythonException('Recommendation runtime is unavailable.');
    }

    try {
        $input = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ClimaRecommendationPythonException('Recommendation input could not be encoded.');
    }

    $output = climaRecommendationExecuteProcess(
        [$pythonPath, '-B', $scriptPath],
        $input,
        CLIMA_RECOMMENDATION_PYTHON_TIMEOUT_SECONDS,
        CLIMA_RECOMMENDATION_OUTPUT_MAX_BYTES,
        dirname($scriptPath)
    );
    return climaRecommendationDecodePythonOutput($output);
}
