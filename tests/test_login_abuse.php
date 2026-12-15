<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/auth_security.php';
require_once __DIR__ . '/../backend/helpers/login_attempts.php';

function loginAbuseCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class MemoryRateLimitPdo extends PDO
{
    public array $rows = [];
    private bool $active = false;

    public function __construct(public int $clock)
    {
    }

    public function beginTransaction(): bool
    {
        $this->active = true;
        return true;
    }

    public function commit(): bool
    {
        $this->active = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function rollBack(): bool
    {
        $this->active = false;
        return true;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $statement = new MemoryRateLimitStatement($this, $query);
        $statement->execute();
        return $statement;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new MemoryRateLimitStatement($this, $query);
    }
}

final class MemoryRateLimitStatement extends PDOStatement
{
    private ?array $row = null;

    public function __construct(private MemoryRateLimitPdo $pdo, private string $query)
    {
    }

    public function execute(?array $params = null): bool
    {
        $params ??= [];

        if (str_contains($this->query, 'UNIX_TIMESTAMP(UTC_TIMESTAMP())')) {
            $this->row = ['clock' => $this->pdo->clock];
            return true;
        }

        if (str_starts_with($this->query, 'INSERT IGNORE INTO api_rate_limit_counters')) {
            $key = implode(':', [$params[0], $params[1], $params[2]]);
            $this->pdo->rows[$key] ??= [
                'scope' => $params[0],
                'bucket_key' => $params[1],
                'window_seconds' => $params[2],
                'window_start_epoch' => $params[3],
                'request_count' => 0,
                'expires_at' => $params[4],
            ];
            return true;
        }

        if (str_starts_with($this->query, 'SELECT window_start_epoch, request_count')) {
            $key = implode(':', [$params[0], $params[1], $params[2]]);
            $entry = $this->pdo->rows[$key] ?? null;
            $this->row = $entry === null
                ? null
                : [
                    'window_start_epoch' => $entry['window_start_epoch'],
                    'request_count' => $entry['request_count'],
                ];
            return true;
        }

        if (str_starts_with($this->query, 'UPDATE api_rate_limit_counters')) {
            $key = implode(':', [$params[3], $params[4], $params[5]]);
            $this->pdo->rows[$key] = [
                'scope' => $params[3],
                'bucket_key' => $params[4],
                'window_seconds' => $params[5],
                'window_start_epoch' => $params[0],
                'request_count' => $params[1],
                'expires_at' => $params[2],
            ];
            return true;
        }

        throw new RuntimeException('Unexpected SQL in the isolated rate-limit fixture.');
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->row ?? false;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->row['clock'] ?? false;
    }
}

final class MemoryLoginCleanupPdo extends PDO
{
    public array $rows = [];
    public string $preparedSql = '';

    public function __construct()
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->preparedSql = $query;
        return new MemoryLoginCleanupStatement($this, $query);
    }
}

final class MemoryLoginCleanupStatement extends PDOStatement
{
    private array $bound = [];
    private int $removed = 0;

    public function __construct(private MemoryLoginCleanupPdo $pdo, private string $query)
    {
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[(int) $param] = $value;
        return true;
    }

    public function execute(?array $params = null): bool
    {
        $limit = (int) ($this->bound[1] ?? $params[0] ?? 0);
        if ($limit < 1 || !str_contains($this->query, 'DELETE FROM login_attempt_limits')) {
            throw new RuntimeException('Cleanup must use a bounded prepared delete.');
        }

        $now = time();
        $expired = [];
        foreach ($this->pdo->rows as $accountHash => $row) {
            $windowStarted = strtotime($row['window_started_at'] . ' UTC');
            $lockedUntil = $row['locked_until'] === null
                ? null
                : strtotime($row['locked_until'] . ' UTC');
            if (
                ($lockedUntil === null && $windowStarted !== false && $windowStarted <= $now - 900) ||
                ($lockedUntil !== null && $lockedUntil !== false && $lockedUntil <= $now)
            ) {
                $expired[] = $accountHash;
            }
        }

        foreach (array_slice($expired, 0, $limit) as $accountHash) {
            unset($this->pdo->rows[$accountHash]);
            $this->removed++;
        }

        return true;
    }

    public function rowCount(): int
    {
        return $this->removed;
    }
}

function testIdentity(string $ip): array
{
    return [
        'principal_type' => 'anonymous',
        'principal_key' => hash('sha256', 'principal:' . $ip),
        'ip_key' => hash('sha256', 'ip:' . $ip),
    ];
}

function consumeLoginTestAttempt(PDO $pdo, string $email, array $identity): bool
{
    if (!climaRateLimitConsume($pdo, climaRateLimitRulesForRequest('auth_login', $identity))) {
        return false;
    }

    return climaRateLimitConsume($pdo, climaRateLimitRulesForLoginAccount($email, $identity));
}

$oldHmacKey = getenv('CLIMA_RATE_LIMIT_HMAC_KEY');
putenv('CLIMA_RATE_LIMIT_HMAC_KEY=' . str_repeat('t', 48));

$identityOne = testIdentity('192.0.2.10');
$identityTwo = testIdentity('192.0.2.11');
$rulesOne = climaRateLimitRulesForLoginAccount('person@example.test', $identityOne);
$rulesNormalized = climaRateLimitRulesForLoginAccount('  PERSON@EXAMPLE.TEST  ', $identityOne);
$rulesOtherIp = climaRateLimitRulesForLoginAccount('person@example.test', $identityTwo);
$rulesOtherAccount = climaRateLimitRulesForLoginAccount('other@example.test', $identityOne);

loginAbuseCheck($rulesOne === $rulesNormalized, 'Email case and surrounding whitespace map to the same abuse buckets.');
loginAbuseCheck($rulesOne[0]['limit'] === 8 && $rulesOne[0]['window_seconds'] === 900, 'One account and source pair is limited to eight attempts per 15 minutes.');
loginAbuseCheck($rulesOne[1]['limit'] === 60 && $rulesOne[1]['window_seconds'] === 900, 'Distributed attempts against one account share a 60-attempt 15-minute ceiling.');
loginAbuseCheck($rulesOne[0]['bucket_key'] !== $rulesOtherIp[0]['bucket_key'], 'The account-and-IP bucket changes for an independent IP.');
loginAbuseCheck($rulesOne[1]['bucket_key'] === $rulesOtherIp[1]['bucket_key'], 'The aggregate account bucket remains shared across IPs.');
loginAbuseCheck($rulesOne[1]['bucket_key'] !== $rulesOtherAccount[1]['bucket_key'], 'Different account identifiers receive separate HMAC buckets.');

$savedServerForSessionCheck = $_SERVER;
$_SERVER = ['REMOTE_ADDR' => '192.0.2.10'];
loginAbuseCheck(session_status() === PHP_SESSION_NONE, 'No PHP session is active before unauthenticated login checks.');
climaResolveRateLimitIpKey();
loginAbuseCheck(session_status() === PHP_SESSION_NONE, 'IP identity resolution does not create an anonymous session.');
$_SERVER = $savedServerForSessionCheck;

$baseClock = intdiv(time(), 900) * 900 + 10;
$ratePdo = new MemoryRateLimitPdo($baseClock);
for ($attempt = 0; $attempt < 8; $attempt++) {
    loginAbuseCheck(consumeLoginTestAttempt($ratePdo, 'person@example.test', $identityOne), 'Attempts from one source remain allowed through the configured pair limit.');
}
loginAbuseCheck(!consumeLoginTestAttempt($ratePdo, 'person@example.test', $identityOne), 'A ninth attempt from the same source is rate limited for that account.');
loginAbuseCheck(consumeLoginTestAttempt($ratePdo, 'person@example.test', $identityTwo), 'A targeted source limit does not block a second independent source.');

$distributedPdo = new MemoryRateLimitPdo($baseClock);
for ($ipNumber = 1; $ipNumber <= 7; $ipNumber++) {
    $identity = testIdentity('198.51.100.' . $ipNumber);
    for ($attempt = 0; $attempt < 8; $attempt++) {
        loginAbuseCheck(consumeLoginTestAttempt($distributedPdo, 'target@example.test', $identity), 'Distributed requests remain bounded by each account-and-IP bucket.');
    }
}
$eighthIdentity = testIdentity('198.51.100.8');
for ($attempt = 0; $attempt < 4; $attempt++) {
    loginAbuseCheck(consumeLoginTestAttempt($distributedPdo, 'target@example.test', $eighthIdentity), 'The aggregate account window permits requests up to its stated ceiling.');
}
loginAbuseCheck(!consumeLoginTestAttempt($distributedPdo, 'target@example.test', $eighthIdentity), 'Distributed account traffic reaches the aggregate account ceiling.');
$distributedPdo->clock += 900;
loginAbuseCheck(consumeLoginTestAttempt($distributedPdo, 'target@example.test', $eighthIdentity), 'Fixed-window protection expires after the 15-minute window.');

$sharedIpPdo = new MemoryRateLimitPdo($baseClock);
$sharedIp = testIdentity('203.0.113.20');
for ($accountNumber = 1; $accountNumber <= 3; $accountNumber++) {
    for ($attempt = 0; $attempt < 8; $attempt++) {
        loginAbuseCheck(consumeLoginTestAttempt($sharedIpPdo, "person{$accountNumber}@example.test", $sharedIp), 'Different accounts on one shared IP keep distinct account-specific buckets.');
    }
}
for ($attempt = 0; $attempt < 6; $attempt++) {
    loginAbuseCheck(consumeLoginTestAttempt($sharedIpPdo, 'person4@example.test', $sharedIp), 'The shared IP bucket remains available below its aggregate threshold.');
}
loginAbuseCheck(!consumeLoginTestAttempt($sharedIpPdo, 'person4@example.test', $sharedIp), 'The existing shared-IP ceiling still applies across accounts.');

$dummyInfo = password_get_info(CLIMA_AUTH_DUMMY_PASSWORD_HASH);
$realFixtureHash = password_hash('correct isolated test credential', PASSWORD_ARGON2ID);
$realFixtureInfo = password_get_info($realFixtureHash);
loginAbuseCheck(($dummyInfo['algoName'] ?? '') === 'argon2id', 'The fixed unknown-account hash is a valid Argon2id hash.');
loginAbuseCheck(($dummyInfo['options'] ?? []) === ($realFixtureInfo['options'] ?? []), 'The dummy hash matches the active PHP runtime Argon2id defaults.');
loginAbuseCheck(password_verify(str_repeat('x', 32), CLIMA_AUTH_DUMMY_PASSWORD_HASH), 'The fixed dummy hash verifies with a never-issued fixture phrase.');
loginAbuseCheck(!climaLoginPasswordMatches(str_repeat('x', 32), null), 'A dummy-hash match never authenticates an unknown account.');
loginAbuseCheck(!climaLoginPasswordMatches('incorrect fixture phrase', null), 'Unknown-account attempts still perform a dummy verification and fail.');
loginAbuseCheck(climaLoginPasswordMatches('correct isolated test credential', $realFixtureHash), 'A correct credential matches its stored Argon2id hash.');
loginAbuseCheck(!climaLoginPasswordMatches('wrong isolated test credential', $realFixtureHash), 'An incorrect credential does not match an existing account hash.');

$loginSource = file_get_contents(__DIR__ . '/../backend/auth/login.php');
loginAbuseCheck(
    is_string($loginSource) &&
        str_contains($loginSource, "if (!\$user || !\$passwordMatches)") &&
        str_contains($loginSource, "['error' => 'Email or password is incorrect.'], 401") &&
        !str_contains($loginSource, 'climaLoginIsBlocked'),
    'Unknown accounts and incorrect passwords share one generic 401 branch without the old account-only lock.'
);

$savedServer = $_SERVER;
$savedTrustedProxies = getenv('CLIMA_TRUSTED_PROXIES');
$savedRender = getenv('RENDER');
putenv('CLIMA_TRUSTED_PROXIES=');
putenv('RENDER');
$_SERVER = [
    'REMOTE_ADDR' => '203.0.113.44',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.12',
];
loginAbuseCheck(climaResolveCanonicalClientIp() === '203.0.113.44', 'Forwarded IP values from an untrusted source are ignored.');
putenv('CLIMA_TRUSTED_PROXIES=127.0.0.1');
$_SERVER = [
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.12',
];
loginAbuseCheck(climaResolveCanonicalClientIp() === '198.51.100.12', 'Forwarded client IP is used only from the configured proxy.');

putenv('RENDER=true');
putenv('CLIMA_TRUSTED_PROXIES=');
$_SERVER = [
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_CF_CONNECTING_IP' => '198.51.100.12',
    'HTTP_X_FORWARDED_FOR' => '203.0.113.44',
];
loginAbuseCheck(
    climaResolveCanonicalClientIp() === '198.51.100.12',
    'Render rate-limit identity uses the validated single Cloudflare address, not the caller-controlled XFF chain.'
);
$renderHmacKey = str_repeat('r', 32);
$firstRenderRateLimitKey = climaResolveRateLimitIpKey($renderHmacKey);
$_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.77, 203.0.113.88';
loginAbuseCheck(
    climaResolveCanonicalClientIp() === '198.51.100.12'
        && climaResolveRateLimitIpKey($renderHmacKey) === $firstRenderRateLimitKey
        && preg_match('/^[a-f0-9]{64}$/D', $firstRenderRateLimitKey) === 1,
    'Changing XFF cannot change or expose the pseudonymous Render rate-limit identity.'
);

foreach ([
    ['REMOTE_ADDR' => '127.0.0.1'],
    ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => 'not-an-ip'],
    ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '198.51.100.1, 203.0.113.1'],
] as $invalidRenderIdentity) {
    $_SERVER = $invalidRenderIdentity + ['HTTP_X_FORWARDED_FOR' => '198.51.100.12'];
    try {
        climaResolveRateLimitIpKey($renderHmacKey);
        throw new RuntimeException('An unavailable Render client identity must fail closed.');
    } catch (ClimaApiProtectionException) {
        loginAbuseCheck(true, 'Missing or malformed Render identity fails safely without XFF fallback.');
    }
}

putenv('RENDER');
$_SERVER = [
    'REMOTE_ADDR' => '203.0.113.55',
    'HTTP_CF_CONNECTING_IP' => '198.51.100.12',
];
loginAbuseCheck(
    climaResolveCanonicalClientIp() === '203.0.113.55',
    'A CF header does not replace the existing non-Render local identity behavior.'
);
$_SERVER = $savedServer;
putenv($savedTrustedProxies === false ? 'CLIMA_TRUSTED_PROXIES' : 'CLIMA_TRUSTED_PROXIES=' . $savedTrustedProxies);
putenv($savedRender === false ? 'RENDER' : 'RENDER=' . $savedRender);

$cleanupPdo = new MemoryLoginCleanupPdo();
$now = time();
$cleanupPdo->rows = [
    'expired-window' => [
        'window_started_at' => gmdate('Y-m-d H:i:s', $now - 901),
        'locked_until' => null,
    ],
    'expired-lock' => [
        'window_started_at' => gmdate('Y-m-d H:i:s', $now - 1800),
        'locked_until' => gmdate('Y-m-d H:i:s', $now - 1),
    ],
    'active-window' => [
        'window_started_at' => gmdate('Y-m-d H:i:s', $now - 60),
        'locked_until' => null,
    ],
    'active-lock' => [
        'window_started_at' => gmdate('Y-m-d H:i:s', $now - 900),
        'locked_until' => gmdate('Y-m-d H:i:s', $now + 120),
    ],
];
$deleted = climaCleanupExpiredLoginAttempts($cleanupPdo, 1);
loginAbuseCheck($deleted === 1 && count($cleanupPdo->rows) === 3, 'Cleanup removes at most the requested batch of expired records.');
loginAbuseCheck(isset($cleanupPdo->rows['active-window']) && isset($cleanupPdo->rows['active-lock']), 'Cleanup preserves active windows and active lock records.');
loginAbuseCheck(
    str_contains($cleanupPdo->preparedSql, 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL 900 SECOND)') &&
        str_contains($cleanupPdo->preparedSql, 'LIMIT ?'),
    'Cleanup uses the UTC expiry boundary and a prepared bounded batch.'
);
$schema = file_get_contents(__DIR__ . '/../database/clima_app_schema.sql');
$migration = file_get_contents(__DIR__ . '/../database/migrations/add_login_attempt_cleanup_index.sql');
loginAbuseCheck(
    is_string($schema) && str_contains($schema, 'idx_login_attempt_limits_expiration') &&
        is_string($migration) && str_contains($migration, 'ALTER TABLE login_attempt_limits'),
    'The clean schema and a separate existing-database migration include the bounded-cleanup index.'
);

$brokenPdo = new class extends PDO {
    public function __construct()
    {
    }

    public function beginTransaction(): bool
    {
        return true;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        throw new RuntimeException('Synthetic isolated protection-storage failure.');
    }
};
$_SERVER = ['REMOTE_ADDR' => '203.0.113.45'];
try {
    climaAuthConsumeLoginAccountLimits($brokenPdo, 'person@example.test');
    throw new RuntimeException('A storage failure must block login processing.');
} catch (ClimaAuthProtectionException) {
    loginAbuseCheck(true, 'Rate-limit storage failure remains fail closed.');
}
$_SERVER = $savedServer;
putenv($oldHmacKey === false ? 'CLIMA_RATE_LIMIT_HMAC_KEY' : 'CLIMA_RATE_LIMIT_HMAC_KEY=' . $oldHmacKey);

$helperPath = realpath(__DIR__ . '/../backend/helpers/api_rate_limits.php');
$missingKeyCode = 'putenv("CLIMA_RATE_LIMIT_HMAC_KEY"); require $argv[1]; '
    . 'try { climaProtectionHmacKey(); exit(2); } '
    . 'catch (ClimaApiProtectionException) { exit(0); }';
$missingKeyProcess = proc_open(
    [PHP_BINARY, '-r', $missingKeyCode, $helperPath],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $missingKeyPipes
);
if (!is_resource($missingKeyProcess)) {
    throw new RuntimeException('Could not start the isolated missing-key probe.');
}
fclose($missingKeyPipes[0]);
stream_get_contents($missingKeyPipes[1]);
stream_get_contents($missingKeyPipes[2]);
fclose($missingKeyPipes[1]);
fclose($missingKeyPipes[2]);
$missingKeyExit = proc_close($missingKeyProcess);
loginAbuseCheck($missingKeyExit === 0, 'Missing HMAC configuration fails closed in a clean process.');

$loginChange = file_get_contents(__DIR__ . '/../backend/auth/login.php');
loginAbuseCheck(
    is_string($loginChange) &&
        strpos($loginChange, 'climaAuthConsumeLoginAccountLimits') < strpos($loginChange, '$stmt = $pdo->prepare') &&
        strpos($loginChange, 'climaAuthRegenerateSessionId') > strpos($loginChange, 'if (!$user || !$passwordMatches)') &&
        strpos($loginChange, 'startClimaSession()') > strpos($loginChange, 'if (!$user || !$passwordMatches)') &&
        !str_contains($loginChange, 'climaClearFailedLogins') &&
        !str_contains($loginChange, 'DELETE FROM api_rate_limit_counters'),
    'Limits run before password lookup, sessions are created only after success, and successful login does not clear active windows.'
);

echo "Login abuse protection tests passed.\n";
