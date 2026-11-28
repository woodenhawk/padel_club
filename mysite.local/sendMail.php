<?php
// sendMail.php — тестовая отправка письма через SMTP
// Локалка: https://mysite.local/sendMail.php
// Сервер:  открывай один раз для проверки, потом удали!

require __DIR__ . '/db.php';

// Кому слать: из GET ?to=почта или подставь свою вручную
$to = trim($_GET['to'] ?? 'твоя_почта@example.com');

$ok = sendMail(
    $to,
    'Тестовое письмо — Падел-клуб',
    '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;">'
    . '<h2 style="color:#0a5c5c;">Падел-клуб</h2>'
    . '<p>Это тестовое письмо. SMTP работает! 🎾</p>'
    . '<p style="color:#888;font-size:13px;">Отправлено: ' . date('Y-m-d H:i:s') . '</p>'
    . '</div>'
);

header('Content-Type: text/plain; charset=UTF-8');
echo $ok
    ? "Письмо на {$to} отправлено без ошибок."
    : "Не удалось отправить письмо. Смотри лог ошибок PHP (на локалке — userdata\\logs).";
