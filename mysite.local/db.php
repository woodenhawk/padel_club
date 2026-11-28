<?php
// db.php — подключение к MySQL из OSPanel 6 + общие функции проекта

session_start();

$host     = 'MySQL-8.4';   // имя модуля БД, а не localhost
$dbname   = 'padel_club';
$user     = 'root';
$password = '';            // в OSPanel по умолчанию пустой
$charset  = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$dbname;charset=$charset";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $password, $options);
} catch (PDOException $e) {
    // Временно показываем ошибку для отладки; на проде уберём
    exit('Ошибка подключения к базе данных: ' . $e->getMessage());
}

// ===== Конфиг почты (пароль приложения — в отдельном файле) =====
if (is_file(__DIR__ . '/mail_config.php')) {
    require_once __DIR__ . '/mail_config.php'; // определяет MAIL_USER и MAIL_PASS
}
if (!defined('MAIL_USER')) {
    define('MAIL_USER', 'gailoffv@yandex.ru');
    define('MAIL_PASS', 'eiehlkmrtbwsfekn'); // заполняется в mail_config.php
}

// ===== CSRF-защита =====

function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function checkCsrf(?string $token): bool {
    return is_string($token)
        && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

// ===== Помощники =====

function e(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function currentUserId(): ?int {
    return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}

function currentUser(PDO $pdo): ?array {
    static $user = null;
    $uid = currentUserId();
    if ($uid === null) {
        return null;
    }
    if ($user === null) {
        $stmt = $pdo->prepare('SELECT id, mail, name, rating FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $user = $stmt->fetch() ?: null;
    }
    return $user;
}

function requireLogin(PDO $pdo): int {
    $uid = currentUserId();
    if ($uid === null) {
        header('Location: index.php');
        exit;
    }
    return $uid;
}

// ===== Чаты =====

// Найти существующий duo-чат двух пользователей (или null)
function findDuoChat(PDO $pdo, int $a, int $b): ?int {
    $stmt = $pdo->prepare(
        "SELECT c.id
         FROM chats c
         JOIN chat_participants p1 ON p1.chat_id = c.id AND p1.user_id = ?
         JOIN chat_participants p2 ON p2.chat_id = c.id AND p2.user_id = ?
         WHERE c.type = 'duo'
         LIMIT 1"
    );
    $stmt->execute([$a, $b]);
    $chatId = $stmt->fetchColumn();
    return $chatId ? (int)$chatId : null;
}

function getOrCreateDuoChat(PDO $pdo, int $a, int $b): int {
    $chatId = findDuoChat($pdo, $a, $b);
    if ($chatId) {
        // чат существует, но мог быть «удалён» у кого-то из участников — реанимируем
        $pdo->prepare('UPDATE chat_participants SET hidden_at = NULL WHERE chat_id = ?')
            ->execute([$chatId]);
        return $chatId;
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO chats (type, creator_id) VALUES ("duo", ?)')->execute([$a]);
        $chatId = (int)$pdo->lastInsertId();

        $ins = $pdo->prepare('INSERT INTO chat_participants (chat_id, user_id) VALUES (?, ?)');
        $ins->execute([$chatId, $a]);
        $ins->execute([$chatId, $b]);

        $pdo->commit();
        return $chatId;
    } catch (PDOException $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function isChatParticipant(PDO $pdo, int $chatId, int $userId): bool {
    $stmt = $pdo->prepare('SELECT 1 FROM chat_participants WHERE chat_id = ? AND user_id = ?');
    $stmt->execute([$chatId, $userId]);
    return (bool)$stmt->fetch();
}

// Данные чата с отметкой прочтения текущего пользователя
function chatForUser(PDO $pdo, int $chatId, int $userId): ?array {
    $stmt = $pdo->prepare(
        'SELECT c.*, cp.last_read_at
         FROM chats c
         JOIN chat_participants cp ON cp.chat_id = c.id
         WHERE c.id = ? AND cp.user_id = ? AND cp.hidden_at IS NULL'
    );
    $stmt->execute([$chatId, $userId]);
    return $stmt->fetch() ?: null;
}

// Собеседник в duo-чате
function chatPartner(PDO $pdo, int $chatId, int $userId): ?array {
    $stmt = $pdo->prepare(
        'SELECT u.id, u.name, u.rating
         FROM chat_participants cp
         JOIN users u ON u.id = cp.user_id
         WHERE cp.chat_id = ? AND cp.user_id <> ?'
    );
    $stmt->execute([$chatId, $userId]);
    return $stmt->fetch() ?: null;
}

// Список чатов пользователя: последнее сообщение, время, непрочитанные
function listChats(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare(
        'SELECT c.id, c.type, c.title, c.created_at,
                (SELECT m.body FROM messages m WHERE m.chat_id = c.id ORDER BY m.id DESC LIMIT 1) AS last_body,
                (SELECT MAX(m.created_at) FROM messages m WHERE m.chat_id = c.id) AS last_at,
                (SELECT COUNT(*) FROM messages m
                  WHERE m.chat_id = c.id
                    AND m.sender_id <> :uid
                    AND (cp.last_read_at IS NULL OR m.created_at > cp.last_read_at)) AS unread
         FROM chats c
         JOIN chat_participants cp ON cp.chat_id = c.id AND cp.user_id = :uid2
         WHERE cp.hidden_at IS NULL
         ORDER BY COALESCE(last_at, c.created_at) DESC'
    );
    $stmt->execute([':uid' => $userId, ':uid2' => $userId]);
    return $stmt->fetchAll();
}

// Сообщения чата (старые сверху)
function getMessages(PDO $pdo, int $chatId, int $limit = 100): array {
    $stmt = $pdo->prepare(
        'SELECT m.id, m.sender_id, m.body, m.created_at, u.name AS sender_name
         FROM messages m
         JOIN users u ON u.id = m.sender_id
         WHERE m.chat_id = ?
         ORDER BY m.id DESC
         LIMIT ' . (int)$limit
    );
    $stmt->execute([$chatId]);
    return array_reverse($stmt->fetchAll());
}

// Отправить сообщение
function sendMessage(PDO $pdo, int $chatId, int $senderId, string $body): int {
    $body = trim($body);
    if ($body === '' || mb_strlen($body) > 2000) {
        throw new InvalidArgumentException('Сообщение пустое или слишком длинное.');
    }
    $pdo->prepare('INSERT INTO messages (chat_id, sender_id, body) VALUES (?, ?, ?)')
        ->execute([$chatId, $senderId, $body]);
    $msgId = (int)$pdo->lastInsertId();

    // новое сообщение возвращает чат из «удалённых» у всех участников
    $pdo->prepare('UPDATE chat_participants SET hidden_at = NULL WHERE chat_id = ?')
        ->execute([$chatId]);

    return $msgId;
}

// Отметить чат прочитанным
function markChatRead(PDO $pdo, int $chatId, int $userId): void {
    $pdo->prepare(
        'UPDATE chat_participants SET last_read_at = NOW(), hidden_at = NULL
         WHERE chat_id = ? AND user_id = ?'
    )->execute([$chatId, $userId]);
}

// Скрыть чат только для одного участника (появится снова при новом сообщении)
function hideChatForUser(PDO $pdo, int $chatId, int $userId): void {
    $pdo->prepare('UPDATE chat_participants SET hidden_at = NOW() WHERE chat_id = ? AND user_id = ?')
        ->execute([$chatId, $userId]);
}

// Удалить чат полностью: сообщения, участников, сам чат
function deleteChatCompletely(PDO $pdo, int $chatId): void {
    $pdo->prepare('DELETE FROM messages WHERE chat_id = ?')->execute([$chatId]);
    $pdo->prepare('DELETE FROM chat_participants WHERE chat_id = ?')->execute([$chatId]);
    $pdo->prepare('DELETE FROM chats WHERE id = ?')->execute([$chatId]);
}

// ===== Друзья =====

function areFriends(PDO $pdo, int $a, int $b): bool {
    $stmt = $pdo->prepare(
        "SELECT id FROM friendships
         WHERE status = 'accepted'
           AND ((requester_id = ? AND addressee_id = ?) OR (requester_id = ? AND addressee_id = ?))
         LIMIT 1"
    );
    $stmt->execute([$a, $b, $b, $a]);
    return (bool)$stmt->fetch();
}

function sendFriendRequest(PDO $pdo, int $from, int $to): string {
    if ($from === $to) {
        return 'Нельзя добавить в друзья самого себя.';
    }
    if (areFriends($pdo, $from, $to)) {
        return 'Вы уже друзья.';
    }

    // встречная заявка? сразу принимаем
    $stmt = $pdo->prepare(
        "SELECT id FROM friendships WHERE requester_id = ? AND addressee_id = ? AND status = 'pending'"
    );
    $stmt->execute([$to, $from]);
    if ($stmt->fetch()) {
        $pdo->prepare(
            "UPDATE friendships SET status = 'accepted' WHERE requester_id = ? AND addressee_id = ?"
        )->execute([$to, $from]);
        return 'ok_accepted';
    }

    $stmt = $pdo->prepare('SELECT id, status FROM friendships WHERE requester_id = ? AND addressee_id = ?');
    $stmt->execute([$from, $to]);
    $row = $stmt->fetch();

    if ($row) {
        if ($row['status'] === 'pending') {
            return 'Заявка уже отправлена.';
        }
        // повторная заявка после отклонённой/удалённой дружбы
        $pdo->prepare("UPDATE friendships SET status = 'pending' WHERE id = ?")
            ->execute([(int)$row['id']]);
        return 'ok_sent';
    }

    $pdo->prepare("INSERT INTO friendships (requester_id, addressee_id, status) VALUES (?, ?, 'pending')")
        ->execute([$from, $to]);
    return 'ok_sent';
}

function respondFriendRequest(PDO $pdo, int $requestId, int $userId, bool $accept): bool {
    $stmt = $pdo->prepare(
        "SELECT id FROM friendships WHERE id = ? AND addressee_id = ? AND status = 'pending'"
    );
    $stmt->execute([$requestId, $userId]);
    if (!$stmt->fetch()) {
        return false;
    }
    $sql = $accept
        ? "UPDATE friendships SET status = 'accepted' WHERE id = ?"
        : 'DELETE FROM friendships WHERE id = ?';
    $pdo->prepare($sql)->execute([$requestId]);
    return true;
}

function listFriends(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare(
        "SELECT u.id, u.name, u.rating
         FROM friendships f
         JOIN users u ON u.id = IF(f.requester_id = ?, f.addressee_id, f.requester_id)
         WHERE f.status = 'accepted'
           AND (f.requester_id = ? OR f.addressee_id = ?)
         ORDER BY u.name"
    );
    $stmt->execute([$userId, $userId, $userId]);
    return $stmt->fetchAll();
}

function listFriendRequests(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare(
        "SELECT f.id, u.id AS user_id, u.name, f.created_at
         FROM friendships f
         JOIN users u ON u.id = f.requester_id
         WHERE f.addressee_id = ? AND f.status = 'pending'
         ORDER BY f.created_at DESC"
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function removeFriend(PDO $pdo, int $userId, int $otherId): void {
    $pdo->prepare(
        "DELETE FROM friendships
         WHERE status = 'accepted'
           AND ((requester_id = ? AND addressee_id = ?) OR (requester_id = ? AND addressee_id = ?))"
    )->execute([$userId, $otherId, $otherId, $userId]);
}

// ===== Почта =====

// Универсальная отправка письма через SMTP (работает и на локалке, и на сервере)
function sendMail(string $to, string $subject, string $html): bool {
    require_once __DIR__ . '/lib/phpmailer/PHPMailer.php';
    require_once __DIR__ . '/lib/phpmailer/SMTP.php';
    require_once __DIR__ . '/lib/phpmailer/Exception.php';

    $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mailer->isSMTP();
        $mailer->Host       = 'smtp.yandex.ru';
        $mailer->SMTPAuth   = true;
        $mailer->Username   = MAIL_USER;
        $mailer->Password   = MAIL_PASS;
        $mailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mailer->Port       = 587;
        $mailer->CharSet    = 'UTF-8';

        $mailer->setFrom(MAIL_USER, 'Падел-клуб');
        $mailer->addAddress($to);
        $mailer->isHTML(true);
        $mailer->Subject = $subject;
        $mailer->Body    = $html;

        return $mailer->send();
    } catch (\PHPMailer\PHPMailer\Exception $e) {
        error_log('Mail error: ' . $mailer->ErrorInfo);
        return false;
    }
}

// Письмо с ссылкой подтверждения и выдача нового токена
function issueVerificationToken(PDO $pdo, int $userId, string $mail, string $name): bool {
    $token = bin2hex(random_bytes(32));
    $pdo->prepare(
        'UPDATE users SET verify_token = ?, verify_expires = DATE_ADD(NOW(), INTERVAL 24 HOUR) WHERE id = ?'
    )->execute([$token, $userId]);

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $link = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'kingofpadel.ru') . '/verify.php?token=' . $token;
    $safeName = e($name);

    $html = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;">'
        . '<h2 style="color:#0a5c5c;">Падел-клуб</h2>'
        . "<p>Привет, {$safeName}!</p>"
        . '<p>Чтобы подтвердить почту, перейди по ссылке:</p>'
        . "<p><a href=\"{$link}\">{$link}</a></p>"
        . '<p style="color:#888;font-size:13px;">Ссылка действует 24 часа. '
        . 'Если это были не ты — просто проигнорируй письмо.</p>'
        . '</div>';

    return sendMail($mail, 'Подтверждение регистрации — Падел-клуб', $html);
}

// Обёртка для совместимости со старым кодом, если где-то вызывалась напрямую
function sendVerificationEmail(string $mail, string $name, string $token): bool {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $link = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'kingofpadel.ru') . '/verify.php?token=' . $token;
    $safeName = e($name);

    $html = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;">'
        . '<h2 style="color:#0a5c5c;">Падел-клуб</h2>'
        . "<p>Привет, {$safeName}!</p>"
        . '<p>Чтобы подтвердить почту, перейди по ссылке:</p>'
        . "<p><a href=\"{$link}\">{$link}</a></p>"
        . '<p style="color:#888;font-size:13px;">Ссылка действует 24 часа. '
        . 'Если это были не ты — просто проигнорируй письмо.</p>'
        . '</div>';

    return sendMail($mail, 'Подтверждение регистрации — Падел-клуб', $html);
}

// ===== Игры: коды приглашений =====

// Сгенерировать уникальный код игры (4 символа без I, O, 0, 1)
function generateJoinCode(PDO $pdo): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $code = '';
        for ($i = 0; $i < 4; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $stmt = $pdo->prepare('SELECT 1 FROM games WHERE invite_code = ? LIMIT 1');
        $stmt->execute([$code]);
        if (!$stmt->fetch()) {
            return $code;
        }
    }
    throw new RuntimeException('Не удалось сгенерировать уникальный код игры.');
}

// Присоединиться к открытой игре по коду
// Возвращает game_id либо массив с ошибкой (для показа пользователю)
function joinGameByCode(PDO $pdo, int $userId, string $code): array {
    $code = strtoupper(trim($code));
    if ($code === '' || mb_strlen($code) > 8) {
        return ['error' => 'Введите код игры.'];
    }

    $stmt = $pdo->prepare('SELECT id, creator_id, status FROM games WHERE invite_code = ? LIMIT 1');
    $stmt->execute([$code]);
    $game = $stmt->fetch();

    if (!$game) {
        return ['error' => 'Игра с таким кодом не найдена.'];
    }

    $gameId = (int)$game['id'];

    if ($game['creator_id'] == $userId) {
        return ['error' => 'Это ваша игра — вы уже в ней.', 'game_id' => $gameId];
    }

    // уже участвует?
    $stmt = $pdo->prepare(
        'SELECT 1 FROM game_participants WHERE game_id = ? AND user_id = ? LIMIT 1'
    );
    $stmt->execute([$gameId, $userId]);
    if ($stmt->fetch()) {
        return ['game_id' => $gameId];
    }

    // проверить свободные места (максимум 4 игрока в паделе)
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM game_participants WHERE game_id = ?');
    $stmt->execute([$gameId]);
    if ((int)$stmt->fetchColumn() >= 4) {
        return ['error' => 'В этой игре уже нет свободных мест.', 'game_id' => $gameId];
    }

    $pdo->prepare('INSERT INTO game_participants (game_id, user_id) VALUES (?, ?)')
        ->execute([$gameId, $userId]);

    return ['game_id' => $gameId];
}

// ===== Игры: страница игры =====

// Игра по id
function getGameById(PDO $pdo, int $gameId): ?array {
    $stmt = $pdo->prepare(
        'SELECT g.*, u.name AS creator_name
         FROM games g
         JOIN users u ON u.id = g.creator_id
         WHERE g.id = ?'
    );
    $stmt->execute([$gameId]);
    return $stmt->fetch() ?: null;
}

// Участники игры: имя, рейтинг, время присоединения
function getGameParticipants(PDO $pdo, int $gameId): array {
    $stmt = $pdo->prepare(
        'SELECT gp.user_id, gp.joined_at, u.name, u.rating
         FROM game_participants gp
         JOIN users u ON u.id = gp.user_id
         WHERE gp.game_id = ?
         ORDER BY gp.joined_at'
    );
    $stmt->execute([$gameId]);
    return $stmt->fetchAll();
}

function isGameParticipant(PDO $pdo, int $gameId, int $userId): bool {
    $stmt = $pdo->prepare('SELECT 1 FROM game_participants WHERE game_id = ? AND user_id = ?');
    $stmt->execute([$gameId, $userId]);
    return (bool)$stmt->fetch();
}

// Присоединиться к игре (повторный вызов не создаёт дубликат, вернёт null)
function joinGame(PDO $pdo, int $gameId, int $userId): ?string {
    $game = $pdo->prepare('SELECT creator_id FROM games WHERE id = ?');
    $game->execute([$gameId]);
    $row = $game->fetch();
    if (!$row) {
        return 'Игра не найдена.';
    }

    if (isGameParticipant($pdo, $gameId, $userId)) {
        return null; // уже участник — считаем успехом
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM game_participants WHERE game_id = ?');
    $stmt->execute([$gameId]);
    if ((int)$stmt->fetchColumn() >= 4) {
        return 'В этой игре уже нет свободных мест.';
    }

    $pdo->prepare('INSERT INTO game_participants (game_id, user_id) VALUES (?, ?)')
        ->execute([$gameId, $userId]);
    return null;
}

// Покинуть игру. Организатор выйти не может — сначала удалите игру или передайте роль
function leaveGame(PDO $pdo, int $gameId, int $userId): ?string {
    $stmt = $pdo->prepare('SELECT creator_id FROM games WHERE id = ?');
    $stmt->execute([$gameId]);
    $game = $stmt->fetch();
    if (!$game) {
        return 'Игра не найдена.';
    }
    if ((int)$game['creator_id'] === $userId) {
        return 'Организатор не может покинуть игру — удалите игру или передайте роль.';
    }
    $pdo->prepare('DELETE FROM game_participants WHERE game_id = ? AND user_id = ?')
        ->execute([$gameId, $userId]);
    return null;
}
