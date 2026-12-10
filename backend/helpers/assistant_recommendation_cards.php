<?php

declare(strict_types=1);

const CLIMA_ASSISTANT_MAX_RECOMMENDATION_CARDS = 3;
const CLIMA_ASSISTANT_MAX_RECOMMENDATION_CARDS_BYTES = 16384;

/** Count Unicode characters consistently with the Assistant's prompt validation. */
function climaAssistantCardTextLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function climaAssistantIsList(array $value): bool
{
    return $value === [] || array_keys($value) === range(0, count($value) - 1);
}

function climaAssistantIsBoundedText($value, int $maximumLength): bool
{
    return is_string($value) && trim($value) !== '' &&
        climaAssistantCardTextLength($value) <= $maximumLength;
}

function climaAssistantIsIsoDate($value): bool
{
    if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)) {
        return false;
    }

    return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
}

function climaAssistantDateLabelMatches(string $label, string $date, string $localDate): bool
{
    $target = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
    $local = DateTimeImmutable::createFromFormat('!Y-m-d', $localDate, new DateTimeZone('UTC'));
    if (!$target || !$local) {
        return false;
    }

    $normalizedLabel = strtolower(trim($label));
    $weekday = $target->format('l');
    if ($normalizedLabel === strtolower($weekday)) {
        return true;
    }

    $dayDifference = (int) $local->diff($target)->format('%r%a');
    $relativeLabels = [
        0 => 'today',
        1 => 'tomorrow',
        2 => 'the day after tomorrow',
    ];
    return isset($relativeLabels[$dayDifference]) &&
        $normalizedLabel === $relativeLabels[$dayDifference];
}

function climaAssistantCardLocationMatches(array $location, string $resolvedCity, string $resolvedDisplay): bool
{
    $allowedFields = ['city', 'country', 'display'];
    if (
        array_diff(array_keys($location), $allowedFields) ||
        !isset($location['city'], $location['display']) ||
        !climaAssistantIsBoundedText($location['city'], 120) ||
        !climaAssistantIsBoundedText($location['display'], 180) ||
        $location['city'] !== $resolvedCity ||
        $location['display'] !== $resolvedDisplay
    ) {
        return false;
    }

    if (array_key_exists('country', $location)) {
        if (!climaAssistantIsBoundedText($location['country'], 100)) {
            return false;
        }

        $prefix = $resolvedCity . ',';
        if (substr($resolvedDisplay, 0, strlen($prefix)) !== $prefix) {
            return false;
        }
        $displayCountry = trim(substr($resolvedDisplay, strlen($prefix)));
        if ($displayCountry === '' || $location['country'] !== $displayCountry) {
            return false;
        }
    }

    return true;
}

function climaAssistantValidateCardDateContext(
    $context,
    bool $currentWeatherAvailable,
    ?string $locationLocalDate,
    array $forecastPayload
): ?array
{
    if (
        !is_array($context) ||
        array_diff(array_keys($context), ['type', 'date', 'label']) ||
        !isset($context['type']) || !is_string($context['type'])
    ) {
        return null;
    }

    if ($context['type'] === 'current_observation') {
        if (!$currentWeatherAvailable) {
            return null;
        }
        if (array_key_exists('date', $context)) {
            if (
                !climaAssistantIsIsoDate($context['date']) ||
                !climaAssistantIsIsoDate($locationLocalDate) ||
                $context['date'] !== $locationLocalDate
            ) {
                return null;
            }
        }
        if (array_key_exists('label', $context)) {
            if (
                !array_key_exists('date', $context) ||
                !is_string($context['label']) ||
                strtolower(trim($context['label'])) !== 'today'
            ) {
                return null;
            }
        }
    } elseif ($context['type'] === 'forecast') {
        if (
            !array_key_exists('date', $context) ||
            !climaAssistantIsIsoDate($context['date']) ||
            !climaAssistantIsIsoDate($locationLocalDate)
        ) {
            return null;
        }

        $hasExactForecastDate = false;
        foreach ($forecastPayload as $forecastRecord) {
            if (is_array($forecastRecord) && ($forecastRecord['date'] ?? null) === $context['date']) {
                $hasExactForecastDate = true;
                break;
            }
        }
        if (!$hasExactForecastDate) {
            return null;
        }

        if (array_key_exists('label', $context)) {
            if (
                !climaAssistantIsBoundedText($context['label'], 40) ||
                !climaAssistantDateLabelMatches($context['label'], $context['date'], $locationLocalDate)
            ) {
                return null;
            }
        }
    } else {
        return null;
    }

    $validated = ['type' => $context['type']];
    if (array_key_exists('date', $context)) {
        $validated['date'] = $context['date'];
    }
    if (array_key_exists('label', $context)) {
        $validated['label'] = trim($context['label']);
    }
    return $validated;
}

/**
 * Validate and bound Python's optional cards before they enter the API response or JSON history.
 * The server checks identity and date metadata against the cache-backed conversation context.
 */
function climaAssistantValidateRecommendationCards(
    $rawCards,
    string $resolvedCity,
    string $resolvedDisplay,
    bool $currentWeatherAvailable,
    ?string $locationLocalDate,
    array $forecastPayload
): array {
    if (!is_array($rawCards) || !climaAssistantIsList($rawCards) || count($rawCards) > CLIMA_ASSISTANT_MAX_RECOMMENDATION_CARDS) {
        return [];
    }

    $iconsByCategory = [
        'clothing' => 'shirt',
        'rain' => 'umbrella',
        'outdoor' => 'trees',
    ];
    $clothingItemCategories = ['outerwear', 'layers', 'lower_body', 'footwear', 'main_clothing'];
    $rainItemCategories = ['outerwear', 'accessory'];
    $visualItemCategories = [
        'waterproof_outerwear' => 'outerwear',
        'heavy_coat' => 'outerwear',
        'warm_jacket' => 'outerwear',
        'light_jacket' => 'outerwear',
        'warm_sweater' => 'layers',
        'thermal_layers' => 'layers',
        'comfortable_trousers' => 'lower_body',
        'lightweight_trousers' => 'lower_body',
        'breathable_top' => 'main_clothing',
        'lightweight_top' => 'main_clothing',
        't_shirt' => 'main_clothing',
        'closed_shoes' => 'footwear',
        'everyday_footwear' => 'footwear',
        'umbrella' => 'accessory',
    ];
    $allowedCardFields = ['category', 'title', 'description', 'reason', 'icon', 'items', 'location', 'date_context'];
    $validatedCards = [];
    $seenCategories = [];

    foreach ($rawCards as $card) {
        if (!is_array($card) || array_diff(array_keys($card), $allowedCardFields)) {
            continue;
        }

        $category = $card['category'] ?? null;
        if (
            !is_string($category) ||
            !isset($iconsByCategory[$category]) ||
            ($card['icon'] ?? null) !== $iconsByCategory[$category] ||
            in_array($category, $seenCategories, true) ||
            !climaAssistantIsBoundedText($card['title'] ?? null, 120) ||
            stripos($card['title'], 'unavailable') !== false ||
            !climaAssistantIsBoundedText($card['description'] ?? null, 500) ||
            !isset($card['location']) ||
            !is_array($card['location']) ||
            !climaAssistantCardLocationMatches(
                $card['location'],
                $resolvedCity,
                $resolvedDisplay
            )
        ) {
            continue;
        }

        if (array_key_exists('reason', $card) && !climaAssistantIsBoundedText($card['reason'], 500)) {
            continue;
        }

        $dateContext = climaAssistantValidateCardDateContext(
            $card['date_context'] ?? null,
            $currentWeatherAvailable,
            $locationLocalDate,
            $forecastPayload
        );
        if ($dateContext === null) {
            continue;
        }

        $validated = [
            'category' => $category,
            'title' => trim($card['title']),
            'description' => trim($card['description']),
            'icon' => $iconsByCategory[$category],
        ];
        if (array_key_exists('reason', $card)) {
            $validated['reason'] = trim($card['reason']);
        }

        if (array_key_exists('items', $card)) {
            if (!in_array($category, ['clothing', 'rain'], true) || !is_array($card['items']) || !climaAssistantIsList($card['items']) || count($card['items']) > 8) {
                continue;
            }
            $items = [];
            $invalidItem = false;
            $itemCategories = $category === 'clothing' ? $clothingItemCategories : $rainItemCategories;
            foreach ($card['items'] as $item) {
                if (
                    !is_array($item) ||
                    array_diff(array_keys($item), ['category', 'label', 'visual_id']) ||
                    !isset($item['category'], $item['label']) ||
                    !is_string($item['category']) ||
                    !in_array($item['category'], $itemCategories, true) ||
                    !climaAssistantIsBoundedText($item['label'], 180)
                ) {
                    $invalidItem = true;
                    break;
                }
                $validatedItem = [
                    'category' => $item['category'],
                    'label' => trim($item['label']),
                ];
                // An unsupported optional image key is discarded while the safe text item remains usable.
                $visualId = $item['visual_id'] ?? null;
                if (
                    is_string($visualId) &&
                    ($visualItemCategories[$visualId] ?? null) === $item['category']
                ) {
                    $validatedItem['visual_id'] = $visualId;
                }
                $items[] = $validatedItem;
            }
            if ($invalidItem) {
                continue;
            }
            $validated['items'] = $items;
        }

        $validated['location'] = [
            'city' => trim($card['location']['city']),
        ];
        if (array_key_exists('country', $card['location'])) {
            $validated['location']['country'] = trim($card['location']['country']);
        }
        $validated['location']['display'] = trim($card['location']['display']);
        $validated['date_context'] = $dateContext;

        $validatedCards[] = $validated;
        $seenCategories[] = $category;
    }

    $encoded = json_encode($validatedCards, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === false || strlen($encoded) > CLIMA_ASSISTANT_MAX_RECOMMENDATION_CARDS_BYTES) {
        return [];
    }

    return $validatedCards;
}

/** Fixed presentation metadata prevents Python or historical data from selecting arbitrary icons or units. */
function climaAssistantWeatherMeasurementDefinition(string $type, $value): ?array
{
    $definitions = [
        'temperature' => ['label' => 'Temperature', 'unit' => '°C', 'icon' => 'thermometer', 'kind' => 'number', 'min' => -100, 'max' => 70],
        'feels_like' => ['label' => 'Feels like', 'unit' => '°C', 'icon' => 'thermometer', 'kind' => 'number', 'min' => -100, 'max' => 70],
        'temperature_high' => ['label' => 'High', 'unit' => '°C', 'icon' => 'thermometer', 'kind' => 'number', 'min' => -100, 'max' => 70],
        'temperature_low' => ['label' => 'Low', 'unit' => '°C', 'icon' => 'thermometer', 'kind' => 'number', 'min' => -100, 'max' => 70],
        'wind_speed' => ['label' => 'Wind', 'unit' => 'm/s', 'icon' => 'wind', 'kind' => 'number', 'min' => 0, 'max' => 250],
        'humidity' => ['label' => 'Humidity', 'unit' => '%', 'icon' => 'droplets', 'kind' => 'number', 'min' => 0, 'max' => 100],
        'precipitation_probability' => ['label' => 'Precipitation chance', 'unit' => '%', 'icon' => 'droplets', 'kind' => 'number', 'min' => 0, 'max' => 100],
        'rain_amount' => ['label' => 'Rainfall', 'unit' => 'mm', 'icon' => 'cloud-rain', 'kind' => 'number', 'min' => 0, 'max' => 10000],
        'condition' => ['label' => 'Condition', 'unit' => '', 'icon' => 'cloud', 'kind' => 'text', 'max' => 100],
    ];
    if (!isset($definitions[$type])) return null;
    $definition = $definitions[$type];

    if ($definition['kind'] === 'number') {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) return null;
        $number = (float) $value;
        if ($number < $definition['min'] || $number > $definition['max']) return null;
        $value = $number;
    } elseif (!climaAssistantIsBoundedText($value, $definition['max'])) {
        return null;
    } else {
        $value = trim($value);
        $condition = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        if (str_contains($condition, 'thunder')) $definition['icon'] = 'cloud-lightning';
        elseif (str_contains($condition, 'snow') || str_contains($condition, 'sleet')) $definition['icon'] = 'cloud-snow';
        elseif (str_contains($condition, 'rain') || str_contains($condition, 'drizzle') || str_contains($condition, 'shower')) $definition['icon'] = 'cloud-rain';
        elseif (str_contains($condition, 'mist') || str_contains($condition, 'fog') || str_contains($condition, 'haze')) $definition['icon'] = 'cloud-fog';
        elseif (str_contains($condition, 'clear') || str_contains($condition, 'sun')) $definition['icon'] = 'sun';
        elseif (str_contains($condition, 'cloud')) $definition['icon'] = 'cloud';
        else $definition['icon'] = 'circle-help';
    }

    return [
        'type' => $type,
        'label' => $definition['label'],
        'value' => $value,
        'unit' => $definition['unit'],
        'icon' => $definition['icon'],
    ];
}

function climaAssistantSummaryNumberMatches($value, $expected): bool
{
    if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) return false;
    if ((!is_int($expected) && !is_float($expected)) || !is_finite((float) $expected)) return false;
    return abs((float) $value - (float) $expected) < 0.000001;
}

/** Validate a summary's fields and, for new responses, bind each value to the exact trusted source record. */
function climaAssistantValidateWeatherSummary(
    $rawSummary,
    ?string $resolvedCity = null,
    ?string $resolvedDisplay = null,
    array $weatherPayload = [],
    ?string $locationLocalDate = null,
    array $forecastPayload = [],
    bool $verifySource = false
): ?array {
    if (!is_array($rawSummary) || array_diff(array_keys($rawSummary), ['type', 'location', 'date', 'measurements', 'records'])) return null;
    $type = $rawSummary['type'] ?? null;
    if (!in_array($type, ['current_observation', 'forecast'], true)) return null;

    $rawLocation = $rawSummary['location'] ?? null;
    if (
        !is_array($rawLocation) || array_diff(array_keys($rawLocation), ['city', 'country', 'display']) ||
        !climaAssistantIsBoundedText($rawLocation['city'] ?? null, 120) ||
        !climaAssistantIsBoundedText($rawLocation['display'] ?? null, 180) ||
        (array_key_exists('country', $rawLocation) && !climaAssistantIsBoundedText($rawLocation['country'], 100))
    ) return null;
    if (
        $resolvedCity !== null && $rawLocation['city'] !== $resolvedCity ||
        $resolvedDisplay !== null && $rawLocation['display'] !== $resolvedDisplay
    ) return null;
    $location = ['city' => trim($rawLocation['city'])];
    if (isset($rawLocation['country'])) $location['country'] = trim($rawLocation['country']);
    $location['display'] = trim($rawLocation['display']);

    $allowedTypes = $type === 'current_observation'
        ? ['temperature', 'feels_like', 'condition', 'wind_speed', 'humidity']
        : ['temperature', 'temperature_high', 'temperature_low', 'condition', 'precipitation_probability', 'rain_amount'];
    $normalizeMeasurements = static function ($rawMeasurements, array $expected, string $summaryType) use ($allowedTypes, $verifySource): ?array {
        if (!is_array($rawMeasurements) || !climaAssistantIsList($rawMeasurements) || count($rawMeasurements) > 6) return null;
        $measurements = [];
        $seen = [];
        foreach ($rawMeasurements as $measurement) {
            if (!is_array($measurement) || array_diff(array_keys($measurement), ['type', 'value', 'label', 'unit', 'icon'])) return null;
            $measurementType = $measurement['type'] ?? null;
            if (!is_string($measurementType) || !in_array($measurementType, $allowedTypes, true) || in_array($measurementType, $seen, true)) return null;
            $normalized = climaAssistantWeatherMeasurementDefinition($measurementType, $measurement['value'] ?? null);
            if ($normalized === null) return null;
            if ($summaryType === 'forecast' && $measurementType === 'temperature') {
                // In a daily summary this value represents one interval, not the daily high or low.
                $normalized['label'] = 'Representative temperature';
            }
            foreach (['label', 'unit', 'icon'] as $fixedField) {
                if (!array_key_exists($fixedField, $measurement) || $measurement[$fixedField] === $normalized[$fixedField]) continue;
                $legacyRepresentativeLabel = $summaryType === 'forecast' &&
                    $measurementType === 'temperature' &&
                    $fixedField === 'label' &&
                    $measurement[$fixedField] === 'Temperature';
                if (!$legacyRepresentativeLabel) return null;
            }
            if (array_key_exists($measurementType, $expected)) {
                $expectedValue = $expected[$measurementType];
                if ($measurementType === 'condition') {
                    $validConditions = is_array($expectedValue) ? $expectedValue : [$expectedValue];
                    if (!in_array($normalized['value'], $validConditions, true)) return null;
                } elseif (!climaAssistantSummaryNumberMatches($normalized['value'], $expectedValue)) {
                    return null;
                }
            } elseif ($verifySource || $expected !== []) {
                return null;
            }
            $measurements[] = $normalized;
            $seen[] = $measurementType;
        }
        return $measurements;
    };

    if ($type === 'current_observation') {
        if (array_key_exists('records', $rawSummary) || !isset($rawSummary['measurements'])) return null;
        $date = $rawSummary['date'] ?? null;
        if ($date !== null && !climaAssistantIsIsoDate($date)) return null;
        if ($verifySource) {
            if (($weatherPayload['available'] ?? false) !== true) return null;
            if ($date !== null && (!climaAssistantIsIsoDate($locationLocalDate) || $date !== $locationLocalDate)) return null;
        }

        $expected = [];
        if ($verifySource) {
            foreach ([
                'temperature' => 'temperature',
                'feels_like' => 'feelsLike',
                'wind_speed' => 'windSpeed',
                'humidity' => 'humidity',
            ] as $summaryType => $sourceField) {
                if (array_key_exists($sourceField, $weatherPayload) && $weatherPayload[$sourceField] !== null) {
                    $expected[$summaryType] = $weatherPayload[$sourceField];
                }
            }
            $conditions = [];
            foreach (['description', 'condition'] as $field) {
                $condition = $weatherPayload[$field] ?? null;
                if (is_string($condition) && trim($condition) !== '') $conditions[] = trim($condition);
            }
            if ($conditions !== []) $expected['condition'] = array_values(array_unique($conditions));
        }
        $measurements = $normalizeMeasurements($rawSummary['measurements'], $expected, 'current_observation');
        if ($measurements === null || $measurements === []) return null;
        $summary = ['type' => $type, 'location' => $location, 'measurements' => $measurements];
        if ($date !== null) $summary['date'] = $date;
    } else {
        if (array_key_exists('date', $rawSummary) || array_key_exists('measurements', $rawSummary)) return null;
        $rawRecords = $rawSummary['records'] ?? null;
        if (!is_array($rawRecords) || !climaAssistantIsList($rawRecords) || count($rawRecords) < 1 || count($rawRecords) > 4) return null;
        $records = [];
        $seenDates = [];
        foreach ($rawRecords as $rawRecord) {
            if (
            !is_array($rawRecord) || array_diff(array_keys($rawRecord), ['date', 'measurements', 'coverage']) ||
                !climaAssistantIsIsoDate($rawRecord['date'] ?? null) || in_array($rawRecord['date'], $seenDates, true)
            ) return null;
            $sourceRecord = null;
            if ($verifySource) {
                foreach ($forecastPayload as $candidate) {
                    if (is_array($candidate) && ($candidate['date'] ?? null) === $rawRecord['date']) {
                        $sourceRecord = $candidate;
                        break;
                    }
                }
                if ($sourceRecord === null) return null;
            }
            $expected = [];
            if ($sourceRecord !== null) {
                $sourceCoverage = $sourceRecord['coverage'] ?? null;
                if (in_array($sourceCoverage, ['complete', 'partial'], true)) {
                    if (($rawRecord['coverage'] ?? null) !== $sourceCoverage) return null;
                } elseif (array_key_exists('coverage', $rawRecord)) {
                    return null;
                }
                foreach ([
                    'temperature' => 'temp',
                    'temperature_high' => 'highTemp',
                    'temperature_low' => 'lowTemp',
                    'precipitation_probability' => 'pop',
                    'rain_amount' => 'rainAmount',
                ] as $summaryType => $sourceField) {
                    if (array_key_exists($sourceField, $sourceRecord) && $sourceRecord[$sourceField] !== null) {
                        $expected[$summaryType] = $sourceRecord[$sourceField];
                    }
                }
                $conditions = [];
                foreach (['description', 'condition'] as $field) {
                    $condition = $sourceRecord[$field] ?? null;
                    if (is_string($condition) && trim($condition) !== '') $conditions[] = trim($condition);
                }
                if ($conditions !== []) $expected['condition'] = array_values(array_unique($conditions));
            }
            $measurements = $normalizeMeasurements($rawRecord['measurements'] ?? null, $expected, 'forecast');
            if ($measurements === null || $measurements === []) return null;
            $record = ['date' => $rawRecord['date'], 'measurements' => $measurements];
            if (array_key_exists('coverage', $rawRecord)) {
                if (!in_array($rawRecord['coverage'], ['complete', 'partial'], true)) return null;
                $record['coverage'] = $rawRecord['coverage'];
            }
            $records[] = $record;
            $seenDates[] = $rawRecord['date'];
        }
        $summary = ['type' => $type, 'location' => $location, 'records' => $records];
    }

    $encoded = json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $encoded !== false && strlen($encoded) <= 8192 ? $summary : null;
}

/** Bound saved cards before they are supplied back to Python for contextual explanations. */
function climaAssistantSanitizeHistoricalCards($rawCards): array
{
    if (!is_array($rawCards) || !climaAssistantIsList($rawCards) || count($rawCards) > CLIMA_ASSISTANT_MAX_RECOMMENDATION_CARDS) return [];
    $safeCards = [];
    foreach ($rawCards as $card) {
        if (!is_array($card) || !is_array($card['location'] ?? null) || !is_array($card['date_context'] ?? null)) continue;
        $city = $card['location']['city'] ?? null;
        $display = $card['location']['display'] ?? null;
        $dateContext = $card['date_context'];
        if (!is_string($city) || !is_string($display) || !in_array($dateContext['type'] ?? null, ['current_observation', 'forecast'], true)) continue;
        $localDate = $dateContext['date'] ?? null;
        if ($localDate !== null && !climaAssistantIsIsoDate($localDate)) continue;
        $forecast = [];
        if ($dateContext['type'] === 'forecast') {
            if (!climaAssistantIsIsoDate($localDate)) continue;
            $forecast[] = ['date' => $localDate];
        }
        $candidate = $card;
        // Absolute dates are authoritative in old messages; relative labels may become stale later.
        unset($candidate['date_context']['label']);
        $validated = climaAssistantValidateRecommendationCards(
            [$candidate], $city, $display, true, $localDate, $forecast
        );
        if ($validated !== []) $safeCards[] = $validated[0];
    }
    return $safeCards;
}

function climaAssistantSanitizeRecommendationReasons($rawReasons): array
{
    if (!is_array($rawReasons) || array_diff(array_keys($rawReasons), ['clothing', 'rain', 'outdoor'])) return [];
    $reasons = [];
    foreach ($rawReasons as $category => $entry) {
        if (!is_array($entry) || array_diff(array_keys($entry), ['reason', 'profile_reason'])) continue;
        $safe = [];
        foreach (['reason', 'profile_reason'] as $field) {
            if (array_key_exists($field, $entry)) {
                if (!climaAssistantIsBoundedText($entry[$field], 500)) {
                    $safe = [];
                    break;
                }
                $safe[$field] = trim($entry[$field]);
            }
        }
        if ($safe !== []) $reasons[$category] = $safe;
    }
    return $reasons;
}

/** Sanitize a bounded snapshot from the user's own history; no live weather is consulted. */
function climaAssistantSanitizeHistoricalWeatherContext($rawContext, bool $forContextResolution = false): ?array
{
    if (!is_array($rawContext)) return null;
    $context = [];
    if (isset($rawContext['location']) && climaAssistantIsBoundedText($rawContext['location'], 180)) $context['location'] = trim($rawContext['location']);
    if (array_key_exists('available', $rawContext) && is_bool($rawContext['available'])) $context['available'] = $rawContext['available'];
    if (array_key_exists('temperature', $rawContext) && $rawContext['temperature'] !== null) {
        $temperature = climaAssistantWeatherMeasurementDefinition('temperature', $rawContext['temperature']);
        if ($temperature !== null) $context['temperature'] = $temperature['value'];
    } elseif (array_key_exists('temperature', $rawContext)) {
        $context['temperature'] = null;
    }
    if (isset($rawContext['condition']) && climaAssistantIsBoundedText($rawContext['condition'], 100)) $context['condition'] = trim($rawContext['condition']);

    $cards = climaAssistantSanitizeHistoricalCards($rawContext['recommendation_cards'] ?? null);
    if (isset($context['location'])) {
        $cards = array_values(array_filter(
            $cards,
            static fn (array $card): bool => ($card['location']['display'] ?? null) === $context['location']
        ));
    }
    if ($cards !== []) $context['recommendation_cards'] = $cards;
    $summary = climaAssistantValidateWeatherSummary($rawContext['weather_summary'] ?? null);
    if (isset($context['location']) && ($summary['location']['display'] ?? null) !== $context['location']) $summary = null;
    if ($summary !== null) $context['weather_summary'] = $summary;
    $reasons = climaAssistantSanitizeRecommendationReasons($rawContext['recommendation_reasons'] ?? null);
    if ($reasons !== []) $context['recommendation_reasons'] = $reasons;

    $assistantContext = $rawContext['assistant_context'] ?? null;
    if (is_array($assistantContext)) {
        $allowedIntents = ['current_weather', 'forecast', 'rain', 'clothing', 'outdoor', 'alerts'];
        $contextIntent = $assistantContext['context_intent'] ?? null;
        $location = $assistantContext['location'] ?? null;
        if (
            in_array($contextIntent, $allowedIntents, true) && is_array($location) &&
            climaAssistantIsBoundedText($location['city'] ?? null, 120) &&
            climaAssistantIsBoundedText($location['display'] ?? null, 180)
        ) {
            $safeLocation = ['city' => trim($location['city']), 'display' => trim($location['display'])];
            $nestedCards = climaAssistantSanitizeHistoricalCards($assistantContext['recommendation_cards'] ?? null);
            $nestedCards = array_values(array_filter(
                $nestedCards,
                static fn (array $card): bool =>
                    ($card['location']['city'] ?? null) === $safeLocation['city'] &&
                    ($card['location']['display'] ?? null) === $safeLocation['display']
            ));
            $safeAssistantContext = [
                'context_intent' => $contextIntent,
                'location' => $safeLocation,
                'recommendation_cards' => $nestedCards,
                'recommendation_reasons' => climaAssistantSanitizeRecommendationReasons($assistantContext['recommendation_reasons'] ?? null),
            ];
            if (isset($location['country']) && climaAssistantIsBoundedText($location['country'], 100)) $safeAssistantContext['location']['country'] = trim($location['country']);
            $dateContext = $assistantContext['date_context'] ?? null;
            if (
                is_array($dateContext) && !array_diff(array_keys($dateContext), ['type', 'date', 'label']) &&
                in_array($dateContext['type'] ?? null, ['current_observation', 'forecast'], true) &&
                (!array_key_exists('date', $dateContext) || climaAssistantIsIsoDate($dateContext['date']))
            ) {
                $safeAssistantContext['date_context'] = ['type' => $dateContext['type']];
                if (isset($dateContext['date'])) $safeAssistantContext['date_context']['date'] = $dateContext['date'];
                if (isset($dateContext['label']) && climaAssistantIsBoundedText($dateContext['label'], 40)) {
                    $label = trim($dateContext['label']);
                    $relativeLabels = ['today', 'tomorrow', 'the day after tomorrow'];
                    // A stored relative label can become stale, so context resolution uses the absolute date.
                    $keepLabel = !$forContextResolution;
                    if ($forContextResolution && ($dateContext['type'] ?? null) === 'forecast') {
                        $targetDate = DateTimeImmutable::createFromFormat(
                            '!Y-m-d',
                            (string) ($dateContext['date'] ?? ''),
                            new DateTimeZone('UTC')
                        );
                        $keepLabel = $targetDate !== false &&
                            !in_array(strtolower($label), $relativeLabels, true) &&
                            strcasecmp($label, $targetDate->format('l')) === 0;
                    }
                    if ($keepLabel) {
                        $safeAssistantContext['date_context']['label'] = $label;
                    }
                }
            }
            $nestedSummary = climaAssistantValidateWeatherSummary($assistantContext['weather_summary'] ?? null);
            if (
                ($nestedSummary['location']['city'] ?? null) !== $safeLocation['city'] ||
                ($nestedSummary['location']['display'] ?? null) !== $safeLocation['display']
            ) {
                $nestedSummary = null;
            }
            if ($nestedSummary !== null) $safeAssistantContext['weather_summary'] = $nestedSummary;
            $context['assistant_context'] = $safeAssistantContext;
        }
    }

    $encoded = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $encoded !== false && strlen($encoded) <= 32768 ? $context : null;
}

/** Add the same validated snapshot without replacing existing weather-context fields. */
function climaAssistantAddCardsToWeatherContext(array $weatherContext, array $validatedCards): array
{
    if ($validatedCards !== []) {
        $weatherContext['recommendation_cards'] = $validatedCards;
    }
    return $weatherContext;
}

/** Add cards to the API payload only when the validator accepted at least one card. */
function climaAssistantAddCardsToPayload(array $payload, array $validatedCards): array
{
    if ($validatedCards !== []) {
        $payload['recommendation_cards'] = $validatedCards;
    }
    return $payload;
}
