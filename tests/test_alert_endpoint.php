<?php

declare(strict_types=1);

define('CLIMA_ALERT_ENDPOINT_TESTING', true);
require_once __DIR__ . '/../backend/alerts/generate.php';

$passed = 0;
$failed = 0;

function alertTest(bool $condition, string $name): void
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

function alertTestRejects(callable $callback, int $status, string $name): void
{
    try {
        $callback();
        alertTest(false, $name);
    } catch (ClimaAlertRequestException $error) {
        alertTest($error->httpStatus === $status, $name);
    }
}

function alertRunEndpointRequest(string $method): array
{
    $endpoint = realpath(__DIR__ . '/../backend/alerts/generate.php');
    $server = [
        'REQUEST_METHOD' => $method,
        'HTTP_HOST' => 'localhost:8000',
        'HTTP_ORIGIN' => 'http://localhost:8000',
        'HTTP_SEC_FETCH_SITE' => 'same-origin',
        'CONTENT_TYPE' => 'application/json',
    ];
    $bootstrap = '$_SERVER = ' . var_export($server, true) . ';'
        . 'register_shutdown_function(static function () { fwrite(STDERR, "__HTTP_STATUS__" . http_response_code()); });'
        . 'include ' . var_export($endpoint, true) . ';';
    $pipes = [];
    $process = proc_open([PHP_BINARY, '-r', $bootstrap], [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);

    if (!is_resource($process)) {
        return ['status' => 0, 'output' => ''];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    preg_match('/__HTTP_STATUS__(\d+)/', (string) $stderr, $matches);

    return [
        'status' => isset($matches[1]) ? (int) $matches[1] : 0,
        'output' => (string) $stdout,
    ];
}

$methodResponse = alertRunEndpointRequest('GET');
alertTest($methodResponse['status'] === 405, 'Unsupported HTTP methods are rejected');
$unauthenticatedResponse = alertRunEndpointRequest('POST');
alertTest($unauthenticatedResponse['status'] === 401, 'Endpoint requires an authenticated session');

$cityLocation = climaAlertDecodeLocationRequest(
    '{"locationSource":"active","location":{"city":"Paris"}}'
);
alertTest(
    $cityLocation['source'] === 'active' && $cityLocation['city'] === 'Paris',
    'A city-based active location is accepted'
);
$gpsLocation = climaAlertDecodeLocationRequest(
    '{"locationSource":"active","location":{"lat":0,"lon":-73.5}}'
);
alertTest(
    $gpsLocation['latitude'] === 0.0 && $gpsLocation['longitude'] === -73.5,
    'Zero and negative GPS coordinates are preserved'
);
$cityCacheParameters = climaRecommendationCacheParameters($cityLocation);
$gpsCacheParameters = climaRecommendationCacheParameters($gpsLocation);
alertTest(
    $cityCacheParameters === ['weather_query' => 'q=Paris', 'units' => 'metric'] &&
    $gpsCacheParameters === ['weather_query' => 'lat=0&lon=-73.5', 'units' => 'metric'],
    'Alert location identities use the same city and coordinate query format as the weather cache'
);
$profileLocationRequest = climaAlertDecodeLocationRequest('{"locationSource":"profile"}');
$savedLocation = climaRecommendationResolveProfileLocation(['location' => 'Nantes, France']);
alertTest(
    $profileLocationRequest['source'] === 'profile' && $savedLocation['city'] === 'Nantes',
    'Profile requests resolve the authenticated saved primary location'
);
alertTestRejects(
    static fn() => climaAlertDecodeLocationRequest('{broken'),
    400,
    'Malformed JSON is rejected'
);
alertTestRejects(
    static fn() => climaAlertDecodeLocationRequest(str_repeat(' ', CLIMA_ALERT_REQUEST_MAX_BYTES + 1)),
    413,
    'Oversized location JSON is rejected'
);
alertTestRejects(
    static fn() => climaAlertDecodeLocationRequest('{"locationSource":"active","location":{"lat":12}}'),
    422,
    'Incomplete GPS coordinate pairs are rejected'
);
alertTestRejects(
    static fn() => climaAlertDecodeLocationRequest('{"locationSource":"active","location":{"lat":91,"lon":0}}'),
    422,
    'Out-of-range GPS coordinates are rejected'
);
alertTestRejects(
    static fn() => climaAlertDecodeLocationRequest('{"locationSource":"active","location":{"city":"Paris","weather":{"temperature":99}}}'),
    422,
    'Unsupported location fields are rejected'
);
alertTestRejects(
    static fn() => climaAlertDecodeLocationRequest('{"locationSource":"active","location":{"city":"Paris"},"weather":{"temperature":99,"windSpeed":99}}'),
    422,
    'Browser-supplied weather measurements cannot enter the alert request contract'
);

$metadata = [
    'REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost:8000',
    'HTTP_ORIGIN' => 'http://localhost:8000', 'CONTENT_TYPE' => 'application/json',
    'CONTENT_LENGTH' => (string) (CLIMA_ALERT_REQUEST_MAX_BYTES + 1),
];
try {
    climaAlertValidateRequestMetadata($metadata);
    alertTest(false, 'Oversized declared request bodies are rejected');
} catch (ClimaAlertRequestException $error) {
    alertTest($error->httpStatus === 413, 'Oversized declared request bodies are rejected');
}
alertTestRejects(
    static fn() => climaAlertValidateRequestMetadata(array_replace($metadata, [
        'CONTENT_LENGTH' => '1', 'CONTENT_TYPE' => 'text/plain',
    ])),
    415,
    'Unsupported request content types are rejected'
);

$sameOriginServer = [
    'HTTP_HOST' => 'localhost:8000',
    'HTTP_ORIGIN' => 'http://localhost:8000',
    'HTTP_SEC_FETCH_SITE' => 'same-origin',
];
alertTest(climaAlertHasValidRequestOrigin($sameOriginServer), 'Same-origin request passes CSRF origin check');
alertTest(
    !climaAlertHasValidRequestOrigin(array_replace($sameOriginServer, ['HTTP_ORIGIN' => 'https://attacker.example'])),
    'Cross-origin request fails CSRF origin check'
);
alertTest(
    !climaAlertHasValidRequestOrigin(array_replace($sameOriginServer, ['HTTP_SEC_FETCH_SITE' => 'cross-site'])),
    'Cross-site Fetch Metadata fails CSRF origin check'
);
alertTest(
    !climaAlertHasValidRequestOrigin(['HTTP_HOST' => 'localhost:8000']),
    'Requests without an Origin header fail CSRF origin check'
);

$rateIdentity = [
    'principal_type' => 'authenticated',
    'principal_key' => str_repeat('a', 64),
    'ip_key' => str_repeat('b', 64),
];
$alertRules = climaRateLimitRulesForRequest('alerts', $rateIdentity);
alertTest(
    count($alertRules) === 2 &&
    $alertRules[0]['scope'] === 'alerts_ip_aggregate' &&
    $alertRules[0]['limit'] === 60 && $alertRules[0]['window_seconds'] === 60 &&
    $alertRules[1]['scope'] === 'alerts_user' &&
    $alertRules[1]['limit'] === 12 && $alertRules[1]['window_seconds'] === 60,
    'Alerts use dedicated per-IP and per-user limits suitable for page and Dashboard checks'
);
try {
    climaAlertAssertRequestAllowed(false);
    alertTest(false, 'An exhausted Alerts limit maps to HTTP 429');
} catch (ClimaAlertRequestException $error) {
    alertTest($error->httpStatus === 429, 'An exhausted Alerts limit maps to HTTP 429');
}

final class AlertUnavailableRateLimitPdo extends PDO
{
    public function __construct() {}
    public function beginTransaction(): bool { return false; }
    public function inTransaction(): bool { return false; }
}
try {
    climaRateLimitConsume(new AlertUnavailableRateLimitPdo(), $alertRules);
    alertTest(false, 'Rate-limit storage failure is not treated as an allowed request');
} catch (ClimaApiProtectionException) {
    alertTest(true, 'Rate-limit storage failure is not treated as an allowed request');
}

$trustedWeather = climaAlertWeatherFromCurrentData([
    'main' => ['temp' => 0],
    'wind' => ['speed' => 15],
    'weather' => [['main' => 'Clouds']],
]);
alertTest(
    $trustedWeather['temperature'] === 0.0 && $trustedWeather['windSpeed'] === 15.0,
    'Validated trusted weather preserves zero temperature and measured wind'
);
$unknownWindWeather = climaAlertWeatherFromCurrentData([
    'main' => ['temp' => -10],
    'wind' => [],
    'weather' => [['main' => 'Snow']],
]);
alertTest(
    $unknownWindWeather['temperature'] === -10.0 && !array_key_exists('windSpeed', $unknownWindWeather),
    'A missing trusted wind measurement remains unavailable rather than becoming calm'
);
try {
    climaAlertWeatherFromCurrentData(['main' => [], 'wind' => [], 'weather' => []]);
    alertTest(false, 'Current weather with no usable measurements is unavailable');
} catch (ClimaRecommendationWeatherUnavailableException) {
    alertTest(true, 'Current weather with no usable measurements is unavailable');
}

$profile = [
    'notifications' => [
        'types' => [
            'weatherAlerts' => true,
            'weatherAlertTypes' => ['strong_wind'],
        ],
    ],
];
$pythonPayload = climaAlertBuildPythonPayload($trustedWeather, $profile);
alertTest(
    $pythonPayload['notifications'] === $profile['notifications'] &&
    !array_key_exists('notifications', $trustedWeather),
    'Python preferences are copied from the authenticated profile only'
);

$evaluation = climaAlertRunPython(climaAlertBuildPythonPayload($trustedWeather, $profile));
alertTest(
    $evaluation['evaluationStatus'] === 'complete' &&
    ($evaluation['advisories'][0]['type'] ?? null) === 'strong_wind' &&
    ($evaluation['advisories'][0]['sourceClassification'] ?? null) === 'clima_generated_advisory',
    'PHP receives a valid structured advisory from the Python rules'
);

$disabledProfile = ['notifications' => ['types' => [
    'weatherAlerts' => false,
    'weatherAlertTypes' => ['strong_wind'],
]]];
$disabled = climaAlertRunPython(climaAlertBuildPythonPayload(['windSpeed' => 20], $disabledProfile));
alertTest(
    $disabled['evaluationStatus'] === 'disabled' && $disabled['advisories'] === [],
    'Disabled weather-alert preferences produce no advisories'
);
$missingPreferences = climaAlertRunPython(['weather' => ['windSpeed' => 20], 'notifications' => null]);
alertTest(
    $missingPreferences['evaluationStatus'] === 'incomplete' && $missingPreferences['advisories'] === [],
    'Missing notification preferences do not enable any alert types'
);

try {
    climaAlertExecuteProcess(['/clima-test-missing-python'], '', 1, 1024);
    alertTest(false, 'Python process startup failure is handled');
} catch (ClimaAlertPythonException) {
    alertTest(true, 'Python process startup failure is handled');
}

try {
    climaAlertExecuteProcess(
        [PHP_BINARY, '-r', 'usleep(1500000); echo "{}";'],
        '',
        1,
        1024
    );
    alertTest(false, 'Subprocess timeout terminates a stalled process');
} catch (ClimaAlertPythonException) {
    alertTest(true, 'Subprocess timeout terminates a stalled process');
}

try {
    climaAlertValidatePythonResult(['evaluationStatus' => 'complete']);
    alertTest(false, 'Malformed Python response is rejected');
} catch (ClimaAlertPythonException) {
    alertTest(true, 'Malformed Python response is rejected');
}

echo "\n{$passed} passed; {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
