<?php

declare(strict_types=1);

final class ClimaOnboardingLocationException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}

/** Validate the two user-confirmed location fields before building a saved value. */
function climaValidateOnboardingLocation(array $data): string
{
    $expectedKeys = ['city', 'country'];
    $receivedKeys = array_keys($data);
    if (array_diff($receivedKeys, $expectedKeys) || array_diff($expectedKeys, $receivedKeys)) {
        throw new ClimaOnboardingLocationException('Send only a city and country.');
    }
    if (!is_string($data['city']) || !is_string($data['country'])) {
        throw new ClimaOnboardingLocationException('City and country must be text values.');
    }

    $city = trim($data['city']);
    $country = trim($data['country']);
    $cityPattern = "/^[\\p{L}\\p{M}\\p{N} .'’()\\-]+$/u";
    $countryPattern = "/^[\\p{L}\\p{M}\\p{N} .,\\'’()\\-]+$/u";

    if (
        $city === '' || $country === '' ||
        mb_strlen($city) > 80 || mb_strlen($country) > 80 ||
        preg_match($cityPattern, $city) !== 1 ||
        preg_match($countryPattern, $country) !== 1
    ) {
        throw new ClimaOnboardingLocationException('Enter a valid city and country.');
    }

    $location = $city . ', ' . $country;
    if (mb_strlen($location) > 120) {
        throw new ClimaOnboardingLocationException('The selected location is too long.');
    }

    return $location;
}

/** Save only the authenticated account's confirmed primary location. */
function climaPersistOnboardingLocation(PDO $pdo, int $userId, string $location): void
{
    $statement = $pdo->prepare(
        'UPDATE user_profiles SET default_location = ? WHERE user_id = ?'
    );
    $statement->execute([$location, $userId]);

    // A zero row count can mean the value was already unchanged, so verify the scoped row.
    if ($statement->rowCount() === 0) {
        $profileCheck = $pdo->prepare(
            'SELECT user_id FROM user_profiles WHERE user_id = ? LIMIT 1'
        );
        $profileCheck->execute([$userId]);
        if (!$profileCheck->fetchColumn()) {
            throw new ClimaOnboardingLocationException('Your profile could not be found.', 404);
        }
    }
}
