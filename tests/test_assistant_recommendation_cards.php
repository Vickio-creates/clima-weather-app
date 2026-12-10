<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/assistant_recommendation_cards.php';

$passed = 0;
$failed = 0;

function assistantCardsTest(bool $condition, string $name): void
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

function assistantCardFixture(string $category = 'clothing', string $dateType = 'current_observation'): array
{
    $icons = ['clothing' => 'shirt', 'rain' => 'umbrella', 'outdoor' => 'trees'];
    $card = [
        'category' => $category,
        'title' => 'Extra warmth recommended',
        'description' => 'Based on your cold sensitivity, an extra layer may feel more comfortable.',
        'icon' => $icons[$category] ?? 'shirt',
        'location' => [
            'city' => 'Klaipėda',
            'display' => 'Klaipėda, Lithuania',
        ],
        'date_context' => $dateType === 'forecast'
            ? ['type' => 'forecast', 'date' => '2026-12-06', 'label' => 'tomorrow']
            : ['type' => 'current_observation', 'date' => '2026-12-05', 'label' => 'today'],
    ];
    if ($category === 'clothing') {
        $card['reason'] = 'The temperature is 5°C and your profile notes cold sensitivity.';
        $card['items'] = [['category' => 'outerwear', 'label' => 'a warm jacket', 'visual_id' => 'warm_jacket']];
    }
    return $card;
}

$city = 'Klaipėda';
$display = 'Klaipėda, Lithuania';
$localDate = '2026-12-05';
$forecast = [
    ['date' => '2026-12-06', 'temp' => 9],
    ['date' => '2026-12-07', 'temp' => 10],
];
$validate = static fn ($cards): array => climaAssistantValidateRecommendationCards(
    $cards,
    $city,
    $display,
    true,
    $localDate,
    $forecast
);

$currentClothing = $validate([assistantCardFixture()]);
assistantCardsTest(
    count($currentClothing) === 1 &&
        $currentClothing[0]['category'] === 'clothing' &&
        $currentClothing[0]['items'][0]['label'] === 'a warm jacket' &&
        $currentClothing[0]['items'][0]['visual_id'] === 'warm_jacket' &&
        $currentClothing[0]['date_context']['type'] === 'current_observation',
    'Valid current clothing card and structured items are accepted'
);
assistantCardsTest(
    climaAssistantValidateRecommendationCards(
        [assistantCardFixture()], $city, $display, false, $localDate, $forecast
    ) === [],
    'Current-observation cards are rejected when trusted current weather is unavailable'
);

$futureClothing = $validate([assistantCardFixture('clothing', 'forecast')]);
assistantCardsTest(
    count($futureClothing) === 1 &&
        $futureClothing[0]['date_context']['date'] === '2026-12-06' &&
        $futureClothing[0]['date_context']['label'] === 'tomorrow',
    'Valid future clothing card retains its exact forecast date'
);

$rainCard = assistantCardFixture('rain', 'forecast');
$rainCard['title'] = 'Rain focus active';
$rainCard['description'] = 'With Rain Alerts in your saved preferences, carrying an umbrella may be useful.';
$rainCard['items'] = [['category' => 'accessory', 'label' => 'an umbrella', 'visual_id' => 'umbrella']];
$outdoorCard = assistantCardFixture('outdoor');
$outdoorCard['title'] = 'Good for outdoor plans';
$outdoorCard['description'] = 'The weather looks suitable for your activity profile.';
assistantCardsTest(
    count($validate([$rainCard])) === 1 &&
        $validate([$rainCard])[0]['icon'] === 'umbrella' &&
        $validate([$rainCard])[0]['items'][0]['visual_id'] === 'umbrella',
    'Valid rain recommendation and accessory visual identifier are accepted'
);
assistantCardsTest(
    count($validate([$outdoorCard])) === 1 && $validate([$outdoorCard])[0]['icon'] === 'trees',
    'Valid outdoor recommendation card is accepted'
);

$withoutOptionalFields = assistantCardFixture();
unset($withoutOptionalFields['reason'], $withoutOptionalFields['items']);
assistantCardsTest(
    count($validate([$withoutOptionalFields])) === 1 &&
        !array_key_exists('reason', $validate([$withoutOptionalFields])[0]) &&
        !array_key_exists('items', $validate([$withoutOptionalFields])[0]),
    'Optional reason and clothing items may be absent without fabricated replacements'
);
$legacyItemCard = assistantCardFixture();
unset($legacyItemCard['items'][0]['visual_id']);
assistantCardsTest(
    count($validate([$legacyItemCard])) === 1 &&
        !array_key_exists('visual_id', $validate([$legacyItemCard])[0]['items'][0]),
    'Legacy text-only recommendation items remain valid without a visual identifier'
);
assistantCardsTest($validate(null) === [] && $validate([]) === [], 'Missing or empty card output remains optional');

$invalidCards = [];
$badCategory = assistantCardFixture();
$badCategory['category'] = 'medical';
$invalidCards[] = $badCategory;
$badIcon = assistantCardFixture('rain');
$badIcon['icon'] = 'alert-triangle';
$invalidCards[] = $badIcon;
$badTitle = assistantCardFixture();
$badTitle['title'] = ['not', 'text'];
$invalidCards[] = $badTitle;
$badDescription = assistantCardFixture();
$badDescription['description'] = str_repeat('x', 501);
$invalidCards[] = $badDescription;
$badReason = assistantCardFixture();
$badReason['reason'] = 7;
$invalidCards[] = $badReason;
$badLocation = assistantCardFixture();
$badLocation['location'] = 'Klaipėda';
$invalidCards[] = $badLocation;
$badDate = assistantCardFixture('clothing', 'forecast');
$badDate['date_context']['date'] = '2026-02-30';
$invalidCards[] = $badDate;
$unsupportedForecastDate = assistantCardFixture('clothing', 'forecast');
$unsupportedForecastDate['date_context']['date'] = '2026-12-10';
$invalidCards[] = $unsupportedForecastDate;
$wrongLabel = assistantCardFixture('clothing', 'forecast');
$wrongLabel['date_context']['label'] = 'Friday';
$invalidCards[] = $wrongLabel;
$badItem = assistantCardFixture();
$badItem['items'][0]['category'] = 'unknown';
$invalidCards[] = $badItem;
$arbitraryImageUrl = assistantCardFixture();
$arbitraryImageUrl['items'][0]['image_url'] = 'https://example.invalid/photo.webp';
$invalidCards[] = $arbitraryImageUrl;
$wrongLocation = assistantCardFixture();
$wrongLocation['location']['city'] = 'Berlin';
$invalidCards[] = $wrongLocation;
$invalidResults = array_map($validate, array_map(static fn ($card) => [$card], $invalidCards));
assistantCardsTest(
    count(array_filter($invalidResults, static fn ($cards) => $cards === [])) === count($invalidCards),
    'Unsupported identifiers, invalid types, excessive fields, and mismatched metadata are omitted'
);

$invalidVisualId = assistantCardFixture();
$invalidVisualId['items'][0]['visual_id'] = '../../private/file.webp';
$sanitizedVisual = $validate([$invalidVisualId]);
assistantCardsTest(
    count($sanitizedVisual) === 1 &&
        !array_key_exists('visual_id', $sanitizedVisual[0]['items'][0]) &&
        $sanitizedVisual[0]['items'][0]['label'] === 'a warm jacket',
    'Unsupported visual identifiers are removed while safe recommendation text is preserved'
);
$mismatchedVisualId = assistantCardFixture();
$mismatchedVisualId['items'][0]['visual_id'] = 'umbrella';
$sanitizedMismatch = $validate([$mismatchedVisualId]);
assistantCardsTest(
    count($sanitizedMismatch) === 1 &&
        !array_key_exists('visual_id', $sanitizedMismatch[0]['items'][0]),
    'A visual identifier for a different item category is discarded'
);

$wrongCountry = assistantCardFixture();
$wrongCountry['location']['country'] = 'France';
assistantCardsTest($validate([$wrongCountry]) === [], 'Country metadata must agree with the resolved display location');

$tooManyCards = $validate([
    assistantCardFixture(), assistantCardFixture('rain'), assistantCardFixture('outdoor'), assistantCardFixture(),
]);
assistantCardsTest($tooManyCards === [], 'Oversized card counts are omitted as a bounded set');

$validRainCurrent = assistantCardFixture('rain');
$validRainCurrent['title'] = 'Umbrella not needed now';
$validRainCurrent['description'] = 'Current conditions do not strongly indicate rain.';
$malformedResponseCards = array_merge($currentClothing, [$badIcon]);
$validatedForResponse = climaAssistantValidateRecommendationCards(
    $malformedResponseCards,
    $city,
    $display,
    true,
    $localDate,
    $forecast
);
$reply = 'It is 5°C today; consider a warm jacket.';
$response = climaAssistantAddCardsToPayload(
    ['success' => true, 'reply' => $reply],
    $validatedForResponse
);
assistantCardsTest(
    $response['reply'] === $reply && count($response['recommendation_cards']) === 1,
    'Malformed card data is discarded without invalidating a valid conversational reply'
);
assistantCardsTest(
    climaAssistantAddCardsToPayload(['success' => true, 'reply' => $reply], []) ===
        ['success' => true, 'reply' => $reply],
    'Successful text-only responses keep their original response contract'
);

$existingWeatherContext = [
    'location' => $display,
    'available' => true,
    'temperature' => 5,
    'condition' => 'Clouds',
];
$savedContext = climaAssistantAddCardsToWeatherContext($existingWeatherContext, $currentClothing);
$responseWithCards = climaAssistantAddCardsToPayload(
    ['success' => true, 'reply' => 'The weather is cool today.'],
    $currentClothing
);
$decodedContext = json_decode(
    json_encode($savedContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    true
);
assistantCardsTest(
    $decodedContext['location'] === $display &&
        $decodedContext['temperature'] === 5 &&
        $decodedContext['condition'] === 'Clouds' &&
        $decodedContext['recommendation_cards'] === $responseWithCards['recommendation_cards'],
    'The exact validated card snapshot is persisted and decoded alongside existing weather context'
);
$historicalCards = climaAssistantSanitizeHistoricalCards($decodedContext['recommendation_cards']);
assistantCardsTest(
    count($historicalCards) === 1 &&
        $historicalCards[0]['items'][0]['visual_id'] === 'warm_jacket' &&
        $historicalCards[0]['location']['display'] === $display &&
        $historicalCards[0]['date_context']['date'] === $localDate,
    'Historical sanitization preserves the visual identifier and absolute location/date snapshot'
);

$currentWeatherSource = [
    'available' => true,
    'temperature' => 0,
    'feelsLike' => -1.5,
    'description' => 'mist',
    'condition' => 'Mist',
    'windSpeed' => 0,
    'humidity' => 97,
];
$currentSummaryRaw = [
    'type' => 'current_observation',
    'location' => ['city' => $city, 'display' => $display],
    'date' => $localDate,
    'measurements' => [
        ['type' => 'temperature', 'value' => 0],
        ['type' => 'feels_like', 'value' => -1.5],
        ['type' => 'condition', 'value' => 'Mist'],
        ['type' => 'wind_speed', 'value' => 0],
        ['type' => 'humidity', 'value' => 97],
    ],
];
$currentSummary = climaAssistantValidateWeatherSummary(
    $currentSummaryRaw,
    $city,
    $display,
    $currentWeatherSource,
    $localDate,
    $forecast,
    true
);
assistantCardsTest(
    is_array($currentSummary) &&
        $currentSummary['measurements'][0]['value'] === 0.0 &&
        $currentSummary['measurements'][1]['value'] === -1.5 &&
        $currentSummary['measurements'][2]['icon'] === 'cloud-fog' &&
        $currentSummary['measurements'][3]['icon'] === 'wind',
    'Current weather summaries preserve valid zero and negative measurements and use fixed condition icons'
);

$forecastSource = [[
    'date' => '2026-12-06',
    'temp' => 0,
    'highTemp' => 2,
    'lowTemp' => -2,
    'condition' => 'Snow',
    'description' => 'light snow',
    'pop' => 35,
    'coverage' => 'partial',
]];
$forecastSummaryRaw = [
    'type' => 'forecast',
    'location' => ['city' => $city, 'display' => $display],
    'records' => [[
        'date' => '2026-12-06',
        'coverage' => 'partial',
        'measurements' => [
            ['type' => 'temperature_low', 'value' => -2],
            ['type' => 'temperature_high', 'value' => 2],
            ['type' => 'condition', 'value' => 'light snow'],
            ['type' => 'precipitation_probability', 'value' => 35],
            ['type' => 'temperature', 'value' => 0],
        ],
    ]],
];
$forecastSummary = climaAssistantValidateWeatherSummary(
    $forecastSummaryRaw,
    $city,
    $display,
    $currentWeatherSource,
    $localDate,
    $forecastSource,
    true
);
assistantCardsTest(
    is_array($forecastSummary) &&
        $forecastSummary['records'][0]['date'] === '2026-12-06' &&
        $forecastSummary['records'][0]['coverage'] === 'partial' &&
        $forecastSummary['records'][0]['measurements'][2]['icon'] === 'cloud-snow' &&
        $forecastSummary['records'][0]['measurements'][3]['label'] === 'Precipitation chance' &&
        $forecastSummary['records'][0]['measurements'][4]['label'] === 'Representative temperature' &&
        $forecastSummary['records'][0]['measurements'][4]['value'] === 0.0,
    'Forecast summaries bind to an exact record, preserve coverage and label the representative temperature'
);
$missingCoverageSummary = $forecastSummaryRaw;
unset($missingCoverageSummary['records'][0]['coverage']);
assistantCardsTest(
    climaAssistantValidateWeatherSummary(
        $missingCoverageSummary, $city, $display, $currentWeatherSource, $localDate, $forecastSource, true
    ) === null,
    'A live forecast summary cannot omit its trusted partial-coverage marker'
);
$historicalForecastSummary = climaAssistantValidateWeatherSummary($forecastSummary, $city, $display);
assistantCardsTest(
    is_array($historicalForecastSummary) &&
        $historicalForecastSummary['records'][0]['coverage'] === 'partial' &&
        $historicalForecastSummary['records'][0]['measurements'][4]['label'] === 'Representative temperature',
    'Historical forecast sanitization preserves the exact coverage and representative label snapshot'
);
$mismatchedSummary = $currentSummaryRaw;
$mismatchedSummary['measurements'][0]['value'] = 7;
assistantCardsTest(
    climaAssistantValidateWeatherSummary($mismatchedSummary, $city, $display, $currentWeatherSource, $localDate, $forecast, true) === null,
    'Summary values that differ from trusted weather data are rejected'
);
$mismatchedConditionSummary = $currentSummaryRaw;
$mismatchedConditionSummary['measurements'][2]['value'] = 'Rain';
assistantCardsTest(
    climaAssistantValidateWeatherSummary($mismatchedConditionSummary, $city, $display, $currentWeatherSource, $localDate, $forecast, true) === null,
    'Condition summaries must match one of the trusted observation labels'
);
$unsupportedSummary = $currentSummaryRaw;
$unsupportedSummary['measurements'][] = ['type' => 'rain_probability', 'value' => 50];
assistantCardsTest(
    climaAssistantValidateWeatherSummary($unsupportedSummary, $city, $display, $currentWeatherSource, $localDate, $forecast, true) === null,
    'Unsupported measurement types are rejected'
);

$savedSummaryContext = climaAssistantSanitizeHistoricalWeatherContext([
    'location' => $display,
    'available' => true,
    'temperature' => 0,
    'condition' => 'Mist',
    'weather_summary' => $currentSummary,
    'assistant_context' => [
        'context_intent' => 'clothing',
        'location' => ['city' => $city, 'display' => $display],
        'date_context' => ['type' => 'current_observation', 'date' => $localDate],
        'weather_summary' => $currentSummary,
        'recommendation_cards' => $currentClothing,
        'recommendation_reasons' => [
            'clothing' => ['reason' => 'The measured temperature was 0°C.', 'profile_reason' => 'Cold sensitivity was considered.'],
        ],
    ],
]);
assistantCardsTest(
    is_array($savedSummaryContext) &&
        $savedSummaryContext['temperature'] === 0.0 &&
        $savedSummaryContext['weather_summary'] === $currentSummary &&
        $savedSummaryContext['assistant_context']['weather_summary']['measurements'][1]['value'] === -1.5 &&
        $savedSummaryContext['assistant_context']['recommendation_cards'][0]['category'] === 'clothing' &&
        $savedSummaryContext['assistant_context']['recommendation_reasons']['clothing']['profile_reason'] === 'Cold sensitivity was considered.',
    'Historical context retains bounded measurements, validated card snapshots, and original reasons'
);

$crossLocationHistory = climaAssistantSanitizeHistoricalWeatherContext([
    'location' => 'Berlin, Germany',
    'recommendation_cards' => $currentClothing,
    'weather_summary' => $currentSummary,
    'assistant_context' => [
        'context_intent' => 'clothing',
        'location' => ['city' => 'Berlin', 'display' => 'Berlin, Germany'],
        'weather_summary' => $currentSummary,
        'recommendation_cards' => $currentClothing,
    ],
]);
assistantCardsTest(
    is_array($crossLocationHistory) &&
        !array_key_exists('recommendation_cards', $crossLocationHistory) &&
        !array_key_exists('weather_summary', $crossLocationHistory) &&
        $crossLocationHistory['assistant_context']['recommendation_cards'] === [] &&
        !array_key_exists('weather_summary', $crossLocationHistory['assistant_context']),
    'Historical cards and summaries are removed when their location differs from the saved exchange'
);

$staleRelativeContext = climaAssistantSanitizeHistoricalWeatherContext([
    'assistant_context' => [
        'context_intent' => 'clothing',
        'location' => ['city' => $city, 'display' => $display],
        'date_context' => ['type' => 'forecast', 'date' => '2026-12-06', 'label' => 'tomorrow'],
        'weather_summary' => $forecastSummary,
    ],
], true);
$weekdayContext = climaAssistantSanitizeHistoricalWeatherContext([
    'assistant_context' => [
        'context_intent' => 'clothing',
        'location' => ['city' => $city, 'display' => $display],
        'date_context' => ['type' => 'forecast', 'date' => '2026-12-06', 'label' => 'Sunday'],
        'weather_summary' => $forecastSummary,
    ],
], true);
assistantCardsTest(
    is_array($staleRelativeContext) &&
        $staleRelativeContext['assistant_context']['date_context']['date'] === '2026-12-06' &&
        !array_key_exists('label', $staleRelativeContext['assistant_context']['date_context']) &&
        ($weekdayContext['assistant_context']['date_context']['label'] ?? null) === 'Sunday',
    'Historical context keeps absolute dates, removes stale relative labels, and retains a matching weekday'
);

$legacyContext = climaAssistantSanitizeHistoricalWeatherContext(
    json_decode('{"location":"Klaipėda, Lithuania","available":true,"temperature":5}', true)
);
assistantCardsTest(
    is_array($legacyContext) &&
        $legacyContext['location'] === 'Klaipėda, Lithuania' &&
        $legacyContext['temperature'] === 5.0 &&
        !array_key_exists('recommendation_cards', $legacyContext),
    'Historical text-only weather context remains compatible after server-side sanitization'
);

$malformedHistorySummary = $currentSummaryRaw;
$malformedHistorySummary['measurements'][0]['value'] = ['not', 'numeric'];
$sanitizedMalformedContext = climaAssistantSanitizeHistoricalWeatherContext([
    'location' => $display,
    'weather_summary' => $malformedHistorySummary,
]);
assistantCardsTest(
    is_array($sanitizedMalformedContext) && !array_key_exists('weather_summary', $sanitizedMalformedContext),
    'Malformed historical summaries are omitted before the history response is built'
);

$preserved = climaAssistantAddCardsToWeatherContext(
    ['location' => $display, 'existing_field' => 'keep this', 'recommendation_cards' => ['old snapshot']],
    []
);
assistantCardsTest(
    $preserved['existing_field'] === 'keep this' && $preserved['recommendation_cards'] === ['old snapshot'],
    'Adding no new cards does not remove existing weather-context fields'
);

$historyEndpoint = file_get_contents(__DIR__ . '/../backend/assistant/history.php');
$historyHelper = file_get_contents(__DIR__ . '/../backend/helpers/assistant_history.php');
assistantCardsTest(
    is_string($historyEndpoint) &&
        str_contains($historyEndpoint, 'SELECT id, user_prompt, assistant_response, weather_context, created_at') &&
        str_contains($historyEndpoint, 'climaAssistantSanitizeHistoricalWeatherContext($decoded, true)') &&
        str_contains($historyEndpoint, 'WHERE user_id = ?') &&
        str_contains($historyEndpoint, 'climaAssistantDeleteHistory($pdo, $userId)') &&
        is_string($historyHelper) &&
        str_contains($historyHelper, 'DELETE FROM chat_history WHERE user_id = ?'),
    'History retrieval and deletion remain scoped to the authenticated user'
);

echo "Assistant recommendation card helper tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
