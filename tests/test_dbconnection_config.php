<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/config/dbconnection.php';

function dbConnectionConfigCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectDatabaseConfigRejected(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (InvalidArgumentException|RuntimeException) {
        return;
    }

    throw new RuntimeException($message);
}

function probeMissingProductionDatabaseConfig(): void
{
    $connectionFile = realpath(__DIR__ . '/../backend/config/dbconnection.php');
    if (!is_string($connectionFile)) {
        throw new RuntimeException('Could not locate the PDO connection implementation.');
    }

    $bootstrap = 'foreach (["APP_ENV", "RENDER", "CLIMA_DB_HOST", "CLIMA_DB_PORT", "CLIMA_DB_NAME", "CLIMA_DB_USER", "CLIMA_DB_PASSWORD", "CLIMA_DB_CHARSET", "CLIMA_DB_SSL_CA"] as $key) { putenv($key); unset($_ENV[$key], $_SERVER[$key]); }'
        . 'putenv("APP_ENV=production");'
        . 'require ' . var_export($connectionFile, true) . ';'
        . 'try { getPDO(); fwrite(STDOUT, "opened"); exit(2); }'
        . 'catch (InvalidArgumentException) { fwrite(STDOUT, "closed"); }';
    $process = proc_open([PHP_BINARY, '-r', $bootstrap], [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the isolated missing-configuration probe.');
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $diagnostic = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || $output !== 'closed') {
        throw new RuntimeException('getPDO must fail before attempting a production connection when settings are missing.');
    }
}

if (!extension_loaded('pdo_mysql') || !extension_loaded('mysqlnd')) {
    throw new RuntimeException('The PDO MySQL and mysqlnd extensions are required for these connection tests.');
}

$localConfig = [
    'host' => '127.0.0.1',
    'database' => 'clima_app',
    'username' => 'root',
    'password' => '',
    'charset' => 'utf8mb4',
];
$local = climaResolveDatabaseConfig([], $localConfig);
dbConnectionConfigCheck($local['port'] === 3306, 'Existing local configuration keeps MySQL port 3306 by default.');
dbConnectionConfigCheck($local['tls_required'] === false, 'Existing local MySQL can continue without TLS.');
dbConnectionConfigCheck(
    climaDatabaseDsn($local) === 'mysql:host=127.0.0.1;port=3306;dbname=clima_app;charset=utf8mb4',
    'The local DSN includes validated defaults and the explicit port.'
);

$caPath = tempnam(sys_get_temp_dir(), 'clima-db-ca-');
if (!is_string($caPath)) {
    throw new RuntimeException('Could not create an isolated CA-path fixture.');
}

try {
    if (file_put_contents($caPath, "test-only CA path fixture\n") === false) {
        throw new RuntimeException('Could not write an isolated CA-path fixture.');
    }

    $productionEnvironment = [
        'APP_ENV' => 'production',
        'CLIMA_DB_HOST' => 'db.example.invalid',
        'CLIMA_DB_PORT' => '4000',
        'CLIMA_DB_NAME' => 'clima_app',
        'CLIMA_DB_USER' => 'instance.runtime',
        'CLIMA_DB_PASSWORD' => 'test-only-password-fixture',
        'CLIMA_DB_CHARSET' => 'utf8mb4',
        'CLIMA_DB_SSL_CA' => $caPath,
    ];
    $production = climaResolveDatabaseConfig($productionEnvironment, $localConfig);
    dbConnectionConfigCheck($production['port'] === 4000, 'Production accepts the configured TiDB port.');
    dbConnectionConfigCheck($production['tls_required'] === true, 'Production requires verified TLS.');
    dbConnectionConfigCheck($production['ssl_ca'] === realpath($caPath), 'The production CA path is validated.');

    $dsn = climaDatabaseDsn($production);
    dbConnectionConfigCheck(
        str_contains($dsn, 'port=4000') && str_contains($dsn, 'dbname=clima_app') &&
        !str_contains($dsn, $productionEnvironment['CLIMA_DB_PASSWORD']),
        'The production DSN contains endpoint settings but never embeds the password.'
    );

    $options = climaDatabasePdoOptions($production);
    dbConnectionConfigCheck(
        $options[PDO::MYSQL_ATTR_SSL_CA] === realpath($caPath) &&
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] === true,
        'Production PDO options configure CA and server-host identity verification.'
    );
    dbConnectionConfigCheck(
        $options[PDO::MYSQL_ATTR_INIT_COMMAND] === "SET time_zone = '+00:00'",
        'Every connection sets its session timezone to UTC.'
    );
    dbConnectionConfigCheck(
        $options[PDO::ATTR_EMULATE_PREPARES] === false,
        'Native prepared statements remain enabled.'
    );

    expectDatabaseConfigRejected(
        static fn() => climaResolveDatabaseConfig(['APP_ENV' => 'production'], $localConfig),
        'Production with missing environment variables must not fall back to local credentials.'
    );
    expectDatabaseConfigRejected(
        static fn() => climaResolveDatabaseConfig([
            'RENDER' => 'true',
            'CLIMA_DB_HOST' => 'db.example.invalid',
        ], $localConfig),
        'A partial Render environment must fail closed instead of borrowing local values.'
    );
    expectDatabaseConfigRejected(
        static fn() => climaResolveDatabaseConfig([
            'CLIMA_DB_HOST' => 'db.example.invalid',
        ], $localConfig),
        'Partial local environment configuration must not be mixed with the local PHP file.'
    );

    foreach ([
        'CLIMA_DB_HOST',
        'CLIMA_DB_PORT',
        'CLIMA_DB_NAME',
        'CLIMA_DB_USER',
        'CLIMA_DB_PASSWORD',
        'CLIMA_DB_CHARSET',
        'CLIMA_DB_SSL_CA',
    ] as $requiredVariable) {
        $incomplete = $productionEnvironment;
        unset($incomplete[$requiredVariable]);
        expectDatabaseConfigRejected(
            static fn() => climaResolveDatabaseConfig($incomplete, $localConfig),
            'Every required production variable must be present.'
        );
    }

    foreach ([
        ['CLIMA_DB_HOST' => 'db..example.invalid'],
        ['CLIMA_DB_PORT' => '0'],
        ['CLIMA_DB_PORT' => '65536'],
        ['CLIMA_DB_NAME' => 'clima-app'],
        ['CLIMA_DB_USER' => 'bad user'],
        ['CLIMA_DB_PASSWORD' => ''],
        ['CLIMA_DB_CHARSET' => 'latin1'],
        ['CLIMA_DB_SSL_CA' => $caPath . '.missing'],
    ] as $invalidOverrides) {
        $invalid = array_replace($productionEnvironment, $invalidOverrides);
        expectDatabaseConfigRejected(
            static fn() => climaResolveDatabaseConfig($invalid, $localConfig),
            'Invalid production connection settings must be rejected.'
        );
    }

    expectDatabaseConfigRejected(
        static fn() => climaResolveDatabaseConfig(['APP_ENV' => 'unknown'], $localConfig),
        'Unknown execution environments must not silently select local credentials.'
    );

    probeMissingProductionDatabaseConfig();

    $localTls = climaResolveDatabaseConfig([], array_replace($localConfig, [
        'port' => 3307,
        'ssl_ca' => $caPath,
    ]));
    $localTlsOptions = climaDatabasePdoOptions($localTls);
    dbConnectionConfigCheck(
        $localTls['port'] === 3307 &&
        $localTlsOptions[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] === true,
        'Local database settings may opt into a custom port and verified TLS.'
    );
} finally {
    @unlink($caPath);
}

echo "Database connection configuration tests passed.\n";
