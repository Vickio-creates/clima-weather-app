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
            if ($category !== 'clothing' || !is_array($card['items']) || !climaAssistantIsList($card['items']) || count($card['items']) > 8) {
                continue;
            }
            $items = [];
            $invalidItem = false;
            foreach ($card['items'] as $item) {
                if (
                    !is_array($item) ||
                    array_diff(array_keys($item), ['category', 'label']) ||
                    !isset($item['category'], $item['label']) ||
                    !is_string($item['category']) ||
                    !in_array($item['category'], $clothingItemCategories, true) ||
                    !climaAssistantIsBoundedText($item['label'], 180)
                ) {
                    $invalidItem = true;
                    break;
                }
                $items[] = [
                    'category' => $item['category'],
                    'label' => trim($item['label']),
                ];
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
