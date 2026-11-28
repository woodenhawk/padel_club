<?php
// chat_messages_partial.php — только лента сообщений, для обычного вывода и для AJAX
if (!$messages): ?>
    <p class="empty-note">Сообщений пока нет — напиши первым!</p>
<?php endif; ?>

<?php foreach ($messages as $msg):
    $isMine = (int)$msg['sender_id'] === $userId;
    ?>
    <div class="msg-row <?= $isMine ? 'msg-mine' : 'msg-theirs' ?>">
        <?php if (!$isMine): ?>
            <div class="msg-avatar"><?= renderAvatar([
                    'id'     => $msg['sender_id'],
                    'name'   => $msg['sender_name'],
                    'avatar' => $msg['sender_avatar'],
                ], 36) ?></div>
        <?php endif; ?>
        <div class="msg-bubble">
            <p><?= nl2br(htmlspecialchars($msg['message'] ?? $msg['body'], ENT_QUOTES, 'UTF-8')) ?></p>
            <span class="msg-time"><?= date('H:i', strtotime($msg['created_at'])) ?></span>
        </div>
    </div>
<?php endforeach; ?>
