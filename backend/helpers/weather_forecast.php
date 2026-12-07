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
            $parsed = strtotime($item['dt_txt']);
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
        $condition = (string) ($weather0['main'] ?? 'Unknown');
        $description = (string) ($weather0['description'] ?? 'Unknown');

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

        if (empty($highCandidates) && empty($lowCandidates)) {
            continue;
        }

        $high = !empty($highCandidates) ? round(max($highCandidates)) : round(min($lowCandidates));
        $low = !empty($lowCandidates) ? round(min($lowCandidates)) : round(max($highCandidates));

        $candidate = $data['midday_candidate'] ?? [];
        $repTemp = isset($candidate['temp']) && $candidate['temp'] !== null ? round((float) $candidate['temp']) : $high;
        $repCondition = $candidate['condition'] ?? 'Unknown';
        $repDescription = $candidate['description'] ?? 'Unknown';

        // Peak precipitation probability for the day (expressed as an integer percentage 0-100)
        $peakPop = !empty($data['pops']) ? (int) round(max($data['pops']) * 100) : null;

        // Total rain accumulation if provider reported rainfall measurements
        $totalRain = !empty($data['rain_volumes']) ? round(array_sum($data['rain_volumes']), 1) : null;

        $summary = [
            'date' => $date,
            'highTemp' => (int) $high,
            'lowTemp' => (int) $low,
            'temp' => (int) $repTemp,
            'condition' => $repCondition,
            'description' => $repDescription,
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
