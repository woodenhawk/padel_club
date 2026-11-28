<?php
// ranks.php — звания по рейтингу

function getRank(float $rating): array {
    if ($rating < 1100)  return ['icon' => '🎾', 'name' => 'Подающий'];
    if ($rating < 1250)  return ['icon' => '🏓', 'name' => 'Разминка'];
    if ($rating < 1400)  return ['icon' => '🔥', 'name' => 'Смэшер'];
    if ($rating < 1600)  return ['icon' => '⚡', 'name' => 'Мастер волей-вэя'];
    return ['icon' => '👑', 'name' => 'Легенда корта'];
}
