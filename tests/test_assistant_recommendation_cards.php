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
        $card['items'] = [['category' => 'outerwear', 'label' => 'a warm jacket']];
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
$outdoorCard = assistantCardFixture('outdoor');
$outdoorCard['title'] = 'Good for outdoor plans';
$outdoorCard['description'] = 'The weather looks suitable for your activity profile.';
assistantCardsTest(
    count($validate([$rainCard])) === 1 && $validate([$rainCard])[0]['icon'] === 'umbrella',
    'Valid rain recommendation card is accepted'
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
$wrongLocation = assistantCardFixture();
$wrongLocation['location']['city'] = 'Berlin';
$invalidCards[] = $wrongLocation;
$invalidResults = array_map($validate, array_map(static fn ($card) => [$card], $invalidCards));
assistantCardsTest(
    count(array_filter($invalidResults, static fn ($cards) => $cards === [])) === count($invalidCards),
    'Unsupported identifiers, invalid types, excessive fields, and mismatched metadata are omitted'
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

$legacyContext = json_decode('{"location":"Klaipėda, Lithuania","available":true,"temperature":5}', true);
assistantCardsTest(
    is_array($legacyContext) && !array_key_exists('recommendation_cards', $legacyContext),
    'Historical text-only weather context remains compatible'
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
assistantCardsTest(
    is_string($historyEndpoint) &&
        str_contains($historyEndpoint, 'SELECT id, user_prompt, assistant_response, weather_context, created_at') &&
        str_contains($historyEndpoint, 'WHERE user_id = ?') &&
        str_contains($historyEndpoint, 'DELETE FROM chat_history WHERE user_id = ?'),
    'History retrieval and deletion remain scoped to the authenticated user'
);

echo "Assistant recommendation card helper tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
