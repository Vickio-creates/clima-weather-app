<?php

declare(strict_types=1);

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth_security.php';
require_once __DIR__ . '/../helpers/onboarding_location.php';
require_once __DIR__ . '/../config/dbconnection.php';

try {
    // The detected location is user data, so accept only bounded same-origin JSON writes.
    climaAuthValidateRequestMetadata($_SERVER);

    // The account ID comes only from the authenticated PHP session.
    $userId = requireLoggedInUserId();
    $data = climaAuthReadRequestBody();

    $location = climaValidateOnboardingLocation($data);

    $pdo = getPDO();
    climaPersistOnboardingLocation($pdo, $userId, $location);

    jsonResponse([
        'success' => true,
        'message' => 'Location saved successfully.',
    ]);
} catch (ClimaAuthRequestException $error) {
    jsonResponse(['error' => $error->getMessage()], $error->httpStatus);
} catch (ClimaOnboardingLocationException $error) {
    jsonResponse(['error' => $error->getMessage()], $error->httpStatus);
} catch (Throwable $error) {
    climaAuthLogFailure('onboarding_location', $error);
    jsonResponse([
        'error' => 'Could not save your location. Please try again.',
    ], 500);
}
