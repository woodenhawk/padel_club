<?php
// chat_api.php — JSON-эндпоинт для живой ленты чата
// Параметры: chat_id, after (последний известный id), sync (время прошлого опроса), read=1
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['messages' => []]);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$chatId = (int)($_GET['chat_id'] ?? 0);
$after  = (int)($_GET['after'] ?? 0);
$sync   = $_GET['sync'] ?? '2000-01-01 00:00:00';

if (!$chatId || !isChatParticipant($pdo, $chatId, $userId)) {
    http_response_code(403);
    echo json_encode(['messages' => []]);
    exit;
}

if (isset($_GET['read'])) {
    $pdo->prepare('UPDATE chat_participants SET last_read_at = NOW() WHERE chat_id = ? AND user_id = ?')
        ->execute([$chatId, $userId]);
}

$stmt = $pdo->prepare(
    'SELECT m.id, m.sender_id, m.body, m.created_at, m.edited_at, m.is_deleted,
            u.name AS sender_name, u.avatar AS sender_avatar
     FROM messages m
     JOIN users u ON u.id = m.sender_id
     WHERE m.chat_id = ?
       AND (m.id > :after
            OR (m.updated_at IS NOT NULL AND m.updated_at > :sync))
     ORDER BY m.id'
);
$stmt->execute([':after' => $after, ':sync' => $sync]);
$rows = $stmt->fetchAll();

echo json_encode([
    'sync' => date('Y-m-d H:i:s'),
    'messages' => array_map(function ($m) use ($userId) {
        return [
            'id'            => (int)$m['id'],
            'mine'          => (int)$m['sender_id'] === $userId,
            'body'          => (int)$m['is_deleted'] ? '' : $m['body'],
            'time'          => date('H:i', strtotime($m['created_at'])),
            'edited'        => !empty($m['edited_at']),
            'deleted'       => (int)$m['is_deleted'] === 1,
            'sender_name'   => $m['sender_name'],
            'sender_avatar' => !empty($m['sender_avatar']) ? 'uploads/' . $m['sender_avatar'] : null,
        ];
    }, $rows),
]);
