<?php

declare(strict_types=1);

/** Use the cached provider city for display without using it to rebuild a weather request. */
function climaCanonicalizeWeatherLocation(string $requestCity, string $display, $canonicalCity): array
{
    $city = is_string($canonicalCity) ? trim($canonicalCity) : '';
    if (
        $city === '' || strlen($city) > 360 ||
        !preg_match('/^[\p{L}\p{M}\p{Zs}.\'’‘\p{Pd}]+$/u', $city)
    ) {
        return ['city' => $requestCity, 'display' => $display];
    }

    $displayParts = explode(',', $display, 2);
    $displayCity = trim($displayParts[0]);
    $fold = static fn (string $value): string => function_exists('mb_strtolower')
        ? mb_strtolower($value, 'UTF-8')
        : strtolower($value);
    $displayMatches = $displayCity !== '' && (
        $fold($displayCity) === $fold($requestCity) ||
        $fold($displayCity) === $fold($city)
    );

    // Keep an existing country suffix only when its city label refers to this request or cached result.
    $suffix = $displayMatches && isset($displayParts[1]) ? trim($displayParts[1]) : '';
    $canonicalDisplay = $suffix === '' ? $city : $city . ', ' . $suffix;

    return ['city' => $city, 'display' => $canonicalDisplay];
}
