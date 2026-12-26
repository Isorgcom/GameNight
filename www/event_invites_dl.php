<?php
/**
 * Admin-only JSON endpoint: returns current invite list for an event.
 * Used by the calendar page to poll for live RSVP updates.
 *
 * GET /event_invites_dl.php?eid=123
 */
require_once __DIR__ . '/auth.php';

require_login();
$current = current_user();
$isAdmin = $current && $current['role'] === 'admin';

$eid = (int)($_GET['eid'] ?? 0);
if ($eid <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false]);
    exit;
}

$db   = get_db();

// Verify user has access to this event (owner, event-manager, league owner/manager, or admin)
$evStmt = $db->prepare('SELECT created_by, league_id FROM events WHERE id = ?');
$evStmt->execute([$eid]);
$ev = $evStmt->fetch();
$evStmt->closeCursor();
if (!$ev) { http_response_code(404); echo json_encode(['ok' => false]); exit; }
// Owner, per-event manager (by account id), league owner/manager, or admin:
// the one rule in can_manage_event().
if (!can_manage_event($db, $eid, (int)$current['id'], $isAdmin, 'any')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Access denied']);
    exit;
}

$stmt = $db->prepare(
    "SELECT event_invites.id AS invite_id, event_invites.username, event_invites.phone, event_invites.email, rsvp, rsvp_note, occurrence_date, approval_status, sort_order, event_role, join_source, invite_wave,
            (u.id IS NOT NULL) AS acct, (COALESCE(u.email, '') <> '') AS acct_email, (COALESCE(u.phone, '') <> '') AS acct_phone,
            (SELECT 1 FROM event_notifications_sent ens
             WHERE ens.event_id = event_invites.event_id AND ens.notification_type = 'invite'
               AND ens.occurrence_date = '' AND ens.user_identifier = LOWER(event_invites.username)
             LIMIT 1) AS invite_sent
     FROM event_invites
     LEFT JOIN users u ON u.id = event_invites.user_id
     WHERE event_id = ?
     ORDER BY COALESCE(sort_order, 999999), event_invites.id"
);
$stmt->execute([$eid]);

// Per-recipient delivery outcome for this event's invites/nudges, combining:
//  - queue state (waiting / dead after retries) from pending_notifications
//  - the latest correlated provider log row (sent / failed / parked-for-retry).
// Log correlation exists only for notifications sent after the event_id/username
// columns were added; older sends simply have no delivery info (state null).
// The last time each guest changed from one answer to another (event_rsvp_log).
$rsvp_was = [];
$rw = $db->prepare("SELECT LOWER(username) AS u, old_rsvp, new_rsvp FROM event_rsvp_log
                    WHERE event_id = ? AND old_rsvp IS NOT NULL AND new_rsvp IS NOT NULL AND old_rsvp <> new_rsvp ORDER BY id");
$rw->execute([$eid]);
foreach ($rw->fetchAll(PDO::FETCH_ASSOC) as $r) $rsvp_was[$r['u']] = ['old' => (string)$r['old_rsvp'], 'new' => (string)$r['new_rsvp']];

// Who has anything on the History page: an answer on record, or a message to or from them.
$has_hist = [];
$hh = $db->prepare("SELECT LOWER(username) FROM event_rsvp_log WHERE event_id = ?
                    UNION SELECT LOWER(username) FROM sms_log WHERE event_id = ? AND COALESCE(username, '') <> ''");
$hh->execute([$eid, $eid]);
foreach ($hh->fetchAll(PDO::FETCH_COLUMN) as $hu) $has_hist[(string)$hu] = true;

$q_state = [];
$qs = $db->prepare(
    "SELECT LOWER(username) AS u,
            SUM(CASE WHEN attempted_at IS NULL AND attempts < 3 THEN 1 ELSE 0 END) AS waiting,
            SUM(CASE WHEN attempted_at IS NULL AND attempts >= 3 THEN 1 ELSE 0 END) AS dead,
            MAX(attempted_at) AS last_attempt
     FROM pending_notifications
     WHERE event_id = ? AND notify_type IN ('invite', 'rsvp_nudge')
     GROUP BY LOWER(username)"
);
$qs->execute([$eid]);
foreach ($qs->fetchAll() as $r) $q_state[$r['u']] = $r;

$log_state = [];
$ls = $db->prepare(
    "SELECT LOWER(username) AS u, status, error, provider, MAX(id) AS mid
     FROM sms_log
     WHERE event_id = ? AND direction = 'outbound' AND username IS NOT NULL
     GROUP BY LOWER(username)"
);
$ls->execute([$eid]);
foreach ($ls->fetchAll() as $r) $log_state[$r['u']] = $r;

// Guests the site cannot text because their number replied STOP (_sms_optout.php).
require_once __DIR__ . '/_sms_optout.php';
$texts_stopped = sms_optout_names_on_event($db, $eid);

function _invite_delivery(?array $q, ?array $l): array {
    // A fresh queue row (e.g. after Retry) outranks an old dead one.
    if ($q && (int)$q['waiting'] > 0) {
        return ['state' => 'sending', 'error' => null];
    }
    if ($q && (int)$q['dead'] > 0) {
        return ['state' => 'failed', 'error' => $l['error'] ?? 'Gave up after retries'];
    }
    // Dispatched within the last two minutes and nothing logged yet: the send
    // is in flight. Without this the event page called a just-saved event's
    // invitations "not sent" and offered to send them again, for the few
    // seconds between the save and the provider's answer, which is exactly
    // when the host is reading the page.
    if ($q && !$l && !empty($q['last_attempt']) && (time() - strtotime($q['last_attempt'] . ' UTC')) < 120) {
        return ['state' => 'sending', 'error' => null];
    }
    if ($l) {
        if ($l['status'] === 'failed') return ['state' => 'failed', 'error' => $l['error'] ?: 'Provider error'];
        if ($l['status'] === 'queued') return ['state' => 'sending', 'error' => null]; // parked in email retry queue
        if ($l['status'] === 'sent')   return ['state' => 'delivered', 'error' => null];
    }
    return ['state' => null, 'error' => null]; // no correlated info (pre-tracking sends)
}

$base = [];
$occ  = [];
$place = 0;   // the waiting list, in the order the seats will be given
foreach ($stmt->fetchAll() as $inv) {
    if ($inv['occurrence_date'] === null) {
        $u = strtolower($inv['username']);
        $delivery = _invite_delivery($q_state[$u] ?? null, $log_state[$u] ?? null);
        // A guest who replied STOP: the page says so in its own words. A text
        // held back for that reason is not a delivery failure to retry.
        $stop      = isset($texts_stopped[$u]);
        $can_email = $inv['acct'] ? (bool)$inv['acct_email'] : trim((string)($inv['email'] ?? '')) !== '';
        if ($stop && $delivery['state'] === 'failed' && (($log_state[$u]['provider'] ?? '') !== 'email')) {
            $delivery = ['state' => 'stopped', 'error' => null];
        }
        $row = ['texts_stopped' => $stop, 'can_email' => $can_email,
                'username' => $inv['username'], 'rsvp' => $inv['rsvp'], 'approval_status' => $inv['approval_status'], 'sort_order' => $inv['sort_order'], 'event_role' => $inv['event_role'] ?? 'invitee', 'sent' => !empty($inv['invite_sent']) || !empty($inv['join_source']), 'via' => (string)($inv['join_source'] ?? ''), 'phone' => $inv['phone'] ?? '', 'email' => $inv['email'] ?? '', 'has_account' => (bool)$inv['acct'],
                // A guest with an account is reached through it (v1.35.0): reachable
                // when the account has an email or a phone, though the row holds neither.
                'no_contact' => (trim((string)($inv['phone'] ?? '')) === '' && trim((string)($inv['email'] ?? '')) === ''
                                 && !($inv['acct'] && ($inv['acct_email'] || $inv['acct_phone']))), 'delivery' => $delivery['state'], 'delivery_error' => $delivery['error']];
        // Which wave of invitations the guest is in, and a waiting guest's
        // place in line (the rows come in list order, the order seats go in).
        $row['wave']  = max(1, (int)($inv['invite_wave'] ?? 1));
        $row['place'] = ($inv['approval_status'] ?? '') === 'waitlisted' ? ++$place : null;
        // What the guest wrote with their answer (issue 211); this endpoint is hosts only.
        $row['rsvp_note'] = ($inv['rsvp_note'] ?? '') !== '' ? (string)$inv['rsvp_note'] : null;
        // The answer they gave before this one, when they changed it.
        $was = $rsvp_was[$u] ?? null;
        $row['has_history'] = isset($has_hist[$u]);
        $row['rsvp_was'] = $was && $was['new'] === (string)($inv['rsvp'] ?? '') ? $was['old'] : null;
        $base[] = $row;
    } else {
        $occ[$inv['occurrence_date']][] = ['username' => $inv['username'], 'rsvp' => $inv['rsvp'], 'approval_status' => $inv['approval_status']];
    }
}

// Live invite delivery status: invites for this event still waiting in the
// queue, already dispatched, or dead after exhausting retries. The modal polls
// this, so the host sees "sending…" progress instead of guessing whether the
// send button worked. (Failed = attempts exhausted; row ages out after 7 days.)
$q = $db->prepare(
    "SELECT
        SUM(CASE WHEN attempted_at IS NULL AND attempts < 3 THEN 1 ELSE 0 END)  AS pending,
        SUM(CASE WHEN attempted_at IS NOT NULL THEN 1 ELSE 0 END)               AS dispatched,
        SUM(CASE WHEN attempted_at IS NULL AND attempts >= 3 THEN 1 ELSE 0 END) AS failed
     FROM pending_notifications
     WHERE event_id = ? AND notify_type IN ('invite', 'rsvp_nudge')"
);
$q->execute([$eid]);
$qr = $q->fetch() ?: [];
$q->closeCursor();
$invite_queue = [
    'pending'    => (int)($qr['pending'] ?? 0),
    'dispatched' => (int)($qr['dispatched'] ?? 0),
    'failed'     => (int)($qr['failed'] ?? 0),
];

// Seating and the later waves of invitations: how many people each holds,
// whether it has gone out, its timer (in the host's own timezone, as a label
// and as the value a datetime-local field takes).
require_once __DIR__ . '/svc/waves.php';
$wstate = event_waves_state($db, $eid);
$vtz = new DateTimeZone(display_timezone((int)$current['id']));
$fmt = function (?string $iso) use ($vtz): array {
    if (!$iso) return ['label' => null, 'input' => null];
    try {
        $d = (new DateTime($iso))->setTimezone($vtz);
        return ['label' => $d->format('D, M j') . ' at ' . $d->format('g:i A'), 'input' => $d->format('Y-m-d\TH:i')];
    } catch (Throwable $x) { return ['label' => null, 'input' => null]; }
};
foreach ($wstate['waves'] as &$w) {
    $t = $fmt($w['send_at']);    $w['send_at_label'] = $t['label']; $w['send_at_input'] = $t['input'];
    $t = $fmt($w['skipped_at']); $w['skipped_label'] = $t['label'];
}
unset($w);
// The first invitations' timer (issue 191), in the same shapes.
$t = $fmt($wstate['first']['send_at']);    $wstate['first']['send_at_label'] = $t['label']; $wstate['first']['send_at_input'] = $t['input'];
$t = $fmt($wstate['first']['skipped_at']); $wstate['first']['skipped_label'] = $t['label'];

header('Content-Type: application/json');
echo json_encode(['ok' => true, 'base' => $base, 'occ' => $occ, 'invite_queue' => $invite_queue, 'seating' => $wstate]);
