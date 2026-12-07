<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/user.php';
require_once __DIR__ . '/../helpers/recommendation_weather.php';
require_once __DIR__ . '/../helpers/api_rate_limits.php';
require_once __DIR__ . '/../config/dbconnection.php';

/** Execute one authenticated recommendation request using trusted cached weather. */
function climaHandleRecommendationRequest(): void
{
    try {
        climaRecommendationValidateRequestMetadata($_SERVER);
        startClimaSession();
        $userId = requireLoggedInUserId();
        $request = climaRecommendationDecodeRequest(climaRecommendationReadRequestBody());

        // Consume limits before profile, cache, or Python work to protect server resources.
        try {
            $identity = climaResolveRequestIdentity();
            $protectionPdo = climaGetProtectionPdo();
            $rules = climaRateLimitRulesForRequest('recommendations', $identity);
            if (!climaRateLimitConsume($protectionPdo, $rules)) {
                throw new ClimaRecommendationRequestException(
                    'Too many recommendation requests. Please try again later.',
                    429
                );
            }
        } catch (ClimaRecommendationRequestException $error) {
            throw $error;
        } catch (Throwable) {
            // A missing HMAC key or unavailable rate-limit storage must fail closed.
            throw new ClimaRecommendationProtectionException();
        }

        $user = fetchUserPayload($protectionPdo, $userId);
        if (!$user) {
            throw new ClimaRecommendationRequestException('User profile could not be loaded.', 404);
        }

        $location = $request['source'] === 'profile'
            ? climaRecommendationResolveProfileLocation($user)
            : $request;

        // This lookup shares api.php's cache identity and expiry checks. It never calls OpenWeather.
        $weather = climaRecommendationReadCachedWeather(
            static fn (string $cacheType, string $cacheKey): ?array => climaWeatherCacheGet($protectionPdo, $cacheKey),
            $location
        );
        $pythonPayload = climaRecommendationBuildPythonPayload($weather, $user);
        $recommendations = climaRecommendationRunPython($pythonPayload);

        jsonResponse([
            'message' => 'Recommendations generated successfully.',
            'recommendations' => $recommendations,
        ]);
    } catch (ClimaRecommendationRequestException $error) {
        jsonResponse(['error' => $error->getMessage()], $error->httpStatus);
    } catch (ClimaRecommendationWeatherUnavailableException) {
        jsonResponse([
            'error' => 'Weather data is temporarily unavailable. Refresh weather and try again.',
        ], 503);
    } catch (ClimaRecommendationPythonException $error) {
        error_log('Recommendation engine unavailable (' . get_class($error) . ').');
        jsonResponse(['error' => 'Personalized recommendations are temporarily unavailable.'], 503);
    } catch (ClimaRecommendationProtectionException) {
        error_log('Recommendation protection infrastructure is unavailable.');
        jsonResponse(['error' => 'Recommendation service is temporarily unavailable.'], 503);
    } catch (ClimaApiProtectionException) {
        error_log('Recommendation cache or protection storage is unavailable.');
        jsonResponse(['error' => 'Recommendation service is temporarily unavailable.'], 503);
    } catch (Throwable $error) {
        // Keep private exception details out of the browser and operational logs.
        error_log('Recommendation generation failed (' . get_class($error) . ').');
        jsonResponse(['error' => 'Recommendations could not be generated right now.'], 500);
    }
}

final class ClimaRecommendationProtectionException extends RuntimeException
{
}

if (!defined('CLIMA_RECOMMENDATION_ENDPOINT_TESTING')) {
    climaHandleRecommendationRequest();
}
