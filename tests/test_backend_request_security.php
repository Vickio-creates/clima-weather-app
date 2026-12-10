<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/auth_security.php';

function backendSecurityCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$nestedRequest = climaAuthDecodeRequestBody(
    '{"channels":{"email":true},"quietHours":{"from":"22:00","to":"07:00"}}'
);
backendSecurityCheck(
    is_array($nestedRequest['channels'] ?? null) &&
    ($nestedRequest['channels']['email'] ?? null) === true &&
    is_array($nestedRequest['quietHours'] ?? null),
    'Bounded JSON decoding keeps nested preference objects compatible with existing endpoints'
);
try {
    climaAuthDecodeRequestBody('[{"email":true}]');
    throw new RuntimeException('Top-level JSON lists must not be accepted as request objects.');
} catch (ClimaAuthRequestException $error) {
    backendSecurityCheck($error->httpStatus === 400, 'Top-level JSON lists are rejected safely');
}

function probeClimaEndpoint(string $relativePath, array $server): array
{
    $endpoint = realpath(__DIR__ . '/../' . $relativePath);
    if (!is_string($endpoint)) throw new RuntimeException('The expected endpoint was not found.');

    $bootstrap = 'session_save_path(sys_get_temp_dir());'
        . '$_COOKIE = [];'
        . '$_SERVER = ' . var_export($server, true) . ';'
        . 'register_shutdown_function(static function () { fwrite(STDERR, "__STATUS__" . http_response_code()); });'
        . 'require ' . var_export($endpoint, true) . ';';
    $process = proc_open([PHP_BINARY, '-r', $bootstrap], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not start the isolated endpoint request.');

    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]);
    $diagnostic = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    backendSecurityCheck($exitCode === 0, 'The endpoint probe must exit cleanly.');
    preg_match('/__STATUS__(\d+)/', (string) $diagnostic, $matches);

    return [
        'status' => isset($matches[1]) ? (int) $matches[1] : 0,
        'body' => is_string($body) ? $body : '',
    ];
}

$validPost = [
    'REQUEST_METHOD' => 'POST',
    'HTTP_HOST' => 'clima.example.test',
    'HTTP_ORIGIN' => 'https://clima.example.test',
    'HTTPS' => 'on',
    'HTTP_SEC_FETCH_SITE' => 'same-origin',
    'CONTENT_TYPE' => 'application/json; charset=utf-8',
    'CONTENT_LENGTH' => '2',
];
$jsonWriteEndpoints = [
    'backend/profile/update_preferences.php',
    'backend/profile/update_notifications.php',
    'backend/profile/save_onboarding_location.php',
    'backend/profile/update.php',
    'backend/assistant/chat.php',
];

foreach ($jsonWriteEndpoints as $endpoint) {
    backendSecurityCheck(
        probeClimaEndpoint($endpoint, array_replace($validPost, ['REQUEST_METHOD' => 'GET']))['status'] === 405,
        $endpoint . ' rejects unsupported methods'
    );
    backendSecurityCheck(
        probeClimaEndpoint($endpoint, array_replace($validPost, ['HTTP_ORIGIN' => 'https://other.example.test']))['status'] === 403,
        $endpoint . ' rejects cross-origin writes'
    );
    backendSecurityCheck(
        probeClimaEndpoint($endpoint, array_replace($validPost, ['CONTENT_TYPE' => 'text/plain']))['status'] === 415,
        $endpoint . ' requires the existing JSON request contract'
    );
    $oversizedLength = $endpoint === 'backend/profile/update.php' ? '32769' : '8193';
    backendSecurityCheck(
        probeClimaEndpoint($endpoint, array_replace($validPost, ['CONTENT_LENGTH' => $oversizedLength]))['status'] === 413,
        $endpoint . ' rejects oversized request bodies before authentication or database work'
    );
    backendSecurityCheck(
        probeClimaEndpoint($endpoint, $validPost)['status'] === 401,
        $endpoint . ' accepts same-origin metadata and still requires the server session'
    );
}

$history = 'backend/assistant/history.php';
backendSecurityCheck(
    probeClimaEndpoint($history, array_replace($validPost, ['REQUEST_METHOD' => 'PATCH']))['status'] === 405,
    'Conversation history rejects unsupported methods'
);
backendSecurityCheck(
    probeClimaEndpoint($history, array_replace($validPost, [
        'REQUEST_METHOD' => 'DELETE',
        'HTTP_ORIGIN' => 'https://other.example.test',
        'CONTENT_TYPE' => '',
        'CONTENT_LENGTH' => '0',
    ]))['status'] === 403,
    'Bodyless history deletion rejects cross-origin requests'
);
backendSecurityCheck(
    probeClimaEndpoint($history, array_replace($validPost, [
        'REQUEST_METHOD' => 'DELETE', 'CONTENT_TYPE' => '', 'CONTENT_LENGTH' => '0',
    ]))['status'] === 401,
    'Bodyless same-origin history deletion preserves its existing method contract and remains authenticated'
);
backendSecurityCheck(
    probeClimaEndpoint($history, array_replace($validPost, [
        'REQUEST_METHOD' => 'GET', 'CONTENT_TYPE' => '', 'CONTENT_LENGTH' => '0',
    ]))['status'] === 401,
    'Read-only history retrieval remains available to authenticated sessions without a JSON body'
);

echo "Backend request security endpoint probes passed.\n";
