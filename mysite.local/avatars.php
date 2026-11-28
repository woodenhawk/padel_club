<?php
// avatars.php — аватарки: путь к файлу и отрисовка с фолбэком на инициал

function userAvatar(array $user): ?string {
    if (!empty($user['avatar']) && file_exists(__DIR__ . '/uploads/' . $user['avatar'])) {
        return 'uploads/' . $user['avatar'];
    }
    return null;
}

// Выводит аватар: картинка, если есть; иначе кружок с первой буквой имени
function renderAvatar(array $user, int $size = 40): string {
    $path = userAvatar($user);
    $name = $user['name'] ?? '?';

    if ($path) {
        return '<img class="avatar" src="' . htmlspecialchars($path, ENT_QUOTES, 'UTF-8')
            . '" alt="" style="width:' . $size . 'px;height:' . $size . 'px">';
    }

    // Фолбэк: цветная плашка с инициалом — как в VK и Telegram
    $colors  = ['#5a8dee', '#48c78e', '#f39c2d', '#e0566b', '#8f6ed5', '#2fb5b0'];
    $color   = $colors[((int)($user['id'] ?? 0)) % count($colors)];
    $initial = mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8');

    return '<span class="avatar avatar-fallback" style="width:' . $size . 'px;height:'
        . $size . 'px;font-size:' . (int)($size * 0.45) . 'px;background:' . $color . '">'
        . htmlspecialchars($initial, ENT_QUOTES, 'UTF-8') . '</span>';
}
