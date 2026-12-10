-- Keep the existing NOT NULL column while making an unconfigured location explicit.
-- This changes only the default for future rows; existing saved locations are preserved.
ALTER TABLE user_profiles
    MODIFY default_location VARCHAR(120) NOT NULL DEFAULT '';
