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

$validWeather = climaAlertValidateRequestJson(
    '{"weather":{"temperature":0,"windSpeed":0,"condition":"Clear"}}'
);
alertTest(
    $validWeather['temperature'] === 0 && $validWeather['windSpeed'] === 0,
    'Valid zero measurements are preserved'
);

alertTest(
    climaAlertValidateRequestJson('{"weather":{}}') === [],
    'Missing measurements remain absent for an incomplete evaluation'
);

alertTestRejects(
    static fn() => climaAlertValidateRequestJson('{broken'),
    400,
    'Malformed JSON is rejected'
);
alertTestRejects(
    static fn() => climaAlertValidateRequestJson(str_repeat(' ', CLIMA_ALERT_REQUEST_MAX_BYTES + 1)),
    413,
    'Oversized JSON is rejected'
);
alertTestRejects(
    static fn() => climaAlertValidateRequestJson('{"weather":{"temperature":"0"}}'),
    422,
    'Numeric strings are rejected'
);
alertTestRejects(
    static fn() => climaAlertValidateRequestJson('{"weather":{"temperature":1e999}}'),
    422,
    'Non-finite measurements are rejected'
);
alertTestRejects(
    static fn() => climaAlertValidateRequestJson('{"weather":{"windSpeed":-0.1}}'),
    422,
    'Negative wind speeds are rejected'
);
alertTestRejects(
    static fn() => climaAlertValidateRequestJson(
        '{"weather":{"windSpeed":20},"notifications":{"types":{"weatherAlerts":true}}}'
    ),
    422,
    'Browser-supplied notification preferences are rejected'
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

$profile = [
    'notifications' => [
        'types' => [
            'weatherAlerts' => true,
            'weatherAlertTypes' => ['strong_wind'],
        ],
    ],
];
$pythonPayload = climaAlertBuildPythonPayload(['windSpeed' => 15], $profile);
alertTest(
    $pythonPayload['notifications'] === $profile['notifications'] &&
    !array_key_exists('notifications', $validWeather),
    'Python preferences are copied from the authenticated profile only'
);

$evaluation = climaAlertRunPython(climaAlertBuildPythonPayload(['windSpeed' => 15], $profile));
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
