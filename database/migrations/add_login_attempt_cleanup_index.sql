ALTER TABLE login_attempt_limits
    ADD INDEX idx_login_attempt_limits_expiration (locked_until, window_started_at);
