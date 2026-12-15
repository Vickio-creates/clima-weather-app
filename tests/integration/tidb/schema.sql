-- Disposable TiDB integration schema only. This file contains definitions, not data.
-- Stop if CREATE DATABASE fails; do not use IF NOT EXISTS or rerun over partial state.
CREATE DATABASE clima_integration_test_20261214_c7e92b
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE clima_integration_test_20261214_c7e92b;

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    session_version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempt_limits (
    account_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    locked_until DATETIME NULL,
    INDEX idx_login_attempt_limits_expiration (locked_until, window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE weather_api_cache (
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

CREATE TABLE api_rate_limit_counters (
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

CREATE TABLE user_profiles (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL UNIQUE,
    default_location VARCHAR(120) NOT NULL DEFAULT '',
    main_activity VARCHAR(80) NOT NULL DEFAULT '',
    bio TEXT NULL,
    personal_tags JSON NULL,
    avatar_path VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_profiles_user
    FOREIGN KEY (user_id) REFERENCES users(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_preferences (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL UNIQUE,
    unit_system VARCHAR(20) NOT NULL DEFAULT 'Metric',
    theme VARCHAR(20) NOT NULL DEFAULT 'light',
    notify_email TINYINT(1) NOT NULL DEFAULT 1,
    notify_push TINYINT(1) NOT NULL DEFAULT 0,
    notify_weather_alerts TINYINT(1) NOT NULL DEFAULT 1,
    weather_alert_types JSON NULL,
    notify_severe TINYINT(1) NOT NULL DEFAULT 1,
    notify_rain TINYINT(1) NOT NULL DEFAULT 1,
    notify_air_quality TINYINT(1) NOT NULL DEFAULT 1,
    notify_daily_summary TINYINT(1) NOT NULL DEFAULT 0,
    notify_activity_reminders TINYINT(1) NOT NULL DEFAULT 1,
    notify_clothing_recommendations TINYINT(1) NOT NULL DEFAULT 1,
    notify_general_updates TINYINT(1) NOT NULL DEFAULT 0,
    quiet_hours_from TIME NOT NULL DEFAULT '22:00:00',
    quiet_hours_to TIME NOT NULL DEFAULT '07:00:00',
    privacy_location VARCHAR(80) NOT NULL DEFAULT 'While using the app',
    profile_personalization TINYINT(1) NOT NULL DEFAULT 1,
    activity_history TINYINT(1) NOT NULL DEFAULT 1,
    activities JSON NULL,
    weather_focus JSON NULL,
    weather_sensitivities JSON NULL,
    clothing_style JSON NULL,
    assistant_tone JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_preferences_user
    FOREIGN KEY (user_id) REFERENCES users(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE chat_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    user_prompt TEXT NOT NULL,
    weather_context JSON NULL,
    assistant_response TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_chat_user
    FOREIGN KEY (user_id) REFERENCES users(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
