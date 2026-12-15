<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/config/openweather.php';

function climaOpenWeatherTestAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$fixtureKey = 'synthetic-openweather-key-for-tests';

climaOpenWeatherTestAssert(
    climaResolveOpenWeatherApiKey(['APP_ENV' => 'production'], $fixtureKey) === null,
    'Production must not fall back to a local configuration key.'
);
climaOpenWeatherTestAssert(
    climaResolveOpenWeatherApiKey(['RENDER' => 'true'], $fixtureKey) === null,
    'Render must require environment-based OpenWeather configuration.'
);
climaOpenWeatherTestAssert(
    climaResolveOpenWeatherApiKey(['APP_ENV' => 'production', 'CLIMA_OPENWEATHER_API_KEY' => $fixtureKey], null) === $fixtureKey,
    'A valid production environment key should be accepted.'
);
climaOpenWeatherTestAssert(
    climaResolveOpenWeatherApiKey(['APP_ENV' => 'production', 'CLIMA_OPENWEATHER_API_KEY' => ''], $fixtureKey) === null,
    'An explicitly empty production key must fail closed.'
);
climaOpenWeatherTestAssert(
    climaResolveOpenWeatherApiKey(['APP_ENV' => 'production', 'CLIMA_OPENWEATHER_API_KEY' => 'your_api_key_here'], null) === null,
    'The example placeholder must never be accepted as a key.'
);
climaOpenWeatherTestAssert(
    climaResolveOpenWeatherApiKey(['APP_ENV' => 'development', 'CLIMA_OPENWEATHER_API_KEY' => $fixtureKey], null) === $fixtureKey,
    'A provided local environment key should be accepted.'
);
climaOpenWeatherTestAssert(
    climaResolveOpenWeatherApiKey(['APP_ENV' => 'local'], $fixtureKey) === $fixtureKey,
    'Existing local PHP configuration remains a supported fallback.'
);
climaOpenWeatherTestAssert(
    climaResolveOpenWeatherApiKey(['APP_ENV' => 'staging'], $fixtureKey) === null,
    'Unknown and staging environments must not use a local fallback.'
);
climaOpenWeatherTestAssert(
    climaValidateOpenWeatherApiKey("synthetic\nkey") === null,
    'Control characters must be rejected.'
);
climaOpenWeatherTestAssert(
    climaValidateOpenWeatherApiKey(str_repeat('x', 513)) === null,
    'Oversized keys must be rejected.'
);

echo "OpenWeather configuration tests passed.\n";
