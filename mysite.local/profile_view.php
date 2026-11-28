<?php
// profile_view.php — публичный профиль игрока
require 'db.php';
require 'ranks.php';
require 'avatars.php';
if (!isset($_SESSION['user_id'])) {
    $_SESSION['errors'] = ['Сначала войдите в аккаунт.'];
    header('Location: index.php?tab=login');
    exit;
}

$me     = (int)$_SESSION['user_id'];
$viewId = (int)($_GET['id'] ?? ($_POST['user_id'] ?? 0));

$stmt = $pdo->prepare('SELECT id, name, rating FROM users WHERE id = ?');
$stmt->execute([$viewId]);
$user = $stmt->fetch();

if (!$user) {
    $_SESSION['errors'] = ['Пользователь не найден.'];
    header('Location: friends.php');
    exit;
}

// Отношения: друзья / заявка / никто
$stmt = $pdo->prepare(
    'SELECT * FROM friendships
     WHERE (requester_id = ? AND addressee_id = ?)
        OR (requester_id = ? AND addressee_id = ?)'
);
$stmt->execute([$me, $viewId, $viewId, $me]);
$rel = $stmt->fetch();

$relStatus  = $rel['status'] ?? null;          // 'accepted', 'pending', null
$iRequested = $rel && (int)$rel['requester_id'] === $me;

// Статистика: сыгранные игры и друзья
$stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM game_participants gp
     JOIN games g ON g.id = gp.game_id
     WHERE gp.user_id = ? AND g.play_state = 'finished'"
);
$stmt->execute([$viewId]);
$gamesPlayed = (int)$stmt->fetchColumn();

$stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM friendships
     WHERE status = 'accepted' AND (requester_id = ? OR addressee_id = ?)"
);
$stmt->execute([$viewId, $viewId]);

$friendsCount = (int)$stmt->fetchColumn();

// Обработка «Написать»
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'write') {
    if (!checkCsrf($_POST['csrf_token'] ?? null)) {
        $_SESSION['errors'] = ['Ошибка безопасности.'];
    } elseif ($viewId === $me) {
        $_SESSION['errors'] = ['Нельзя написать самому себе.'];
    } else {
        header('Location: chat.php?user_id=' . $viewId);
        exit;
    }

    header('Location: profile_view.php?id=' . $viewId);
    exit;
}

$rank = getRank((float)$user['rating']);

$errors  = $_SESSION['errors']  ?? [];
$success = $_SESSION['success'] ?? '';
unset($_SESSION['errors'], $_SESSION['success']);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?> — Падел-клуб</title>
    <link rel="stylesheet" href="public/style.css">
</head>
<body>

<?php $currentPage = 'profile'; ?>
<?php require 'nav.php'; ?>

<div class="container container-wide">
    <div class="card">

        <h1><?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?></h1>

        <div class="profile-stats">
            <div class="stat-box">
                <span class="stat-value"><?= $rank['icon'] ?> <?= (int)$user['rating'] ?></span>
                <span class="stat-label"><?= htmlspecialchars($rank['name'], ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div class="stat-box">
                <span class="stat-value"><?= $gamesPlayed ?></span>
                <span class="stat-label">сыграно игр</span>
            </div>
            <div class="stat-box">
                <span class="stat-value"><?= $friendsCount ?></span>
                <span class="stat-label">друзей</span>
            </div>
        </div>

        <?php if ($errors): ?>
            <div class="message error-box"><p><?= htmlspecialchars(implode(' ', $errors), ENT_QUOTES, 'UTF-8') ?></p></div>
        <?php elseif ($success): ?>
            <div class="message success-box"><p><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p></div>
        <?php endif; ?>

        <?php if ($viewId !== $me): ?>
            <div class="actions">
                <form method="POST" class="inline-form">
                    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                    <input type="hidden" name="action" value="write">
                    <input type="hidden" name="user_id" value="<?= $viewId ?>">
                    <button type="submit" class="btn">✉ Написать сообщение</button>
                </form>

                <?php if ($relStatus === 'accepted'): ?>
                    <span class="friend-status">Вы друзья</span>
                <?php elseif ($relStatus === 'pending' && !$iRequested): ?>
                    <form method="POST" action="friends.php" class="inline-form">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <input type="hidden" name="action" value="accept">
                        <input type="hidden" name="rel_id" value="<?= (int)$rel['id'] ?>">
                        <button type="submit" class="btn btn-outline">Принять заявку</button>
                    </form>
                <?php elseif ($relStatus === 'pending'): ?>
                    <span class="friend-status">Заявка отправлена</span>
                <?php else: ?>
                    <form method="POST" action="friends.php" class="inline-form">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <input type="hidden" name="action" value="send_request">
                        <input type="hidden" name="user_id" value="<?= $viewId ?>">
                        <button type="submit" class="btn btn-outline">+ Добавить в друзья</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <p class="form-hint">Это твой профиль.</p>
        <?php endif; ?>

        <div class="actions">
            <a href="friends.php" class="btn btn-outline">К друзьям</a>
        </div>

    </div>
</div>

</body>
</html>
