<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/location_display.php';

$passed = 0;
$failed = 0;

function locationDisplayTest(bool $condition, string $description): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$description}\n";
    } else {
        $failed++;
        echo "[FAIL] {$description}\n";
    }
}

$lowercaseCity = climaCanonicalizeWeatherLocation('paris', 'paris', 'Paris');
locationDisplayTest(
    $lowercaseCity === ['city' => 'Paris', 'display' => 'Paris'],
    'Cached canonical city casing is used without inventing a country'
);

$existingCountry = climaCanonicalizeWeatherLocation('paris', 'paris, France', 'Paris');
locationDisplayTest(
    $existingCountry === ['city' => 'Paris', 'display' => 'Paris, France'],
    'An existing country suffix is preserved when it belongs to the resolved city label'
);

$gpsDisplay = climaCanonicalizeWeatherLocation('Current location', 'Current location', 'Vilnius');
locationDisplayTest(
    $gpsDisplay === ['city' => 'Vilnius', 'display' => 'Vilnius'],
    'GPS conversational metadata uses the canonical city from its weather response'
);

$invalidCanonical = climaCanonicalizeWeatherLocation('paris', 'paris', '../private');
locationDisplayTest(
    $invalidCanonical === ['city' => 'paris', 'display' => 'paris'],
    'Invalid canonical names leave the original request label unchanged'
);

echo "\n{$passed} passed; {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
