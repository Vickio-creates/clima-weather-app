<?php

declare(strict_types=1);

/**
 * Read only the database settings needed by this connection.
 * Values are used in memory and are never written to logs or responses.
 */
function climaDatabaseRuntimeEnvironment(): array
{
    $names = [
        'APP_ENV',
        'RENDER',
        'CLIMA_DB_HOST',
        'CLIMA_DB_PORT',
        'CLIMA_DB_NAME',
        'CLIMA_DB_USER',
        'CLIMA_DB_PASSWORD',
        'CLIMA_DB_CHARSET',
        'CLIMA_DB_SSL_CA',
    ];
    $environment = [];

    foreach ($names as $name) {
        $value = getenv($name);
        if ($value !== false) {
            $environment[$name] = $value;
        }
    }

    return $environment;
}

/**
 * Render and explicitly configured production/staging processes must never
 * fall back to the ignored local PHP configuration file.
 */
function climaDatabaseEnvironmentConfigRequested(array $environment): bool
{
    $appEnvironment = strtolower(trim((string) ($environment['APP_ENV'] ?? '')));
    $renderEnvironment = strtolower(trim((string) ($environment['RENDER'] ?? '')));

    if ($renderEnvironment === 'true' || in_array($appEnvironment, ['production', 'staging'], true)) {
        return true;
    }

    foreach ([
        'CLIMA_DB_HOST',
        'CLIMA_DB_PORT',
        'CLIMA_DB_NAME',
        'CLIMA_DB_USER',
        'CLIMA_DB_PASSWORD',
        'CLIMA_DB_CHARSET',
        'CLIMA_DB_SSL_CA',
    ] as $name) {
        if (array_key_exists($name, $environment)) {
            return true;
        }
    }

    if (!in_array($appEnvironment, ['', 'local', 'development', 'test'], true)) {
        throw new InvalidArgumentException('The application environment is not supported.');
    }

    return false;
}

/** Resolve and validate either complete server environment settings or local settings. */
function climaResolveDatabaseConfig(array $environment, ?array $localConfig): array
{
    if (climaDatabaseEnvironmentConfigRequested($environment)) {
        return climaValidateDatabaseConfig([
            'host' => $environment['CLIMA_DB_HOST'] ?? null,
            'port' => $environment['CLIMA_DB_PORT'] ?? null,
            'database' => $environment['CLIMA_DB_NAME'] ?? null,
            'username' => $environment['CLIMA_DB_USER'] ?? null,
            'password' => $environment['CLIMA_DB_PASSWORD'] ?? null,
            'charset' => $environment['CLIMA_DB_CHARSET'] ?? null,
            'ssl_ca' => $environment['CLIMA_DB_SSL_CA'] ?? null,
        ], true);
    }

    if ($localConfig === null) {
        throw new RuntimeException('Local database configuration is missing.');
    }

    return climaValidateDatabaseConfig([
        'host' => $localConfig['host'] ?? null,
        'port' => $localConfig['port'] ?? 3306,
        'database' => $localConfig['database'] ?? null,
        'username' => $localConfig['username'] ?? null,
        'password' => $localConfig['password'] ?? null,
        'charset' => $localConfig['charset'] ?? 'utf8mb4',
        'ssl_ca' => $localConfig['ssl_ca'] ?? null,
    ], false);
}

/** Reject malformed connection settings before they can reach the PDO driver. */
function climaValidateDatabaseConfig(array $config, bool $requireTls): array
{
    $host = $config['host'];
    $database = $config['database'];
    $username = $config['username'];
    $password = $config['password'];
    $charset = $config['charset'];
    $port = climaDatabasePort($config['port']);

    if (
        !is_string($host) || trim($host) === '' || strlen($host) > 253 ||
        preg_match('/[;\x00-\x20\x7f]/', $host) === 1 ||
        !climaDatabaseHostIsValid(trim($host)) ||
        !is_string($database) || !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $database) ||
        !is_string($username) || !preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $username) ||
        !is_string($password) || strlen($password) > 4096 || ($requireTls && $password === '') ||
        !is_string($charset) || $charset !== 'utf8mb4'
    ) {
        throw new InvalidArgumentException('Database configuration is incomplete or invalid.');
    }

    $caPath = $config['ssl_ca'];
    if ($requireTls || $caPath !== null && $caPath !== '') {
        if (
            !is_string($caPath) || trim($caPath) === '' ||
            !is_file($caPath) || !is_readable($caPath)
        ) {
            throw new InvalidArgumentException('Database TLS configuration is incomplete or invalid.');
        }
        $caPath = realpath($caPath);
        if (!is_string($caPath)) {
            throw new InvalidArgumentException('Database TLS configuration is incomplete or invalid.');
        }
    } else {
        $caPath = null;
    }

    return [
        'host' => trim($host),
        'port' => $port,
        'database' => $database,
        'username' => $username,
        'password' => $password,
        'charset' => $charset,
        'ssl_ca' => $caPath,
        'tls_required' => $requireTls || $caPath !== null,
    ];
}

function climaDatabaseHostIsValid(string $host): bool
{
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return true;
    }

    return preg_match(
        '/^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?))*$/D',
        $host
    ) === 1;
}

function climaDatabasePort(mixed $value): int
{
    if (is_int($value)) {
        $port = $value;
    } elseif (is_string($value) && preg_match('/^[0-9]{1,5}$/D', $value) === 1) {
        $port = (int) $value;
    } else {
        throw new InvalidArgumentException('Database configuration is incomplete or invalid.');
    }

    if ($port < 1 || $port > 65535) {
        throw new InvalidArgumentException('Database configuration is incomplete or invalid.');
    }

    return $port;
}

function climaDatabaseDsn(array $config): string
{
    return sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $config['host'],
        $config['port'],
        $config['database'],
        $config['charset']
    );
}

/** Configure TLS verification and UTC before PDO opens the connection. */
function climaDatabasePdoOptions(array $config): array
{
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00'",
    ];

    if ($config['tls_required']) {
        if (
            !extension_loaded('pdo_mysql') || !extension_loaded('mysqlnd') ||
            !defined('PDO::MYSQL_ATTR_SSL_CA') ||
            !defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')
        ) {
            throw new RuntimeException('The PHP MySQL driver cannot enforce the required TLS verification.');
        }

        // The CA bundle validates the certificate chain; this flag also checks its host identity.
        $options[PDO::MYSQL_ATTR_SSL_CA] = $config['ssl_ca'];
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
    }

    return $options;
}

/** Create and reuse one PDO connection for the current request. */
function getPDO(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $environment = climaDatabaseRuntimeEnvironment();
    $localConfig = null;

    if (!climaDatabaseEnvironmentConfigRequested($environment)) {
        // Local development keeps using the ignored PHP config file and its existing key names.
        $configFile = __DIR__ . '/database.php';
        if (!is_file($configFile)) {
            throw new RuntimeException('Local database configuration is missing.');
        }

        $loadedConfig = require $configFile;
        if (!is_array($loadedConfig)) {
            throw new RuntimeException('Local database configuration is invalid.');
        }
        $localConfig = $loadedConfig;
    }

    // A partial production environment must fail here rather than borrowing local credentials.
    $config = climaResolveDatabaseConfig($environment, $localConfig);
    $pdo = new PDO(
        climaDatabaseDsn($config),
        $config['username'],
        $config['password'],
        climaDatabasePdoOptions($config)
    );

    return $pdo;
}
