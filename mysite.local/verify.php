<?php
// verify.php — подтверждение почты по токену
require 'db.php';

$token = $_GET['token'] ?? '';

if ($token === '') {
    $_SESSION['errors'] = ['Ссылка некорректна.'];
    header('Location: index.php?tab=login');
    exit;
}

$stmt = $pdo->prepare(
    'SELECT id, name FROM users
     WHERE verify_token = ? AND verify_expires > NOW() AND is_verified = 0'
);
$stmt->execute([$token]);
$user = $stmt->fetch();

if (!$user) {
    $_SESSION['errors'] = ['Ссылка устарела или уже использована. Запросите новое письмо.'];
    header('Location: index.php?tab=login');
    exit;
}

$pdo->prepare('UPDATE users SET is_verified = 1, verify_token = NULL, verify_expires = NULL WHERE id = ?')
    ->execute([$user['id']]);

// Сразу логиним — зачем заставлять вводить пароль ещё раз
session_regenerate_id(true);
$_SESSION['user_id'] = (int)$user['id'];
$_SESSION['success'] = 'Почта подтверждена. Добро пожаловать, ' . $user['name'] . '!';

header('Location: index.php');
exit;
