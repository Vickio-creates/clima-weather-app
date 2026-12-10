<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth_security.php';
require_once __DIR__ . '/../helpers/password_change.php';
require_once __DIR__ . '/../helpers/user.php';
require_once __DIR__ . '/../helpers/password_blocklist.php';
require_once __DIR__ . '/../config/dbconnection.php';

try {
    climaAuthValidateRequestMetadata($_SERVER);

    // Validate the session before rate limiting, while rate limiting still precedes password work.
    $userId = requireLoggedInUserId();
    $pdo = getPDO();
    climaAuthConsumePasswordChangeLimits($pdo);
    $data = climaAuthReadRequestBody();

    $currentPassword = $data['currentPassword'] ?? null;
    $newPassword = $data['newPassword'] ?? null;
    $confirmPassword = $data['confirmPassword'] ?? null;
    if (!is_string($currentPassword) || !is_string($newPassword) || !is_string($confirmPassword)) {
        jsonResponse(['error' => 'Please complete all password fields.'], 422);
    }

    if (strlen($currentPassword) > 1024 || strlen($newPassword) > 1024 || strlen($confirmPassword) > 1024) {
        jsonResponse(['error' => 'Password fields are too long.'], 422);
    }

    if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
        jsonResponse(['error' => 'Please complete all password fields.'], 422);
    }

    if ($newPassword !== $confirmPassword) {
        jsonResponse(['error' => 'The new passwords do not match.'], 422);
    }

    if (mb_strlen($newPassword, 'UTF-8') < 15) {
        jsonResponse(['error' => 'The new password must be at least 15 characters.'], 422);
    }

    $findUser = $pdo->prepare(
        'SELECT password_hash, session_version FROM users WHERE id = ? LIMIT 1'
    );
    $findUser->execute([$userId]);
    $user = $findUser->fetch(PDO::FETCH_ASSOC);

    if (!$user || !is_string($user['password_hash'] ?? null)) {
        jsonResponse(['error' => 'Your account could not be found. Please sign in again.'], 401);
    }

    $currentPasswordHash = $user['password_hash'];
    $sessionVersion = climaPositiveSessionInteger($user['session_version'] ?? null);
    if ($sessionVersion === null) {
        throw new RuntimeException('Account session metadata is unavailable.');
    }

    if (!password_verify($currentPassword, $currentPasswordHash)) {
        jsonResponse(['error' => 'The current password is incorrect.'], 422);
    }

    if (password_verify($newPassword, $currentPasswordHash)) {
        jsonResponse(['error' => 'Choose a new password different from your current password.'], 422);
    }

    // Keep the existing breached-password protection after abuse limits and current-password verification.
    if (climaPasswordIsCompromised($newPassword)) {
        jsonResponse([
            'error' => 'Choose a password that has not appeared in a known data breach.'
        ], 422);
    }

    $newPasswordHash = password_hash($newPassword, PASSWORD_ARGON2ID);
    if (!is_string($newPasswordHash)) {
        throw new RuntimeException('The password could not be secured.');
    }

    climaPersistPasswordChange($pdo, $userId, $currentPasswordHash, $sessionVersion, $newPasswordHash);

    jsonResponse(['message' => 'Password updated successfully.']);

} catch (ClimaPasswordBlocklistUnavailable $error) {
    climaAuthLogFailure('password_blocklist', $error);
    jsonResponse([
        'error' => 'Password security check is temporarily unavailable. Please try again shortly.'
    ], 503);

} catch (ClimaAuthRequestException $error) {
    if ($error->httpStatus === 405) {
        header('Allow: POST');
    }
    jsonResponse(['error' => $error->getMessage()], $error->httpStatus);

} catch (ClimaAuthProtectionException|ClimaApiProtectionException $error) {
    climaAuthLogFailure('password_protection', $error);
    jsonResponse(['error' => 'Password security is temporarily unavailable. Please try again.'], 503);

} catch (ClimaPasswordChangeConflictException $error) {
    climaAuthLogFailure('password_change_conflict', $error);
    jsonResponse(['error' => 'Your password could not be changed because the account changed. Please try again.'], 409);

} catch (Throwable $error) {
    climaAuthLogFailure('password_change', $error);
    jsonResponse(['error' => 'Could not change password. Please try again.'], 500);
}
