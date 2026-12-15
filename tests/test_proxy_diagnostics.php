<?php

declare(strict_types=1);

function proxyDiagnosticCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function proxyDiagnosticSetEnvironment(string $name, ?string $value): void
{
    if ($value === null) {
        putenv($name);
        return;
    }

    putenv($name . '=' . $value);
}

$diagnosticLog = tempnam(sys_get_temp_dir(), 'clima-proxy-diagnostic-');
if (!is_string($diagnosticLog)) {
    throw new RuntimeException('Could not create an isolated diagnostic log fixture.');
}

$previousErrorLog = ini_get('error_log');
$previousServer = $_SERVER;
$savedEnvironment = [];
$environmentNames = [
    'CLIMA_PROXY_DIAGNOSTICS_ENABLED',
    'CLIMA_PROXY_DIAGNOSTIC_TOKEN',
    'CLIMA_PROXY_EXPECTED_CLIENT_IP',
    'CLIMA_TRUSTED_PROXIES',
];
foreach ($environmentNames as $name) {
    $savedEnvironment[$name] = getenv($name);
}
register_shutdown_function(static function () use (&$savedEnvironment, $environmentNames, &$previousServer, $previousErrorLog, $diagnosticLog): void {
    foreach ($environmentNames as $name) {
        $saved = $savedEnvironment[$name] ?? false;
        proxyDiagnosticSetEnvironment($name, is_string($saved) ? $saved : null);
    }
    $_SERVER = $previousServer;
    ini_set('error_log', is_string($previousErrorLog) ? $previousErrorLog : '');
    @unlink($diagnosticLog);
});

ini_set('error_log', $diagnosticLog);
proxyDiagnosticSetEnvironment('CLIMA_PROXY_DIAGNOSTICS_ENABLED', null);
proxyDiagnosticSetEnvironment('CLIMA_PROXY_DIAGNOSTIC_TOKEN', null);
proxyDiagnosticSetEnvironment('CLIMA_PROXY_EXPECTED_CLIENT_IP', null);
proxyDiagnosticSetEnvironment('CLIMA_TRUSTED_PROXIES', null);

$_SERVER = [
    'REQUEST_METHOD' => 'GET',
    'REQUEST_URI' => '/healthz.php',
    'REMOTE_ADDR' => '127.0.0.1',
];
ob_start();
require __DIR__ . '/../healthz.php';
$normalBody = ob_get_clean();
$normalLog = file_get_contents($diagnosticLog);
proxyDiagnosticCheck($normalBody === "ok\n", 'The health endpoint response remains exactly ok plus a newline.');
proxyDiagnosticCheck(http_response_code() === 200, 'The health endpoint keeps HTTP 200.');
proxyDiagnosticCheck($normalLog === '', 'Diagnostics are disabled by default.');
proxyDiagnosticCheck(session_status() === PHP_SESSION_NONE, 'The health endpoint does not start a session.');

$syntheticToken = str_repeat('a', 64);
proxyDiagnosticSetEnvironment('CLIMA_PROXY_DIAGNOSTICS_ENABLED', '1');
proxyDiagnosticSetEnvironment('CLIMA_PROXY_DIAGNOSTIC_TOKEN', $syntheticToken);
proxyDiagnosticSetEnvironment('CLIMA_PROXY_EXPECTED_CLIENT_IP', '192.0.2.123');
proxyDiagnosticSetEnvironment('CLIMA_TRUSTED_PROXIES', '127.0.0.1');

file_put_contents($diagnosticLog, '');
$_SERVER['HTTP_X_CLIMA_PROXY_CASE'] = 'baseline';
$_SERVER['HTTP_X_CLIMA_PROXY_DIAGNOSTIC'] = str_repeat('b', 64);
climaHealthProxyDiagnostic($_SERVER);
proxyDiagnosticCheck(file_get_contents($diagnosticLog) === '', 'A wrong diagnostic token creates no log entry.');

unset($_SERVER['HTTP_X_CLIMA_PROXY_DIAGNOSTIC']);
climaHealthProxyDiagnostic($_SERVER);
proxyDiagnosticCheck(file_get_contents($diagnosticLog) === '', 'A missing diagnostic token creates no log entry.');
$_SERVER['HTTP_X_CLIMA_PROXY_DIAGNOSTIC'] = $syntheticToken;
$_SERVER['REQUEST_METHOD'] = 'POST';
climaHealthProxyDiagnostic($_SERVER);
proxyDiagnosticCheck(file_get_contents($diagnosticLog) === '', 'A non-GET diagnostic request creates no log entry.');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_X_CLIMA_PROXY_CASE'] = "baseline\nforged";
climaHealthProxyDiagnostic($_SERVER);
proxyDiagnosticCheck(file_get_contents($diagnosticLog) === '', 'An invalid case label cannot create a log entry.');

$baseServer = [
    'REQUEST_METHOD' => 'GET',
    'REQUEST_URI' => '/healthz.php',
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTPS' => 'off',
    'HTTP_X_FORWARDED_PROTO' => 'https',
    'HTTP_X_CLIMA_PROXY_DIAGNOSTIC' => $syntheticToken,
];

file_put_contents($diagnosticLog, '');
$_SERVER = $baseServer + ['HTTP_X_CLIMA_PROXY_CASE' => 'baseline'];
climaHealthProxyDiagnostic($_SERVER);
$baselineLog = file_get_contents($diagnosticLog);
proxyDiagnosticCheck(is_string($baselineLog) && str_contains($baselineLog, '"trusted_peer_match":true'), 'The trusted peer is evaluated with Clima’s existing allowlist helper.');
proxyDiagnosticCheck(is_string($baselineLog) && str_contains($baselineLog, '"normalized_forwarded_https_accepted":true'), 'Normalized HTTPS is distinguished from direct TLS.');
proxyDiagnosticCheck(is_string($baselineLog) && str_contains($baselineLog, '"resolved_client_matches_expected":false'), 'An unrelated or unavailable forwarded identity does not pass the expected-client check.');
proxyDiagnosticCheck(is_string($baselineLog) && !str_contains($baselineLog, $syntheticToken), 'The diagnostic token is not logged.');
proxyDiagnosticCheck(is_string($baselineLog) && !str_contains($baselineLog, 'HTTP_X_FORWARDED'), 'Forwarded header names and values are not logged.');
proxyDiagnosticCheck(is_string($baselineLog) && str_contains($baselineLog, '"php_remote_addr":"127.0.0.1"'), 'The validated PHP REMOTE_ADDR is logged for comparison with Apache.');
proxyDiagnosticCheck(session_status() === PHP_SESSION_NONE, 'Proxy diagnostics do not start a session.');

ob_start();
climaHealthProxyDiagnostic($baseServer + ['HTTP_X_CLIMA_PROXY_CASE' => 'baseline']);
echo "ok\n";
$diagnosticBody = ob_get_clean();
proxyDiagnosticCheck($diagnosticBody === "ok\n", 'An authorized diagnostic request keeps the public health body unchanged.');

file_put_contents($diagnosticLog, '');
$_SERVER = array_replace($baseServer, [
    'HTTP_X_CLIMA_PROXY_CASE' => 'xfp-http-sent',
    'HTTP_X_FORWARDED_PROTO' => 'http',
]);
climaHealthProxyDiagnostic($_SERVER);
$conflictLog = file_get_contents($diagnosticLog);
proxyDiagnosticCheck(is_string($conflictLog) && str_contains($conflictLog, '"forwarded_proto_conflict_rejected":true'), 'A conflicting forwarded protocol is reported as rejected.');
proxyDiagnosticCheck(is_string($conflictLog) && str_contains($conflictLog, '"unsafe_forwarded_proto_accepted":false'), 'A conflicting forwarded protocol is never reported as accepted.');

file_put_contents($diagnosticLog, '');
$_SERVER = array_replace($baseServer, [
    'HTTP_X_CLIMA_PROXY_CASE' => 'xfp-http-sent',
    'HTTPS' => 'on',
    'HTTP_X_FORWARDED_PROTO' => 'http',
]);
climaHealthProxyDiagnostic($_SERVER);
$directConflictLog = file_get_contents($diagnosticLog);
proxyDiagnosticCheck(is_string($directConflictLog) && str_contains($directConflictLog, '"direct_https":true'), 'Direct HTTPS is distinguished from forwarded HTTPS.');
proxyDiagnosticCheck(is_string($directConflictLog) && str_contains($directConflictLog, '"unsafe_forwarded_proto_accepted":false'), 'A conflicting header cannot be mistaken for unsafe forwarded acceptance when TLS is direct.');
proxyDiagnosticCheck(is_string($directConflictLog) && str_contains($directConflictLog, '"forwarded_proto_conflict_ignored_under_direct_https":true'), 'A conflicting forwarded header is clearly distinguished from direct HTTPS.');

file_put_contents($diagnosticLog, '');
$_SERVER = array_replace($baseServer, [
    'HTTP_X_CLIMA_PROXY_CASE' => 'xfp-list-sent',
    'HTTP_X_FORWARDED_PROTO' => 'https, http',
]);
climaHealthProxyDiagnostic($_SERVER);
$listConflictLog = file_get_contents($diagnosticLog);
proxyDiagnosticCheck(is_string($listConflictLog) && str_contains($listConflictLog, '"forwarded_proto_conflict_rejected":true'), 'A comma-separated forwarded protocol is rejected by the existing exact-value check.');

file_put_contents($diagnosticLog, '');
$_SERVER = array_replace($baseServer, [
    'HTTP_X_CLIMA_PROXY_CASE' => 'xff-single-sentinel',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.77',
]);
climaHealthProxyDiagnostic($_SERVER);
$singleSentinelLog = file_get_contents($diagnosticLog);
proxyDiagnosticCheck(is_string($singleSentinelLog) && str_contains($singleSentinelLog, '"synthetic_xff_sentinel_selected":true'), 'A spoofed single-address XFF sentinel is detected.');
proxyDiagnosticCheck(is_string($singleSentinelLog) && str_contains($singleSentinelLog, '"xff_spoof_check_passed":false'), 'A selected synthetic identity cannot pass the spoof check.');

file_put_contents($diagnosticLog, '');
$_SERVER = array_replace($baseServer, [
    'HTTP_X_CLIMA_PROXY_CASE' => 'xff-chain-sentinel',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.77, 203.0.113.44, 192.0.2.123',
]);
climaHealthProxyDiagnostic($_SERVER);
$chainSentinelLog = file_get_contents($diagnosticLog);
proxyDiagnosticCheck(is_string($chainSentinelLog) && str_contains($chainSentinelLog, '"resolved_client_matches_expected":true'), 'A valid forwarded chain resolves to the independently configured expected client.');
proxyDiagnosticCheck(is_string($chainSentinelLog) && str_contains($chainSentinelLog, '"synthetic_xff_sentinel_selected":false'), 'Synthetic entries earlier in a forwarded chain are not selected.');
proxyDiagnosticCheck(is_string($chainSentinelLog) && str_contains($chainSentinelLog, '"xff_spoof_check_passed":true'), 'The spoof check passes only with a trusted peer and matching expected identity.');

file_put_contents($diagnosticLog, '');
$_SERVER = array_replace($baseServer, [
    'HTTP_X_CLIMA_PROXY_CASE' => 'xff-malformed',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.77, not-an-ip',
]);
climaHealthProxyDiagnostic($_SERVER);
$malformedLog = file_get_contents($diagnosticLog);
proxyDiagnosticCheck(is_string($malformedLog) && str_contains($malformedLog, '"resolved_to_php_remote_addr":true'), 'Malformed forwarding chains conservatively fall back to PHP REMOTE_ADDR.');
proxyDiagnosticCheck(is_string($malformedLog) && str_contains($malformedLog, '"xff_spoof_check_passed":false'), 'Malformed chains do not pass identity verification.');

$apacheTemplate = file_get_contents(__DIR__ . '/../docker/apache-vhost.conf.template');
proxyDiagnosticCheck(
    is_string($apacheTemplate)
        && str_contains($apacheTemplate, 'connection_peer=%{c}a')
        && str_contains($apacheTemplate, 'effective_client=%a')
        && str_contains($apacheTemplate, 'case=%{CLIMA_PROXY_DIAGNOSTIC_CASE}e')
        && str_contains($apacheTemplate, 'env=CLIMA_PROXY_DIAGNOSTIC_VALID'),
    'Apache records peer and effective addresses only after the PHP diagnostic gate is armed.'
);
proxyDiagnosticCheck(
    is_string($apacheTemplate)
        && !str_contains($apacheTemplate, 'X-Clima-Proxy-Case}i')
        && !str_contains($apacheTemplate, 'X-Clima-Proxy-Diagnostic}i')
        && !str_contains($apacheTemplate, 'X-Forwarded-For}i')
        && !str_contains($apacheTemplate, 'Cookie}i'),
    'Apache diagnostic logs do not include token, forwarded headers, or cookies.'
);

echo "Proxy diagnostic checks passed.\n";
