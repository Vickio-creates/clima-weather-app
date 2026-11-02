CREATE TABLE IF NOT EXISTS weather_api_cache (
    cache_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    cache_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_json MEDIUMTEXT NULL,
    expires_at DATETIME NULL,
    refresh_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    refresh_until DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_weather_api_cache_expires_at (expires_at),
    INDEX idx_weather_api_cache_refresh_until (refresh_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_rate_limit_counters (
    scope VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    bucket_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    window_seconds SMALLINT UNSIGNED NOT NULL,
    window_start_epoch BIGINT UNSIGNED NOT NULL,
    request_count INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (scope, bucket_key, window_seconds),
    INDEX idx_api_rate_limit_counters_expires_at (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
