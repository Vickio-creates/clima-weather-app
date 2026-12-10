<?php

declare(strict_types=1);

require_once __DIR__ . '/response.php';
require_once __DIR__ . '/api_rate_limits.php';

const CLIMA_AUTH_REQUEST_MAX_BYTES = 8192;
// This fixed Argon2id hash equalizes the expensive password check for unknown accounts.
const CLIMA_AUTH_DUMMY_PASSWORD_HASH = '$argon2id$v=19$m=65536,t=4,p=1$9ky2/G1s8KlpfNArpT3Hkg$KvbO5ryCmNSjV44XyFnx5+3Li7IT4CoIxoXqd/tpwiM';

final class ClimaAuthRequestException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus)
    {
        parent::__construct($message);
    }
}

final class ClimaAuthProtectionException extends RuntimeException
{
}

/** Apply one consistent method, origin, content-type and size boundary to auth JSON requests. */
function climaAuthValidateRequestMetadata(array $server, string $method = 'POST'): void
{
    if (($server['REQUEST_METHOD'] ?? '') !== $method) {
        throw new ClimaAuthRequestException('This request method is not allowed.', 405);
    }

    if ($method === 'GET') {
        return;
    }

    if (!climaAuthHasValidRequestOrigin($server)) {
        throw new ClimaAuthRequestException('The request origin could not be verified.', 403);
    }

    $contentType = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        throw new ClimaAuthRequestException('Send this request as JSON.', 415);
    }

    $contentLength = $server['CONTENT_LENGTH'] ?? null;
    if ($contentLength !== null && $contentLength !== '') {
        if (!is_scalar($contentLength) || !ctype_digit((string) $contentLength)) {
            throw new ClimaAuthRequestException('The request size is invalid.', 400);
        }
        if ((int) $contentLength > CLIMA_AUTH_REQUEST_MAX_BYTES) {
            throw new ClimaAuthRequestException('The request body is too large.', 413);
        }
    }
}

/** Require an exact same-origin browser request, including trusted-proxy HTTPS. */
function climaAuthHasValidRequestOrigin(array $server): bool
{
    $origin = $server['HTTP_ORIGIN'] ?? null;
    $host = $server['HTTP_HOST'] ?? null;
    if (!is_string($origin) || !is_string($host) || $origin === '' || $host === '') {
        return false;
    }

    $scheme = climaRequestIsSecure($server) ? 'https' : 'http';
    $originParts = parse_url($origin);
    $requestParts = parse_url($scheme . '://' . $host);
    if (!is_array($originParts) || !is_array($requestParts)) {
        return false;
    }

    if (
        isset($originParts['user']) || isset($originParts['pass']) ||
        isset($originParts['path']) || isset($originParts['query']) || isset($originParts['fragment']) ||
        isset($requestParts['user']) || isset($requestParts['pass']) ||
        isset($requestParts['path']) || isset($requestParts['query']) || isset($requestParts['fragment']) ||
        strtolower((string) ($originParts['scheme'] ?? '')) !== $scheme
    ) {
        return false;
    }

    $originHost = strtolower((string) ($originParts['host'] ?? ''));
    $requestHost = strtolower((string) ($requestParts['host'] ?? ''));
    $defaultPort = $scheme === 'https' ? 443 : 80;
    $originPort = (int) ($originParts['port'] ?? $defaultPort);
    $requestPort = (int) ($requestParts['port'] ?? $defaultPort);
    if ($originHost === '' || $originHost !== $requestHost || $originPort !== $requestPort) {
        return false;
    }

    return !array_key_exists('HTTP_SEC_FETCH_SITE', $server)
        || $server['HTTP_SEC_FETCH_SITE'] === 'same-origin';
}

/** Decode one bounded JSON object while retaining nested associative request fields. */
function climaAuthDecodeRequestBody(string $raw): array
{
    if (strlen($raw) > CLIMA_AUTH_REQUEST_MAX_BYTES) {
        throw new ClimaAuthRequestException('The request body is too large.', 413);
    }

    $trimmedRaw = ltrim($raw);
    if ($trimmedRaw === '' || $trimmedRaw[0] !== '{') {
        throw new ClimaAuthRequestException('The request body must be a JSON object.', 400);
    }

    try {
        // Associative decoding preserves the array structure expected by existing forms
        // while the first-character check still rejects top-level JSON lists and scalars.
        $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ClimaAuthRequestException('The request body must contain valid JSON.', 400);
    }

    if (!is_array($decoded)) {
        throw new ClimaAuthRequestException('The request body must be a JSON object.', 400);
    }

    return $decoded;
}

function climaAuthReadRequestBody(): array
{
    $stream = fopen('php://input', 'rb');
    if ($stream === false) {
        throw new ClimaAuthRequestException('The request body could not be read.', 400);
    }

    $raw = stream_get_contents($stream, CLIMA_AUTH_REQUEST_MAX_BYTES + 1);
    fclose($stream);
    if (!is_string($raw)) {
        throw new ClimaAuthRequestException('The request body could not be read.', 400);
    }

    return climaAuthDecodeRequestBody($raw);
}

/** Consume an IP-based auth limit before expensive or account-specific work. */
function climaAuthGetRateLimitedPdo(string $endpoint): PDO
{
    try {
        $identity = climaResolveRequestIdentity();
        $pdo = climaGetProtectionPdo();
        $rules = climaRateLimitRulesForRequest($endpoint, $identity);
        if (!climaRateLimitConsume($pdo, $rules)) {
            throw new ClimaAuthRequestException('Too many requests. Please try again later.', 429);
        }

        return $pdo;
    } catch (ClimaAuthRequestException $error) {
        throw $error;
    } catch (Throwable $error) {
        throw new ClimaAuthProtectionException('Authentication protection is unavailable.', 0, $error);
    }
}

/** Rate-limit a login attempt by IP without creating an anonymous PHP session. */
function climaAuthGetLoginRateLimitedPdo(): PDO
{
    try {
        $ipKey = climaResolveRateLimitIpKey();
        $pdo = climaGetProtectionPdo();
        $identity = [
            'principal_type' => 'anonymous',
            'principal_key' => $ipKey,
            'ip_key' => $ipKey,
        ];
        if (!climaRateLimitConsume($pdo, climaRateLimitRulesForRequest('auth_login', $identity))) {
            throw new ClimaAuthRequestException('Too many requests. Please try again later.', 429);
        }

        return $pdo;
    } catch (ClimaAuthRequestException $error) {
        throw $error;
    } catch (Throwable $error) {
        throw new ClimaAuthProtectionException('Authentication protection is unavailable.', 0, $error);
    }
}

/** Apply account-scoped login limits after the request email has been normalized. */
function climaAuthConsumeLoginAccountLimits(PDO $pdo, string $email): void
{
    try {
        $identity = ['ip_key' => climaResolveRateLimitIpKey()];
        $rules = climaRateLimitRulesForLoginAccount($email, $identity);
        if (!climaRateLimitConsume($pdo, $rules)) {
            throw new ClimaAuthRequestException(
                'Too many sign-in attempts. Please try again later.',
                429
            );
        }
    } catch (ClimaAuthRequestException $error) {
        throw $error;
    } catch (Throwable $error) {
        throw new ClimaAuthProtectionException(
            'Login abuse protection is unavailable.',
            0,
            $error
        );
    }
}

/** Limit authenticated password changes before password hashing or breach checks. */
function climaAuthConsumePasswordChangeLimits(PDO $pdo): void
{
    try {
        $identity = climaResolveRequestIdentity();
        if (($identity['principal_type'] ?? null) !== 'authenticated') {
            throw new ClimaAuthRequestException('You must be logged in.', 401);
        }

        if (!climaRateLimitConsume($pdo, climaRateLimitRulesForRequest('password_change', $identity))) {
            throw new ClimaAuthRequestException('Too many password changes. Please try again later.', 429);
        }
    } catch (ClimaAuthRequestException $error) {
        throw $error;
    } catch (Throwable $error) {
        throw new ClimaAuthProtectionException('Password-change protection is unavailable.', 0, $error);
    }
}

/** Always verify a password, using a fixed dummy hash when the account is unknown. */
function climaLoginPasswordMatches(string $password, ?string $storedHash): bool
{
    $hashToVerify = $storedHash ?? CLIMA_AUTH_DUMMY_PASSWORD_HASH;
    $passwordMatches = password_verify($password, $hashToVerify);

    // A dummy match must never authenticate because no account supplied that hash.
    return $storedHash !== null && $passwordMatches;
}

/** Log a fixed event and exception class without request data or secret-bearing messages. */
function climaAuthLogFailure(string $operation, Throwable $error): void
{
    $safeOperation = preg_match('/^[a-z_]{1,32}$/D', $operation) ? $operation : 'request';
    error_log('Clima auth ' . $safeOperation . ' failed (' . get_class($error) . ').');
}

/** Do not mark an authentication transition complete if the session ID did not rotate. */
function climaAuthRegenerateSessionId(): void
{
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Session ID rotation failed.');
    }
}
