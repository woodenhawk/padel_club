<?php
// login.php — обработка формы входа
require 'db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$mail = trim($_POST['email'] ?? '');
$pass = $_POST['password'] ?? '';

$stmt = $pdo->prepare('SELECT id, name, password FROM users WHERE mail = ?');
$stmt->execute([$mail]);
$user = $stmt->fetch();

// Одинаковая ошибка, чтобы не раскрывать, существует ли такой email
if (!$user || !password_verify($pass, $user['password'])) {
    $_SESSION['errors'] = ['Неверный email или пароль.'];
    $_SESSION['form_data'] = ['email' => $mail];
    header('Location: index.php?tab=login');
    exit;
}

session_regenerate_id(true);
$_SESSION['user_id']   = (int)$user['id'];
$_SESSION['user_name'] = $user['name'];
$_SESSION['success']   = 'Вы вошли в аккаунт.';

header('Location: index.php');
exit;