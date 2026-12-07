<?php

declare(strict_types=1);

const CLIMA_PROFILE_UPDATE_MAX_BYTES = 32768;

final class ClimaProfileUpdateException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}

/** Keep request checks small and consistent with the same-origin JSON endpoint pattern. */
function climaProfileValidateRequestMetadata(array $server): void
{
    if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
        throw new ClimaProfileUpdateException('Only POST requests are allowed.', 405);
    }

    if (!climaProfileHasValidRequestOrigin($server)) {
        throw new ClimaProfileUpdateException('The request origin could not be verified.', 403);
    }

    $contentType = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        throw new ClimaProfileUpdateException('Send profile updates as JSON.', 415);
    }

    $contentLength = $server['CONTENT_LENGTH'] ?? null;
    if ($contentLength !== null) {
        if (!is_scalar($contentLength) || !ctype_digit((string) $contentLength)) {
            throw new ClimaProfileUpdateException('The request size is invalid.', 400);
        }
        if ((int) $contentLength > CLIMA_PROFILE_UPDATE_MAX_BYTES) {
            throw new ClimaProfileUpdateException('The request body is too large.', 413);
        }
    }
}

function climaProfileHasValidRequestOrigin(array $server): bool
{
    $origin = $server['HTTP_ORIGIN'] ?? null;
    $host = $server['HTTP_HOST'] ?? null;
    if (!is_string($origin) || !is_string($host) || $origin === '' || $host === '') {
        return false;
    }

    $isHttps = isset($server['HTTPS']) && $server['HTTPS'] !== '' && $server['HTTPS'] !== 'off';
    $scheme = $isHttps ? 'https' : 'http';
    $originParts = parse_url($origin);
    $requestParts = parse_url($scheme . '://' . $host);
    if (!is_array($originParts) || !is_array($requestParts)) {
        return false;
    }

    if (
        isset($originParts['user']) || isset($originParts['pass']) ||
        isset($originParts['path']) || isset($originParts['query']) || isset($originParts['fragment']) ||
        strtolower((string) ($originParts['scheme'] ?? '')) !== $scheme
    ) {
        return false;
    }

    $originHost = strtolower((string) ($originParts['host'] ?? ''));
    $requestHost = strtolower((string) ($requestParts['host'] ?? ''));
    $defaultPort = $isHttps ? 443 : 80;
    $originPort = (int) ($originParts['port'] ?? $defaultPort);
    $requestPort = (int) ($requestParts['port'] ?? $defaultPort);
    if ($originHost === '' || $originHost !== $requestHost || $originPort !== $requestPort) {
        return false;
    }

    return !array_key_exists('HTTP_SEC_FETCH_SITE', $server)
        || $server['HTTP_SEC_FETCH_SITE'] === 'same-origin';
}

function climaProfileDecodeRequestBody(string $raw): array
{
    if (strlen($raw) > CLIMA_PROFILE_UPDATE_MAX_BYTES) {
        throw new ClimaProfileUpdateException('The request body is too large.', 413);
    }

    try {
        $decoded = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ClimaProfileUpdateException('The request body must contain valid JSON.', 400);
    }

    if (!$decoded instanceof stdClass) {
        throw new ClimaProfileUpdateException('The request body must be a JSON object.', 400);
    }

    return get_object_vars($decoded);
}

function climaProfileReadRequestBody(): array
{
    $stream = fopen('php://input', 'rb');
    if ($stream === false) {
        throw new ClimaProfileUpdateException('The request body could not be read.', 400);
    }

    $raw = stream_get_contents($stream, CLIMA_PROFILE_UPDATE_MAX_BYTES + 1);
    fclose($stream);
    if (!is_string($raw)) {
        throw new ClimaProfileUpdateException('The request body could not be read.', 400);
    }

    return climaProfileDecodeRequestBody($raw);
}

function climaProfileRequiredString(array $data, string $key, string $label, int $maxLength): string
{
    if (!array_key_exists($key, $data) || !is_string($data[$key])) {
        throw new ClimaProfileUpdateException($label . ' must be provided as text.');
    }

    $value = trim($data[$key]);
    if (mb_strlen($value, 'UTF-8') > $maxLength) {
        throw new ClimaProfileUpdateException($label . ' is too long.');
    }

    return $value;
}

/** Treat an omitted preference as unchanged while still validating supplied values. */
function climaProfileOptionalString(array $data, string $key, string $label, int $maxLength): ?string
{
    if (!array_key_exists($key, $data)) {
        return null;
    }

    return climaProfileRequiredString($data, $key, $label, $maxLength);
}

/** Validate personal details and only the preference fields that the caller supplied. */
function climaProfileValidateUpdateData(array $data): array
{
    $name = climaProfileRequiredString($data, 'name', 'Full name', 120);
    if (mb_strlen($name, 'UTF-8') < 2) {
        throw new ClimaProfileUpdateException('Please enter your full name.');
    }

    $email = strtolower(climaProfileRequiredString($data, 'email', 'Email address', 190));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new ClimaProfileUpdateException('Please enter a valid email address.');
    }

    $location = climaProfileRequiredString($data, 'location', 'Default location', 120);
    $activity = climaProfileRequiredString($data, 'activity', 'Main activity', 80);
    $allowedActivities = ['Walking', 'Studying', 'Work', 'Outdoor Activities', 'Sport', 'Travel'];
    if (!in_array($activity, $allowedActivities, true)) {
        throw new ClimaProfileUpdateException('Choose a supported main activity.');
    }

    if (!array_key_exists('bio', $data) || !is_string($data['bio'])) {
        throw new ClimaProfileUpdateException('Short bio must be provided as text.');
    }
    $bio = trim($data['bio']);
    if (strlen($bio) > 65535) {
        throw new ClimaProfileUpdateException('Short bio is too long.');
    }

    $allowedPersonalTags = ['Student', 'Morning Person', 'Outdoor Activities', 'Walking', 'Photography'];
    $personalTags = $data['personalTags'] ?? null;
    if (!is_array($personalTags) || !array_is_list($personalTags)) {
        throw new ClimaProfileUpdateException('Personal tags must be a list.');
    }
    foreach ($personalTags as $tag) {
        if (!is_string($tag) || !in_array($tag, $allowedPersonalTags, true)) {
            throw new ClimaProfileUpdateException('One or more personal tags are not supported.');
        }
    }

    $preferenceValues = [];
    foreach (['units' => 'Measurement units', 'theme' => 'Theme'] as $key => $label) {
        $value = climaProfileOptionalString($data, $key, $label, 20);
        if ($value !== null) {
            $preferenceValues[$key] = $value;
        }
    }

    $notificationValues = [];
    if (array_key_exists('notifications', $data)) {
        $submittedNotifications = $data['notifications'];
        // JSON objects are decoded as stdClass; convert this nested group before validation.
        $notificationsAreObject = $submittedNotifications instanceof stdClass;
        if ($notificationsAreObject) {
            $submittedNotifications = get_object_vars($submittedNotifications);
        }
        if (
            !is_array($submittedNotifications) ||
            (!$notificationsAreObject && array_is_list($submittedNotifications))
        ) {
            throw new ClimaProfileUpdateException('Notification preferences are invalid.');
        }

        foreach (['severe', 'rain', 'airQuality', 'dailySummary'] as $key) {
            if (!array_key_exists($key, $submittedNotifications)) {
                continue;
            }
            if (!is_bool($submittedNotifications[$key])) {
                throw new ClimaProfileUpdateException('Notification preferences are invalid.');
            }
            $notificationValues[$key] = $submittedNotifications[$key];
        }
    }
    if ($notificationValues) {
        $preferenceValues['notifications'] = $notificationValues;
    }

    $privacyValues = [];
    if (array_key_exists('privacy', $data)) {
        $submittedPrivacy = $data['privacy'];
        $privacyIsObject = $submittedPrivacy instanceof stdClass;
        if ($privacyIsObject) {
            $submittedPrivacy = get_object_vars($submittedPrivacy);
        }
        if (!is_array($submittedPrivacy) || (!$privacyIsObject && array_is_list($submittedPrivacy))) {
            throw new ClimaProfileUpdateException('Privacy preferences are invalid.');
        }

        $privacyLocation = climaProfileOptionalString(
            $submittedPrivacy,
            'location',
            'Location privacy setting',
            80
        );
        if ($privacyLocation !== null) {
            $privacyValues['location'] = $privacyLocation;
        }

        foreach (['profilePersonalization', 'activityHistory'] as $key) {
            if (!array_key_exists($key, $submittedPrivacy)) {
                continue;
            }
            if (!is_bool($submittedPrivacy[$key])) {
                throw new ClimaProfileUpdateException('Privacy preferences are invalid.');
            }
            $privacyValues[$key] = $submittedPrivacy[$key];
        }
    }
    if ($privacyValues) {
        $preferenceValues['privacy'] = $privacyValues;
    }

    return [
        'name' => $name,
        'email' => $email,
        'location' => $location,
        'activity' => $activity,
        'bio' => $bio,
        'personalTags' => $personalTags,
        'preferences' => $preferenceValues,
    ];
}

/** Empty saved locations remain empty; a changed non-empty location needs both parts. */
function climaProfileValidateLocationChange(string $location, string $savedLocation): void
{
    if ($location === trim($savedLocation)) {
        return;
    }

    if ($location === '') {
        throw new ClimaProfileUpdateException('Enter both a city and country to change your default location.');
    }

    $separator = strpos($location, ',');
    if ($separator === false) {
        throw new ClimaProfileUpdateException('Enter both a city and country to change your default location.');
    }

    $city = trim(substr($location, 0, $separator));
    $country = trim(substr($location, $separator + 1));
    if ($city === '' || $country === '') {
        throw new ClimaProfileUpdateException('Enter both a city and country to change your default location.');
    }
}

/** Save validated fields atomically and return the authenticated user's refreshed payload. */
function climaProfilePersistUpdate(PDO $pdo, int $userId, array $values): array
{
    $pdo->beginTransaction();

    try {
        $userCheck = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
        $userCheck->execute([$userId]);
        if (!$userCheck->fetch()) {
            throw new RuntimeException('The authenticated account no longer exists.');
        }

        $profileCheck = $pdo->prepare('SELECT default_location FROM user_profiles WHERE user_id = ? LIMIT 1');
        $profileCheck->execute([$userId]);
        $profile = $profileCheck->fetch();
        if (!$profile) {
            throw new RuntimeException('The account profile row is missing.');
        }
        climaProfileValidateLocationChange($values['location'], (string) ($profile['default_location'] ?? ''));

        $duplicateEmail = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
        $duplicateEmail->execute([$values['email'], $userId]);
        if ($duplicateEmail->fetch()) {
            throw new ClimaProfileUpdateException('This email is already used by another account.', 409);
        }

        $personalTagsJson = json_encode($values['personalTags'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $updateUser = $pdo->prepare(
            'UPDATE users SET full_name = ?, email = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
        );
        $updateUser->execute([$values['name'], $values['email'], $userId]);

        $updateProfile = $pdo->prepare(
            'UPDATE user_profiles
             SET default_location = ?, main_activity = ?, bio = ?, personal_tags = ?
             WHERE user_id = ?'
        );
        $updateProfile->execute([
            $values['location'], $values['activity'], $values['bio'], $personalTagsJson, $userId,
        ]);

        $preferenceColumns = [
            'units' => 'unit_system',
            'theme' => 'theme',
            'notifications' => [
                'severe' => 'notify_severe',
                'rain' => 'notify_rain',
                'airQuality' => 'notify_air_quality',
                'dailySummary' => 'notify_daily_summary',
            ],
            'privacy' => [
                'location' => 'privacy_location',
                'profilePersonalization' => 'profile_personalization',
                'activityHistory' => 'activity_history',
            ],
        ];
        $assignments = [];
        $parameters = [];
        foreach (['units', 'theme'] as $key) {
            if (array_key_exists($key, $values['preferences'])) {
                $assignments[] = $preferenceColumns[$key] . ' = ?';
                $parameters[] = $values['preferences'][$key];
            }
        }
        foreach (['notifications', 'privacy'] as $group) {
            foreach ($preferenceColumns[$group] as $key => $column) {
                if (!array_key_exists($key, $values['preferences'][$group] ?? [])) {
                    continue;
                }

                $assignments[] = $column . ' = ?';
                $value = $values['preferences'][$group][$key];
                $parameters[] = is_bool($value) ? (int) $value : $value;
            }
        }

        // An omitted preference is not written, so existing saved settings remain unchanged.
        if ($assignments) {
            $preferencesCheck = $pdo->prepare('SELECT user_id FROM user_preferences WHERE user_id = ? LIMIT 1');
            $preferencesCheck->execute([$userId]);
            if (!$preferencesCheck->fetch()) {
                throw new RuntimeException('The account preferences row is missing.');
            }

            $assignments[] = 'updated_at = CURRENT_TIMESTAMP';
            $parameters[] = $userId;
            $updatePreferences = $pdo->prepare(
                'UPDATE user_preferences SET ' . implode(', ', $assignments) . ' WHERE user_id = ?'
            );
            $updatePreferences->execute($parameters);
        }

        $updatedUser = fetchUserPayload($pdo, $userId);
        if (!$updatedUser) {
            throw new RuntimeException('The updated account could not be loaded.');
        }

        $pdo->commit();
        return $updatedUser;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}
