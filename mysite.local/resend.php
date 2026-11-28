<?php
// resend.php — повторная отправка письма с подтверждением
require 'db.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!checkCsrf($_POST['csrf_token'] ?? null)) {
        $_SESSION['errors'] = ['Ошибка безопасности: обновите страницу.'];
        header('Location: resend.php');
        exit;
    }

    $mail = trim($_POST['mail'] ?? '');

    if ($mail !== '') {
        $stmt = $pdo->prepare('SELECT id, name, is_verified FROM users WHERE mail = ?');
        $stmt->execute([$mail]);
        $user = $stmt->fetch();

        // Сообщение одинаковое в любом случае — не раскрываем, существует ли почта
        $_SESSION['success'] = 'Если почта зарегистрирована и не подтверждена, письмо отправлено.';
        if ($user && !$user['is_verified']) {
            issueVerificationToken($pdo, (int)$user['id'], $mail, $user['name']);
        }
        header('Location: index.php?tab=login');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Отправить письмо — Падел-клуб</title>
    <link rel="stylesheet" href="public/style.css">
</head>
<body>
<div class="container">
    <div class="card" style="max-width: 480px; margin: 60px auto;">
        <h1>Отправить письмо</h1>
        <p class="form-hint">Укажи почту, на которую регистрировался — пришлём новую ссылку подтверждения.</p>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="email" name="mail" required placeholder="Электронная почта">
            <button type="submit" class="btn">Отправить ссылку</button>
        </form>
        <p class="form-hint"><a href="index.php?tab=login">← Назад к входу</a></p>
    </div>
</div>
</body>
</html>
