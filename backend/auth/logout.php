<?php

declare(strict_types=1);

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth_security.php';

try {
    climaAuthValidateRequestMetadata($_SERVER);
    $data = climaAuthReadRequestBody();
    if ($data !== []) {
        throw new ClimaAuthRequestException('Logout does not accept additional fields.', 422);
    }

    startClimaSession();
    destroyClimaSession();
    jsonResponse(['message' => 'Logged out successfully.']);
} catch (ClimaAuthRequestException $error) {
    if ($error->httpStatus === 405) {
        header('Allow: POST');
    }
    jsonResponse(['error' => $error->getMessage()], $error->httpStatus);
} catch (ClimaApiProtectionException $error) {
    climaAuthLogFailure('logout_configuration', $error);
    jsonResponse(['error' => 'Session security is temporarily unavailable. Please try again.'], 503);
} catch (Throwable $error) {
    climaAuthLogFailure('logout', $error);
    jsonResponse(['error' => 'Could not log out. Please try again.'], 500);
}
