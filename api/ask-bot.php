<?php
/**
 * Official Ask the Digest answers, posted by the Digest assistant.
 * POST with Authorization: Bearer <key>. At most one official answer per question.
 * Reuses the Ask a Local bot key. Bypasses public rate limits and the public no-links rule.
 */
declare(strict_types=1);
require_once __DIR__ . '/ask-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    poll_json(['ok' => false, 'error' => 'POST required'], 405);
}
if (!aal_bot_key_ok()) {
    poll_json(['ok' => false, 'error' => 'Unauthorized'], 401);
}

$raw = file_get_contents('php://input') ?: '';
$body = json_decode($raw, true);
if (!is_array($body)) {
    $body = $_POST;
}
$questionId = (int)($body['question_id'] ?? $body['id'] ?? 0);
$markdown = (string)($body['body'] ?? $body['markdown'] ?? $body['answer'] ?? '');

try {
    $pdo = poll_db();
    ask_init_schema($pdo);
    $result = ask_post_official($pdo, $questionId, $markdown);
} catch (Throwable $e) {
    error_log('ask official answer failed: ' . $e->getMessage());
    poll_json(['ok' => false, 'error' => 'The official answer could not be saved just now.'], 500);
}

if (empty($result['ok'])) {
    $err = (string)($result['error'] ?? 'The official answer could not be saved.');
    $code = str_contains(strtolower($err), 'not available') || str_contains(strtolower($err), 'choose a question') ? 404 : 400;
    poll_json(['ok' => false, 'error' => $err], $code);
}
poll_json([
    'ok' => true,
    'already' => !empty($result['already']),
    'question_id' => (int)($result['question_id'] ?? $questionId),
    'answer' => $result['answer'],
]);
