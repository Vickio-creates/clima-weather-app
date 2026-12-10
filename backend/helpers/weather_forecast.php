<?php

/**
 * Clima Weather Assistant — Weather Forecast Aggregation Helper
 * ==============================================================
 * Shared utility for aggregating 3-hour meteorological forecast records
 * into accurate daily summaries grouped by local calendar date.
 *
 * Core Capabilities:
 * - Groups intervals by local date using the location's timezone offset.
 * - Accurately computes true daily extremes (maximum high and minimum low)
 *   without dropping observations from partial records (e.g. records with only
 *   'temp' vs records with 'temp_max'/'temp_min').
 * - Identifies representative daytime conditions (preferring midday observations).
 * - Aggregates precipitation probabilities (peak 'pop') and rain volumes
 *   without inventing missing numbers.
 */

declare(strict_types=1);

/**
 * Aggregate OpenWeather 3-hour forecast intervals into daily summaries.
 *
 * @param array $items Array of 3-hour forecast items from OpenWeather
 * @param int $timezoneOffset Shift in seconds from UTC for the local area
 * @return array List of daily aggregated forecasts
 */
function climaAggregateDailyForecast(array $items, int $timezoneOffset = 0): array
{
    if (empty($items)) {
        return [];
    }

    $days = [];

    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }

        // Determine timestamp from unix dt or formatted dt_txt string
        $timestamp = (int) ($item['dt'] ?? 0);
        if ($timestamp <= 0 && isset($item['dt_txt']) && is_string($item['dt_txt'])) {
            // OpenWeather's text timestamps are UTC; do not let the PHP server timezone shift a local-date group.
            $parsed = strtotime($item['dt_txt'] . ' UTC');
            if ($parsed !== false) {
                $timestamp = $parsed;
            }
        }

        if ($timestamp <= 0) {
            continue;
        }

        // Shift timestamp to the location's local calendar day
        $localTimestamp = $timestamp + $timezoneOffset;
        $localDate = gmdate('Y-m-d', $localTimestamp);
        $localHour = (int) gmdate('G', $localTimestamp);

        // Extract temperatures
        $main = $item['main'] ?? [];
        $temp = isset($main['temp']) && is_numeric($main['temp']) ? (float) $main['temp'] : null;
        $tempMax = isset($main['temp_max']) && is_numeric($main['temp_max']) ? (float) $main['temp_max'] : null;
        $tempMin = isset($main['temp_min']) && is_numeric($main['temp_min']) ? (float) $main['temp_min'] : null;

        // Extract condition
        $weatherList = $item['weather'] ?? [];
        $weather0 = isset($weatherList[0]) && is_array($weatherList[0]) ? $weatherList[0] : [];
        $condition = is_string($weather0['main'] ?? null) && trim($weather0['main']) !== ''
            ? trim($weather0['main'])
            : null;
        $description = is_string($weather0['description'] ?? null) && trim($weather0['description']) !== ''
            ? trim($weather0['description'])
            : null;

        // Extract precipitation probability (pop: float 0.0 to 1.0)
        $pop = isset($item['pop']) && is_numeric($item['pop']) ? (float) $item['pop'] : null;

        // Extract rain volume if present (rain.3h in millimeters)
        $rain3h = null;
        if (isset($item['rain']) && is_array($item['rain']) && isset($item['rain']['3h']) && is_numeric($item['rain']['3h'])) {
            $rain3h = (float) $item['rain']['3h'];
        }

        if (!isset($days[$localDate])) {
            $days[$localDate] = [
                'date' => $localDate,
                'temps' => [],
                'temp_maxes' => [],
                'temp_mins' => [],
                'pops' => [],
                'rain_volumes' => [],
                'local_timestamps' => [],
                'midday_candidate' => null,
                'midday_distance' => 99,
            ];
        }

        if ($temp !== null) {
            $days[$localDate]['temps'][] = $temp;
        }
        if ($tempMax !== null) {
            $days[$localDate]['temp_maxes'][] = $tempMax;
        }
        if ($tempMin !== null) {
            $days[$localDate]['temp_mins'][] = $tempMin;
        }
        if ($pop !== null) {
            $days[$localDate]['pops'][] = $pop;
        }
        if ($rain3h !== null) {
            $days[$localDate]['rain_volumes'][] = $rain3h;
        }
        $days[$localDate]['local_timestamps'][] = $localTimestamp;

        // Distance from midday (12:00) to select the most representative daytime condition
        $distance = abs($localHour - 12);
        if ($days[$localDate]['midday_candidate'] === null || $distance < $days[$localDate]['midday_distance']) {
            $days[$localDate]['midday_candidate'] = [
                'temp' => $temp,
                'condition' => $condition,
                'description' => $description,
            ];
            $days[$localDate]['midday_distance'] = $distance;
        }
    }

    $dailySummaries = [];

    foreach ($days as $date => $data) {
        // Collect all valid temperature observations for calculating true extremes.
        // Merging temp_maxes and temps ensures that intervals reporting only 'temp'
        // are never excluded when other intervals report 'temp_max'/'temp_min'.
        $highCandidates = array_merge($data['temp_maxes'], $data['temps']);
        $lowCandidates = array_merge($data['temp_mins'], $data['temps']);

        // A missing side of the range stays unavailable; the opposite extreme is not a substitute.
        $high = !empty($highCandidates) ? round(max($highCandidates)) : null;
        $low = !empty($lowCandidates) ? round(min($lowCandidates)) : null;

        $candidate = $data['midday_candidate'] ?? [];
        // The representative value belongs to the selected interval, not to the daily high.
        $repTemp = isset($candidate['temp']) && $candidate['temp'] !== null
            ? round((float) $candidate['temp'])
            : null;
        $repCondition = $candidate['condition'] ?? null;
        $repDescription = $candidate['description'] ?? null;

        // Peak precipitation probability for the day (expressed as an integer percentage 0-100)
        $peakPop = !empty($data['pops']) ? (int) round(max($data['pops']) * 100) : null;

        // Total rain accumulation if provider reported rainfall measurements
        $totalRain = !empty($data['rain_volumes']) ? round(array_sum($data['rain_volumes']), 1) : null;

        $summary = [
            'date' => $date,
            'highTemp' => $high === null ? null : (int) $high,
            'lowTemp' => $low === null ? null : (int) $low,
            'temp' => $repTemp === null ? null : (int) $repTemp,
            'condition' => $repCondition,
            'description' => $repDescription,
            'coverage' => climaForecastDayCoverage($data['local_timestamps']),
        ];

        if ($peakPop !== null) {
            $summary['pop'] = $peakPop;
        }
        if ($totalRain !== null) {
            $summary['rainAmount'] = $totalRain;
        }

        $dailySummaries[] = $summary;
    }

    return $dailySummaries;
}

/**
 * Mark a date complete only when its local-day bounds and three-hour intervals are present.
 * This conservative label prevents partial first or last forecast days looking complete.
 */
function climaForecastDayCoverage(array $localTimestamps): string
{
    $timestamps = array_values(array_unique(array_filter(
        $localTimestamps,
        static fn ($value): bool => is_int($value) || is_float($value)
    )));
    sort($timestamps, SORT_NUMERIC);

    if (count($timestamps) < 7) {
        return 'partial';
    }

    $secondsIntoDay = static fn ($timestamp): int => (int) ($timestamp % 86400);
    if ($secondsIntoDay($timestamps[0]) > 3 * 3600 || $secondsIntoDay($timestamps[count($timestamps) - 1]) < 21 * 3600) {
        return 'partial';
    }

    for ($index = 1, $count = count($timestamps); $index < $count; $index++) {
        if ($timestamps[$index] - $timestamps[$index - 1] > 3 * 3600) {
            return 'partial';
        }
    }

    return 'complete';
}

/** Project shared aggregates into the older, smaller Dashboard forecast shape. */
function climaBuildLegacyDailyForecast(array $dailySummaries): array
{
    $legacy = [];
    foreach ($dailySummaries as $day) {
        if (!is_array($day) || !is_string($day['date'] ?? null)) {
            continue;
        }
        $legacy[] = [
            'date' => $day['date'],
            'temp' => $day['temp'] ?? null,
            'highTemp' => $day['highTemp'] ?? null,
            'lowTemp' => $day['lowTemp'] ?? null,
            'condition' => $day['condition'] ?? null,
            'description' => $day['description'] ?? null,
            'coverage' => in_array($day['coverage'] ?? null, ['complete', 'partial'], true)
                ? $day['coverage']
                : 'partial',
        ];
    }
    return $legacy;
}

/** Select future three-hour intervals in location-local day parts for the current date. */
function climaBuildTodayGlance(array $items, int $timezoneOffset, ?int $referenceTimestamp = null): array
{
    $now = $referenceTimestamp ?? time();
    $today = gmdate('Y-m-d', $now + $timezoneOffset);
    $tomorrow = gmdate('Y-m-d', $now + $timezoneOffset + 86400);
    $currentHour = (int) gmdate('G', $now + $timezoneOffset);
    $periods = [
        ['period' => 'Morning', 'start' => 6, 'end' => 12, 'target' => 9],
        ['period' => 'Afternoon', 'start' => 12, 'end' => 18, 'target' => 15],
        ['period' => 'Evening', 'start' => 18, 'end' => 21, 'target' => 19.5],
        ['period' => 'Night', 'start' => 21, 'end' => 24, 'target' => 22.5],
    ];

    $result = [];
    foreach ($periods as $period) {
        $bestItem = null;
        $bestDistance = INF;
        foreach ($items as $item) {
            if (!is_array($item) || !is_numeric($item['dt'] ?? null)) {
                continue;
            }
            $timestamp = (int) $item['dt'];
            if ($timestamp < $now) {
                continue;
            }

            $localTimestamp = $timestamp + $timezoneOffset;
            $forecastDate = gmdate('Y-m-d', $localTimestamp);
            $hour = (int) gmdate('G', $localTimestamp);
            $minute = (int) gmdate('i', $localTimestamp);
            $forecastHour = $hour + ($minute / 60);
            $targetHour = $period['target'];

            if ($forecastDate === $today) {
                if ($forecastHour < $period['start'] || $forecastHour >= $period['end']) {
                    continue;
                }
            } elseif (
                $period['period'] === 'Night' &&
                $currentHour >= 21 &&
                $forecastDate === $tomorrow &&
                $hour < 6
            ) {
                // After 9 PM, only still-future early hours can represent tonight.
                $forecastHour += 24;
                $targetHour = 27;
            } else {
                continue;
            }

            $distance = abs($forecastHour - $targetHour);
            if ($distance < $bestDistance) {
                $bestItem = $item;
                $bestDistance = $distance;
            }
        }

        $weatherList = is_array($bestItem['weather'] ?? null) ? $bestItem['weather'] : [];
        $conditionEntry = isset($weatherList[0]) && is_array($weatherList[0]) ? $weatherList[0] : [];
        $main = is_array($bestItem['main'] ?? null) ? $bestItem['main'] : [];
        $result[] = [
            'period' => $period['period'],
            'temperature' => $bestItem !== null && is_numeric($main['temp'] ?? null)
                ? round((float) $main['temp'])
                : null,
            'condition' => is_string($conditionEntry['main'] ?? null) ? $conditionEntry['main'] : null,
            'description' => is_string($conditionEntry['description'] ?? null) ? $conditionEntry['description'] : null,
        ];
    }
    return $result;
}
