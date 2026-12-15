<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(0);

require_once __DIR__ . '/../../../backend/config/dbconnection.php';
require_once __DIR__ . '/../../../backend/helpers/api_rate_limits.php';
require_once __DIR__ . '/../../../backend/helpers/password_change.php';
require_once __DIR__ . '/../../../backend/helpers/weather_api_cache.php';
require_once __DIR__ . '/common.php';

function workerOutput(string $result): never
{
    echo json_encode(['result' => $result], JSON_THROW_ON_ERROR);
    exit(0);
}

try {
    if (
        PHP_SAPI !== 'cli' || $argc !== 4 ||
        !preg_match('/^[a-z0-9_-]{1,32}$/D', $argv[1]) ||
        !preg_match('/^[a-z0-9_-]{1,48}$/D', $argv[2])
    ) {
        workerOutput('invalid_worker_request');
    }

    $scenario = $argv[1];
    $workerId = $argv[2];
    $barrierDirectory = $argv[3];
    $root = realpath(sys_get_temp_dir());
    $barrier = realpath($barrierDirectory);
    if ($root === false || $barrier === false || !str_starts_with($barrier . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)) {
        workerOutput('invalid_barrier');
    }

    $raw = stream_get_contents(STDIN, 16385);
    $payload = json_decode(is_string($raw) ? $raw : '', true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) {
        workerOutput('invalid_payload');
    }

    $pdo = getPDO();
    climaTidbAssertIsolated($pdo);

    if (file_put_contents($barrier . '/' . $workerId . '.ready', 'ready', LOCK_EX) === false) {
        workerOutput('barrier_failed');
    }

    $deadline = microtime(true) + 15.0;
    while (!is_file($barrier . '/go')) {
        if (microtime(true) >= $deadline) {
            workerOutput('barrier_timeout');
        }
        usleep(20000);
    }

    if ($scenario === 'password') {
        $sessionDirectory = getenv('CLIMA_TIDB_TEST_SESSION_DIR');
        if (!is_string($sessionDirectory) || !is_dir($sessionDirectory) || !chmod($sessionDirectory, 0700)) {
            workerOutput('session_storage_unavailable');
        }
        session_save_path($sessionDirectory);
        $_SERVER['REQUEST_METHOD'] = 'CLI';
        startClimaSession();
        $_SESSION = [
            'user_id' => (int) $payload['user_id'],
            'session_version' => (int) $payload['session_version'],
            'clima_authenticated_at' => time(),
            'clima_last_activity_at' => time(),
        ];

        try {
            $version = climaPersistPasswordChange(
                $pdo,
                (int) $payload['user_id'],
                (string) $payload['original_hash'],
                (int) $payload['session_version'],
                (string) $payload['new_hash']
            );
            workerOutput('password_changed_' . $version);
        } catch (ClimaPasswordChangeConflictException) {
            workerOutput('password_conflict');
        }
    }

    if ($scenario === 'rate_limit') {
        $allowed = climaRateLimitConsume($pdo, [[
            'scope' => (string) $payload['scope'],
            'bucket_key' => (string) $payload['bucket_key'],
            'limit' => (int) $payload['limit'],
            'window_seconds' => (int) $payload['window_seconds'],
        ]]);
        workerOutput($allowed ? 'allowed' : 'blocked');
    }

    if ($scenario === 'cache_lease') {
        $token = climaWeatherCacheAcquireRefreshLease(
            $pdo,
            (string) $payload['cache_key'],
            'current_weather',
            30
        );
        workerOutput(is_string($token) ? 'lease_acquired' : 'lease_busy');
    }

    workerOutput('unknown_scenario');
} catch (Throwable $error) {
    // Child diagnostics can contain connection details, so the parent receives only a fixed result.
    workerOutput('worker_error');
}
