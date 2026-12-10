<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/assistant_history.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    throw new RuntimeException('The isolated history-deletion test requires PDO SQLite.');
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE chat_history (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, user_prompt TEXT NOT NULL)');
$insert = $pdo->prepare('INSERT INTO chat_history (user_id, user_prompt) VALUES (?, ?)');
$insert->execute([11, 'User A message']);
$insert->execute([11, 'User A follow-up']);
$insert->execute([22, 'User B message']);

$deletedCount = climaAssistantDeleteHistory($pdo, 11);
$remaining = $pdo->query('SELECT user_id, user_prompt FROM chat_history ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

if ($deletedCount !== 2 || count($remaining) !== 1 || (int) $remaining[0]['user_id'] !== 22) {
    throw new RuntimeException('History deletion must clear only the requested account in the isolated fixture.');
}

echo "Assistant history deletion isolation tests passed.\n";
