<?php

declare(strict_types=1);

/** Remove only expired rows left by the former account-only login lockout. */
function climaCleanupExpiredLoginAttempts(PDO $pdo, int $batchSize = 500): int
{
    $batchSize = max(1, min(5000, $batchSize));

    $statement = $pdo->prepare(
        'DELETE FROM login_attempt_limits
         WHERE (
             locked_until IS NULL
             AND window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 900 SECOND)
         ) OR (
             locked_until IS NOT NULL
             AND locked_until <= UTC_TIMESTAMP()
         )
         LIMIT ?'
    );
    $statement->bindValue(1, $batchSize, PDO::PARAM_INT);
    $statement->execute();

    return $statement->rowCount();
}
