<?php
// profile.php — личный кабинет: данные, статистика, график рейтинга, мои игры
require 'db.php';
require 'ranks.php';
require 'rating_chart.php';
require_once 'avatars.php';
if (!isset($_SESSION['user_id'])) {
    $_SESSION['errors'] = ['Сначала войдите в аккаунт.'];
    header('Location: index.php?tab=login');
    exit;
}

// Свежие данные из БД (рейтинг мог измениться после игр)
$stmt = $pdo->prepare('SELECT id, mail, name, avatar, rating, created_at FROM users WHERE id = ?');
$stmt->execute([(int)$_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user) {
    session_destroy();
    header('Location: index.php');
    exit;
}

// Держим сессию в актуальном состоянии
$_SESSION['user_name']   = $user['name'];
$_SESSION['user_rating'] = (int)$user['rating'];

$rank   = getRank((float)$user['rating']);
$userId = (int)$user['id'];

// --- Загрузка аватара ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_avatar') {
    if (!checkCsrf($_POST['csrf_token'] ?? null)) {
        $_SESSION['errors'] = ['Ошибка безопасности: обновите страницу и попробуйте ещё раз.'];
        header('Location: profile.php');
        exit;
    }

    if (($_POST['remove'] ?? '') === '1') {
        if (!empty($user['avatar']) && file_exists(__DIR__ . '/uploads/' . $user['avatar'])) {
            unlink(__DIR__ . '/uploads/' . $user['avatar']);
        }
        $stmt = $pdo->prepare('UPDATE users SET avatar = NULL WHERE id = ?');
        $stmt->execute([$userId]);
        $_SESSION['success'] = 'Аватар удалён.';
        header('Location: profile.php');
        exit;
    }

    if (!empty($_FILES['avatar']['tmp_name'])) {
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $info = getimagesize($_FILES['avatar']['tmp_name']);

        if ($info === false || !isset($allowed[$info['mime']])) {
            $_SESSION['errors'] = ['Только JPG, PNG или WebP.'];
        } elseif ($_FILES['avatar']['size'] > 5 * 1024 * 1024) {
            $_SESSION['errors'] = ['Файл больше 5 МБ.'];
        } else {
            $filename = 'avatar_' . $userId . '_' . time() . '.' . $allowed[$info['mime']];

            if (!is_dir(__DIR__ . '/uploads')) {
                mkdir(__DIR__ . '/uploads', 0755, true);
            }

            if (move_uploaded_file($_FILES['avatar']['tmp_name'], __DIR__ . '/uploads/' . $filename)) {
                if (!empty($user['avatar']) && file_exists(__DIR__ . '/uploads/' . $user['avatar'])) {
                    unlink(__DIR__ . '/uploads/' . $user['avatar']);
                }
                $stmt = $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?');
                $stmt->execute([$filename, $userId]);
                $_SESSION['success'] = 'Аватар обновлён.';
            } else {
                $_SESSION['errors'] = ['Не удалось сохранить файл.'];
            }
        }
    } else {
        $_SESSION['errors'] = ['Выберите файл.'];
    }

    header('Location: profile.php');
    exit;
}


// --- История рейтинга для графика ---
$stmt = $pdo->prepare(
        'SELECT rating_after, created_at FROM rating_history
     WHERE user_id = ?
     ORDER BY created_at ASC'
);
$stmt->execute([$userId]);

$chartPoints = [];
foreach ($stmt->fetchAll() as $row) {
    $chartPoints[] = [
            'date'   => date('d.m', strtotime($row['created_at'])),
            'rating' => (int)$row['rating_after'],
    ];
}
$chart = buildRatingChart($chartPoints);

// --- Мои игры: участником которых я являюсь (создатель тоже участник) ---
$stmt = $pdo->prepare(
        'SELECT g.id, g.title, g.game_time, g.type, g.play_state, g.duration, g.place,
            u.name AS creator_name,
            gp.team AS my_team
     FROM games g
     JOIN users u ON u.id = g.creator_id
     LEFT JOIN game_participants gp
        ON gp.game_id = g.id AND gp.user_id = :uid
     WHERE g.creator_id = :uid2 OR gp.user_id IS NOT NULL
     ORDER BY
        CASE g.play_state
            WHEN "started"  THEN 0
            WHEN "upcoming" THEN 1
            WHEN "finished" THEN 2
        END,
        g.game_time DESC'
);
$stmt->execute([':uid' => $userId, ':uid2' => $userId]);
$myGames = $stmt->fetchAll();


// --- Результаты и соперники для моих игр ---
$myResults = []; // game_id => [my_sets, opp_sets, сеты для показа]

if ($myGames) {
    $ids = array_map(fn($g) => (int)$g['id'], $myGames);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    // Все сеты этих игр
    $stmt = $pdo->prepare(
            "SELECT game_id, set_number, score_a, score_b
         FROM game_sets
         WHERE game_id IN ($placeholders)
         ORDER BY game_id, set_number"
    );
    $stmt->execute($ids);

    $gamesSets = [];
    foreach ($stmt->fetchAll() as $s) {
        $gamesSets[(int)$s['game_id']][] = [
                'a' => (int)$s['score_a'],
                'b' => (int)$s['score_b'],
        ];
    }

    // Все участники этих игр (чтобы понять, кто против моей команды)
    $stmt = $pdo->prepare(
            "SELECT game_id, team FROM game_participants
         WHERE game_id IN ($placeholders) AND team IS NOT NULL"
    );
    $stmt->execute($ids);

    $gamesTeams = [];
    foreach ($stmt->fetchAll() as $p) {
        $gamesTeams[(int)$p['game_id']][$p['team']] = true;
    }

    foreach ($myGames as $g) {
        $gid = (int)$g['id'];
        $myTeam = $g['my_team'];

        if ($g['play_state'] !== 'finished' || !$myTeam) {
            $myResults[$gid] = null;
            continue;
        }

        // score_a — всегда счёт команды A, score_b — команды B;
        // пересчитываем сеты с точки зрения моей команды
        $mySets  = 0;
        $oppSets = 0;
        $shown   = [];
        foreach ($gamesSets[$gid] ?? [] as $s) {
            $myScore  = $myTeam === 'A' ? $s['a'] : $s['b'];
            $oppScore = $myTeam === 'A' ? $s['b'] : $s['a'];

            $myScore > $oppScore ? $mySets++ : $oppSets++;
            $shown[] = $myScore . ':' . $oppScore;
        }

        $myResults[$gid] = [
                'my_sets'  => $mySets,
                'opp_sets' => $oppSets,
                'shown'    => $shown,
        ];
    }
}

// --- Статистика по завершённым играм ---
$played = 0; $wins = 0; $losses = 0;
foreach ($myResults as $res) {
    if ($res === null) {
        continue;
    }
    $played++;
    if ($res['my_sets'] > $res['opp_sets'])    { $wins++; }
    elseif ($res['my_sets'] < $res['opp_sets']) { $losses++; }
}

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

// Ярлыки длительности игры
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
    <title>Профиль — Падел-клуб</title>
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

<?php $currentPage = 'profile'; ?>
<?php require 'nav.php'; ?>

<div class="container container-wide">
    <div class="card">

        <h1>Личный кабинет</h1>
        <p class="subtitle">Твой профиль в клубе</p>
        <form method="POST" action="profile.php" enctype="multipart/form-data" class="avatar-form">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="upload_avatar">
            <div class="avatar-big"><?= renderAvatar($user, 96) ?></div>
            <div class="avatar-controls">
                <label class="btn btn-outline btn-sm">
                    Выбрать фото
                    <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp" hidden
                           onchange="this.form.submit()">
                </label>
                <?php if (!empty($user['avatar'])): ?>
                    <button type="submit" name="remove" value="1" class="btn btn-sm">Удалить</button>
                <?php endif; ?>
            </div>
        </form>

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

        <div class="profile-info">
            <div class="info-row">
                <span class="info-label">Имя</span>
                <span class="info-value"><?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div class="info-row">
                <span class="info-label">Email</span>
                <span class="info-value"><?= htmlspecialchars($user['mail'], ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div class="info-row">
                <span class="info-label">Рейтинг</span>
                <span class="info-value">
                    <span class="rank-badge"><?= $rank['icon'] ?> <?= $rank['name'] ?></span>
                    <?= (int)$user['rating'] ?>
                </span>
            </div>
            <div class="info-row">
                <span class="info-label">Дата регистрации</span>
                <span class="info-value"><?= htmlspecialchars(date('d.m.Y', strtotime($user['created_at'])), ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </div>

        <!-- Мини-статистика -->
        <div class="stats-row">
            <div class="stat-box">
                <span class="stat-num"><?= $played ?></span>
                <span class="stat-label">сыграно</span>
            </div>
            <div class="stat-box stat-win">
                <span class="stat-num"><?= $wins ?></span>
                <span class="stat-label">побед</span>
            </div>
            <div class="stat-box stat-loss">
                <span class="stat-num"><?= $losses ?></span>
                <span class="stat-label">поражений</span>
            </div>
        </div>

        <!-- Динамика рейтинга -->
        <?php if ($chart): ?>
            <h2 class="section-title">Динамика рейтинга</h2>
            <div class="rating-chart"><?= $chart ?></div>
        <?php endif; ?>

        <!-- Мои игры -->
        <h2 class="section-title">Мои игры</h2>

        <div class="games-list">
            <?php if (!$myGames): ?>
                <p class="empty-note">Ты ещё не участвуешь ни в одной игре.
                    Загляни в <a href="activities.php" class="inline-link">активности</a>!</p>
            <?php endif; ?>

            <?php foreach ($myGames as $g): ?>
                <?php
                $gid = (int)$g['id'];
                $res = $myResults[$gid] ?? null;
                $dur = (int)($g['duration'] ?? 0);
                $durLabel = $durationLabels[$dur] ?? $dur . ' мин';
                ?>
                <a href="game.php?id=<?= $gid ?>" class="game-card game-card-link">
                    <div class="game-header">
                        <span class="game-title"><?= htmlspecialchars($g['title'], ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="badge-state-<?= $g['play_state'] ?> game-state-chip-soft">
                            <?= $stateLabels[$g['play_state']] ?>
                        </span>
                    </div>
                    <div class="game-meta">
                        <span>📅 <?= htmlspecialchars(date('d.m.Y, H:i', strtotime($g['game_time'])), ENT_QUOTES, 'UTF-8') ?></span>
                        <span>📍 <?= htmlspecialchars($g['place'], ENT_QUOTES, 'UTF-8') ?></span>
                        <span>🏷️ <?= $typeLabels[$g['type']] ?> · <?= $durLabel ?></span>
                        <?php if ($g['my_team']): ?>
                            <span>🛡️ твоя команда: <?= htmlspecialchars($g['my_team'], ENT_QUOTES, 'UTF-8') ?></span>
                        <?php else: ?>
                            <span>🛡️ команда ещё не выбрана</span>
                        <?php endif; ?>
                    </div>

                    <?php if ($res !== null): ?>
                        <?php if ($res['my_sets'] > $res['opp_sets']): ?>
                            <div class="result-chip result-win">🏆 Победа <?= implode(', ', $res['shown']) ?></div>
                        <?php elseif ($res['my_sets'] < $res['opp_sets']): ?>
                            <div class="result-chip result-loss">Поражение <?= implode(', ', $res['shown']) ?></div>
                        <?php else: ?>
                            <div class="result-chip result-draw">🤝 Ничья <?= implode(', ', $res['shown']) ?></div>
                        <?php endif; ?>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="actions">
            <a href="activities.php" class="btn">К активностям</a>
            <a href="logout.php" class="btn btn-outline">Выйти</a>
        </div>

    </div>
</div>

</body>
</html>
