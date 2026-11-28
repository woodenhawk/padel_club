<?php
// logout.php — выход из аккаунта
session_start();
session_destroy();
header('Location: index.php');
exit;
