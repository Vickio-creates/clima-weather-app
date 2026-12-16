<?php

declare(strict_types=1);

putenv('CLIMA_RATE_LIMIT_HMAC_KEY=local-recommendation-endpoint-test-key-0001');
define('CLIMA_RECOMMENDATION_ENDPOINT_TESTING', true);
require_once __DIR__ . '/../backend/recommendations/generate.php';

$passed = 0;
$failed = 0;

function recommendationEndpointTest(bool $condition, string $name): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}\n";
    }
}

function recommendationEndpointRejects(
    callable $callback,
    string $name,
    ?int $expectedStatus = null,
    string $expectedClass = ClimaRecommendationRequestException::class
): void
{
    try {
        $callback();
        recommendationEndpointTest(false, $name);
    } catch (Throwable $error) {
        recommendationEndpointTest(
            $error instanceof $expectedClass &&
                ($expectedStatus === null || !$error instanceof ClimaRecommendationRequestException || $error->httpStatus === $expectedStatus),
            $name
        );
    }
}

$cityRequest = climaRecommendationDecodeRequest(
    '{"locationSource":"active","location":{"city":"Klaipėda"}}'
);
$gpsRequest = climaRecommendationDecodeRequest(
    '{"locationSource":"active","location":{"city":"Nantes","lat":47.2184,"lon":-1.5536}}'
);
$gpsOnlyRequest = climaRecommendationDecodeRequest(
    '{"locationSource":"active","location":{"lat":54.6872,"lon":25.2797}}'
);
$profileRequest = climaRecommendationDecodeRequest('{"locationSource":"profile"}');
recommendationEndpointTest($cityRequest['city'] === 'Klaipėda', 'Valid city identity accepts accented names');
recommendationEndpointTest(
    $gpsRequest['latitude'] === 47.2184 && $gpsRequest['longitude'] === -1.5536,
    'Valid GPS coordinates take priority while an optional city label is retained'
);
recommendationEndpointTest(
    $gpsOnlyRequest['city'] === '' && $gpsOnlyRequest['latitude'] === 54.6872,
    'Coordinate-only active locations are represented without substituting a city'
);
recommendationEndpointTest($profileRequest['source'] === 'profile', 'Profile fallback is explicitly represented');

foreach ([
    ['not-json', 400, 'Malformed JSON is rejected'],
    ['[]', 400, 'A JSON list is rejected instead of an object'],
    ['{"locationSource":"active","location":{"city":["Nantes"]}}', 422, 'Non-scalar city values are rejected'],
    ['{"locationSource":"active","location":{"city":"Nantes","lat":47.2}}', 422, 'Incomplete coordinate pairs are rejected'],
    ['{"locationSource":"active","location":{"city":"Nantes","lat":91,"lon":2}}', 422, 'Out-of-range coordinates are rejected'],
    ['{"locationSource":"active","location":{"lat":"54.6","lon":25.2}}', 422, 'Numeric-string coordinates are rejected'],
    ['{"locationSource":"active","location":{"city":"Nantes","weather":{"temperature":7}}}', 422, 'Browser weather measurements are rejected by the request contract'],
    ['{"locationSource":"active","location":{}}', 422, 'An unresolved explicit active selection is not replaced by profile location'],
    ['{"locationSource":"profile","location":{"city":"Nantes"}}', 422, 'Profile requests cannot override the authenticated saved location'],
] as [$raw, $status, $name]) {
    recommendationEndpointRejects(
        static fn () => climaRecommendationDecodeRequest($raw),
        $name,
        $status
    );
}
recommendationEndpointRejects(
    static fn () => climaRecommendationDecodeRequest(str_repeat('x', CLIMA_RECOMMENDATION_REQUEST_MAX_BYTES + 1)),
    'Oversized request bodies are rejected',
    413
);

$validServer = [
    'REQUEST_METHOD' => 'POST',
    'HTTP_ORIGIN' => 'https://clima.example.test',
    'HTTP_HOST' => 'clima.example.test',
    'HTTPS' => 'on',
    'CONTENT_TYPE' => 'application/json; charset=utf-8',
    'CONTENT_LENGTH' => '80',
    'HTTP_SEC_FETCH_SITE' => 'same-origin',
];
// Set proxy settings explicitly so these request checks stay deterministic in CI and locally.
$originalRender = getenv('RENDER');
$originalTrustedProxies = getenv('CLIMA_TRUSTED_PROXIES');
putenv('RENDER');
putenv('CLIMA_TRUSTED_PROXIES');
climaRecommendationValidateRequestMetadata($validServer);
recommendationEndpointTest(true, 'Same-origin JSON POST metadata is accepted');
foreach ([
    [array_replace($validServer, ['REQUEST_METHOD' => 'GET']), 405, 'Unsupported methods are rejected'],
    [array_replace($validServer, ['CONTENT_TYPE' => 'text/plain']), 415, 'Non-JSON content types are rejected'],
    [array_replace($validServer, ['HTTP_ORIGIN' => 'https://attacker.example']), 403, 'Cross-origin requests are rejected'],
    [array_replace($validServer, ['HTTP_SEC_FETCH_SITE' => 'same-site']), 403, 'Non-same-origin Fetch Metadata is rejected'],
    [array_replace($validServer, ['CONTENT_LENGTH' => (string) (CLIMA_RECOMMENDATION_REQUEST_MAX_BYTES + 1)]), 413, 'Declared oversized requests are rejected'],
] as [$server, $status, $name]) {
    recommendationEndpointRejects(
        static fn () => climaRecommendationValidateRequestMetadata($server),
        $name,
        $status
    );
}

putenv('RENDER=true');
$renderServer = array_replace($validServer, [
    'HTTP_ORIGIN' => 'https://clima.example.test',
    'HTTP_HOST' => 'clima.example.test',
    'HTTPS' => 'off',
    'HTTP_X_FORWARDED_PROTO' => 'https',
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_CF_CONNECTING_IP' => '198.51.100.12',
    'HTTP_X_FORWARDED_FOR' => '203.0.113.99',
]);
climaRecommendationValidateRequestMetadata($renderServer);
recommendationEndpointTest(true, 'Render HTTPS works when PHP HTTPS is off and the same-origin request has valid platform headers');

foreach ([
    [array_diff_key($renderServer, ['HTTP_CF_CONNECTING_IP' => true]), 'Missing Cloudflare identity is rejected, even when X-Forwarded-Proto is present'],
    [array_replace($renderServer, ['HTTP_CF_CONNECTING_IP' => 'not-an-ip']), 'Malformed Cloudflare client identity is rejected on Render'],
    [array_replace($renderServer, ['HTTP_X_FORWARDED_PROTO' => 'http']), 'HTTP forwarded protocol is rejected on Render'],
    [array_replace($renderServer, ['HTTP_X_FORWARDED_PROTO' => 'https, http']), 'Conflicting forwarded protocol values are rejected on Render'],
    [array_replace($renderServer, ['HTTP_ORIGIN' => 'https://attacker.example']), 'Cross-origin Render requests remain rejected'],
] as [$server, $name]) {
    recommendationEndpointRejects(
        static fn () => climaRecommendationValidateRequestMetadata($server),
        $name,
        403
    );
}

putenv('RENDER');
$localHttpServer = array_replace($validServer, [
    'HTTP_ORIGIN' => 'http://localhost:8000',
    'HTTP_HOST' => 'localhost:8000',
    'HTTPS' => 'off',
]);
unset($localHttpServer['HTTP_X_FORWARDED_PROTO'], $localHttpServer['REMOTE_ADDR'], $localHttpServer['HTTP_CF_CONNECTING_IP']);
climaRecommendationValidateRequestMetadata($localHttpServer);
recommendationEndpointTest(true, 'Same-origin local HTTP remains compatible');
putenv($originalRender === false ? 'RENDER' : 'RENDER=' . $originalRender);
putenv($originalTrustedProxies === false ? 'CLIMA_TRUSTED_PROXIES' : 'CLIMA_TRUSTED_PROXIES=' . $originalTrustedProxies);

$cityParameters = climaRecommendationCacheParameters($cityRequest);
$expectedCityParameters = ['weather_query' => 'q=' . urlencode('Klaipėda'), 'units' => 'metric'];
$cityKeyMatchesApi = climaBuildWeatherCacheKey('current_weather', $cityParameters) ===
    climaBuildWeatherCacheKey('current_weather', $expectedCityParameters);
recommendationEndpointTest($cityParameters === $expectedCityParameters && $cityKeyMatchesApi, 'City cache identity matches api.php and the existing HMAC helper');

$gpsParameters = climaRecommendationCacheParameters($gpsOnlyRequest);
$expectedGpsParameters = [
    'weather_query' => 'lat=' . urlencode((string) 54.6872) . '&lon=' . urlencode((string) 25.2797),
    'units' => 'metric',
];
recommendationEndpointTest(
    $gpsParameters === $expectedGpsParameters &&
        climaBuildWeatherCacheKey('forecast', $gpsParameters) === climaBuildWeatherCacheKey('forecast', $expectedGpsParameters),
    'Coordinate query order, PHP float normalization, units, and forecast cache key match api.php'
);

$currentCache = [
    'main' => ['temp' => 0, 'feels_like' => -2, 'humidity' => 0],
    'wind' => ['speed' => 0],
    'weather' => [['main' => 'Clouds', 'description' => 'overcast clouds']],
    'timezone' => 7200,
];
$forecastCache = [[
    'dt' => strtotime('2026-12-04T21:00:00Z'),
    'main' => ['temp' => 3, 'temp_max' => 4, 'temp_min' => 2],
    'weather' => [['main' => 'Rain', 'description' => 'light rain']],
    'pop' => 0.0,
    'rain' => ['3h' => 0.0],
]];
$expectedCurrentKey = climaBuildWeatherCacheKey('current_weather', $cityParameters);
$expectedForecastKey = climaBuildWeatherCacheKey('forecast', $cityParameters);
$cache = [
    'current_weather' => [$expectedCurrentKey => $currentCache],
    'forecast' => [$expectedForecastKey => $forecastCache],
];
$reads = [];
$reader = static function (string $type, string $key) use (&$reads, $cache): ?array {
    $reads[] = [$type, $key];
    return $cache[$type][$key] ?? null;
};
$referenceTimestamp = strtotime('2026-12-04T21:30:00Z');
$trustedWeather = climaRecommendationReadCachedWeather($reader, $cityRequest, $referenceTimestamp);
recommendationEndpointTest(
    $trustedWeather['temperature'] === 0.0 && $trustedWeather['humidity'] === 0.0 &&
        $trustedWeather['windSpeed'] === 0.0 && $trustedWeather['feelsLike'] === -2.0,
    'Server cache extraction preserves legitimate zero and negative measurements'
);
recommendationEndpointTest(
    count($reads) === 2 && $reads[0][0] === 'current_weather' && $reads[1][0] === 'forecast',
    'Current and forecast cache types are read through the shared cache identity'
);
recommendationEndpointTest(
    $trustedWeather['dailyForecast'][0]['precipitationProbability'] === 0.0 &&
        $trustedWeather['dailyForecast'][0]['rainAmount'] === 0.0 &&
        $trustedWeather['dailyForecast'][0]['date'] === '2026-12-04' &&
        $trustedWeather['localDate'] === '2026-12-04',
    'Forecast probability, zero rain, forecast date, and location-local date are preserved'
);

$utcBeforeMidnight = strtotime('2026-12-04T22:30:00Z');
$utcAfterMidnight = strtotime('2026-12-05T00:30:00Z');
$originalTimezone = date_default_timezone_get();
date_default_timezone_set('Pacific/Honolulu');
$localDatesMatchOffset =
    climaRecommendationLocalDate(7200, $utcBeforeMidnight) === '2026-12-05' &&
    climaRecommendationLocalDate(-36000, $utcAfterMidnight) === '2026-12-04';
date_default_timezone_set($originalTimezone);
recommendationEndpointTest(
    $localDatesMatchOffset,
    'Local date follows the selected location offset across UTC date boundaries'
);

$boundaryForecast = climaRecommendationBuildDailyForecast([
    [
        'dt' => strtotime('2026-12-04T23:30:00Z'),
        'main' => ['temp' => 2],
        'weather' => [['main' => 'Clouds', 'description' => 'cloudy']],
        'pop' => 0.0,
    ],
    [
        'dt' => strtotime('2026-12-05T01:00:00Z'),
        'main' => ['temp' => 1],
        'weather' => [['main' => 'Rain', 'description' => 'light rain']],
        'pop' => 0.5,
    ],
    [
        'dt' => strtotime('2026-12-05T22:30:00Z'),
        'main' => ['temp' => 0],
        'weather' => [['main' => 'Clouds', 'description' => 'cloudy']],
        'pop' => 0.0,
    ],
], 7200);
recommendationEndpointTest(
    array_column($boundaryForecast, 'date') === ['2026-12-05', '2026-12-06'] &&
        $boundaryForecast[0]['precipitationProbability'] === 50.0 &&
        $boundaryForecast[1]['precipitationProbability'] === 0.0,
    'Forecast summaries preserve each local calendar date and its valid zero probability'
);

$gpsCacheReads = [];
climaRecommendationReadCachedWeather(
    static function (string $type, string $key) use (&$gpsCacheReads, $currentCache): ?array {
        $gpsCacheReads[] = [$type, $key];
        return $type === 'current_weather' ? $currentCache : null;
    },
    $gpsRequest
);
recommendationEndpointTest(
    $gpsCacheReads[0][1] === climaBuildWeatherCacheKey(
        'current_weather',
        climaRecommendationCacheParameters($gpsRequest)
    ),
    'GPS requests read the same coordinate-based current-weather cache entry as api.php'
);

recommendationEndpointRejects(
    static fn () => climaRecommendationReadCachedWeather(static fn (): ?array => null, $cityRequest),
    'Missing or expired current cache data produces a recoverable unavailable error',
    null,
    ClimaRecommendationWeatherUnavailableException::class
);
$currentOnly = climaRecommendationReadCachedWeather(
    static fn (string $type): ?array => $type === 'current_weather' ? $currentCache : null,
    $cityRequest
);
recommendationEndpointTest($currentOnly['dailyForecast'] === null, 'A missing forecast cache remains unavailable without fabricating a forecast');
recommendationEndpointRejects(
    static fn () => climaRecommendationReadCachedWeather(
        static fn (string $type): ?array => $type === 'current_weather' ? ['main' => 'malformed'] : null,
        $cityRequest
    ),
    'Malformed current cache payloads are not used',
    null,
    ClimaRecommendationWeatherUnavailableException::class
);

$profile = [
    'id' => 55,
    'name' => 'Private Name',
    'email' => 'private@example.test',
    'location' => 'Vilnius, Lithuania',
    'bio' => 'Private profile text',
    'activity' => 'Studying',
    'preferences' => [
        'activities' => ['Walking'],
        'weatherFocus' => ['Rain Alerts'],
        'weatherSensitivities' => ['Sensitive to Cold'],
        'clothingStyle' => ['Warm'],
        'assistantTone' => ['Friendly'],
    ],
];
$pythonPayload = climaRecommendationBuildPythonPayload($trustedWeather, $profile);
recommendationEndpointTest(
    $pythonPayload['user']['preferences']['weatherSensitivities'] === ['Sensitive to Cold'] &&
        !isset($pythonPayload['user']['email'], $pythonPayload['user']['bio'], $pythonPayload['user']['location']),
    'Only saved recommendation preferences and required activity are sent to Python'
);
recommendationEndpointTest(
    climaRecommendationResolveProfileLocation($profile)['city'] === 'Vilnius',
    'Profile location is resolved from the authenticated user payload'
);
recommendationEndpointRejects(
    static fn () => climaRecommendationResolveProfileLocation(['location' => '']),
    'Blank profile location does not fall back to another city'
);

// Reproduce the observed Paris local-day summary from cached provider intervals.
$parisRequest = climaRecommendationDecodeRequest(
    '{"locationSource":"active","location":{"city":"paris"}}'
);
$parisParameters = climaRecommendationCacheParameters($parisRequest);
$parisCurrentKey = climaBuildWeatherCacheKey('current_weather', $parisParameters);
$parisForecastKey = climaBuildWeatherCacheKey('forecast', $parisParameters);
$parisCurrentCache = [
    'main' => ['temp' => 9, 'feels_like' => 9, 'humidity' => 96],
    'wind' => ['speed' => 2.1],
    'weather' => [['main' => 'Clouds', 'description' => 'overcast clouds']],
    'timezone' => 3600,
];
$parisForecastIntervals = [];
foreach ([0 => 4, 3 => 6, 6 => 8, 9 => 9, 12 => 9, 15 => 12, 18 => 10, 21 => 8] as $hour => $temperature) {
    $localTime = new DateTimeImmutable(
        sprintf('2026-12-09 %02d:00:00', $hour),
        new DateTimeZone('Europe/Paris')
    );
    $interval = [
        'dt' => $localTime->getTimestamp(),
        'main' => ['temp' => $temperature, 'temp_max' => $temperature, 'temp_min' => $temperature],
        'weather' => [['main' => 'Clouds', 'description' => 'overcast clouds']],
        'pop' => 0.29,
        'rain' => ['3h' => 0.0],
    ];
    if ($hour === 12) $interval['rain']['3h'] = 0.1;
    $parisForecastIntervals[] = $interval;
}
$parisReferenceTimestamp = (new DateTimeImmutable(
    '2026-12-09 12:00:00',
    new DateTimeZone('Europe/Paris')
))->getTimestamp();
$parisCache = [
    'current_weather' => [$parisCurrentKey => $parisCurrentCache],
    'forecast' => [$parisForecastKey => $parisForecastIntervals],
];
$parisCacheReader = static function (string $type, string $key) use ($parisCache): ?array {
    return $parisCache[$type][$key] ?? null;
};
$parisWeather = climaRecommendationReadCachedWeather(
    $parisCacheReader,
    $parisRequest,
    $parisReferenceTimestamp
);
$parisSharedDay = climaAggregateDailyForecast($parisForecastIntervals, 3600)[0];
$parisPythonDay = $parisWeather['dailyForecast'][0] ?? [];
recommendationEndpointTest(
    $parisParameters['weather_query'] === 'q=paris' &&
        $parisWeather['localDate'] === '2026-12-09' &&
        $parisPythonDay['date'] === '2026-12-09' &&
        $parisPythonDay['coverage'] === 'complete' &&
        $parisPythonDay['condition'] === 'Clouds' &&
        $parisPythonDay['precipitationProbability'] === 29.0 &&
        $parisPythonDay['rainAmount'] === 0.1 &&
        $parisSharedDay['highTemp'] === 12 &&
        $parisSharedDay['lowTemp'] === 4 &&
        $parisSharedDay['temp'] === 9,
    'Paris cache extraction preserves the observed location-local date, coverage, temperatures, probability, and rainfall'
);
$parisResult = climaRecommendationRunPython(climaRecommendationBuildPythonPayload(
    $parisWeather,
    ['activity' => 'Studying', 'preferences' => []]
));
recommendationEndpointTest(
    $parisResult['cards']['rain']['title'] === 'Rain precaution' &&
        $parisResult['cards']['outdoor']['title'] === 'Plan outdoor time carefully',
    'Observed Paris same-day rain evidence reaches Python and drives its existing rain and outdoor rules'
);

// A 29% general precipitation probability without rain-specific evidence must not imply an umbrella.
$parisProbabilityOnlyIntervals = $parisForecastIntervals;
foreach ($parisProbabilityOnlyIntervals as &$interval) unset($interval['rain']);
unset($interval);
$parisProbabilityOnlyCache = [
    'current_weather' => [$parisCurrentKey => $parisCurrentCache],
    'forecast' => [$parisForecastKey => $parisProbabilityOnlyIntervals],
];
$parisProbabilityOnlyWeather = climaRecommendationReadCachedWeather(
    static fn (string $type, string $key): ?array => $parisProbabilityOnlyCache[$type][$key] ?? null,
    $parisRequest,
    $parisReferenceTimestamp
);
$parisProbabilityOnlyResult = climaRecommendationRunPython(climaRecommendationBuildPythonPayload(
    $parisProbabilityOnlyWeather,
    ['activity' => 'Studying', 'preferences' => []]
));
recommendationEndpointTest(
    $parisProbabilityOnlyResult['cards']['rain']['title'] === 'Rain-specific information unavailable' &&
        !str_contains(strtolower($parisProbabilityOnlyResult['cards']['rain']['detail']), 'umbrella'),
    'The 29% probability alone does not trigger an umbrella recommendation'
);

$identity = [
    'principal_type' => 'authenticated',
    'principal_key' => str_repeat('a', 64),
    'ip_key' => str_repeat('b', 64),
];
$limits = climaRateLimitRulesForRequest('recommendations', $identity);
recommendationEndpointTest(
    $limits[0]['limit'] === 60 && $limits[0]['window_seconds'] === 60 &&
        $limits[1]['limit'] === 12 && $limits[1]['window_seconds'] === 60,
    'Recommendation rate limits include an aggregate IP ceiling and a per-user ceiling'
);
recommendationEndpointTest(
    max(array_map(static fn (array $rule): int => strlen($rule['scope']), $limits)) <= 48,
    'Recommendation rate-limit scopes fit the existing database schema'
);

$liveResult = climaRecommendationRunPython([
    'weather' => [
        'temperature' => 0,
        'feelsLike' => -2,
        'humidity' => 0,
        'windSpeed' => 0,
        'condition' => 'Clouds',
        'description' => 'overcast clouds',
        'dailyForecast' => null,
    ],
    'user' => ['activity' => 'Studying', 'preferences' => $profile['preferences']],
]);
recommendationEndpointTest(
    isset($liveResult['assistant'], $liveResult['cards']['clothing'], $liveResult['explanation']),
    'The fixed Python recommendation engine returns a validated compatible response'
);

recommendationEndpointRejects(
    static fn () => climaRecommendationDecodePythonOutput('{"cards":'),
    'Invalid Python JSON is rejected',
    null,
    ClimaRecommendationPythonException::class
);
recommendationEndpointRejects(
    static fn () => climaRecommendationDecodePythonOutput('{"unexpected":true}'),
    'Valid JSON with an invalid recommendation structure is rejected',
    null,
    ClimaRecommendationPythonException::class
);

if (function_exists('proc_open')) {
    recommendationEndpointRejects(
        static fn () => climaRecommendationExecuteProcess(
            [PHP_BINARY, '-r', 'usleep(3000000);'],
            '',
            1,
            1024
        ),
        'A stalled child process is terminated at the configured timeout',
        null,
        ClimaRecommendationPythonException::class
    );
    recommendationEndpointRejects(
        static fn () => climaRecommendationExecuteProcess(
            [PHP_BINARY, '-r', 'echo str_repeat("x", 70000);'],
            '',
            3,
            1024
        ),
        'Excessive subprocess output is terminated',
        null,
        ClimaRecommendationPythonException::class
    );
    recommendationEndpointRejects(
        static fn () => climaRecommendationExecuteProcess(
            [PHP_BINARY, '-r', 'fwrite(STDERR, "private"); exit(7);'],
            '',
            3,
            1024
        ),
        'Non-zero subprocess exit status is rejected without returning stderr',
        null,
        ClimaRecommendationPythonException::class
    );
} else {
    recommendationEndpointTest(false, 'proc_open must be available for bounded Python execution');
}

recommendationEndpointTest(
    str_contains(file_get_contents(__DIR__ . '/../backend/recommendations/generate.php'), "requireLoggedInUserId()") &&
        !str_contains(file_get_contents(__DIR__ . '/../backend/recommendations/generate.php'), "'details' =>"),
    'Endpoint requires authentication and does not expose subprocess detail fields'
);

echo "\n{$passed} passed; {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
