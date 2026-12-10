-- Keep existing user choices unchanged while making future unselected values explicit.
ALTER TABLE user_profiles
    MODIFY main_activity VARCHAR(80) NOT NULL DEFAULT '';
