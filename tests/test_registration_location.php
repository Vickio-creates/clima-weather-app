<?php

declare(strict_types=1);

function registrationLocationCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = dirname(__DIR__);
$registration = file_get_contents($root . '/backend/auth/register.php');
$schema = file_get_contents($root . '/database/clima_app_schema.sql');
$migration = file_get_contents($root . '/database/migrations/allow_unconfigured_primary_location.sql');
$activityMigration = file_get_contents($root . '/database/migrations/allow_unselected_main_activity.sql');
$userHelper = file_get_contents($root . '/backend/helpers/user.php');
$profileScript = file_get_contents($root . '/scripts/profile.js');
$profileMarkup = file_get_contents($root . '/profile.html');
$preferencesEndpoint = file_get_contents($root . '/backend/profile/update_preferences.php');

registrationLocationCheck(is_string($registration), 'Registration source is readable.');
registrationLocationCheck(is_string($schema), 'Clean schema is readable.');
registrationLocationCheck(is_string($migration), 'Location default migration is readable.');
registrationLocationCheck(is_string($activityMigration), 'Main activity default migration is readable.');
registrationLocationCheck(is_string($userHelper), 'User payload helper is readable.');
registrationLocationCheck(is_string($profileScript), 'Profile weather source is readable.');
registrationLocationCheck(is_string($profileMarkup), 'Profile markup is readable.');
registrationLocationCheck(is_string($preferencesEndpoint), 'Lifestyle preference endpoint is readable.');

registrationLocationCheck(
    preg_match('/\$insertProfile->execute\(\[\s*\$userId,\s*\'\',\s*\'\',\s*\]\);/s', $registration) === 1,
    'Registration stores empty location and main activity values until the user selects them.'
);
registrationLocationCheck(
    !str_contains($registration, 'Klaipėda, Lithuania') &&
        preg_match("/default_location VARCHAR\\(120\\) NOT NULL DEFAULT ''/", $schema) === 1 &&
        preg_match("/main_activity VARCHAR\\(80\\) NOT NULL DEFAULT ''/", $schema) === 1,
    'Registration and the clean schema do not assign fabricated location or activity defaults.'
);
registrationLocationCheck(
    preg_match("/MODIFY default_location VARCHAR\\(120\\) NOT NULL DEFAULT ''/", $migration) === 1 &&
        !preg_match('/\bUPDATE\s+user_profiles\b/i', $migration),
    'The migration changes only the future default and preserves existing saved locations.'
);
registrationLocationCheck(
    preg_match("/MODIFY main_activity VARCHAR\\(80\\) NOT NULL DEFAULT ''/", $activityMigration) === 1 &&
        !preg_match('/\\bUPDATE\\s+user_profiles\\b/i', $activityMigration),
    'The activity migration changes only the column default and preserves existing user values.'
);
registrationLocationCheck(
    str_contains($userHelper, <<<'PHP'
'location' => is_string($row['default_location'] ?? null)
            ? trim($row['default_location'])
            : '',
PHP
    ) &&
        !str_contains($userHelper, 'Klaipėda, Lithuania'),
    'The authenticated user payload preserves a blank primary location.'
);
registrationLocationCheck(
    str_contains($userHelper, "'activity' => is_string") &&
        !str_contains($userHelper, "?: 'Walking'") &&
        str_contains($userHelper, "'personalTags' => decodePreferenceList"),
    'The authenticated payload preserves an empty activity separately from lifestyle and tags.'
);
registrationLocationCheck(
    str_contains($preferencesEndpoint, "'activities' => 'activities'") &&
        !str_contains($preferencesEndpoint, 'main_activity'),
    'Updating lifestyle categories does not write the separate main daily activity column.'
);
registrationLocationCheck(
    !str_contains($profileScript, 'location || "Klaipėda"') &&
        str_contains($profileScript, 'if (!savedLocation) return "";') &&
        str_contains($profileScript, 'if (!city)') &&
        str_contains($profileScript, 'showProfileWeatherUnavailable("Set a primary location to view its weather.")'),
    'Profile weather stops with clear unavailable guidance when no primary location exists.'
);
registrationLocationCheck(
    !str_contains($profileMarkup, 'data-user-location>Klaipėda') &&
        !str_contains($profileMarkup, 'Clear Sky / Sunny'),
    'Profile markup does not display a fabricated default location or sample weather.'
);

echo "Registration location contract tests passed.\n";
