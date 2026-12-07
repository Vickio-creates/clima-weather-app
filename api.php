<?php
header("Content-Type: application/json; charset=utf-8");

require_once __DIR__ . '/backend/helpers/api_rate_limits.php';
require_once __DIR__ . '/backend/helpers/weather_api_cache.php';
require_once __DIR__ . '/backend/helpers/weather_forecast.php';

/** Keep endpoint errors as data until any active cache lease has been released. */
final class ApiEndpointException extends RuntimeException
{
    public int $httpStatus;

    public function __construct(int $httpStatus, string $message)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
    }
}

function apiJsonError(int $status, string $message): void
{
    http_response_code($status);

    $encodedError = json_encode(["error" => $message]);

    if ($encodedError === false) {
        $encodedError = '{"error":"The request could not be completed."}';
    }

    echo $encodedError;
    exit;
}

function requestOpenWeather(string $url): array
{
    if (!function_exists('curl_init')) {
        return ["status" => 0, "data" => null, "failure" => "transport"];
    }

    $handle = curl_init($url);

    if ($handle === false) {
        return ["status" => 0, "data" => null, "failure" => "transport"];
    }

    // These limits bound one provider call so the cache lease can be sized safely.
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ["Accept: application/json"],
    ]);

    $body = curl_exec($handle);
    $curlError = curl_errno($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);

    if ($body === false) {
        return [
            "status" => $status,
            "data" => null,
            "failure" => $curlError === CURLE_OPERATION_TIMEDOUT
                ? "timeout"
                : "transport",
        ];
    }

    $data = json_decode($body, true);

    if (!is_array($data)) {
        return ["status" => $status, "data" => null, "failure" => "invalid_json"];
    }

    return ["status" => $status, "data" => $data, "failure" => null];
}

function sendOpenWeatherError(array $response): void
{
    // Convert provider failures to fixed messages so credentials and raw bodies stay private.
    $failure = $response["failure"] ?? null;
    $status = (int) ($response["status"] ?? 0);
    $data = is_array($response["data"] ?? null) ? $response["data"] : [];
    $providerCode = isset($data["cod"]) ? apiOpenWeatherCode($data["cod"]) : 0;

    if ($failure === "timeout") {
        throw new ApiEndpointException(504, "The weather service timed out. Please try again.");
    }

    if ($failure === "transport") {
        throw new ApiEndpointException(502, "Could not connect to OpenWeather right now.");
    }

    if ($status === 404 || $providerCode === 404) {
        throw new ApiEndpointException(404, "City not found.");
    }

    if (in_array($status, [401, 403], true) || in_array($providerCode, [401, 403], true)) {
        throw new ApiEndpointException(502, "Weather service authentication failed.");
    }

    if ($status === 429 || $providerCode === 429) {
        throw new ApiEndpointException(503, "Weather service quota is temporarily unavailable.");
    }

    if ($status >= 500 || $providerCode >= 500) {
        throw new ApiEndpointException(502, "Weather service is temporarily unavailable.");
    }

    if ($failure === "invalid_json") {
        throw new ApiEndpointException(502, "OpenWeather returned an invalid response.");
    }

    throw new ApiEndpointException(502, "Weather service rejected the request.");
}

function validateOpenWeatherStatus(array $response): array
{
    // Only successful JSON objects continue to field validation and cache storage.
    $status = (int) ($response["status"] ?? 0);
    $data = $response["data"] ?? null;

    if (
        ($response["failure"] ?? null) !== null ||
        $status < 200 ||
        $status >= 300
    ) {
        sendOpenWeatherError($response);
    }

    if (!is_array($data)) {
        throw new ApiEndpointException(502, "OpenWeather returned an invalid response.");
    }

    if (array_key_exists("cod", $data)) {
        $providerCode = apiOpenWeatherCode($data["cod"]);

        if ($providerCode === 0) {
            throw new ApiEndpointException(502, "OpenWeather returned an invalid response.");
        }

        if ($providerCode !== 200) {
            sendOpenWeatherError($response);
        }
    }

    return $data;
}

/** Accept finite JSON numbers and numeric strings, but reject arrays, NaN and infinity. */
function apiIsFiniteNumeric($value): bool
{
    if (
        !is_int($value) &&
        !is_float($value) &&
        !(is_string($value) && is_numeric($value))
    ) {
        return false;
    }

    return is_finite((float) $value);
}

function apiOpenWeatherCode($value): int
{
    if (is_int($value)) {
        return $value;
    }

    if (is_string($value) && preg_match('/^\d{3}$/D', $value)) {
        return (int) $value;
    }

    return 0;
}

function apiOptionalNumericIsValid(array $data, string $key): bool
{
    return !array_key_exists($key, $data) ||
        $data[$key] === null ||
        apiIsFiniteNumeric($data[$key]);
}

function apiOptionalNumericInRangeIsValid(
    array $data,
    string $key,
    float $minimum,
    float $maximum
): bool {
    if (!array_key_exists($key, $data) || $data[$key] === null) {
        return true;
    }

    if (!apiIsFiniteNumeric($data[$key])) {
        return false;
    }

    $value = (float) $data[$key];
    return $value >= $minimum && $value <= $maximum;
}

function apiOptionalIntegerInRangeIsValid(array $data, string $key, int $minimum, int $maximum): bool
{
    if (!array_key_exists($key, $data) || $data[$key] === null) {
        return true;
    }

    if (!apiIsFiniteNumeric($data[$key])) {
        return false;
    }

    $value = (float) $data[$key];

    return $value >= $minimum &&
        $value <= $maximum &&
        floor($value) === $value;
}

/** Check both the forecast timestamp format and its real calendar and clock values. */
function apiIsValidForecastDateTime(string $value): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $parts)) {
        return false;
    }

    $year = (int) $parts[1];
    $month = (int) $parts[2];
    $day = (int) $parts[3];
    $hour = (int) $parts[4];
    $minute = (int) $parts[5];
    $second = (int) $parts[6];

    return checkdate($month, $day, $year) &&
        $hour >= 0 && $hour <= 23 &&
        $minute >= 0 && $minute <= 59 &&
        $second >= 0 && $second <= 59;
}

function apiIsReasonableForecastTimestamp($value, int $now): bool
{
    if (!apiIsFiniteNumeric($value)) {
        return false;
    }

    $timestamp = (float) $value;
    $earliestAllowed = $now - 86400;
    // The endpoint covers five days; the extra day allows for clock skew and forecast-boundary rounding.
    $latestAllowed = $now + (6 * 86400);

    return $timestamp >= $earliestAllowed &&
        $timestamp <= $latestAllowed &&
        floor($timestamp) === $timestamp;
}

function apiOptionalStringIsValid(array $data, string $key): bool
{
    return !array_key_exists($key, $data) ||
        $data[$key] === null ||
        is_string($data[$key]);
}

function apiOptionalNumericValue(array $data, string $key, $fallback)
{
    if (!array_key_exists($key, $data) || $data[$key] === null) {
        return $fallback;
    }

    return $data[$key] + 0;
}

function apiOptionalStringValue(array $data, string $key, string $fallback): string
{
    if (!array_key_exists($key, $data) || $data[$key] === null) {
        return $fallback;
    }

    return $data[$key];
}

/** Validate the current-weather fields used by the response and its builders. */
function apiValidateCurrentWeatherData(array $currentData, string $requestedCity): array
{
    $currentMain = $currentData["main"] ?? null;
    $currentWeather = $currentData["weather"] ?? null;
    $currentWeatherEntry = is_array($currentWeather) && isset($currentWeather[0])
        ? $currentWeather[0]
        : null;
    $currentSystem = $currentData["sys"] ?? null;
    $currentWind = $currentData["wind"] ?? [];
    $currentClouds = $currentData["clouds"] ?? [];
    $currentCity = $currentData["name"] ?? $requestedCity;

    if (
        !is_string($currentCity) ||
        trim($currentCity) === "" ||
        !is_array($currentMain) ||
        !apiIsFiniteNumeric($currentMain["temp"] ?? null) ||
        !is_array($currentWeather) ||
        !isset($currentWeather[0]) ||
        !is_array($currentWeatherEntry) ||
        !is_string($currentWeatherEntry["main"] ?? null) ||
        trim($currentWeatherEntry["main"]) === "" ||
        !is_array($currentSystem) ||
        !is_string($currentSystem["country"] ?? null) ||
        !preg_match('/^[A-Za-z]{2}$/D', $currentSystem["country"]) ||
        !is_array($currentWind) ||
        !is_array($currentClouds) ||
        !apiOptionalNumericIsValid($currentMain, "temp_max") ||
        !apiOptionalNumericIsValid($currentMain, "temp_min") ||
        !apiOptionalNumericIsValid($currentMain, "feels_like") ||
        !apiOptionalNumericIsValid($currentMain, "humidity") ||
        !apiOptionalNumericIsValid($currentWind, "speed") ||
        !apiOptionalStringIsValid($currentWeatherEntry, "description") ||
        !apiOptionalNumericIsValid($currentClouds, "all") ||
        !apiOptionalNumericIsValid($currentData, "visibility") ||
        !apiOptionalNumericIsValid($currentSystem, "sunrise") ||
        !apiOptionalNumericIsValid($currentSystem, "sunset") ||
        // OpenWeather reports timezone as seconds from UTC; this bound allows a full day either side.
        !apiOptionalIntegerInRangeIsValid($currentData, "timezone", -86400, 86400)
    ) {
        throw new ApiEndpointException(502, "OpenWeather returned incomplete current weather data.");
    }

    return $currentData;
}

/** Validate and normalize every forecast record consumed by the builders. */
function apiValidateAndNormalizeForecastItems($forecastItems): array
{
    if (!is_array($forecastItems) || !$forecastItems) {
        throw new ApiEndpointException(502, "OpenWeather returned incomplete forecast data.");
    }

    $forecastValidationTime = time();

    foreach ($forecastItems as $forecastIndex => $forecastItem) {
        if (!is_array($forecastItem)) {
            throw new ApiEndpointException(502, "OpenWeather returned incomplete forecast data.");
        }

        $forecastMain = $forecastItem["main"] ?? null;
        $forecastWeather = $forecastItem["weather"] ?? null;
        $forecastWeatherEntry = is_array($forecastWeather) && isset($forecastWeather[0])
            ? $forecastWeather[0]
            : null;
        $forecastRain = $forecastItem["rain"] ?? null;

        if (
            !is_string($forecastItem["dt_txt"] ?? null) ||
            !apiIsValidForecastDateTime($forecastItem["dt_txt"]) ||
            !apiIsReasonableForecastTimestamp($forecastItem["dt"] ?? null, $forecastValidationTime) ||
            !is_array($forecastMain) ||
            !apiIsFiniteNumeric($forecastMain["temp"] ?? null) ||
            !is_array($forecastWeather) ||
            !isset($forecastWeather[0]) ||
            !is_array($forecastWeatherEntry) ||
            !is_string($forecastWeatherEntry["main"] ?? null) ||
            trim($forecastWeatherEntry["main"]) === "" ||
            !apiOptionalNumericIsValid($forecastMain, "temp_max") ||
            !apiOptionalNumericIsValid($forecastMain, "temp_min") ||
            !apiOptionalStringIsValid($forecastWeatherEntry, "description") ||
            !apiOptionalNumericInRangeIsValid($forecastItem, "pop", 0, 1) ||
            ($forecastRain !== null && !is_array($forecastRain)) ||
            (is_array($forecastRain) &&
                !apiOptionalNumericInRangeIsValid($forecastRain, "3h", 0, PHP_FLOAT_MAX))
        ) {
            throw new ApiEndpointException(502, "OpenWeather returned incomplete forecast data.");
        }

        $forecastTimestamp = (int) ($forecastItem["dt"] + 0);

        if (gmdate('Y-m-d H:i:s', $forecastTimestamp) !== $forecastItem["dt_txt"]) {
            throw new ApiEndpointException(502, "OpenWeather returned incomplete forecast data.");
        }

        // Normalize accepted numeric strings before caching or passing them to builders.
        $forecastItems[$forecastIndex]["dt"] = $forecastTimestamp;
        $forecastItems[$forecastIndex]["main"]["temp"] = $forecastMain["temp"] + 0;

        foreach (["temp_max", "temp_min"] as $temperatureKey) {
            if (array_key_exists($temperatureKey, $forecastMain) && $forecastMain[$temperatureKey] !== null) {
                $forecastItems[$forecastIndex]["main"][$temperatureKey] = $forecastMain[$temperatureKey] + 0;
            }
        }

        // OpenWeather probability is a fraction; validate it before caching.
        if (array_key_exists("pop", $forecastItem) && $forecastItem["pop"] !== null) {
            $forecastItems[$forecastIndex]["pop"] = (float) $forecastItem["pop"];
        }

        // Normalize provider rain volume without replacing an omitted value with zero.
        if (
            is_array($forecastRain) &&
            array_key_exists("3h", $forecastRain) &&
            $forecastRain["3h"] !== null
        ) {
            $forecastItems[$forecastIndex]["rain"]["3h"] = (float) $forecastRain["3h"];
        }
    }

    return $forecastItems;
}

/**
 * Read a validated cache entry or refresh it while holding a lease.
 * Provider work begins only after a lease is acquired, and every error path
 * releases that lease before the endpoint sends its terminating response.
 */
function apiWeatherDataFromCacheOrProvider(
    PDO $pdo,
    string $cacheType,
    string $cacheKey,
    callable $fetchProviderData,
    callable $validateData
): array {
    $cachedData = climaWeatherCacheGet($pdo, $cacheKey);

    if ($cachedData !== null) {
        return $validateData($cachedData);
    }

    $leaseToken = climaWeatherCacheAcquireRefreshLease($pdo, $cacheKey, $cacheType);

    if ($leaseToken === null) {
        // A different request may have filled the cache after the first lookup.
        // Recheck briefly; never call OpenWeather without owning the refresh lease.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            usleep(100000);
            $cachedData = climaWeatherCacheGet($pdo, $cacheKey);

            if ($cachedData !== null) {
                return $validateData($cachedData);
            }
        }

        throw new ApiEndpointException(503, "Weather data is being refreshed. Please try again.");
    }

    try {
        $providerData = $fetchProviderData();

        if (!is_array($providerData)) {
            throw new ApiEndpointException(502, "OpenWeather returned an invalid response.");
        }

        $validatedData = $validateData($providerData);

        // Check encoding before storage so malformed provider text is reported as 502,
        // rather than being mistaken for a database protection failure.
        if (json_encode($validatedData) === false) {
            throw new ApiEndpointException(502, "OpenWeather returned an invalid response.");
        }

        $ttlSeconds = climaWeatherCacheTtlSeconds($cacheType);
        climaWeatherCacheStore(
            $pdo,
            $cacheKey,
            $cacheType,
            $validatedData,
            $ttlSeconds,
            $leaseToken,
            false
        );

        $leaseToken = null;

        return $validatedData;
    } catch (Throwable $error) {
        // The existing JSON error function calls exit(), so release before it is reached.
        $tokenToRelease = $leaseToken;
        $leaseToken = null;

        if ($tokenToRelease !== null) {
            try {
                climaWeatherCacheReleaseRefreshLease($pdo, $cacheKey, $tokenToRelease);
            } catch (Throwable $releaseError) {
                throw new ClimaApiProtectionException(
                    'Weather cache storage is unavailable.',
                    0,
                    $releaseError
                );
            }
        }

        throw $error;
    }
}

$configPath = __DIR__ . '/config.php';

if (!file_exists($configPath)) {
    apiJsonError(500, "OpenWeather is not configured.");
}

require_once $configPath;

if (!defined('OPENWEATHER_API_KEY') || OPENWEATHER_API_KEY === '' || OPENWEATHER_API_KEY === 'your_api_key_here') {
    apiJsonError(500, "OpenWeather is not configured.");
}

foreach (["city", "lat", "lon"] as $parameter) {
    if (array_key_exists($parameter, $_GET) && !is_string($_GET[$parameter])) {
        apiJsonError(400, "Query parameters must be single text values.");
    }
}

$city = trim($_GET["city"] ?? "");
$lat = trim($_GET["lat"] ?? "");
$lon = trim($_GET["lon"] ?? "");
$hasCoordinates = $lat !== "" || $lon !== "";

if ($hasCoordinates) {
    $latitude = filter_var($lat, FILTER_VALIDATE_FLOAT);
    $longitude = filter_var($lon, FILTER_VALIDATE_FLOAT);

    if (
        $latitude === false ||
        $longitude === false ||
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {
        apiJsonError(400, "Please provide a valid latitude and longitude.");
    }

    $weatherQuery = "lat=" . urlencode((string) $latitude) . "&lon=" . urlencode((string) $longitude);
} else {
    if ($city === "") {
        apiJsonError(400, "City is required.");
    }

    if (mb_strlen($city) > 60 || !preg_match("/^[\p{L}\p{M}\p{Zs}.'’-]+$/u", $city)) {
        apiJsonError(400, "Please enter a valid city name.");
    }

    $weatherQuery = "q=" . urlencode($city);
}

$protectionPdo = null;

try {
    $identity = climaResolveRequestIdentity();
    $protectionPdo = climaGetProtectionPdo();
    $rateLimitRules = climaRateLimitRulesForRequest('weather', $identity);

    // Count every valid request before looking in cache, so a cache hit cannot bypass limits.
    if (!climaRateLimitConsume($protectionPdo, $rateLimitRules)) {
        apiJsonError(429, "Too many weather requests. Please try again later.");
    }
} catch (ClimaApiProtectionException $error) {
    apiJsonError(503, "Weather protection is temporarily unavailable.");
} catch (Throwable $error) {
    apiJsonError(503, "Weather protection is temporarily unavailable.");
}

// Keep the API credential in the upstream URL only; it is never part of a cache key.
$apiKey = OPENWEATHER_API_KEY;
$currentUrl = "https://api.openweathermap.org/data/2.5/weather?" . $weatherQuery . "&appid=" . urlencode($apiKey) . "&units=metric";
$forecastUrl = "https://api.openweathermap.org/data/2.5/forecast?" . $weatherQuery . "&appid=" . urlencode($apiKey) . "&units=metric";

// The HMAC key hides city and coordinate values in the database. The shared
// request parameters keep equivalent provider requests in the same cache entry.
$cacheParameters = [
    'weather_query' => $weatherQuery,
    'units' => 'metric',
];

try {
    $currentCacheKey = climaBuildWeatherCacheKey('current_weather', $cacheParameters);
    $forecastCacheKey = climaBuildWeatherCacheKey('forecast', $cacheParameters);

    $currentData = apiWeatherDataFromCacheOrProvider(
        $protectionPdo,
        'current_weather',
        $currentCacheKey,
        static function () use ($currentUrl): array {
            return validateOpenWeatherStatus(requestOpenWeather($currentUrl));
        },
        static function (array $data) use ($city): array {
            return apiValidateCurrentWeatherData($data, $city);
        }
    );

    $forecastItems = apiWeatherDataFromCacheOrProvider(
        $protectionPdo,
        'forecast',
        $forecastCacheKey,
        static function () use ($forecastUrl): array {
            $data = validateOpenWeatherStatus(requestOpenWeather($forecastUrl));
            $items = $data['list'] ?? null;

            if (!is_array($items)) {
                throw new ApiEndpointException(502, "OpenWeather returned incomplete forecast data.");
            }

            return $items;
        },
        'apiValidateAndNormalizeForecastItems'
    );
} catch (ApiEndpointException $error) {
    apiJsonError($error->httpStatus, $error->getMessage());
} catch (ClimaApiProtectionException $error) {
    apiJsonError(503, "Weather protection is temporarily unavailable.");
} catch (Throwable $error) {
    apiJsonError(500, "The weather request could not be completed.");
}

$currentMain = $currentData["main"];
$currentWeatherEntry = $currentData["weather"][0];
$currentSystem = $currentData["sys"];
$currentWind = $currentData["wind"] ?? [];
$currentClouds = $currentData["clouds"] ?? [];
$currentCity = $currentData["name"] ?? $city;
$timezoneOffsetValue = apiOptionalNumericValue($currentData, "timezone", null);
$timezoneOffset = $timezoneOffsetValue === null ? null : (int) $timezoneOffsetValue;

$forecast = buildDailyForecast($forecastItems);
$hourly = buildHourlyForecast($forecastItems);
$dailyForecast = apiBuildLocalDailyForecast($forecastItems, $timezoneOffset);
$todayGlance = $timezoneOffset === null
    ? []
    : buildTodayGlance($forecastItems, $timezoneOffset);

// Both forecast probability fields use percentage values from 0 to 100; null means unreported.

/*
3. Final response sent to JavaScript
*/
$responsePayload = [
    "city" => $currentCity,
    "country" => getCountryName($currentSystem["country"]),
    "temperature" => round((float) $currentMain["temp"]),
    "highTemp" => isset($currentMain["temp_max"]) ? round((float) $currentMain["temp_max"]) : null,
    "lowTemp" => isset($currentMain["temp_min"]) ? round((float) $currentMain["temp_min"]) : null,
    "feelsLike" => isset($currentMain["feels_like"]) ? round((float) $currentMain["feels_like"]) : null,
    "humidity" => apiOptionalNumericValue($currentMain, "humidity", null),
    "windSpeed" => isset($currentWind["speed"]) ? round((float) $currentWind["speed"], 1) : null,
    "condition" => $currentWeatherEntry["main"],
    "description" => apiOptionalStringValue($currentWeatherEntry, "description", "Unknown"),
    "clouds" => apiOptionalNumericValue($currentClouds, "all", null),
    "visibility" => apiOptionalNumericValue($currentData, "visibility", null),
    "sunrise" => apiOptionalNumericValue($currentSystem, "sunrise", null),
    "sunset" => apiOptionalNumericValue($currentSystem, "sunset", null),
    "timezoneOffset" => $timezoneOffset,
    "todayGlance" => $todayGlance,
    "forecast" => $forecast,
    "hourly" => $hourly,
    "dailyForecast" => $dailyForecast
];

$encodedResponse = json_encode($responsePayload);

if ($encodedResponse === false) {
    apiJsonError(502, "OpenWeather returned an invalid response.");
}

echo $encodedResponse;

function buildDailyForecast(array $items): array
{
    $daily = [];

    foreach ($items as $item) {
        if (!isset($item["dt_txt"])) {
            continue;
        }

        $date = substr($item["dt_txt"], 0, 10);
        $hour = substr($item["dt_txt"], 11, 8);

        if (!isset($daily[$date])) {
            $daily[$date] = [
                "date" => $date,
                "temp" => round($item["main"]["temp"] ?? 0),
                "highTemp" => round($item["main"]["temp_max"] ?? 0),
                "lowTemp" => round($item["main"]["temp_min"] ?? 0),
                "condition" => $item["weather"][0]["main"] ?? "Unknown",
                "description" => $item["weather"][0]["description"] ?? "Unknown",
                "priority" => 99
            ];
        }

        /*
          Prefer forecast around 12:00 because it represents daytime better.
          If 12:00 is not available for that day, keep the first available value.
        */
        $priority = abs((int) substr($hour, 0, 2) - 12);

        if ($priority < $daily[$date]["priority"]) {
            $daily[$date] = [
                "date" => $date,
                "temp" => round($item["main"]["temp"] ?? 0),
                "highTemp" => round($item["main"]["temp_max"] ?? 0),
                "lowTemp" => round($item["main"]["temp_min"] ?? 0),
                "condition" => $item["weather"][0]["main"] ?? "Unknown",
                "description" => $item["weather"][0]["description"] ?? "Unknown",
                "priority" => $priority
            ];
        }
    }

    $result = array_values($daily);

    foreach ($result as &$day) {
        unset($day["priority"]);
    }

    return array_slice($result, 0, 7);
}

function buildHourlyForecast(array $items): array
{
    $hourly = [];

    foreach (array_slice($items, 0, 6) as $item) {
        $hourly[] = [
            "dt" => $item["dt"] ?? null,
            "time" => $item["dt_txt"] ?? "",
            "temp" => round($item["main"]["temp"] ?? 0),
            "condition" => $item["weather"][0]["main"] ?? "Unknown",
            "description" => $item["weather"][0]["description"] ?? "Unknown",
            // Probability is exposed as a 0–100 percentage; missing remains null.
            "precipitationProbability" => apiForecastProbabilityPercent($item)
        ];
    }

    return $hourly;
}

function apiForecastProbabilityPercent(array $item): ?int
{
    if (!array_key_exists("pop", $item) || $item["pop"] === null) {
        return null;
    }

    return (int) round((float) $item["pop"] * 100);
}

function apiBuildLocalDailyForecast(array $items, ?int $timezoneOffset): array
{
    if ($timezoneOffset === null) {
        return [];
    }

    $dailyForecast = climaAggregateDailyForecast($items, $timezoneOffset);

    foreach ($dailyForecast as &$day) {
        // The shared helper uses pop internally; the API documents percentages explicitly.
        $day["precipitationProbability"] = array_key_exists("pop", $day)
            ? $day["pop"]
            : null;
        unset($day["pop"]);
    }
    unset($day);

    return $dailyForecast;
}

function getCountryName(string $code): string
{
    $code = strtoupper($code);

    $countries = [
        "LT" => "Lithuania",
        "FR" => "France",
        "GB" => "United Kingdom",
        "US" => "United States",
        "DE" => "Germany",
        "JP" => "Japan",
        "RU" => "Russia",
        "NL" => "Netherlands",
        "BE" => "Belgium",
        "PL" => "Poland",
        "CM" => "Cameroon",
        "AU" => "Australia",
        "CN" => "China",
        "ES" => "Spain",
        "IT" => "Italy",
        "CA" => "Canada",
        "AE" => "United Arab Emirates",
        "SE" => "Sweden",
        "NO" => "Norway",
        "DK" => "Denmark",
        "PT" => "Portugal",
        "LV" => "Latvia",
        "EE" => "Estonia",
        "FI" => "Finland"
    ];

    return $countries[$code] ?? $code;
}
function buildTodayGlance(array $items, int $timezoneOffset): array
{
    $today = gmdate('Y-m-d', time() + $timezoneOffset);
    $currentHour = (int) gmdate('G', time() + $timezoneOffset);

    $periods = [
        ['period' => 'Morning', 'start' => 6, 'end' => 12, 'target' => 9],
        ['period' => 'Afternoon', 'start' => 12, 'end' => 18, 'target' => 15],
        ['period' => 'Evening', 'start' => 18, 'end' => 21, 'target' => 19.5],
        ['period' => 'Night', 'start' => 21, 'end' => 24, 'target' => 22.5],
    ];

    $result = [];

    foreach ($periods as $period) {
        $bestItem = null;
        $bestDistance = INF;

        foreach ($items as $item) {
            $timestamp = (int) ($item['dt'] ?? 0);

            if ($timestamp <= 0 || !isset($item['main']['temp'])) {
                continue;
            }

            $localTimestamp = $timestamp + $timezoneOffset;
            $forecastDate = gmdate('Y-m-d', $localTimestamp);
            $hour = (int) gmdate('G', $localTimestamp);
            $minute = (int) gmdate('i', $localTimestamp);
            $forecastHour = $hour + ($minute / 60);
            $targetHour = $period['target'];

            if ($forecastDate === $today) {
                if ($forecastHour < $period['start'] || $forecastHour >= $period['end']) {
                    continue;
                }
            } elseif (
                $period['period'] === 'Night'
                && $currentHour >= 21
                && $forecastDate === gmdate('Y-m-d', time() + $timezoneOffset + 86400)
                && $hour < 6
            ) {
                // After 9 PM, early tomorrow morning is part of tonight.
                $forecastHour += 24;
                $targetHour = 27;
            } else {
                continue;
            }

            $distance = abs($forecastHour - $targetHour);

            if ($distance < $bestDistance) {
                $bestItem = $item;
                $bestDistance = $distance;
            }
        }

        $result[] = [
            'period' => $period['period'],
            'temperature' => $bestItem === null
                ? null
                : round((float) $bestItem['main']['temp']),
            'condition' => $bestItem['weather'][0]['main'] ?? null,
            'description' => $bestItem['weather'][0]['description'] ?? null,
        ];
    }

    return $result;
}
