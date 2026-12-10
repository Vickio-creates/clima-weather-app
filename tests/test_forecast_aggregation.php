<?php

/**
 * Automated Verification for PHP Forecast Aggregation
 * ====================================================
 * Verifies that climaAggregateDailyForecast():
 * 1. Correctly groups 3-hour intervals into local calendar dates using timezone offsets.
 * 2. Accurately calculates true daily maximum and minimum temperatures across intervals.
 * 3. Chooses representative daytime conditions closest to midday.
 * 4. Accurately identifies the peak precipitation probability ('pop').
 * 5. Accurately accumulates rain volume when provided by the API.
 * 6. Preserves null when precipitation data is omitted, rather than inventing zeros.
 * 7. Correctly handles partial-temperature records where only 'temp' is available in
 *    some intervals while 'temp_max'/'temp_min' are present in others.
 */

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/weather_forecast.php';

$totalTests = 0;
$passedTests = 0;

function assertCondition(string $description, bool $condition, string $detail = ''): void
{
    global $totalTests, $passedTests;
    $totalTests++;

    if ($condition) {
        $passedTests++;
        echo "  [PASS] {$description}\n";
    } else {
        echo "  [FAIL] {$description}: {$detail}\n";
    }
}

echo "Running PHP Forecast Aggregation Verification Tests...\n\n";

// Multi-day test fixture simulating OpenWeather 3-hour forecast records
$rawFixtureItems = [
    // Day 1: 2026-11-06 (UTC), with varied intervals
    [
        'dt' => 1793934000, // 2026-11-06 03:00:00 UTC
        'main' => ['temp' => 4.2, 'temp_min' => 3.8, 'temp_max' => 4.5],
        'weather' => [['main' => 'Clouds', 'description' => 'scattered clouds']],
        'pop' => 0.10,
    ],
    [
        'dt' => 1793955600, // 2026-11-06 09:00:00 UTC
        'main' => ['temp' => 7.8, 'temp_min' => 7.0, 'temp_max' => 8.2],
        'weather' => [['main' => 'Rain', 'description' => 'light rain']],
        'pop' => 0.65,
        'rain' => ['3h' => 1.4],
    ],
    [
        'dt' => 1793966400, // 2026-11-06 12:00:00 UTC (Midday candidate)
        'main' => ['temp' => 9.5, 'temp_min' => 9.0, 'temp_max' => 10.4],
        'weather' => [['main' => 'Rain', 'description' => 'moderate rain']],
        'pop' => 0.85,
        'rain' => ['3h' => 2.8],
    ],
    [
        'dt' => 1793988000, // 2026-11-06 18:00:00 UTC
        'main' => ['temp' => 5.1, 'temp_min' => 2.1, 'temp_max' => 5.5],
        'weather' => [['main' => 'Clouds', 'description' => 'broken clouds']],
        'pop' => 0.20,
    ],

    // Day 2: 2026-11-07 (UTC), with no rain data reported
    [
        'dt' => 1794020400, // 2026-11-07 03:00:00 UTC
        'main' => ['temp' => 1.5, 'temp_min' => 0.8, 'temp_max' => 1.9],
        'weather' => [['main' => 'Clear', 'description' => 'clear sky']],
        // No pop, no rain
    ],
    [
        'dt' => 1794052800, // 2026-11-07 12:00:00 UTC
        'main' => ['temp' => 6.4, 'temp_min' => 6.0, 'temp_max' => 7.1],
        'weather' => [['main' => 'Clear', 'description' => 'clear sky']],
        'pop' => 0.0,
    ],
];

// Test 1: Aggregation without timezone shift (UTC)
$aggregatedUtc = climaAggregateDailyForecast($rawFixtureItems, 0);

assertCondition('Produces daily summaries for distinct dates', count($aggregatedUtc) === 2);

$day1 = $aggregatedUtc[0] ?? [];
assertCondition('Day 1 date matches', ($day1['date'] ?? '') === '2026-11-06');
assertCondition(
    'Day 1 high reflects true maximum across intervals (10.4 -> 10)',
    ($day1['highTemp'] ?? null) === 10,
    'Got: ' . ($day1['highTemp'] ?? 'null')
);
assertCondition(
    'Day 1 low reflects true minimum across intervals (2.1 -> 2)',
    ($day1['lowTemp'] ?? null) === 2,
    'Got: ' . ($day1['lowTemp'] ?? 'null')
);
assertCondition(
    'Day 1 condition reflects midday candidate (Rain)',
    ($day1['condition'] ?? '') === 'Rain'
);
assertCondition(
    'Day 1 precipitation probability reflects maximum percentage (85%)',
    ($day1['pop'] ?? null) === 85,
    'Got: ' . ($day1['pop'] ?? 'null')
);
assertCondition(
    'Day 1 accumulated rain matches sum (1.4 + 2.8 = 4.2mm)',
    ($day1['rainAmount'] ?? null) === 4.2,
    'Got: ' . ($day1['rainAmount'] ?? 'null')
);

// Test 2: Day 2 where rain amounts were not reported by the API
$day2 = $aggregatedUtc[1] ?? [];
assertCondition('Day 2 date matches', ($day2['date'] ?? '') === '2026-11-07');
assertCondition(
    'A genuine zero precipitation probability is preserved',
    array_key_exists('pop', $day2) && $day2['pop'] === 0,
    'Got: ' . ($day2['pop'] ?? 'missing')
);
assertCondition(
    'Day 2 omits rainAmount when not reported rather than inventing zero',
    !array_key_exists('rainAmount', $day2) || $day2['rainAmount'] === null
);

// Test 3: Timezone boundary shift (+7200 seconds / UTC+2)
$aggregatedTz = climaAggregateDailyForecast($rawFixtureItems, 7200);
assertCondition('Timezone aggregation completes successfully', count($aggregatedTz) >= 2);

// Test 4: Empty items array handling
$emptyResult = climaAggregateDailyForecast([], 0);
assertCondition('Empty items array returns empty list safely', $emptyResult === []);

// Test 5: Regression test — partial-temperature record with temp_max = 18 and standalone temp = 22
$partialHighItems = [
    [
        'dt' => 1794124800, // 2026-11-08 08:00:00 UTC
        'main' => ['temp' => 16.0, 'temp_max' => 18.0, 'temp_min' => 14.0],
        'weather' => [['main' => 'Clear', 'description' => 'clear sky']],
    ],
    [
        'dt' => 1794139200, // 2026-11-08 12:00:00 UTC
        'main' => ['temp' => 22.0], // Only temp, no temp_max / temp_min
        'weather' => [['main' => 'Clear', 'description' => 'clear sky']],
    ],
];
$partialHighResult = climaAggregateDailyForecast($partialHighItems, 0);
assertCondition(
    'Partial record: daily high captures standalone temp=22 over temp_max=18',
    ($partialHighResult[0]['highTemp'] ?? null) === 22,
    'Got: ' . ($partialHighResult[0]['highTemp'] ?? 'null')
);

// Test 6: Regression test — partial-temperature record with temp_min = 8 and standalone temp = 5
$partialLowItems = [
    [
        'dt' => 1794211200, // 2026-11-09 08:00:00 UTC
        'main' => ['temp' => 10.0, 'temp_max' => 12.0, 'temp_min' => 8.0],
        'weather' => [['main' => 'Clouds', 'description' => 'broken clouds']],
    ],
    [
        'dt' => 1794225600, // 2026-11-09 12:00:00 UTC
        'main' => ['temp' => 5.0], // Only temp, no temp_max / temp_min
        'weather' => [['main' => 'Clouds', 'description' => 'broken clouds']],
    ],
];
$partialLowResult = climaAggregateDailyForecast($partialLowItems, 0);
assertCondition(
    'Partial record: daily low captures standalone temp=5 over temp_min=8',
    ($partialLowResult[0]['lowTemp'] ?? null) === 5,
    'Got: ' . ($partialLowResult[0]['lowTemp'] ?? 'null')
);

// A location offset can move late UTC intervals into the next local calendar day.
$localBoundaryItems = [
    [
        'dt' => gmmktime(23, 0, 0, 11, 6, 2026),
        'main' => ['temp' => 4.0, 'temp_max' => 5.0, 'temp_min' => 3.0],
        'weather' => [['main' => 'Clouds', 'description' => 'cloudy']],
        'pop' => 0.25,
    ],
    [
        'dt' => gmmktime(1, 0, 0, 11, 7, 2026),
        'main' => ['temp' => 8.0, 'temp_max' => 9.0, 'temp_min' => 7.0],
        'weather' => [['main' => 'Clear', 'description' => 'clear sky']],
        'pop' => 0.50,
    ],
];
$localBoundaryResult = climaAggregateDailyForecast($localBoundaryItems, 7200);
assertCondition(
    'Intervals are grouped by local date across UTC midnight',
    count($localBoundaryResult) === 1 && ($localBoundaryResult[0]['date'] ?? '') === '2026-11-07',
    'Got dates: ' . implode(', ', array_column($localBoundaryResult, 'date'))
);
assertCondition(
    'Local-day high and low include all valid intervals',
    ($localBoundaryResult[0]['highTemp'] ?? null) === 9 &&
    ($localBoundaryResult[0]['lowTemp'] ?? null) === 3
);
assertCondition(
    'Local-day probability is the peak reported interval percentage',
    ($localBoundaryResult[0]['pop'] ?? null) === 50
);

// Zero is a valid measurement, while omitted precipitation remains absent.
$zeroMeasurementResult = climaAggregateDailyForecast([[
    'dt' => gmmktime(12, 0, 0, 11, 8, 2026),
    'main' => ['temp' => 0.0, 'temp_max' => 0.0, 'temp_min' => 0.0],
    'weather' => [['main' => 'Clear', 'description' => 'clear sky']],
    'pop' => 0.0,
    'rain' => ['3h' => 0.0],
]], 0);
$zeroDay = $zeroMeasurementResult[0] ?? [];
assertCondition(
    'A genuine zero temperature remains a valid daily high and low',
    ($zeroDay['highTemp'] ?? null) === 0 &&
    ($zeroDay['lowTemp'] ?? null) === 0 &&
    ($zeroDay['temp'] ?? null) === 0
);
assertCondition(
    'Zero probability and rain amount are preserved',
    array_key_exists('pop', $zeroDay) && $zeroDay['pop'] === 0 &&
    array_key_exists('rainAmount', $zeroDay) && $zeroDay['rainAmount'] === 0.0
);

$missingPrecipitationResult = climaAggregateDailyForecast([[
    'dt' => gmmktime(12, 0, 0, 11, 9, 2026),
    'main' => ['temp' => 6.0],
    'weather' => [['main' => 'Clouds', 'description' => 'cloudy']],
]], 0);
$missingPrecipitationDay = $missingPrecipitationResult[0] ?? [];
assertCondition(
    'Missing probability and rain are not replaced with zero',
    !array_key_exists('pop', $missingPrecipitationDay) &&
    !array_key_exists('rainAmount', $missingPrecipitationDay)
);

$fullDayIntervals = [];
foreach ([0, 3, 6, 9, 12, 15, 18, 21] as $hour) {
    $temperatureByHour = [0 => 5.0, 3 => 7.0, 6 => 8.0, 9 => 10.0, 12 => 12.0, 15 => 13.0, 18 => 9.0, 21 => 7.0];
    $temperature = $temperatureByHour[$hour];
    $fullDayIntervals[] = [
        'dt' => gmmktime($hour, 0, 0, 12, 8, 2026),
        'main' => [
            'temp' => $temperature,
            'temp_max' => $hour === 15 ? 13.0 : $temperature,
            'temp_min' => $hour === 3 ? 4.0 : $temperature,
        ],
        'weather' => [['main' => $hour === 12 ? 'Clouds' : 'Clear', 'description' => $hour === 12 ? 'overcast clouds' : 'clear sky']],
        'pop' => $hour / 100,
    ];
}
$fullDaySummary = climaAggregateDailyForecast($fullDayIntervals, 0)[0] ?? [];
assertCondition(
    'A full local day is identified from its complete three-hour interval coverage',
    ($fullDaySummary['coverage'] ?? null) === 'complete'
);
assertCondition(
    'Daily extrema use all actual values while the representative temperature remains the noon interval',
    ($fullDaySummary['highTemp'] ?? null) === 13 &&
    ($fullDaySummary['lowTemp'] ?? null) === 4 &&
    ($fullDaySummary['temp'] ?? null) === 12
);
assertCondition(
    'The Dashboard legacy forecast is projected from the same daily aggregate',
    climaBuildLegacyDailyForecast([$fullDaySummary])[0] === [
        'date' => '2026-12-08',
        'temp' => 12,
        'highTemp' => 13,
        'lowTemp' => 4,
        'condition' => 'Clouds',
        'description' => 'overcast clouds',
        'coverage' => 'complete',
    ]
);

$partialDay = climaAggregateDailyForecast(array_slice($fullDayIntervals, 4), 0)[0] ?? [];
assertCondition(
    'A forecast beginning at local noon is marked partial rather than a full-day summary',
    ($partialDay['coverage'] ?? null) === 'partial'
);

// Forty three-hour intervals can span six local calendar dates when the first interval is late in the day.
$sixDateIntervals = [];
$sixDateStart = gmmktime(18, 0, 0, 11, 8, 2026);
for ($index = 0; $index < 40; $index++) {
    $sixDateIntervals[] = [
        'dt' => $sixDateStart + ($index * 3 * 3600),
        'main' => ['temp' => 7.0],
        'weather' => [['main' => 'Clouds', 'description' => 'cloudy']],
    ];
}
$sixDateSummaries = climaAggregateDailyForecast($sixDateIntervals, 7200);
$sixDateLegacyForecast = climaBuildLegacyDailyForecast($sixDateSummaries);
assertCondition(
    'All six local dates represented by the available provider intervals are retained',
    count($sixDateSummaries) === 6 && count($sixDateLegacyForecast) === 6
);
assertCondition(
    'Partial first and final forecast dates remain present in the Dashboard projection',
    ($sixDateSummaries[0]['coverage'] ?? null) === 'partial' &&
    ($sixDateSummaries[5]['coverage'] ?? null) === 'partial' &&
    ($sixDateLegacyForecast[0]['date'] ?? null) === '2026-11-08' &&
    ($sixDateLegacyForecast[5]['date'] ?? null) === '2026-11-13'
);

$oneSidedExtremes = climaAggregateDailyForecast([[
    'dt' => gmmktime(12, 0, 0, 12, 9, 2026),
    'main' => ['temp' => null, 'temp_max' => 8],
    'weather' => [['main' => 'Clouds', 'description' => 'cloudy']],
]], 0)[0] ?? [];
assertCondition(
    'A missing low remains unavailable instead of being copied from the high',
    ($oneSidedExtremes['highTemp'] ?? null) === 8 && ($oneSidedExtremes['lowTemp'] ?? null) === null
);

$glanceAt = gmmktime(14, 0, 0, 12, 10, 2026);
$glanceItems = [
    ['dt' => gmmktime(9, 0, 0, 12, 10, 2026), 'main' => ['temp' => 8], 'weather' => [['main' => 'Clouds', 'description' => 'cloudy']]],
    ['dt' => gmmktime(12, 0, 0, 12, 10, 2026), 'main' => ['temp' => 10], 'weather' => [['main' => 'Clear', 'description' => 'clear sky']]],
    ['dt' => gmmktime(15, 0, 0, 12, 10, 2026), 'main' => ['temp' => 11], 'weather' => [['main' => 'Rain', 'description' => 'light rain']]],
    ['dt' => gmmktime(18, 0, 0, 12, 10, 2026), 'main' => ['temp' => 9], 'weather' => [['main' => 'Clouds', 'description' => 'cloudy']]],
    ['dt' => gmmktime(21, 0, 0, 12, 10, 2026), 'main' => ['temp' => 7], 'weather' => [['main' => 'Clear', 'description' => 'clear sky']]],
];
$glance = climaBuildTodayGlance($glanceItems, 0, $glanceAt);
assertCondition(
    'Elapsed morning is unavailable while the remaining afternoon interval stays available',
    ($glance[0]['temperature'] ?? null) === null && ($glance[1]['temperature'] ?? null) === 11.0
);
assertCondition(
    'Future evening and night periods use the remaining local-date intervals',
    ($glance[2]['temperature'] ?? null) === 9.0 && ($glance[3]['temperature'] ?? null) === 7.0
);

$originalTimezone = date_default_timezone_get();
date_default_timezone_set('Pacific/Honolulu');
$utcTextDate = climaAggregateDailyForecast([[
    'dt_txt' => '2026-12-10 01:00:00',
    'main' => ['temp' => 3],
    'weather' => [['main' => 'Clouds', 'description' => 'cloudy']],
]], -3 * 3600)[0] ?? [];
date_default_timezone_set($originalTimezone);
assertCondition(
    'UTC text timestamps retain the correct location-local date regardless of server timezone',
    ($utcTextDate['date'] ?? null) === '2026-12-09'
);

echo "\nVerification Summary: {$passedTests} of {$totalTests} tests passed.\n";

exit($passedTests === $totalTests ? 0 : 1);
