<?php
// nav.php — верхнее меню с мобильной версией
// Перед подключением задай $currentPage ('home' | 'profile' | 'games' | 'game' | 'create' | 'friends' | 'chats' | 'leaderboard')
require_once 'avatars.php';
require_once 'db.php';

$current = $currentPage ?? '';

// --- Данные текущего пользователя для аватара ---
$navUser = null;
if (!empty($_SESSION['user_id'])) {
    $stmt = $pdo->prepare('SELECT id, name, avatar FROM users WHERE id = ?');
    $stmt->execute([(int)$_SESSION['user_id']]);
    $navUser = $stmt->fetch() ?: null;
}
$userName = $navUser['name'] ?? ($_SESSION['user_name'] ?? 'Гость');

// Активность «Игры» объединяет список, создание и страницу игры
$isGames   = in_array($current, ['games', 'game', 'create'], true);
$isFriends = $current === 'friends';
$isChats   = in_array($current, ['chats', 'chat'], true);
$isTournaments = $current === 'tournaments';

?>

<nav class="topnav">
    <a href="activities.php" class="topnav-brand">🎾 Падел-клуб</a>

    <div class="topnav-links">
        <a href="profile.php" class="topnav-link<?= $current === 'profile' ? ' active' : '' ?>">Профиль</a>
        <a href="activities.php" class="topnav-link<?= $isGames ? ' active' : '' ?>">Игры</a>
        <a href="tournaments.php" class="topnav-link<?= $isTournaments ? ' active' : '' ?>">Турниры</a>
        <a href="friends.php" class="topnav-link<?= $isFriends ? ' active' : '' ?>">Друзья</a>
        <a href="chats.php" class="topnav-link<?= $isChats ? ' active' : '' ?>">Сообщения</a>
    </div>

    <?php if ($navUser): ?>
        <a href="profile.php" class="topnav-user topnav-user-avatar" title="Мой профиль">
            <?= renderAvatar($navUser, 32) ?>
            <span><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></span>
        </a>
    <?php else: ?>
        <span class="topnav-user">Гость</span>
    <?php endif; ?>

    <button type="button" class="topnav-burger" id="nav-burger" aria-label="Открыть меню">
        <span></span><span></span><span></span>
    </button>
</nav>

<!-- Мобильная панель -->
<div class="topnav-mobile" id="nav-mobile">
    <?php if ($navUser): ?>
        <a href="profile.php" class="topnav-mobile-user topnav-user-avatar" title="Мой профиль">
            <?= renderAvatar($navUser, 40) ?>
            <span><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></span>
        </a>
    <?php else: ?>
        <span class="topnav-mobile-user">👤 Гость</span>
    <?php endif; ?>

    <a href="profile.php" class="topnav-mobile-link<?= $current === 'profile' ? ' active' : '' ?>">Профиль</a>
    <a href="activities.php" class="topnav-mobile-link<?= $isGames ? ' active' : '' ?>">Игры</a>
    <a href="tournaments.php" class="topnav-mobile-link<?= $isTournaments ? ' active' : '' ?>">Турниры</a>
    <a href="friends.php" class="topnav-mobile-link<?= $isFriends ? ' active' : '' ?>">Друзья</a>
    <a href="chats.php" class="topnav-mobile-link<?= $isChats ? ' active' : '' ?>">Сообщения</a>
    <?php if ($navUser): ?>
        <a href="logout.php" class="topnav-mobile-link topnav-mobile-logout">Выйти</a>
    <?php endif; ?>
</div>

<script>
    // Раскрытие мобильного меню
    const burger  = document.getElementById('nav-burger');
    const mobile  = document.getElementById('nav-mobile');

    burger.addEventListener('click', () => {
        mobile.classList.toggle('open');
        burger.classList.toggle('open');
    });
</script>
