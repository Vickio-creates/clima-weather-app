<?php

declare(strict_types=1);

function startClimaSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $runtimeEnvironment = climaSessionRuntimeEnvironment();

    // Production sessions start only after HTTPS is confirmed at the request boundary.
    if (!climaSessionTransportIsAllowed($_SERVER, $runtimeEnvironment)) {
        throw new RuntimeException('Secure session transport is unavailable.');
    }

    // Strict mode rejects attacker-chosen session IDs before authentication.
    foreach ([
        'session.use_strict_mode' => '1',
        'session.use_only_cookies' => '1',
        'session.use_trans_sid' => '0',
    ] as $setting => $value) {
        if (ini_get($setting) !== $value && ini_set($setting, $value) === false) {
            throw new RuntimeException('Secure session settings are unavailable.');
        }
    }

    session_name('CLIMA_SESSION');
    session_set_cookie_params(climaSessionCookieOptions($_SERVER));
    if (!session_start()) {
        throw new RuntimeException('The session could not be started.');
    }
}

function climaSessionRuntimeEnvironment(): array
{
    $environment = [];
    foreach (['APP_ENV', 'RENDER'] as $name) {
        $value = getenv($name);
        if ($value !== false) {
            $environment[$name] = $value;
        }
    }

    return $environment;
}

function climaSessionRequiresSecureTransport(array $environment): bool
{
    $appEnvironment = strtolower(trim((string) ($environment['APP_ENV'] ?? '')));
    $renderEnvironment = strtolower(trim((string) ($environment['RENDER'] ?? '')));

    return $renderEnvironment === 'true'
        || !in_array($appEnvironment, ['', 'local', 'development', 'test'], true);
}

/** Local development stays usable over HTTP; production fails closed on uncertain HTTPS. */
function climaSessionTransportIsAllowed(array $server, array $environment): bool
{
    return !climaSessionRequiresSecureTransport($environment) || climaRequestIsSecure($server);
}

/** Use Render's verified public-ingress marker or the generic configured proxy allowlist. */
function climaRequestIsSecure(array $server): bool
{
    if (isset($server['HTTPS']) && in_array(strtolower((string) $server['HTTPS']), ['on', '1'], true)) {
        return true;
    }

    $forwardedProto = $server['HTTP_X_FORWARDED_PROTO'] ?? null;
    $remoteAddress = $server['REMOTE_ADDR'] ?? null;
    if (!is_string($forwardedProto) || strtolower(trim($forwardedProto)) !== 'https') {
        return false;
    }

    if (strtolower(trim((string) getenv('RENDER'))) === 'true') {
        if (!function_exists('climaResolveRenderIngressClientIp')) {
            require_once __DIR__ . '/api_rate_limits.php';
        }

        try {
            // Render Free only accepts public ingress; Cloudflare rejects caller-supplied CF-Connecting-IP headers.
            climaResolveRenderIngressClientIp($server);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    if (!is_string($remoteAddress) || trim((string) getenv('CLIMA_TRUSTED_PROXIES')) === '') {
        return false;
    }

    // The existing proxy allowlist is shared with IP rate limiting, so a client
    // cannot make an arbitrary X-Forwarded-Proto header enable Secure cookies.
    if (!function_exists('climaConfiguredTrustedProxies')) {
        require_once __DIR__ . '/api_rate_limits.php';
    }

    $normalizedRemote = climaNormalizeIpAddress($remoteAddress);
    return $normalizedRemote !== null && climaAddressIsTrustedProxy(
        $normalizedRemote,
        climaConfiguredTrustedProxies()
    );
}

function climaSessionCookieOptions(array $server): array
{
    return [
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => climaSessionRequiresSecureTransport(climaSessionRuntimeEnvironment())
            || climaRequestIsSecure($server),
    ];
}

/** End the server-side session and expire its cookie with matching attributes. */
function destroyClimaSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        startClimaSession();
    }

    $name = session_name();
    $params = session_get_cookie_params();
    $_SESSION = [];
    session_unset();
    if (!session_destroy()) {
        throw new RuntimeException('The session could not be destroyed.');
    }

    if (ini_get('session.use_cookies')) {
        if (!setcookie($name, '', [
            'expires' => time() - 42000,
            'path' => $params['path'] ?? '/',
            'domain' => $params['domain'] ?? '',
            'secure' => (bool) ($params['secure'] ?? false),
            'httponly' => (bool) ($params['httponly'] ?? true),
            'samesite' => $params['samesite'] ?? 'Lax',
        ])) {
            throw new RuntimeException('The session cookie could not be expired.');
        }
    }
}

function jsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    climaApplyNoStoreHeaders();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Sensitive JSON must not be retained by browsers or shared intermediary caches. */
function climaApplyNoStoreHeaders(): void
{
    foreach (climaNoStoreHeaderValues() as $name => $value) {
        header($name . ': ' . $value);
    }
}

/** Expose a small pure contract so automated tests can verify sensitive-cache policy. */
function climaNoStoreHeaderValues(): array
{
    return [
        'Cache-Control' => 'no-store, private, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ];
}

function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);

    if (!is_array($data)) {
        jsonResponse(['error' => 'Invalid JSON request body.'], 400);
    }

    return $data;
}

function requirePost(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(['error' => 'Only POST requests are allowed.'], 405);
    }
}

const CLIMA_SESSION_DEFAULT_IDLE_SECONDS = 1800;
const CLIMA_SESSION_DEFAULT_ABSOLUTE_SECONDS = 86400;

final class ClimaSessionRejectedException extends RuntimeException
{
    public function __construct(public readonly bool $hadAuthenticatedIdentity)
    {
        parent::__construct('The authenticated session is no longer valid.');
    }
}

final class ClimaSessionUnavailableException extends RuntimeException
{
}

/** Read the centralized session policy; deployments may override it with bounded integer settings. */
function climaSessionExpiryPolicy(): array
{
    $readSetting = static function (string $name, int $default, int $maximum): int {
        $raw = getenv($name);
        if ($raw === false || $raw === '') {
            return $default;
        }

        $value = filter_var($raw, FILTER_VALIDATE_INT);
        if ($value === false || $value < 60 || $value > $maximum) {
            throw new RuntimeException('Session expiry configuration is invalid.');
        }

        return $value;
    };

    $idle = $readSetting('CLIMA_SESSION_IDLE_TIMEOUT_SECONDS', CLIMA_SESSION_DEFAULT_IDLE_SECONDS, 604800);
    $absolute = $readSetting('CLIMA_SESSION_ABSOLUTE_LIFETIME_SECONDS', CLIMA_SESSION_DEFAULT_ABSOLUTE_SECONDS, 2592000);
    if ($absolute < $idle) {
        throw new RuntimeException('Session expiry configuration is invalid.');
    }

    return ['idle_seconds' => $idle, 'absolute_seconds' => $absolute];
}

/** Store the authentication boundary after a successful registration or login. */
function climaInitializeAuthenticatedSession(int $userId, int $sessionVersion): void
{
    if ($userId < 1 || $sessionVersion < 1 || session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('Authenticated session initialization failed.');
    }

    $now = time();
    $_SESSION['user_id'] = $userId;
    $_SESSION['session_version'] = $sessionVersion;
    $_SESSION['clima_authenticated_at'] = $now;
    $_SESSION['clima_last_activity_at'] = $now;
}

function climaPositiveSessionInteger(mixed $value): ?int
{
    if (is_int($value)) {
        return $value > 0 ? $value : null;
    }
    if (!is_string($value) || !preg_match('/^[1-9][0-9]*$/D', $value)) {
        return null;
    }

    $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $integer === false ? null : $integer;
}

/** Validate session ownership, revocation version and both expiry limits. */
function climaValidateAuthenticatedSession(?PDO $pdo = null, bool $recordActivity = true, ?int $now = null): int
{
    try {
        startClimaSession();
    } catch (Throwable $error) {
        throw new ClimaSessionUnavailableException('Session storage is unavailable.', 0, $error);
    }

    $userId = climaPositiveSessionInteger($_SESSION['user_id'] ?? null);
    $sessionVersion = climaPositiveSessionInteger($_SESSION['session_version'] ?? null);
    $createdAt = climaPositiveSessionInteger($_SESSION['clima_authenticated_at'] ?? null);
    $lastActivityAt = climaPositiveSessionInteger($_SESSION['clima_last_activity_at'] ?? null);
    $now ??= time();

    if (
        $userId === null || $sessionVersion === null || $createdAt === null || $lastActivityAt === null ||
        $createdAt > $now || $lastActivityAt > $now || $lastActivityAt < $createdAt
    ) {
        climaRejectCurrentSession($userId !== null);
    }

    try {
        $policy = climaSessionExpiryPolicy();
    } catch (Throwable $error) {
        throw new ClimaSessionUnavailableException('Session expiry policy is unavailable.', 0, $error);
    }

    if (
        ($now - $lastActivityAt) >= $policy['idle_seconds'] ||
        ($now - $createdAt) >= $policy['absolute_seconds']
    ) {
        climaRejectCurrentSession();
    }

    try {
        if ($pdo === null) {
            if (!function_exists('getPDO')) {
                require_once __DIR__ . '/../config/dbconnection.php';
            }
            $pdo = getPDO();
        }
        $statement = $pdo->prepare('SELECT session_version FROM users WHERE id = ? LIMIT 1');
        $statement->execute([$userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $error) {
        throw new ClimaSessionUnavailableException('Session verification is temporarily unavailable.', 0, $error);
    }

    $storedVersion = is_array($row) ? climaPositiveSessionInteger($row['session_version'] ?? null) : null;
    if ($storedVersion === null || $storedVersion !== $sessionVersion) {
        climaRejectCurrentSession();
    }

    if ($recordActivity) {
        // This timestamp changes only after a protected application request, not a session heartbeat.
        $_SESSION['clima_last_activity_at'] = $now;
    }

    return $userId;
}

function climaRejectCurrentSession(bool $hadAuthenticatedIdentity = true): never
{
    try {
        destroyClimaSession();
    } catch (Throwable $error) {
        throw new ClimaSessionUnavailableException('The expired session could not be cleared.', 0, $error);
    }

    throw new ClimaSessionRejectedException($hadAuthenticatedIdentity);
}

/** Shared endpoint guard; temporary database failures remain distinct from an expired login. */
function requireLoggedInUserId(?PDO $pdo = null, bool $recordActivity = true): int
{
    try {
        return climaValidateAuthenticatedSession($pdo, $recordActivity);
    } catch (ClimaSessionRejectedException $error) {
        $message = $error->hadAuthenticatedIdentity
            ? 'Your session has expired. Please sign in again.'
            : 'You must be logged in.';
        jsonResponse(['error' => $message], 401);
    } catch (Throwable $error) {
        // Keep outages distinguishable from expired sessions so clients do not discard valid account state.
        error_log('Clima authenticated-session verification failed (' . get_class($error) . ').');
        jsonResponse(['error' => 'Session verification is temporarily unavailable. Please try again.'], 503);
    }
}
