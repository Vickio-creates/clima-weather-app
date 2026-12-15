<?php

/*
 * Local MySQL example only. Copy this file to the ignored database.php for
 * local development; never put production credentials in this file.
 *
 * Production uses environment settings and never loads database.php:
 *   APP_ENV=production
 *   CLIMA_DB_HOST       TiDB Cloud endpoint hostname
 *   CLIMA_DB_PORT       4000 for this TiDB Cloud Starter instance
 *   CLIMA_DB_NAME       clima_app
 *   CLIMA_DB_USER       instance-prefixed restricted runtime username
 *   CLIMA_DB_PASSWORD   runtime account password
 *   CLIMA_DB_CHARSET    utf8mb4
 *   CLIMA_DB_SSL_CA     /etc/ssl/certs/ca-certificates.crt in the Debian container
 *   CLIMA_OPENWEATHER_API_KEY  OpenWeather key, loaded only from production environment
 *   CLIMA_RATE_LIMIT_HMAC_KEY stable random value of at least 32 characters
 *   CLIMA_TRUSTED_PROXIES     verified immediate proxy IPs/CIDRs only
 *   CLIMA_SESSION_IDLE_TIMEOUT_SECONDS       optional; defaults to 1800
 *   CLIMA_SESSION_ABSOLUTE_LIFETIME_SECONDS  optional; defaults to 86400
 *
 * Render sets RENDER=true automatically; this also forces the environment
 * database and OpenWeather configuration paths, even if APP_ENV is omitted.
 * PORT is supplied by Render and is validated by the container entrypoint.
 */
return [
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'clima_app',
    'username' => 'root',
    'password' => '',
    'charset' => 'utf8mb4',
    // Optional for a local TLS-enabled MySQL server; production always requires a CA bundle.
    'ssl_ca' => null,
];
