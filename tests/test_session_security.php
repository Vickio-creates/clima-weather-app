<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/response.php';
require_once __DIR__ . '/../backend/helpers/auth_security.php';
require_once __DIR__ . '/../backend/helpers/password_change.php';

function sessionSecurityCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class SessionVersionFixturePdo extends PDO
{
    public function __construct(public mixed $storedVersion, public bool $fail = false)
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->fail) {
            throw new RuntimeException('fixture database outage');
        }
        if (!str_contains($query, 'SELECT session_version FROM users')) {
            throw new RuntimeException('Unexpected session-validation query.');
        }
        return new SessionVersionFixtureStatement($this->storedVersion);
    }
}

final class SessionVersionFixtureStatement extends PDOStatement
{
    public function __construct(private mixed $storedVersion)
    {
    }

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->storedVersion === null ? false : ['session_version' => $this->storedVersion];
    }
}

final class PasswordChangeFixturePdo extends PDO
{
    public array $users = [
        101 => ['password_hash' => 'old-hash-a', 'session_version' => 4],
        202 => ['password_hash' => 'other-hash', 'session_version' => 1],
    ];
    private bool $active = false;
    private array $snapshot = [];
    public bool $failCommit = false;

    public function __construct()
    {
    }

    public function beginTransaction(): bool
    {
        $this->active = true;
        $this->snapshot = $this->users;
        return true;
    }

    public function commit(): bool
    {
        if ($this->failCommit) {
            return false;
        }
        $this->active = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function rollBack(): bool
    {
        if ($this->active) {
            $this->users = $this->snapshot;
            $this->active = false;
        }
        return true;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new PasswordChangeFixtureStatement($this, $query);
    }
}

final class PasswordChangeFixtureStatement extends PDOStatement
{
    private int $affected = 0;

    public function __construct(private PasswordChangeFixturePdo $pdo, private string $query)
    {
    }

    public function execute(?array $params = null): bool
    {
        if (!str_contains($this->query, 'UPDATE users') || !str_contains($this->query, 'session_version = session_version + 1')) {
            throw new RuntimeException('Unexpected password-change fixture query.');
        }

        [$newHash, $userId, $oldHash, $version] = $params ?? [];
        $row = $this->pdo->users[$userId] ?? null;
        if (
            is_array($row) && $row['password_hash'] === $oldHash &&
            $row['session_version'] === $version
        ) {
            $this->pdo->users[$userId] = [
                'password_hash' => $newHash,
                'session_version' => $version + 1,
            ];
            $this->affected = 1;
        }
        return true;
    }

    public function rowCount(): int
    {
        return $this->affected;
    }
}

final class FailedRateLimitFixturePdo extends PDO
{
    public function __construct()
    {
    }

    public function beginTransaction(): bool
    {
        return false;
    }
}

function openSessionFixture(array $session): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        destroyClimaSession();
    }
    session_id(bin2hex(random_bytes(16)));
    $_COOKIE = [];
    $_SERVER['HTTPS'] = 'off';
    startClimaSession();
    $_SESSION = $session;
}

function expectSessionRejected(PDO $pdo, int $now, string $message): void
{
    try {
        climaValidateAuthenticatedSession($pdo, false, $now);
    } catch (ClimaSessionRejectedException) {
        sessionSecurityCheck(session_status() === PHP_SESSION_NONE, $message . ' (server session destroyed)');
        return;
    }

    throw new RuntimeException($message . ' (request was accepted)');
}

$sessionDirectory = sys_get_temp_dir() . '/clima-session-security-' . bin2hex(random_bytes(6));
if (!mkdir($sessionDirectory, 0700)) {
    throw new RuntimeException('Could not create an isolated session directory.');
}
session_save_path($sessionDirectory);

$originalIdle = getenv('CLIMA_SESSION_IDLE_TIMEOUT_SECONDS');
$originalAbsolute = getenv('CLIMA_SESSION_ABSOLUTE_LIFETIME_SECONDS');
$originalAppEnvironment = getenv('APP_ENV');
$originalRenderEnvironment = getenv('RENDER');
$originalTrustedProxies = getenv('CLIMA_TRUSTED_PROXIES');
putenv('CLIMA_SESSION_IDLE_TIMEOUT_SECONDS');
putenv('CLIMA_SESSION_ABSOLUTE_LIFETIME_SECONDS');
$localHttpServer = ['HTTPS' => 'off', 'REMOTE_ADDR' => '127.0.0.1'];
sessionSecurityCheck(
    climaSessionTransportIsAllowed($localHttpServer, ['APP_ENV' => 'development']),
    'Local development remains compatible with HTTP sessions.'
);
sessionSecurityCheck(
    !climaSessionTransportIsAllowed($localHttpServer, ['APP_ENV' => 'production']),
    'Production rejects HTTP when Clima cannot verify HTTPS.'
);
sessionSecurityCheck(
    climaSessionTransportIsAllowed(['HTTPS' => 'on'], ['APP_ENV' => 'production']),
    'Production accepts a directly verified HTTPS request.'
);
sessionSecurityCheck(
    !climaSessionTransportIsAllowed(
        ['HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'https', 'REMOTE_ADDR' => '203.0.113.20'],
        ['RENDER' => 'true']
    ),
    'Production does not trust forwarded HTTPS from an unverified proxy.'
);

putenv('RENDER=true');
putenv('CLIMA_TRUSTED_PROXIES=');
$renderHttpsServer = [
    'HTTPS' => 'off',
    'HTTP_X_FORWARDED_PROTO' => 'https',
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_CF_CONNECTING_IP' => '198.51.100.12',
];
sessionSecurityCheck(
    climaSessionTransportIsAllowed($renderHttpsServer, ['RENDER' => 'true']),
    'Render public HTTPS is accepted with a valid platform client identity and forwarded scheme.'
);
sessionSecurityCheck(
    !climaSessionTransportIsAllowed(array_diff_key($renderHttpsServer, ['HTTP_CF_CONNECTING_IP' => true]), ['RENDER' => 'true']),
    'Render refuses forwarded HTTPS when the platform client identity is missing.'
);
$renderCookie = climaSessionCookieOptions(['HTTPS' => 'off']);
sessionSecurityCheck(
    $renderCookie['secure'] === true && $renderCookie['httponly'] === true && $renderCookie['samesite'] === 'Lax',
    'Render production session cookies always use Secure, HttpOnly, and SameSite=Lax.'
);
putenv('RENDER');
putenv('APP_ENV=production');
$productionCookie = climaSessionCookieOptions(['HTTPS' => 'off']);
sessionSecurityCheck(
    $productionCookie['secure'] === true,
    'Non-Render production cookie options also require Secure.'
);
putenv('APP_ENV=development');
$localCookie = climaSessionCookieOptions(['HTTPS' => 'off']);
sessionSecurityCheck(
    $localCookie['secure'] === false && $localCookie['httponly'] === true && $localCookie['samesite'] === 'Lax',
    'Local HTTP keeps Secure-cookie compatibility while retaining HttpOnly and SameSite=Lax.'
);
putenv($originalAppEnvironment === false ? 'APP_ENV' : 'APP_ENV=' . $originalAppEnvironment);
putenv($originalRenderEnvironment === false ? 'RENDER' : 'RENDER=' . $originalRenderEnvironment);
putenv($originalTrustedProxies === false ? 'CLIMA_TRUSTED_PROXIES' : 'CLIMA_TRUSTED_PROXIES=' . $originalTrustedProxies);

$originalHttps = $_SERVER['HTTPS'] ?? null;
$_SERVER['HTTPS'] = 'off';
putenv('APP_ENV=production');
putenv('RENDER');
try {
    startClimaSession();
    throw new RuntimeException('Production must not start a session over unverified HTTP.');
} catch (RuntimeException $error) {
    sessionSecurityCheck(
        $error->getMessage() === 'Secure session transport is unavailable.'
            && session_status() === PHP_SESSION_NONE,
        'The HTTPS guard runs before session creation and emits a generic error.'
    );
}
if ($originalHttps === null) {
    unset($_SERVER['HTTPS']);
} else {
    $_SERVER['HTTPS'] = $originalHttps;
}
putenv($originalAppEnvironment === false ? 'APP_ENV' : 'APP_ENV=' . $originalAppEnvironment);
putenv($originalRenderEnvironment === false ? 'RENDER' : 'RENDER=' . $originalRenderEnvironment);

$policy = climaSessionExpiryPolicy();
sessionSecurityCheck($policy === ['idle_seconds' => 1800, 'absolute_seconds' => 86400], 'Default expiry policy is 30 minutes idle and 24 hours absolute.');
putenv('CLIMA_SESSION_IDLE_TIMEOUT_SECONDS=900');
putenv('CLIMA_SESSION_ABSOLUTE_LIFETIME_SECONDS=7200');
sessionSecurityCheck(climaSessionExpiryPolicy() === ['idle_seconds' => 900, 'absolute_seconds' => 7200], 'Session expiry values can be centrally configured.');
putenv($originalIdle === false ? 'CLIMA_SESSION_IDLE_TIMEOUT_SECONDS' : 'CLIMA_SESSION_IDLE_TIMEOUT_SECONDS=' . $originalIdle);
putenv($originalAbsolute === false ? 'CLIMA_SESSION_ABSOLUTE_LIFETIME_SECONDS' : 'CLIMA_SESSION_ABSOLUTE_LIFETIME_SECONDS=' . $originalAbsolute);

$now = 1_900_000_000;
$baseSession = [
    'user_id' => 101,
    'session_version' => 4,
    'clima_authenticated_at' => $now - 3600,
    'clima_last_activity_at' => $now - 30,
];
$pdo = new SessionVersionFixturePdo('4');
openSessionFixture($baseSession);
sessionSecurityCheck(climaValidateAuthenticatedSession($pdo, false, $now) === 101, 'A current session version remains valid within the expiry window.');
sessionSecurityCheck($_SESSION['clima_last_activity_at'] === $now - 30, 'A background session check does not extend inactivity.');
sessionSecurityCheck(climaValidateAuthenticatedSession($pdo, true, $now) === 101, 'A protected user action validates successfully.');
sessionSecurityCheck($_SESSION['clima_last_activity_at'] === $now, 'A meaningful protected request records activity.');

$passwordPdo = new PasswordChangeFixturePdo();
$_SESSION['user_id'] = 101;
$_SESSION['session_version'] = 4;
$_SESSION['clima_authenticated_at'] = $now - 3600;
$_SESSION['clima_last_activity_at'] = $now - 10;
$originalSessionId = session_id();
$newVersion = climaPersistPasswordChange($passwordPdo, 101, 'old-hash-a', 4, 'new-hash-a');
sessionSecurityCheck($newVersion === 5 && $passwordPdo->users[101]['session_version'] === 5, 'Password change advances only its account version.');
sessionSecurityCheck($passwordPdo->users[101]['password_hash'] === 'new-hash-a', 'Password hash replacement commits with the new version.');
sessionSecurityCheck($_SESSION['session_version'] === 5 && session_id() !== $originalSessionId, 'The current session is rotated and remains current at the new version.');
sessionSecurityCheck($_SESSION['clima_authenticated_at'] === $now - 3600, 'Password change does not reset absolute session age.');
sessionSecurityCheck($passwordPdo->users[202]['session_version'] === 1, 'Password changes do not affect another account.');

$rollbackPdo = new PasswordChangeFixturePdo();
$rollbackPdo->failCommit = true;
openSessionFixture(array_replace($baseSession, ['user_id' => 202, 'session_version' => 1]));
try {
    climaPersistPasswordChange($rollbackPdo, 202, 'other-hash', 1, 'uncommitted-hash');
    throw new RuntimeException('A failed commit should roll back the password change.');
} catch (RuntimeException $error) {
    sessionSecurityCheck($rollbackPdo->users[202]['password_hash'] === 'other-hash', 'A failed transaction restores the stored password hash.');
    sessionSecurityCheck($rollbackPdo->users[202]['session_version'] === 1, 'A failed transaction restores the session version.');
    sessionSecurityCheck($_SESSION['session_version'] === 1, 'A failed transaction restores current-session metadata.');
}

// A stale concurrent request using the former credential pair cannot overwrite the winning update.
openSessionFixture(array_replace($baseSession, ['user_id' => 101, 'session_version' => 4]));
try {
    climaPersistPasswordChange($passwordPdo, 101, 'old-hash-a', 4, 'stale-hash-a');
    throw new RuntimeException('A concurrent stale password change should have conflicted.');
} catch (ClimaPasswordChangeConflictException) {
    sessionSecurityCheck($passwordPdo->users[101]['password_hash'] === 'new-hash-a', 'A stale concurrent update preserves the winning hash.');
    sessionSecurityCheck($passwordPdo->users[101]['session_version'] === 5, 'A stale concurrent update does not increment the version again.');
}
expectSessionRejected(new SessionVersionFixturePdo(5), $now, 'The losing concurrent session is invalid after the winner commits');

// Two sessions can coexist at one account version; changing that version revokes only the older snapshot.
$pdo->storedVersion = 5;
openSessionFixture(array_replace($baseSession, ['session_version' => 5]));
sessionSecurityCheck(climaValidateAuthenticatedSession($pdo, false, $now) === 101, 'The session that receives the new version remains authenticated.');
openSessionFixture(array_replace($baseSession, ['session_version' => 4]));
expectSessionRejected($pdo, $now, 'A second session with the previous version is revoked');
$otherAccount = new SessionVersionFixturePdo(1);
openSessionFixture(array_replace($baseSession, ['user_id' => 202, 'session_version' => 1]));
sessionSecurityCheck(climaValidateAuthenticatedSession($otherAccount, false, $now) === 202, 'Another account keeps its independent session version.');

openSessionFixture(array_replace($baseSession, ['clima_last_activity_at' => $now - 1800]));
expectSessionRejected($pdo, $now, 'An idle session expires at the configured inactivity boundary');
openSessionFixture(array_replace($baseSession, [
    'clima_authenticated_at' => $now - 86400,
    'clima_last_activity_at' => $now - 5,
]));
expectSessionRejected($pdo, $now, 'An active session still expires at the absolute lifetime boundary');
openSessionFixture(['user_id' => 101, 'clima_authenticated_at' => $now, 'clima_last_activity_at' => $now]);
expectSessionRejected($pdo, $now, 'Missing session-version metadata is rejected');
openSessionFixture(array_replace($baseSession, ['session_version' => '0']));
expectSessionRejected($pdo, $now, 'Invalid session-version metadata is rejected');
openSessionFixture($baseSession);
expectSessionRejected(new SessionVersionFixturePdo(3), $now, 'A different database version revokes the old session');

openSessionFixture($baseSession);
try {
    climaValidateAuthenticatedSession(new SessionVersionFixturePdo(4, true), false, $now);
    throw new RuntimeException('Expected a temporary session verification failure.');
} catch (ClimaSessionUnavailableException) {
    sessionSecurityCheck(session_status() === PHP_SESSION_ACTIVE, 'A temporary database outage does not destroy the valid session.');
}

$headers = climaNoStoreHeaderValues();
sessionSecurityCheck(
    ($headers['Cache-Control'] ?? null) === 'no-store, private, max-age=0' &&
        ($headers['Pragma'] ?? null) === 'no-cache' && ($headers['Expires'] ?? null) === '0',
    'Sensitive JSON response cache headers forbid private and shared-cache storage.'
);
$rateIdentity = [
    'principal_type' => 'authenticated',
    'principal_key' => str_repeat('a', 64),
    'ip_key' => str_repeat('b', 64),
];
$passwordRules = climaRateLimitRulesForRequest('password_change', $rateIdentity);
sessionSecurityCheck(
    count($passwordRules) === 2 &&
        $passwordRules[0]['limit'] === 5 && $passwordRules[0]['window_seconds'] === 900 &&
        $passwordRules[1]['limit'] === 20 && $passwordRules[1]['window_seconds'] === 900,
    'Password changes use the configured account and IP request ceilings.'
);

putenv('CLIMA_RATE_LIMIT_HMAC_KEY=' . str_repeat('r', 32));
openSessionFixture(array_replace($baseSession, ['user_id' => 101]));
try {
    climaAuthConsumePasswordChangeLimits(new FailedRateLimitFixturePdo());
    throw new RuntimeException('Password-change rate-limit storage failure should be fail closed.');
} catch (ClimaAuthProtectionException) {
    sessionSecurityCheck(true, 'Unavailable rate-limit protection blocks password work.');
}

$schema = file_get_contents(__DIR__ . '/../database/clima_app_schema.sql');
$migration = file_get_contents(__DIR__ . '/../database/migrations/add_user_session_version.sql');
$login = file_get_contents(__DIR__ . '/../backend/auth/login.php');
$register = file_get_contents(__DIR__ . '/../backend/auth/register.php');
$passwordChange = file_get_contents(__DIR__ . '/../backend/security/change_password.php');
$passwordPersistence = file_get_contents(__DIR__ . '/../backend/helpers/password_change.php');
$history = file_get_contents(__DIR__ . '/../backend/assistant/history.php');
sessionSecurityCheck(is_string($schema) && preg_match('/session_version\s+INT UNSIGNED NOT NULL DEFAULT 1/i', $schema) === 1, 'Clean schema initializes the session version.');
sessionSecurityCheck(is_string($migration) && str_contains($migration, 'ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 1'), 'Migration assigns existing accounts version 1 without password or profile changes.');
sessionSecurityCheck(is_string($login) && str_contains($login, 'climaInitializeAuthenticatedSession'), 'Successful login initializes session version and expiry timestamps.');
sessionSecurityCheck(is_string($register) && str_contains($register, 'climaInitializeAuthenticatedSession($userId, 1)'), 'Registration starts the new account at version 1.');
sessionSecurityCheck(
    is_string($passwordChange) &&
        is_string($passwordPersistence) &&
        str_contains($passwordPersistence, 'session_version = session_version + 1') &&
        str_contains($passwordPersistence, 'AND password_hash = ? AND session_version = ?') &&
        strpos($passwordChange, 'climaAuthConsumePasswordChangeLimits') < strpos($passwordChange, 'password_verify($currentPassword') &&
        strpos($passwordChange, 'password_verify($currentPassword') < strpos($passwordChange, 'climaPersistPasswordChange'),
    'Password changes are limited first and use a credential/version compare-and-swap.'
);
sessionSecurityCheck(is_string($history) && str_contains($history, '$method !== \'GET\''), 'Automatic history loading does not extend the inactivity timer.');

foreach ([
    '../backend/profile/update.php',
    '../backend/profile/update_preferences.php',
    '../backend/profile/update_notifications.php',
    '../backend/profile/save_onboarding_location.php',
    '../backend/recommendations/generate.php',
    '../backend/alerts/generate.php',
    '../backend/assistant/chat.php',
    '../backend/assistant/history.php',
    '../backend/security/change_password.php',
] as $protectedFile) {
    $source = file_get_contents(__DIR__ . '/' . $protectedFile);
    sessionSecurityCheck(is_string($source) && str_contains($source, 'requireLoggedInUserId('), 'Protected endpoint shares the session-version guard: ' . basename($protectedFile));
}

if (session_status() === PHP_SESSION_ACTIVE) {
    destroyClimaSession();
}
foreach (glob($sessionDirectory . '/*') ?: [] as $sessionFile) {
    @unlink($sessionFile);
}
@rmdir($sessionDirectory);

echo "Session security fixtures passed.\n";
