<?php

declare(strict_types=1);

/** Production-like runtimes must obtain OpenWeather credentials only from the environment. */
function climaOpenWeatherRequiresEnvironment(array $environment): bool
{
    $appEnvironment = strtolower(trim((string) ($environment['APP_ENV'] ?? '')));
    $renderEnvironment = strtolower(trim((string) ($environment['RENDER'] ?? '')));

    if ($renderEnvironment === 'true') {
        return true;
    }

    return !in_array($appEnvironment, ['', 'local', 'development', 'test'], true);
}

/** Reject empty or malformed values without including them in errors or logs. */
function climaValidateOpenWeatherApiKey(mixed $value): ?string
{
    if (!is_string($value)) {
        return null;
    }

    $key = trim($value);
    if (
        $key === '' || strlen($key) > 512 ||
        preg_match('/[\x00-\x1f\x7f]/', $key) === 1 ||
        strtolower($key) === 'your_api_key_here'
    ) {
        return null;
    }

    return $key;
}

/** Keep key selection testable while ensuring production never uses a local file fallback. */
function climaResolveOpenWeatherApiKey(array $environment, ?string $localKey): ?string
{
    if (array_key_exists('CLIMA_OPENWEATHER_API_KEY', $environment)) {
        return climaValidateOpenWeatherApiKey($environment['CLIMA_OPENWEATHER_API_KEY']);
    }

    if (climaOpenWeatherRequiresEnvironment($environment)) {
        return null;
    }

    return climaValidateOpenWeatherApiKey($localKey);
}

/** Load the runtime key; the ignored local PHP file is never consulted in production or on Render. */
function climaLoadOpenWeatherApiKey(): ?string
{
    $environment = [];
    foreach (['APP_ENV', 'RENDER', 'CLIMA_OPENWEATHER_API_KEY'] as $name) {
        $value = getenv($name);
        if ($value !== false) {
            $environment[$name] = $value;
        }
    }

    if (array_key_exists('CLIMA_OPENWEATHER_API_KEY', $environment) || climaOpenWeatherRequiresEnvironment($environment)) {
        return climaResolveOpenWeatherApiKey($environment, null);
    }

    $localKey = null;
    $configPath = dirname(__DIR__, 2) . '/config.php';
    if (is_file($configPath)) {
        require_once $configPath;
        if (defined('OPENWEATHER_API_KEY')) {
            $localKey = OPENWEATHER_API_KEY;
        }
    }

    return climaResolveOpenWeatherApiKey($environment, $localKey);
}
