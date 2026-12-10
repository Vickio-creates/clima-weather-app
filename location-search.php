<?php

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/backend/helpers/api_rate_limits.php';
require_once __DIR__ . '/backend/helpers/weather_api_cache.php';

/** Carry a public response status until any active cache lease is released. */
final class LocationSearchEndpointException extends RuntimeException
{
    public int $httpStatus;

    public function __construct(int $httpStatus, string $message)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
    }
}

function locationSearchError(int $status, string $message): void
{
    http_response_code($status);
    echo json_encode([
        "success" => false,
        "message" => $message,
    ]);
    exit;
}

function locationSearchNoResults(): void
{
    echo json_encode([
        "success" => true,
        "locations" => [],
    ]);
    exit;
}

/**
 * Request and validate the provider response without terminating the script.
 * Returning an exception lets the caller release a refresh lease first.
 */
function locationSearchFetchProviderRows(string $url): array
{
    if (!function_exists('curl_init')) {
        throw new LocationSearchEndpointException(502, "Could not connect to the location service right now.");
    }

    $handle = curl_init($url);

    if ($handle === false) {
        throw new LocationSearchEndpointException(502, "Could not connect to the location service right now.");
    }

    try {
        // The connect limit covers connection setup; the total limit bounds the full HTTPS exchange.
        // A ten-second request deadline leaves a wide margin inside the cache's thirty-second lease.
        $optionsSet = curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ["Accept: application/json"],
        ]);

        if (!$optionsSet) {
            throw new LocationSearchEndpointException(502, "Could not connect to the location service right now.");
        }

        $response = curl_exec($handle);
        $upstreamStatus = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    } finally {
        curl_close($handle);
    }

    if (!is_string($response)) {
        // Keep transport and timeout details private while the caller releases its lease.
        throw new LocationSearchEndpointException(502, "Could not connect to the location service right now.");
    }

    // Decode both forms so an empty JSON list can be distinguished from an object.
    $decodedResponse = json_decode($response);
    $locations = json_decode($response, true);
    $isEmptyLocationList = is_array($decodedResponse) && $decodedResponse === [];
    $providerCode = 0;
    if (is_array($locations) && array_key_exists("cod", $locations)) {
        $codeValue = $locations["cod"];

        if (is_int($codeValue)) {
            $providerCode = $codeValue;
        } elseif (is_string($codeValue) && preg_match('/^\d{3}$/D', $codeValue)) {
            $providerCode = (int) $codeValue;
        } else {
            throw new LocationSearchEndpointException(502, "Location service returned an invalid response.");
        }
    }

    if ($upstreamStatus === 404 && $isEmptyLocationList) {
        return [];
    }

    if ($upstreamStatus === 404) {
        throw new LocationSearchEndpointException(502, "Location service rejected the search.");
    }

    if (in_array($upstreamStatus, [401, 403], true) || in_array($providerCode, [401, 403], true)) {
        throw new LocationSearchEndpointException(502, "Location service authentication failed.");
    }

    if ($upstreamStatus === 429 || $providerCode === 429) {
        throw new LocationSearchEndpointException(503, "Location service quota is temporarily unavailable.");
    }

    if ($upstreamStatus >= 500 || $providerCode >= 500) {
        throw new LocationSearchEndpointException(502, "Location service is temporarily unavailable.");
    }

    if ($upstreamStatus < 200 || $upstreamStatus >= 300) {
        throw new LocationSearchEndpointException(502, "Location service rejected the search.");
    }

    if (!is_array($locations) || !is_array($decodedResponse)) {
        throw new LocationSearchEndpointException(502, "Location service returned an invalid response.");
    }

    // Provider error objects are not valid location lists, even with HTTP 200.
    if (isset($locations["message"]) || isset($locations["cod"])) {
        throw new LocationSearchEndpointException(502, "Location service rejected the search.");
    }

    return $locations;
}

/** Convert provider rows to the small, stable shape used by onboarding.js. */
function locationSearchBuildResult(array $providerRows, ?string $countryCode): array
{
    $results = [];
    $hasMalformedRows = false;

    foreach ($providerRows as $location) {
        if (!is_array($location)) {
            $hasMalformedRows = true;
            continue;
        }

        if (
            !isset($location["name"], $location["country"], $location["lat"], $location["lon"])
            || !is_string($location["name"])
            || trim($location["name"]) === ""
            || !is_string($location["country"])
            || trim($location["country"]) === ""
            || (array_key_exists("state", $location) && !is_string($location["state"]))
            || !is_numeric($location["lat"])
            || !is_numeric($location["lon"])
        ) {
            $hasMalformedRows = true;
            continue;
        }

        $latitude = (float) $location["lat"];
        $longitude = (float) $location["lon"];

        if (
            !is_finite($latitude) ||
            !is_finite($longitude) ||
            $latitude < -90 ||
            $latitude > 90 ||
            $longitude < -180 ||
            $longitude > 180
        ) {
            $hasMalformedRows = true;
            continue;
        }

        $locationCountry = strtoupper(trim($location["country"]));
        if (preg_match('/^[A-Z]{2}$/D', $locationCountry) !== 1) {
            $hasMalformedRows = true;
            continue;
        }

        // Apply country filtering before caching so every cache key has the same meaning.
        if ($countryCode !== null && $locationCountry !== $countryCode) {
            continue;
        }

        $results[] = [
            "name" => $location["name"],
            "country" => $locationCountry,
            "state" => $location["state"] ?? "",
            "latitude" => $latitude,
            "longitude" => $longitude,
        ];
    }

    $payload = [
        "success" => true,
        "locations" => $results,
    ];
    $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);

    if ($encodedPayload === false) {
        throw new LocationSearchEndpointException(502, "Location service returned an invalid response.");
    }

    return [
        "payload" => $payload,
        "encoded" => $encodedPayload,
        "cacheable" => !$hasMalformedRows,
        "isEmptyResult" => count($results) === 0,
    ];
}

/** Validate cached output before returning it, just as provider rows are checked. */
function locationSearchValidateCachedPayload(array $payload, ?string $countryCode): array
{
    if (
        ($payload["success"] ?? null) !== true ||
        !isset($payload["locations"]) ||
        !is_array($payload["locations"]) ||
        !array_is_list($payload["locations"])
    ) {
        throw new LocationSearchEndpointException(502, "Location service returned an invalid response.");
    }

    $results = [];

    foreach ($payload["locations"] as $location) {
        if (
            !is_array($location) ||
            !is_string($location["name"] ?? null) ||
            trim($location["name"]) === "" ||
            !is_string($location["country"] ?? null) ||
            preg_match('/^[A-Z]{2}$/D', strtoupper(trim($location["country"]))) !== 1 ||
            ($countryCode !== null && strtoupper(trim($location["country"])) !== $countryCode) ||
            !is_string($location["state"] ?? null) ||
            !locationSearchIsFiniteNumeric($location["latitude"] ?? null) ||
            !locationSearchIsFiniteNumeric($location["longitude"] ?? null)
        ) {
            throw new LocationSearchEndpointException(502, "Location service returned an invalid response.");
        }

        $latitude = (float) $location["latitude"];
        $longitude = (float) $location["longitude"];

        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            throw new LocationSearchEndpointException(502, "Location service returned an invalid response.");
        }

        $results[] = [
            "name" => $location["name"],
            "country" => strtoupper(trim($location["country"])),
            "state" => $location["state"],
            "latitude" => $latitude,
            "longitude" => $longitude,
        ];
    }

    return locationSearchBuildResultFromNormalizedRows($results);
}

/** Prepare the unchanged JSON response shape for cached normalized rows. */
function locationSearchBuildResultFromNormalizedRows(array $rows): array
{
    $payload = [
        "success" => true,
        "locations" => $rows,
    ];
    $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);

    if ($encodedPayload === false) {
        throw new LocationSearchEndpointException(502, "Location service returned an invalid response.");
    }

    return [
        "payload" => $payload,
        "encoded" => $encodedPayload,
        "cacheable" => true,
        "isEmptyResult" => count($rows) === 0,
    ];
}

/** Accept only finite cached coordinate values before range checks. */
function locationSearchIsFiniteNumeric($value): bool
{
    if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
        return false;
    }

    return is_finite((float) $value);
}

/** Read a geocoding cache entry or refresh it only while holding a lease. */
function locationSearchCacheOrRefresh(
    PDO $pdo,
    string $cacheKey,
    string $url,
    ?string $countryCode
): array {
    $cachedPayload = climaWeatherCacheGet($pdo, $cacheKey);

    if ($cachedPayload !== null) {
        return locationSearchValidateCachedPayload($cachedPayload, $countryCode);
    }

    $leaseToken = climaWeatherCacheAcquireRefreshLease($pdo, $cacheKey, 'geocoding');

    if ($leaseToken === null) {
        // Another request may be refreshing this search. Recheck briefly without duplicating it.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            usleep(100000);
            $cachedPayload = climaWeatherCacheGet($pdo, $cacheKey);

            if ($cachedPayload !== null) {
                return locationSearchValidateCachedPayload($cachedPayload, $countryCode);
            }
        }

        throw new LocationSearchEndpointException(503, "Location data is being refreshed. Please try again.");
    }

    try {
        $providerRows = locationSearchFetchProviderRows($url);
        $result = locationSearchBuildResult($providerRows, $countryCode);

        if (!$result["cacheable"]) {
            // Preserve the existing skip-invalid-rows response, but never cache malformed provider data.
            $tokenToRelease = $leaseToken;
            $leaseToken = null;
            climaWeatherCacheReleaseRefreshLease($pdo, $cacheKey, $tokenToRelease);
            return $result;
        }

        $isEmptyResult = $result["isEmptyResult"];
        $ttlSeconds = climaWeatherCacheTtlSeconds('geocoding', $isEmptyResult);
        climaWeatherCacheStore(
            $pdo,
            $cacheKey,
            'geocoding',
            $result["payload"],
            $ttlSeconds,
            $leaseToken,
            $isEmptyResult
        );

        $leaseToken = null;
        return $result;
    } catch (Throwable $error) {
        // Error helpers terminate execution, so release ownership before the caller sends one.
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

$configPath = __DIR__ . "/config.php";

if (!is_file($configPath)) {
    locationSearchError(500, "OpenWeather is not configured.");
}

require_once $configPath;

if (
    !defined("OPENWEATHER_API_KEY") ||
    empty(OPENWEATHER_API_KEY) ||
    OPENWEATHER_API_KEY === "your_api_key_here"
) {
    locationSearchError(500, "OpenWeather is not configured.");
}

// Reverse lookup is used only after an explicit user action and shares the existing geocoding cache and limit.
$hasLatitude = array_key_exists("lat", $_GET);
$hasLongitude = array_key_exists("lon", $_GET);
$isReverseLookup = $hasLatitude || $hasLongitude;
$cityValue = $_GET["city"] ?? "";
$countryValue = $_GET["country"] ?? "";

$latitude = null;
$longitude = null;
$countryCode = null;
$isShortSearch = false;

if ($isReverseLookup) {
    if (!$hasLatitude || !$hasLongitude || !is_string($cityValue) || trim($cityValue) !== "" ||
        !is_string($countryValue) || trim($countryValue) !== "") {
        locationSearchError(400, "Provide one complete coordinate pair for location lookup.");
    }

    $latitudeValue = $_GET["lat"];
    $longitudeValue = $_GET["lon"];
    if (
        !locationSearchIsFiniteNumeric($latitudeValue) ||
        !locationSearchIsFiniteNumeric($longitudeValue)
    ) {
        locationSearchError(400, "Please provide valid location coordinates.");
    }

    $latitude = (float) $latitudeValue;
    $longitude = (float) $longitudeValue;
    if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
        locationSearchError(400, "Please provide valid location coordinates.");
    }
} else {
    // Validate the browser's scalar values before opening a session or database connection.
    if (!is_string($cityValue) || !is_string($countryValue)) {
        locationSearchError(400, "City and country must be single text values.");
    }

    // Check the raw value first because trim() would otherwise remove edge control characters.
    if (
        preg_match('//u', $cityValue) !== 1 ||
        preg_match('/\p{Cc}/u', $cityValue) === 1
    ) {
        locationSearchError(400, "Please enter a valid city name.");
    }

    $city = trim($cityValue);

    // This allowlist supports Unicode city names while excluding tags, slashes and unrelated punctuation.
    if (
        mb_strlen($city) > 100 ||
        ($city !== "" && preg_match('/^[\p{L}\p{M}\p{Zs}.\'’‘\p{Pd}]+$/u', $city) !== 1) ||
        ($city !== "" && preg_match('/\p{L}/u', $city) !== 1)
    ) {
        locationSearchError(400, "Please enter a valid city name.");
    }

    $isShortSearch = $city === "" || mb_strlen($city) < 2;
    $countryCode = "";

    // Keep the original short-search behavior: country validation applies only to longer searches.
    if (!$isShortSearch) {
        $countryCode = strtoupper(trim($countryValue));

        if (!preg_match('/^[A-Z]{2}$/', $countryCode)) {
            locationSearchError(400, "A valid country code is required.");
        }
    }
}

try {
    $identity = climaResolveRequestIdentity();
    $protectionPdo = climaGetProtectionPdo();
    $rateLimitRules = climaRateLimitRulesForRequest('location_search', $identity);

    // Count valid autocomplete calls before short responses or cache hits, so neither path bypasses limits.
    if (!climaRateLimitConsume($protectionPdo, $rateLimitRules)) {
        locationSearchError(429, "Too many location searches. Please try again shortly.");
    }
} catch (ClimaApiProtectionException $error) {
    locationSearchError(503, "Location search protection is temporarily unavailable.");
} catch (Throwable $error) {
    locationSearchError(503, "Location search protection is temporarily unavailable.");
}

if ($isShortSearch) {
    locationSearchNoResults();
}

if ($isReverseLookup) {
    $url = "https://api.openweathermap.org/geo/1.0/reverse"
         . "?lat=" . rawurlencode((string) $latitude)
         . "&lon=" . rawurlencode((string) $longitude)
         . "&limit=1"
         . "&appid=" . urlencode(OPENWEATHER_API_KEY);
    $cacheParameters = [
        'latitude' => $latitude,
        'longitude' => $longitude,
        'limit' => 1,
    ];
} else {
    $query = urlencode($city . "," . $countryCode);
    $url = "https://api.openweathermap.org/geo/1.0/direct"
         . "?q=" . $query
         . "&limit=5"
         . "&appid=" . urlencode(OPENWEATHER_API_KEY);
    $cacheParameters = [
        'city' => $city,
        'country' => $countryCode,
        'limit' => 5,
    ];
}

try {
// The HMAC key keeps raw city names and GPS coordinates out of cache identifiers.
    $cacheKey = climaBuildWeatherCacheKey('geocoding', $cacheParameters);
    $result = locationSearchCacheOrRefresh($protectionPdo, $cacheKey, $url, $countryCode);
} catch (LocationSearchEndpointException $error) {
    locationSearchError($error->httpStatus, $error->getMessage());
} catch (ClimaApiProtectionException $error) {
    locationSearchError(503, "Location search protection is temporarily unavailable.");
} catch (Throwable $error) {
    locationSearchError(500, "Location search could not be completed.");
}

echo $result["encoded"];
