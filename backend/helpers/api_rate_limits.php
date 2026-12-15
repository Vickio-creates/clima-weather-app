<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/dbconnection.php';
require_once __DIR__ . '/response.php';

final class ClimaApiProtectionException extends RuntimeException
{
}

/**
 * Return the configured HMAC secret without exposing its value.
 * The same secret pseudonymizes client identities and cache keys.
 */
function climaProtectionHmacKey(): string
{
    static $key = null;

    if (is_string($key)) {
        return $key;
    }

    $configuredKey = getenv('CLIMA_RATE_LIMIT_HMAC_KEY');

    if (!is_string($configuredKey) || strlen($configuredKey) < 32) {
        throw new ClimaApiProtectionException(
            'API protection is not configured.'
        );
    }

    $key = $configuredKey;

    return $key;
}

/**
 * Return PDO for protection storage and translate connection failures into a
 * generic exception that callers can map to HTTP 503.
 */
function climaGetProtectionPdo(): PDO
{
    try {
        return getPDO();
    } catch (Throwable $error) {
        throw new ClimaApiProtectionException(
            'API protection storage is unavailable.',
            0,
            $error
        );
    }
}

/**
 * Resolve the request identity without returning or storing a raw IP address.
 * Authenticated IDs come only from the server-side PHP session.
 */
function climaResolveRequestIdentity(): array
{
    $secret = climaProtectionHmacKey();
    $ipKey = climaResolveRateLimitIpKey($secret);
    $userId = climaReadAuthenticatedSessionUserId();

    if ($userId === null) {
        return [
            'principal_type' => 'anonymous',
            'principal_key' => $ipKey,
            'ip_key' => $ipKey,
        ];
    }

    return [
        'principal_type' => 'authenticated',
        'principal_key' => hash_hmac('sha256', "user\0" . $userId, $secret),
        'ip_key' => $ipKey,
    ];
}

/** Resolve only the pseudonymous network identity when authentication is not yet established. */
function climaResolveRateLimitIpKey(?string $secret = null): string
{
    $secret ??= climaProtectionHmacKey();
    return hash_hmac('sha256', "ip\0" . climaResolveCanonicalClientIp(), $secret);
}

/**
 * Build the selected Round 2 request limits for an endpoint and identity.
 */
function climaRateLimitRulesForRequest(string $endpoint, array $identity): array
{
    $principalType = $identity['principal_type'] ?? null;
    $principalKey = $identity['principal_key'] ?? null;
    $ipKey = $identity['ip_key'] ?? null;

    if (
        !in_array($principalType, ['anonymous', 'authenticated'], true) ||
        !is_string($principalKey) ||
        !preg_match('/^[a-f0-9]{64}$/D', $principalKey) ||
        !is_string($ipKey) ||
        !preg_match('/^[a-f0-9]{64}$/D', $ipKey)
    ) {
        throw new InvalidArgumentException('A valid Clima request identity is required.');
    }

    if ($endpoint === 'weather') {
        $rules = [[
            'scope' => 'weather_ip_aggregate',
            'bucket_key' => $ipKey,
            'limit' => 300,
            'window_seconds' => 600,
        ]];

        $rules[] = $principalType === 'authenticated'
            ? [
                'scope' => 'weather_user',
                'bucket_key' => $principalKey,
                'limit' => 60,
                'window_seconds' => 600,
            ]
            : [
                'scope' => 'weather_anonymous_ip',
                'bucket_key' => $ipKey,
                'limit' => 30,
                'window_seconds' => 600,
            ];

        return $rules;
    }

    if ($endpoint === 'location_search') {
        return [$principalType === 'authenticated'
            ? [
                'scope' => 'location_search_user',
                'bucket_key' => $principalKey,
                'limit' => 60,
                'window_seconds' => 60,
            ]
            : [
                'scope' => 'location_search_anonymous_ip',
                'bucket_key' => $ipKey,
                'limit' => 30,
                'window_seconds' => 60,
            ]];
    }

    if ($endpoint === 'recommendations') {
        // A user can request recommendations while visiting several pages or
        // refreshing one page; these limits still bound costly Python workers.
        return [
            [
                'scope' => 'recommendations_ip_aggregate',
                'bucket_key' => $ipKey,
                'limit' => 60,
                'window_seconds' => 60,
            ],
            $principalType === 'authenticated'
                ? [
                    'scope' => 'recommendations_user',
                    'bucket_key' => $principalKey,
                    'limit' => 12,
                    'window_seconds' => 60,
                ]
                : [
                    'scope' => 'recommendations_anonymous_ip',
                    'bucket_key' => $ipKey,
                    'limit' => 6,
                    'window_seconds' => 60,
                ],
        ];
    }

    if ($endpoint === 'alerts') {
        // Dashboard checks and Alerts-page refreshes are occasional, but each evaluation can access weather and run Python.
        return [
            [
                'scope' => 'alerts_ip_aggregate',
                'bucket_key' => $ipKey,
                'limit' => 60,
                'window_seconds' => 60,
            ],
            $principalType === 'authenticated'
                ? [
                    'scope' => 'alerts_user',
                    'bucket_key' => $principalKey,
                    'limit' => 12,
                    'window_seconds' => 60,
                ]
                : [
                    'scope' => 'alerts_anonymous_ip',
                    'bucket_key' => $ipKey,
                    'limit' => 6,
                    'window_seconds' => 60,
                ],
        ];
    }

    if ($endpoint === 'auth_login') {
        // This 30-per-15-minute IP limit is shared by all accounts behind a source.
        return [[
            'scope' => 'auth_login_ip',
            'bucket_key' => $ipKey,
            'limit' => 30,
            'window_seconds' => 900,
        ]];
    }

    if ($endpoint === 'auth_register') {
        // Ten hourly registrations allow a small pilot cohort and retries while
        // still bounding automated account creation from one client IP.
        return [[
            'scope' => 'auth_register_ip',
            'bucket_key' => $ipKey,
            'limit' => 10,
            'window_seconds' => 3600,
        ]];
    }

    if ($endpoint === 'password_change') {
        if ($principalType !== 'authenticated') {
            throw new InvalidArgumentException('An authenticated request identity is required.');
        }

        // Separate account and network ceilings constrain guessing without one shared IP disabling many accounts.
        return [
            [
                'scope' => 'auth_password_change_user',
                'bucket_key' => $principalKey,
                'limit' => 5,
                'window_seconds' => 900,
            ],
            [
                'scope' => 'auth_password_change_ip',
                'bucket_key' => $ipKey,
                'limit' => 20,
                'window_seconds' => 900,
            ],
        ];
    }

    throw new InvalidArgumentException('Unsupported Clima API rate-limit endpoint.');
}

/**
 * Build privacy-preserving login limits for one normalized email and source IP.
 * Eight requests per account/IP stop one source from freezing an account for
 * everyone else. The 60-per-account window still bounds distributed traffic;
 * shared networks continue to share the separate 30-per-IP allowance.
 */
function climaRateLimitRulesForLoginAccount(string $email, array $identity): array
{
    $normalizedEmail = strtolower(trim($email));
    $ipKey = $identity['ip_key'] ?? null;

    if (
        $normalizedEmail === '' ||
        strlen($normalizedEmail) > 190 ||
        filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false ||
        !is_string($ipKey) ||
        !preg_match('/^[a-f0-9]{64}$/D', $ipKey)
    ) {
        throw new InvalidArgumentException('A normalized login identity is required.');
    }

    $secret = climaProtectionHmacKey();
    $accountKey = hash_hmac('sha256', "login-account\0" . $normalizedEmail, $secret);
    $accountIpKey = hash_hmac(
        'sha256',
        "login-account-ip\0" . $accountKey . "\0" . $ipKey,
        $secret
    );

    return [
        [
            'scope' => 'auth_login_account_ip',
            'bucket_key' => $accountIpKey,
            'limit' => 8,
            'window_seconds' => 900,
        ],
        [
            'scope' => 'auth_login_account',
            'bucket_key' => $accountKey,
            'limit' => 60,
            'window_seconds' => 900,
        ],
    ];
}

/**
 * Atomically consume all supplied fixed-window limits or none of them.
 * Windows are aligned to epoch boundaries, so requests on both sides of a
 * boundary can permit a short burst across adjacent windows.
 * Database locks are held only while counters are read and updated.
 */
function climaRateLimitConsume(PDO $pdo, array $rules): bool
{
    $validatedRules = climaValidateRateLimitRules($rules);

    try {
        if (!$pdo->beginTransaction()) {
            throw new RuntimeException('Could not start a rate-limit transaction.');
        }
        $databaseNow = climaRateLimitDatabaseTime($pdo);

        foreach ($validatedRules as &$rule) {
            $rule['window_start_epoch'] = intdiv(
                $databaseNow,
                $rule['window_seconds']
            ) * $rule['window_seconds'];
            $rule['expires_at'] = gmdate(
                'Y-m-d H:i:s',
                $rule['window_start_epoch'] + $rule['window_seconds'] + 86400
            );
        }
        unset($rule);

        usort($validatedRules, static function (array $left, array $right): int {
            return strcmp(
                $left['scope'] . "\0" . $left['bucket_key'] . "\0" . $left['window_seconds'],
                $right['scope'] . "\0" . $right['bucket_key'] . "\0" . $right['window_seconds']
            );
        });

        $insert = $pdo->prepare(
            'INSERT IGNORE INTO api_rate_limit_counters
                (scope, bucket_key, window_seconds, window_start_epoch,
                 request_count, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, 0, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
        );

        foreach ($validatedRules as $rule) {
            $insert->execute([
                $rule['scope'],
                $rule['bucket_key'],
                $rule['window_seconds'],
                $rule['window_start_epoch'],
                $rule['expires_at'],
            ]);
        }

        $select = $pdo->prepare(
            'SELECT window_start_epoch, request_count
             FROM api_rate_limit_counters
             WHERE scope = ? AND bucket_key = ? AND window_seconds = ?
             FOR UPDATE'
        );
        $currentCounts = [];

        foreach ($validatedRules as $index => $rule) {
            $select->execute([
                $rule['scope'],
                $rule['bucket_key'],
                $rule['window_seconds'],
            ]);
            $row = $select->fetch();

            if (!$row) {
                throw new RuntimeException('Could not load a rate-limit counter.');
            }

            $count = (int) $row['window_start_epoch'] === $rule['window_start_epoch']
                ? (int) $row['request_count']
                : 0;

            if ($count >= $rule['limit']) {
                if (!$pdo->commit()) {
                    throw new RuntimeException('Could not commit a rate-limit transaction.');
                }
                return false;
            }

            $currentCounts[$index] = $count;
        }

        $update = $pdo->prepare(
            'UPDATE api_rate_limit_counters
             SET window_start_epoch = ?, request_count = ?, expires_at = ?,
                 updated_at = UTC_TIMESTAMP()
             WHERE scope = ? AND bucket_key = ? AND window_seconds = ?'
        );

        foreach ($validatedRules as $index => $rule) {
            $update->execute([
                $rule['window_start_epoch'],
                $currentCounts[$index] + 1,
                $rule['expires_at'],
                $rule['scope'],
                $rule['bucket_key'],
                $rule['window_seconds'],
            ]);
        }

        if (!$pdo->commit()) {
            throw new RuntimeException('Could not commit a rate-limit transaction.');
        }

        return true;
    } catch (Throwable $error) {
        climaRollbackProtectionTransaction($pdo);

        throw new ClimaApiProtectionException(
            'API rate-limit storage is unavailable.',
            0,
            $error
        );
    }
}

/**
 * Delete a bounded number of expired cache and rate-limit rows.
 */
function climaCleanupExpiredApiData(PDO $pdo, int $batchSize = 500): array
{
    $batchSize = max(1, min(5000, $batchSize));

    try {
        $deleteCache = $pdo->exec(
            'DELETE FROM weather_api_cache
             WHERE (expires_at IS NULL OR expires_at <= UTC_TIMESTAMP())
               AND (refresh_until IS NULL OR refresh_until <= UTC_TIMESTAMP())
             LIMIT ' . $batchSize
        );
        $deleteLimits = $pdo->exec(
            'DELETE FROM api_rate_limit_counters
             WHERE expires_at <= UTC_TIMESTAMP()
             LIMIT ' . $batchSize
        );

        return [
            'cache_rows' => (int) $deleteCache,
            'rate_limit_rows' => (int) $deleteLimits,
        ];
    } catch (Throwable $error) {
        throw new ClimaApiProtectionException(
            'API protection cleanup is unavailable.',
            0,
            $error
        );
    }
}

function climaValidateRateLimitRules(array $rules): array
{
    if (!$rules || count($rules) > 8) {
        throw new InvalidArgumentException('A valid set of rate-limit rules is required.');
    }

    $validatedRules = [];
    $seen = [];

    foreach ($rules as $rule) {
        if (!is_array($rule)) {
            throw new InvalidArgumentException('Invalid rate-limit rule.');
        }

        $scope = $rule['scope'] ?? null;
        $bucketKey = $rule['bucket_key'] ?? null;
        $limit = $rule['limit'] ?? null;
        $windowSeconds = $rule['window_seconds'] ?? null;

        if (
            !is_string($scope) ||
            !preg_match('/^[a-z][a-z0-9_]{0,47}$/D', $scope) ||
            !is_string($bucketKey) ||
            !preg_match('/^[a-f0-9]{64}$/D', $bucketKey) ||
            !is_int($limit) ||
            $limit < 1 ||
            $limit > 1000000 ||
            !is_int($windowSeconds) ||
            $windowSeconds < 1 ||
            $windowSeconds > 65535
        ) {
            throw new InvalidArgumentException('Invalid rate-limit rule.');
        }

        $uniqueKey = $scope . "\0" . $bucketKey . "\0" . $windowSeconds;

        if (isset($seen[$uniqueKey])) {
            throw new InvalidArgumentException('Duplicate rate-limit rule.');
        }

        $seen[$uniqueKey] = true;
        $validatedRules[] = [
            'scope' => $scope,
            'bucket_key' => $bucketKey,
            'limit' => $limit,
            'window_seconds' => $windowSeconds,
        ];
    }

    return $validatedRules;
}

/**
 * Best-effort rollback that never hides the exception that caused the failure.
 */
function climaRollbackProtectionTransaction(PDO $pdo): void
{
    try {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    } catch (Throwable $rollbackError) {
        // Keep the original failure so callers can return their controlled 503.
    }
}

function climaRateLimitDatabaseTime(PDO $pdo): int
{
    try {
        $now = $pdo->query('SELECT UNIX_TIMESTAMP(UTC_TIMESTAMP())')->fetchColumn();

        if (!is_string($now) && !is_int($now)) {
            throw new RuntimeException('Could not read the database clock.');
        }

        return (int) $now;
    } catch (Throwable $error) {
        throw new ClimaApiProtectionException(
            'API rate-limit storage is unavailable.',
            0,
            $error
        );
    }
}

function climaReadAuthenticatedSessionUserId(): ?int
{
    $openedSession = false;

    if (session_status() !== PHP_SESSION_ACTIVE) {
        if (!isset($_COOKIE['CLIMA_SESSION']) || !is_string($_COOKIE['CLIMA_SESSION'])) {
            return null;
        }

        $strictMode = ini_get('session.use_strict_mode');
        if ($strictMode !== '1' && ini_set('session.use_strict_mode', '1') === false) {
            throw new ClimaApiProtectionException(
                'Authenticated request identity is unavailable.'
            );
        }

        startClimaSession();
        $openedSession = session_status() === PHP_SESSION_ACTIVE;

        if (!$openedSession) {
            throw new ClimaApiProtectionException(
                'Authenticated request identity is unavailable.'
            );
        }
    }

    try {
        $userId = $_SESSION['user_id'] ?? null;

        if (is_int($userId) && $userId > 0) {
            return $userId;
        }

        if (is_string($userId) && preg_match('/^[1-9]\d*$/D', $userId)) {
            $validatedId = filter_var($userId, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);

            return $validatedId === false ? null : $validatedId;
        }

        return null;
    } finally {
        if ($openedSession && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
}

function climaResolveCanonicalClientIp(): string
{
    if (strtolower(trim((string) getenv('RENDER'))) === 'true') {
        return climaResolveRenderIngressClientIp($_SERVER);
    }

    $remoteAddress = $_SERVER['REMOTE_ADDR'] ?? null;

    if (!is_string($remoteAddress)) {
        throw new ClimaApiProtectionException('Client identity is unavailable.');
    }

    $remoteIp = climaNormalizeIpAddress($remoteAddress);

    if ($remoteIp === null) {
        throw new ClimaApiProtectionException('Client identity is unavailable.');
    }

    $trustedProxies = climaConfiguredTrustedProxies();

    if (!climaAddressIsTrustedProxy($remoteIp, $trustedProxies)) {
        return $remoteIp;
    }

    $forwardedFor = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;

    if (!is_string($forwardedFor) || $forwardedFor === '' || strlen($forwardedFor) > 4096) {
        return $remoteIp;
    }

    $forwardedAddresses = explode(',', $forwardedFor);

    if (count($forwardedAddresses) > 16) {
        return $remoteIp;
    }

    $chain = [];

    foreach ($forwardedAddresses as $address) {
        $normalizedAddress = climaNormalizeIpAddress(trim($address));

        if ($normalizedAddress === null) {
            return $remoteIp;
        }

        $chain[] = $normalizedAddress;
    }

    $chain[] = $remoteIp;

    for ($index = count($chain) - 1; $index >= 0; $index--) {
        if (climaAddressIsTrustedProxy($chain[$index], $trustedProxies)) {
            continue;
        }

        return $chain[$index];
    }

    return $remoteIp;
}

/** Use the Cloudflare address only within Render Free's documented public-ingress boundary. */
function climaResolveRenderIngressClientIp(array $server): string
{
    $headerValue = $server['HTTP_CF_CONNECTING_IP'] ?? null;
    $clientIp = is_string($headerValue)
        ? climaNormalizeIpAddress(trim($headerValue))
        : null;

    if ($clientIp === null) {
        throw new ClimaApiProtectionException('Client identity is unavailable.');
    }

    return $clientIp;
}

function climaNormalizeIpAddress(string $address): ?string
{
    $packed = @inet_pton($address);

    if (!is_string($packed)) {
        return null;
    }

    // Treat IPv4-mapped IPv6 addresses as their canonical IPv4 address.
    if (
        strlen($packed) === 16 &&
        substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff"
    ) {
        $packed = substr($packed, 12);
    }

    $normalized = inet_ntop($packed);

    return is_string($normalized) ? strtolower($normalized) : null;
}

function climaConfiguredTrustedProxies(): array
{
    $configured = getenv('CLIMA_TRUSTED_PROXIES');

    if (!is_string($configured) || trim($configured) === '') {
        return [];
    }

    $trustedRanges = [];

    foreach (explode(',', $configured) as $range) {
        $range = trim($range);

        if ($range === '') {
            throw new ClimaApiProtectionException('Trusted proxy configuration is invalid.');
        }

        $parts = explode('/', $range, 2);
        $normalizedAddress = climaNormalizeIpAddress($parts[0]);

        if ($normalizedAddress === null) {
            throw new ClimaApiProtectionException('Trusted proxy configuration is invalid.');
        }

        $packed = inet_pton($normalizedAddress);
        $maxPrefix = strlen((string) $packed) * 8;

        if (isset($parts[1])) {
            if ($parts[1] === '' || !ctype_digit($parts[1])) {
                throw new ClimaApiProtectionException('Trusted proxy configuration is invalid.');
            }

            $prefix = (int) $parts[1];
        } else {
            $prefix = $maxPrefix;
        }

        if ($prefix < 0 || $prefix > $maxPrefix) {
            throw new ClimaApiProtectionException('Trusted proxy configuration is invalid.');
        }

        $trustedRanges[] = [
            'packed' => $packed,
            'prefix' => $prefix,
        ];
    }

    return $trustedRanges;
}

function climaAddressIsTrustedProxy(string $address, array $trustedRanges): bool
{
    $packedAddress = inet_pton($address);

    if (!is_string($packedAddress)) {
        return false;
    }

    foreach ($trustedRanges as $range) {
        if (strlen($packedAddress) !== strlen($range['packed'])) {
            continue;
        }

        $prefix = $range['prefix'];
        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;

        if (substr($packedAddress, 0, $fullBytes) !== substr($range['packed'], 0, $fullBytes)) {
            continue;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remainingBits)) & 0xff;

        if (
            (ord($packedAddress[$fullBytes]) & $mask) ===
            (ord($range['packed'][$fullBytes]) & $mask)
        ) {
            return true;
        }
    }

    return false;
}
