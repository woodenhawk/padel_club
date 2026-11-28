<?php
// create_game.php — форма создания своей игры (или турнира: ?type=tournament)
ini_set('display_errors', '1');
error_reporting(E_ALL);

require 'db.php';
require 'avatars.php';
require 'tournament_bracket.php';
if (!isset($_SESSION['user_id'])) {
    $_SESSION['errors'] = ['Сначала войдите в аккаунт.'];
    header('Location: index.php?tab=login');
    exit;
}

$user = currentUser($pdo);
$userName = $user['name'] ?? 'Игрок';

// Справочник клубов по городам: ['Москва' => [...], 'Сочи' => [...], ...]
$padelLocations = require __DIR__ . '/locations.php';

// Турнир создаётся только со вкладки «Турниры»
$isTournament = (($_GET['type'] ?? '') === 'tournament') || (($_POST['is_tournament'] ?? '') === '1');


// Куда возвращать
$backUrl = $isTournament ? 'tournaments.php' : 'create_game.php';

// --- Обработка отправки формы ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $errors = [];

    $title       = trim($_POST['title'] ?? '');
    $gameTime    = trim($_POST['game_time'] ?? '');
    $gameType    = $isTournament ? 'tournament' : ($_POST['game_type'] ?? '');
    $status      = $_POST['status'] ?? '';
    $place       = trim($_POST['place'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $lat         = ($_POST['lat'] ?? '') !== '' ? (float)$_POST['lat'] : null;
    $lng         = ($_POST['lng'] ?? '') !== '' ? (float)$_POST['lng'] : null;
    $allowed     = [60, 90, 120];
    $duration    = (int)($_POST['duration'] ?? 60);
    if (!in_array($duration, $allowed, true)) {
        $duration = 60;
    }

    $city = trim($_POST['city'] ?? '');

    $ratingMin = ($_POST['rating_min'] ?? '') !== '' ? (int)$_POST['rating_min'] : 0;
    $ratingMax = ($_POST['rating_max'] ?? '') !== '' ? (int)$_POST['rating_max'] : null;

    $teamsChange = $_POST['teams_change'] ?? '';
    $sets        = $_POST['sets'] ?? '';

    $maxTeams = $isTournament ? (int)($_POST['max_teams'] ?? 4) : 0;

    $allowedTypes  = ['training', 'normal', 'rated'];
    $allowedStatus = ['open', 'closed'];

    if (mb_strlen($title) < 3 || mb_strlen($title) > 100) {
        $errors[] = 'Название должно быть от 3 до 100 символов.';
    }
    if ($gameTime === '') {
        $errors[] = 'Укажите дату и время игры.';
    } elseif (strtotime($gameTime) === false || strtotime($gameTime) < time()) {
        $errors[] = 'Дата и время игры должны быть в будущем.';
    }
    if (!$isTournament && !in_array($gameType, $allowedTypes, true)) {
        $errors[] = 'Выберите тип игры.';
    }
    if (!in_array($status, $allowedStatus, true)) {
        $errors[] = 'Выберите статус игры.';
    }
    if ($city === '' || !array_key_exists($city, $padelLocations)) {
        $errors[] = 'Выбери город из списка.';
    }
    if (mb_strlen($place) < 3) {
        $errors[] = 'Укажите место проведения.';
    }
    if (mb_strlen($description) > 500) {
        $errors[] = 'Описание не длиннее 500 символов.';
    }
    if ($ratingMin < 0) {
        $errors[] = 'Минимальный рейтинг не может быть отрицательным.';
    }
    if ($ratingMax !== null && $ratingMin > $ratingMax) {
        $errors[] = 'Минимальный рейтинг не может быть больше максимального.';
    }
    if ($teamsChange !== 'yes' && $teamsChange !== 'no') {
        $errors[] = 'Укажите, будут ли команды меняться.';
    }
    if (!in_array($sets, ['1', '2', '3', '5'], true)) {
        $errors[] = 'Выберите количество сетов.';
    }
    if ($isTournament && !in_array($maxTeams, [4, 8, 16, 32], true)) {
        $errors[] = 'Количество команд должно быть 4, 8, 16 или 32.';
    }

    if ($errors) {
        $_SESSION['errors'] = $errors;
        $_SESSION['form_data'] = $_POST;
        header('Location: ' . $backUrl . ($isTournament ? '?type=tournament' : ''));
        exit;
    }

    // Код приглашения — у каждой игры
    $code = null;
    do {
        $code = strtoupper(bin2hex(random_bytes(3)));
        $check = $pdo->prepare('SELECT id FROM games WHERE invite_code = ?');
        $check->execute([$code]);
    } while ($check->fetch());

    // MySQL ждёт формат 'YYYY-MM-DD HH:MM:SS'
    $gameTimeSql = str_replace('T', ' ', $gameTime) . ':00';

    $stmt = $pdo->prepare(
            'INSERT INTO games
        (creator_id, title, game_time, type, status, place, description, lat, lng,
         rating_min, rating_max, duration, invite_code, city, max_teams)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
            $_SESSION['user_id'],
            $title,
            $gameTimeSql,
            $gameType,
            $status,
            $place,
            $description !== '' ? $description : null,
            $lat,
            $lng,
            $ratingMin,
            $ratingMax,
            $duration,
            $code,
            $city,
            $maxTeams ?: null,
    ]);

    $gameId = (int)$pdo->lastInsertId();

    // Создатель пока без команды — выберёт её на странице игры
    $stmt = $pdo->prepare('INSERT INTO game_participants (game_id, user_id, team) VALUES (?, ?, NULL)');
    $stmt->execute([$gameId, $_SESSION['user_id']]);

    if ($isTournament) {
        generateBracket($pdo, $gameId, $maxTeams);
        $_SESSION['success'] = 'Турнир «' . $title . '» создан! Сетка на ' . $maxTeams . ' команд(ы) сформирована.';
        header('Location: tournaments.php');
    } else {
        $_SESSION['success'] = 'Игра «' . $title . '» создана! Код для друзей: ' . $code;
        header('Location: activities.php');
    }
    exit;
}

$errors = $_SESSION['errors']    ?? [];
$old    = $_SESSION['form_data'] ?? [];
unset($_SESSION['errors'], $_SESSION['form_data']);

$selectedCity = $old['city'] ?? '';
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $isTournament ? 'Создать турнир' : 'Создать игру' ?> — Падел-клуб</title>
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

<?php $currentPage = $isTournament ? 'tournaments' : 'create'; ?>
<?php require 'nav.php'; ?>

<div class="container container-wide">
    <div class="card">

        <h1><?= $isTournament ? 'Создать турнир' : 'Создать игру' ?></h1>
        <p class="subtitle"><?= $isTournament ? 'Организуй соревнование — собирай участников' : 'Заполни детали — и собирай игроков' ?></p>

        <?php if ($errors): ?>
            <div class="message error-box">
                <?php foreach ($errors as $e): ?>
                    <p><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="create_game.php<?= $isTournament ? '?type=tournament' : '' ?>">

            <?php if ($isTournament): ?>
                <input type="hidden" name="is_tournament" value="1">
            <?php endif; ?>


            <div class="form-group">
                <label for="title"><?= $isTournament ? 'Название турнира' : 'Название игры' ?></label>
                <input type="text" id="title" name="title" required maxlength="100"
                       placeholder="<?= $isTournament ? 'Например: Кубок падел-клуба' : 'Например: Вечерний даблс' ?>"
                       value="<?= htmlspecialchars($old['title'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <div class="form-group">
                <label for="description">Описание (необязательно)</label>
                <textarea id="description" name="description" rows="3" maxlength="500"
                          placeholder="Условия, инвентарь, атмосферные заметки…"><?= htmlspecialchars($old['description'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>

            <div class="form-group">
                <label for="game_time">Дата и время</label>
                <input type="datetime-local" id="game_time" name="game_time" required
                       value="<?= htmlspecialchars($old['game_time'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <?php if ($isTournament): ?>
                <div class="form-group">
                    <label for="max_teams">Количество команд</label>
                    <select name="max_teams" id="max_teams" required>
                        <?php $oldTeams = $old['max_teams'] ?? '4'; ?>
                        <option value="4"  <?= $oldTeams === '4'  ? 'selected' : '' ?>>4 команды (8 игроков)</option>
                        <option value="8"  <?= $oldTeams === '8'  ? 'selected' : '' ?>>8 команд (16 игроков)</option>
                        <option value="16" <?= $oldTeams === '16' ? 'selected' : '' ?>>16 команд (32 игрока)</option>
                        <option value="32" <?= $oldTeams === '32' ? 'selected' : '' ?>>32 команды (64 игрока)</option>
                    </select>
                    <p class="form-hint">Каждая команда — пара игроков. Сетка нарисуется сразу после создания.</p>
                </div>
            <?php else: ?>
                <div class="form-group">
                    <label>Тип игры</label>
                    <div class="choice-row">
                        <label class="choice-item">
                            <input type="radio" name="game_type" value="training"
                                    <?= ($old['game_type'] ?? '') === 'training' ? 'checked' : '' ?> required>
                            <span>Тренировка</span>
                        </label>
                        <label class="choice-item">
                            <input type="radio" name="game_type" value="normal"
                                    <?= ($old['game_type'] ?? 'normal') === 'normal' ? 'checked' : '' ?>>
                            <span>Обычная игра</span>
                        </label>
                        <label class="choice-item">
                            <input type="radio" name="game_type" value="rated"
                                    <?= ($old['game_type'] ?? '') === 'rated' ? 'checked' : '' ?>>
                            <span>Рейтинговая</span>
                        </label>
                    </div>
                </div>
            <?php endif; ?>

            <div class="form-group">
                <label>Статус</label>
                <div class="choice-row">
                    <label class="choice-item">
                        <input type="radio" name="status" value="open"
                                <?= ($old['status'] ?? 'open') === 'open' ? 'checked' : '' ?> required>
                        <span>Открытая</span>
                    </label>
                    <label class="choice-item">
                        <input type="radio" name="status" value="closed"
                                <?= ($old['status'] ?? '') === 'closed' ? 'checked' : '' ?>>
                        <span>Закрытая (по коду)</span>
                    </label>
                </div>
            </div>

            <div class="form-group">
                <label for="game-city">Город</label>
                <select name="city" id="game-city" required>
                    <option value="">— выбери город —</option>
                    <?php foreach ($padelLocations as $cityName => $clubs): ?>
                        <option value="<?= htmlspecialchars($cityName, ENT_QUOTES, 'UTF-8') ?>"
                                <?= $selectedCity === $cityName ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cityName, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="game-place">Клуб / корт</label>
                <input type="text" name="place" id="game-place"
                       list="padel-clubs"
                       placeholder="Сначала выбери город"
                       disabled
                       value="<?= htmlspecialchars($old['place'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                <datalist id="padel-clubs"></datalist>
            </div>

            <script>
                (function () {
                    var clubsByCity = <?= json_encode($padelLocations, JSON_UNESCAPED_UNICODE) ?>;
                    var citySelect  = document.getElementById('game-city');
                    var placeInput  = document.getElementById('game-place');
                    var datalist    = document.getElementById('padel-clubs');

                    function fillClubs() {
                        var city = citySelect.value;
                        datalist.innerHTML = '';

                        if (!city || !clubsByCity[city]) {
                            placeInput.disabled = true;
                            placeInput.placeholder = 'Сначала выбери город';
                            placeInput.value = '';
                            return;
                        }

                        placeInput.disabled = false;
                        placeInput.placeholder = 'Начни вводить название клуба…';

                        clubsByCity[city].forEach(function (club) {
                            var opt = document.createElement('option');
                            opt.value = club;
                            datalist.appendChild(opt);
                        });
                    }

                    citySelect.addEventListener('change', fillClubs);
                    fillClubs();
                })();
            </script>

            <div class="form-row">
                <div class="form-group">
                    <label for="rating_min">Минимальный рейтинг</label>
                    <input type="number" id="rating_min" name="rating_min" min="0" step="1"
                           placeholder="0"
                           value="<?= htmlspecialchars($old['rating_min'] ?? '0', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="rating_max">Максимальный рейтинг (пусто = без ограничения)</label>
                    <input type="number" id="rating_max" name="rating_max" min="0" step="1"
                           placeholder="Например: 1600"
                           value="<?= htmlspecialchars($old['rating_max'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
            </div>

            <div class="form-group">
                <label>Команды будут меняться?</label>
                <div class="choice-row">
                    <label class="choice-item">
                        <input type="radio" name="teams_change" value="yes"
                                <?= ($old['teams_change'] ?? '') === 'yes' ? 'checked' : '' ?> required>
                        <span>Да</span>
                    </label>
                    <label class="choice-item">
                        <input type="radio" name="teams_change" value="no"
                                <?= ($old['teams_change'] ?? '') === 'no' ? 'checked' : '' ?>>
                        <span>Нет</span>
                    </label>
                </div>
            </div>

            <div class="form-group">
                <label for="sets">Количество сетов</label>
                <select name="sets" id="sets" required>
                    <?php $oldSets = $old['sets'] ?? '3'; ?>
                    <option value="1" <?= $oldSets === '1' ? 'selected' : '' ?>>1 сет</option>
                    <option value="2" <?= $oldSets === '2' ? 'selected' : '' ?>>2 сета</option>
                    <option value="3" <?= $oldSets === '3' ? 'selected' : '' ?>>3 сета</option>
                    <option value="5" <?= $oldSets === '5' ? 'selected' : '' ?>>5 сетов</option>
                </select>
            </div>

            <div class="form-group">
                <label for="duration">Длительность</label>
                <select name="duration" id="duration" required>
                    <?php $oldDur = $old['duration'] ?? '60'; ?>
                    <option value="60"  <?= $oldDur === '60'  ? 'selected' : '' ?>>1 час</option>
                    <option value="90"  <?= $oldDur === '90'  ? 'selected' : '' ?>>1,5 часа</option>
                    <option value="120" <?= $oldDur === '120' ? 'selected' : '' ?>>2 часа</option>
                </select>
            </div>

            <button type="submit" class="submit-btn"><?= $isTournament ? 'Создать турнир' : 'Создать игру' ?></button>
        </form>

    </div>
</div>

</body>
</html>
