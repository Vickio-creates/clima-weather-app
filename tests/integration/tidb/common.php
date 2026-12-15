<?php

declare(strict_types=1);

const CLIMA_TIDB_TEST_DATABASE = 'clima_integration_test_20261214_c7e92b';
const CLIMA_TIDB_TEST_USER_SUFFIX = '.it_c7e92b';

/** Fail closed before any fixture write unless both schema and SQL identity are exact. */
function climaTidbAssertIsolated(PDO $pdo): void
{
    if (getenv('APP_ENV') !== 'production') {
        throw new RuntimeException('The isolated TiDB harness requires its production-mode PDO path.');
    }

    $configuredDatabase = getenv('CLIMA_DB_NAME');
    $configuredUser = getenv('CLIMA_DB_USER');
    $expectedUser = getenv('CLIMA_TIDB_TEST_EXPECTED_USER');
    if (
        $configuredDatabase !== CLIMA_TIDB_TEST_DATABASE ||
        $configuredDatabase === 'clima_app' ||
        !is_string($configuredUser) || $configuredUser === '' ||
        $configuredUser !== $expectedUser ||
        !str_ends_with($configuredUser, CLIMA_TIDB_TEST_USER_SUFFIX)
    ) {
        throw new RuntimeException('The approved disposable database or test account identity did not match.');
    }

    $environment = climaDatabaseRuntimeEnvironment();
    $config = climaResolveDatabaseConfig($environment, null);
    $options = climaDatabasePdoOptions($config);
    if (
        $config['database'] !== CLIMA_TIDB_TEST_DATABASE ||
        $config['port'] !== 4000 ||
        $config['tls_required'] !== true ||
        ($options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] ?? false) !== true
    ) {
        throw new RuntimeException('The isolated connection did not retain verified TLS settings.');
    }

    $statement = $pdo->query('SELECT DATABASE() AS selected_database, CURRENT_USER() AS account_identity');
    $identity = $statement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($identity) || $identity['selected_database'] !== CLIMA_TIDB_TEST_DATABASE) {
        throw new RuntimeException('The server selected a different database.');
    }

    $actualUser = explode('@', (string) ($identity['account_identity'] ?? ''), 2)[0];
    if ($actualUser !== $expectedUser) {
        throw new RuntimeException('The server authenticated a different SQL account.');
    }

    $expectedGrants = [
        'users' => ['INSERT', 'SELECT', 'UPDATE'],
        'user_profiles' => ['INSERT', 'SELECT', 'UPDATE'],
        'user_preferences' => ['INSERT', 'SELECT', 'UPDATE'],
        'chat_history' => ['DELETE', 'INSERT', 'SELECT'],
        'weather_api_cache' => ['DELETE', 'INSERT', 'SELECT', 'UPDATE'],
        'api_rate_limit_counters' => ['DELETE', 'INSERT', 'SELECT', 'UPDATE'],
        'login_attempt_limits' => ['DELETE', 'SELECT'],
    ];
    $grantRows = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
    $actualGrants = [];
    foreach ($grantRows as $grantRow) {
        $grant = strtolower(str_replace('`', '', (string) $grantRow));
        if (preg_match('/^grant\s+usage\s+on\s+\*\.\*/', $grant) === 1) {
            continue;
        }
        if (
            preg_match(
                '/^grant\s+([a-z, ]+)\s+on\s+([a-z0-9_]+)\.([a-z0-9_]+)\s+to\s+/D',
                $grant,
                $matches
            ) !== 1 ||
            strtolower($matches[2]) !== CLIMA_TIDB_TEST_DATABASE ||
            str_contains($grant, 'clima_app') || str_contains($grant, 'grant option')
        ) {
            throw new RuntimeException('The temporary runtime account has a grant outside the expected table scope.');
        }

        $table = strtolower($matches[3]);
        $privileges = array_map('strtoupper', array_map('trim', explode(',', $matches[1])));
        sort($privileges);
        if (!isset($expectedGrants[$table]) || $privileges !== $expectedGrants[$table]) {
            throw new RuntimeException('The temporary runtime account has unexpected table privileges.');
        }
        if (isset($actualGrants[$table])) {
            throw new RuntimeException('The temporary runtime account has duplicate table grant entries.');
        }
        $actualGrants[$table] = true;
    }
    if (count($actualGrants) !== count($expectedGrants)) {
        throw new RuntimeException('The temporary runtime account does not have the exact expected table grants.');
    }

    $tls = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM);
    if (!is_array($tls) || !is_string($tls[1] ?? null) || $tls[1] === '') {
        throw new RuntimeException('The database session did not report an active TLS cipher.');
    }

    $timezone = $pdo->query('SELECT @@session.time_zone')->fetchColumn();
    if ($timezone !== '+00:00') {
        throw new RuntimeException('The database session timezone is not UTC.');
    }
}

function climaTidbAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function climaTidbResult(string $id, string $objective, string $expected, string $actual, string $status): array
{
    return [
        'test_id' => $id,
        'objective' => $objective,
        'expected' => $expected,
        'actual' => $actual,
        'status' => $status,
    ];
}

/** Keep database driver details out of result evidence while retaining useful codes. */
function climaTidbSafeFailure(Throwable $error): string
{
    if ($error instanceof PDOException && is_array($error->errorInfo ?? null)) {
        $state = $error->errorInfo[0] ?? null;
        $driverCode = $error->errorInfo[1] ?? null;
        $safeState = is_string($state) && preg_match('/^[A-Z0-9]{5}$/D', $state) ? $state : 'unknown';
        $safeCode = is_int($driverCode) || is_string($driverCode) && ctype_digit($driverCode)
            ? (string) $driverCode
            : 'unknown';
        return 'Database operation failed (SQLSTATE ' . $safeState . ', driver code ' . $safeCode . ').';
    }

    return 'Test operation failed; diagnostic details were suppressed.';
}

/** Treat only a database constraint response as the expected negative-write result. */
function climaTidbIsConstraintError(PDOException $error): bool
{
    return ($error->errorInfo[0] ?? null) === '23000';
}

/** A permission test passes only for a server access-denied code, not a syntax or network error. */
function climaTidbIsDdlDenied(PDOException $error): bool
{
    $driverCode = $error->errorInfo[1] ?? null;
    return in_array((int) $driverCode, [1044, 1142, 1227], true);
}
