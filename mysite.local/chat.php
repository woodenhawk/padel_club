<?php
// chat.php — диалог (личный или беседа)
// Параметры: id (существующий чат) ИЛИ user_id (диалог с пользователем,
// создаётся только при первом отправленном сообщении)
require_once 'db.php';
require_once 'avatars.php';
if (!isset($_SESSION['user_id'])) {
    $_SESSION['errors'] = ['Сначала войдите в аккаунт.'];
    header('Location: index.php?tab=login');
    exit;
}

$userId   = (int)$_SESSION['user_id'];
$chatId   = (int)($_GET['id'] ?? 0);
$targetId = (int)($_GET['user_id'] ?? ($_POST['target_user_id'] ?? 0));

$isNewDialog = false;   // диалог ещё не существует в базе
$targetName  = '';

if ($chatId > 0) {
    // Существующий чат: проверяем доступ
    if (!isChatParticipant($pdo, $chatId, $userId)) {
        $_SESSION['errors'] = ['Чат не найден или доступ запрещён.'];
        header('Location: chats.php');
        exit;
    }

    $stmt = $pdo->prepare('SELECT type, title FROM chats WHERE id = ?');
    $stmt->execute([$chatId]);
    $chat = $stmt->fetch();

    if ($chat['type'] === 'duo') {
        $stmt = $pdo->prepare(
                'SELECT u.name FROM chat_participants cp
             JOIN users u ON u.id = cp.user_id
             WHERE cp.chat_id = ? AND cp.user_id != ?'
        );
        $stmt->execute([$chatId, $userId]);
        $chatTitle = $stmt->fetchColumn() ?: 'Диалог';
    } else {
        $chatTitle = $chat['title'] ?: 'Беседа';
    }

    // Отметка «прочитано»
    $pdo->prepare('UPDATE chat_participants SET last_read_at = NOW() WHERE chat_id = ? AND user_id = ?')
            ->execute([$chatId, $userId]);

} elseif ($targetId > 0) {
    // Диалог «на перспективу»: чата может ещё не быть
    if ($targetId === $userId) {
        $_SESSION['errors'] = ['Нельзя написать самому себе.'];
        header('Location: chats.php');
        exit;
    }

    $stmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
    $stmt->execute([$targetId]);
    $targetName = $stmt->fetchColumn();

    if (!$targetName) {
        $_SESSION['errors'] = ['Пользователь не найден.'];
        header('Location: chats.php');
        exit;
    }

    $chatId = findDuoChat($pdo, $userId, $targetId);

    if ($chatId) {
        // Чат уже есть — просто открываем его
        header('Location: chat.php?id=' . $chatId);
        exit;
    }

    // Чата нет: показываем пустое окно, создаём только при отправке
    $isNewDialog = true;
    $chatTitle   = $targetName;

} else {
    $_SESSION['errors'] = ['Диалог не найден.'];
    header('Location: chats.php');
    exit;
}

// Отправка сообщения
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!checkCsrf($_POST['csrf_token'] ?? null)) {
        $_SESSION['errors'] = ['Ошибка безопасности: обновите страницу и попробуйте ещё раз.'];
        header('Location: chat.php' . ($isNewDialog ? '?user_id=' . $targetId : '?id=' . $chatId));
        exit;
    }

    $body = trim($_POST['body'] ?? '');

    if ($body === '') {
        $_SESSION['errors'] = ['Сообщение пустое.'];
        $redirect = $isNewDialog ? '?user_id=' . $targetId : '?id=' . $chatId;
    } elseif (mb_strlen($body) > 2000) {
        $_SESSION['errors'] = ['Сообщение слишком длинное (максимум 2000 символов).'];
        $redirect = $isNewDialog ? '?user_id=' . $targetId : '?id=' . $chatId;
    } else {
        if ($isNewDialog) {
            // Первое сообщение — только теперь создаём чат
            $chatId = getOrCreateDuoChat($pdo, $userId, $targetId);
        }
        $pdo->prepare('INSERT INTO messages (chat_id, sender_id, body) VALUES (?, ?, ?)')
                ->execute([$chatId, $userId, $body]);

        // Новое сообщение реанимирует чат для всех участников
        $pdo->prepare('UPDATE chat_participants SET hidden_at = NULL WHERE chat_id = ?')
                ->execute([$chatId]);

        $redirect = '?id=' . $chatId;
    }

    header('Location: chat.php' . $redirect);
    exit;
}

// Сообщения чата (у нового диалога их нет)
$messages = [];
if (!$isNewDialog) {
    $stmt = $pdo->prepare(
            'SELECT m.id, m.sender_id, m.body, m.created_at, m.edited_at, m.is_deleted,
                u.name AS sender_name, u.avatar AS sender_avatar
         FROM messages m
         JOIN users u ON u.id = m.sender_id
         WHERE m.chat_id = ?
         ORDER BY m.id'
    );
    $stmt->execute([$chatId]);
    $messages = $stmt->fetchAll();
}
$lastMessageId = $messages ? (int)end($messages)['id'] : 0;

?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($chatTitle, ENT_QUOTES, 'UTF-8') ?> — Падел-клуб</title>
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

<?php $currentPage = 'chats'; ?>
<?php require 'nav.php'; ?>

<div class="container container-wide">
    <div class="card card-chat">

        <h1><?= htmlspecialchars($chatTitle, ENT_QUOTES, 'UTF-8') ?></h1>

        <?php if (!empty($_SESSION['errors'])): ?>
            <div class="message error-box">
                <?php foreach ($_SESSION['errors'] as $e): ?>
                    <p><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endforeach; ?>
            </div>
            <?php unset($_SESSION['errors']); ?>
        <?php endif; ?>

        <div class="chat-window" id="chatWindow">
            <?php if (!$messages): ?>
                <p class="empty-note">Сообщений пока нет. Напиши первым!</p>
            <?php endif; ?>
            <?php foreach ($messages as $m):
                $mine    = (int)$m['sender_id'] === $userId;
                $deleted = (int)$m['is_deleted'] === 1;
                ?>
                <div class="chat-msg <?= $mine ? 'msg-mine can-edit' : 'msg-their' ?>" data-id="<?= (int)$m['id'] ?>">
                    <div class="msg-bubble">
                        <?php if (!$mine): ?>
                            <span class="msg-author"><?= htmlspecialchars($m['sender_name'], ENT_QUOTES, 'UTF-8') ?></span>
                        <?php endif; ?>

                        <?php if ($deleted): ?>
                            <span class="msg-text msg-deleted">Сообщение удалено</span>
                        <?php else: ?>
                            <span class="msg-text"><?= nl2br(htmlspecialchars($m['body'], ENT_QUOTES, 'UTF-8')) ?></span>
                        <?php endif; ?>

                        <span class="msg-time">
                            <?= date('H:i', strtotime($m['created_at'])) ?>
                            <?php if (!$deleted && !empty($m['edited_at'])): ?> · изменено<?php endif; ?>
                        </span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <form method="POST" class="chat-form">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <?php if ($isNewDialog): ?>
                <input type="hidden" name="target_user_id" value="<?= $targetId ?>">
            <?php endif; ?>
            <textarea name="body" rows="1" maxlength="2000" placeholder="Сообщение…" required></textarea>
            <button type="submit" class="btn">➤</button>
        </form>

        <div class="actions">
            <a href="chats.php" class="btn btn-outline">К диалогам</a>
        </div>

    </div>
</div>

<script>
    const chatId = <?= (int)$chatId ?>;
    let lastId = <?= $lastMessageId ?>;
    let lastSync = '<?= date('Y-m-d H:i:s') ?>';
    const isNewDialog = <?= $isNewDialog ? 'true' : 'false' ?>;
    const csrfToken = '<?= csrfToken() ?>';

    const chatWindow = document.getElementById('chatWindow');

    function escapeHtml(s) {
        const d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }

    function findMsg(id) {
        return document.querySelector('.chat-msg[data-id="' + id + '"]');
    }

    function fillBubble(node, m) {
        const bubble = node.querySelector('.msg-bubble');
        if (m.deleted) {
            bubble.innerHTML =
                '<span class="msg-text msg-deleted">Сообщение удалено</span>' +
                '<span class="msg-time">' + m.time + '</span>';
            node.classList.remove('can-edit');
            return;
        }
        const author = m.mine ? '' :
            '<span class="msg-author">' + escapeHtml(m.sender_name) + '</span>';
        const edited = m.edited ? ' · изменено' : '';
        bubble.innerHTML =
            author +
            '<span class="msg-text">' + escapeHtml(m.body) + '</span>' +
            '<span class="msg-time">' + m.time + edited + '</span>';
        if (m.mine) node.classList.add('can-edit');
    }

    function appendMessage(m) {
        const node = document.createElement('div');
        node.className = 'chat-msg ' + (m.mine ? 'msg-mine can-edit' : 'msg-their');
        node.dataset.id = m.id;
        fillBubble(node, m);
        chatWindow.appendChild(node);
    }

    function applyUpdate(m) {
        const node = findMsg(m.id);
        if (!node) { appendMessage(m); return; }
        fillBubble(node, m);
    }

    function scrollBottom() {
        chatWindow.scrollTop = chatWindow.scrollHeight;
    }

    // Закрываем меню где бы оно ни находилось (теперь оно в document.body)
    function closeMenus() {
        document.querySelectorAll('.msg-menu').forEach(m => m.remove());
    }

    // --- Меню «Редактировать / Удалить» по клику на свой пузырь ---
    chatWindow.addEventListener('click', (e) => {
        const node = e.target.closest('.chat-msg.can-edit');
        if (!node) { closeMenus(); return; }
        if (e.target.closest('.msg-menu, .msg-edit-area')) return;
        closeMenus();

        const menu = document.createElement('div');
        menu.className = 'msg-menu';
        menu.innerHTML =
            '<button type="button" class="msg-menu-btn act-edit">✏ Редактировать</button>' +
            '<button type="button" class="msg-menu-btn act-delete">🗑 Удалить</button>';

        // Позиционируем относительно экрана, чтобы меню не обрезалось окном чата
        document.body.appendChild(menu);
        const bubbleRect = node.querySelector('.msg-bubble').getBoundingClientRect();
        const menuRect   = menu.getBoundingClientRect();

        let top = bubbleRect.top - menuRect.height - 6;  // над пузырём
        if (top < 8) top = bubbleRect.bottom + 6;        // не влезло сверху — под пузырь

        let left = bubbleRect.left;
        if (left + menuRect.width > window.innerWidth - 8) {
            left = window.innerWidth - menuRect.width - 8;
        }
        menu.style.top  = top + 'px';
        menu.style.left = left + 'px';


        // --- Удаление ---
        menu.querySelector('.act-delete').addEventListener('click', () => {
            const oldTime = (node.querySelector('.msg-time')?.textContent || '')
                .replace(' · изменено', '');

            fetch('chat_msg_api.php', {
                method: 'POST',
                body: new URLSearchParams({
                    csrf_token: csrfToken,
                    action: 'delete',
                    message_id: node.dataset.id
                })
            })
                .then(res => res.json())
                .then(data => {
                    if (data.ok) {
                        node.classList.remove('can-edit');
                        node.querySelector('.msg-bubble').innerHTML =
                            '<span class="msg-text msg-deleted">Сообщение удалено</span>' +
                            '<span class="msg-time">' + oldTime + '</span>';
                    }
                    closeMenus();
                });
        });

        // --- Редактирование ---
        menu.querySelector('.act-edit').addEventListener('click', () => {
            closeMenus();

            const textEl = node.querySelector('.msg-text');
            if (!textEl) return;
            const current = textEl.textContent;
            const timeMatch = (node.querySelector('.msg-time')?.textContent || '').match(/\d{2}:\d{2}/);
            const msgTime = timeMatch ? timeMatch[0] : '';

            const editor = document.createElement('div');
            editor.className = 'msg-edit-area';
            editor.innerHTML =
                '<textarea class="msg-edit-input" maxlength="2000"></textarea>' +
                '<div class="msg-edit-btns">' +
                '<button type="button" class="btn btn-sm edit-save">Сохранить</button>' +
                '<button type="button" class="btn btn-outline btn-sm edit-cancel">Отмена</button>' +
                '</div>';
            editor.querySelector('textarea').value = current;
            node.querySelector('.msg-bubble').innerHTML = '';
            node.querySelector('.msg-bubble').appendChild(editor);
            editor.querySelector('.msg-edit-input').focus();

            editor.querySelector('.edit-save').addEventListener('click', () => {
                const body = editor.querySelector('.msg-edit-input').value.trim();
                if (!body) return;
                fetch('chat_msg_api.php', {
                    method: 'POST',
                    body: new URLSearchParams({
                        csrf_token: csrfToken,
                        action: 'edit',
                        message_id: node.dataset.id,
                        body: body
                    })
                })
                    .then(res => res.json())
                    .then(data => {
                        if (data.ok) {
                            fillBubble(node, {
                                mine: true, deleted: false,
                                body: body, edited: true,
                                time: msgTime, sender_name: ''
                            });
                        } else {
                            fillBubble(node, {
                                mine: true, deleted: false,
                                body: current, edited: false,
                                time: msgTime, sender_name: ''
                            });
                        }
                    });
            });

            editor.querySelector('.edit-cancel').addEventListener('click', () => {
                fillBubble(node, {
                    mine: true, deleted: false,
                    body: current, edited: false,
                    time: msgTime, sender_name: ''
                });
            });
        });
    });

    // Закрытие меню: клик в любое место, Escape, прокрутка чата
    document.addEventListener('click', (e) => {
        if (e.target.closest('.msg-menu')) return;
        if (e.target.closest('.chat-msg.can-edit .msg-bubble')) return;
        closeMenus();
    }, true);

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeMenus();
    });

    chatWindow.addEventListener('scroll', closeMenus);

    // --- Отправка по Enter, перенос строки по Shift+Enter ---
    const chatForm  = document.querySelector('.chat-form');
    const chatInput = chatForm.querySelector('textarea');

    chatInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            if (chatInput.value.trim()) {
                chatForm.requestSubmit();
            }
        }
    });

    chatInput.addEventListener('input', () => {
        chatInput.style.height = 'auto';
        chatInput.style.height = Math.min(chatInput.scrollHeight, 140) + 'px';
    });

    chatForm.addEventListener('submit', () => {
        setTimeout(() => { chatInput.value = ''; chatInput.style.height = 'auto'; }, 0);
    });

    scrollBottom();

    // --- Автообновление: новые и изменённые сообщения ---
    if (!isNewDialog) {
        setInterval(async () => {
            try {
                const res = await fetch(
                    'chat_api.php?chat_id=' + chatId +
                    '&after=' + lastId +
                    '&sync=' + encodeURIComponent(lastSync)
                );
                const data = await res.json();
                lastSync = data.sync;

                data.messages.forEach(m => {
                    applyUpdate(m);
                    lastId = Math.max(lastId, m.id);
                });
                if (data.messages.length) {
                    scrollBottom();
                    fetch('chat_api.php?chat_id=' + chatId + '&read=1');
                }
            } catch (e) { /* молча ждём следующего тика */ }
        }, 3000);
    }
</script>

</body>
</html>
