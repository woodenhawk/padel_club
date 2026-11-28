<?php
// game.php — страница игры (и турнира): составы, команды, старт, счёт по сетам, Эло
require 'db.php';
require 'ranks.php';
require 'avatars.php';
require 'tournament_bracket.php';

if (!isset($_SESSION['user_id'])) {
    $_SESSION['errors'] = ['Сначала войдите в аккаунт.'];
    header('Location: index.php?tab=login');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$gameId = (int)($_GET['id'] ?? 0);

$stateLabels = [
        'upcoming' => 'Запланирована',
        'started'  => 'Идёт',
        'finished' => 'Завершена',
];

$typeLabels = [
        'training'   => 'Тренировка',
        'normal'     => 'Обычная игра',
        'rated'      => 'Рейтинговая',
        'tournament' => 'Турнир',
];

/**
 * Начисление Эло за рейтинговую игру.
 */
function applyElo(PDO $pdo, int $gameId, string $winner, array $scores): void
{
    $stmt = $pdo->prepare(
            'SELECT gp.user_id AS id, gp.team, u.rating
         FROM game_participants gp
         JOIN users u ON u.id = gp.user_id
         WHERE gp.game_id = ? AND gp.team IS NOT NULL'
    );
    $stmt->execute([$gameId]);
    $rows = $stmt->fetchAll();

    if (count($rows) < 4) {
        return;
    }

    $sumA = 0.0; $nA = 0;
    $sumB = 0.0; $nB = 0;
    foreach ($rows as $r) {
        if ($r['team'] === 'A') { $sumA += (float)$r['rating']; $nA++; }
        else                    { $sumB += (float)$r['rating']; $nB++; }
    }
    if (!$nA || !$nB) {
        return;
    }

    $avgA      = $sumA / $nA;
    $avgB      = $sumB / $nB;
    $expectedA = 1 / (1 + 10 ** (($avgB - $avgA) / 400));
    $expectedB = 1 - $expectedA;

    $setsA = 0; $setsB = 0;
    foreach ($scores as $s) {
        if ($s['a'] > $s['b']) { $setsA++; } else { $setsB++; }
    }

    if ($winner === 'A')     { $scoreA = 1.0; $scoreB = 0.0; }
    elseif ($winner === 'B') { $scoreA = 0.0; $scoreB = 1.0; }
    else                     { $scoreA = 0.5; $scoreB = 0.5; }

    $diff = abs($setsA - $setsB);
    $mult = [0 => 1.0, 1 => 1.0, 2 => 1.25, 3 => 1.5][$diff] ?? 1.0;

    $K      = 32;
    $deltaA = (int)round($K * $mult * ($scoreA - $expectedA));
    $deltaB = (int)round($K * $mult * ($scoreB - $expectedB));

    $upd  = $pdo->prepare('UPDATE users SET rating = rating + ? WHERE id = ?');
    $hist = $pdo->prepare('INSERT INTO rating_history (user_id, game_id, rating_after) VALUES (?, ?, ?)');
    foreach ($rows as $r) {
        $delta     = $r['team'] === 'A' ? $deltaA : $deltaB;
        $newRating = (int)$r['rating'] + $delta;

        $upd->execute([$delta, (int)$r['id']]);
        $hist->execute([(int)$r['id'], $gameId, $newRating]);
    }
}

// --- Обработка действий ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!checkCsrf($_POST['csrf_token'] ?? null)) {
        $_SESSION['errors'] = ['Ошибка безопасности: обновите страницу и попробуйте ещё раз.'];
        header('Location: activities.php');
        exit;
    }

    $stmt = $pdo->prepare('SELECT * FROM games WHERE id = ?');
    $stmt->execute([$gameId]);
    $game = $stmt->fetch();

    $back = 'game.php?id=' . $gameId;

    if (!$game) {
        $_SESSION['errors'] = ['Игра не найдена.'];
        header('Location: activities.php');
        exit;
    }

    $isTournament  = $game['type'] === 'tournament';
    $isCreator     = (int)$game['creator_id'] === $userId;
    $stmt = $pdo->prepare('SELECT 1 FROM game_participants WHERE game_id = ? AND user_id = ?');
    $stmt->execute([$gameId, $userId]);
    $isParticipant = (bool)$stmt->fetch();

    switch ($action) {

        // Присоединиться
        case 'join':
            if ($game['play_state'] !== 'upcoming') {
                $_SESSION['errors'] = ['К этой игре уже нельзя присоединиться.'];
            } elseif ($isParticipant) {
                $_SESSION['errors'] = ['Ты уже участвуешь в этой игре.'];
            } else {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM game_participants WHERE game_id = ?');
                $stmt->execute([$gameId]);

                // Турнир: 2 игрока на команду; обычная игра: 4
                $maxPlayers = $isTournament ? max(4, (int)($game['max_teams'] ?? 4)) * 2 : 4;

                if ((int)$stmt->fetchColumn() >= $maxPlayers) {
                    $_SESSION['errors'] = $isTournament
                            ? ['Все места заняты (' . $maxPlayers . ' игроков).']
                            : ['В игре уже 4 игрока.'];
                } else {
                    $stmt = $pdo->prepare('INSERT INTO game_participants (game_id, user_id) VALUES (?, ?)');
                    $stmt->execute([$gameId, $userId]);
                    $_SESSION['success'] = $isTournament
                            ? 'Ты записан! Теперь выбери номер команды.'
                            : 'Ты в игре! Выбери команду.';
                }
            }
            break;

        // Покинуть игру
        case 'leave':
            if (!$isParticipant) {
                $_SESSION['errors'] = ['Ты не участвуешь в этой игре.'];
            } elseif ($game['play_state'] !== 'upcoming') {
                $_SESSION['errors'] = ['Из начавшейся игры выйти нельзя.'];
            } else {
                $stmt = $pdo->prepare('DELETE FROM game_participants WHERE game_id = ? AND user_id = ?');
                $stmt->execute([$gameId, $userId]);
                $_SESSION['success'] = 'Ты покинул игру.';
            }
            break;

        // Выбрать команду
        case 'set_team':
            if (!$isParticipant) {
                $_SESSION['errors'] = ['Ты не участвуешь в этой игре.'];
            } elseif ($game['play_state'] !== 'upcoming') {
                $_SESSION['errors'] = ['Команды уже зафиксированы.'];
            } elseif ($isTournament) {
                // Турнир: выбор номера команды 1..N
                $teamNum = (int)($_POST['team_number'] ?? 0);
                $maxT    = (int)($game['max_teams'] ?? 4);

                if ($teamNum < 1 || $teamNum > $maxT) {
                    $_SESSION['errors'] = ['Неверный номер команды.'];
                } else {
                    $stmt = $pdo->prepare(
                            'SELECT COUNT(*) FROM game_participants WHERE game_id = ? AND team = ? AND user_id != ?'
                    );
                    $stmt->execute([$gameId, (string)$teamNum, $userId]);

                    if ((int)$stmt->fetchColumn() >= 2) {
                        $_SESSION['errors'] = ['В этой команде уже двое игроков.'];
                    } else {
                        $stmt = $pdo->prepare('UPDATE game_participants SET team = ? WHERE game_id = ? AND user_id = ?');
                        $stmt->execute([(string)$teamNum, $gameId, $userId]);
                        $_SESSION['success'] = 'Команда ' . $teamNum . ' сохранена.';

                        // Все команды укомплектованы? Стартуем
                        maybeStartTournament($pdo, $gameId, $maxT);
                    }
                }
            } else {
                // Обычная игра: A / B
                $team = $_POST['team'] ?? '';

                if (!in_array($team, ['A', 'B'], true)) {
                    $_SESSION['errors'] = ['Неверная команда.'];
                } else {
                    $stmt = $pdo->prepare(
                            'SELECT COUNT(*) FROM game_participants WHERE game_id = ? AND team = ? AND user_id != ?'
                    );
                    $stmt->execute([$gameId, $team, $userId]);

                    if ((int)$stmt->fetchColumn() >= 2) {
                        $_SESSION['errors'] = ['В этой команде уже двое игроков.'];
                    } else {
                        $stmt = $pdo->prepare('UPDATE game_participants SET team = ? WHERE game_id = ? AND user_id = ?');
                        $stmt->execute([$team, $gameId, $userId]);
                        $_SESSION['success'] = 'Команда сохранена: ' . $team;
                    }
                }
            }
            break;

        // Старт обычной игры (турнир стартует сам)
        case 'start':
            if (!$isCreator) {
                $_SESSION['errors'] = ['Начать игру может только её создатель.'];
            } elseif ($game['play_state'] !== 'upcoming') {
                $_SESSION['errors'] = ['Игру нельзя начать в текущем статусе.'];
            } else {
                $stmt = $pdo->prepare(
                        "SELECT COUNT(*) AS total,
                            SUM(team = 'A') AS teamA,
                            SUM(team = 'B') AS teamB
                     FROM game_participants WHERE game_id = ?"
                );
                $stmt->execute([$gameId]);
                $counts = $stmt->fetch();

                if ((int)$counts['total'] !== 4) {
                    $_SESSION['errors'] = ['Для старта нужно ровно 4 участника (сейчас: ' . (int)$counts['total'] . ').'];
                } elseif ((int)$counts['teamA'] !== 2 || (int)$counts['teamB'] !== 2) {
                    $_SESSION['errors'] = ['Команды должны быть по 2 игрока. Пусть все выберут команды.'];
                } else {
                    $stmt = $pdo->prepare("UPDATE games SET play_state = 'started' WHERE id = ?");
                    $stmt->execute([$gameId]);
                    $_SESSION['success'] = 'Игра началась! После матча внеси счёт по сетам.';
                }
            }
            break;

        // Победитель матча сетки (только турнир, только создатель)
        case 'match_winner':
            if (!$isTournament) {
                $_SESSION['errors'] = ['Это действие доступно только в турнире.'];
            } elseif (!$isCreator) {
                $_SESSION['errors'] = ['Определять победителя может только организатор турнира.'];
            } elseif ($game['play_state'] !== 'started') {
                $_SESSION['errors'] = ['Матчи можно отмечать, пока турнир идёт.'];
            } else {
                $matchId = (int)($_POST['match_id'] ?? 0);
                $side    = (int)($_POST['side'] ?? 0);

                if (!in_array($side, [1, 2], true)) {
                    $_SESSION['errors'] = ['Неверная сторона матча.'];
                } else {
                    $stmt = $pdo->prepare(
                            'SELECT tm.*, g.max_teams FROM tournament_matches tm
                         JOIN games g ON g.id = tm.game_id
                         WHERE tm.id = ? AND tm.game_id = ?'
                    );
                    $stmt->execute([$matchId, $gameId]);
                    $match = $stmt->fetch();

                    if (!$match || $match['team_a'] === null || $match['team_b'] === null || $match['winner'] !== null) {
                        $_SESSION['errors'] = ['Матч нельзя отметить: команды не определены или он уже сыгран.'];
                    } else {
                        $winTeam = $side === 1 ? (int)$match['team_a'] : (int)$match['team_b'];

                        $pdo->prepare('UPDATE tournament_matches SET winner = ? WHERE id = ?')
                                ->execute([$side, $matchId]);

                        $nextRound = (int)$match['round'] + 1;
                        $totalRounds = bracketRoundsCount((int)$match['max_teams']);

                        if ($nextRound > $totalRounds) {
                            // Финал сыгран — турнир завершён
                            $pdo->prepare("UPDATE games SET play_state = 'finished' WHERE id = ?")
                                    ->execute([$gameId]);
                            $_SESSION['success'] = 'Турнир завершён! 🏆';
                        } else {
                            $nextSlot = intdiv((int)$match['slot'] - 1, 2) + 1;
                            $column   = ((int)$match['slot'] % 2 === 1) ? 'team_a' : 'team_b';

                            $pdo->prepare(
                                    "UPDATE tournament_matches SET $column = ? WHERE game_id = ? AND round = ? AND slot = ?"
                            )->execute([$winTeam, $gameId, $nextRound, $nextSlot]);

                            $_SESSION['success'] = 'Победитель записан, команда прошла дальше!';
                        }
                    }
                }
            }
            break;

        // Внесение результатов (обычная игра)
        case 'submit_results':
            if ($isTournament) {
                $_SESSION['errors'] = ['В турнире счёт отмечается кнопкой «Победитель» на матче.'];
                break;
            }
            if (!$isCreator) {
                $_SESSION['errors'] = ['Внести счёт может только создатель игры.'];
            } elseif ($game['play_state'] !== 'started') {
                $_SESSION['errors'] = ['Счёт можно вносить только для идущей игры.'];
            } else {
                $plannedSets = (int)$game['sets'];
                $scores = [];

                for ($i = 1; $i <= $plannedSets; $i++) {
                    $rawA = $_POST['set_a_' . $i] ?? '';
                    $rawB = $_POST['set_b_' . $i] ?? '';

                    if ($rawA === '' || $rawB === '') {
                        $scores = [];
                        $_SESSION['errors'] = ['Заполни счёт всех ' . $plannedSets . ' сетов.'];
                        break;
                    }

                    $a = (int)$rawA;
                    $b = (int)$rawB;

                    if ($a < 0 || $a > 99 || $b < 0 || $b > 99) {
                        $scores = [];
                        $_SESSION['errors'] = ['Счёт сета — числа от 0 до 99.'];
                        break;
                    }

                    if ($a === $b) {
                        $scores = [];
                        $_SESSION['errors'] = ['В сете не может быть равного счёта.'];
                        break;
                    }

                    $scores[] = ['a' => $a, 'b' => $b];
                }

                if ($scores) {
                    $setsA = 0; $setsB = 0;
                    foreach ($scores as $s) {
                        if ($s['a'] > $s['b']) { $setsA++; } else { $setsB++; }
                    }
                    $winner = $setsA > $setsB ? 'A' : ($setsB > $setsA ? 'B' : 'draw');

                    try {
                        $pdo->beginTransaction();

                        $stmt = $pdo->prepare('DELETE FROM game_sets WHERE game_id = ?');
                        $stmt->execute([$gameId]);

                        $stmt = $pdo->prepare('INSERT INTO game_sets (game_id, set_number, score_a, score_b) VALUES (?, ?, ?, ?)');
                        foreach ($scores as $i => $s) {
                            $stmt->execute([$gameId, $i + 1, $s['a'], $s['b']]);
                        }

                        $stmt = $pdo->prepare("UPDATE games SET play_state = 'finished' WHERE id = ?");
                        $stmt->execute([$gameId]);

                        if ($game['type'] === 'rated') {
                            applyElo($pdo, $gameId, $winner, $scores);
                        }

                        $pdo->commit();
                        $_SESSION['success'] = 'Результаты сохранены!';
                    } catch (PDOException $e) {
                        $pdo->rollBack();
                        error_log('Submit results error: ' . $e->getMessage());
                        $_SESSION['errors'] = ['Не удалось сохранить результаты. Попробуйте позже.'];
                    }
                }
            }
            break;
    }

    header('Location: ' . $back);
    exit;
}

// --- Загрузка данных для отображения ---
$stmt = $pdo->prepare('SELECT * FROM games WHERE id = ?');
$stmt->execute([$gameId]);
$game = $stmt->fetch();

if (!$game) {
    $errors = $_SESSION['errors'] ?? [];
    unset($_SESSION['errors']);
    ?>
    <!DOCTYPE html>
    <html lang="ru">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Игра не найдена — Падел-клуб</title>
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

    <?php $currentPage = 'games'; ?>
    <?php require 'nav.php'; ?>

    <div class="container container-wide">
        <div class="card">
            <h1>Игра не найдена</h1>
            <?php foreach ($errors as $e): ?>
                <p class="empty-note"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endforeach; ?>
            <div class="actions">
                <a href="activities.php" class="btn">К активностям</a>
            </div>
        </div>
    </div>
    </body>
    </html>
    <?php
    exit;
}

$isTournament = $game['type'] === 'tournament';
$maxT         = $isTournament ? max(4, (int)($game['max_teams'] ?? 4)) : 0;
$maxPlayers   = $isTournament ? $maxT * 2 : 4;

$isCreator = (int)$game['creator_id'] === $userId;
$stmt = $pdo->prepare('SELECT 1 FROM game_participants WHERE game_id = ? AND user_id = ?');
$stmt->execute([$gameId, $userId]);
$isParticipant = (bool)$stmt->fetch();

$stmt = $pdo->prepare(
        'SELECT gp.user_id, gp.team, u.name, u.rating
     FROM game_participants gp
     JOIN users u ON u.id = gp.user_id
     WHERE gp.game_id = ?
     ORDER BY gp.team IS NULL, gp.team + 0, u.name'
);
$stmt->execute([$gameId]);
$participants = $stmt->fetchAll();

$sets = [];
if (!$isTournament) {
    $stmt = $pdo->prepare('SELECT set_number, score_a, score_b FROM game_sets WHERE game_id = ? ORDER BY set_number');
    $stmt->execute([$gameId]);
    $sets = $stmt->fetchAll();
}

$myTeam = null;
foreach ($participants as $p) {
    if ((int)$p['user_id'] === $userId) {
        $myTeam = $p['team'];
        break;
    }
}

if ($isTournament) {
    // Команды по номерам: 1..N
    $teamsByNum = [];
    foreach ($participants as $p) {
        if ($p['team'] !== null) {
            $teamsByNum[(int)$p['team']][] = $p;
        }
    }
    ksort($teamsByNum);
} else {
    $teamA  = array_values(array_filter($participants, fn($p) => $p['team'] === 'A'));
    $teamB  = array_values(array_filter($participants, fn($p) => $p['team'] === 'B'));
    $noTeam = array_values(array_filter($participants, fn($p) => $p['team'] === null));

    $setsA = 0; $setsB = 0;
    foreach ($sets as $s) {
        if ((int)$s['score_a'] > (int)$s['score_b']) { $setsA++; } else { $setsB++; }
    }
}

$errors  = $_SESSION['errors']  ?? [];
$success = $_SESSION['success'] ?? '';
unset($_SESSION['errors'], $_SESSION['success']);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($game['title'], ENT_QUOTES, 'UTF-8') ?> — Падел-клуб</title>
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

<?php $currentPage = $isTournament ? 'tournaments' : 'game'; ?>
<?php require 'nav.php'; ?>

<div class="container container-wide">
    <div class="card">

        <h1><?= htmlspecialchars($game['title'], ENT_QUOTES, 'UTF-8') ?></h1>

        <?php
        $dur = (int)($game['duration'] ?? 0);
        $durLabel = [60 => '1 час', 90 => '1,5 часа', 120 => '2 часа'][$dur] ?? $dur . ' мин';
        ?>
        <div class="game-meta game-meta-top">
            <span class="badge-state-<?= $game['play_state'] ?>"><?= $stateLabels[$game['play_state']] ?></span>
            <span>📅 <?= htmlspecialchars(date('d.m.Y, H:i', strtotime($game['game_time'])), ENT_QUOTES, 'UTF-8') ?></span>
            <span>📍 <?= htmlspecialchars($game['place'], ENT_QUOTES, 'UTF-8') ?></span>
            <span>🏷️ <?= $typeLabels[$game['type']] ?> · <?= $durLabel ?></span>
            <span>👥 <?= count($participants) ?> / <?= $maxPlayers ?></span>
            <?php if (!empty($game['invite_code'])): ?>
                <span>🔑 код: <code id="game-invite"><?= htmlspecialchars($game['invite_code'], ENT_QUOTES, 'UTF-8') ?></code>
                    <button type="button" class="btn btn-sm"
                            onclick="navigator.clipboard.writeText(document.getElementById('game-invite').textContent)">
                        скопировать
                    </button>
                </span>
            <?php endif; ?>
        </div>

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

        <!-- Кнопки участия -->
        <div class="actions">
            <?php if (!$isParticipant && $game['play_state'] === 'upcoming' && count($participants) < $maxPlayers): ?>
                <form method="POST" class="inline-form">
                    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                    <input type="hidden" name="action" value="join">
                    <button type="submit" class="btn"><?= $isTournament ? 'Записаться на турнир' : 'Присоединиться' ?></button>
                </form>
            <?php endif; ?>

            <?php if ($isParticipant && $game['play_state'] === 'upcoming'): ?>
                <form method="POST" class="inline-form">
                    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                    <input type="hidden" name="action" value="leave">
                    <button type="submit" class="btn btn-outline"><?= $isTournament ? 'Снять заявку' : 'Выйти из игры' ?></button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($isTournament): ?>
            <!-- ================= ТУРНИР ================= -->

            <!-- Составы команд по номерам -->
            <h2 class="section-title">Составы</h2>

            <?php if (!$teamsByNum): ?>
                <p class="empty-note">Никто ещё не выбрал команду. Запишись и выбери номер!</p>
            <?php else: ?>
                <div class="teams-grid tournament-teams-grid">
                    <?php for ($i = 1; $i <= $maxT; $i++): $members = $teamsByNum[$i] ?? []; ?>
                        <div class="team-box<?= $myTeam !== null && (int)$myTeam === $i ? ' my-team-box' : '' ?>">
                            <h3 class="team-name">Команда <?= $i ?><?= $myTeam !== null && (int)$myTeam === $i ? ' · твоя' : '' ?></h3>
                            <?php if (!$members): ?>
                                <p class="team-empty">Свободно</p>
                            <?php else: ?>
                                <?php foreach ($members as $p):
                                    $r = getRank((float)$p['rating']); ?>
                                    <div class="team-player">
                                        <span><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="team-rating"><?= $r['icon'] ?> <?= (int)$p['rating'] ?></span>
                                    </div>
                                <?php endforeach; ?>
                                <?php if (count($members) < 2): ?>
                                    <p class="team-empty">Ждёт партнёра</p>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>

            <!-- Выбор номера команды -->
            <?php if ($isParticipant && $game['play_state'] === 'upcoming'): ?>
                <form method="POST" class="team-choice-form">
                    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                    <input type="hidden" name="action" value="set_team">
                    <p class="form-hint">Твоя команда (пара игроков на номер):</p>
                    <div class="choice-row">
                        <?php for ($i = 1; $i <= $maxT; $i++):
                            $cnt = count($teamsByNum[$i] ?? []);
                            $full = $cnt >= 2 && $myTeam !== null && (int)$myTeam === $i ? false : $cnt >= 2;
                            ?>
                            <label class="choice-item">
                                <input type="radio" name="team_number" value="<?= $i ?>"
                                        <?= $myTeam !== null && (int)$myTeam === $i ? 'checked' : '' ?>>
                                <span><?= $i ?><?= $full ? ' 🔒' : '' ?></span>
                            </label>
                        <?php endfor; ?>
                        <button type="submit" class="btn btn-sm">Сохранить</button>
                    </div>
                    <p class="form-hint">🔒 — команда уже занята двумя игроками</p>
                </form>
            <?php endif; ?>

            <!-- Сетка турнира -->
            <h2 class="section-title">Сетка турнира</h2>
            <?= renderBracket($pdo, $gameId, $maxT, [
                'isCreator' => $isCreator,
                'live'      => $game['play_state'] === 'started',
                'csrf'      => csrfToken(),
        ]) ?>

            <?php if ($isCreator && $game['play_state'] === 'upcoming'): ?>
                <div class="start-block">
                    <p class="empty-note">Турнир начнётся автоматически, как только все <?= $maxT ?> команд(ы) наберут по 2 игрока.</p>
                </div>
            <?php endif; ?>

            <div class="actions">
                <a href="tournaments.php" class="btn btn-outline">К турнирам</a>
            </div>

        <?php else: ?>
            <!-- ================= ОБЫЧНАЯ ИГРА ================= -->

            <!-- Составы -->
            <h2 class="section-title">Составы</h2>

            <div class="teams-grid">
                <div class="team-box">
                    <h3 class="team-name">🛡️ Команда A <?= $myTeam === 'A' ? '· твоя' : '' ?></h3>
                    <?php if (!$teamA): ?>
                        <p class="empty-note">Пока пусто</p>
                    <?php endif; ?>
                    <?php foreach ($teamA as $p):
                        $r = getRank((float)$p['rating']); ?>
                        <div class="team-player">
                            <span><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="team-rating"><?= $r['icon'] ?> <?= (int)$p['rating'] ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="team-box">
                    <h3 class="team-name">🛡️ Команда B <?= $myTeam === 'B' ? '· твоя' : '' ?></h3>
                    <?php if (!$teamB): ?>
                        <p class="empty-note">Пока пусто</p>
                    <?php endif; ?>
                    <?php foreach ($teamB as $p):
                        $r = getRank((float)$p['rating']); ?>
                        <div class="team-player">
                            <span><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="team-rating"><?= $r['icon'] ?> <?= (int)$p['rating'] ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php if ($noTeam): ?>
                <h3 class="team-name">Без команды</h3>
                <?php foreach ($noTeam as $p):
                    $r = getRank((float)$p['rating']); ?>
                    <div class="team-player team-player-alone">
                        <span><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="team-rating"><?= $r['icon'] ?> <?= (int)$p['rating'] ?></span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <!-- Выбор своей команды -->
            <?php if ($isParticipant && $game['play_state'] === 'upcoming'): ?>
                <form method="POST" class="team-choice-form">
                    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                    <input type="hidden" name="action" value="set_team">
                    <p class="form-hint">Твоя команда:</p>
                    <div class="choice-row">
                        <label class="choice-item">
                            <input type="radio" name="team" value="A" <?= $myTeam === 'A' ? 'checked' : '' ?>>
                            <span>Команда A</span>
                        </label>
                        <label class="choice-item">
                            <input type="radio" name="team" value="B" <?= $myTeam === 'B' ? 'checked' : '' ?>>
                            <span>Команда B</span>
                        </label>
                        <button type="submit" class="btn btn-sm">Сохранить</button>
                    </div>
                </form>
            <?php endif; ?>

            <!-- Старт игры (создатель) -->
            <?php if ($isCreator && $game['play_state'] === 'upcoming'): ?>
                <div class="start-block">
                    <?php if (count($participants) === 4 && count($teamA) === 2 && count($teamB) === 2): ?>
                        <form method="POST" class="inline-form">
                            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                            <input type="hidden" name="action" value="start">
                            <button type="submit" class="btn">▶ Начать игру</button>
                        </form>
                    <?php else: ?>
                        <p class="empty-note">Для старта нужно 4 участника и команды по 2 игрока.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- Внесение счёта (создатель, идущая игра) -->
            <?php if ($isCreator && $game['play_state'] === 'started'): ?>
                <h2 class="section-title">Счёт по сетам</h2>
                <form method="POST" class="score-form">
                    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                    <input type="hidden" name="action" value="submit_results">
                    <?php for ($i = 1; $i <= (int)$game['sets']; $i++): ?>
                        <div class="score-row">
                            <span class="score-label">Сет <?= $i ?></span>
                            <input type="number" name="set_a_<?= $i ?>" min="0" max="99" placeholder="A" required>
                            <span class="score-sep">:</span>
                            <input type="number" name="set_b_<?= $i ?>" min="0" max="99" placeholder="B" required>
                        </div>
                    <?php endfor; ?>
                    <button type="submit" class="btn">Завершить игру и сохранить</button>
                </form>
            <?php endif; ?>

            <!-- Результаты -->
            <?php if ($game['play_state'] === 'finished' && $sets): ?>
                <h2 class="section-title">Результат</h2>

                <?php if ($setsA > $setsB): ?>
                    <div class="result-chip result-win">🏆 Победа команды A (<?= $setsA ?>:<?= $setsB ?> по сетам)</div>
                <?php elseif ($setsB > $setsA): ?>
                    <div class="result-chip result-win">🏆 Победа команды B (<?= $setsB ?>:<?= $setsA ?> по сетам)</div>
                <?php else: ?>
                    <div class="result-chip result-draw">🤝 Ничья (<?= $setsA ?>:<?= $setsB ?> по сетам)</div>
                <?php endif; ?>

                <div class="sets-table">
                    <?php foreach ($sets as $s): ?>
                        <div class="score-row score-row-static">
                            <span class="score-label">Сет <?= (int)$s['set_number'] ?></span>
                            <span class="score-value"><?= (int)$s['score_a'] ?></span>
                            <span class="score-sep">:</span>
                            <span class="score-value"><?= (int)$s['score_b'] ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if ($game['type'] !== 'rated'): ?>
                    <p class="form-hint">Это <?= $typeLabels[$game['type'] === 'training' ? 'training' : 'normal'] ?> — рейтинг за неё не начисляется.</p>
                <?php endif; ?>
            <?php endif; ?>

            <div class="actions">
                <a href="activities.php" class="btn btn-outline">К активностям</a>
            </div>
        <?php endif; ?>

    </div>
</div>

</body>
</html>
