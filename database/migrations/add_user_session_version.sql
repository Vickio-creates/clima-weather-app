-- Existing accounts receive version 1 through the non-null default.
-- This migration does not update password or profile data.
ALTER TABLE users
    ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER password_hash;
