<?php
// index.php — вход и регистрация
require 'db.php';

// Уже вошедших сразу на активности
if (isset($_SESSION['user_id'])) {
    header('Location: activities.php');
    exit;
}

$errors  = $_SESSION['errors']  ?? [];
$success = $_SESSION['success'] ?? '';
unset($_SESSION['errors'], $_SESSION['success']);

$tab = ($_GET['tab'] ?? 'login') === 'register' ? 'register' : 'login';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!checkCsrf($_POST['csrf_token'] ?? null)) {
        $_SESSION['errors'] = ['Ошибка безопасности: обновите страницу.'];
        header('Location: index.php?tab=' . $tab);
        exit;
    }

    $mail     = trim($_POST['mail'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($tab === 'register') {
        $name     = trim($_POST['name'] ?? '');
        $password2 = $_POST['password2'] ?? '';

        $errors = [];
        if ($name === '' || mb_strlen($name) > 100) {
            $errors[] = 'Укажите имя (до 100 символов).';
        }
        if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Некорректная почта.';
        }
        if (mb_strlen($password) < 6) {
            $errors[] = 'Пароль — минимум 6 символов.';
        }
        if ($password !== $password2) {
            $errors[] = 'Пароли не совпадают.';
        }

        if (!$errors) {
            $stmt = $pdo->prepare('SELECT id FROM users WHERE mail = ?');
            $stmt->execute([$mail]);

            if ($stmt->fetch()) {
                $errors[] = 'Эта почта уже зарегистрирована.';
            } else {
                $token   = bin2hex(random_bytes(32));
                $expires = date('Y-m-d H:i:s', time() + 86400);

                $pdo->prepare(
                        'INSERT INTO users (mail, name, password, rating, is_verified, verify_token, verify_expires)
                     VALUES (?, ?, ?, 1000, 0, ?, ?)'
                )->execute([$mail, $name, password_hash($password, PASSWORD_DEFAULT), $token, $expires]);

                sendVerificationEmail($mail, $name, $token);

                $_SESSION['success'] = 'Аккаунт создан! Мы отправили письмо со ссылкой подтверждения на '
                        . htmlspecialchars($mail, ENT_QUOTES, 'UTF-8') . '.';
                header('Location: index.php?tab=login');
                exit;
            }
        }

        $_SESSION['errors'] = $errors;
        header('Location: index.php?tab=register');
        exit;
    }

    // --- Вход ---
    if ($mail === '' || $password === '') {
        $_SESSION['errors'] = ['Заполните почту и пароль.'];
        header('Location: index.php?tab=login');
        exit;
    }

    $stmt = $pdo->prepare('SELECT id, password, name, is_verified FROM users WHERE mail = ?');
    $stmt->execute([$mail]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password'])) {
        $_SESSION['errors'] = ['Неверная почта или пароль.'];
        header('Location: index.php?tab=login');
        exit;
    }

    if (!$user['is_verified']) {
        $_SESSION['errors'] = ['Подтвердите почту — мы отправили письмо со ссылкой. '
                . 'Не пришло письмо? <a href="resend.php">Отправить снова</a>'];
        header('Location: index.php?tab=login');
        exit;
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    header('Location: activities.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Падел-клуб</title>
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

<div class="container">
    <div class="card auth-card">

        <h1>Падел-клуб</h1>

        <?php if ($errors): ?>
            <div class="message error-box">
                <?php foreach ($errors as $e): ?>
                    <p><?= $e /* в сообщении допускается ссылка на resend.php */ ?></p>
                <?php endforeach; ?>
            </div>
        <?php elseif ($success): ?>
            <div class="message success-box"><p><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p></div>
        <?php endif; ?>

        <div class="auth-tabs">
            <a href="index.php?tab=login" class="auth-tab <?= $tab === 'login' ? 'active' : '' ?>">Вход</a>
            <a href="index.php?tab=register" class="auth-tab <?= $tab === 'register' ? 'active' : '' ?>">Регистрация</a>
        </div>

        <?php if ($tab === 'login'): ?>
            <form method="POST" action="index.php?tab=login">
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <input type="email" name="mail" required placeholder="Электронная почта" autocomplete="email">
                <input type="password" name="password" required placeholder="Пароль" autocomplete="current-password">
                <button type="submit" class="btn">Войти</button>
            </form>
        <?php else: ?>
            <form method="POST" action="index.php?tab=register">
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <input type="text" name="name" required maxlength="100" placeholder="Имя" autocomplete="name">
                <input type="email" name="mail" required placeholder="Электронная почта" autocomplete="email">
                <input type="password" name="password" required minlength="6" placeholder="Пароль (минимум 6 символов)" autocomplete="new-password">
                <input type="password" name="password2" required minlength="6" placeholder="Повторите пароль" autocomplete="new-password">
                <button type="submit" class="btn">Зарегистрироваться</button>
            </form>
            <p class="form-hint">После регистрации мы пришлём письмо со ссылкой подтверждения.</p>
        <?php endif; ?>

    </div>
</div>

</body>
</html>
