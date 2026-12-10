<?php

declare(strict_types=1);

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth_security.php';
require_once __DIR__ . '/../helpers/user.php';
require_once __DIR__ . '/../config/dbconnection.php';

try {
    climaAuthValidateRequestMetadata($_SERVER);
    // Count each same-origin sign-in request before parsing or looking up an account.
    $pdo = climaAuthGetLoginRateLimitedPdo();
    $data = climaAuthReadRequestBody();

    $email = $data['email'] ?? null;
    $password = $data['password'] ?? null;
    if (!is_string($email) || !is_string($password)) {
        jsonResponse(['error' => 'Email or password is incorrect.'], 422);
    }

    $email = strtolower(trim($email));

    if (strlen($email) > 190 || strlen($password) > 1024 || !filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        jsonResponse(['error' => 'Email or password is incorrect.'], 422);
    }

    // Apply account-and-IP plus distributed-account limits before password hashing.
    climaAuthConsumeLoginAccountLimits($pdo, $email);

    $stmt = $pdo->prepare(
        'SELECT id, password_hash, session_version
         FROM users
         WHERE email = ?
         LIMIT 1'
    );
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    $storedHash = $user && is_string($user['password_hash'] ?? null)
        ? $user['password_hash']
        : null;
    $passwordMatches = climaLoginPasswordMatches($password, $storedHash);

    if (!$user || !$passwordMatches) {
        jsonResponse(['error' => 'Email or password is incorrect.'], 401);
    }

    // Successful authentication does not erase the shared IP or account windows.
    startClimaSession();
    climaAuthRegenerateSessionId();
    $sessionVersion = filter_var($user['session_version'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    if ($sessionVersion === false) {
        throw new RuntimeException('Authenticated account session metadata is unavailable.');
    }
    climaInitializeAuthenticatedSession((int) $user['id'], $sessionVersion);

    jsonResponse([
        'message' => 'Login successful.',
        'user' => fetchUserPayload($pdo, (int) $user['id']),
    ]);
} catch (Throwable $error) {
    if ($error instanceof ClimaAuthRequestException) {
        if ($error->httpStatus === 405) {
            header('Allow: POST');
        }
        jsonResponse(['error' => $error->getMessage()], $error->httpStatus);
    }

    if ($error instanceof ClimaAuthProtectionException) {
        climaAuthLogFailure('login_protection', $error);
        jsonResponse(['error' => 'Sign-in protection is temporarily unavailable. Please try again.'], 503);
    }

    if ($error instanceof ClimaApiProtectionException) {
        climaAuthLogFailure('login_configuration', $error);
        jsonResponse(['error' => 'Sign-in protection is temporarily unavailable. Please try again.'], 503);
    }

    climaAuthLogFailure('login', $error);
    jsonResponse(['error' => 'Could not sign in. Please try again.'], 500);
}
