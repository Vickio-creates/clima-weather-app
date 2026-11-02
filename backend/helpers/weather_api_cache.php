<?php

declare(strict_types=1);

require_once __DIR__ . '/api_rate_limits.php';

/**
 * Create a stable, keyed cache identifier without storing the raw parameters.
 */
function climaBuildWeatherCacheKey(string $cacheType, array $parameters): string
{
    if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $cacheType)) {
        throw new InvalidArgumentException('Invalid weather cache type.');
    }

    $canonicalParameters = climaCanonicalizeCacheValue($parameters);
    $encodedParameters = json_encode(
        [$cacheType, $canonicalParameters],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    if ($encodedParameters === false) {
        throw new ClimaApiProtectionException('Weather cache key could not be created.');
    }

    return hash_hmac('sha256', "cache\0" . $encodedParameters, climaProtectionHmacKey());
}

/** Return the initial Round 2 cache TTL for a validated result. */
function climaWeatherCacheTtlSeconds(string $cacheType, bool $isEmptyResult = false): int
{
    if ($cacheType === 'current_weather') {
        if ($isEmptyResult) {
            throw new InvalidArgumentException('Current weather cannot be an empty geocoding result.');
        }

        return 600;
    }

    if ($cacheType === 'forecast') {
        if ($isEmptyResult) {
            throw new InvalidArgumentException('A forecast cannot be an empty geocoding result.');
        }

        return 1800;
    }

    if ($cacheType === 'geocoding') {
        return $isEmptyResult ? 600 : 86400;
    }

    throw new InvalidArgumentException('Unsupported weather cache type.');
}

/** Return a decoded fresh payload or null for a miss/expired entry. */
function climaWeatherCacheGet(PDO $pdo, string $cacheKey): ?array
{
    climaValidateWeatherCacheKey($cacheKey);

    try {
        $stmt = $pdo->prepare(
            'SELECT payload_json
             FROM weather_api_cache
             WHERE cache_key = ?
               AND payload_json IS NOT NULL
               AND expires_at > UTC_TIMESTAMP()
             LIMIT 1'
        );
        $stmt->execute([$cacheKey]);
        $payloadJson = $stmt->fetchColumn();

        if (!is_string($payloadJson)) {
            return null;
        }

        return climaDecodeWeatherCachePayload($payloadJson);
    } catch (Throwable $error) {
        throw new ClimaApiProtectionException(
            'Weather cache storage is unavailable.',
            0,
            $error
        );
    }
}

/**
 * Claim a short database lease before refreshing one cache key.
 * The transaction ends before callers make any external request.
 *
 * Existing OpenWeather requests have 10-second total timeouts. The 30-second
 * default covers two sequential requests plus a margin. Callers that perform
 * longer work under one lease must choose a lease longer than the combined
 * upstream timeout budget plus processing margin. Lease durations must be at
 * least 30 seconds and can be configured up to 120 seconds.
 */
function climaWeatherCacheAcquireRefreshLease(
    PDO $pdo,
    string $cacheKey,
    string $cacheType,
    int $leaseSeconds = 30
): ?string {
    climaValidateWeatherCacheKey($cacheKey);

    if (
        !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $cacheType) ||
        $leaseSeconds < 30 ||
        $leaseSeconds > 120
    ) {
        throw new InvalidArgumentException('Invalid weather cache refresh lease.');
    }

    try {
        if (!$pdo->beginTransaction()) {
            throw new RuntimeException('Could not start a weather-cache transaction.');
        }

        $insert = $pdo->prepare(
            'INSERT IGNORE INTO weather_api_cache
                (cache_key, cache_type, payload_json, expires_at, refresh_token,
                 refresh_until, created_at, updated_at)
             VALUES (?, ?, NULL, NULL, NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
        );
        $insert->execute([$cacheKey, $cacheType]);

        $select = $pdo->prepare(
            'SELECT cache_type, payload_json,
                    (expires_at > UTC_TIMESTAMP()) AS is_unexpired,
                    (refresh_token IS NOT NULL AND refresh_until > UTC_TIMESTAMP()) AS lease_active
             FROM weather_api_cache
             WHERE cache_key = ?
             FOR UPDATE'
        );
        $select->execute([$cacheKey]);
        $row = $select->fetch();

        if (!$row || $row['cache_type'] !== $cacheType) {
            throw new RuntimeException('Could not load the weather cache entry.');
        }

        $cachedPayload = is_string($row['payload_json'])
            ? climaDecodeWeatherCachePayload($row['payload_json'])
            : null;
        $hasFreshPayload = (int) $row['is_unexpired'] === 1 && $cachedPayload !== null;

        if ($hasFreshPayload || (int) $row['lease_active'] === 1) {
            if (!$pdo->commit()) {
                throw new RuntimeException('Could not commit a weather-cache transaction.');
            }
            return null;
        }

        $leaseToken = bin2hex(random_bytes(16));
        $update = $pdo->prepare(
            'UPDATE weather_api_cache
             SET refresh_token = ?,
                 refresh_until = TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP()),
                 updated_at = UTC_TIMESTAMP()
             WHERE cache_key = ?'
        );
        $update->execute([$leaseToken, $leaseSeconds, $cacheKey]);
        if (!$pdo->commit()) {
            throw new RuntimeException('Could not commit a weather-cache transaction.');
        }

        return $leaseToken;
    } catch (Throwable $error) {
        climaRollbackProtectionTransaction($pdo);

        throw new ClimaApiProtectionException(
            'Weather cache storage is unavailable.',
            0,
            $error
        );
    }
}

/**
 * Store a validated payload only while the caller still owns the refresh lease.
 * The TTL must match policy; isEmptyResult identifies validated empty geocoding results.
 */
function climaWeatherCacheStore(
    PDO $pdo,
    string $cacheKey,
    string $cacheType,
    array $payload,
    int $ttlSeconds,
    string $leaseToken,
    bool $isEmptyResult
): bool {
    climaValidateWeatherCacheKey($cacheKey);

    $approvedTtlSeconds = climaWeatherCacheTtlSeconds($cacheType, $isEmptyResult);

    if (
        $ttlSeconds !== $approvedTtlSeconds ||
        !preg_match('/^[a-f0-9]{32}$/D', $leaseToken)
    ) {
        throw new InvalidArgumentException('Invalid weather cache entry or cache TTL.');
    }

    $payloadJson = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    if ($payloadJson === false) {
        throw new ClimaApiProtectionException('Weather cache payload could not be encoded.');
    }

    try {
        $stmt = $pdo->prepare(
            'UPDATE weather_api_cache
             SET cache_type = ?, payload_json = ?,
                 expires_at = TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP()),
                 refresh_token = NULL, refresh_until = NULL,
                 updated_at = UTC_TIMESTAMP()
             WHERE cache_key = ? AND refresh_token = ?'
        );
        $stmt->execute([$cacheType, $payloadJson, $ttlSeconds, $cacheKey, $leaseToken]);

        return $stmt->rowCount() === 1;
    } catch (Throwable $error) {
        throw new ClimaApiProtectionException(
            'Weather cache storage is unavailable.',
            0,
            $error
        );
    }
}

/** Release a refresh lease after an upstream error or failed validation. */
function climaWeatherCacheReleaseRefreshLease(PDO $pdo, string $cacheKey, string $leaseToken): void
{
    climaValidateWeatherCacheKey($cacheKey);

    if (!preg_match('/^[a-f0-9]{32}$/D', $leaseToken)) {
        throw new InvalidArgumentException('Invalid weather cache refresh lease.');
    }

    try {
        $stmt = $pdo->prepare(
            'UPDATE weather_api_cache
             SET refresh_token = NULL, refresh_until = NULL,
                 updated_at = UTC_TIMESTAMP()
             WHERE cache_key = ? AND refresh_token = ?'
        );
        $stmt->execute([$cacheKey, $leaseToken]);
    } catch (Throwable $error) {
        throw new ClimaApiProtectionException(
            'Weather cache storage is unavailable.',
            0,
            $error
        );
    }
}

function climaValidateWeatherCacheKey(string $cacheKey): void
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $cacheKey)) {
        throw new InvalidArgumentException('Invalid weather cache key.');
    }
}

function climaCanonicalizeCacheValue($value)
{
    if (!is_array($value)) {
        if (is_object($value) || is_resource($value)) {
            throw new InvalidArgumentException('Cache key parameters must be scalar values or arrays.');
        }

        return $value;
    }

    if (!array_is_list($value)) {
        ksort($value, SORT_STRING);
    }

    foreach ($value as $key => $nestedValue) {
        $value[$key] = climaCanonicalizeCacheValue($nestedValue);
    }

    return $value;
}

function climaDecodeWeatherCachePayload(string $payloadJson): ?array
{
    try {
        $payload = json_decode($payloadJson, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        return null;
    }

    return is_array($payload) ? $payload : null;
}
