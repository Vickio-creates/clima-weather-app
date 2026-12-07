<?php

declare(strict_types=1);

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/user.php';
require_once __DIR__ . '/../helpers/profile_update.php';
require_once __DIR__ . '/../config/dbconnection.php';

try {
    // Verify the browser request before accepting an authenticated state change.
    climaProfileValidateRequestMetadata($_SERVER);
    $userId = requireLoggedInUserId();
    $data = climaProfileReadRequestBody();
    $values = climaProfileValidateUpdateData($data);

    $pdo = getPDO();
    $updatedUser = climaProfilePersistUpdate($pdo, $userId, $values);

    jsonResponse([
        'message' => 'Profile updated successfully.',
        'user' => $updatedUser,
    ]);
} catch (ClimaProfileUpdateException $error) {
    jsonResponse(['error' => $error->getMessage()], $error->httpStatus);
} catch (Throwable $error) {
    // Keep implementation and database details in the server, not the browser response.
    error_log('Profile update failed.');
    jsonResponse(['error' => 'Could not update your profile. Please try again.'], 500);
}
