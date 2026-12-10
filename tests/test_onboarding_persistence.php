<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/onboarding_location.php';

function onboardingCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function expectOnboardingError(callable $callback, int $status, string $message): void
{
    try {
        $callback();
    } catch (ClimaOnboardingLocationException $error) {
        onboardingCheck($error->httpStatus === $status, $message . ' (wrong HTTP status)');
        return;
    }
    throw new RuntimeException($message . ' (no error was raised)');
}

$location = climaValidateOnboardingLocation(['city' => ' Toronto ', 'country' => ' Canada ']);
onboardingCheck($location === 'Toronto, Canada', 'The confirmed city and country are normalized once.');
expectOnboardingError(
    fn () => climaValidateOnboardingLocation(['city' => '', 'country' => 'Canada']),
    422,
    'An empty city is rejected'
);
expectOnboardingError(
    fn () => climaValidateOnboardingLocation(['city' => 'Toronto', 'country' => ['Canada']]),
    422,
    'A non-string country is rejected'
);
expectOnboardingError(
    fn () => climaValidateOnboardingLocation(['city' => 'Toronto', 'country' => 'Canada', 'user_id' => 1]),
    422,
    'The request cannot select a user ID'
);

$pdo = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('CREATE TABLE user_profiles (user_id INTEGER PRIMARY KEY, default_location TEXT NOT NULL)');
$pdo->exec("INSERT INTO user_profiles (user_id, default_location) VALUES (10, 'Berlin, Germany'), (20, 'Riga, Latvia')");

climaPersistOnboardingLocation($pdo, 20, $location);
$userA = $pdo->query('SELECT default_location FROM user_profiles WHERE user_id = 10')->fetchColumn();
$userB = $pdo->query('SELECT default_location FROM user_profiles WHERE user_id = 20')->fetchColumn();
onboardingCheck($userA === 'Berlin, Germany', 'Saving User B location leaves User A unchanged.');
onboardingCheck($userB === 'Toronto, Canada', 'The authenticated User B profile receives the confirmed location.');

climaPersistOnboardingLocation($pdo, 20, $location);
onboardingCheck(
    $pdo->query('SELECT default_location FROM user_profiles WHERE user_id = 20')->fetchColumn() === 'Toronto, Canada',
    'Resaving an unchanged location remains a successful scoped operation.'
);

echo "Onboarding location persistence tests passed.\n";
