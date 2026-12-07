<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/recommendation_weather.php';

$passed = 0;
$failed = 0;

function recommendationPayloadTest(bool $condition, string $name): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}\n";
    }
}

function recommendationPayloadRejects(array $payload, string $name): void
{
    try {
        climaValidateRecommendationWeatherPayload($payload);
        recommendationPayloadTest(false, $name);
    } catch (ClimaRecommendationWeatherValidationException) {
        recommendationPayloadTest(true, $name);
    }
}

$valid = climaValidateRecommendationWeatherPayload([
    'city' => 'Klaipėda',
    'temperature' => -5,
    'feelsLike' => null,
    'humidity' => 0,
    'windSpeed' => 0.0,
    'condition' => 'Clear',
    'localDate' => '2026-12-04',
    'hourly' => [['precipitationProbability' => 100]],
    'dailyForecast' => [[
        'date' => '2026-12-04',
        'condition' => 'Clouds',
        'description' => 'scattered clouds',
        'precipitationProbability' => 0,
        'rainAmount' => 0.0,
        'highTemp' => 14,
    ]],
]);
recommendationPayloadTest(
    $valid['temperature'] === -5 && $valid['humidity'] === 0 && $valid['windSpeed'] === 0.0,
    'Valid negative temperature and zero measurements are preserved'
);
recommendationPayloadTest(
    array_key_exists('feelsLike', $valid) && $valid['feelsLike'] === null,
    'An explicit null optional measurement remains unavailable'
);
recommendationPayloadTest(
    $valid['dailyForecast'][0]['precipitationProbability'] === 0 && $valid['dailyForecast'][0]['rainAmount'] === 0.0,
    'Forecast probability and rainfall use the API percentage and millimetre values without changing zero'
);
recommendationPayloadTest(
    $valid['localDate'] === '2026-12-04' && $valid['dailyForecast'][0]['date'] === '2026-12-04',
    'The validated payload preserves local calendar dates for exact forecast selection'
);
recommendationPayloadTest(
    !array_key_exists('city', $valid) && !array_key_exists('hourly', $valid) && !array_key_exists('highTemp', $valid['dailyForecast'][0]),
    'Only fields consumed by recommendation rules are passed to Python'
);

$missing = climaValidateRecommendationWeatherPayload([]);
recommendationPayloadTest($missing === [], 'Missing optional weather fields remain missing');
$nullForecast = climaValidateRecommendationWeatherPayload(['dailyForecast' => null]);
recommendationPayloadTest($nullForecast['dailyForecast'] === null, 'A null forecast remains unavailable rather than becoming an empty forecast');
$nulls = climaValidateRecommendationWeatherPayload([
    'temperature' => null,
    'humidity' => null,
    'windSpeed' => null,
    'condition' => 'Unknown',
]);
recommendationPayloadTest(
    $nulls['temperature'] === null && $nulls['humidity'] === null && $nulls['windSpeed'] === null && $nulls['condition'] === null,
    'Null measurements and unknown conditions are normalized as unavailable'
);

foreach ([
    [['temperature' => '7'], 'Numeric strings are rejected'],
    [['temperature' => true], 'Boolean measurements are rejected'],
    [['temperature' => INF], 'Infinite measurements are rejected'],
    [['temperature' => NAN], 'NaN measurements are rejected'],
    [['windSpeed' => -0.1], 'Negative wind speed is rejected'],
    [['humidity' => -1], 'Humidity below zero is rejected'],
    [['humidity' => 100.1], 'Humidity above 100 is rejected'],
    [['dailyForecast' => ['not-a-record']], 'Malformed daily forecast entries are rejected'],
    [['dailyForecast' => [['precipitationProbability' => 101]],], 'Forecast probability above 100 percent is rejected'],
    [['dailyForecast' => [['precipitationProbability' => -1]],], 'Negative forecast probability is rejected'],
    [['dailyForecast' => [['precipitationProbability' => '0']],], 'Numeric-string forecast probability is rejected'],
    [['dailyForecast' => [['rainAmount' => true]],], 'Boolean rainfall amount is rejected'],
    [['dailyForecast' => [['rainAmount' => -0.1]],], 'Negative rainfall amount is rejected'],
    [['dailyForecast' => ['condition' => 'Clouds']], 'A forecast object is rejected where a forecast list is required'],
    [['localDate' => '2026-02-30'], 'An impossible local calendar date is rejected'],
    [['dailyForecast' => [['date' => '2026-12-4']]], 'A non-canonical forecast date is rejected'],
    [['condition' => ['Rain']], 'Non-string conditions are rejected'],
    [[0 => ['temperature' => 4]], 'A list cannot be used in place of the weather object'],
] as [$payload, $name]) {
    recommendationPayloadRejects($payload, $name);
}

echo "\n{$passed} passed; {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
