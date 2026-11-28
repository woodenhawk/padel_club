<?php
// register.php — обработка формы регистрации
require 'db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$name    = trim($_POST['name'] ?? '');
$mail    = trim($_POST['email'] ?? '');
$pass    = $_POST['password'] ?? '';
$confirm = $_POST['password_confirm'] ?? '';

$errors = [];

if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
    $errors[] = 'Имя должно быть от 2 до 100 символов.';
}
if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Некорректный email.';
}
if (mb_strlen($pass) < 6) {
    $errors[] = 'Пароль должен быть не короче 6 символов.';
}
if ($pass !== $confirm) {
    $errors[] = 'Пароли не совпадают.';
}

if ($errors) {
    $_SESSION['errors'] = $errors;
    $_SESSION['form_data'] = ['name' => $name, 'email' => $mail];
    header('Location: index.php?tab=register');
    exit;
}

// Проверяем уникальность mail
$stmt = $pdo->prepare('SELECT id FROM users WHERE mail = ?');
$stmt->execute([$mail]);

if ($stmt->fetch()) {
    $_SESSION['errors'] = ['Пользователь с таким email уже зарегистрирован.'];
    $_SESSION['form_data'] = ['name' => $name, 'email' => $mail];
    header('Location: index.php?tab=register');
    exit;
}

// Сохраняем: в столбец password пишем только хеш
$stmt = $pdo->prepare('INSERT INTO users (mail, name, password) VALUES (?, ?, ?)');
$stmt->execute([$mail, $name, password_hash($pass, PASSWORD_DEFAULT)]);

session_regenerate_id(true);
$_SESSION['user_id']   = (int)$pdo->lastInsertId();
$_SESSION['user_name'] = $name;
$_SESSION['success']   = 'Регистрация прошла успешно. Добро пожаловать!';

header('Location: index.php');
exit;