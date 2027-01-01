<?php
/**
 * Direct-message helpers — participant model. A conversation is either a 1:1
 * pair (pair_key 'minId:maxId', UNIQUE) or a group (is_group=1, pair_key NULL,
 * optional title). All per-member state lives on dm_participants:
 *   cleared_before_id — soft delete: my views only show messages with a
 *                       higher id; other members keep everything
 *   last_read_msg_id  — my read pointer (replaces dm_messages.read_at)
 *   last_seen_at      — presence heartbeat (thread open / 4s poll)
 *   last_alert_at     — when I was last emailed/texted about this conversation
 *   last_alert_msg_id — the newest message that alert was about
 *
 * Who can START a 1:1 (dm_can_initiate) / be ADDED to a group:
 *   - the one starting it is an admin (an admin can reach anyone). Being an
 *     admin does NOT make an account reachable. It once did, which put the
 *     admin in every user's picker and let any host pull it into a group.
 *     Users reach the site through Support (support.php) instead.
 *   - they share a league (league_members)
 *   - they share an event (both have base event_invites rows), or one is the
 *     creator of an event the other is invited to
 *   - the recipient is in the initiator's contacts with a linked account
 * Sending inside an existing conversation is always allowed for participants.
 */

function dm_can_initiate(PDO $db, array $sender, array $recipient): bool {
    // One way only: an admin may start with anyone, but an admin on the
    // receiving end is judged by the same links as everybody else.
    if (($sender['role'] ?? '') === 'admin') return true;
    $sid = (int)$sender['id'];
    $rid = (int)$recipient['id'];

    // Shared league
    $q = $db->prepare('SELECT 1 FROM league_members a
                       JOIN league_members b ON b.league_id = a.league_id AND b.user_id = ?
                       WHERE a.user_id = ? LIMIT 1');
    $q->execute([$rid, $sid]);
    if (db_val($q)) return true;

    // Shared event (base invite rows, matched by the account id the host linked).
    // A guest held for a later wave of invitations has not been invited: the
    // event gives them no reach to its guests, and its guests none to them.
    $q = $db->prepare("SELECT 1 FROM event_invites a
                       JOIN event_invites b ON b.event_id = a.event_id AND b.occurrence_date IS NULL
                       WHERE a.occurrence_date IS NULL
                         AND a.user_id = ? AND b.user_id = ?
                         AND COALESCE(a.approval_status, 'approved') <> 'held'
                         AND COALESCE(b.approval_status, 'approved') <> 'held' LIMIT 1");
    $q->execute([$sid, $rid]);
    if (db_val($q)) return true;

    // Host <-> guest: one created an event the other is invited to. A host
    // reaches anyone on their own list; a guest held for a later wave does
    // not reach the host through a list they do not know they are on.
    $q = $db->prepare("SELECT 1 FROM events e
                       JOIN event_invites i ON i.event_id = e.id AND i.occurrence_date IS NULL
                       WHERE (e.created_by = ? AND i.user_id = ?)
                          OR (e.created_by = ? AND i.user_id = ? AND COALESCE(i.approval_status, 'approved') <> 'held') LIMIT 1");
    $q->execute([$sid, $rid, $rid, $sid]);
    if (db_val($q)) return true;

    // Linked contact in the sender's address book
    $q = $db->prepare('SELECT 1 FROM user_contacts WHERE owner_user_id = ? AND linked_user_id = ? LIMIT 1');
    $q->execute([$sid, $rid]);
    if (db_val($q)) return true;

    // Someone waiting on a request to join a league: its owner and managers
    // may ask who they are before deciding (v1.64.0). One way only, and only
    // while the request is pending; the person can answer inside the
    // conversation once it has a message.
    $q = $db->prepare("SELECT 1 FROM league_join_requests r
                       JOIN league_members m ON m.league_id = r.league_id AND m.user_id = ?
                                            AND m.role IN ('owner','manager')
                       WHERE r.user_id = ? AND r.status = 'pending' LIMIT 1");
    $q->execute([$sid, $rid]);
    return (bool)db_val($q);
}

/** Existing 1:1 conversation row for a pair, or null. */
function dm_conversation_for(PDO $db, int $x, int $y): ?array {
    $q = $db->prepare('SELECT * FROM dm_conversations WHERE pair_key = ?');
    $q->execute([min($x, $y) . ':' . max($x, $y)]);
    $row = $q->fetch();
    $q->closeCursor();
    return $row ?: null;
}

/** Conversation row by id, or null. */
function dm_conversation(PDO $db, int $conv_id): ?array {
    $q = $db->prepare('SELECT * FROM dm_conversations WHERE id = ?');
    $q->execute([$conv_id]);
    $row = $q->fetch();
    $q->closeCursor();
    return $row ?: null;
}

/** My participant row in a conversation, or null (= no access). */
function dm_participant(PDO $db, int $conv_id, int $uid): ?array {
    $q = $db->prepare('SELECT * FROM dm_participants WHERE conversation_id = ? AND user_id = ?');
    $q->execute([$conv_id, $uid]);
    $row = $q->fetch();
    $q->closeCursor();
    return $row ?: null;
}

/** All members of a conversation with usernames, joined-order. */
function dm_participants(PDO $db, int $conv_id): array {
    $q = $db->prepare('SELECT p.*, u.username FROM dm_participants p
                       JOIN users u ON u.id = p.user_id
                       WHERE p.conversation_id = ? ORDER BY p.id');
    $q->execute([$conv_id]);
    return $q->fetchAll();
}

/**
 * The names an event chat shows its members by: the league's own for a league
 * game (event_league_names(): known-as first or only, by the league's
 * setting), nothing otherwise. A chat that is not an event's, and a direct
 * message, have no league to ask and keep screen names. Display only.
 */
function dm_conv_names(PDO $db, ?array $conv): array {
    static $memo = [];
    $eid = (int)($conv['event_id'] ?? 0);
    if ($eid <= 0) return ['mode' => 0, 'known' => []];
    if (!isset($memo[$eid])) $memo[$eid] = event_league_names($db, $eid);
    return $memo[$eid];
}

/** A member's name in a chat by dm_conv_names(), as plain text. */
function dm_shown_name(string $username, array $names): string {
    return event_guest_name_text($username, $names);
}

/** Display title: explicit title, or the other members' names from my seat. */
function dm_conversation_title(PDO $db, array $conv, int $uid): string {
    if (!empty($conv['title'])) return (string)$conv['title'];
    $names = [];
    foreach (dm_participants($db, (int)$conv['id']) as $p) {
        if ((int)$p['user_id'] !== $uid) $names[] = $p['username'];
    }
    if (!$names) return 'Conversation';
    return implode(', ', array_slice($names, 0, 4)) . (count($names) > 4 ? ' +' . (count($names) - 4) : '');
}

function dm_get_or_create_conversation(PDO $db, int $x, int $y, ?int $creator = null): array {
    $conv = dm_conversation_for($db, $x, $y);
    if (!$conv) {
        $db->prepare('INSERT OR IGNORE INTO dm_conversations (is_group, pair_key, created_by) VALUES (0, ?, ?)')
           ->execute([min($x, $y) . ':' . max($x, $y), $creator ?? $x]);
        $conv = dm_conversation_for($db, $x, $y);
    }
    foreach ([$x, $y] as $uid) {
        $db->prepare('INSERT OR IGNORE INTO dm_participants (conversation_id, user_id) VALUES (?, ?)')
           ->execute([(int)$conv['id'], $uid]);
    }
    return $conv;
}

/** Create a group with the creator + members (ids already scope-validated). */
function dm_create_group(PDO $db, int $creator_id, array $member_ids, string $title = ''): array {
    $db->prepare('INSERT INTO dm_conversations (is_group, title, created_by) VALUES (1, ?, ?)')
       ->execute([$title !== '' ? $title : null, $creator_id]);
    $conv_id = (int)$db->lastInsertId();
    $ins = $db->prepare('INSERT OR IGNORE INTO dm_participants (conversation_id, user_id) VALUES (?, ?)');
    $ins->execute([$conv_id, $creator_id]);
    foreach ($member_ids as $mid) {
        $ins->execute([$conv_id, (int)$mid]);
    }
    return dm_conversation($db, $conv_id);
}

/** Sending is allowed for participants; a fresh 1:1 additionally needs scope. */
function dm_can_send_pair(PDO $db, array $sender, array $recipient): bool {
    $conv = dm_conversation_for($db, (int)$sender['id'], (int)$recipient['id']);
    if ($conv && dm_participant($db, (int)$conv['id'], (int)$sender['id'])) {
        $q = $db->prepare('SELECT 1 FROM dm_messages WHERE conversation_id = ? LIMIT 1');
        $q->execute([(int)$conv['id']]);
        if (db_val($q)) return true;
    }
    return dm_can_initiate($db, $sender, $recipient);
}

/** Stamp my "viewing this thread" heartbeat (thread load + each poll). */
function dm_touch_seen(PDO $db, int $conv_id, int $uid): void {
    $db->prepare('UPDATE dm_participants SET last_seen_at = CURRENT_TIMESTAMP
                  WHERE conversation_id = ? AND user_id = ?')->execute([$conv_id, $uid]);
}

/** Advance my read pointer to the newest message in the conversation. */
function dm_mark_read(PDO $db, int $conv_id, int $uid): void {
    $db->prepare('UPDATE dm_participants
                  SET last_read_msg_id = (SELECT COALESCE(MAX(id), 0) FROM dm_messages WHERE conversation_id = ?)
                  WHERE conversation_id = ? AND user_id = ?')->execute([$conv_id, $conv_id, $uid]);
}

/** Unread messages to me across all conversations I'm in (watermark-aware). */
function dm_unread_count(PDO $db, int $uid): int {
    $q = $db->prepare('SELECT COUNT(*) FROM dm_messages m
                       JOIN dm_participants p ON p.conversation_id = m.conversation_id AND p.user_id = ?
                       WHERE m.sender_id <> ?
                         AND m.id > MAX(p.last_read_msg_id, p.cleared_before_id)');
    $q->execute([$uid, $uid]);
    return (int)$q->fetchColumn();
}

/**
 * Users the picker offers for a NEW conversation or group: everyone
 * dm_can_initiate would allow. Returns [id => username] sorted by username.
 */
function dm_eligible_recipients(PDO $db, array $user): array {
    $uid = (int)$user['id'];
    if (($user['role'] ?? '') === 'admin') {
        $rows = $db->query('SELECT id, username FROM users ORDER BY LOWER(username)')->fetchAll();
    } else {
        $q = $db->prepare("SELECT id, username FROM users WHERE id <> :me AND (
                id IN (SELECT b.user_id FROM league_members a
                          JOIN league_members b ON b.league_id = a.league_id
                          WHERE a.user_id = :me)
                OR id IN (
                    SELECT b.user_id FROM event_invites a
                    JOIN event_invites b ON b.event_id = a.event_id AND b.occurrence_date IS NULL
                    WHERE a.occurrence_date IS NULL AND a.user_id = :me AND b.user_id IS NOT NULL
                      AND COALESCE(a.approval_status, 'approved') <> 'held'
                      AND COALESCE(b.approval_status, 'approved') <> 'held')
                OR id IN (
                    SELECT i.user_id FROM events e
                    JOIN event_invites i ON i.event_id = e.id AND i.occurrence_date IS NULL
                    WHERE e.created_by = :me AND i.user_id IS NOT NULL)
                OR id IN (SELECT e.created_by FROM events e
                          JOIN event_invites i ON i.event_id = e.id AND i.occurrence_date IS NULL
                          WHERE i.user_id = :me AND COALESCE(i.approval_status, 'approved') <> 'held')
                OR id IN (SELECT linked_user_id FROM user_contacts
                          WHERE owner_user_id = :me AND linked_user_id IS NOT NULL)
                OR id IN (SELECT r.user_id FROM league_join_requests r
                          JOIN league_members m ON m.league_id = r.league_id AND m.user_id = :me
                                               AND m.role IN ('owner','manager')
                          WHERE r.status = 'pending')
            ) ORDER BY LOWER(username)");
        $q->execute([':me' => $uid]);
        $rows = $q->fetchAll();
    }
    $out = [];
    foreach ($rows as $r) {
        if ((int)$r['id'] !== $uid) $out[(int)$r['id']] = $r['username'];
    }
    return $out;
}

/** Does the backing event for an event chat still exist? (Deleted events
 *  release the chat to behave like a normal group: leavable, no sync.) */
function dm_event_chat_event_exists(PDO $db, int $event_id): bool {
    $q = $db->prepare('SELECT 1 FROM events WHERE id = ?');
    $q->execute([$event_id]);
    return (bool)$q->fetchColumn();
}

/** The event chat conversation for an event, or null. */
function dm_event_chat(PDO $db, int $event_id): ?array {
    $q = $db->prepare('SELECT * FROM dm_conversations WHERE event_id = ?');
    $q->execute([$event_id]);
    $row = $q->fetch();
    $q->closeCursor();
    return $row ?: null;
}

/** Get or create the event chat (group titled after the event, owned by its creator). */
function dm_event_chat_get_or_create(PDO $db, array $event): array {
    $conv = dm_event_chat($db, (int)$event['id']);
    if ($conv) return $conv;
    $db->prepare('INSERT INTO dm_conversations (is_group, title, created_by, event_id) VALUES (1, ?, ?, ?)')
       ->execute([(string)$event['title'], (int)$event['created_by'], (int)$event['id']]);
    $conv = dm_event_chat($db, (int)$event['id']);
    dm_sync_event_chat($db, $conv);
    return $conv;
}

/**
 * Sync event-chat membership from the roster: the event creator + registered
 * users with an approved base-invite RSVP of yes + event_offlist_hosts(). Current members who can
 * manage the event (league managers, admins helping host) are kept even
 * without an RSVP; everyone else follows their RSVP — flip to no and you're
 * out, back to yes and you're in. New members start read-at-tail (no unread
 * backlog). Also refreshes the title from the event. If the event was
 * deleted, the chat is left alone and degrades to a normal group.
 *
 * Someone the host added by hand (manual_add) is an extra and is left alone,
 * until they are going: from then on they are here through the list like
 * everyone else, the flag is dropped, and the list decides. A host who took
 * a guest off the event otherwise kept them in the chat for good, because
 * they had once been added by hand. An extra who was never going leaves by
 * their own Leave chat or the host's Remove (messages_dl.php remove_member).
 */
function dm_sync_event_chat(PDO $db, array $conv): void {
    $event_id = (int)($conv['event_id'] ?? 0);
    if ($event_id <= 0) return;
    $eq = $db->prepare('SELECT id, title, created_by FROM events WHERE id = ?');
    $eq->execute([$event_id]);
    $event = $eq->fetch();
    $eq->closeCursor();
    if (!$event) return; // event deleted: freeze membership, act as normal group

    $conv_id = (int)$conv['id'];
    if ((string)$conv['title'] !== (string)$event['title']) {
        $db->prepare('UPDATE dm_conversations SET title = ? WHERE id = ?')
           ->execute([(string)$event['title'], $conv_id]);
    }

    // Desired: creator + approved yes-RSVP registered users (base rows).
    $desired = [(int)$event['created_by'] => true];
    $q = $db->prepare("SELECT u.id FROM event_invites i
                       JOIN users u ON u.id = i.user_id
                       WHERE i.event_id = ? AND i.occurrence_date IS NULL
                         AND LOWER(COALESCE(i.rsvp,'')) = 'yes'
                         AND COALESCE(i.approval_status,'approved') = 'approved'");
    $q->execute([$event_id]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $uidRow) {
        $desired[(int)$uidRow] = true;
    }
    // Whoever runs it without a place on the list (issue 190): co-hosts who
    // are not playing and the league's managers on Game notices.
    foreach (array_keys(event_offlist_hosts($db, $event_id)) as $uidRow) {
        $desired[(int)$uidRow] = true;
    }

    $tailQ = $db->prepare('SELECT COALESCE(MAX(id),0) FROM dm_messages WHERE conversation_id = ?');
    $tailQ->execute([$conv_id]);
    $tail = (int)$tailQ->fetchColumn();
    $tailQ->closeCursor();

    $currentIds = [];
    foreach (dm_participants($db, $conv_id) as $p) {
        $pid = (int)$p['user_id'];
        $currentIds[$pid] = true;
        if (isset($desired[$pid])) {
            // Going: here through the list now, whoever added them.
            if (!empty($p['manual_add'])) {
                $db->prepare('UPDATE dm_participants SET manual_add = 0 WHERE conversation_id = ? AND user_id = ?')
                   ->execute([$conv_id, $pid]);
            }
            continue;
        }
        if (!empty($p['manual_add'])) continue; // an extra added by hand: sync leaves them be
        // Not on the roster: managers stay, everyone else leaves with their RSVP.
        $rq = $db->prepare('SELECT role FROM users WHERE id = ?');
        $rq->execute([$pid]);
        $role = (string)$rq->fetchColumn();
        $rq->closeCursor();
        if (can_manage_event($db, $event_id, $pid, $role === 'admin', 'any')) continue;
        $db->prepare('DELETE FROM dm_participants WHERE conversation_id = ? AND user_id = ?')
           ->execute([$conv_id, $pid]);
    }
    // New members join read-at-tail AND with a cleared watermark, so they see
    // the conversation only from their join forward — not the prior backlog.
    $ins = $db->prepare('INSERT OR IGNORE INTO dm_participants (conversation_id, user_id, last_read_msg_id, cleared_before_id) VALUES (?, ?, ?, ?)');
    foreach (array_keys($desired) as $uidNew) {
        if (!isset($currentIds[$uidNew])) $ins->execute([$conv_id, $uidNew, $tail, $tail]);
    }
}

/**
 * Render a plain-text DM body as safe HTML with clickable links: escape
 * EVERYTHING first, then wrap http(s)/www URLs in anchors. Trailing
 * punctuation stays outside the link. Mirrors linkify() in message_thread.php
 * (the live-append path) — keep the two in sync.
 */
function dm_linkify(string $text): string {
    $esc = htmlspecialchars($text);
    return preg_replace_callback(
        '#(?:https?://|www\.)[^\s<]*[^\s<.,!?;:)\]\'"]#i',
        function ($m) {
            $url  = $m[0];
            $href = stripos($url, 'http') === 0 ? $url : 'https://' . $url;
            return '<a href="' . $href . '" target="_blank" rel="noopener noreferrer">' . $url . '</a>';
        },
        $esc
    );
}

/**
 * Emoji reactions (v1.54.0). The only emoji a reaction can be: the quick six
 * shown in the bar, then the "more" grid. Each maps to the name a screen
 * reader says. Anything not in this list is refused, so a reaction can never
 * carry free text.
 */
const DM_REACTIONS_QUICK = [
    '👍' => 'Thumbs up', '❤️' => 'Heart', '😂' => 'Laughing', '😮' => 'Surprised',
    '😢' => 'Sad', '🎉' => 'Party',
];
const DM_REACTIONS_MORE = [
    '👎' => 'Thumbs down', '🔥' => 'Fire', '💯' => 'Hundred', '👏' => 'Clapping',
    '🙌' => 'Raised hands', '🙏' => 'Thank you', '💪' => 'Flexed arm', '🤞' => 'Fingers crossed',
    '👀' => 'Eyes', '🤔' => 'Thinking', '😎' => 'Cool', '😅' => 'Phew',
    '🤣' => 'Rolling on the floor', '😍' => 'Heart eyes', '😬' => 'Grimace', '😡' => 'Angry',
    '🤯' => 'Mind blown', '🥳' => 'Celebrating', '😴' => 'Sleepy', '🤑' => 'Money face',
    '🃏' => 'Joker', '♠️' => 'Spades', '♥️' => 'Hearts', '♦️' => 'Diamonds',
    '♣️' => 'Clubs', '🎲' => 'Dice', '💰' => 'Money bag', '💸' => 'Money flying away',
    '🏆' => 'Trophy', '🐟' => 'Fish', '🦈' => 'Shark', '🍕' => 'Pizza',
    '🍺' => 'Beer', '🥃' => 'Whisky', '⏰' => 'Alarm clock', '✅' => 'Yes',
];
const DM_REACTIONS_PER_HOUR = 300;

function dm_reaction_allowed(string $emoji): bool {
    return isset(DM_REACTIONS_QUICK[$emoji]) || isset(DM_REACTIONS_MORE[$emoji]);
}

/**
 * The reactions on a conversation's messages newer than $after (the viewer's
 * cleared_before_id), grouped for the thread: message id => list of
 * ['e' => emoji, 'n' => count, 'who' => [names], 'mine' => bool], in the order
 * each emoji first appeared. The viewer is named "You" and listed first.
 * $only_mid limits it to one message.
 */
function dm_reactions_for(PDO $db, int $conv_id, int $after, int $viewer, int $only_mid = 0): array {
    $sql = 'SELECT r.message_id, r.emoji, r.user_id, u.username
              FROM dm_reactions r
              JOIN dm_messages m ON m.id = r.message_id
              JOIN users u ON u.id = r.user_id
             WHERE m.conversation_id = ? AND m.id > ?' . ($only_mid ? ' AND m.id = ?' : '') . '
             ORDER BY r.message_id, r.id';
    $q = $db->prepare($sql);
    $q->execute($only_mid ? [$conv_id, $after, $only_mid] : [$conv_id, $after]);
    $rows = $q->fetchAll();
    $names = $rows ? dm_conv_names($db, dm_conversation($db, $conv_id)) : [];
    $out = [];
    foreach ($rows as $r) {
        $mid = (int)$r['message_id'];
        $e   = (string)$r['emoji'];
        $me  = (int)$r['user_id'] === $viewer;
        if (!isset($out[$mid][$e])) $out[$mid][$e] = ['e' => $e, 'n' => 0, 'who' => [], 'mine' => false];
        $out[$mid][$e]['n']++;
        if ($me) { $out[$mid][$e]['mine'] = true; array_unshift($out[$mid][$e]['who'], 'You'); }
        else     { $out[$mid][$e]['who'][] = dm_shown_name((string)$r['username'], $names); }
    }
    foreach ($out as $mid => $byEmoji) $out[$mid] = array_values($byEmoji);
    return $out;
}

/**
 * Set, swap or take off $uid's reaction on a message (one per person per
 * message). The same emoji as the one already there, or '', takes it off.
 * Bumps the conversation's react_rev when anything changed. Tells nobody:
 * a reaction writes no bell row and queues no alert. Returns 'added',
 * 'changed', 'removed' or 'none'. The caller has checked the person is in the
 * conversation, the message is theirs to see, and the emoji is allowed.
 */
function dm_react(PDO $db, int $conv_id, int $uid, int $message_id, string $emoji): string {
    $db->exec('BEGIN IMMEDIATE');
    try {
        $cur = $db->prepare('SELECT emoji FROM dm_reactions WHERE message_id = ? AND user_id = ?');
        $cur->execute([$message_id, $uid]);
        $was = $cur->fetchColumn();
        $cur->closeCursor();
        $was = $was === false ? null : (string)$was;
        if ($emoji === '' || $emoji === $was) {
            if ($was === null) { $db->exec('ROLLBACK'); return 'none'; }
            $db->prepare('DELETE FROM dm_reactions WHERE message_id = ? AND user_id = ?')->execute([$message_id, $uid]);
            $what = 'removed';
        } else {
            $db->prepare('INSERT INTO dm_reactions (message_id, user_id, emoji) VALUES (?, ?, ?)
                          ON CONFLICT (message_id, user_id) DO UPDATE SET emoji = excluded.emoji, created_at = CURRENT_TIMESTAMP')
               ->execute([$message_id, $uid, $emoji]);
            $what = $was === null ? 'added' : 'changed';
        }
        $db->prepare('UPDATE dm_conversations SET react_rev = react_rev + 1 WHERE id = ?')->execute([$conv_id]);
        $db->commit();
        return $what;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** The bell/thread link for a conversation from a given recipient's seat. */
function dm_thread_link(array $conv, int $sender_id): string {
    return !empty($conv['is_group'])
        ? '/message_thread.php?conv=' . (int)$conv['id']
        : '/message_thread.php?user=' . $sender_id;
}

/**
 * In-app alert for a new DM, fanned out to every other participant. NO
 * email/SMS is sent here: that goes out from dm_alert_drain(), which the
 * caller starts in the background when this returns more than 0 (the number
 * of members who are not looking at the conversation right now).
 * Per recipient:
 *   - Presence: watching the thread in the last 20s -> nothing (live bubble
 *     with its own chime).
 *   - Bell collapse: while an unread 'dm' bell row for this conversation
 *     exists, bump it instead of stacking rows.
 */
/**
 * Where message pictures live, and their URL prefix. A file is named
 * u<uid>_<32 hex>.<ext> at upload time (messages_dl.php), so the owner is
 * readable from the name and the name cannot be guessed.
 */
const DM_UPLOAD_DIR = __DIR__ . '/uploads/dm/';
const DM_UPLOAD_URL = '/uploads/dm/';

/**
 * Unlink the picture files of the messages matched by $where (a dm_messages
 * WHERE clause with ? placeholders). Called before the rows go: the last
 * member leaving a group (the conversation cascades its messages) and an
 * account being deleted (its messages cascade). A conversation one person
 * clears keeps its files: the others still see them.
 */
function dm_unlink_attachments(PDO $db, string $where, array $params): int {
    $n = 0;
    try {
        $q = $db->prepare("SELECT attachment FROM dm_messages WHERE attachment IS NOT NULL AND attachment <> '' AND ($where)");
        $q->execute($params);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            foreach (attachment_list((string)$raw) as $f) {
                $path = DM_UPLOAD_DIR . basename($f);
                if (is_file($path) && @unlink($path)) $n++;
            }
        }
    } catch (Throwable $e) { /* files are best-effort; the rows still go */ }
    return $n;
}

function dm_notify(PDO $db, array $conv, array $sender, string $body): int {
    $conv_id   = (int)$conv['id'];
    $sender_id = (int)$sender['id'];
    $link      = dm_thread_link($conv, $sender_id);
    $isGroup   = !empty($conv['is_group']);
    $site_name = get_setting('site_name', 'GameNight');
    $away      = 0;

    foreach (dm_participants($db, $conv_id) as $p) {
        $rid = (int)$p['user_id'];
        if ($rid === $sender_id) continue;
        $seenAt = $p['last_seen_at'] ?? null;
        if ($seenAt && (time() - strtotime($seenAt . ' UTC')) < DM_WATCHING_SECONDS) continue; // watching live
        $away++;

        $q = $db->prepare("SELECT id FROM user_notifications
                           WHERE user_id = ? AND notify_type = 'dm' AND link = ? AND is_read = 0
                           ORDER BY id DESC LIMIT 1");
        $q->execute([$rid, $link]);
        $existing = $q->fetch();
        $q->closeCursor();
        if ($existing) {
            $db->prepare('UPDATE user_notifications SET created_at = CURRENT_TIMESTAMP WHERE id = ?')
               ->execute([(int)$existing['id']]);
            // Inbox row is deduped, but each message still pushes — the SW's
            // per-link tag collapses them into one visible notification.
            try {
                require_once __DIR__ . '/webpush.php';
                webpush_notify_user($db, $rid,
                    ($isGroup ? 'New message in ' . dm_conversation_title($db, $conv, $rid) : 'New message from ' . $sender['username']) . ' on ' . $site_name,
                    ($isGroup ? dm_shown_name((string)$sender['username'], dm_conv_names($db, $conv)) . ': ' : '') . (trim($body) !== '' ? mb_substr(trim($body), 0, 120) : '📷 Picture'), $link);
            } catch (Throwable $e) { /* best-effort */ }
            continue;
        }
        $subject = $isGroup
            ? 'New message in ' . dm_conversation_title($db, $conv, $rid) . ' on ' . $site_name
            : 'New message from ' . $sender['username'] . ' on ' . $site_name;
        // A picture with no words still needs a line in the inbox and the push.
        $snippet = ($isGroup ? dm_shown_name((string)$sender['username'], dm_conv_names($db, $conv)) . ': ' : '') . (trim($body) !== '' ? mb_substr(trim($body), 0, 120) : '📷 Picture');
        try {
            $db->prepare("INSERT INTO user_notifications (user_id, event_id, notify_type, subject, body, link)
                          VALUES (?, NULL, 'dm', ?, ?, ?)")
               ->execute([$rid, $subject, $snippet, $link]);
        } catch (Throwable $e) { /* inbox is best-effort */ }
        // Browser push rides the inbox write (see notify_user_direct).
        try {
            require_once __DIR__ . '/webpush.php';
            webpush_notify_user($db, $rid, $subject, $snippet, $link);
        } catch (Throwable $e) { /* best-effort */ }
    }
    return $away;
}

/**
 * How long after the thread page's last heartbeat (it polls every 4 seconds)
 * a member still counts as looking at the conversation.
 */
const DM_WATCHING_SECONDS = 20;

/**
 * Email or text a member about chat messages they have not read.
 *
 * Runs seconds after a message is sent (messages_dl.php starts the background
 * drain, cron_drain.php) and again on the 5-minute cron sweep, which is the
 * safety net for a drain that never started. It used to be the sweep alone,
 * and only for messages 10+ minutes old, so an alert took 10 to 15 minutes
 * to reach a phone.
 *
 * A member is alerted when all of these hold:
 *   - a message from someone else is unread, and it is newer than the message
 *     their last alert was about (the same messages never alert twice);
 *   - they do not have the conversation open right now. Someone watching it
 *     sees the message arrive and is left alone; if they then leave it
 *     unread, the sweep picks it up;
 *   - they have read what the last alert was about, or that alert is 30+
 *     minutes old. An alert nobody answered is not followed by another for
 *     half an hour, and a back-and-forth carried on by text is not held up.
 *
 * One link-only alert per member per conversation per run. The claim is one
 * UPDATE that succeeds only if last_alert_msg_id is still what this run read,
 * so two runs at once (a background drain and the sweep, or two background
 * drains) cannot both send, and it is made before sending so a failure can
 * never loop into repeats. Returns alerts sent.
 */
function dm_alert_drain(PDO $db): int {
    if (get_setting('notifications_enabled', '0') !== '1') return 0;
    $rows = $db->query(
        "SELECT p.conversation_id, p.user_id AS recip_id, p.last_alert_msg_id AS prev_alert,
                (SELECT COUNT(*) FROM dm_messages m WHERE m.conversation_id = p.conversation_id
                   AND m.sender_id <> p.user_id
                   AND m.id > MAX(p.last_read_msg_id, p.cleared_before_id)) AS unread_count,
                (SELECT MAX(m3.id) FROM dm_messages m3 WHERE m3.conversation_id = p.conversation_id
                   AND m3.sender_id <> p.user_id) AS newest_id,
                (SELECT m2.sender_id FROM dm_messages m2 WHERE m2.conversation_id = p.conversation_id
                   AND m2.sender_id <> p.user_id ORDER BY m2.id DESC LIMIT 1) AS last_sender_id
         FROM dm_participants p
         WHERE EXISTS (SELECT 1 FROM dm_messages m WHERE m.conversation_id = p.conversation_id
                         AND m.sender_id <> p.user_id
                         AND m.id > MAX(p.last_read_msg_id, p.cleared_before_id, p.last_alert_msg_id))
           AND (p.last_seen_at IS NULL OR p.last_seen_at < datetime('now', '-" . DM_WATCHING_SECONDS . " seconds'))
           AND (p.last_alert_at IS NULL
                OR p.last_alert_at < datetime('now', '-30 minutes')
                OR MAX(p.last_read_msg_id, p.cleared_before_id) >= p.last_alert_msg_id)"
    )->fetchAll();
    $claim = $db->prepare('UPDATE dm_participants SET last_alert_at = CURRENT_TIMESTAMP, last_alert_msg_id = ?
                           WHERE conversation_id = ? AND user_id = ? AND last_alert_msg_id = ?');
    $sent = 0;
    foreach ($rows as $r) {
        $claim->bindValue(1, (int)$r['newest_id'], PDO::PARAM_INT);
        $claim->bindValue(2, (int)$r['conversation_id'], PDO::PARAM_INT);
        $claim->bindValue(3, (int)$r['recip_id'], PDO::PARAM_INT);
        $claim->bindValue(4, (int)$r['prev_alert'], PDO::PARAM_INT);
        $claim->execute();
        if ($claim->rowCount() < 1) continue;   // another run took it
        $s = $db->prepare('SELECT id, username FROM users WHERE id = ?');
        $s->execute([(int)$r['last_sender_id']]);
        $senderRow = $s->fetch();
        // Finished here: the send below takes seconds, and the next member's
        // claim is saved after it. With this read still open that save was
        // refused whenever anything else had been saved meanwhile, and the
        // rest of the members waited for the next run.
        $s->closeCursor();
        if (!$senderRow) continue;
        $conv = dm_conversation($db, (int)$r['conversation_id']);
        if (!$conv) continue;
        _dm_send_outbound($db, $conv, $senderRow, (int)$r['recip_id'], (int)$r['unread_count']);
        $sent++;
    }
    return $sent;
}

/**
 * Outbound (email/SMS/WhatsApp) leg of an unseen-DM alert. Link-only in
 * SMS/WhatsApp by design — the SMS webhook parses replies as RSVPs, so never
 * invite a text reply and never include message content.
 */
function _dm_send_outbound(PDO $db, array $conv, array $sender, int $recipient_id, int $unread_count): void {
    if (get_setting('notifications_enabled', '0') !== '1') return;
    $stmt = $db->prepare('SELECT username, email, phone, preferred_contact, notify_prefs FROM users WHERE id = ?');
    $stmt->execute([$recipient_id]);
    $u = $stmt->fetch();
    $stmt->closeCursor();   // before the send, which takes seconds and then logs
    if (!$u || !user_notify_pref_enabled($u, 'dm')) return;
    $site_name = get_setting('site_name', 'GameNight');
    $threadUrl = get_site_url() . dm_thread_link($conv, (int)$sender['id']);
    $isGroup   = !empty($conv['is_group']);
    $where     = $isGroup ? ' in "' . dm_conversation_title($db, $conv, $recipient_id) . '"' : '';
    $subject   = 'New message' . ($isGroup ? $where : ' from ' . $sender['username']) . ' on ' . $site_name;
    $lead      = $unread_count > 1
               ? "You have $unread_count unread messages" . ($isGroup ? $where : " from {$sender['username']}") . " on $site_name"
               : ($isGroup ? dm_shown_name((string)$sender['username'], dm_conv_names($db, $conv)) . " posted$where" : "{$sender['username']} sent you a message") . " on $site_name";
    $smsBody   = $lead . ': ' . shorten_url($threadUrl);
    $htmlBody  = '<p>' . htmlspecialchars($lead) . '.</p>'
               . '<p><a href="' . htmlspecialchars($threadUrl) . '" style="display:inline-block;padding:.5rem 1.2rem;border-radius:6px;text-decoration:none;font-weight:600;color:#fff;background:#2563eb">Read &amp; reply</a></p>';
    notif_log_context(null, $u['username']);
    send_notification($u['username'], $u['email'] ?? '', $u['phone'] ?? '',
                      $u['preferred_contact'] ?? 'email', $subject, $smsBody, $htmlBody);
    notif_log_context(null, null);
    $err = get_last_notification_error();
    if ($err !== null) {
        error_log("[GameNight] DM notification failure to user=$recipient_id: $err");
    }
}
