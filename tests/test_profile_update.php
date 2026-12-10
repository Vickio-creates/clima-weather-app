<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/user.php';
require_once __DIR__ . '/../backend/helpers/profile_update.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectProfileError(callable $callback, int $status, string $message): void
{
    try {
        $callback();
    } catch (ClimaProfileUpdateException $error) {
        check($error->httpStatus === $status, $message . ' (wrong HTTP status)');
        return;
    }

    throw new RuntimeException($message . ' (no validation error)');
}

function validProfileData(array $overrides = []): array
{
    return array_replace([
        'name' => 'Avery Example',
        'email' => 'avery@example.test',
        'location' => '',
        'activity' => '',
        'bio' => 'Enjoys walking.',
        'personalTags' => ['Student'],
        'units' => 'Metric',
        'theme' => 'light',
        'notifications' => [
            'severe' => true,
            'rain' => true,
            'airQuality' => false,
            'dailySummary' => false,
        ],
        'privacy' => [
            'location' => 'While using the app',
            'profilePersonalization' => true,
            'activityHistory' => true,
        ],
    ], $overrides);
}

function probeEndpoint(array $server): string
{
    $endpoint = realpath(__DIR__ . '/../backend/profile/update.php');
    $serverJson = json_encode($server, JSON_THROW_ON_ERROR);
    $code = 'session_save_path(sys_get_temp_dir()); $_SERVER = json_decode($argv[1], true); require $argv[2];';
    $process = proc_open(
        [PHP_BINARY, '-r', $code, $serverJson, $endpoint],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the isolated endpoint probe.');
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    check($exitCode === 0, 'The isolated endpoint probe exits cleanly: ' . $errors);
    return is_string($output) ? $output : '';
}

$sameOriginRequest = [
    'REQUEST_METHOD' => 'POST',
    'HTTP_ORIGIN' => 'http://localhost:8000',
    'HTTP_HOST' => 'localhost:8000',
    'CONTENT_TYPE' => 'application/json; charset=utf-8',
    'CONTENT_LENGTH' => '128',
    'HTTP_SEC_FETCH_SITE' => 'same-origin',
];
climaProfileValidateRequestMetadata($sameOriginRequest);
$trustedProxyBeforeProfileTest = getenv('CLIMA_TRUSTED_PROXIES');
putenv('CLIMA_TRUSTED_PROXIES=127.0.0.1');
climaProfileValidateRequestMetadata(array_replace($sameOriginRequest, [
    'HTTP_ORIGIN' => 'https://clima.example.test',
    'HTTP_HOST' => 'clima.example.test',
    'HTTPS' => 'off',
    'HTTP_X_FORWARDED_PROTO' => 'https',
    'REMOTE_ADDR' => '127.0.0.1',
]));
putenv($trustedProxyBeforeProfileTest === false
    ? 'CLIMA_TRUSTED_PROXIES'
    : 'CLIMA_TRUSTED_PROXIES=' . $trustedProxyBeforeProfileTest);
check(true, 'Profile update origin validation accepts HTTPS from a configured trusted proxy.');
expectProfileError(
    fn () => climaProfileValidateRequestMetadata(array_replace($sameOriginRequest, ['REQUEST_METHOD' => 'GET'])),
    405,
    'Non-POST methods are rejected'
);
expectProfileError(
    fn () => climaProfileValidateRequestMetadata(array_replace($sameOriginRequest, ['HTTP_ORIGIN' => 'https://attacker.test'])),
    403,
    'Cross-origin requests are rejected'
);
expectProfileError(
    fn () => climaProfileValidateRequestMetadata(array_replace($sameOriginRequest, ['CONTENT_TYPE' => 'text/plain'])),
    415,
    'Non-JSON content types are rejected'
);
expectProfileError(
    fn () => climaProfileValidateRequestMetadata(array_replace(
        $sameOriginRequest,
        ['CONTENT_LENGTH' => (string) (CLIMA_PROFILE_UPDATE_MAX_BYTES + 1)]
    )),
    413,
    'Oversized requests are rejected'
);
expectProfileError(
    fn () => climaProfileValidateRequestMetadata(array_replace($sameOriginRequest, ['HTTP_SEC_FETCH_SITE' => 'cross-site'])),
    403,
    'Cross-site fetch metadata is rejected'
);

$decoded = climaProfileDecodeRequestBody(json_encode(validProfileData(), JSON_THROW_ON_ERROR));
check(is_array($decoded) && $decoded['name'] === 'Avery Example', 'A JSON object is decoded');
check(
    climaProfileValidateUpdateData($decoded)['preferences']['notifications']['severe'] === true,
    'Nested notification and privacy JSON objects validate using the real request decoder'
);
expectProfileError(fn () => climaProfileDecodeRequestBody('{broken'), 400, 'Malformed JSON is rejected');
expectProfileError(fn () => climaProfileDecodeRequestBody('[]'), 400, 'Top-level JSON arrays are rejected');
expectProfileError(
    fn () => climaProfileDecodeRequestBody(str_repeat('x', CLIMA_PROFILE_UPDATE_MAX_BYTES + 1)),
    413,
    'Oversized body content is rejected even without a trusted length header'
);

$values = climaProfileValidateUpdateData($decoded);
check($values['location'] === '', 'An existing blank location can be submitted unchanged');
check($values['activity'] === '', 'An unselected main daily activity is accepted as an empty value');
check($values['email'] === 'avery@example.test', 'Email is normalized to lowercase');
check(
    climaProfileValidateUpdateData(array_diff_key(validProfileData(), array_flip(['units', 'theme', 'notifications', 'privacy'])))['preferences'] === [],
    'Personal information can be validated without unrelated preference fields'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['notifications' => ['rain' => 'false']])),
    422,
    'An intentionally submitted notification preference must remain a boolean'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['notifications' => []])),
    422,
    'Notification preferences must be an object rather than a JSON-style list'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['privacy' => ['activityHistory' => 'yes']])),
    422,
    'An intentionally submitted privacy preference must remain a boolean'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['privacy' => []])),
    422,
    'Privacy preferences must be an object rather than a JSON-style list'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['theme' => ['dark']])),
    422,
    'An intentionally submitted scalar preference cannot be an array'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['name' => ['Avery']])),
    422,
    'Array names are rejected rather than cast'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['email' => 123])),
    422,
    'Non-string emails are rejected'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['name' => str_repeat('N', 121)])),
    422,
    'Names over the database column limit are rejected'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['name' => ''])),
    422,
    'A missing full name is rejected'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['email' => ''])),
    422,
    'A missing email is rejected'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['email' => str_repeat('a', 184) . '@x.test'])),
    422,
    'Emails over the database column limit are rejected'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['location' => str_repeat('L', 121)])),
    422,
    'Locations over the database column limit are rejected'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['activity' => 'Hacking'])),
    422,
    'Unsupported activities are rejected'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['activity' => ['Walking']])),
    422,
    'Array activities are rejected rather than cast'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['bio' => str_repeat('b', 65536)])),
    422,
    'Bio data over the MySQL TEXT byte limit is rejected'
);
expectProfileError(
    fn () => climaProfileValidateUpdateData(validProfileData(['personalTags' => ['Unknown']])),
    422,
    'Personal tags retain the existing allowlist'
);

climaProfileValidateLocationChange('', '');
climaProfileValidateLocationChange('Klaipėda, Lithuania', 'Klaipėda, Lithuania');
climaProfileValidateLocationChange('Vilnius, Lithuania', '');
expectProfileError(
    fn () => climaProfileValidateLocationChange('Vilnius, ', ''),
    422,
    'A changed location requires both city and country'
);
expectProfileError(
    fn () => climaProfileValidateLocationChange('', 'Vilnius, Lithuania'),
    422,
    'A non-empty saved location cannot be cleared through an incomplete pair'
);

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, full_name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE user_profiles (id INTEGER PRIMARY KEY, user_id INTEGER UNIQUE, default_location TEXT NOT NULL, main_activity TEXT NOT NULL, bio TEXT, personal_tags TEXT)');
$pdo->exec('CREATE TABLE user_preferences (
    id INTEGER PRIMARY KEY, user_id INTEGER UNIQUE, unit_system TEXT, theme TEXT,
    notify_email INTEGER, notify_push INTEGER, notify_weather_alerts INTEGER, weather_alert_types TEXT,
    notify_severe INTEGER, notify_rain INTEGER, notify_air_quality INTEGER, notify_daily_summary INTEGER,
    notify_activity_reminders INTEGER, notify_clothing_recommendations INTEGER, notify_general_updates INTEGER,
    quiet_hours_from TEXT, quiet_hours_to TEXT, privacy_location TEXT, profile_personalization INTEGER,
    activity_history INTEGER, activities TEXT, weather_focus TEXT, weather_sensitivities TEXT,
    clothing_style TEXT, assistant_tone TEXT, updated_at TEXT
)');

$pdo->exec("INSERT INTO users (id, full_name, email, created_at) VALUES (1, 'Avery Example', 'avery@example.test', '2026-01-01')");
$pdo->exec("INSERT INTO users (id, full_name, email, created_at) VALUES (2, 'Other Example', 'other@example.test', '2026-01-01')");
$pdo->exec("INSERT INTO user_profiles (user_id, default_location, main_activity, bio, personal_tags) VALUES (1, '', 'Walking', '', '[]')");
$pdo->exec("INSERT INTO user_profiles (user_id, default_location, main_activity, bio, personal_tags) VALUES (2, '', '', '', '[]')");
$pdo->exec("INSERT INTO user_preferences (user_id, unit_system, theme, notify_email, notify_push, notify_weather_alerts,
    weather_alert_types, notify_severe, notify_rain, notify_air_quality, notify_daily_summary,
    notify_activity_reminders, notify_clothing_recommendations, notify_general_updates,
    quiet_hours_from, quiet_hours_to, privacy_location, profile_personalization, activity_history,
    activities, weather_focus, weather_sensitivities, clothing_style, assistant_tone)
    VALUES (1, 'Metric', 'light', 1, 0, 1, NULL, 1, 1, 0, 0, 1, 1, 0,
    '22:00:00', '07:00:00', 'While using the app', 1, 1, '[\"Student\"]', '[\"Sensitive to Cold\"]', '[\"Sensitive to Cold\"]', '[\"Warm Clothing\"]', '[\"Friendly Tone\"]')");
$pdo->exec("INSERT INTO user_preferences (user_id, unit_system, theme, notify_severe, notify_rain,
    notify_air_quality, notify_daily_summary, privacy_location, profile_personalization, activity_history,
    activities, weather_focus, weather_sensitivities, clothing_style, assistant_tone)
    VALUES (2, 'Metric', 'light', NULL, NULL, NULL, NULL, NULL, NULL, NULL, '[\"Traveler\"]', NULL, NULL, NULL, NULL)");

// The session helper normalizes older or incomplete preference rows for the browser.
$incompleteSessionUser = fetchUserPayload($pdo, 2);
check(
    is_array($incompleteSessionUser['notifications'] ?? null) && is_array($incompleteSessionUser['privacy'] ?? null),
    'The authenticated session payload retains its established preference object structure'
);
check(
    $incompleteSessionUser['activity'] === '' &&
        $incompleteSessionUser['preferences']['activities'] === ['Traveler'] &&
        $incompleteSessionUser['personalTags'] === [],
    'Traveler lifestyle, an unselected main activity, and empty tags remain separate in the authenticated payload'
);
$sessionRequestAsJson = climaProfileDecodeRequestBody(
    json_encode($incompleteSessionUser, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
);
check(
    climaProfileValidateUpdateData($sessionRequestAsJson)['preferences']['theme'] === 'light',
    'A complete session payload round-trips through JSON and validates'
);
$requestFromSession = array_intersect_key(
    $incompleteSessionUser,
    array_flip(['name', 'email', 'location', 'activity', 'bio', 'personalTags', 'units', 'theme'])
);
$requestFromSession['bio'] = 'Updated without unrelated preferences.';
$requestFromSession = climaProfileDecodeRequestBody(
    json_encode($requestFromSession, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
);
$originalIncompletePreferences = $pdo->query(
    'SELECT unit_system, theme, notify_severe, notify_rain, notify_air_quality, notify_daily_summary,
            privacy_location, profile_personalization, activity_history, activities, weather_focus,
            weather_sensitivities, clothing_style, assistant_tone
     FROM user_preferences WHERE user_id = 2'
)->fetch();
$savedIncompleteProfile = climaProfilePersistUpdate(
    $pdo,
    2,
    climaProfileValidateUpdateData($requestFromSession)
);
$preferencesAfterPersonalSave = $pdo->query(
    'SELECT unit_system, theme, notify_severe, notify_rain, notify_air_quality, notify_daily_summary,
            privacy_location, profile_personalization, activity_history, activities, weather_focus,
            weather_sensitivities, clothing_style, assistant_tone
     FROM user_preferences WHERE user_id = 2'
)->fetch();
check($savedIncompleteProfile['bio'] === 'Updated without unrelated preferences.', 'A non-empty bio saves from a session-shaped payload with omitted preference groups');
check(
    $savedIncompleteProfile['activity'] === '' &&
        $savedIncompleteProfile['preferences']['activities'] === ['Traveler'] &&
        $savedIncompleteProfile['personalTags'] === [],
    'Saving a bio preserves the unselected activity, Traveler lifestyle, and empty personal tags independently'
);
check(
    $preferencesAfterPersonalSave === $originalIncompletePreferences,
    'Incomplete, assistant, weather, and notification preferences remain unchanged when omitted'
);

$existingSavedUser = fetchUserPayload($pdo, 1);
$bioAndTagUpdate = array_intersect_key(
    $existingSavedUser,
    array_flip(['name', 'email', 'location', 'activity', 'bio', 'personalTags', 'units', 'theme'])
);
$bioAndTagUpdate['bio'] = 'Biography and tags changed, while the saved activity remains explicit.';
$bioAndTagUpdate['personalTags'] = ['Photography'];
$savedWithExistingActivity = climaProfilePersistUpdate(
    $pdo,
    1,
    climaProfileValidateUpdateData($bioAndTagUpdate)
);
check(
    $savedWithExistingActivity['activity'] === 'Walking' &&
        $savedWithExistingActivity['personalTags'] === ['Photography'] &&
        $savedWithExistingActivity['preferences']['activities'] === ['Student'],
    'Updating biography and personal tags preserves an existing explicit activity and separate lifestyle'
);

$savedUser = climaProfilePersistUpdate($pdo, 1, $values);
check($savedUser['name'] === 'Avery Example', 'The authenticated profile payload is returned after saving');
check($savedUser['location'] === '', 'A blank saved location remains blank after an unrelated edit');
check($savedUser['bio'] === 'Enjoys walking.', 'A non-empty bio persists and returns in the updated profile payload');
check($savedUser['personalTags'] === ['Student'], 'Personal tags persist in the isolated database');
check($savedUser['activity'] === '', 'An explicitly submitted empty activity persists when no activity is selected');
check(
    $savedUser['preferences']['activities'] === ['Student'],
    'Saving personal information does not overwrite the separate lifestyle categories'
);

$walkingValues = climaProfileValidateUpdateData(validProfileData(['activity' => 'Walking']));
$walkingUser = climaProfilePersistUpdate($pdo, 1, $walkingValues);
check($walkingUser['activity'] === 'Walking', 'Walking remains valid when explicitly selected');
$clearedValues = climaProfileValidateUpdateData(validProfileData(['activity' => '']));
$clearedUser = climaProfilePersistUpdate($pdo, 1, $clearedValues);
check($clearedUser['activity'] === '', 'A previously selected main activity can be cleared');

$sessionUser = fetchUserPayload($pdo, 1);
$sessionPersonalRequest = array_intersect_key(
    $sessionUser,
    array_flip(['name', 'email', 'location', 'activity', 'bio', 'personalTags', 'units', 'theme'])
);
$sessionPersonalRequest['bio'] = 'Updated from the session payload.';
$sessionValues = climaProfileValidateUpdateData($sessionPersonalRequest);
check(
    $sessionValues['preferences'] === ['units' => 'Metric', 'theme' => 'light'],
    'Session-shaped requests preserve only preference fields that were actually included'
);

$beforePartialNotification = $pdo->query(
    'SELECT notify_severe, notify_rain, privacy_location, profile_personalization, activity_history,
            weather_sensitivities, clothing_style, assistant_tone
     FROM user_preferences WHERE user_id = 1'
)->fetch();
$partialPreferenceRequest = array_replace($sessionPersonalRequest, [
    'bio' => 'Bio saved with one intentional preference change.',
    'notifications' => ['rain' => false],
]);
$partialPreferenceUser = climaProfilePersistUpdate(
    $pdo,
    1,
    climaProfileValidateUpdateData($partialPreferenceRequest)
);
$afterPartialNotification = $pdo->query(
    'SELECT notify_severe, notify_rain, privacy_location, profile_personalization, activity_history,
            weather_sensitivities, clothing_style, assistant_tone
     FROM user_preferences WHERE user_id = 1'
)->fetch();
check($partialPreferenceUser['bio'] === 'Bio saved with one intentional preference change.', 'Personal information saves alongside a valid partial preference update');
check(
    $afterPartialNotification['notify_rain'] === 0 &&
        $afterPartialNotification['notify_severe'] === $beforePartialNotification['notify_severe'] &&
        $afterPartialNotification['privacy_location'] === $beforePartialNotification['privacy_location'] &&
        $afterPartialNotification['profile_personalization'] === $beforePartialNotification['profile_personalization'] &&
        $afterPartialNotification['activity_history'] === $beforePartialNotification['activity_history'] &&
        $afterPartialNotification['weather_sensitivities'] === $beforePartialNotification['weather_sensitivities'] &&
        $afterPartialNotification['clothing_style'] === $beforePartialNotification['clothing_style'] &&
        $afterPartialNotification['assistant_tone'] === $beforePartialNotification['assistant_tone'],
    'Only the intentionally supplied preference changes; all other saved preferences are preserved'
);

$locationPayload = array_replace(validProfileData(), [
    'name' => 'Avery Updated',
    'location' => 'Vilnius, Lithuania',
]);
$locationValues = climaProfileValidateUpdateData(
    climaProfileDecodeRequestBody(json_encode($locationPayload, JSON_THROW_ON_ERROR))
);
$savedUser = climaProfilePersistUpdate($pdo, 1, $locationValues);
check($savedUser['location'] === 'Vilnius, Lithuania', 'A valid city-country pair is saved');

$duplicateValues = climaProfileValidateUpdateData(validProfileData([
    'email' => 'other@example.test',
    'location' => 'Vilnius, Lithuania',
]));
expectProfileError(
    fn () => climaProfilePersistUpdate($pdo, 1, $duplicateValues),
    409,
    'Duplicate email remains a conflict'
);

$beforeFailure = $pdo->query('SELECT full_name FROM users WHERE id = 1')->fetchColumn();
$pdo->exec("CREATE TRIGGER fail_profile_write BEFORE UPDATE ON user_profiles BEGIN SELECT RAISE(ABORT, 'test failure'); END");
try {
    climaProfilePersistUpdate($pdo, 1, climaProfileValidateUpdateData(validProfileData([
        'name' => 'Changed Name',
        'location' => 'Vilnius, Lithuania',
    ])));
    throw new RuntimeException('The isolated database failure should have aborted the save.');
} catch (PDOException) {
    check($pdo->query('SELECT full_name FROM users WHERE id = 1')->fetchColumn() === $beforeFailure, 'Database failure rolls back earlier table updates');
}

$endpoint = file_get_contents(__DIR__ . '/../backend/profile/update.php');
check(is_string($endpoint) && str_contains($endpoint, 'requireLoggedInUserId()'), 'The endpoint requires the authenticated session user');
check(str_contains($endpoint, 'Could not update your profile. Please try again.'), 'Unexpected failures use a safe generic message');
check(!str_contains($endpoint, "jsonResponse(['error' => \$error->getMessage()], 500)"), 'Raw exception text is not returned by the endpoint');

$unauthenticatedResponse = json_decode(probeEndpoint([
    'REQUEST_METHOD' => 'POST',
    'HTTP_HOST' => 'localhost',
    'HTTP_ORIGIN' => 'http://localhost',
    'CONTENT_TYPE' => 'application/json',
    'CONTENT_LENGTH' => '2',
    'HTTP_SEC_FETCH_SITE' => 'same-origin',
]), true);
check(($unauthenticatedResponse['error'] ?? '') === 'You must be logged in.', 'An unauthenticated endpoint request is rejected without reaching MySQL');

$methodResponse = json_decode(probeEndpoint([
    'REQUEST_METHOD' => 'GET',
    'HTTP_HOST' => 'localhost',
    'HTTP_ORIGIN' => 'http://localhost',
    'CONTENT_TYPE' => 'application/json',
]), true);
check(($methodResponse['error'] ?? '') === 'Only POST requests are allowed.', 'The live endpoint rejects unsupported methods');

$originResponse = json_decode(probeEndpoint([
    'REQUEST_METHOD' => 'POST',
    'HTTP_HOST' => 'localhost',
    'HTTP_ORIGIN' => 'http://attacker.test',
    'CONTENT_TYPE' => 'application/json',
]), true);
check(($originResponse['error'] ?? '') === 'The request origin could not be verified.', 'The live endpoint rejects a foreign origin');

echo "Profile update validation and SQLite fixture tests passed.\n";
