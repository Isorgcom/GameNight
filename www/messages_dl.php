<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_dm.php';
require_once __DIR__ . '/_notifications.php';
header('Content-Type: application/json');

$current = require_login();
$db      = get_db();
$uid     = (int)$current['id'];

function fail(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}
function ok(array $extra = []): void {
    echo json_encode(array_merge(['ok' => true], $extra));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
if (!csrf_verify()) fail('Invalid CSRF token', 403);

$action = $_POST['action'] ?? '';

/**
 * Resolve the conversation this request addresses: conv_id directly (must be
 * a participant), or user_id for 1:1 (may not exist yet). Returns
 * [convRow|null, otherUserRow|null].
 */
function resolve_target(PDO $db, array $current, int $uid): array {
    $conv_id  = (int)($_POST['conv_id'] ?? 0);
    $other_id = (int)($_POST['user_id'] ?? 0);
    if ($conv_id > 0) {
        $conv = dm_conversation($db, $conv_id);
        if (!$conv) fail('Unknown conversation.', 404);
        // Event chats: refresh roster-driven membership before the access check,
        // so RSVP flips take effect on the next interaction.
        if (!empty($conv['event_id'])) dm_sync_event_chat($db, $conv);
        // Uniform 404 for any conversation you're not in (event chat or not) so
        // conversation IDs can't be enumerated by a 403-vs-404 difference. The
        // helpful "RSVP yes to join" message lives on message_thread.php?event=.
        if (!dm_participant($db, $conv_id, $uid)) fail('Unknown conversation.', 404);
        return [$conv, null];
    }
    if ($other_id > 0 && $other_id !== $uid) {
        $s = $db->prepare('SELECT id, username, role FROM users WHERE id = ?');
        $s->execute([$other_id]);
        $other = $s->fetch();
        $s->closeCursor();
        if (!$other) fail('Unknown recipient.', 404);
        return [dm_conversation_for($db, $uid, $other_id), $other];
    }
    fail('Missing conversation.');
}

switch ($action) {

    case 'send': {
        [$conv, $other] = resolve_target($db, $current, $uid);
        $body = trim((string)($_POST['body'] ?? ''));
        // Pictures may ride with the words, or stand alone (v1.13.0): up to six,
        // checked as upload.php checks them (pictures_check, db.php); nothing is
        // written to disk until every refusal below is past.
        $pics = pictures_check('image', $uid, ($current['role'] ?? '') === 'admin');
        if (!$pics['ok']) fail($pics['error'], str_contains($pics['error'], 'Daily') ? 429 : 400);
        $pics = $pics['files'];
        if ($body === '' && !$pics) fail('Message is empty.');
        if (mb_strlen($body) > 4000) fail('Message is too long (4000 character max).');

        $s = $db->prepare("SELECT COUNT(*) FROM dm_messages WHERE sender_id = ? AND created_at > datetime('now','-1 hour')");
        $s->execute([$uid]);
        if ((int)db_val($s) >= MAX_DM_MESSAGES_PER_HOUR) fail('Slow down — you have hit the hourly message limit.', 429);

        if (!$conv) {
            // Fresh 1:1: scope + new-conversation cap
            if (!dm_can_send_pair($db, $current, $other)) {
                fail('You can only message people you share a league, event, or contact link with.', 403);
            }
            $s = $db->prepare("SELECT COUNT(*) FROM dm_conversations WHERE created_by = ? AND created_at > datetime('now','-1 day')");
            $s->execute([$uid]);
            if ((int)db_val($s) >= MAX_DM_NEW_CONVERSATIONS_PER_DAY) fail('You have started too many new conversations today.', 429);
            $conv = dm_get_or_create_conversation($db, $uid, (int)$other['id'], $uid);
        } elseif ($other !== null) {
            // Existing 1:1 addressed by user_id: ensure my participant row and
            // sendability (covers conversations the other side started).
            if (!dm_participant($db, (int)$conv['id'], $uid)) {
                if (!dm_can_send_pair($db, $current, $other)) fail('You can only message people you share a league, event, or contact link with.', 403);
                $conv = dm_get_or_create_conversation($db, $uid, (int)$other['id'], $uid);
            }
        }

        $names = pictures_store($pics, DM_UPLOAD_DIR, $uid);
        if ($names === null) fail('Could not save the pictures.', 500);
        try {
            $db->prepare('INSERT INTO dm_messages (conversation_id, sender_id, body, attachment) VALUES (?, ?, ?, ?)')
               ->execute([(int)$conv['id'], $uid, $body, attachment_store($names)]);
        } catch (Throwable $e) {
            foreach ($names as $n) @unlink(DM_UPLOAD_DIR . $n);
            throw $e;
        }
        $msg_id = (int)$db->lastInsertId();
        foreach ($names as $n) db_log_activity($uid, 'uploaded image: dm/' . $n);
        $db->prepare('UPDATE dm_conversations SET last_message_at = CURRENT_TIMESTAMP WHERE id = ?')
           ->execute([(int)$conv['id']]);
        // My own read pointer follows my sends.
        $db->prepare('UPDATE dm_participants SET last_read_msg_id = ? WHERE conversation_id = ? AND user_id = ?')
           ->execute([$msg_id, (int)$conv['id'], $uid]);

        // The bell and the browser push are written now. The email or text goes
        // out from the background drain a moment later (dm_alert_drain() in
        // cron_drain.php), and only when someone is not looking at this
        // conversation; the 5-minute cron sweep covers a drain that never ran.
        if (dm_notify($db, $conv, $current, $body) > 0) drain_queue_async();
        ok(['id' => $msg_id, 'conv_id' => (int)$conv['id'], 'attachments' => pictures_urls($names, DM_UPLOAD_URL)]);
    }

    case 'clear': {
        [$conv, $other] = resolve_target($db, $current, $uid);
        if (!$conv || !dm_participant($db, (int)$conv['id'], $uid)) fail('Unknown conversation.', 404);
        $s = $db->prepare('SELECT COALESCE(MAX(id),0) FROM dm_messages WHERE conversation_id = ?');
        $s->execute([(int)$conv['id']]);
        $db->prepare('UPDATE dm_participants SET cleared_before_id = ? WHERE conversation_id = ? AND user_id = ?')
           ->execute([(int)db_val($s), (int)$conv['id'], $uid]);
        ok();
    }

    case 'leave': {
        [$conv, $other] = resolve_target($db, $current, $uid);
        if (!$conv || empty($conv['is_group'])) fail('Only group conversations can be left.');
        $me = dm_participant($db, (int)$conv['id'], $uid);
        if (!$me) fail('Unknown conversation.', 404);
        // Roster-driven members leave an event chat by changing their RSVP;
        // manually-added extras (not on the roster) may leave directly.
        if (!empty($conv['event_id']) && dm_event_chat_event_exists($db, (int)$conv['event_id']) && empty($me['manual_add'])) {
            fail('Event chat membership follows the event — change your RSVP to leave.');
        }
        $db->prepare('DELETE FROM dm_participants WHERE conversation_id = ? AND user_id = ?')
           ->execute([(int)$conv['id'], $uid]);
        // Last one out: remove the empty conversation (cascades messages; the
        // pictures first, since nothing else will).
        $s = $db->prepare('SELECT COUNT(*) FROM dm_participants WHERE conversation_id = ?');
        $s->execute([(int)$conv['id']]);
        if ((int)db_val($s) === 0) {
            dm_unlink_attachments($db, 'conversation_id = ?', [(int)$conv['id']]);
            $db->prepare('DELETE FROM dm_conversations WHERE id = ?')->execute([(int)$conv['id']]);
        }
        ok();
    }

    case 'create_group': {
        $title = trim((string)($_POST['title'] ?? ''));
        if (mb_strlen($title) > 60) fail('Group name is too long (60 character max).');
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['user_ids'] ?? ''))), fn($v) => $v > 0 && $v !== $uid)));
        if (count($ids) < 2) fail('Pick at least two people for a group (message one person directly instead).');
        if (count($ids) + 1 > MAX_DM_GROUP_MEMBERS) fail('Groups are limited to ' . MAX_DM_GROUP_MEMBERS . ' members.');
        $s = $db->prepare("SELECT COUNT(*) FROM dm_conversations WHERE created_by = ? AND created_at > datetime('now','-1 day')");
        $s->execute([$uid]);
        if ((int)db_val($s) >= MAX_DM_NEW_CONVERSATIONS_PER_DAY) fail('You have started too many new conversations today.', 429);

        $uq = $db->prepare('SELECT id, username, role FROM users WHERE id = ?');
        foreach ($ids as $mid) {
            $uq->execute([$mid]);
            $m = $uq->fetch();
            $uq->closeCursor();
            if (!$m) fail('One of the selected users no longer exists.');
            if (!dm_can_initiate($db, $current, $m)) fail('You can only add people you share a league, event, or contact link with (' . $m['username'] . ').', 403);
        }
        $conv = dm_create_group($db, $uid, $ids, $title);
        ok(['conv_id' => (int)$conv['id']]);
    }

    case 'add_members': {
        [$conv, $other] = resolve_target($db, $current, $uid);
        if (!$conv) fail('Start the conversation before adding people.');
        if (!dm_participant($db, (int)$conv['id'], $uid)) fail('Unknown conversation.', 404);
        // Event-chat membership follows the event roster; only the host/managers
        // may add extras. (Regular groups let any member add — intended.)
        if (!empty($conv['event_id']) && dm_event_chat_event_exists($db, (int)$conv['event_id'])
            && !can_manage_event($db, (int)$conv['event_id'], $uid, $current['role'] === 'admin', 'guests')) {
            fail('Only the event host can add people to an event chat.', 403);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['user_ids'] ?? ''))), fn($v) => $v > 0 && $v !== $uid)));
        if (!$ids) fail('Pick someone to add.');
        // Cap applies to user-made groups; event chats are bounded by their
        // (host-controlled) roster, so extras aren't capped.
        $count = count(dm_participants($db, (int)$conv['id']));
        if (empty($conv['event_id']) && $count + count($ids) > MAX_DM_GROUP_MEMBERS) fail('Groups are limited to ' . MAX_DM_GROUP_MEMBERS . ' members.');

        $uq = $db->prepare('SELECT id, username, role FROM users WHERE id = ?');
        $toAdd = [];
        foreach ($ids as $mid) {
            $uq->execute([$mid]);
            $m = $uq->fetch();
            $uq->closeCursor();
            if (!$m) fail('One of the selected users no longer exists.');
            if (!dm_can_initiate($db, $current, $m)) fail('You can only add people you share a league, event, or contact link with (' . $m['username'] . ').', 403);
            $toAdd[] = (int)$m['id'];
        }

        $tail = $db->prepare('SELECT COALESCE(MAX(id),0) FROM dm_messages WHERE conversation_id = ?');
        $tail->execute([(int)$conv['id']]);
        $tailId = (int)$tail->fetchColumn();
        $tail->closeCursor();

        $wasPair = empty($conv['is_group']);
        if ($wasPair) {
            // Adding a third person converts the 1:1 into a group. The old
            // pair_key is released so a fresh 1:1 between the two can start
            // later; the newcomer's cleared watermark hides the private pair
            // history — they only see messages from this point on.
            $db->prepare('UPDATE dm_conversations SET is_group = 1, pair_key = NULL WHERE id = ?')
               ->execute([(int)$conv['id']]);
        }
        // New members join read-at-tail with a cleared watermark, so they see
        // messages only from now on — never the pre-join backlog (matches the
        // 1:1->group conversion). manual_add=1 keeps them through roster sync.
        $ins = $db->prepare('INSERT OR IGNORE INTO dm_participants
                             (conversation_id, user_id, last_read_msg_id, cleared_before_id, manual_add)
                             VALUES (?, ?, ?, ?, 1)');
        foreach ($toAdd as $mid) {
            $ins->execute([(int)$conv['id'], $mid, $tailId, $tailId]);
        }
        ok(['conv_id' => (int)$conv['id']]);
    }

    // The host takes out of an event chat someone who was added to it by hand.
    // Until this existed a hand-added member could only leave by themselves.
    // Everyone else is in the chat through the event (going, or helping run
    // it) and leaves it there, so this refuses them rather than removing a
    // member the next sync would put straight back.
    case 'remove_member': {
        [$conv, $other] = resolve_target($db, $current, $uid);
        if (!$conv || !dm_participant($db, (int)$conv['id'], $uid)) fail('Unknown conversation.', 404);
        if (empty($conv['event_id']) || !dm_event_chat_event_exists($db, (int)$conv['event_id'])) {
            fail('Nobody is in charge of a group: people leave it themselves.');
        }
        if (!can_manage_event($db, (int)$conv['event_id'], $uid, $current['role'] === 'admin', 'guests')) {
            fail('Only the event host can remove people from an event chat.', 403);
        }
        $mid = (int)($_POST['member_id'] ?? 0);
        if ($mid === $uid) fail('Use Leave chat to leave it yourself.');
        $m = $mid > 0 ? dm_participant($db, (int)$conv['id'], $mid) : null;
        if (!$m) fail('They are not in this chat.', 404);
        if (empty($m['manual_add'])) {
            fail('They are in this chat through the event: they are going, or they help run it. Take them off the guest list or change their RSVP and they leave the chat.');
        }
        $db->prepare('DELETE FROM dm_participants WHERE conversation_id = ? AND user_id = ?')
           ->execute([(int)$conv['id'], $mid]);
        // Their bell rows for this chat point at a page they can no longer open.
        $db->prepare("UPDATE user_notifications SET is_read = 1
                      WHERE user_id = ? AND notify_type = 'dm' AND is_read = 0 AND link = ?")
           ->execute([$mid, '/message_thread.php?conv=' . (int)$conv['id']]);
        db_log_activity($uid, 'removed user id: ' . $mid . ' from the chat of event id: ' . (int)$conv['event_id']);
        ok();
    }

    case 'since': {
        // Poll for messages newer than a given id; marks them read and doubles
        // as the presence heartbeat.
        [$conv, $other] = resolve_target($db, $current, $uid);
        if (!$conv) ok(['messages' => []]);
        $me = dm_participant($db, (int)$conv['id'], $uid);
        if (!$me) fail('Unknown conversation.', 404);
        dm_touch_seen($db, (int)$conv['id'], $uid);
        $after = max((int)($_POST['after_id'] ?? 0), (int)$me['cleared_before_id']);
        $s = $db->prepare('SELECT m.id, m.sender_id, m.body, m.attachment, m.created_at, u.username, u.avatar_path
                           FROM dm_messages m JOIN users u ON u.id = m.sender_id
                           WHERE m.conversation_id = ? AND m.id > ? ORDER BY m.id');
        $s->execute([(int)$conv['id'], $after]);
        $rows = $s->fetchAll();
        if ($rows) dm_mark_read($db, (int)$conv['id'], $uid);
        $viewer_tz = new DateTimeZone(display_timezone($uid));
        $out = [];
        $chatNames = dm_conv_names($db, $conv);
        foreach ($rows as $r) {
            $when = new DateTime($r['created_at'], new DateTimeZone('UTC'));
            $when->setTimezone($viewer_tz);
            $out[] = [
                'id'          => (int)$r['id'],
                'mine'        => (int)$r['sender_id'] === $uid,
                'sender'      => (string)$r['username'],
                'sender_name' => dm_shown_name((string)$r['username'], $chatNames),
                'avatar_path' => $r['avatar_path'] ?? null,
                'body'        => (string)$r['body'],
                'attachments' => pictures_urls(attachment_list($r['attachment'] ?? null), DM_UPLOAD_URL),
                'when'        => $when->format('M j g:ia'),
            ];
        }
        // Reactions come back only when the conversation's react_rev is not
        // the one this screen already has, so a quiet poll stays a few bytes.
        $rev = (int)$db->query('SELECT react_rev FROM dm_conversations WHERE id = ' . (int)$conv['id'])->fetchColumn();
        $extra = ['react_rev' => $rev];
        if (!isset($_POST['react_rev']) || (int)$_POST['react_rev'] !== $rev) {
            $extra['reactions'] = (object)dm_reactions_for($db, (int)$conv['id'], (int)$me['cleared_before_id'], $uid);
        }
        ok(['messages' => $out] + $extra);
    }

    case 'react': {
        // Put, swap or take off my emoji on one message (v1.54.0). Only someone
        // in the conversation, only on a message they can still see, only an
        // emoji from the list. Nobody is told: no bell, push, email or text.
        [$conv, $other] = resolve_target($db, $current, $uid);
        if (!$conv) fail('Unknown message.', 404);
        $me = dm_participant($db, (int)$conv['id'], $uid);
        if (!$me) fail('Unknown conversation.', 404);
        $mid   = (int)($_POST['message_id'] ?? 0);
        $emoji = (string)($_POST['emoji'] ?? '');
        if ($emoji !== '' && !dm_reaction_allowed($emoji)) fail('That reaction is not available.');
        $s = $db->prepare('SELECT id FROM dm_messages WHERE id = ? AND conversation_id = ? AND id > ?');
        $s->execute([$mid, (int)$conv['id'], (int)$me['cleared_before_id']]);
        if (!db_val($s)) fail('Unknown message.', 404);
        $s = $db->prepare("SELECT COUNT(*) FROM dm_reactions WHERE user_id = ? AND created_at > datetime('now','-1 hour')");
        $s->execute([$uid]);
        if ($emoji !== '' && (int)db_val($s) >= DM_REACTIONS_PER_HOUR) fail('Slow down: you have hit the hourly reaction limit.', 429);
        $what = dm_react($db, (int)$conv['id'], $uid, $mid, $emoji);
        $map  = dm_reactions_for($db, (int)$conv['id'], (int)$me['cleared_before_id'], $uid, $mid);
        ok(['result' => $what, 'message_id' => $mid, 'reactions' => $map[$mid] ?? []]);
    }

    case 'list_status': {
        // Cheap change-detector for the Messages list page.
        $s = $db->prepare('SELECT COALESCE(MAX(m.id),0) FROM dm_messages m
                           JOIN dm_participants p ON p.conversation_id = m.conversation_id
                           WHERE p.user_id = ?');
        $s->execute([$uid]);
        ok(['max_id' => (int)db_val($s), 'unread' => dm_unread_count($db, $uid)]);
    }

    default:
        fail('Unknown action.');
}
