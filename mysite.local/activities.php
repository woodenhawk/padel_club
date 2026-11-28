<?php
// activities.php — список игр: фильтр по статусу, участие, вход по коду приглашения
require 'db.php';
require 'ranks.php';
require 'avatars.php';
if (!isset($_SESSION['user_id'])) {
    $_SESSION['errors'] = ['Сначала войдите в аккаунт.'];
    header('Location: index.php?tab=login');
    exit;
}

$userId = (int)$_SESSION['user_id'];

// --- Обработка POST-действий ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!checkCsrf($_POST['csrf_token'] ?? null)) {
        $_SESSION['errors'] = ['Ошибка безопасности: обновите страницу и попробуйте ещё раз.'];
        header('Location: activities.php');
        exit;
    }

    // Вход по коду приглашения
    if ($action === 'join_code') {
        $code = strtoupper(trim($_POST['code'] ?? ''));

        if ($code === '') {
            $_SESSION['errors'] = ['Введите код приглашения.'];
            header('Location: activities.php');
            exit;
        }

        $stmt = $pdo->prepare('SELECT id, title, play_state FROM games WHERE invite_code = ? AND type != ?');
        $stmt->execute([$code, 'tournament']);
        $game = $stmt->fetch();

        // игру нашли — запоминаем её id, чтобы вести на страницу игры
        $foundGameId = $game ? (int)$game['id'] : null;

        if (!$game) {
            $_SESSION['errors'] = ['Игра с таким кодом не найдена.'];
            header('Location: activities.php');
            exit;
        }

        if ($game['play_state'] !== 'upcoming') {
            $_SESSION['errors'] = ['К этой игре уже нельзя присоединиться.'];
        } else {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM game_participants WHERE game_id = ?');
            $stmt->execute([$foundGameId]);

            if ((int)$stmt->fetchColumn() >= 4) {
                $_SESSION['errors'] = ['В игре уже набралось 4 игрока.'];
            } else {
                $stmt = $pdo->prepare('SELECT 1 FROM game_participants WHERE game_id = ? AND user_id = ?');
                $stmt->execute([$foundGameId, $userId]);

                if ($stmt->fetch()) {
                    $_SESSION['errors'] = ['Ты уже участвуешь в этой игре.'];
                } else {
                    $stmt = $pdo->prepare('INSERT INTO game_participants (game_id, user_id) VALUES (?, ?)');
                    $stmt->execute([$foundGameId, $userId]);
                    $_SESSION['success'] = 'Ты присоединился к игре «' . $game['title'] . '».';
                }
            }
        }

        // после любого исхода — на страницу игры: и присоединился, и «мест нет»,
        // и «уже участвуешь» — игрок всё равно увидит игру своими глазами
        header('Location: game.php?id=' . $foundGameId);
        exit;
    }


    // Вступить в игру / покинуть её
    if (in_array($action, ['join', 'leave'], true)) {
        $gameId = (int)($_POST['game_id'] ?? 0);

        $stmt = $pdo->prepare('SELECT id, title, play_state FROM games WHERE id = ? AND type != ?');
        $stmt->execute([$gameId, 'tournament']);
        $game = $stmt->fetch();

        if (!$game || $game['play_state'] !== 'upcoming') {
            $_SESSION['errors'] = ['К этой игре уже нельзя присоединиться или выйти из неё.'];
        } elseif ($action === 'join') {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM game_participants WHERE game_id = ?');
            $stmt->execute([$gameId]);

            if ((int)$stmt->fetchColumn() >= 4) {
                $_SESSION['errors'] = ['В игре уже 4 игрока.'];
            } else {
                $stmt = $pdo->prepare('SELECT 1 FROM game_participants WHERE game_id = ? AND user_id = ?');
                $stmt->execute([$gameId, $userId]);

                if ($stmt->fetch()) {
                    $_SESSION['errors'] = ['Ты уже участвуешь в этой игре.'];
                } else {
                    $stmt = $pdo->prepare('INSERT INTO game_participants (game_id, user_id) VALUES (?, ?)');
                    $stmt->execute([$gameId, $userId]);
                    $_SESSION['success'] = 'Ты в игре! Выбери команду на странице игры.';
                }
            }
        } else { // leave
            $stmt = $pdo->prepare('DELETE FROM game_participants WHERE game_id = ? AND user_id = ?');
            $stmt->execute([$gameId, $userId]);
            $_SESSION['success'] = 'Ты покинул игру.';
        }

        header('Location: activities.php');
        exit;
    }

    header('Location: activities.php');
    exit;
}

// --- Фильтр по статусу ---
$filter  = $_GET['state'] ?? 'all';
$allowed = ['all', 'upcoming', 'started', 'finished'];
if (!in_array($filter, $allowed, true)) {
    $filter = 'all';
}

// --- Список игр (турниры живут на отдельной вкладке) ---
$sql = "SELECT g.id, g.creator_id, g.title, g.game_time, g.type, g.duration, g.place,
     g.play_state, g.invite_code,
     u.name AS creator_name,
     (SELECT COUNT(*) FROM game_participants gp WHERE gp.game_id = g.id) AS players,
     EXISTS(SELECT 1 FROM game_participants m WHERE m.game_id = g.id AND m.user_id = :uid) AS joined
 FROM games g
 JOIN users u ON u.id = g.creator_id
 WHERE g.type != 'tournament'";
$params = [':uid' => $userId];

if ($filter !== 'all') {
    $sql .= ' AND g.play_state = :state';
    $params[':state'] = $filter;
}

$sql .= " ORDER BY FIELD(g.play_state, 'started', 'upcoming', 'finished'), g.game_time";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$games = $stmt->fetchAll();


$stateLabels = [
        'upcoming' => 'Запланирована',
        'started'  => 'Идёт',
        'finished' => 'Завершена',
];

$typeLabels = [
        'training' => 'Тренировка',
        'normal'   => 'Обычная игра',
        'rated'    => 'Рейтинговая',
];
$durationLabels = [
        60  => '1 час',
        90  => '1,5 часа',
        120 => '2 часа',
];


$errors  = $_SESSION['errors']  ?? [];
$success = $_SESSION['success'] ?? '';
unset($_SESSION['errors'], $_SESSION['success']);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Активности — Падел-клуб</title>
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

<?php $currentPage = 'activities'; ?>
<?php require 'nav.php'; ?>

<div class="container container-wide">
    <div class="card">

        <h1>Активности</h1>
        <p class="subtitle">Игры клуба: записывайся, собирай команды, играй</p>

        <?php if ($errors): ?>
            <div class="message error-box">
                <?php foreach ($errors as $e): ?>
                    <p><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endforeach; ?>
            </div>
        <?php elseif ($success): ?>
            <div class="message success-box">
                <p><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        <?php endif; ?>

        <!-- Вход по коду приглашения -->
        <form method="POST" action="activities.php" class="invite-code-form">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="join_code">
            <input type="text" name="code" placeholder="Код приглашения" maxlength="8" required>
            <button type="submit" class="btn btn-outline">Присоединиться</button>
            <a href="create_game.php" class="btn">+ Создать игру</a>
        </form>

        <!-- Фильтр по статусу -->
        <div class="filter-tabs">
            <a href="activities.php"                  class="filter-tab<?= $filter === 'all'      ? ' active' : '' ?>">Все</a>
            <a href="activities.php?state=upcoming"   class="filter-tab<?= $filter === 'upcoming' ? ' active' : '' ?>">Запланированные</a>
            <a href="activities.php?state=started"    class="filter-tab<?= $filter === 'started'  ? ' active' : '' ?>">Идут</a>
            <a href="activities.php?state=finished"   class="filter-tab<?= $filter === 'finished' ? ' active' : '' ?>">Завершённые</a>
        </div>

        <!-- Список игр -->
        <div class="games-list">
            <?php if (!$games): ?>
                <p class="empty-note">
                    <?php if ($filter === 'all'): ?>
                        Игр пока нет. Создай первую!
                    <?php else: ?>
                        В этой категории игр пока нет.
                    <?php endif; ?>
                </p>
            <?php endif; ?>

            <?php foreach ($games as $game):
                $isCreator = (int)$game['creator_id'] === $userId; ?>
                <div class="game-card">
                    <div class="game-header">
                        <span class="game-title"><?= htmlspecialchars($game['title'], ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="badge-state-<?= $game['play_state'] ?>">
                            <?= $stateLabels[$game['play_state']] ?>
                        </span>
                    </div>

                    <div class="game-meta">
                        <span>📅 <?= htmlspecialchars(date('d.m.Y, H:i', strtotime($game['game_time'])), ENT_QUOTES, 'UTF-8') ?></span>
                        <span>📍 <?= htmlspecialchars($game['place'], ENT_QUOTES, 'UTF-8') ?></span>
                        <span>🏷️ <?= $typeLabels[$game['type']] ?? 'Игра' ?> · <?= $durationLabels[(int)($game['duration'] ?? 0)] ?? '1 час' ?></span>
                        <span>👥 <?= (int)$game['players'] ?> / 4 · создал(а) <?= htmlspecialchars($game['creator_name'], ENT_QUOTES, 'UTF-8') ?></span>
                        <?php if ($isCreator && $game['play_state'] === 'upcoming'): ?>
                            <span>🔑 код: <code><?= htmlspecialchars($game['invite_code'], ENT_QUOTES, 'UTF-8') ?></code></span>
                        <?php endif; ?>
                    </div>

                    <div class="game-actions">
                        <?php if ($game['joined']): ?>
                            <a href="game.php?id=<?= (int)$game['id'] ?>" class="btn btn-sm">Открыть</a>
                        <?php endif; ?>

                        <?php if (!$game['joined'] && $game['play_state'] === 'upcoming' && (int)$game['players'] < 4): ?>
                            <form method="POST" action="activities.php" class="inline-form">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="join">
                                <input type="hidden" name="game_id" value="<?= (int)$game['id'] ?>">
                                <button type="submit" class="btn btn-sm">Присоединиться</button>
                            </form>
                        <?php endif; ?>

                        <?php if ($game['joined'] && !$isCreator && $game['play_state'] === 'upcoming'): ?>
                            <form method="POST" action="activities.php" class="inline-form">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="leave">
                                <input type="hidden" name="game_id" value="<?= (int)$game['id'] ?>">
                                <button type="submit" class="btn btn-outline btn-sm">Выйти</button>
                            </form>
                        <?php endif; ?>

                        <?php if ($isCreator && $game['play_state'] !== 'finished'): ?>
                            <form method="POST" action="delete_game.php" class="delete-game-form"
                                  onsubmit="return confirm('Удалить игру «<?= htmlspecialchars($game['title'], ENT_QUOTES, 'UTF-8') ?>»? Это действие необратимо.');">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="game_id" value="<?= (int)$game['id'] ?>">
                                <input type="hidden" name="game_title" value="<?= htmlspecialchars($game['title'], ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="back" value="activities.php">
                                <button type="submit" class="btn btn-danger btn-sm">🗑 Удалить</button>
                            </form>
                        <?php endif; ?>
                    </div>

                    <!-- Прозрачная ссылка поверх карточки: клик в любом месте открывает игру -->
                    <a href="game.php?id=<?= (int)$game['id'] ?>" class="card-link"
                       aria-label="Открыть игру <?= htmlspecialchars($game['title'], ENT_QUOTES, 'UTF-8') ?>"></a>
                </div>
            <?php endforeach; ?>

        </div>

    </div>
</div>

</body>
</html>
