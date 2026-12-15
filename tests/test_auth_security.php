<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/auth_security.php';
require_once __DIR__ . '/../backend/helpers/login_attempts.php';

function authCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectAuthRequestError(callable $callback, int $status, string $message): void
{
    try {
        $callback();
    } catch (ClimaAuthRequestException $error) {
        authCheck($error->httpStatus === $status, $message . ' (wrong status)');
        return;
    }

    throw new RuntimeException($message . ' (no request error)');
}

function probeAuthEndpoint(string $path, array $server): array
{
    $code = 'register_shutdown_function(static function (): void { fwrite(STDERR, "STATUS=" . http_response_code()); }); '
        . 'session_save_path($argv[1]); $_COOKIE = []; $_SERVER = json_decode($argv[2], true); require $argv[3];';
    $process = proc_open(
        [PHP_BINARY, '-r', $code, sys_get_temp_dir(), json_encode($server, JSON_THROW_ON_ERROR), $path],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start an isolated auth endpoint probe.');
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    authCheck($exitCode === 0, 'Auth endpoint probe exits cleanly.');
    return ['body' => is_string($stdout) ? $stdout : '', 'diagnostic' => is_string($stderr) ? $stderr : ''];
}

$validPost = [
    'REQUEST_METHOD' => 'POST',
    'HTTP_ORIGIN' => 'https://clima.example.test',
    'HTTP_HOST' => 'clima.example.test',
    'HTTPS' => 'on',
    'CONTENT_TYPE' => 'application/json; charset=utf-8',
    'CONTENT_LENGTH' => '2',
    'HTTP_SEC_FETCH_SITE' => 'same-origin',
];
climaAuthValidateRequestMetadata($validPost);
authCheck(climaAuthHasValidRequestOrigin($validPost), 'Same-origin browser requests are accepted.');
authCheck(climaAuthHasValidRequestOrigin(array_replace($validPost, [
    'HTTPS' => 'off',
    'HTTP_ORIGIN' => 'http://localhost:8000',
    'HTTP_HOST' => 'localhost:8000',
])), 'Localhost HTTP remains compatible for development.');

expectAuthRequestError(
    fn () => climaAuthValidateRequestMetadata(array_replace($validPost, ['REQUEST_METHOD' => 'GET'])),
    405,
    'Unexpected methods are rejected'
);
expectAuthRequestError(
    fn () => climaAuthValidateRequestMetadata(array_replace($validPost, ['HTTP_ORIGIN' => 'https://other.example.test'])),
    403,
    'Cross-origin requests are rejected'
);
expectAuthRequestError(
    fn () => climaAuthValidateRequestMetadata(array_replace($validPost, ['HTTP_SEC_FETCH_SITE' => 'cross-site'])),
    403,
    'Cross-site Fetch Metadata is rejected'
);
expectAuthRequestError(
    fn () => climaAuthValidateRequestMetadata(array_replace($validPost, ['CONTENT_TYPE' => 'text/plain'])),
    415,
    'Non-JSON content types are rejected'
);
expectAuthRequestError(
    fn () => climaAuthValidateRequestMetadata(array_replace($validPost, ['CONTENT_LENGTH' => (string) (CLIMA_AUTH_REQUEST_MAX_BYTES + 1)])),
    413,
    'Oversized declared bodies are rejected'
);
expectAuthRequestError(
    fn () => climaAuthValidateRequestMetadata(array_replace($validPost, ['CONTENT_LENGTH' => 'invalid'])),
    400,
    'Invalid content lengths are rejected'
);

authCheck(climaAuthDecodeRequestBody('{"email":"person@example.test"}') === ['email' => 'person@example.test'], 'Valid JSON objects are decoded.');
expectAuthRequestError(fn () => climaAuthDecodeRequestBody('{'), 400, 'Malformed JSON is rejected');
expectAuthRequestError(fn () => climaAuthDecodeRequestBody('[]'), 400, 'JSON arrays are rejected where an object is expected');
expectAuthRequestError(
    fn () => climaAuthDecodeRequestBody(str_repeat('a', CLIMA_AUTH_REQUEST_MAX_BYTES + 1)),
    413,
    'Oversized bodies without a Content-Length are rejected'
);

$trustedProxyBefore = getenv('CLIMA_TRUSTED_PROXIES');
$renderBefore = getenv('RENDER');
putenv('RENDER');
putenv('CLIMA_TRUSTED_PROXIES=127.0.0.1');
authCheck(
    climaRequestIsSecure(['HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'https', 'REMOTE_ADDR' => '127.0.0.1']),
    'HTTPS is accepted from a configured trusted proxy.'
);
authCheck(
    climaAuthHasValidRequestOrigin(array_replace($validPost, [
        'HTTPS' => 'off',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'REMOTE_ADDR' => '127.0.0.1',
    ])),
    'Same-origin checks use HTTPS when supplied by a trusted proxy.'
);
authCheck(
    !climaRequestIsSecure(['HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'https', 'REMOTE_ADDR' => '203.0.113.8']),
    'An untrusted forwarded-protocol header is ignored.'
);
putenv('RENDER=true');
putenv('CLIMA_TRUSTED_PROXIES=');
$renderIngress = [
    'HTTPS' => 'off',
    'HTTP_X_FORWARDED_PROTO' => 'https',
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_CF_CONNECTING_IP' => '198.51.100.12',
    'HTTP_X_FORWARDED_FOR' => '203.0.113.99',
];
authCheck(climaRequestIsSecure($renderIngress), 'Render HTTPS is accepted only with the public-ingress client address marker.');
authCheck(
    climaAuthHasValidRequestOrigin(array_replace($validPost, $renderIngress)),
    'Same-origin validation continues to recognize HTTPS through Render public ingress.'
);
authCheck(
    !climaRequestIsSecure(array_replace($renderIngress, ['HTTP_CF_CONNECTING_IP' => 'invalid'])),
    'A malformed Render client identity cannot authorize forwarded HTTPS.'
);
authCheck(
    !climaRequestIsSecure(array_replace($renderIngress, ['HTTP_X_FORWARDED_PROTO' => 'http'])),
    'A non-HTTPS forwarded protocol is rejected even on the Render public ingress.'
);
authCheck(
    !climaRequestIsSecure(array_replace($renderIngress, ['HTTP_X_FORWARDED_PROTO' => 'https, http'])),
    'A conflicting forwarded protocol chain is rejected.'
);
authCheck(
    !climaRequestIsSecure(array_diff_key($renderIngress, ['HTTP_CF_CONNECTING_IP' => true])),
    'X-Forwarded-Proto alone cannot authorize HTTPS in Render mode.'
);
putenv($renderBefore === false ? 'RENDER' : 'RENDER=' . $renderBefore);
putenv($trustedProxyBefore === false ? 'CLIMA_TRUSTED_PROXIES' : 'CLIMA_TRUSTED_PROXIES=' . $trustedProxyBefore);

$identity = [
    'principal_type' => 'anonymous',
    'principal_key' => str_repeat('a', 64),
    'ip_key' => str_repeat('b', 64),
];
$loginRules = climaRateLimitRulesForRequest('auth_login', $identity);
$registrationRules = climaRateLimitRulesForRequest('auth_register', $identity);
authCheck($loginRules === [[
    'scope' => 'auth_login_ip',
    'bucket_key' => str_repeat('b', 64),
    'limit' => 30,
    'window_seconds' => 900,
]], 'Login IP limit is 30 requests per 15 minutes.');
authCheck($registrationRules === [[
    'scope' => 'auth_register_ip',
    'bucket_key' => str_repeat('b', 64),
    'limit' => 10,
    'window_seconds' => 3600,
]], 'Registration IP limit is 10 requests per hour.');

$logPath = tempnam(sys_get_temp_dir(), 'clima-auth-log-');
if (!is_string($logPath)) {
    throw new RuntimeException('Could not create an isolated log test file.');
}
$previousErrorLog = ini_get('error_log');
ini_set('error_log', $logPath);
climaAuthLogFailure('session', new RuntimeException('synthetic sensitive diagnostic text'));
$loggedDiagnostic = file_get_contents($logPath);
ini_set('error_log', is_string($previousErrorLog) ? $previousErrorLog : '');
@unlink($logPath);
authCheck(
    is_string($loggedDiagnostic) && str_contains($loggedDiagnostic, 'RuntimeException')
        && !str_contains($loggedDiagnostic, 'synthetic sensitive diagnostic text'),
    'Server diagnostics record exception type without exposing exception contents.'
);

// Run session endpoints in child processes so their normal JSON exit behavior is testable.
$sessionEndpoint = probeAuthEndpoint(
    __DIR__ . '/../backend/auth/session.php',
    ['REQUEST_METHOD' => 'GET', 'HTTPS' => 'off', 'REMOTE_ADDR' => '127.0.0.1']
);
authCheck(str_contains($sessionEndpoint['diagnostic'], 'STATUS=401'), 'Session endpoint rejects unauthenticated access.');
authCheck(str_contains($sessionEndpoint['body'], '"authenticated":false'), 'Unauthenticated session response keeps its existing contract.');
$wrongMethod = probeAuthEndpoint(
    __DIR__ . '/../backend/auth/session.php',
    ['REQUEST_METHOD' => 'POST', 'HTTPS' => 'off', 'REMOTE_ADDR' => '127.0.0.1']
);
authCheck(str_contains($wrongMethod['diagnostic'], 'STATUS=405'), 'Session endpoint accepts only GET.');

// Use an isolated temporary session directory to confirm that logout removes server-side state.
$sessionDirectory = sys_get_temp_dir() . '/clima-auth-test-' . bin2hex(random_bytes(6));
if (!mkdir($sessionDirectory, 0700)) {
    throw new RuntimeException('Could not create an isolated session test directory.');
}
session_save_path($sessionDirectory);
$_SERVER['HTTPS'] = 'off';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
startClimaSession();
$_SESSION['user_id'] = 999;
$initialSessionId = session_id();
climaAuthRegenerateSessionId();
authCheck(session_id() !== $initialSessionId, 'Authentication rotates the session identifier.');
authCheck((int) ($_SESSION['user_id'] ?? 0) === 999, 'Session rotation preserves the authenticated user state.');
$sessionId = session_id();
$cookieParameters = session_get_cookie_params();
authCheck($cookieParameters['httponly'] === true, 'Session cookie is HttpOnly.');
authCheck($cookieParameters['samesite'] === 'Lax', 'Session cookie uses SameSite=Lax.');
authCheck($cookieParameters['secure'] === false, 'Localhost HTTP keeps Secure-cookie compatibility.');
authCheck((string) ini_get('session.use_strict_mode') === '1', 'Strict session-ID mode is enabled.');
authCheck((string) ini_get('session.use_only_cookies') === '1', 'Session IDs are restricted to cookies.');
session_write_close();
$sessionFile = $sessionDirectory . '/sess_' . $sessionId;
authCheck(is_file($sessionFile), 'Authenticated session state is written to the isolated store.');
startClimaSession();
destroyClimaSession();
authCheck(session_status() === PHP_SESSION_NONE, 'Logout closes the active PHP session.');
session_id($sessionId);
startClimaSession();
authCheck(empty($_SESSION['user_id']), 'The logged-out session cannot restore authenticated state.');
destroyClimaSession();
@unlink($sessionFile);
rmdir($sessionDirectory);

echo "Auth security tests passed.\n";
