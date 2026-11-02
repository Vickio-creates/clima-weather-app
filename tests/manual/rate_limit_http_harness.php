<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** Return a JSON response without exposing database or configuration errors. */
function climaRateLimitTestRespond(int $status, array $payload): void
{
    http_response_code($status);

    try {
        echo json_encode($payload, JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        http_response_code(500);
        echo '{"success":false,"message":"The local test response could not be encoded."}';
    }

    exit;
}

/** Build test-only scopes that are unique to this run and remain within the schema limit. */
function climaRateLimitTestScopes(string $runId): array
{
    return [
        'weather_user' => 'clima_test_wu_' . $runId,
        'weather_ip_aggregate' => 'clima_test_wa_' . $runId,
        'location_search_user' => 'clima_test_lu_' . $runId,
    ];
}

/** Create synthetic HMAC identities that cannot match a real user or client IP. */
function climaRateLimitTestIdentity(string $endpoint, string $runId): array
{
    $secret = climaProtectionHmacKey();

    return [
        'principal_type' => 'authenticated',
        'principal_key' => hash_hmac(
            'sha256',
            "clima-rate-limit-test\0" . $endpoint . "\0user\0" . $runId,
            $secret
        ),
        'ip_key' => hash_hmac(
            'sha256',
            "clima-rate-limit-test\0" . $endpoint . "\0ip\0" . $runId,
            $secret
        ),
    ];
}

/** Reuse the configured policy while moving every counter into this run's test-only scopes. */
function climaRateLimitTestRules(string $endpoint, string $runId): array
{
    $scopes = climaRateLimitTestScopes($runId);
    $identity = climaRateLimitTestIdentity($endpoint, $runId);
    $rules = climaRateLimitRulesForRequest($endpoint, $identity);
    $principalScope = $endpoint === 'weather'
        ? $scopes['weather_user']
        : $scopes['location_search_user'];
    $principalRule = null;
    $aggregateLimit = null;

    foreach ($rules as &$rule) {
        $productionScope = $rule['scope'];

        if (!isset($scopes[$productionScope])) {
            throw new LogicException('The helper returned an unexpected rate-limit scope.');
        }

        $rule['scope'] = $scopes[$productionScope];

        if ($rule['scope'] === $principalScope) {
            $principalRule = $rule;
        }

        if ($productionScope === 'weather_ip_aggregate') {
            $aggregateLimit = $rule['limit'];
        }
    }
    unset($rule);

    if (!is_array($principalRule)) {
        throw new LogicException('The configured principal rate limit was not found.');
    }

    return [
        'rules' => $rules,
        'limit' => $principalRule['limit'],
        'window_seconds' => $principalRule['window_seconds'],
        'aggregate_limit' => $aggregateLimit,
    ];
}

/** Remove only rows whose scope contains this run's unique identifier. */
function climaRateLimitTestCleanup(PDO $pdo, string $runId): int
{
    $delete = $pdo->prepare(
        'DELETE FROM api_rate_limit_counters WHERE scope = ?'
    );
    $deletedRows = 0;

    foreach (climaRateLimitTestScopes($runId) as $scope) {
        $delete->execute([$scope]);
        $deletedRows += $delete->rowCount();
    }

    return $deletedRows;
}

$serverPortValue = $_SERVER['SERVER_PORT'] ?? null;
$serverPort = is_string($serverPortValue) && preg_match('/^[1-9][0-9]{0,4}$/D', $serverPortValue)
    ? (int) $serverPortValue
    : 0;
$expectedHost = $serverPort >= 1 && $serverPort <= 65535
    ? '127.0.0.1:' . $serverPort
    : null;
$requestHost = $_SERVER['HTTP_HOST'] ?? null;

// The built-in server supplies SERVER_PORT from its listening socket. Comparing
// Host against it checks the runner's exact ephemeral port without trusting Host.
if (
    PHP_SAPI !== 'cli-server' ||
    ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' ||
    $expectedHost === null ||
    !is_string($requestHost) ||
    $requestHost !== $expectedHost
) {
    climaRateLimitTestRespond(403, [
        'success' => false,
        'message' => 'This test harness accepts local loopback requests only.',
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    climaRateLimitTestRespond(405, [
        'success' => false,
        'message' => 'The local test harness accepts GET requests only.',
    ]);
}

$action = $_GET['action'] ?? null;
$runId = $_GET['run_id'] ?? null;
$endpoint = $_GET['endpoint'] ?? null;

if (
    !is_string($action) ||
    !is_string($runId) ||
    !preg_match('/^[a-f0-9]{32}$/D', $runId) ||
    !in_array($action, ['health', 'window', 'consume', 'cleanup'], true)
) {
    climaRateLimitTestRespond(400, [
        'success' => false,
        'message' => 'The local test request is malformed.',
    ]);
}

if (
    !in_array($action, ['health', 'cleanup'], true) &&
    (!is_string($endpoint) || !in_array($endpoint, ['weather', 'location_search'], true))
) {
    climaRateLimitTestRespond(400, [
        'success' => false,
        'message' => 'A supported test endpoint is required.',
    ]);
}

// This response confirms that the loopback server can serve HTTP without
// depending on database connectivity or HMAC configuration.
if ($action === 'health') {
    climaRateLimitTestRespond(200, [
        'success' => true,
        'ready' => true,
    ]);
}

require_once __DIR__ . '/../../backend/helpers/api_rate_limits.php';

try {
    $pdo = climaGetProtectionPdo();

    if ($action === 'cleanup') {
        $deletedRows = climaRateLimitTestCleanup($pdo, $runId);
        climaRateLimitTestRespond(200, [
            'success' => true,
            'deleted_rows' => $deletedRows,
        ]);
    }

    $policy = climaRateLimitTestRules($endpoint, $runId);

    if ($action === 'window') {
        $databaseNow = climaRateLimitDatabaseTime($pdo);
        $windowSeconds = $policy['window_seconds'];
        $windowStart = intdiv($databaseNow, $windowSeconds) * $windowSeconds;

        climaRateLimitTestRespond(200, [
            'success' => true,
            'limit' => $policy['limit'],
            'window_seconds' => $windowSeconds,
            'window_start_epoch' => $windowStart,
            'seconds_remaining' => $windowStart + $windowSeconds - $databaseNow,
            'aggregate_limit' => $policy['aggregate_limit'],
        ]);
    }

    if (climaRateLimitConsume($pdo, $policy['rules'])) {
        climaRateLimitTestRespond(200, ['success' => true]);
    }

    if ($endpoint === 'weather') {
        climaRateLimitTestRespond(429, [
            'error' => 'Too many weather requests. Please try again later.',
        ]);
    }

    climaRateLimitTestRespond(429, [
        'success' => false,
        'message' => 'Too many location searches. Please try again shortly.',
    ]);
} catch (Throwable $error) {
    // A protection failure is reported as a generic test error, never as a bypass.
    climaRateLimitTestRespond(503, [
        'success' => false,
        'message' => 'The local rate-limit test could not access protection storage.',
    ]);
}
