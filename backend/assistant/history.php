<?php

/**
 * Clima Weather Assistant — Conversation History Endpoint
 * ========================================================
 * Provides secure retrieval and management of conversation history.
 *
 * Supported HTTP Methods:
 * - GET: Retrieves the latest 100 messages for the authenticated user,
 *        returned in chronological (oldest-to-newest) order.
 * - DELETE: Clears only the authenticated user's message history.
 *
 * Security & Ownership Design:
 * - Scoped strictly by session-authenticated `user_id`.
 * - Parameterized PDO prepared statements eliminate SQL injection risks.
 * - Sanitized JSON error responses without leaking internal server details.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

// Load existing core helpers
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../config/dbconnection.php';

try {
    startClimaSession();
    $userId = requireLoggedInUserId();

    $pdo = getPDO();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // -------------------------------------------------------------
    // 1. GET: Retrieve latest 100 messages chronologically
    // -------------------------------------------------------------
    if ($method === 'GET') {
        // Subquery retrieves the most recent 100 messages, outer query orders them chronologically
        $stmt = $pdo->prepare(
            'SELECT id, user_prompt, assistant_response, weather_context, created_at
             FROM (
                 SELECT id, user_prompt, assistant_response, weather_context, created_at
                 FROM chat_history
                 WHERE user_id = ?
                 ORDER BY created_at DESC, id DESC
                 LIMIT 100
             ) latest_messages
             ORDER BY created_at ASC, id ASC'
        );
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $messages = [];
        $conversationStarted = null;

        foreach ($rows as $row) {
            if ($conversationStarted === null) {
                $conversationStarted = $row['created_at'];
            }

            $weatherContext = null;
            if (!empty($row['weather_context'])) {
                $decoded = json_decode((string) $row['weather_context'], true);
                if (is_array($decoded)) {
                    $weatherContext = $decoded;
                }
            }

            $messages[] = [
                'id' => (int) $row['id'],
                'user_prompt' => $row['user_prompt'],
                'assistant_response' => $row['assistant_response'],
                'weather_context' => $weatherContext,
                'created_at' => $row['created_at'],
            ];
        }

        jsonResponse([
            'success' => true,
            'messages' => $messages,
            'conversation_started' => $conversationStarted,
            'count' => count($messages),
        ]);
    }

    // -------------------------------------------------------------
    // 2. DELETE: Clear authenticated user's history
    // -------------------------------------------------------------
    if ($method === 'DELETE') {
        $stmt = $pdo->prepare('DELETE FROM chat_history WHERE user_id = ?');
        $stmt->execute([$userId]);
        $deletedCount = $stmt->rowCount();

        jsonResponse([
            'success' => true,
            'message' => 'Conversation history cleared successfully.',
            'deleted_count' => $deletedCount,
        ]);
    }

    // Reject unsupported HTTP verbs
    http_response_code(405);
    jsonResponse([
        'success' => false,
        'error' => 'Method not allowed. Supported methods: GET, DELETE.',
    ], 405);

} catch (Throwable $error) {
    error_log('Conversation history error: ' . $error->getMessage());
    http_response_code(500);
    jsonResponse([
        'success' => false,
        'error' => 'Could not process conversation history request. Please try again later.',
    ], 500);
}
