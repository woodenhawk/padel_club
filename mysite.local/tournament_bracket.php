<?php
// tournament_bracket.php — генерация и отрисовка олимпийской сетки турнира

/**
 * Создаёт пустую сетку на maxTeams команд.
 * maxTeams — степень двойки: 4, 8, 16 или 32.
 */
function generateBracket(PDO $pdo, int $gameId, int $maxTeams): void
{
    $pdo->prepare('DELETE FROM tournament_matches WHERE game_id = ?')->execute([$gameId]);

    $insert = $pdo->prepare(
        'INSERT INTO tournament_matches (game_id, round, slot, team_a, team_b) VALUES (?, ?, ?, ?, ?)'
    );

    $matchesInRound = intdiv($maxTeams, 2);
    for ($round = 1; $matchesInRound >= 1; $round++) {
        for ($slot = 1; $slot <= $matchesInRound; $slot++) {
            $teamA = $round === 1 ? 2 * $slot - 1 : null;
            $teamB = $round === 1 ? 2 * $slot     : null;
            $insert->execute([$gameId, $round, $slot, $teamA, $teamB]);
        }
        $matchesInRound = intdiv($matchesInRound, 2);
    }
}

/** Название круга по числу команд в нём. */
function bracketRoundLabel(int $teamsInRound): string
{
    return match ($teamsInRound) {
        2  => 'Финал',
        4  => 'Полуфиналы',
        8  => '1/4',
        16 => '1/8',
        32 => '1/16',
        default => 'Круг',
    };
}

/** Число кругов турнира. */
function bracketRoundsCount(int $maxTeams): int
{
    return (int)round(log($maxTeams, 2));
}

/** Авто-старт: когда все команды укомплектованы (по 2 игрока), турнир начинается. */
function maybeStartTournament(PDO $pdo, int $gameId, int $maxTeams): void
{
    $stmt = $pdo->prepare(
        'SELECT team, COUNT(*) AS cnt FROM game_participants WHERE game_id = ? AND team IS NOT NULL GROUP BY team'
    );
    $stmt->execute([$gameId]);

    if (count($stmt->fetchAll()) !== $maxTeams) {
        return;
    }
    foreach ($stmt->fetchAll() as $row) {
        if ((int)$row['cnt'] !== 2) {
            return;
        }
    }

    $pdo->prepare("UPDATE games SET play_state = 'started' WHERE id = ? AND play_state = 'upcoming'")
        ->execute([$gameId]);
}

/** Состав команд: [номер => ['names' => 'Имя / Имя', 'count' => N]] */
function bracketTeams(PDO $pdo, int $gameId): array
{
    $stmt = $pdo->prepare(
        'SELECT gp.team, GROUP_CONCAT(u.name SEPARATOR " / ") AS names, COUNT(*) AS cnt
         FROM game_participants gp
         JOIN users u ON u.id = gp.user_id
         WHERE gp.game_id = ? AND gp.team IS NOT NULL
         GROUP BY gp.team'
    );
    $stmt->execute([$gameId]);

    $teams = [];
    foreach ($stmt->fetchAll() as $row) {
        $teams[(int)$row['team']] = [
            'names' => $row['names'],
            'count' => (int)$row['cnt'],
        ];
    }
    return $teams;
}

/**
 * HTML сетки.
 * $opts: isCreator, csrf, live (турнир идёт — можно отмечать победителей).
 */
function renderBracket(PDO $pdo, int $gameId, int $maxTeams, array $opts = []): string
{
    $stmt = $pdo->prepare(
        'SELECT id, round, slot, team_a, team_b, winner
         FROM tournament_matches
         WHERE game_id = ?
         ORDER BY round, slot'
    );
    $stmt->execute([$gameId]);
    $all = $stmt->fetchAll();

    if (!$all) {
        return '<p class="empty-note">Сетка ещё не сформирована.</p>';
    }

    $teams     = bracketTeams($pdo, $gameId);
    $isCreator = !empty($opts['isCreator']);
    $live      = !empty($opts['live']);
    $csrf      = $opts['csrf'] ?? '';

    // Чемпион, если финал сыгран
    $final = end($all);
    $champion = '';
    if ($final['winner'] !== null) {
        $winTeam = (int)$final['winner'] === 1 ? (int)$final['team_a'] : (int)$final['team_b'];
        $names   = $teams[$winTeam]['names'] ?? ('Команда ' . $winTeam);
        $champion = '<p class="bracket-champion">🏆 Чемпион: ' . htmlspecialchars($names, ENT_QUOTES, 'UTF-8') . '</p>';
    }

    $rounds = [];
    foreach ($all as $m) {
        $rounds[(int)$m['round']][] = $m;
    }

    $html = $champion . '<div class="bracket">';

    foreach ($rounds as $round => $matches) {
        $teamsInRound = intdiv($maxTeams, 1 << ($round - 1));
        $html .= '<div class="bracket-round">';
        $html .= '<div class="bracket-round-title">' . bracketRoundLabel($teamsInRound) . '</div>';

        foreach ($matches as $m) {
            $a      = (int)($m['team_a'] ?? 0);
            $b      = (int)($m['team_b'] ?? 0);
            $winner = $m['winner'] === null ? null : (int)$m['winner'];

            $html .= '<div class="bracket-match" data-match-id="' . (int)$m['id'] . '">';

            foreach ([1 => $a, 2 => $b] as $side => $teamNum) {
                $cls = 'bm-team' . ($winner === $side ? ' winner' : '');
                if ($teamNum && isset($teams[$teamNum])) {
                    $t = $teams[$teamNum];
                    $label = $t['count'] < 2
                        ? htmlspecialchars($t['names'], ENT_QUOTES, 'UTF-8') . ' (ждёт партнёра)'
                        : htmlspecialchars($t['names'], ENT_QUOTES, 'UTF-8');
                } elseif ($teamNum) {
                    $cls  .= ' empty';
                    $label = 'Команда ' . $teamNum . ' — свободно';
                } else {
                    $cls  .= ' empty';
                    $label = 'Ожидается победитель';
                }
                $html .= '<div class="' . $cls . '">' . $label . '</div>';

                // Кнопка победителя: только для организатора, только в идущем турнире,
                // только в укомплектованном и ещё не сыгранном матче
                if ($isCreator && $live && $winner === null && $teamA && $teamB) {
                    $html .=
                        '<form method="POST" action="game.php?id=' . $gameId . '" class="bm-actions">' .
                        '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '">' .
                        '<input type="hidden" name="action" value="match_winner">' .
                        '<input type="hidden" name="match_id" value="' . (int)$m['id'] . '">' .
                        '<input type="hidden" name="side" value="' . $side . '">' .
                        '<button type="submit" class="btn btn-sm">Победитель ↑</button>' .
                        '</form>';
                }
            }

            $html .= '</div>';
        }

        $html .= '</div>';
    }

    $html .= '</div>';
    return $html;
}
