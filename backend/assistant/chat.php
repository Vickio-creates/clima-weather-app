<?php

/**
 * Clima Weather Assistant — Main Chat Endpoint
 * ============================================
 * Authenticated POST endpoint processing conversational weather inquiries.
 *
 * Architecture & Security:
 * 1. Requires valid PHP session and enforces fail-closed rate-limit protection.
 * 2. Resolves location following strict precedence:
 *    - Active location (from dashboard search or GPS in the current session) takes precedence.
 *    - Followed by the genuinely saved primary location in MySQL user_profiles.default_location.
 *    - If neither exists, flags location as unavailable. Never silently falls back to a hardcoded city.
 * 3. Retrieves verified, unexpired weather data from the existing weather_api_cache
 *    using the identical HMAC cache-key specification as api.php.
 * 4. Extracts forecast intervals as a flat list and aggregates them using
 *    backend/helpers/weather_forecast.php with the timezone offset from current weather.
 * 5. Passes recent prompts and bounded stored weather context to Python for follow-ups.
 * 6. Invokes backend/python/assistant_engine.py with strict timeout and pipe management.
 * 7. Records user prompt, weather snapshot, and assistant response in chat_history.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

// Load existing helpers and configuration
require_once __DIR__ . '/../helpers/response.php';
climaApplyNoStoreHeaders();
require_once __DIR__ . '/../helpers/user.php';
require_once __DIR__ . '/../helpers/auth_security.php';
require_once __DIR__ . '/../helpers/api_rate_limits.php';
require_once __DIR__ . '/../helpers/assistant_python.php';
require_once __DIR__ . '/../helpers/weather_api_cache.php';
require_once __DIR__ . '/../helpers/weather_forecast.php';
require_once __DIR__ . '/../helpers/location_display.php';
require_once __DIR__ . '/../helpers/assistant_recommendation_cards.php';
require_once __DIR__ . '/../config/dbconnection.php';

function assistantJsonError(int $status, string $message): void
{
    http_response_code($status);
    climaApplyNoStoreHeaders();
    echo json_encode(['success' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}
try {
    // -------------------------------------------------------------
    // 1. REQUEST BOUNDARY & SESSION AUTHENTICATION
    // -------------------------------------------------------------
    climaAuthValidateRequestMetadata($_SERVER);
    startClimaSession();
    $userId = requireLoggedInUserId();

    $pdo = getPDO();

    // -------------------------------------------------------------
    // 2. RATE LIMITING (FAIL-CLOSED)
    // -------------------------------------------------------------
    try {
        $identity = climaResolveRequestIdentity();
        $protectionPdo = climaGetProtectionPdo();

        $assistantRateRules = [
            [
                'scope' => 'assistant_chat_user',
                'bucket_key' => $identity['principal_key'],
                'limit' => 30,
                'window_seconds' => 60,
            ],
            [
                'scope' => 'assistant_chat_ip',
                'bucket_key' => $identity['ip_key'],
                'limit' => 60,
                'window_seconds' => 60,
            ],
        ];

        if (!climaRateLimitConsume($protectionPdo, $assistantRateRules)) {
            assistantJsonError(429, 'Too many assistant requests. Please wait a moment before asking another question.');
        }
    } catch (ClimaApiProtectionException $protectionError) {
        // Enforce fail-closed security: if protection storage/HMAC is unavailable, reject request
        climaAuthLogFailure('assistant_rate_limit', $protectionError);
        assistantJsonError(503, 'Weather assistant protection is temporarily unavailable.');
    } catch (Throwable $protectionError) {
        climaAuthLogFailure('assistant_protection', $protectionError);
        assistantJsonError(503, 'Weather assistant protection is temporarily unavailable.');
    }

    // -------------------------------------------------------------
    // 3. INPUT VALIDATION
    // -------------------------------------------------------------
    $inputData = climaAuthReadRequestBody();
    $rawPrompt = $inputData['message'] ?? ($inputData['prompt'] ?? '');

    if (!is_string($rawPrompt)) {
        assistantJsonError(400, 'Invalid question format.');
    }

    $prompt = trim($rawPrompt);

    if ($prompt === '') {
        assistantJsonError(400, 'Please enter a question for the Weather Assistant.');
    }

    if (mb_strlen($prompt) > 500) {
        assistantJsonError(400, 'Questions must be 500 characters or fewer.');
    }

    // -------------------------------------------------------------
    // 4. USER PROFILE & LOCATION RESOLUTION (STRICT PRECEDENCE)
    // -------------------------------------------------------------
    $user = fetchUserPayload($pdo, $userId);
    if (!$user) {
        assistantJsonError(404, 'User profile could not be loaded.');
    }

    // Read the stored location directly so an empty onboarding value stays empty.
    $profileStmt = $pdo->prepare(
        'SELECT default_location FROM user_profiles WHERE user_id = ? LIMIT 1'
    );
    $profileStmt->execute([$userId]);
    $profileRow = $profileStmt->fetch(PDO::FETCH_ASSOC);
    $savedLocation = is_array($profileRow) && isset($profileRow['default_location']) && is_string($profileRow['default_location'])
        ? trim($profileRow['default_location'])
        : '';

    // The client sends the same canonical city as the weather panel, plus a
    // separate display name so country information does not alter the cache key.
    $rawActiveLocation = $inputData['location'] ?? ($inputData['activeLocation'] ?? '');
    $activeLocation = is_string($rawActiveLocation) ? trim($rawActiveLocation) : '';
    $rawLocationDisplay = $inputData['location_display'] ?? '';
    $activeLocationDisplay = is_string($rawLocationDisplay) ? trim($rawLocationDisplay) : '';
    $locationSource = is_string($inputData['location_source'] ?? null)
        ? $inputData['location_source']
        : '';
    $activeLocationUnavailable = ($inputData['active_location_unavailable'] ?? false) === true;
    $explicitActiveSelection = $locationSource === 'active' || $activeLocationUnavailable;
    try {
        $gpsCoordinates = assistantReadGpsCoordinates(
            $inputData,
            $locationSource,
            $activeLocationUnavailable
        );
    } catch (InvalidArgumentException $coordinateError) {
        assistantJsonError(400, 'A GPS location requires a valid latitude and longitude pair.');
    }

    $targetLocation = '';
    $targetCity = '';
    $isActiveLocation = false;
    $locationAvailable = false;

    if ($activeLocationUnavailable) {
        // An explicit GPS selection without a usable city is unavailable; it
        // must not be replaced with a different saved profile location.
        if (
            $activeLocationDisplay !== '' &&
            preg_match('/^[\p{L}\p{M}\p{Zs}.\'’‘\p{Pd},]+$/u', $activeLocationDisplay)
        ) {
            $targetLocation = $activeLocationDisplay;
        }
        $isActiveLocation = true;
    } elseif ($gpsCoordinates !== null) {
        // Valid active GPS coordinates take priority over a city in the same request.
        $cityParts = explode(',', $activeLocation);
        $candidateCity = trim($cityParts[0]);
        $hasValidActiveCity = $candidateCity !== '' &&
            preg_match('/^[\p{L}\p{M}\p{Zs}.\'’‘\p{Pd}]+$/u', $candidateCity);
        $targetCity = $hasValidActiveCity ? $candidateCity : 'Current location';
        $displayParts = explode(',', $activeLocationDisplay);
        $displayCity = trim($displayParts[0]);

        $hasValidDisplay =
            $activeLocationDisplay !== '' &&
            preg_match('/^[\p{L}\p{M}\p{Zs}.\'’‘\p{Pd},]+$/u', $activeLocationDisplay) &&
            (!$hasValidActiveCity || $displayCity === $candidateCity);
        $targetLocation = $hasValidDisplay
            ? $activeLocationDisplay
            : ($hasValidActiveCity ? $activeLocation : 'Current location');
        $locationAvailable = true;
        $isActiveLocation = true;
    } elseif (
        $activeLocation !== '' &&
        preg_match('/^[\p{L}\p{M}\p{Zs}.\'’‘\p{Pd},]+$/u', $activeLocation)
    ) {
        $cityParts = explode(',', $activeLocation);
        $targetCity = trim($cityParts[0]);
        $displayParts = explode(',', $activeLocationDisplay);
        $displayCity = trim($displayParts[0]);
        $hasValidDisplay =
            $activeLocationDisplay !== '' &&
            preg_match('/^[\p{L}\p{M}\p{Zs}.\'’‘\p{Pd},]+$/u', $activeLocationDisplay) &&
            $displayCity === $targetCity;

        $targetLocation = $hasValidDisplay ? $activeLocationDisplay : $activeLocation;
        $locationAvailable = $targetCity !== '';
        $isActiveLocation = $locationSource !== 'profile';
    } elseif ($explicitActiveSelection) {
        // Invalid active input is not the same as an absent selection.
        if (
            $activeLocationDisplay !== '' &&
            preg_match('/^[\p{L}\p{M}\p{Zs}.\'’‘\p{Pd},]+$/u', $activeLocationDisplay)
        ) {
            $targetLocation = $activeLocationDisplay;
        }
        $isActiveLocation = true;
    } elseif ($savedLocation !== '') {
        // Fall back to the genuinely saved primary location from the database
        $targetLocation = $savedLocation;
        $savedLocationParts = explode(',', $savedLocation);
        $targetCity = trim($savedLocationParts[0]);
        $locationAvailable = $targetCity !== '';
        $isActiveLocation = false;
    }

    // An absent or unresolved location stays unavailable; no city is invented.

    // -------------------------------------------------------------
    // 5. OBTAIN TRUSTED WEATHER DATA (REUSING EXISTING CACHE PIPELINE)
    // -------------------------------------------------------------
    $weatherPayload = ['available' => false];
    $forecastPayload = [];
    $locationLocalDate = null;
    $requestCity = $targetCity;

    if ($locationAvailable) {
        $trustedData = assistantResolveTrustedWeather(
            $pdo,
            $requestCity,
            $gpsCoordinates['lat'] ?? null,
            $gpsCoordinates['lon'] ?? null
        );
        if ($trustedData['available'] === true) {
            $weatherPayload = $trustedData['current'];
            $forecastPayload = $trustedData['forecast'];
            $locationLocalDate = $trustedData['locationLocalDate'] ?? null;
            // The request has already used its original city or GPS coordinates; this only normalizes conversational display metadata.
            $displayLocation = climaCanonicalizeWeatherLocation(
                $requestCity,
                $targetLocation,
                $trustedData['canonicalCity'] ?? null
            );
            $targetCity = $displayLocation['city'];
            $targetLocation = $displayLocation['display'];
        }
    }

    // -------------------------------------------------------------
    // 6. RETRIEVE RECENT CHAT HISTORY (FOR CONTEXT & FOLLOW-UPS)
    // -------------------------------------------------------------
    $historyStmt = $pdo->prepare(
        'SELECT user_prompt, assistant_response, weather_context
         FROM chat_history
         WHERE user_id = ?
         ORDER BY created_at DESC, id DESC
         LIMIT 5'
    );
    $historyStmt->execute([$userId]);
    $recentRows = array_reverse($historyStmt->fetchAll(PDO::FETCH_ASSOC));

    $recentExchanges = [];
    foreach ($recentRows as $r) {
        $exchange = [
            'prompt' => $r['user_prompt'],
            'response' => $r['assistant_response'],
        ];
        $storedContext = null;
        if (is_string($r['weather_context'] ?? null) && strlen($r['weather_context']) <= 32768) {
            $decodedContext = json_decode($r['weather_context'], true);
            if (is_array($decodedContext)) {
                $storedContext = climaAssistantSanitizeHistoricalWeatherContext($decodedContext, true);
            }
        }
        if ($storedContext !== null) {
            $exchange['weather_context'] = $storedContext;
        }
        $recentExchanges[] = $exchange;
    }

    // -------------------------------------------------------------
    // 7. INVOKE PYTHON CONVERSATIONAL ENGINE
    // -------------------------------------------------------------
    $pythonPayload = [
        'prompt' => $prompt,
        'location' => [
            'available' => $locationAvailable,
            'city' => $targetCity,
            'display' => $targetLocation,
            'is_active' => $isActiveLocation,
        ],
        'weather' => $weatherPayload,
        'forecast' => $forecastPayload,
        'locationLocalDate' => $locationLocalDate,
        'user' => [
            'name' => $user['name'] ?? 'User',
            'activity' => $user['activity'] ?? '',
            'preferences' => [
                'assistantTone' => $user['preferences']['assistantTone'] ?? [],
                'weatherSensitivities' => $user['preferences']['weatherSensitivities'] ?? [],
                'clothingStyle' => $user['preferences']['clothingStyle'] ?? [],
                'activities' => $user['preferences']['activities'] ?? [],
                'weatherFocus' => $user['preferences']['weatherFocus'] ?? [],
            ],
        ],
        'history' => $recentExchanges,
    ];

    $assistantResult = runPythonAssistantEngine($pythonPayload, 5);

    $assistantReply = $assistantResult['reply'] ?? 'I could not generate an answer right now.';
    $detectedIntent = $assistantResult['intent'] ?? 'general';
    // Treat cards as optional presentation metadata; an invalid card cannot invalidate a valid reply.
    $recommendationCards = climaAssistantValidateRecommendationCards(
        $assistantResult['recommendation_cards'] ?? null,
        $targetCity,
        $targetLocation,
        ($weatherPayload['available'] ?? false) === true,
        $locationLocalDate,
        $forecastPayload
    );
    $weatherSummary = climaAssistantValidateWeatherSummary(
        $assistantResult['weather_summary'] ?? null,
        $targetCity !== '' ? $targetCity : null,
        $targetLocation !== '' ? $targetLocation : null,
        $weatherPayload,
        $locationLocalDate,
        $forecastPayload,
        true
    );

    // History metadata is optional. The endpoint keeps only known fields and reuses
    // the same validated snapshots that are returned to the current browser response.
    $rawAssistantContext = $assistantResult['assistant_context'] ?? null;
    $normalizedAssistantContext = climaAssistantSanitizeHistoricalWeatherContext([
        'assistant_context' => $rawAssistantContext,
    ]);
    $assistantContext = is_array($normalizedAssistantContext)
        ? ($normalizedAssistantContext['assistant_context'] ?? null)
        : null;
    $contextualIntent = is_string($assistantResult['intent'] ?? null)
        ? $assistantResult['intent']
        : '';
    if ($assistantContext !== null && in_array($contextualIntent, ['current_weather', 'forecast', 'rain', 'clothing', 'outdoor', 'alerts'], true)) {
        $contextLocation = $assistantContext['location'] ?? [];
        if (
            ($assistantContext['context_intent'] ?? null) !== $contextualIntent ||
            ($contextLocation['city'] ?? null) !== $targetCity ||
            ($contextLocation['display'] ?? null) !== $targetLocation
        ) {
            $assistantContext = null;
        } else {
            if ($weatherSummary !== null) {
                $assistantContext['weather_summary'] = $weatherSummary;
            } else {
                unset($assistantContext['weather_summary']);
            }
            $assistantContext['recommendation_cards'] = $recommendationCards;
        }
    }

    // -------------------------------------------------------------
    // 8. PERSIST CONVERSATION IN DATABASE
    // -------------------------------------------------------------
    $weatherSnapshot = [
        'location' => $targetLocation,
        'available' => $weatherPayload['available'] ?? false,
        'temperature' => $weatherPayload['temperature'] ?? null,
        'condition' => $weatherPayload['condition'] ?? null,
    ];
    $weatherSnapshot = climaAssistantAddCardsToWeatherContext(
        $weatherSnapshot,
        $recommendationCards
    );
    if ($weatherSummary !== null) {
        $weatherSnapshot['weather_summary'] = $weatherSummary;
    }
    if ($assistantContext !== null) {
        $weatherSnapshot['assistant_context'] = $assistantContext;
    }
    $weatherContextJson = json_encode(
        $weatherSnapshot,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if ($weatherContextJson === false) {
        throw new RuntimeException('Could not encode the Assistant weather context.');
    }

    $insertStmt = $pdo->prepare(
        'INSERT INTO chat_history (user_id, user_prompt, weather_context, assistant_response, created_at)
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
    );
    $insertStmt->execute([
        $userId,
        $prompt,
        $weatherContextJson,
        $assistantReply,
    ]);

    $insertedId = (int) $pdo->lastInsertId();

    // -------------------------------------------------------------
    // 9. RETURN JSON RESPONSE
    // -------------------------------------------------------------
    $response = climaAssistantAddCardsToPayload([
        'success' => true,
        'id' => $insertedId,
        'reply' => $assistantReply,
        'intent' => $detectedIntent,
        'location' => $targetLocation,
        'timestamp' => gmdate('Y-m-d H:i:s'),
    ], $recommendationCards);
    if ($weatherSummary !== null) {
        $response['weather_summary'] = $weatherSummary;
    }
    jsonResponse($response);

} catch (ClimaAuthRequestException $error) {
    assistantJsonError($error->httpStatus, $error->getMessage());
} catch (Throwable $error) {
    climaAuthLogFailure('assistant_chat', $error);
    assistantJsonError(500, 'The Weather Assistant encountered an error. Please try again.');
}


// =====================================================================
// HELPER FUNCTIONS
// =====================================================================

/**
 * Normalize one coordinate using the same numeric and range rules as api.php.
 * Accepting only JSON numbers or numeric strings prevents arrays and booleans
 * from being converted into plausible but unintended coordinates.
 */
function assistantNormalizeCoordinate($value, float $minimum, float $maximum): ?float
{
    if (
        !is_int($value) &&
        !is_float($value) &&
        !is_string($value)
    ) {
        return null;
    }

    $coordinateText = is_string($value) ? trim($value) : (string) $value;
    if ($coordinateText === '') {
        return null;
    }

    $validated = filter_var($coordinateText, FILTER_VALIDATE_FLOAT);
    if ($validated === false) {
        return null;
    }

    $coordinate = (float) $validated;
    return is_finite($coordinate) && $coordinate >= $minimum && $coordinate <= $maximum
        ? $coordinate
        : null;
}

/**
 * Return a validated active GPS pair, or null when the request is city based.
 * A partial or non-active pair is rejected so it cannot trigger profile fallback.
 */
function assistantReadGpsCoordinates(
    array $inputData,
    string $locationSource,
    bool $activeLocationUnavailable
): ?array {
    $hasLatitude = array_key_exists('lat', $inputData);
    $hasLongitude = array_key_exists('lon', $inputData);
    $hasAnyCoordinates = $hasLatitude || $hasLongitude;

    if (!$hasAnyCoordinates) {
        return null;
    }

    if (
        !$hasLatitude ||
        !$hasLongitude ||
        $locationSource !== 'active' ||
        $activeLocationUnavailable
    ) {
        throw new InvalidArgumentException('GPS coordinates must be supplied as a valid active pair.');
    }

    $latitude = assistantNormalizeCoordinate($inputData['lat'], -90, 90);
    $longitude = assistantNormalizeCoordinate($inputData['lon'], -180, 180);
    if ($latitude === null || $longitude === null) {
        throw new InvalidArgumentException('GPS coordinates are invalid or outside the geographic range.');
    }

    return ['lat' => $latitude, 'lon' => $longitude];
}

/**
 * Convert a verified provider timezone offset into the selected location's calendar date.
 * Returning null when the offset is absent or invalid avoids treating the server's timezone as local.
 */
function assistantResolveLocationLocalDate(array $currentWeather): ?string
{
    $rawOffset = $currentWeather['timezone'] ?? null;
    if (is_bool($rawOffset) || !is_numeric($rawOffset)) {
        return null;
    }

    $offset = (float) $rawOffset;
    if (
        !is_finite($offset) ||
        floor($offset) !== $offset ||
        $offset < -86400 ||
        $offset > 86400
    ) {
        return null;
    }

    // gmdate applies the validated offset explicitly and does not use the PHP server timezone.
    $localDate = gmdate('Y-m-d', time() + (int) $offset);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $localDate, $parts)) {
        return null;
    }

    return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        ? $localDate
        : null;
}

/**
 * Retrieve verified city or GPS weather from the existing cache only.
 * The query string and HMAC cache parameters match api.php exactly.
 */
function assistantResolveTrustedWeather(
    PDO $pdo,
    string $city,
    ?float $latitude = null,
    ?float $longitude = null
): array
{
    try {
        if (($latitude === null) !== ($longitude === null)) {
            throw new InvalidArgumentException('Weather coordinates must be supplied as a pair.');
        }

        if ($latitude !== null && $longitude !== null) {
            if (
                !is_finite($latitude) ||
                !is_finite($longitude) ||
                $latitude < -90 ||
                $latitude > 90 ||
                $longitude < -180 ||
                $longitude > 180
            ) {
                throw new InvalidArgumentException('Weather coordinates are outside the geographic range.');
            }

            // Keep this query byte-for-byte compatible with api.php so both
            // endpoints derive the same current and forecast cache keys.
            $weatherQuery = 'lat=' . urlencode((string) $latitude) . '&lon=' . urlencode((string) $longitude);
        } else {
            $weatherQuery = 'q=' . urlencode($city);
        }

        $cacheParams = [
            'weather_query' => $weatherQuery,
            'units' => 'metric',
        ];

        // Consistent HMAC key derivation matching api.php lines 525-535
        $currentKey = climaBuildWeatherCacheKey('current_weather', $cacheParams);
        $forecastKey = climaBuildWeatherCacheKey('forecast', $cacheParams);

        $cachedCurrent = climaWeatherCacheGet($pdo, $currentKey);
        $cachedForecast = climaWeatherCacheGet($pdo, $forecastKey);

        if (!is_array($cachedCurrent)) {
            return ['available' => false];
        }

        $main = $cachedCurrent['main'] ?? [];
        $weatherArray = $cachedCurrent['weather'] ?? [];
        $weather0 = isset($weatherArray[0]) && is_array($weatherArray[0]) ? $weatherArray[0] : [];
        $wind = $cachedCurrent['wind'] ?? [];

        // Extract verified numerical observations without fabricating missing values
        $temp = isset($main['temp']) && is_numeric($main['temp']) ? round((float) $main['temp']) : null;
        $feelsLike = isset($main['feels_like']) && is_numeric($main['feels_like']) ? round((float) $main['feels_like']) : null;
        $humidity = isset($main['humidity']) && is_numeric($main['humidity']) ? (int) $main['humidity'] : null;
        $windSpeed = isset($wind['speed']) && is_numeric($wind['speed']) ? round((float) $wind['speed'], 1) : null;
        $condition = isset($weather0['main']) && is_string($weather0['main']) ? $weather0['main'] : null;
        $description = isset($weather0['description']) && is_string($weather0['description']) ? $weather0['description'] : null;

        $current = [
            'available' => true,
            'temperature' => $temp,
            'feelsLike' => $feelsLike,
            'condition' => $condition,
            'description' => $description,
            'humidity' => $humidity,
            'windSpeed' => $windSpeed,
        ];

        // Forecast cache in api.php is a flat list of 3-hour forecast intervals.
        // Timezone offset is read from the cached current-weather payload.
        $forecast = [];
        if (is_array($cachedForecast) && !empty($cachedForecast)) {
            $timezoneOffset = (int) ($cachedCurrent['timezone'] ?? 0);
            $forecast = climaAggregateDailyForecast($cachedForecast, $timezoneOffset);
        }

        return [
            'available' => true,
            'current' => $current,
            'forecast' => $forecast,
            'locationLocalDate' => assistantResolveLocationLocalDate($cachedCurrent),
            'canonicalCity' => is_string($cachedCurrent['name'] ?? null)
                ? trim($cachedCurrent['name'])
                : null,
        ];
    } catch (Throwable $cacheError) {
        climaAuthLogFailure('assistant_weather_cache', $cacheError);
        return ['available' => false];
    }
}
