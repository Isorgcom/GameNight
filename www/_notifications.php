<?php
/**
 * Unified notification queue helpers. All event-related outbound messages
 * flow through pending_notifications with a notify_type tag and JSON payload.
 *
 * Types:
 *   invite                 — classic invite link (payload: {} — uses event title/date from row)
 *   reminder               — pre-event reminder  (payload: {offset_minutes: int})
 *   cancel_event           — whole event cancelled
 *   cancel_occurrence      — single occurrence cancelled
 *   event_updated          — event details changed
 *   rsvp_to_creator        — creator gets notified of an RSVP (payload: {rsvp, responder_username, responder_display})
 *   event_comment          — someone commented on the event page (payload: {comment_id, commenter})
 *   waitlist_promoted      — waitlisted invitee moved up
 *   rsvp_deadline_demoted  — non-responder demoted after deadline
 *   poker_approved         — pending poker player approved (payload: {table: int?, seat: int?})
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/sms.php';

/**
 * Returns true if the drain is currently paused due to a provider rate-limit hit.
 * Pause state is stored as an ISO-8601 UTC timestamp in site_settings.notification_drain_paused_until.
 */
function is_drain_paused(): bool {
    $until = get_setting('notification_drain_paused_until', '');
    if ($until === '') return false;
    $pauseUntil = strtotime($until);
    if ($pauseUntil === false) return false;
    if ($pauseUntil <= time()) {
        // Clear the stale pause so we don't keep parsing it every tick
        set_setting('notification_drain_paused_until', '');
        return false;
    }
    return true;
}

/**
 * Heuristic: does this exception message look like a provider rate-limit response?
 * Covers HTTP 429, common phrasings, and the "sms_log" entries our providers produce.
 */
function looks_like_rate_limit(string $msg): bool {
    $m = strtolower($msg);
    return (strpos($m, 'http 429') !== false
         || strpos($m, '429')        !== false
         || strpos($m, 'rate limit') !== false
         || strpos($m, 'too many')   !== false
         || strpos($m, 'throttl')    !== false);
}

/**
 * Record a rate-limit hit and pause drains for DRAIN_PAUSE_ON_429_MINUTES.
 */
function pause_drain_on_rate_limit(): void {
    $mins = defined('DRAIN_PAUSE_ON_429_MINUTES') ? DRAIN_PAUSE_ON_429_MINUTES : 15;
    $until = gmdate('Y-m-d H:i:s', time() + $mins * 60);
    set_setting('notification_drain_paused_until', $until);
    error_log("[GameNight] Provider rate limit detected; pausing drain until $until UTC");
}

/**
 * Queue a single event-related notification. Fires off a background drain so
 * the row typically sends within a few seconds without blocking the HTTP response.
 *
 * @param string|null $occurrence_date  YYYY-MM-DD for per-occurrence types
 * @param array|null  $payload          Type-specific data (stored as JSON)
 * @param string|null $scheduled_for    UTC "YYYY-MM-DD HH:MM:SS"; NULL = send ASAP
 * @param int|null    $user_id          The account the row is addressed to. A caller
 *                                      that holds an account id passes it; one queuing
 *                                      for an invite row leaves it null and the row's
 *                                      own host-made link is copied, inside this one
 *                                      event. The dispatcher never resolves the
 *                                      username to an account (a stranger who registers
 *                                      a typed-in name must not receive that person's
 *                                      reminders and RSVP links); NULL means no account,
 *                                      reached through the invite row's contact details.
 */
/**
 * Notices to the people running an event. Nobody running one is held for a
 * later wave, so these are never held back (see event_guest_is_held()).
 */
const HOST_NOTICE_TYPES = ['rsvp_to_creator', 'wave_notice', 'sms_optout', 'sms_reply'];

/**
 * What nothing automatic may send a guest before their invitation (issue
 * 191): reminders, nudges and change notices.
 */
const AWAIT_FIRST_TYPES = ['reminder', 'rsvp_nudge', 'event_updated'];

/**
 * Is this guest waiting for invitations that are on a timer? True while the
 * event's first invitations have a time still to come and this guest has not
 * been sent one. Such a guest is on the list as usual, but is sent none of
 * AWAIT_FIRST_TYPES until the invitations go out.
 */
function event_guest_awaits_first(PDO $db, int $event_id, string $username): bool {
    if ($event_id <= 0 || $username === '') return false;
    $t = $db->prepare('SELECT 1 FROM event_invite_waves WHERE event_id = ? AND wave = 1
                       AND send_at IS NOT NULL AND sent_at IS NULL AND skipped_at IS NULL');
    $t->execute([$event_id]);
    if (!db_val($t)) return false;
    $q = $db->prepare("SELECT 1 FROM event_notifications_sent WHERE event_id = ? AND notification_type = 'invite'
                       AND occurrence_date = '' AND user_identifier = LOWER(?) LIMIT 1");
    $q->execute([$event_id, $username]);
    return !db_val($q);
}

/**
 * Is this person on the event's list only as a guest held for a later wave of
 * invitations? Such a guest is told nothing about the event: not queued for,
 * not sent to. Matched by account when there is one, else by the name on the
 * list.
 */
function event_guest_is_held(PDO $db, int $event_id, ?int $user_id, string $username): bool {
    if ($event_id <= 0) return false;
    $q = $db->prepare("SELECT 1 FROM event_invites
                       WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'held'
                         AND ((user_id IS NOT NULL AND user_id = ?) OR LOWER(username) = LOWER(?)) LIMIT 1");
    $q->execute([$event_id, (int)($user_id ?? 0), $username]);
    return (bool)db_val($q);
}

function queue_event_notification(
    PDO $db,
    int $event_id,
    string $username,
    string $notify_type,
    ?string $occurrence_date = null,
    ?array $payload = null,
    ?string $scheduled_for = null,
    ?int $user_id = null
): void {
    if ($username === '' || $event_id <= 0) return;

    if ($user_id === null) {
        $lk = $db->prepare('SELECT user_id FROM event_invites WHERE event_id = ? AND LOWER(username) = LOWER(?)
                            ORDER BY (occurrence_date IS NULL) DESC, id LIMIT 1');
        $lk->execute([$event_id, $username]);
        $linked = $lk->fetchColumn();
        $lk->closeCursor();
        $user_id = ($linked !== false && $linked !== null) ? (int)$linked : null;
    }

    // Nothing is queued for a guest held for a later wave. The sender checks
    // again (for a row queued before the guest was held), but it cannot be
    // left to the sender alone: a removal or a deleted event takes the
    // guest's row away before the queue drains, and the notice would go out.
    if (!in_array($notify_type, HOST_NOTICE_TYPES, true) && event_guest_is_held($db, $event_id, $user_id, $username)) return;
    // Nor a reminder or change notice for a guest whose invitation is still on its timer.
    if (in_array($notify_type, AWAIT_FIRST_TYPES, true) && event_guest_awaits_first($db, $event_id, $username)) return;

    // Per-recipient daily cap (circuit breaker against accidental storms).
    // Reminders are exempt because they're pre-scheduled with their own dedup.
    // rsvp_to_creator is exempt too: its volume is naturally bounded by the
    // invitee count, and capping it would silently drop legitimate RSVP replies
    // to an owner/manager mid-event.
    if (!in_array($notify_type, ['reminder', 'rsvp_to_creator', 'wave_notice', 'event_message', 'event_poll'], true)) {
        $cap = defined('MAX_NOTIFICATIONS_PER_DAY') ? MAX_NOTIFICATIONS_PER_DAY : 20;
        $c = $db->prepare(
            "SELECT COUNT(*) FROM pending_notifications
             WHERE " . ($user_id !== null ? "user_id = ?" : "user_id IS NULL AND LOWER(username) = LOWER(?)") . "
               AND notify_type NOT IN ('reminder', 'rsvp_to_creator', 'wave_notice', 'event_message', 'event_poll')
               AND created_at >= datetime('now', '-1 day')"
        );
        $c->execute([$user_id !== null ? $user_id : $username]);
        // db_val() finishes the count before the row below is saved: left
        // open, it made that save fail at once when another request was
        // saving, and a notification was never queued.
        if ((int)db_val($c) >= $cap) {
            error_log("[GameNight] Per-recipient daily cap reached for $username (type=$notify_type); skipping enqueue");
            return;
        }
    }

    $db->prepare(
        "INSERT INTO pending_notifications
            (event_id, username, user_id, notify_type, occurrence_date, payload, scheduled_for)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    )->execute([
        $event_id,
        $username,
        $user_id,
        $notify_type,
        $occurrence_date,
        $payload !== null ? json_encode($payload) : null,
        $scheduled_for,
    ]);
    _schedule_drain_at_shutdown();
}

/**
 * The people a notice about an event's guests goes to: the creator, every
 * manager row and event_offlist_hosts(), deduped by account id. A manager row with no account is kept
 * by name and reached through its own contact details. Each queue row is
 * addressed to the id, never the name. Keyed 'u<id>' or 'n<lowercase name>'.
 */
function event_host_recipients(PDO $db, int $event_id): array {
    $recips = [];
    $c = $db->prepare('SELECT u.id, u.username FROM events e JOIN users u ON u.id = e.created_by WHERE e.id = ?');
    $c->execute([$event_id]);
    if ($cu = db_one($c)) $recips['u' . (int)$cu['id']] = ['id' => (int)$cu['id'], 'username' => (string)$cu['username']];

    $m = $db->prepare("SELECT DISTINCT user_id, username FROM event_invites WHERE event_id = ? AND event_role = 'manager' AND " . event_rights_sql('host_rights'));
    $m->execute([$event_id]);
    foreach ($m->fetchAll() as $mu) {
        if ($mu['username'] === null || $mu['username'] === '') continue;
        $mid = $mu['user_id'] !== null ? (int)$mu['user_id'] : null;
        $recips[$mid !== null ? 'u' . $mid : 'n' . strtolower((string)$mu['username'])] = ['id' => $mid, 'username' => (string)$mu['username']];
    }
    // And whoever runs it without a place on the list (issue 190): its
    // co-hosts who are not playing and the league's managers on Game notices.
    foreach (event_offlist_hosts($db, $event_id) as $oid => $oname) {
        $recips['u' . $oid] = ['id' => $oid, 'username' => $oname];
    }
    return $recips;
}

/**
 * Tell the people who run an event what a wave's timer did. $payload:
 * ['kind' => 'sent', 'wave', 'count', 'open' (seats still open, null for no
 * limit)] or ['kind' => 'skipped', 'wave', 'count', 'reason' ('full' |
 * 'first_not_sent' | 'started')]. Not used when a host sends a wave by hand:
 * they are looking at the result.
 */
function queue_wave_notice(PDO $db, int $event_id, array $payload): void {
    if ($event_id <= 0) return;
    foreach (event_host_recipients($db, $event_id) as $u) {
        queue_event_notification($db, $event_id, $u['username'], 'wave_notice', null, $payload, null, $u['id']);
    }
}

/**
 * Queue an "<responder> replied YES/NO/MAYBE" notification to everyone who
 * manages the event: the event owner (events.created_by) AND every per-event
 * manager (event_invites.event_role = 'manager'). The responder is never
 * notified about their own reply. Callers should only invoke this when the
 * RSVP actually changed. Shared by all RSVP write paths (rsvp.php, calendar.php,
 * sms_webhook.php, wa_webhook.php) so the recipient logic stays in one place.
 *
 * $via says how the answer came about when that changes the wording: 'share'
 * (joined from the invite link), 'waitlist' (a Yes after the event filled;
 * $extra['place'] is their number in line) or 'seat' (a waiting guest who got
 * a seat that opened). $extra is merged into the payload.
 */
/**
 * The name an event's league shows for $username (an account's screen name,
 * or a typed-in guest's name matched to a pending contact), by the league's
 * known_as_first. Display only: a name confers nothing.
 */
function rsvp_responder_league_name(PDO $db, int $event_id, string $username): string {
    return event_guest_name_text($username, event_league_names($db, $event_id));
}

function queue_rsvp_reply_notifications(
    PDO $db,
    int $event_id,
    ?string $occurrence_date,
    string $responder_username,
    string $responder_display,
    string $rsvp,
    ?string $via = null,
    array $extra = []
): void {
    if ($event_id <= 0 || $rsvp === '') return;

    $recips = event_host_recipients($db, $event_id);

    // On a league game the host is told the name the league shows (v1.59.2):
    // the known-as name when the league leads with it, "Known (screen)" in
    // mode 1, and always when it only differs from the screen name in capitals.
    if ($responder_display === $responder_username) {
        $responder_display = rsvp_responder_league_name($db, $event_id, $responder_username);
    }

    // Never notify the responder about their own reply.
    foreach ($recips as $k => $r) {
        if (strtolower($r['username']) === strtolower($responder_username)) unset($recips[$k]);
    }

    foreach ($recips as $u) {
        queue_event_notification($db, $event_id, $u['username'], 'rsvp_to_creator', $occurrence_date, [
            'rsvp'               => $rsvp,
            'responder_username' => $responder_username,
            'responder_display'  => $responder_display,
        ] + ($via !== null ? ['via' => $via] : []) + array_filter($extra, fn($v) => $v !== null), null, $u['id']);
    }
}

/**
 * Queue a "<commenter> commented on <event>" notification to the event circle:
 * the owner (events.created_by), every per-event manager, and approved invitees
 * who RSVP'd yes or maybe. Only registered users are notified — commenting is an
 * in-app feature, so custom invitees without accounts have no page to read it on.
 * The commenter is never notified about their own comment. Callers gate on the
 * site-wide notifications_enabled setting.
 */
function queue_event_comment_notifications(
    PDO $db,
    int $event_id,
    string $commenter_username,
    int $comment_id
): void {
    if ($event_id <= 0 || $comment_id <= 0) return;

    // Recipients keyed by account id (dedupes owner-also-manager); each queue
    // row is addressed to that id.
    $recips = [];
    $c = $db->prepare('SELECT u.id, u.username FROM events e JOIN users u ON u.id = e.created_by WHERE e.id = ?');
    $c->execute([$event_id]);
    if ($cu = db_one($c)) $recips[(int)$cu['id']] = (string)$cu['username'];

    $m = $db->prepare(
        "SELECT DISTINCT u.id, u.username FROM event_invites ei
         JOIN users u ON u.id = ei.user_id
         WHERE ei.event_id = ?
           AND ((ei.event_role = 'manager' AND " . event_rights_sql('ei.host_rights') . ")
                OR (ei.approval_status = 'approved' AND ei.rsvp IN ('yes','maybe')))"
    );
    $m->execute([$event_id]);
    foreach ($m->fetchAll() as $mu) {
        if ($mu['username'] !== null && $mu['username'] !== '') $recips[(int)$mu['id']] = (string)$mu['username'];
    }
    foreach (event_offlist_hosts($db, $event_id) as $oid => $oname) $recips[$oid] = $oname;

    foreach ($recips as $uid => $uname) {
        if (strtolower($uname) === strtolower($commenter_username)) unset($recips[$uid]);
    }

    foreach ($recips as $uid => $uname) {
        queue_event_notification($db, $event_id, $uname, 'event_comment', null, [
            'comment_id' => $comment_id,
            'commenter'  => $commenter_username,
        ], null, (int)$uid);
    }
}

/**
 * Idempotently register a single drain to fire after the response is sent.
 * Without this, a fan-out (e.g. 13 cancellation invitees on event delete)
 * would shell_exec() one cron_drain.php per row, spawning that many
 * concurrent PHP+SMTP processes and noticeably slowing the server.
 */
function _schedule_drain_at_shutdown(): void {
    static $registered = false;
    if ($registered) return;
    $registered = true;
    register_shutdown_function('drain_queue_async');
}

/**
 * Queue reminders for one event (or one occurrence of a recurring event).
 * Reads reminder_offsets from the event (or site default) and inserts one row
 * per approved invitee per offset, each with scheduled_for = start - offset.
 * Skips offsets whose scheduled_for is already in the past.
 * Dedup against event_notifications_sent so re-queuing is safe.
 */
function queue_reminders_for_event(PDO $db, int $event_id, ?string $occurrence_date = null): int {
    $ev = $db->prepare('SELECT id, start_date, start_time, reminders_enabled, reminder_offsets, cancelled_at FROM events WHERE id = ?');
    $ev->execute([$event_id]);
    $event = $ev->fetch();
    $ev->closeCursor();
    if (!$event) return 0;
    if (!empty($event['cancelled_at'])) return 0;
    if ((int)$event['reminders_enabled'] !== 1) return 0;

    // The event's own list when it has one; an explicit empty list means the
    // host removed every reminder, so none. NULL (an API call that left the
    // field out, or an event saved before per-event lists) falls back to the
    // site default, which may itself be empty.
    $offsets = null;
    if ($event['reminder_offsets'] !== null && $event['reminder_offsets'] !== '') {
        $decoded = json_decode($event['reminder_offsets'], true);
        if (is_array($decoded)) $offsets = array_map('intval', $decoded);
    }
    if ($offsets === null) {
        $decoded = json_decode(get_setting('default_reminder_offsets', '[2880,720]'), true);
        $offsets = is_array($decoded) ? array_map('intval', $decoded) : [];
    }
    $offsets = array_values(array_filter($offsets, fn($m) => $m > 0));
    if (!$offsets) return 0;

    $tz = new DateTimeZone(get_setting('timezone', 'UTC'));
    $date = $occurrence_date ?: $event['start_date'];
    $time = $event['start_time'] ?: '00:00:00';
    $start = new DateTime($date . ' ' . $time, $tz);
    $start->setTimezone(new DateTimeZone('UTC'));
    $now = new DateTime('now', new DateTimeZone('UTC'));

    // Every approved guest on the list, with or without an account. A guest
    // the host typed in (no account) is addressed by the invite row's name and
    // reached through the email / phone stored on that row, exactly as their
    // invitation was; before 1.13.1 they got the invitation and no reminders.
    $inv = $db->prepare(
        "SELECT ei.user_id AS id, COALESCE(u.username, ei.username) AS username
         FROM event_invites ei
         LEFT JOIN users u ON u.id = ei.user_id
         WHERE ei.event_id = ? AND ei.approval_status = 'approved' AND ei.occurrence_date IS NULL"
    );
    $inv->execute([$event_id]);
    $invitees = [];
    foreach ($inv->fetchAll() as $r) {
        $key = $r['id'] !== null ? 'u' . (int)$r['id'] : 'n' . strtolower((string)$r['username']);
        if ((string)$r['username'] !== '' && !isset($invitees[$key])) $invitees[$key] = $r;
    }
    if (!$invitees) return 0;

    $queued = 0;
    foreach ($offsets as $offset_minutes) {
        $when = (clone $start)->modify("-{$offset_minutes} minutes");
        if ($when <= $now) continue; // past-due, skip

        $scheduled = $when->format('Y-m-d H:i:s');
        $type_tag = 'reminder_' . $offset_minutes;
        foreach ($invitees as $iv) {
            $uname = (string)$iv['username'];
            $uid   = $iv['id'] !== null ? (int)$iv['id'] : null;
            // Dedup: if an event_notifications_sent row already exists for this (event, occ, user, type), skip.
            $seen = $db->prepare(
                "SELECT 1 FROM event_notifications_sent
                 WHERE event_id=? AND occurrence_date=? AND user_identifier=? AND notification_type=?"
            );
            $seen->execute([$event_id, $occurrence_date ?: $event['start_date'], strtolower($uname), $type_tag]);
            if (db_val($seen)) continue;

            // Also skip if already queued (row exists with same event/occ/user/offset + not yet sent or attempts < 3)
            $dup = $db->prepare(
                "SELECT 1 FROM pending_notifications
                 WHERE event_id=? AND " . ($uid !== null ? "user_id = ?" : "user_id IS NULL AND LOWER(username) = LOWER(?)") . "
                   AND notify_type='reminder'
                   AND (occurrence_date IS ? OR occurrence_date = ?)
                   AND payload = ?"
            );
            $payload_json = json_encode(['offset_minutes' => $offset_minutes]);
            $dup->execute([$event_id, $uid !== null ? $uid : $uname, $occurrence_date, $occurrence_date, $payload_json]);
            if (db_val($dup)) continue;

            queue_event_notification(
                $db, $event_id, $uname, 'reminder',
                $occurrence_date,
                ['offset_minutes' => $offset_minutes],
                $scheduled,
                $uid
            );
            $queued++;
        }
    }
    return $queued;
}

/**
 * Is this queue row's recipient still an approved guest of the event? A queued
 * row names an account (user_id) or, for a guest without one, the invite row's
 * name. Used by the dispatcher so a reminder never reaches someone who was
 * removed or denied after it was queued.
 */
function queue_recipient_is_guest(PDO $db, int $event_id, ?int $user_id, string $username, bool $approvedOnly = true): bool {
    $sql = "SELECT 1 FROM event_invites WHERE event_id = ? AND occurrence_date IS NULL AND "
         . ($user_id !== null ? "user_id = ?" : "user_id IS NULL AND LOWER(username) = LOWER(?)")
         . ($approvedOnly ? " AND approval_status = 'approved'" : '') . " LIMIT 1";
    $st = $db->prepare($sql);
    $st->execute([$event_id, $user_id !== null ? $user_id : $username]);
    return (bool)$st->fetchColumn();
}

/**
 * Has this queue row's recipient answered No? A reminder is for people who are
 * coming or might be; it is checked when the row is sent, so an answer changed
 * back to Yes or Maybe before then still gets the reminder. A recurring
 * event's per-date answer (an occurrence row) outranks the base row.
 */
function queue_recipient_declined(PDO $db, int $event_id, ?int $user_id, string $username, ?string $occurrence_date = null): bool {
    $ident = $user_id !== null ? "user_id = ?" : "user_id IS NULL AND LOWER(username) = LOWER(?)";
    $who   = $user_id !== null ? $user_id : $username;
    if ($occurrence_date !== null && $occurrence_date !== '') {
        $st = $db->prepare("SELECT rsvp FROM event_invites WHERE event_id = ? AND occurrence_date = ? AND $ident LIMIT 1");
        $st->execute([$event_id, $occurrence_date, $who]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if ($r) return ($r['rsvp'] ?? '') === 'no';
    }
    $st = $db->prepare("SELECT rsvp FROM event_invites WHERE event_id = ? AND occurrence_date IS NULL AND $ident LIMIT 1");
    $st->execute([$event_id, $who]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $r ? (($r['rsvp'] ?? '') === 'no') : false;
}

/**
 * Drop the unsent queue rows of people no longer on an event's list: reminders
 * for anyone who is not an approved guest, invitations and RSVP nudges for
 * anyone not on the list at all or held for a later wave. Called after every path that removes or
 * denies a guest, so the host's queue (and the delivery view) only holds
 * messages to people who are still invited. Returns the rows removed.
 */
function purge_queue_for_dropped_guests(PDO $db, int $event_id): int {
    $match = "ei.event_id = pn.event_id AND ei.occurrence_date IS NULL AND (
                (pn.user_id IS NOT NULL AND ei.user_id = pn.user_id)
             OR (pn.user_id IS NULL AND ei.user_id IS NULL AND LOWER(ei.username) = LOWER(pn.username)))";
    $st = $db->prepare(
        "DELETE FROM pending_notifications
         WHERE id IN (
            SELECT pn.id FROM pending_notifications pn
            WHERE pn.event_id = ? AND pn.attempted_at IS NULL AND (
                (pn.notify_type = 'reminder'
                 AND NOT EXISTS (SELECT 1 FROM event_invites ei WHERE $match AND ei.approval_status = 'approved'))
             OR (pn.notify_type IN ('invite', 'rsvp_nudge')
                 AND NOT EXISTS (SELECT 1 FROM event_invites ei WHERE $match AND ei.approval_status <> 'held'))))"
    );
    $st->execute([$event_id]);
    return $st->rowCount();
}

/**
 * Remove queued reminders for an event (unsent rows only). Called when
 * reminders_enabled flips off or reminder_offsets change.
 */
function clear_pending_reminders(PDO $db, int $event_id, ?string $occurrence_date = null): void {
    if ($occurrence_date === null) {
        $db->prepare("DELETE FROM pending_notifications
                      WHERE event_id = ? AND notify_type = 'reminder' AND attempts = 0")
           ->execute([$event_id]);
    } else {
        $db->prepare("DELETE FROM pending_notifications
                      WHERE event_id = ? AND occurrence_date = ? AND notify_type = 'reminder' AND attempts = 0")
           ->execute([$event_id, $occurrence_date]);
    }
}

/**
 * Cancel an entire event: queue cancellation notices to all base invitees, then
 * delete the event and its dependent rows. Shared by the in-app delete action
 * (calendar_dl.php) and the SMS CANCEL command (sms_admin.php) so the
 * notify-then-delete sequence lives in one place. The title/date are carried in
 * each notification payload because the event row is gone before the drain runs.
 * With $notify false (a silent delete) nobody is told, and unsent notices for
 * the event are dropped too.
 * Returns ['title' => ..., 'notified' => N], or null if the event doesn't exist.
 */
function cancel_event_with_notifications(PDO $db, int $event_id, int $actor_id, bool $notify = true): ?array {
    $row = $db->prepare('SELECT title, start_date, cancelled_at FROM events WHERE id=?');
    $row->execute([$event_id]);
    $evt = $row->fetch();
    $row->closeCursor();
    if (!$evt) return null;
    $t = $evt['title'] ?? (string)$event_id;

    // Guests hear about it only when the event is still ahead and was not
    // already cancelled (cancel_event_keep() sent their notice then). Deleting
    // last month's game or a cancelled one tells nobody anything.
    $notified = 0;
    $tz = new DateTimeZone(get_setting('timezone', 'UTC'));
    $today = (new DateTime('now', $tz))->format('Y-m-d');
    if ($notify && empty($evt['cancelled_at']) && (string)$evt['start_date'] >= $today) {
        // (Not a guest held for a later wave: they were never told there was one.)
        $invStmt = $db->prepare("SELECT username, user_id FROM event_invites WHERE event_id=? AND occurrence_date IS NULL AND COALESCE(approval_status, 'approved') <> 'held'");
        $invStmt->execute([$event_id]);
        foreach ($invStmt->fetchAll() as $inv) {
            queue_event_notification($db, $event_id, $inv['username'], 'cancel_event', null, [
                'title'      => $t,
                'start_date' => $evt['start_date'],
            ], null, $inv['user_id'] !== null ? (int)$inv['user_id'] : null);
            $notified++;
        }
    }

    // A table set up on FinalTable is called off before its record cascades away.
    require_once __DIR__ . '/_finaltable.php';
    finaltable_cancel_if_live($db, $event_id);

    // Comments and their pictures go with the event.
    comment_unlink_attachments($db, "type='event' AND content_id = ?", [$event_id]);
    $db->prepare("DELETE FROM comments WHERE type='event' AND content_id=?")->execute([$event_id]);
    $db->prepare('DELETE FROM event_exceptions WHERE event_id=?')->execute([$event_id]);
    $db->prepare('DELETE FROM event_invites WHERE event_id=?')->execute([$event_id]);
    // event_messages has a FOREIGN KEY to events(id) without ON DELETE CASCADE,
    // so it must be cleared before the event row or the DELETE fails. Their
    // attached PDFs go with them.
    event_message_unlink_attachments($db, 'event_id = ?', [$event_id]);
    $db->prepare('DELETE FROM event_messages WHERE event_id=?')->execute([$event_id]);
    // A silent delete also drops anything still waiting to go out (invitations,
    // reminders, nudges), so nobody hears about the event at all from here on.
    $db->prepare($notify ? 'DELETE FROM pending_notifications WHERE event_id=? AND attempted_at IS NOT NULL'
                         : 'DELETE FROM pending_notifications WHERE event_id=?')->execute([$event_id]);
    $db->prepare('DELETE FROM event_notifications_sent WHERE event_id=?')->execute([$event_id]);
    // The invite design's cover picture goes with the event.
    require_once __DIR__ . '/_invite_design.php';
    invite_design_forget($db, $event_id);
    $db->prepare('DELETE FROM events WHERE id=?')->execute([$event_id]);
    db_log_activity($actor_id, $notify ? "deleted event: $t" : "deleted event silently: $t");
    return ['title' => $t, 'notified' => $notified];
}

/**
 * Cancel an event and KEEP it: every guest on the list is told it is off, the
 * unsent invitations / reminders / nudges / poll and update notices for it are
 * dropped, an online table is called off, and events.cancelled_at is set. The
 * row, its guest list, settings, comments and poker setup stay, so the host
 * can open it and Duplicate it into a new event later; everything that would
 * act on it (RSVPs, walk-ins, edits, the game console, reminders) refuses a
 * cancelled event. Shared by the event page, the calendar and the SMS CANCEL
 * command. Returns ['title', 'notified', 'already'] or null if no such event.
 */
function cancel_event_keep(PDO $db, int $event_id, int $actor_id): ?array {
    $row = $db->prepare('SELECT title, start_date, cancelled_at FROM events WHERE id=?');
    $row->execute([$event_id]);
    $evt = $row->fetch();
    $row->closeCursor();
    if (!$evt) return null;
    $t = $evt['title'] ?? (string)$event_id;
    if (!empty($evt['cancelled_at'])) return ['title' => $t, 'notified' => 0, 'already' => true];

    // Nothing that was waiting to go out about this event should go now.
    $db->prepare("DELETE FROM pending_notifications
                  WHERE event_id = ? AND attempted_at IS NULL
                    AND notify_type IN ('invite', 'reminder', 'rsvp_nudge', 'event_updated', 'poker_approved',
                                        'waitlist_promoted', 'online_table', 'event_poll', 'rsvp_deadline_demoted')")
       ->execute([$event_id]);

    $db->prepare("UPDATE events SET cancelled_at = CURRENT_TIMESTAMP, cancelled_by = ?, reminders_queued = 0 WHERE id = ?")
       ->execute([$actor_id ?: null, $event_id]);

    // Everyone on the list hears, whatever they answered: a "no" is told too,
    // so nobody is left wondering, as the old delete did. A guest held for a
    // later wave is not on it yet: they were never told there was an event.
    $notified = 0;
    $invStmt = $db->prepare("SELECT username, user_id FROM event_invites WHERE event_id=? AND occurrence_date IS NULL AND COALESCE(approval_status, 'approved') <> 'held'");
    $invStmt->execute([$event_id]);
    foreach ($invStmt->fetchAll() as $inv) {
        queue_event_notification($db, $event_id, $inv['username'], 'cancel_event', null, [
            'title'      => $t,
            'start_date' => $evt['start_date'],
        ], null, $inv['user_id'] !== null ? (int)$inv['user_id'] : null);
        $notified++;
    }

    require_once __DIR__ . '/_finaltable.php';
    finaltable_cancel_if_live($db, $event_id);

    db_log_activity($actor_id, "cancelled event: $t (id $event_id, kept)");
    return ['title' => $t, 'notified' => $notified, 'already' => false];
}

/**
 * Approve a single pending/waitlisted invitee on an event: flip approval_status,
 * sync into the poker roster + auto-assign a seat if the event has a poker
 * session, and queue the 'poker_approved' ("you're approved") notification.
 * Shared by the in-app approve_invite action (calendar.php) and the SMS APPROVE
 * command. Caller is responsible for the permission check. Returns
 * ['seat_info' => ' Table X, Seat Y.'] (empty string when not a poker event).
 */
function approve_event_invitee(PDO $db, int $event_id, string $target, int $actor_id): array {
    // A guest held for a later wave is not waiting for approval: they are
    // invited by sending their wave (or moved up in the editor). Nothing is
    // changed and nobody is told; 'held' lets the caller say why.
    $hq = $db->prepare("SELECT 1 FROM event_invites WHERE event_id = ? AND LOWER(username) = LOWER(?) AND occurrence_date IS NULL AND approval_status = 'held'");
    $hq->execute([$event_id, $target]);
    if (db_val($hq)) return ['seat_info' => '', 'held' => true];
    $db->prepare("UPDATE event_invites SET approval_status='approved' WHERE event_id=? AND LOWER(username)=LOWER(?)")
       ->execute([$event_id, $target]);
    db_log_activity($actor_id, "approve_invite for $target on event id: $event_id");
    league_enrol_if_approved($db, $event_id, $target);

    $seatInfo = '';
    $ppRow = null;
    $psess = $db->prepare('SELECT id FROM poker_sessions WHERE event_id = ?');
    $psess->execute([$event_id]);
    $psRow = $psess->fetch();
    $psess->closeCursor();   // finished before the sync writes (see db_append() in db.php)
    if ($psRow) {
        require_once __DIR__ . '/_poker_helpers.php';
        sync_invitees($db, $psRow['id'], $event_id);
        $ppStmt = $db->prepare('SELECT id, table_number, seat_number FROM poker_players WHERE session_id = ? AND LOWER(display_name) = LOWER(?) AND removed = 0');
        $ppStmt->execute([$psRow['id'], $target]);
        $ppRow = $ppStmt->fetch();
        $ppStmt->closeCursor();
        if ($ppRow) {
            auto_assign_table($db, $psRow['id'], $ppRow['id']);
            $ppStmt->execute([$psRow['id'], $target]);
            $ppRow = $ppStmt->fetch();
            $ppStmt->closeCursor();
            if ($ppRow && $ppRow['table_number'] && $ppRow['seat_number']) {
                $seatInfo = " Table {$ppRow['table_number']}, Seat {$ppRow['seat_number']}.";
            }
        }
    }

    $payload = [];
    if (!empty($ppRow) && $ppRow['table_number'] && $ppRow['seat_number']) {
        $payload['table'] = (int)$ppRow['table_number'];
        $payload['seat']  = (int)$ppRow['seat_number'];
    }
    queue_event_notification($db, $event_id, $target, 'poker_approved', null, $payload ?: null);
    return ['seat_info' => $seatInfo];
}

/**
 * Dispatch one queued row. Looks up the event + recipient, builds the right
 * subject/sms/html for the notify_type, calls send_notification.
 * Returns true on success, false if the row should be retried.
 */
/**
 * Notification categories for per-user outbound preferences (settings.php).
 * Absent/unknown categories are always sent.
 */
function _notify_category(string $type): string {
    return match ($type) {
        'invite', 'rsvp_nudge'                                       => 'invites',
        'reminder'                                                   => 'reminders',
        'event_updated', 'cancel_event', 'cancel_occurrence', 'online_table' => 'changes',
        'event_comment'                                              => 'comments',
        'waitlist_promoted', 'rsvp_deadline_demoted', 'poker_approved', 'joined_event' => 'status',
        'event_message', 'event_poll', 'sms_reply'                   => 'messages',
        'rsvp_to_creator', 'sms_optout', 'wave_notice'               => 'rsvp_replies',
        'dm'                                                         => 'dms',
        'ticket_reply', 'ticket_admin'                               => 'tickets',
        'security_alert'                                             => 'security',
        'reward_ticket'                                              => 'rewards',
        'league_post'                                                => 'league_news',
        'post_reply'                                                 => 'post_replies',
        default                                                      => 'other',
    };
}

/**
 * Direct (non-event) notification: writes the in-app inbox row and sends the
 * outbound channels immediately, bypassing the event-keyed pending_notifications
 * queue. Used by DMs, support tickets and security alerts. The inbox row is
 * always written; outbound honors the site master switch and the user's
 * category preference, and is skipped altogether when $outbound is false (a
 * security alert that already went to the alert phone).
 */
function notify_user_direct(
    PDO $db, int $user_id, string $notify_type,
    string $subject, string $inbox_body, string $link,
    ?string $smsBody = null, ?string $htmlBody = null, bool $outbound = true,
    bool $inbox = true
): void {
    // $inbox false: email or text only, for a summary of things the bell
    // already showed one by one (replies to a post, _post_social.php).
    if ($inbox) {
        try {
            $db->prepare('INSERT INTO user_notifications (user_id, event_id, notify_type, subject, body, link)
                          VALUES (?, NULL, ?, ?, ?, ?)')
               ->execute([$user_id, $notify_type, $subject, mb_substr($inbox_body, 0, 500), $link]);
        } catch (Throwable $e) { /* inbox is best-effort */ }
        // Browser push rides the inbox write: opted-in devices get everything the
        // inbox gets. Best-effort — a push failure never blocks delivery.
        try {
            require_once __DIR__ . '/webpush.php';
            webpush_notify_user($db, $user_id, $subject, $inbox_body, $link);
        } catch (Throwable $e) { /* best-effort */ }
    }

    if (!$outbound || get_setting('notifications_enabled', '0') !== '1') return;
    $stmt = $db->prepare('SELECT username, email, phone, preferred_contact, notify_prefs FROM users WHERE id = ?');
    $stmt->execute([$user_id]);
    $u = $stmt->fetch();
    $stmt->closeCursor();   // before the send, which takes seconds and then logs
    if (!$u || !user_notify_pref_enabled($u, $notify_type)) return;
    notif_log_context(null, $u['username'], $notify_type);
    send_notification(
        $u['username'], $u['email'] ?? '', $u['phone'] ?? '',
        $u['preferred_contact'] ?? 'email',
        $subject, $smsBody ?? '', $htmlBody ?? ''
    );
    notif_log_context(null, null);
    $err = get_last_notification_error();
    if ($err !== null) {
        error_log("[GameNight] Direct notification failure user={$u['username']} type=$notify_type: $err");
    }
}

/**
 * Has this registered user muted the outbound category for $type?
 * (The in-app inbox row is always written regardless — muting only silences
 * email/SMS/WhatsApp.) Missing prefs/keys mean enabled.
 */
function user_notify_pref_enabled(array $user, string $type): bool {
    $prefs = json_decode((string)($user['notify_prefs'] ?? ''), true);
    if (!is_array($prefs)) return true;
    $cat = _notify_category($type);
    return !array_key_exists($cat, $prefs) || (int)$prefs[$cat] === 1;
}

/**
 * Delivery channel for an invitee dispatched by contact name (no users-table
 * match on the invite's username). Priority order:
 *   1. If the matched contact is LINKED to a registered account, that user's
 *      own preferred_contact wins ('none' included — they opted out), falling
 *      back sensibly when the invite row lacks the needed address.
 *   2. Otherwise the event creator's per-contact "Invite via" choice
 *      (user_contacts.invite_via), when the channel's address is on file.
 *   3. Else email-if-present, otherwise SMS.
 * Invitees whose username matches a registered user never come through here —
 * the dispatcher uses their account directly.
 */
function guest_invite_channel(PDO $db, int $creator_id, string $username, string $email, string $phone): string {
    if ($creator_id > 0 && trim($username) !== '') {
        try {
            $q = $db->prepare(
                "SELECT c.invite_via, u.preferred_contact AS user_pref
                 FROM user_contacts c
                 LEFT JOIN users u ON u.id = c.linked_user_id
                 WHERE c.owner_user_id = ?
                   AND (LOWER(c.contact_name) = LOWER(?) OR LOWER(u.username) = LOWER(?))
                 LIMIT 1"
            );
            $q->execute([$creator_id, $username, $username]);
            $row = $q->fetch();
            $q->closeCursor();
            if ($row) {
                $pref = (string)($row['user_pref'] ?? '');
                if ($pref !== '') {
                    if ($pref === 'none') return 'none';
                    $needsPhone = in_array($pref, ['sms', 'whatsapp', 'both'], true);
                    $needsEmail = in_array($pref, ['email', 'both'], true);
                    if ($needsPhone && $phone === '' && $pref !== 'both') return $email !== '' ? 'email' : $pref;
                    if ($needsEmail && $email === '' && $pref === 'email') return $phone !== '' ? 'sms' : $pref;
                    return $pref;
                }
                if ($row['invite_via'] === 'sms' && $phone !== '') return 'sms';
                if ($row['invite_via'] === 'email' && $email !== '') return 'email';
            }
        } catch (Throwable $e) { /* pre-migration DBs: fall through */ }
    }
    return $email !== '' ? 'email' : 'sms';
}

/**
 * The recipient's one-click RSVP token (base invite row). Empty string when the
 * row predates the token column or is missing — callers fall back to the
 * login-gated event link in that case.
 */
function _invitee_rsvp_token(PDO $db, int $event_id, string $username): string {
    $stmt = $db->prepare("SELECT rsvp_token FROM event_invites
        WHERE event_id=? AND LOWER(username)=LOWER(?) AND occurrence_date IS NULL");
    $stmt->execute([$event_id, $username]);
    return (string)($stmt->fetchColumn() ?: '');
}

/**
 * The styled Yes/No/Maybe one-click button row used by invite/nudge/reminder
 * emails. All three links go through rsvp.php's confirm-on-POST flow, no login.
 */
function _rsvp_buttons_html(string $site_url, string $rsvp_token, bool $allowMaybe): string {
    $base      = $site_url . '/rsvp.php?token=' . urlencode($rsvp_token);
    $btn_style = 'display:inline-block;margin:.25rem .3rem;padding:.5rem 1.2rem;border-radius:6px;text-decoration:none;font-weight:600;color:#fff';
    return '<p>'
        . '<a href="' . htmlspecialchars($base . '&r=yes') . '" style="' . $btn_style . ';background:#16a34a">Yes</a>'
        . '<a href="' . htmlspecialchars($base . '&r=no') . '" style="' . $btn_style . ';background:#dc2626">No</a>'
        . ($allowMaybe ? '<a href="' . htmlspecialchars($base . '&r=maybe') . '" style="' . $btn_style . ';background:#d97706">Maybe</a>' : '')
        . '</p>';
}


/**
 * The line an invitation or an RSVP nudge carries when the event seats the
 * first to say yes: "9 seats, first to say yes." in the invitation, and how
 * many are left ("3 of 9 seats left. Seats go to the first to say yes.") in a
 * nudge. Empty in list order and when the event has no limit.
 */
function _first_yes_seat_line(PDO $db, int $event_id, array $event, bool $left): string {
    $cap = event_capacity($db, $event_id);
    if (($cap['mode'] ?? 'list') !== 'first_yes' || (int)($cap['capacity'] ?? 0) <= 0) return '';
    $poker = (int)($event['is_poker'] ?? 0) === 1;
    if ($left) {
        $lbl = event_seats_label($cap, $poker);
        if (!$lbl) return '';
        return $lbl['full'] ? ($lbl['hint'] !== '' ? "It's full. " . $lbl['hint'] : "It's full.")
                            : $lbl['text'] . '. ' . $lbl['hint'];
    }
    $n = (int)$cap['capacity'];
    return $n . ($poker ? ' seat' : ' spot') . ($n !== 1 ? 's' : '') . ', first to say yes.';
}

/**
 * The matching plain-text block for SMS bodies: reply instructions plus one
 * view link. (Three per-answer links made invite texts long and spammy -
 * replying directly is the primary path now that the webhook handles both
 * RSVP keywords and free-text conversation.)
 */
function _rsvp_links_sms(string $site_url, string $rsvp_token, bool $allowMaybe, string $who = ''): string {
    $opts = $allowMaybe ? 'YES, NO or MAYBE' : 'YES or NO';
    $link = $rsvp_token !== ''
        ? $site_url . '/event.php?token=' . urlencode($rsvp_token)
        : $site_url;
    $to = $who !== '' ? $who : 'your host';
    return "Reply $opts to RSVP. Any other reply goes to $to.\nDetails: $link";
}

/**
 * A text laid out to be read on a phone (1.54.4): blocks of lines with a
 * blank line between them, the event's title on a line of its own, "When:"
 * and "Where:" lines. Empty lines and empty blocks are dropped, so an
 * optional line ($locLine, a seat line) is passed as it is. No emoji or
 * curly quotes: either would make the provider bill the text in 70-character
 * parts instead of 160 (an event title can still carry its own).
 * sms_with_optout() puts the opt-out line in the last block's place, above
 * a closing "Details: <link>".
 */
function _sms_blocks(array ...$blocks): string {
    $out = [];
    foreach ($blocks as $lines) {
        $lines = array_values(array_filter(array_map(fn($l) => trim((string)$l), $lines), fn($l) => $l !== ''));
        if ($lines) $out[] = implode("\n", $lines);
    }
    return implode("\n\n", $out);
}

// Remove the PDFs attached to the host messages a WHERE clause selects, before
// those rows are deleted (an event cancelled, a message deleted).
function event_message_unlink_attachments(PDO $db, string $where, array $params): void {
    try {
        $q = $db->prepare("SELECT attachment_file FROM event_messages WHERE $where AND attachment_file IS NOT NULL");
        $q->execute($params);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $f) {
            $p = __DIR__ . '/uploads/event_messages/' . basename((string)$f);
            if (is_file($p)) @unlink($p);
        }
    } catch (Throwable $e) { /* pre-migration DB */ }
}

function dispatch_queued_notification(PDO $db, array $row): bool {
    $attachments = [];   // [{path, name}] for the email; only a host message carries one
    $event_id    = (int)$row['event_id'];
    $username    = (string)$row['username'];
    $type        = (string)$row['notify_type'];
    $occ_date    = $row['occurrence_date'] ?? null;
    $payload     = !empty($row['payload']) ? (json_decode($row['payload'], true) ?: []) : [];
    $row_id      = (int)($row['id'] ?? 0);

    // Dedup across the whole queue: if this (event, occurrence, user, type+discriminator)
    // already has a sent marker, treat as handled. Prevents double-sends when a partial
    // provider failure (e.g. SMS fails for a 'both' user while email succeeded) causes
    // the row to be released and retried.
    $type_tag = $type;
    if ($type === 'reminder') {
        $type_tag = 'reminder_' . (int)($payload['offset_minutes'] ?? 0);
    } elseif ($type === 'rsvp_to_creator') {
        // Each queued RSVP reply is its own message — discriminate by the queue
        // row id so retries of THIS row still dedup, but distinct RSVPs (different
        // responders / later changes) are never collapsed into one.
        $type_tag = 'rsvp_to_creator_' . $row_id;
    } elseif ($type === 'wave_notice') {
        // One per wave per thing that happened to it; a wave passed over
        // twice (the host set a new time) is two notices.
        $type_tag = 'wave_notice_' . $row_id;
    } elseif ($type === 'event_message') {
        // Each host message send is distinct; discriminate per queued row so a
        // host can send multiple notes over time without them deduping together.
        $type_tag = 'event_message_' . $row_id;
    } elseif ($type === 'event_poll') {
        // Same rationale as event_message: each queued poll row is its own send.
        $type_tag = 'event_poll_' . $row_id;
    } elseif ($type === 'event_comment') {
        // One send per comment per recipient; distinct comments never collapse.
        $type_tag = 'event_comment_' . (int)($payload['comment_id'] ?? $row_id);
    } elseif ($type === 'rsvp_nudge') {
        // At most one nudge per recipient per day; the host can re-fire on a
        // later day to chase remaining stragglers.
        $type_tag = 'rsvp_nudge_' . (string)($payload['day'] ?? '');
    } elseif ($type === 'online_table') {
        // Each "Set up the table" is its own send: a table set up again after
        // a cancel has a new link, and the old marker must not swallow it.
        $type_tag = 'online_table_' . $row_id;
    }
    $occ_key = $occ_date ?: '';
    $seenStmt = $db->prepare(
        "SELECT 1 FROM event_notifications_sent
         WHERE event_id=? AND occurrence_date=? AND user_identifier=? AND notification_type=?"
    );
    $seenStmt->execute([$event_id, $occ_key, strtolower($username), $type_tag]);
    if (db_val($seenStmt)) return true;

    // A reminder goes only to someone who is still an approved guest: a guest
    // removed or denied after their reminders were queued is skipped here even
    // if a removal path missed the purge.
    if ($type === 'reminder') {
        $row_uid0 = isset($row['user_id']) && $row['user_id'] !== null ? (int)$row['user_id'] : null;
        if (!queue_recipient_is_guest($db, $event_id, $row_uid0, $username)) return true;
        // Someone who said No gets no reminder (1.15.2). Decided here, at send
        // time, so a No changed back to Yes or Maybe before the reminder moment
        // still counts; the row is cleared without a marker or a log row.
        if (queue_recipient_declined($db, $event_id, $row_uid0, $username, $row['occurrence_date'] ?? null)) return true;
    }

    $evStmt = $db->prepare('SELECT id, title, description, location, venue_name, start_date, end_date, start_time, end_time, created_by, cancelled_at, invite_design, is_poker FROM events WHERE id = ?');
    $evStmt->execute([$event_id]);
    $event = $evStmt->fetch();
    $evStmt->closeCursor();
    // A cancelled event sends only its cancellation and what people say about
    // it (a host message, a comment, an RSVP reply). Invitations, reminders,
    // nudges and the rest queued before or after are dropped here.
    if ($event && !empty($event['cancelled_at'])
        && !in_array($type, ['cancel_event', 'event_message', 'event_comment', 'rsvp_to_creator'], true)) {
        return true;
    }
    // A guest held for a later wave of invitations is sent nothing about the
    // event, whoever queued it and whenever. Every send passes through here,
    // so this is the one place that rule cannot be missed.
    if (!in_array($type, HOST_NOTICE_TYPES, true)
        && event_guest_is_held($db, $event_id, isset($row['user_id']) && $row['user_id'] !== null ? (int)$row['user_id'] : null, $username)) {
        return true;
    }
    // A reminder, nudge or change notice queued before the first invitations
    // were put on a timer is dropped while this guest still waits for theirs;
    // the send queues the reminders still to come.
    if (in_array($type, AWAIT_FIRST_TYPES, true) && event_guest_awaits_first($db, $event_id, $username)) {
        return true;
    }
    // For types like cancel_event where the event may already be deleted,
    // the original title/start_date are in the payload.
    if (!$event) {
        if (isset($payload['title']) && isset($payload['start_date'])) {
            $event = [
                'id'          => $event_id,
                'title'       => $payload['title'],
                'description' => null,
                'start_date'  => $payload['start_date'],
                'end_date'    => null,
                'start_time'  => null,
                'end_time'    => null,
            ];
        } else {
            return true; // event gone and no payload fallback; treat as handled
        }
    }

    // The recipient is the account the row was addressed to when it was queued
    // (the caller's id, or the invite row's host-made link), never the account
    // that owns the username today: a stranger who registers a name a host
    // typed must not receive that person's reminders and RSVP links.
    $user = null;
    $row_uid = isset($row['user_id']) && $row['user_id'] !== null ? (int)$row['user_id'] : 0;
    if ($row_uid > 0) {
        $uStmt = $db->prepare('SELECT id, username, email, phone, preferred_contact, timezone, notify_prefs FROM users WHERE id = ?');
        $uStmt->execute([$row_uid]);
        $user = $uStmt->fetch() ?: null;
        $uStmt->closeCursor();
    }

    // No account (a typed-in invitee, or one whose account is gone): deliver via
    // the email / phone stored directly on this event's invite row so hosts can
    // invite people without accounts.
    if (!$user) {
        $ei = $db->prepare(
            "SELECT username, email, phone FROM event_invites
             WHERE event_id = ? AND LOWER(username) = LOWER(?)
             ORDER BY (occurrence_date IS NULL) DESC, id LIMIT 1"
        );
        $ei->execute([$event_id, $username]);
        $row = $ei->fetch();
        $ei->closeCursor();
        if (!$row) {
            return true; // no invite row at all — treat as handled, don't retry
        }
        $inv_email = $row['email'] ?? '';
        $inv_phone = $row['phone'] ?? '';
        // Back-fill from the event creator's saved contacts when the invite itself has no
        // contact info (e.g. the contact's email was added after the invite was created).
        // Persist it so the data self-heals and the editor shows it next time.
        if (empty($inv_email) && empty($inv_phone)) {
            $resolved = invitee_contact_from_contacts($db, (int)($event['created_by'] ?? 0), $username);
            if (!empty($resolved['email']) || !empty($resolved['phone'])) {
                $inv_email = $resolved['email'];
                $inv_phone = $resolved['phone'];
                $db->prepare('UPDATE event_invites SET email = ?, phone = ? WHERE event_id = ? AND LOWER(username) = LOWER(?)')
                   ->execute([$inv_email ?: null, $inv_phone ?: null, $event_id, $username]);
            }
        }
        if (empty($inv_email) && empty($inv_phone)) {
            return true; // nothing to send to — treat as handled, don't retry
        }
        $user = [
            'username'          => $row['username'],
            'email'             => $inv_email,
            'phone'             => $inv_phone,
            // Channel: the event creator's per-contact "Invite via" choice wins
            // when the contact has what it needs; otherwise email if we have it,
            // else SMS (matches how phone-only signup users are created).
            'preferred_contact' => guest_invite_channel(
                $db, (int)($event['created_by'] ?? 0), $username, $inv_email, $inv_phone),
        ];
    }

    $site_url = get_site_url();
    // Canonical event page: shareable, handles the login redirect itself, and
    // (unlike the old calendar deep link) survives month/date drift.
    $url = $site_url . '/event.php?id=' . $event_id;
    if (get_setting('url_shortener_enabled') === '1') {
        $url = shorten_url($url);
    }

    // Render event time in the recipient's OWN timezone when they have set one
    // (each member sees their own clock, with a tz label). Recipients with no
    // personal tz — including custom invitees with no account — fall back to the
    // event CREATOR's tz (then site default if the creator has none).
    // Event start_time is wall-clock in the site tz; combine there, then convert.
    $site_tz = new DateTimeZone(get_setting('timezone', 'UTC'));
    $personal_tz = (!empty($user['timezone']) && in_array($user['timezone'], DateTimeZone::listIdentifiers(), true))
        ? $user['timezone']
        : '';
    $render_tz = new DateTimeZone($personal_tz !== ''
        ? $personal_tz
        : display_timezone(!empty($event['created_by']) ? (int)$event['created_by'] : null));

    $title  = $event['title'];
    $start  = $occ_date ?: $event['start_date'];
    // The host's name opens the texts a guest gets about the event ("Dana
    // invited you to ..."): the site's number is in nobody's contacts, so the
    // name is how they know who it is from. The event's creator, as their
    // account is named; none (an event without one, or a text to the creator
    // themselves) leaves the old wording, and send_sms() puts the site's name
    // in front instead (sms_sign()).
    $host = '';
    $hostId = (int)($event['created_by'] ?? 0);
    if ($hostId > 0 && $hostId !== (int)($user['id'] ?? 0)) {
        $hq = $db->prepare('SELECT username FROM users WHERE id = ?');
        $hq->execute([$hostId]);
        $host = trim((string)db_val($hq));
        // Deliberately the account's own name, not the league's known-as name
        // (security review 2026-12): a manager types known-as names, and this
        // line stands where the site's name would in a guest's text.
    }
    $hostNamed = false;
    $pretty_time = '';
    if (!empty($event['start_time'])) {
        $dt = new DateTime($start . ' ' . $event['start_time'], $site_tz);
        $dt->setTimezone($render_tz);
        $pretty_time = $dt->format('g:i A T');
        // Date may roll over a day in extreme offsets (e.g. site UTC, recipient Auckland)
        $start = $dt->format('Y-m-d');
    }
    // Compact, tz-labeled "when" string for invites: "Fri, Jun 27 at 6:00 PM PDT"
    // (date only for all-day events, which have no start_time).
    $datePretty = date('D, M j', strtotime($start));
    $when = $pretty_time !== '' ? "$datePretty at $pretty_time" : $datePretty;

    $subject = ''; $smsBody = ''; $htmlBody = ''; $waBody = null;

    // Location line shared by invite/reminder bodies (empty strings when unset).
    // Invitees get the full picture: "Venue Name, address" (either half optional).
    $venue   = trim((string)($event['venue_name'] ?? ''));
    $addr    = trim((string)($event['location'] ?? ''));
    $loc     = trim($venue . ($venue !== '' && $addr !== '' ? ', ' : '') . $addr);
    $mapsQ   = $addr !== '' ? $addr : $loc;
    $locLine = $loc !== '' ? "Where: $loc" : '';
    $whenLine = "When: $when";
    $locHtml = $loc !== ''
        ? '<p style="color:#475569">&#128205; ' . htmlspecialchars($loc)
          . ' &middot; <a href="https://www.google.com/maps/search/?api=1&query=' . urlencode($mapsQ) . '">Open in Maps</a></p>'
        : '';

    switch ($type) {
        case 'invite':
            // One-click RSVP via rsvp_token (no login required). Falls back to the event link
            // if this invitee predates the token column or the row is missing.
            $rsvp_token = _invitee_rsvp_token($db, $event_id, $username);
            $allowMaybe = get_setting('allow_maybe_rsvp', '1') === '1';

            $subject = "You're invited: " . $title . ' (' . $when . ')';
            // First to say yes: being invited holds no seat, so the
            // invitation says how many there are and how they are given.
            $seatLine = _first_yes_seat_line($db, $event_id, $event, false);
            $head = $host !== '' ? "$host invited you to:" : "You're invited to:";
            $rsvpButtons = '';
            if ($rsvp_token !== '') {
                $smsBody = _sms_blocks([$head, $title], [$whenLine, $locLine, $seatLine], [_rsvp_links_sms($site_url, $rsvp_token, $allowMaybe, $host)]);
                $rsvpButtons = '<p style="margin-top:1.5rem">RSVP now:</p>' . _rsvp_buttons_html($site_url, $rsvp_token, $allowMaybe);
            } else {
                $smsBody = _sms_blocks([$head, $title], [$whenLine, $locLine, $seatLine], ['Reply YES, NO or MAYBE to RSVP.', "Details: $url"]);
            }
            $hostNamed = $host !== '';
            $desc = $event['description'] ?? '';
            // The token-based public page lets invitees view details + RSVP without logging in.
            // Falls back to the login-gated calendar link for legacy invites that have no token.
            $event_link = $rsvp_token !== '' ? ($site_url . '/event.php?token=' . urlencode($rsvp_token)) : $url;
            // The host's invite design, as far as mail goes: the cover on top
            // and the accent on the main button. An event nobody designed has
            // no cover and the site's blue, so its email is unchanged.
            require_once __DIR__ . '/_invite_design.php';
            $look = invite_design_email(invite_design_decode($event['invite_design'] ?? null, $event_id), $site_url, $event_link);
            $htmlBody = $look['cover']
                      . '<p>Hi ' . htmlspecialchars($user['username']) . ',</p>'
                      . '<p>You have been invited to <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($when) . '.</p>'
                      . $locHtml
                      . ($seatLine !== '' ? '<p><strong>' . htmlspecialchars($seatLine) . '</strong></p>' : '')
                      . ($desc ? '<p>' . nl2br(htmlspecialchars($desc)) . '</p>' : '')
                      . $rsvpButtons
                      . '<p style="margin-top:1rem"><a href="' . htmlspecialchars($event_link) . '" style="display:inline-block;padding:.5rem 1.5rem;border-radius:6px;text-decoration:none;font-weight:600;background:' . $look['accent'] . ';color:#fff">Event Details</a></p>';
            if ($rsvp_token !== '') {
                $ics_url = $site_url . '/ics.php?token=' . urlencode($rsvp_token);
                $htmlBody .= '<p style="font-size:.85rem;color:#64748b">&#128197; Add to calendar: '
                           . '<a href="' . htmlspecialchars($ics_url) . '">Apple / Outlook</a>'
                           . ' &middot; <a href="' . htmlspecialchars($ics_url . '&google=1') . '">Google</a></p>';
            }
            break;

        case 'rsvp_nudge':
            // Friendly follow-up to invitees who never answered the invite.
            // Same one-click token RSVP links as the invite itself.
            $rsvp_token = _invitee_rsvp_token($db, $event_id, $username);
            $allowMaybe = get_setting('allow_maybe_rsvp', '1') === '1';

            $subject = 'Still deciding? ' . $title . ' (' . $when . ')';
            // First to say yes: how many seats are left is the reason to answer.
            $seatLine = _first_yes_seat_line($db, $event_id, $event, true);
            $head = 'Friendly reminder' . ($host !== '' ? " from $host" : '') . ": you haven't RSVPed for:";
            $rsvpButtons = '';
            if ($rsvp_token !== '') {
                $smsBody = _sms_blocks([$head, $title], [$whenLine, $locLine, $seatLine], [_rsvp_links_sms($site_url, $rsvp_token, $allowMaybe, $host)]);
                $rsvpButtons = _rsvp_buttons_html($site_url, $rsvp_token, $allowMaybe);
            } else {
                $smsBody = _sms_blocks([$head, $title], [$whenLine, $locLine, $seatLine], ['Reply YES, NO or MAYBE to RSVP.', "Details: $url"]);
            }
            $hostNamed = $host !== '';
            $htmlBody = '<p>Hi ' . htmlspecialchars($user['username']) . ',</p>'
                      . '<p>Just a friendly nudge &mdash; the host is still waiting on your RSVP for <strong>'
                      . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($when) . '.</p>'
                      . $locHtml
                      . ($seatLine !== '' ? '<p><strong>' . htmlspecialchars($seatLine) . '</strong></p>' : '')
                      . $rsvpButtons;
            break;

        case 'reminder':
            // Same no-login token links as the invite — recipients could RSVP from
            // the invite but hit a login wall from the reminder (user-reported).
            $offset = (int)($payload['offset_minutes'] ?? 0);
            $label  = _format_offset_label($offset);
            $rsvp_token = _invitee_rsvp_token($db, $event_id, $username);
            $allowMaybe = get_setting('allow_maybe_rsvp', '1') === '1';
            $event_link = $rsvp_token !== '' ? ($site_url . '/event.php?token=' . urlencode($rsvp_token)) : $url;

            $subject  = "Reminder: $title in $label";
            $head     = 'Reminder' . ($host !== '' ? " from $host" : '') . ": in $label";
            $smsBody  = $rsvp_token !== ''
                ? _sms_blocks([$head, $title], [$whenLine, $locLine], [_rsvp_links_sms($site_url, $rsvp_token, $allowMaybe, $host)])
                : _sms_blocks([$head, $title], [$whenLine, $locLine], ["RSVP: $url"]);
            $hostNamed = $host !== '';
            $htmlBody = '<p>This is a reminder that <strong>' . htmlspecialchars($title) . '</strong>'
                      . ' is coming up in <strong>' . $label . '</strong>'
                      . ' on <strong>' . htmlspecialchars($start) . '</strong>.</p>';
            if ($pretty_time) $htmlBody .= '<p style="color:#64748b;font-size:.9rem">Start time: ' . htmlspecialchars($pretty_time) . '</p>';
            $htmlBody .= $locHtml;
            if ($rsvp_token !== '') {
                $htmlBody .= '<p style="margin-top:1.25rem">RSVP now:</p>' . _rsvp_buttons_html($site_url, $rsvp_token, $allowMaybe);
            }
            $htmlBody .= '<p style="margin-top:1rem"><a href="' . htmlspecialchars($event_link) . '" style="background:#2563eb;color:#fff;padding:.5rem 1.2rem;border-radius:6px;text-decoration:none;font-weight:600">View Event' . ($rsvp_token !== '' ? '' : ' &amp; RSVP') . '</a></p>';
            break;

        case 'cancel_event':
            $subject = 'Cancelled: ' . $title;
            $smsBody = _sms_blocks([$host !== '' ? "$host cancelled:" : 'Cancelled:', $title], [$whenLine]);
            $hostNamed = $host !== '';
            $htmlBody = '<p>The event <strong>' . htmlspecialchars($title) . '</strong> scheduled for ' . htmlspecialchars($start) . ' has been cancelled.</p>';
            break;

        case 'cancel_occurrence':
            $subject = 'Cancelled: ' . $title . ' on ' . $start;
            $smsBody = _sms_blocks([$host !== '' ? "$host cancelled one date of:" : 'One date cancelled:', $title], [$whenLine], ['Other dates are still on.']);
            $hostNamed = $host !== '';
            $htmlBody = '<p>The <strong>' . htmlspecialchars($start) . '</strong> occurrence of <strong>' . htmlspecialchars($title) . '</strong> has been cancelled. Other dates are unaffected.</p>';
            break;

        case 'event_updated':
            // Tokenized view link so invitees can see the changes without a login.
            $rsvp_token = _invitee_rsvp_token($db, $event_id, $username);
            $event_link = $rsvp_token !== '' ? ($site_url . '/event.php?token=' . urlencode($rsvp_token)) : $url;
            $subject = 'Updated: ' . $title;
            $smsBody = _sms_blocks([$host !== '' ? "$host updated:" : 'Updated:', $title], [$whenLine], ["See what changed: $event_link"]);
            $hostNamed = $host !== '';
            $htmlBody = '<p>Details for <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start) . ' have been updated.</p>'
                      . '<p style="margin-top:1rem"><a href="' . htmlspecialchars($event_link) . '">View the latest details</a></p>';
            break;

        case 'online_table':
            // The organiser set the table up on FinalTable: here is the seat.
            // The join link is the whole point; the watch link is for anybody
            // they want to show it to.
            $ftApp  = (string)($payload['app'] ?? 'FinalTable');
            $ftJoin = (string)($payload['join_url'] ?? $url);
            $ftRail = (string)($payload['rail_url'] ?? '');
            // The game and betting ("Omaha Hi-Lo · Pot-limit"), when the setup
            // said; a table set up before there was a pick names none.
            $ftGameLabel = (string)($payload['game'] ?? '');
            $site_name = get_setting('site_name', 'Game Night');
            $subject  = "Your table for $title is on $ftApp";
            $smsBody  = _sms_blocks(
                [($host !== '' ? "$host's game is played online at $ftApp:" : "Played online at $ftApp:"), $title],
                [$whenLine, $ftGameLabel !== '' ? "Game: $ftGameLabel" : ''],
                ["Sign in there with your $site_name account.", "Your seat: $ftJoin"]);
            $hostNamed = $host !== '';
            $htmlBody = '<p><strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($when)
                      . ' is played online at <strong>' . htmlspecialchars($ftApp) . '</strong>'
                      . ($ftGameLabel !== '' ? ' &mdash; ' . htmlspecialchars($ftGameLabel) : '') . '.</p>'
                      . '<p style="margin-top:1rem"><a href="' . htmlspecialchars($ftJoin) . '" style="background:#2563eb;color:#fff;padding:.5rem 1.2rem;border-radius:6px;text-decoration:none;font-weight:600">Take your seat</a></p>'
                      . '<p style="color:#64748b;font-size:.85rem">Sign in there with your ' . htmlspecialchars($site_name) . ' account; your seat is waiting. '
                      . ($ftRail !== '' ? 'Anyone can watch at <a href="' . htmlspecialchars($ftRail) . '">' . htmlspecialchars($ftRail) . '</a>. ' : '')
                      . 'Event page: <a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($url) . '</a></p>';
            break;

        case 'rsvp_to_creator':
            $rsvp      = strtoupper((string)($payload['rsvp'] ?? ''));
            $responder = (string)($payload['responder_display'] ?? $payload['responder_username'] ?? 'Someone');
            // What the guest wrote with the answer (issue 211), for hosts only.
            $rNote     = rsvp_note_clean((string)($payload['note'] ?? ''));
            $rNoteSms  = $rNote !== null ? ['They said: "' . $rNote . '"'] : [];
            $rNoteHtml = $rNote !== null ? '<p>They said: <em>&ldquo;' . htmlspecialchars($rNote, ENT_QUOTES | ENT_SUBSTITUTE) . '&rdquo;</em></p>' : '';
            if (($payload['via'] ?? '') === 'share') {
                // Joined through the host's shared invite link (invite.php).
                $subject = "$responder joined \"$title\" from your invite link";
                $smsBody = _sms_blocks(["$responder joined from your invite link:", $title], [$whenLine]);
                $htmlBody = '<p><strong>' . htmlspecialchars($responder) . '</strong> joined <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start) . ' from your invite link.</p>';
                break;
            }
            if (($payload['via'] ?? '') === 'seat') {
                // First to say yes: a waiting guest took a seat that opened.
                $subject = "$responder got the open seat at \"$title\"";
                $smsBody = _sms_blocks(["$responder was next on the waiting list and now has a seat at:", $title], [$whenLine]);
                $htmlBody = '<p><strong>' . htmlspecialchars($responder) . '</strong> was next on the waiting list and now has a seat at <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start) . '.</p>'
                          . '<p><a href="' . htmlspecialchars($url) . '">View event</a></p>';
                break;
            }
            if (($payload['via'] ?? '') === 'waitlist') {
                // A Yes after the last seat: coming if a seat opens.
                $n    = (int)($payload['place'] ?? 0);
                $line = $n > 0 ? "number $n on the waiting list" : 'on the waiting list';
                $subject = "$responder replied YES to \"$title\" (waiting list)";
                $smsBody = _sms_blocks(["$responder replied YES to:", $title], [$whenLine], ["It is full, so they are $line."], $rNoteSms);
                $htmlBody = '<p><strong>' . htmlspecialchars($responder) . '</strong> replied <strong>YES</strong> to <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start) . '.</p>'
                          . '<p>It is full, so they are ' . htmlspecialchars($line) . '.</p>'
                          . $rNoteHtml
                          . '<p><a href="' . htmlspecialchars($url) . '">View event</a></p>';
                break;
            }
            if ($rsvp === 'CLEARED') {
                // The guest took their answer back: no answer now.
                $was     = strtoupper((string)($payload['was'] ?? ''));
                $their   = in_array($was, ['YES', 'NO', 'MAYBE'], true) ? "their $was" : 'their answer';
                $subject = "$responder took back $their for \"$title\"";
                $smsBody = _sms_blocks(["$responder took back $their for:", $title], [$whenLine], ['They have no answer now.']);
                $htmlBody = '<p><strong>' . htmlspecialchars($responder) . '</strong> took back <strong>' . htmlspecialchars($their) . '</strong> for <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start) . '. They have no answer now.</p>'
                          . '<p><a href="' . htmlspecialchars($url) . '">View event</a></p>';
                break;
            }
            $subject = "$responder replied $rsvp to \"$title\"";
            $smsBody = _sms_blocks(["$responder replied $rsvp to:", $title], [$whenLine], $rNoteSms);
            $htmlBody = '<p><strong>' . htmlspecialchars($responder) . '</strong> replied <strong>' . htmlspecialchars($rsvp) . '</strong> to <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start) . '.</p>' . $rNoteHtml;
            break;

        case 'wave_notice':
            // What a wave's timer did, for the people running the event.
            $wv    = (int)($payload['wave'] ?? 0);
            $cnt   = (int)($payload['count'] ?? 0);
            $ppl   = $cnt . ' guest' . ($cnt !== 1 ? 's' : '');
            $thing = (int)($event['is_poker'] ?? 0) === 1 ? 'game' : 'event';
            if ($wv === 1) {
                // The first invitations, on the time the host set (issue 191).
                if (($payload['kind'] ?? '') === 'sent') {
                    $open = $payload['open'] ?? null;
                    $openLine = $open === null ? '' : ((int)$open === 1 ? ' 1 seat is open.' : ' ' . (int)$open . ' seats are open.');
                    $subject  = "Your invitations to \"$title\" went out to $ppl";
                    $smsBody  = _sms_blocks(["Your invitations went out to $ppl:", $title], [$whenLine, trim($openLine)]);
                    $htmlBody = '<p>Your invitations to <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start)
                              . ' went out to ' . $ppl . ' at the time you set.' . htmlspecialchars($openLine) . '</p>'
                              . '<p><a href="' . htmlspecialchars($url) . '">View event</a></p>';
                } else {
                    $subject  = "Your invitations to \"$title\" were not sent: the $thing has started";
                    $smsBody  = _sms_blocks(["Your invitations were not sent:", $title], [$whenLine],
                                            ["They were due to go out, but the $thing had already started, so its $ppl " . ($cnt !== 1 ? 'were' : 'was') . ' not invited.']);
                    $htmlBody = '<p>Your invitations to <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start)
                              . ' were due to go out, but the ' . $thing . ' had already started, so its ' . $ppl . ' ' . ($cnt !== 1 ? 'were' : 'was') . ' not invited.</p>'
                              . '<p><a href="' . htmlspecialchars($url) . '">View event</a></p>';
                }
                break;
            }
            if (($payload['kind'] ?? '') === 'sent') {
                $open = $payload['open'] ?? null;
                $openLine = $open === null ? '' : ((int)$open === 1 ? ' 1 seat is open.' : ' ' . (int)$open . ' seats are open.');
                $subject  = "Wave $wv of \"$title\" went out to $ppl";
                $smsBody  = _sms_blocks(["Wave $wv of your invitations went out to $ppl:", $title], [$whenLine, trim($openLine)]);
                $htmlBody = '<p>Wave ' . $wv . ' of the invitations to <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start)
                          . ' went out to ' . $ppl . '.' . htmlspecialchars($openLine) . '</p>'
                          . '<p><a href="' . htmlspecialchars($url) . '">View event</a></p>';
                break;
            }
            $why = match ((string)($payload['reason'] ?? '')) {
                'full'           => "every seat is taken",
                'first_not_sent' => "the first invitations have not been sent yet",
                'started'        => "the $thing has already started",
                default          => "it could not go out",
            };
            $short = match ((string)($payload['reason'] ?? '')) {
                'full'           => "the $thing is full",
                'first_not_sent' => 'the first invitations are not out',
                'started'        => "the $thing has started",
                default          => 'see the event page',
            };
            $subject  = "Wave $wv of \"$title\" was not sent: $short";
            $smsBody  = _sms_blocks(["Wave $wv of your invitations was not sent:", $title], [$whenLine],
                                    ["It was due to go out, but $why, so its $ppl " . ($cnt !== 1 ? 'were' : 'was') . ' not invited. You can send it yourself from the event page.']);
            $htmlBody = '<p>Wave ' . $wv . ' of the invitations to <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start)
                      . ' was due to go out, but ' . htmlspecialchars($why) . ', so its ' . $ppl . ' ' . ($cnt !== 1 ? 'were' : 'was') . ' not invited.</p>'
                      . '<p>You can send it yourself from the event page.</p>'
                      . '<p><a href="' . htmlspecialchars($url) . '">View event</a></p>';
            break;

        case 'event_message':
            // Host-authored note to attendees. SMS gets a short link only; email
            // gets the full rich body + link; WhatsApp gets full plain text + link.
            $msgId = (int)($payload['message_id'] ?? 0);
            $msg = null;
            if ($msgId > 0) {
                $ms = $db->prepare('SELECT m.subject, m.body_html, m.token, m.attachment_name, m.attachment_file, u.username AS sender
                                    FROM event_messages m LEFT JOIN users u ON u.id = m.created_by
                                    WHERE m.id = ?');
                $ms->execute([$msgId]);
                $msg = $ms->fetch();
                $ms->closeCursor();
            }
            if (!$msg) return true; // message deleted — treat as handled
            $site     = get_setting('site_name', 'Game Night');
            $sender   = ($msg['sender'] ?? '') !== '' ? $msg['sender'] : $site;  // fallback if author was deleted
            $viewUrl  = $site_url . '/event_message.php?token=' . urlencode($msg['token']);
            $shortUrl = (get_setting('url_shortener_enabled') === '1') ? shorten_url($viewUrl) : $viewUrl;
            $subject  = $msg['subject'];
            // The host's PDF: attached to the email, linked for everyone else.
            $attLine = ''; $attPlain = '';
            if (!empty($msg['attachment_file'])) {
                $attPath = __DIR__ . '/uploads/event_messages/' . basename((string)$msg['attachment_file']);
                $attUrl  = $site_url . '/uploads/event_messages/' . rawurlencode(basename((string)$msg['attachment_file']));
                $attName = (string)($msg['attachment_name'] ?: 'attachment.pdf');
                if (is_file($attPath)) {
                    $attachments[] = ['path' => $attPath, 'name' => $attName];
                    $attLine  = '<p style="margin-top:1rem">&#128206; Attached: <strong>' . htmlspecialchars($attName) . '</strong> (also at <a href="' . htmlspecialchars($attUrl) . '" style="color:#2563eb">' . htmlspecialchars($attUrl) . '</a>)</p>';
                    $attPlain = "\n\nPDF: " . $attName . "\n" . $attUrl;
                }
            }
            // Email: attribution line + full rich body + link.
            $htmlBody = '<p style="color:#64748b;font-size:.85rem;margin:0 0 .75rem">From <strong>'
                      . htmlspecialchars($sender) . '</strong> &middot; ' . htmlspecialchars($title) . '</p>'
                      . $msg['body_html']
                      . $attLine
                      . '<p style="margin-top:1.25rem"><a href="' . htmlspecialchars($viewUrl) . '" style="color:#2563eb">View this message in your browser</a></p>';
            // SMS: who + event + link only (link on its own line). Plain ASCII to stay GSM-7.
            $smsBody  = _sms_blocks(["New message from $sender about:", $title], ["Tap to read: $shortUrl"]);
            $hostNamed = ($msg['sender'] ?? '') !== '';
            // WhatsApp: "From <sender> · <event>" header, then full message as plain text + link.
            $plain    = strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />', '</div>', '</li>'], "\n", $msg['body_html']));
            $plain    = trim(preg_replace('/\n{3,}/', "\n\n", html_entity_decode($plain, ENT_QUOTES)));
            $waBody   = 'From ' . $sender . ' ' . "\xC2\xB7" . ' ' . $title . "\n\n" . $plain . $attPlain . "\n\n" . $shortUrl;
            break;

        case 'event_poll':
            // Host poll for Yes/Maybe invitees. Email links to the tokenized
            // answer page; SMS/WhatsApp present Q1 for reply-by-number (state
            // seeded below) with the link as fallback.
            require_once __DIR__ . '/_polls.php';
            $pollId = (int)($payload['poll_id'] ?? 0);
            $recId  = (int)($payload['recipient_id'] ?? 0);
            $poll = $pollId > 0 ? poll_load($db, $pollId) : null;
            $recRow = null;
            if ($recId > 0) {
                $rq = $db->prepare('SELECT * FROM poll_recipients WHERE id = ? AND poll_id = ?');
                $rq->execute([$recId, $pollId]);
                $recRow = $rq->fetch();
                $rq->closeCursor();
            }
            if (!$poll || !$recRow || $poll['status'] !== 'open' || empty($poll['questions'])) {
                return true; // poll deleted/closed before delivery — treat as handled
            }
            $site    = get_setting('site_name', 'Game Night');
            $pollUrl = poll_link_for_recipient($recRow);
            $qCount  = count($poll['questions']);
            $subject = 'Poll: ' . $poll['title'] . ' - ' . $title;

            // Email: intro + question list + button to the answer page.
            $qList = '';
            foreach ($poll['questions'] as $q) {
                $qList .= '<li>' . htmlspecialchars($q['question']) . '</li>';
            }
            $htmlBody = '<p>You\'re invited to answer a quick poll for <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start) . ':</p>'
                      . '<p style="font-weight:700;margin:.75rem 0 .25rem">' . htmlspecialchars($poll['title']) . '</p>'
                      . '<ul style="color:#475569">' . $qList . '</ul>'
                      . '<p style="margin-top:1.25rem"><a href="' . htmlspecialchars($pollUrl) . '" style="display:inline-block;padding:.55rem 1.4rem;border-radius:7px;text-decoration:none;font-weight:600;background:#2563eb;color:#fff">Answer the poll</a></p>'
                      . '<p style="color:#64748b;font-size:.8rem">Answers show as counts only — nobody sees who picked what.</p>';

            // SMS/WhatsApp: poll header + Q1 with numbered options + link fallback.
            $smsBody = _sms_blocks(
                [($host !== '' ? "$host has a poll for:" : 'A poll for:'), $title],
                [$poll['title'] . ($qCount > 1 ? " ($qCount questions)" : '')],
                [poll_question_text($poll, 0)],
                ["Or vote online: $pollUrl"]);
            $hostNamed = $host !== '';
            $waBody  = $smsBody;

            // Seed the reply-by-number conversation when this recipient can
            // actually text back (has a phone and an SMS/WhatsApp channel).
            $pc = $user['preferred_contact'] ?? 'email';
            if (!empty($user['phone']) && in_array($pc, ['sms', 'whatsapp', 'both'], true)) {
                poll_start_conversation($db, (string)$user['phone'], (int)$recRow['id']);
            }
            break;

        case 'event_comment':
            // A member commented on the event page. Fetch the comment fresh so a
            // deletion or edit between queue and send is honored.
            $cid = (int)($payload['comment_id'] ?? 0);
            $cm = null;
            if ($cid > 0) {
                $cs = $db->prepare('SELECT c.body, c.attachment, u.username AS commenter FROM comments c JOIN users u ON u.id = c.user_id WHERE c.id = ?');
                $cs->execute([$cid]);
                $cm = $cs->fetch();
                $cs->closeCursor();
            }
            if (!$cm) return true; // comment deleted before delivery — treat as handled
            $site      = get_setting('site_name', 'Game Night');
            $commenter = ($cm['commenter'] ?? '') !== '' ? $cm['commenter'] : (string)($payload['commenter'] ?? 'Someone');
            $commenter = event_guest_name_text((string)$commenter, event_league_names($db, (int)($event['id'] ?? 0)));   // the league's name (issue 210)
            $body      = trim((string)$cm['body']);
            // A picture with no words still needs a line in the notice.
            if ($body === '' && ($np = count(attachment_list($cm['attachment'] ?? null))) > 0) $body = '📷 ' . ($np === 1 ? 'Picture' : $np . ' pictures');
            // Plain ASCII truncation marker to stay GSM-7 on the SMS channel.
            $snippet   = mb_substr($body, 0, 120) . (mb_strlen($body) > 120 ? '...' : '');
            $subject  = "$commenter commented on \"$title\"";
            $smsBody  = _sms_blocks(["$commenter commented on:", $title], ['"' . $snippet . '"'], ["View: $url"]);
            $htmlBody = '<p><strong>' . htmlspecialchars($commenter) . '</strong> commented on <strong>' . htmlspecialchars($title) . '</strong> (' . htmlspecialchars($when) . '):</p>'
                      . '<blockquote style="margin:.75rem 0;padding:.5rem .9rem;border-left:3px solid #cbd5e1;color:#475569">' . nl2br(htmlspecialchars($body)) . '</blockquote>'
                      . '<p style="margin-top:1rem"><a href="' . htmlspecialchars($url) . '" style="display:inline-block;padding:.5rem 1.2rem;border-radius:6px;text-decoration:none;font-weight:600;background:#2563eb;color:#fff">View event</a></p>';
            $waBody   = $commenter . ' commented on "' . $title . '"' . "\n\n" . $body . "\n\n" . $url;
            break;

        case 'waitlist_promoted':
            // Tokenized link: waitlisted players can be walk-ins with no account,
            // and the token event page doubles as their RSVP surface.
            $rsvp_token = _invitee_rsvp_token($db, $event_id, $username);
            $event_link = $rsvp_token !== '' ? ($site_url . '/event.php?token=' . urlencode($rsvp_token)) : $url;
            $subject = "A seat opened up: $title";
            $smsBody = _sms_blocks([($host !== '' ? "Good news from $host: a seat opened up. You're in!" : "A seat opened up. You're in!"), $title], [$whenLine, $locLine], ["Details: $event_link"]);
            $hostNamed = $host !== '';
            $htmlBody = '<p>Good news — a seat has opened up for <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($start) . '. You are now approved.</p>'
                      . '<p style="margin-top:1rem"><a href="' . htmlspecialchars($event_link) . '">View event &amp; RSVP</a></p>';
            break;

        case 'rsvp_deadline_demoted':
            // "You can still RSVP" previously came with no link at all; the token
            // page shows their waitlist status honestly and takes an RSVP.
            $rsvp_token = _invitee_rsvp_token($db, $event_id, $username);
            $event_link = $rsvp_token !== '' ? ($site_url . '/event.php?token=' . urlencode($rsvp_token)) : $url;
            $subject = "Moved to waitlist: $title";
            $smsBody = _sms_blocks(
                [($host !== '' ? "You didn't answer $host's invitation in time, so you're now on the waiting list for:" : "You didn't RSVP in time, so you're now on the waiting list for:"), $title],
                [$whenLine],
                ['Still want in? Use the link below.', "RSVP: $event_link"]);
            $hostNamed = $host !== '';
            $htmlBody = '<p>The RSVP deadline for <strong>' . htmlspecialchars($title) . '</strong> passed without a response, so you have been moved to the waitlist. You can still RSVP if a seat opens up.</p>'
                      . '<p style="margin-top:1rem"><a href="' . htmlspecialchars($event_link) . '">View event &amp; RSVP</a></p>';
            break;

        case 'poker_approved':
            $table = $payload['table'] ?? null;
            $seat  = $payload['seat'] ?? null;
            $seatLabel = ($table && $seat) ? " Table $table, Seat $seat." : '';
            // The guest's own event link carries the address, which a guest who
            // came in through a shared link has not seen before approval.
            $rsvp_token = _invitee_rsvp_token($db, $event_id, $username);
            $event_link = $rsvp_token !== '' ? ($site_url . '/event.php?token=' . urlencode($rsvp_token)) : $url;
            $subject = "Approved for $title";
            $smsBody = _sms_blocks([($host !== '' ? "$host approved you for:" : "You're approved for:"), $title], [$whenLine, ($table && $seat) ? "Seat: Table $table, Seat $seat" : '', $locLine], ["Details: $event_link"]);
            $hostNamed = $host !== '';
            $htmlBody = '<p>You have been approved for <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($when) . '.' . htmlspecialchars($seatLabel) . '</p>'
                      . $locHtml
                      . '<p style="margin-top:1rem"><a href="' . htmlspecialchars($event_link) . '" style="display:inline-block;padding:.5rem 1.5rem;border-radius:6px;text-decoration:none;font-weight:600;background:#2563eb;color:#fff">Event Details</a></p>';
            break;

        case 'joined_event':
            // Confirmation for someone who put themselves on the list through
            // the host's shared invite link and was let straight in.
            $rsvp_token = _invitee_rsvp_token($db, $event_id, $username);
            $event_link = $rsvp_token !== '' ? ($site_url . '/event.php?token=' . urlencode($rsvp_token)) : $url;
            $subject = "You're on the list: $title ($when)";
            $smsBody = _sms_blocks([($host !== '' ? "You're on $host's list for:" : "You're on the list for:"), $title], [$whenLine, $locLine], ["Details: $event_link"]);
            $hostNamed = $host !== '';
            $htmlBody = '<p>Hi ' . htmlspecialchars($user['username']) . ',</p>'
                      . '<p>You are on the list for <strong>' . htmlspecialchars($title) . '</strong> on ' . htmlspecialchars($when) . '.</p>'
                      . $locHtml
                      . '<p style="margin-top:1rem"><a href="' . htmlspecialchars($event_link) . '" style="display:inline-block;padding:.5rem 1.5rem;border-radius:6px;text-decoration:none;font-weight:600;background:#2563eb;color:#fff">Event Details</a></p>';
            if ($rsvp_token !== '') {
                $ics_url = $site_url . '/ics.php?token=' . urlencode($rsvp_token);
                $htmlBody .= '<p style="font-size:.85rem;color:#64748b">&#128197; Add to calendar: '
                           . '<a href="' . htmlspecialchars($ics_url) . '">Apple / Outlook</a>'
                           . ' &middot; <a href="' . htmlspecialchars($ics_url . '&google=1') . '">Google</a></p>';
            }
            break;

        default:
            return true; // unknown type — clear the row silently
    }

    // Muted category (registered users only): outbound channels skipped, but the
    // in-app inbox row (below) and the dedup marker are still written.
    $muted = !empty($user['id']) && !user_notify_pref_enabled($user, $type);

    $err = null;
    if (!$muted) {
        // Correlate every log row this send produces (email/SMS/WhatsApp, including
        // parked email retries) with the event, the recipient and the kind of
        // notification being sent.
        notif_log_context($event_id, $username, $type);
        require_once __DIR__ . '/sms.php';
        sms_sender_named($hostNamed);
        // A host's message or poll: note where sms_log stands, so the texts this
        // one send produced can be added to the host's usage (host_sends.texts).
        $hs_id = in_array($type, ['event_message', 'event_poll'], true) ? (int)($payload['host_send_id'] ?? 0) : 0;
        $hs_from = 0;
        if ($hs_id > 0) { try { $hs_from = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM sms_log')->fetchColumn(); } catch (Throwable $e) { $hs_id = 0; } }
        send_notification(
            $user['username'], $user['email'] ?? '', $user['phone'] ?? '',
            $user['preferred_contact'] ?? 'email',
            $subject, $smsBody, $htmlBody, $waBody, $attachments
        );
        sms_sender_named(false);
        notif_log_context(null, null);
        if ($hs_id > 0) {
            try {
                $tq = $db->prepare("SELECT COUNT(*) FROM sms_log WHERE id > ? AND direction = 'outbound' AND provider <> 'email' AND event_id = ? AND LOWER(username) = LOWER(?)");
                $tq->execute([$hs_from, $event_id, $username]);
                $tn = (int)$tq->fetchColumn();
                $tq->closeCursor();
                if ($tn > 0) $db->prepare('UPDATE host_sends SET texts = texts + ? WHERE id = ?')->execute([$tn, $hs_id]);
            } catch (Throwable $e) { /* usage counting never blocks delivery */ }
        }

        // Determine the per-channel outcome once for the decisions below.
        $err = get_last_notification_error();
        $prefContact = strtolower($user['preferred_contact'] ?? 'email');

        // A WhatsApp-only notification that failed (e.g. WAHA session down) is safely
        // retryable: for a 'whatsapp' user no other channel was attempted, so re-attempting
        // re-sends nothing that already succeeded. Skip the dedup marker and return false so
        // cron_drain releases the row for retry (capped at attempts<3) once the session
        // recovers — this is the one case where NOT recording delivery is correct. (Rate-limit
        // errors fall through to the pause path below instead of hot-looping.)
        if ($err !== null && $prefContact === 'whatsapp'
            && strpos($err, 'whatsapp:') !== false && !looks_like_rate_limit($err)) {
            error_log("[GameNight] WhatsApp send failed (will retry) event=$event_id user=$username type=$type: $err");
            return false;
        }
    }

    // In-app inbox: one durable row per notification for registered recipients.
    // Placed after the WhatsApp-retry early return so retried rows don't
    // duplicate their history entry; muted categories still land here.
    if (!empty($user['id'])) {
        try {
            $db->prepare('INSERT INTO user_notifications (user_id, event_id, notify_type, subject, body, link) VALUES (?, ?, ?, ?, ?, ?)')
               ->execute([(int)$user['id'], $event_id, $type, $subject, mb_substr($smsBody, 0, 500), '/event.php?id=' . $event_id]);
        } catch (Throwable $e) { /* inbox is best-effort; never block delivery */ }
        // Browser push rides the inbox write (see notify_user_direct).
        try {
            require_once __DIR__ . '/webpush.php';
            webpush_notify_user($db, (int)$user['id'], $subject, $smsBody, '/event.php?id=' . $event_id);
        } catch (Throwable $e) { /* best-effort */ }
    }

    // Mark as sent IMMEDIATELY after send_notification returns, regardless of per-channel
    // errors. Rationale: if a user is on 'both' and SMS fails but email succeeded, we must
    // NOT re-send the email on the next retry. The dedup row prevents that re-delivery.
    $db->prepare(
        "INSERT OR IGNORE INTO event_notifications_sent (event_id, occurrence_date, user_identifier, notification_type, sent_at)
         VALUES (?, ?, ?, ?, ?)"
    )->execute([
        $event_id,
        $occ_key,
        strtolower($username),
        $type_tag,
        date('Y-m-d H:i:s'),
    ]);

    // Surface provider-level errors. Rate limits trigger a pause. Other errors are logged
    // (not thrown) now that we've recorded the dedup marker — retrying the whole row
    // would re-send the email that already succeeded.
    if ($err !== null) {
        error_log("[GameNight] Notification partial failure for event=$event_id user=$username type=$type: $err");
        if (looks_like_rate_limit($err)) {
            pause_drain_on_rate_limit();
        }
    }

    return true;
}

/**
 * Pretty label for a reminder offset in minutes.
 */
function _format_offset_label(int $minutes): string {
    if ($minutes >= 10080 && $minutes % 10080 === 0) {
        $n = $minutes / 10080;
        return $n === 1 ? '1 week' : "$n weeks";
    }
    if ($minutes >= 1440 && $minutes % 1440 === 0) {
        $n = $minutes / 1440;
        return $n === 1 ? '1 day' : "$n days";
    }
    if ($minutes >= 60 && $minutes % 60 === 0) {
        $n = $minutes / 60;
        return $n === 1 ? '1 hour' : "$n hours";
    }
    return "$minutes min";
}
