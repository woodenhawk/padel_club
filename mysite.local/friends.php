<?php
// friends.php — друзья: живой поиск, заявки, список
require_once 'db.php';
require_once 'ranks.php';
require_once 'avatars.php';
if (!isset($_SESSION['user_id'])) {
    $_SESSION['errors'] = ['Сначала войдите в аккаунт.'];
    header('Location: index.php?tab=login');
    exit;
}

$userId = (int)$_SESSION['user_id'];

function findFriendship(PDO $pdo, int $a, int $b): ?array {
    $stmt = $pdo->prepare(
            'SELECT * FROM friendships
         WHERE (requester_id = ? AND addressee_id = ?)
            OR (requester_id = ? AND addressee_id = ?)'
    );
    $stmt->execute([$a, $b, $b, $a]);
    return $stmt->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!checkCsrf($_POST['csrf_token'] ?? null)) {
        $_SESSION['errors'] = ['Ошибка безопасности: обновите страницу.'];
        header('Location: friends.php');
        exit;
    }

    $action = $_POST['action'] ?? '';
    $target = (int)($_POST['user_id'] ?? 0);
    $relId  = (int)($_POST['rel_id'] ?? 0);

    switch ($action) {
        case 'send_request':
            if ($target === $userId) break;

            $stmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
            $stmt->execute([$target]);
            $user = $stmt->fetch();

            if (!$user) {
                $_SESSION['errors'] = ['Пользователь не найден.'];
            } elseif ($rel = findFriendship($pdo, $userId, $target)) {
                if ($rel['status'] === 'pending' && (int)$rel['requester_id'] === $target) {
                    $pdo->prepare("UPDATE friendships SET status = 'accepted' WHERE id = ?")
                            ->execute([$rel['id']]);
                    $_SESSION['success'] = 'Вы теперь друзья!';
                } else {
                    $_SESSION['errors'] = ['Заявка между вами уже есть.'];
                }
            } else {
                $pdo->prepare('INSERT INTO friendships (requester_id, addressee_id) VALUES (?, ?)')
                        ->execute([$userId, $target]);
                $_SESSION['success'] = 'Заявка отправлена.';
            }
            break;

        case 'accept':
        case 'decline':
            $stmt = $pdo->prepare('SELECT * FROM friendships WHERE id = ?');
            $stmt->execute([$relId]);
            $rel = $stmt->fetch();

            if (!$rel || (int)$rel['addressee_id'] !== $userId || $rel['status'] !== 'pending') {
                $_SESSION['errors'] = ['Заявка не найдена.'];
            } elseif ($action === 'accept') {
                $pdo->prepare("UPDATE friendships SET status = 'accepted' WHERE id = ?")->execute([$relId]);
                $_SESSION['success'] = 'Заявка принята — вы теперь друзья!';
            } else {
                $pdo->prepare('DELETE FROM friendships WHERE id = ?')->execute([$relId]);
                $_SESSION['success'] = 'Заявка отклонена.';
            }
            break;

        case 'cancel':
            $pdo->prepare('DELETE FROM friendships WHERE id = ? AND requester_id = ?')
                    ->execute([$relId, $userId]);
            break;

        case 'remove':
            $pdo->prepare('DELETE FROM friendships WHERE id = ? AND (requester_id = ? OR addressee_id = ?)')
                    ->execute([$relId, $userId, $userId]);
            $_SESSION['success'] = 'Пользователь удалён из друзей.';
            break;
    }

    header('Location: friends.php');
    exit;
}

// --- Друзья ---
$stmt = $pdo->prepare(
        "SELECT u.id, u.name, u.avatar, u.rating, f.id AS rel_id
     FROM friendships f
     JOIN users u ON u.id = CASE WHEN f.requester_id = :me1 THEN f.addressee_id ELSE f.requester_id END
     WHERE f.status = 'accepted' AND (f.requester_id = :me2 OR f.addressee_id = :me3)
     ORDER BY u.name"
);
$stmt->execute([':me1' => $userId, ':me2' => $userId, ':me3' => $userId]);
$friends = $stmt->fetchAll();

// --- Входящие заявки ---
$stmt = $pdo->prepare(
        "SELECT f.id AS rel_id, u.id AS user_id, u.name, u.avatar, u.rating
     FROM friendships f
     JOIN users u ON u.id = f.requester_id
     WHERE f.addressee_id = ? AND f.status = 'pending'
     ORDER BY f.created_at"
);
$stmt->execute([$userId]);
$incoming = $stmt->fetchAll();

// --- Исходящие заявки ---
$stmt = $pdo->prepare(
        "SELECT f.id AS rel_id, u.id AS user_id, u.name, u.avatar
     FROM friendships f
     JOIN users u ON u.id = f.addressee_id
     WHERE f.requester_id = ? AND f.status = 'pending'
     ORDER BY f.created_at"
);
$stmt->execute([$userId]);
$outgoing = $stmt->fetchAll();

// --- Все игроки клуба (для живого поиска) ---
$stmt = $pdo->prepare(
        "SELECT u.id, u.name, u.avatar, u.rating, f.status AS rel_status, f.requester_id, f.id AS rel_id
     FROM users u
     LEFT JOIN friendships f
        ON (f.requester_id = :me1 AND f.addressee_id = u.id)
        OR (f.requester_id = u.id AND f.addressee_id = :me2)
     WHERE u.id != :me3
     ORDER BY u.name
     LIMIT 200"
);
$stmt->execute([':me1' => $userId, ':me2' => $userId, ':me3' => $userId]);
$allUsers = $stmt->fetchAll();

$errors  = $_SESSION['errors']  ?? [];
$success = $_SESSION['success'] ?? '';
unset($_SESSION['errors'], $_SESSION['success']);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Друзья — Падел-клуб</title>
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

<?php $currentPage = 'friends'; ?>
<?php require 'nav.php'; ?>

<div class="container container-wide">
    <div class="card">

        <h1>Друзья</h1>

        <?php if ($errors): ?>
            <div class="message error-box">
                <?php foreach ($errors as $e): ?>
                    <p><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endforeach; ?>
            </div>
        <?php elseif ($success): ?>
            <div class="message success-box"><p><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p></div>
        <?php endif; ?>

        <!-- Живой поиск: фильтрует список ниже прямо в браузере -->
        <h2 class="section-title">Найти игроков</h2>
        <div class="search-form">
            <input type="text" id="userSearch" autocomplete="off"
                   placeholder="Начни вводить имя игрока…">
        </div>

        <div class="friend-list" id="allUsersList">
            <?php if (!$allUsers): ?>
                <p class="empty-note">В клубе пока нет других игроков.</p>
            <?php endif; ?>
            <?php foreach ($allUsers as $r):
                $rank = getRank((float)$r['rating']); ?>
                <div class="friend-row" data-name="<?= htmlspecialchars(mb_strtolower($r['name']), ENT_QUOTES, 'UTF-8') ?>">
                    <a href="profile_view.php?id=<?= (int)$r['id'] ?>" class="friend-name">
                        <?= renderAvatar($r, 40) ?>
                        <span><?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?></span>
                    </a>
                    <span class="team-rating"><?= $rank['icon'] ?> <?= (int)$r['rating'] ?></span>
                    <div class="friend-actions">
                        <?php if ($r['rel_status'] === 'accepted'): ?>
                            <span class="friend-status">Уже друзья</span>
                        <?php elseif ($r['rel_status'] === 'pending' && (int)$r['requester_id'] === $userId): ?>
                            <span class="friend-status">Заявка отправлена</span>
                        <?php elseif ($r['rel_status'] === 'pending'): ?>
                            <form method="POST" class="inline-form">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="accept">
                                <input type="hidden" name="rel_id" value="<?= (int)$r['rel_id'] ?>">
                                <button type="submit" class="btn btn-sm">Принять заявку</button>
                            </form>
                            <form method="POST" class="inline-form">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="decline">
                                <input type="hidden" name="rel_id" value="<?= (int)$r['rel_id'] ?>">
                                <button type="submit" class="btn btn-outline btn-sm">Скрыть</button>
                            </form>
                        <?php else: ?>
                            <form method="POST" action="profile_view.php" class="inline-form">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="write">
                                <input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>">
                                <a href="chat.php?user_id=<?= (int)$r['id'] ?>" class="btn btn-sm" title="Написать сообщение">✉</a>
                            </form>
                            <form method="POST" class="inline-form">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="send_request">
                                <input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>">
                                <button type="submit" class="btn btn-sm">+ В друзья</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <p class="empty-note" id="noResults" style="display:none;">Никого не нашлось.</p>
        </div>

        <!-- Входящие заявки -->
        <?php if ($incoming): ?>
            <h2 class="section-title">Заявки в друзья (<?= count($incoming) ?>)</h2>
            <div class="friend-list">
                <?php foreach ($incoming as $r): ?>
                    <div class="friend-row">
                        <a href="profile_view.php?id=<?= (int)$r['user_id'] ?>" class="friend-name">
                            <?= renderAvatar($r, 40) ?>
                            <span><?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?></span>
                        </a>
                        <div class="friend-actions">
                            <form method="POST" class="inline-form">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="accept">
                                <input type="hidden" name="rel_id" value="<?= (int)$r['rel_id'] ?>">
                                <button type="submit" class="btn btn-sm">Принять</button>
                            </form>
                            <form method="POST" class="inline-form">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="decline">
                                <input type="hidden" name="rel_id" value="<?= (int)$r['rel_id'] ?>">
                                <button type="submit" class="btn btn-outline btn-sm">Отклонить</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- Исходящие заявки -->
        <?php if ($outgoing): ?>
            <h2 class="section-title">Отправленные заявки</h2>
            <div class="friend-list">
                <?php foreach ($outgoing as $r): ?>
                    <div class="friend-row">
                        <a href="profile_view.php?id=<?= (int)$r['user_id'] ?>" class="friend-name">
                            <?= renderAvatar($r, 40) ?>
                            <span><?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?></span>
                        </a>
                        <div class="friend-actions">
                            <form method="POST" class="inline-form">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="cancel">
                                <input type="hidden" name="rel_id" value="<?= (int)$r['rel_id'] ?>">
                                <button type="submit" class="btn btn-outline btn-sm">Отменить</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- Мои друзья -->
        <h2 class="section-title">Мои друзья (<?= count($friends) ?>)</h2>
        <div class="friend-list">
            <?php if (!$friends): ?>
                <p class="empty-note">Пока никого. Найди игроков через поиск!</p>
            <?php endif; ?>
            <?php foreach ($friends as $f):
                $rank = getRank((float)$f['rating']); ?>
                <div class="friend-row">
                    <a href="profile_view.php?id=<?= (int)$f['id'] ?>" class="friend-name">
                        <?= renderAvatar($f, 40) ?>
                        <span><?= htmlspecialchars($f['name'], ENT_QUOTES, 'UTF-8') ?></span>
                    </a>
                    <span class="team-rating"><?= $rank['icon'] ?> <?= (int)$f['rating'] ?></span>
                    <div class="friend-actions">
                        <form method="POST" action="profile_view.php" class="inline-form">
                            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                            <input type="hidden" name="action" value="write">
                            <input type="hidden" name="user_id" value="<?= (int)$f['id'] ?>">
                            <a href="chat.php?user_id=<?= (int)$f['id'] ?>" class="btn btn-sm">✉ Написать</a>
                        </form>
                        <form method="POST" class="inline-form"
                              onsubmit="return confirm('Удалить <?= htmlspecialchars($f['name'], ENT_QUOTES, 'UTF-8') ?> из друзей?');">
                            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                            <input type="hidden" name="action" value="remove">
                            <input type="hidden" name="rel_id" value="<?= (int)$f['rel_id'] ?>">
                            <button type="submit" class="btn btn-danger btn-sm">✕</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

    </div>
</div>

<script>
    // Живой поиск: фильтруем строки по имени без перезагрузки
    const searchInput = document.getElementById('userSearch');
    const rows        = document.querySelectorAll('#allUsersList .friend-row');
    const noResults   = document.getElementById('noResults');

    searchInput.addEventListener('input', () => {
        const q = searchInput.value.trim().toLowerCase();
        let visible = 0;

        rows.forEach(row => {
            const match = !q || row.dataset.name.includes(q);
            row.style.display = match ? '' : 'none';
            if (match) visible++;
        });

        noResults.style.display = (q && visible === 0) ? '' : 'none';
    });
</script>

</body>
</html>
