<?php
// chats.php — список переписок
require_once 'db.php';
require_once 'avatars.php';
if (!isset($_SESSION['user_id'])) {
    $_SESSION['errors'] = ['Сначала войдите в аккаунт.'];
    header('Location: index.php?tab=login');
    exit;
}

$userId = (int)$_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!checkCsrf($_POST['csrf_token'] ?? null)) {
        $_SESSION['errors'] = ['Ошибка безопасности: обновите страницу.'];
        header('Location: chats.php');
        exit;
    }

    $action = $_POST['action'] ?? '';
    $chatId = (int)($_POST['chat_id'] ?? 0);

    // Действовать можно только в своём чате
    $stmt = $pdo->prepare(
            "SELECT c.id FROM chats c
         JOIN chat_participants cp ON cp.chat_id = c.id
         WHERE c.id = ? AND cp.user_id = ?"
    );
    $stmt->execute([$chatId, $userId]);

    if (!$stmt->fetch()) {
        $_SESSION['errors'] = ['Чат не найден или доступ запрещён.'];
    } elseif ($action === 'delete_self') {
        hideChatForUser($pdo, $chatId, $userId);
        $_SESSION['success'] = 'Чат удалён у вас. Он появится снова, если вам напишут.';
    } elseif ($action === 'delete_both') {
        deleteChatCompletely($pdo, $chatId);
        $_SESSION['success'] = 'Чат удалён для всех участников.';
    }

    header('Location: chats.php');
    exit;
}

$stmt = $pdo->prepare(
        "SELECT c.id, c.type, c.title,
            (SELECT u.name FROM chat_participants cp2
             JOIN users u ON u.id = cp2.user_id
             WHERE cp2.chat_id = c.id AND cp2.user_id != :me1 LIMIT 1) AS other_name,
            (SELECT u.avatar FROM chat_participants cp2
             JOIN users u ON u.id = cp2.user_id
             WHERE cp2.chat_id = c.id AND cp2.user_id != :me1b LIMIT 1) AS other_avatar,
            (SELECT m.body FROM messages m WHERE m.chat_id = c.id ORDER BY m.id DESC LIMIT 1) AS last_msg,
            (SELECT m.created_at FROM messages m WHERE m.chat_id = c.id ORDER BY m.id DESC LIMIT 1) AS last_time,
            (SELECT COUNT(*) FROM messages mm
             WHERE mm.chat_id = c.id AND mm.sender_id != :me2
               AND (cp.last_read_at IS NULL OR mm.created_at > cp.last_read_at)) AS unread
     FROM chats c
     JOIN chat_participants cp ON cp.chat_id = c.id AND cp.user_id = :me3 AND cp.hidden_at IS NULL
     ORDER BY last_time DESC"
);
$stmt->execute([':me1' => $userId, ':me1b' => $userId, ':me2' => $userId, ':me3' => $userId]);
$chats = $stmt->fetchAll();

$errors  = $_SESSION['errors']  ?? [];
$success = $_SESSION['success'] ?? '';
unset($_SESSION['errors'], $_SESSION['success']);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Сообщения — Падел-клуб</title>
    <link rel="stylesheet" href="public/style.css">
</head>
<body>

<div class="scene" aria-hidden="true">
    <div class="glow glow-1"></div>
    <div class="glow glow-2"></div>
    <div class="glow glow-3"></div>
    <div class="particle p-1"></div>
    <div class="particle p-2"></div>
    <div class="particle p-3"></div>
    <div class="particle p-4"></div>
    <div class="particle p-5"></div>
    <div class="particle p-6"></div>
    <div class="particle p-7"></div>
</div>

<?php $currentPage = 'chats'; ?>
<?php require 'nav.php'; ?>

<div class="container container-wide">
    <div class="card">

        <h1>Сообщения</h1>

        <?php if ($errors): ?>
            <div class="message error-box">
                <?php foreach ($errors as $e): ?>
                    <p><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endforeach; ?>
            </div>
        <?php elseif ($success): ?>
            <div class="message success-box"><p><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p></div>
        <?php endif; ?>

        <div class="chat-list">
            <?php if (!$chats): ?>
                <p class="empty-note">
                    Диалогов пока нет. Начни переписку со страницы <a href="friends.php">друзей</a>.
                </p>
            <?php endif; ?>

            <?php foreach ($chats as $c): ?>
                <div class="chat-row">
                    <a href="chat.php?id=<?= (int)$c['id'] ?>" class="chat-row-main">
                        <?php if ($c['type'] === 'duo'): ?>
                            <?= renderAvatar([
                                    'name'   => $c['other_name'] ?? '?',
                                    'avatar' => $c['other_avatar'] ?? null,
                            ], 48) ?>
                        <?php else: ?>
                            <span class="chat-group-icon">👥</span>
                        <?php endif; ?>
                        <span class="chat-row-text">
                            <span class="friend-name">
                                <?php if ($c['type'] === 'duo'): ?>
                                    <?= htmlspecialchars($c['other_name'] ?? 'Диалог', ENT_QUOTES, 'UTF-8') ?>
                                <?php else: ?>
                                    👥 <?= htmlspecialchars($c['title'] ?: 'Беседа', ENT_QUOTES, 'UTF-8') ?>
                                <?php endif; ?>
                            </span>
                            <span class="chat-preview">
                                <?= htmlspecialchars(mb_strimwidth($c['last_msg'] ?? 'Нет сообщений', 0, 40, '…'), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </span>
                    </a>
                    <?php if ((int)$c['unread'] > 0): ?>
                        <span class="unread-badge"><?= (int)$c['unread'] ?></span>
                    <?php endif; ?>
                    <div class="friend-actions">
                        <form method="POST" class="inline-form"
                              onsubmit="return confirm('Удалить чат у себя? Появится снова, если напишут новое сообщение.');">
                            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                            <input type="hidden" name="action" value="delete_self">
                            <input type="hidden" name="chat_id" value="<?= (int)$c['id'] ?>">
                            <button type="submit" class="btn btn-outline btn-sm" title="Удалить у себя">🗑 У себя</button>
                        </form>
                        <form method="POST" class="inline-form"
                              onsubmit="return confirm('Удалить чат для ВСЕХ участников? Сообщения будут стёрты безвозвратно.');">
                            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                            <input type="hidden" name="action" value="delete_both">
                            <input type="hidden" name="chat_id" value="<?= (int)$c['id'] ?>">
                            <button type="submit" class="btn btn-danger btn-sm" title="Удалить для всех">🗑 Для всех</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

    </div>
</div>

</body>
</html>
