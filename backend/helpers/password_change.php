<?php

declare(strict_types=1);

require_once __DIR__ . '/response.php';
require_once __DIR__ . '/auth_security.php';

final class ClimaPasswordChangeConflictException extends RuntimeException
{
}

/** Atomically replace one credential, advance its revocation version and rotate the current session. */
function climaPersistPasswordChange(
    PDO $pdo,
    int $userId,
    string $currentPasswordHash,
    int $currentSessionVersion,
    string $newPasswordHash
): int {
    if ($userId < 1 || $currentSessionVersion < 1 || $currentSessionVersion >= PHP_INT_MAX) {
        throw new RuntimeException('Account session metadata is invalid.');
    }

    $nextSessionVersion = $currentSessionVersion + 1;
    if (!$pdo->beginTransaction()) {
        throw new RuntimeException('The password update transaction could not start.');
    }

    try {
        // The old hash and version predicates prevent a stale concurrent request from replacing newer credentials.
        $updatePassword = $pdo->prepare(
            'UPDATE users
             SET password_hash = ?, session_version = session_version + 1
             WHERE id = ? AND password_hash = ? AND session_version = ?'
        );
        $updatePassword->execute([
            $newPasswordHash,
            $userId,
            $currentPasswordHash,
            $currentSessionVersion,
        ]);

        if ($updatePassword->rowCount() !== 1) {
            throw new ClimaPasswordChangeConflictException('The account credentials changed during this request.');
        }

        // Keep the initiating browser signed in, while the new database version revokes its sibling sessions.
        climaAuthRegenerateSessionId();
        $_SESSION['session_version'] = $nextSessionVersion;
        // Authentication age is intentionally preserved; only meaningful activity changes.
        $_SESSION['clima_last_activity_at'] = time();

        if (!$pdo->commit()) {
            throw new RuntimeException('The password update transaction could not commit.');
        }

        return $nextSessionVersion;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['session_version'] = $currentSessionVersion;
        throw $error;
    }
}
