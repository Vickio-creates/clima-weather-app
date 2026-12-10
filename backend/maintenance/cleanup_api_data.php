<?php

declare(strict_types=1);

// Keep this maintenance operation available to scheduled CLI jobs only.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/dbconnection.php';
require_once __DIR__ . '/../helpers/api_rate_limits.php';
require_once __DIR__ . '/../helpers/login_attempts.php';

try {
    // Reuse the application's PDO setup so cleanup follows the same database configuration.
    $pdo = getPDO();
    $deletedRows = climaCleanupExpiredApiData($pdo, 500);
    $loginAttemptRows = climaCleanupExpiredLoginAttempts($pdo, 500);
    $cacheRows = $deletedRows['cache_rows'] ?? null;
    $rateLimitRows = $deletedRows['rate_limit_rows'] ?? null;

    if (!is_int($cacheRows) || !is_int($rateLimitRows) || !is_int($loginAttemptRows)) {
        throw new RuntimeException('The cleanup helper returned an unexpected result.');
    }

    fwrite(
        STDOUT,
        sprintf(
            "Removed %d expired weather cache entries, %d rate-limit counters, and %d stale login-attempt records.\n",
            $cacheRows,
            $rateLimitRows,
            $loginAttemptRows
        )
    );
    exit(0);
} catch (Throwable $error) {
    // Keep database and SQL details out of scheduled-task logs and return failure to the scheduler.
    fwrite(STDERR, "API data cleanup failed. Check the CLI PHP configuration and database connection.\n");
    exit(1);
}
