<?php
// tournament_api.php — организатор отмечает победителя матча
require 'db.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) { http_response_code(401); echo json_encode(['ok' => false]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok' => false]); exit; }
if (!checkCsrf($_POST['csrf_token'] ?? null)) { http_response_code(403); echo json_encode(['ok' => false]); exit; }

$userId  = (int)$_SESSION['user_id'];
$matchId = (int)($_POST['match_id'] ?? 0);
$winner  = (int)($_POST['winner'] ?? 0); // 1 или 2

if (!in_array($winner, [1, 2], true)) { http_response_code(400); echo json_encode(['ok' => false]); exit; }

$stmt = $pdo->prepare(
    'SELECT tm.*, g.creator_id, g.max_teams, g.play_state
     FROM tournament_matches tm
     JOIN games g ON g.id = tm.game_id
     WHERE tm.id = ?'
);
$stmt->execute([$matchId]);
$match = $stmt->fetch();

if (!$match || (int)$match['creator_id'] !== $userId) {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}
if ($match['team_a'] === null || $match['team_b'] === null || $match['winner'] !== null) {
    // матч ещё не укомплектован или уже сыгран
    echo json_encode(['ok' => false]);
    exit;
}

$winTeam = (int)$match['winner'] === 1 ? (int)$match['team_a'] : (int)$match['team_b'];

// Обновляем сам матч
$winTeam = (int)$match['winner'] === 1
    ? (int)$match['team_a']
    : (int)$match['team_b'];
$pdo->prepare('UPDATE tournament_matches SET winner = ? WHERE id = ?')
    ->execute([$winner, $matchId]);

// Продвигаем победителя в следующий круг
$nextRound = (int)$match['round'] + 1;
$nextSlot  = intdiv((int)$match['slot'] - 1, 2) + 1;
$column    = ((int)$match['slot'] % 2 === 1) ? 'team_a' : 'team_b';

$stmt = $pdo->prepare(
    "UPDATE tournament_matches SET $column = ? WHERE game_id = ? AND round = ? AND slot = ?"
);
$stmt->execute([$winTeam, $match['game_id'], $nextRound, $nextSlot]);

// Если это был финал — турнир завершён
$roundsTotal = (int)log((int)$match['max_teams'], 2);
if ($nextRound > $roundsTotal) {
    $pdo->prepare("UPDATE games SET play_state = 'finished' WHERE id = ?")
        ->execute([$match['game_id']]);
}

echo json_encode(['ok' => true]);
