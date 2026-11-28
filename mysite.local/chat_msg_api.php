<?php
// chat_msg_api.php — редактирование и удаление своих сообщений
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}

if (!checkCsrf($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$msgId  = (int)($_POST['message_id'] ?? 0);
$action = $_POST['action'] ?? '';

// Сообщение должно существовать, принадлежать отправителю и быть в его чате
$stmt = $pdo->prepare('SELECT id, chat_id, sender_id FROM messages WHERE id = ?');
$stmt->execute([$msgId]);
$msg = $stmt->fetch();

if (!$msg
    || (int)$msg['sender_id'] !== $userId
    || !isChatParticipant($pdo, (int)$msg['chat_id'], $userId)) {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}

if ($action === 'edit') {
    $body = trim($_POST['body'] ?? '');
    if ($body === '' || mb_strlen($body) > 2000) {
        echo json_encode(['ok' => false]);
        exit;
    }
    $pdo->prepare('UPDATE messages SET body = ?, edited_at = NOW(), updated_at = NOW() WHERE id = ?')
        ->execute([$body, $msgId]);
    echo json_encode(['ok' => true]);

} elseif ($action === 'delete') {
    $pdo->prepare('UPDATE messages SET is_deleted = 1, body = "", updated_at = NOW() WHERE id = ?')
        ->execute([$msgId]);
    echo json_encode(['ok' => true]);

} else {
    http_response_code(400);
    echo json_encode(['ok' => false]);
}
