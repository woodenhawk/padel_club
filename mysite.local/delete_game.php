<?php
// delete_game.php — удаление игры её создателем
require 'db.php';
require 'avatars.php';
if (!isset($_SESSION['user_id'])) {
    $_SESSION['errors'] = ['Сначала войдите в аккаунт.'];
    header('Location: index.php?tab=login');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !checkCsrf($_POST['csrf_token'] ?? null)) {
    $_SESSION['errors'] = ['Ошибка безопасности: обновите страницу и попробуйте ещё раз.'];
    header('Location: activities.php');
    exit;
}

$gameId = (int)($_POST['game_id'] ?? 0);
$backTo = $_POST['back'] ?? 'activities.php';
// Разрешаем только внутренние страницы, чтобы не отправить пользователя на чужой адрес
if (!preg_match('/^[a-z_]+\.php$/', $backTo)) {
    $backTo = 'activities.php';
}

try {
    $pdo->beginTransaction();

    // Блокируем игру, чтобы проверить права и статус атомарно
    $stmt = $pdo->prepare('SELECT id, creator_id, play_state FROM games WHERE id = ? FOR UPDATE');
    $stmt->execute([$gameId]);
    $game = $stmt->fetch();

    if (!$game) {
        $_SESSION['errors'] = ['Игра не найдена.'];
        $pdo->rollBack();
    } elseif ((int)$game['creator_id'] !== (int)$_SESSION['user_id']) {
        $_SESSION['errors'] = ['Удалять игру может только её создатель.'];
        $pdo->rollBack();
    } elseif ($game['play_state'] === 'finished') {
        $_SESSION['errors'] = ['Завершённую игру удалить нельзя — она уже учтена в рейтинге.'];
        $pdo->rollBack();
    } else {
        // Сначала дочерние записи, потом сама игра
        $stmt = $pdo->prepare('DELETE FROM game_sets WHERE game_id = ?');
        $stmt->execute([$gameId]);

        $stmt = $pdo->prepare('DELETE FROM game_participants WHERE game_id = ?');
        $stmt->execute([$gameId]);

        $stmt = $pdo->prepare('DELETE FROM games WHERE id = ?');
        $stmt->execute([$gameId]);

        $pdo->commit();
        $_SESSION['success'] = 'Игра «' . htmlspecialchars($_POST['game_title'] ?? '', ENT_QUOTES, 'UTF-8') . '» удалена.';
    }
} catch (PDOException $e) {
    $pdo->rollBack();
    error_log('Delete game error: ' . $e->getMessage());
    $_SESSION['errors'] = ['Не удалось удалить игру. Попробуйте позже.'];
}

header('Location: ' . $backTo);
exit;