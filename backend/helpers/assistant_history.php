<?php

declare(strict_types=1);

/** Delete only the authenticated user's saved messages and return the affected count. */
function climaAssistantDeleteHistory(PDO $pdo, int $userId): int
{
    $statement = $pdo->prepare('DELETE FROM chat_history WHERE user_id = ?');
    $statement->execute([$userId]);

    return $statement->rowCount();
}
