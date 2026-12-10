<?php

declare(strict_types=1);

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth_security.php';
require_once __DIR__ . '/../helpers/user.php';
require_once __DIR__ . '/../config/dbconnection.php';


try {
    climaAuthValidateRequestMetadata($_SERVER, 'GET');
    startClimaSession();

    // Session checks do not count as user activity, so polling cannot keep a session alive.
    try {
        $userId = climaValidateAuthenticatedSession(null, false);
    } catch (ClimaSessionRejectedException) {
        jsonResponse(['authenticated' => false, 'error' => 'No active session.'], 401);
    } catch (ClimaSessionUnavailableException $error) {
        climaAuthLogFailure('session_verification', $error);
        jsonResponse(['error' => 'Session verification is temporarily unavailable. Please try again.'], 503);
    }

    $pdo = getPDO();
    $user = fetchUserPayload($pdo, $userId);

    if (!$user) {
        destroyClimaSession();
        jsonResponse(['authenticated' => false, 'error' => 'User not found.'], 401);
    }

    jsonResponse(['authenticated' => true, 'user' => $user]);
} catch (ClimaAuthRequestException $error) {
    if ($error->httpStatus === 405) {
        header('Allow: GET');
    }
    jsonResponse(['error' => $error->getMessage()], $error->httpStatus);
} catch (ClimaApiProtectionException $error) {
    climaAuthLogFailure('session_configuration', $error);
    jsonResponse(['error' => 'Session security is temporarily unavailable. Please try again.'], 503);
} catch (Throwable $error) {
    climaAuthLogFailure('session', $error);
    jsonResponse(['error' => 'Session verification is temporarily unavailable. Please try again.'], 503);
}
