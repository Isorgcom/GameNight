<?php
/**
 * Tokenized RSVP endpoint — allows users to RSVP via email/SMS link without logging in.
 *
 * Usage: /rsvp.php?token=XXX&r=yes|no|maybe
 *
 * GET renders a confirmation form. POST applies the RSVP. This split exists because
 * SMS provider URL safety scanners and link-preview crawlers hit every URL in a
 * message body within seconds of delivery — a 1-click GET-that-writes lets those
 * crawlers silently flip an invitee's RSVP before the human ever opens the message.
 * Confirmation-on-POST keeps the link safe from background fetches.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/version.php';

$token      = trim($_REQUEST['token'] ?? '');
$rsvp       = strtolower(trim($_REQUEST['r'] ?? ''));
$allowMaybe = get_setting('allow_maybe_rsvp', '1') === '1';
$valid       = array_merge(['yes', 'no'], $allowMaybe ? ['maybe'] : []);

$site_name = get_setting('site_name', 'Game Night');

if ($token === '' || !in_array($rsvp, $valid, true)) {
    http_response_code(400);
    show_page('Invalid Link', 'This RSVP link is invalid or incomplete.', 'error');
    exit;
}

$db   = get_db();
$stmt = $db->prepare('SELECT ei.id, ei.event_id, ei.username, ei.user_id, ei.rsvp, ei.rsvp_note, ei.approval_status, ei.rsvp_token_flips, e.title, e.description, e.start_date, e.start_time, e.end_time, e.hide_guest_list, e.guest_list_public, e.created_by, e.cancelled_at, e.is_poker
                       FROM event_invites ei
                       JOIN events e ON e.id = ei.event_id
                       WHERE ei.rsvp_token = ?');
$stmt->execute([$token]);
$invite = $stmt->fetch();
$stmt->closeCursor();

// Held for a later wave: no invitation has gone out, so the link answers as a
// dead one and says nothing about the event, cancelled or not.
if (!$invite || (string)($invite['approval_status'] ?? '') === 'held') {
    show_page('Link Expired', 'This RSVP link is no longer valid. The event may have been updated.', 'error');
    exit;
}

// A cancelled event takes no RSVPs.
if (!empty($invite['cancelled_at'])) {
    show_page('Event cancelled',
        '<strong>' . htmlspecialchars($invite['title']) . '</strong> was cancelled by the host, so there is nothing to answer.',
        'error');
    exit;
}

// Where this guest stands decides whether the link takes an answer.
$inviteStatus = (string)(($invite['approval_status'] ?? '') !== '' ? $invite['approval_status'] : 'approved');
$seatCap      = event_capacity($db, (int)$invite['event_id']);
$firstYes     = $seatCap['mode'] === 'first_yes';
// On the waiting list by list position: there is no seat to answer for yet.
// (In first-to-say-yes seating a waiting guest already said Yes and may still
// change that, so the link works for them.)
if ($inviteStatus === 'waitlisted' && !$firstYes) {
    $place = event_seat_place($db, (int)$invite['id']);
    show_page('On the waiting list',
        "You're on the waiting list for <strong>" . htmlspecialchars($invite['title']) . '</strong>'
        . ($place ? ' (number ' . (int)$place . ')' : '') . ". We'll tell you if a seat opens up.",
        'error');
    exit;
}
// Not approved yet, or denied.
if ($inviteStatus !== 'approved' && $inviteStatus !== 'waitlisted') {
    show_page('Awaiting Approval',
        'Your spot for <strong>' . htmlspecialchars($invite['title']) . '</strong> is waiting for the host to approve. You will receive another notification when you have been approved.',
        'error');
    exit;
}
// First to say yes: would a Yes right now get a seat, wait, or be turned away?
$isSeated  = $inviteStatus === 'approved' && ($invite['rsvp'] ?? '') === 'yes';
$yesIsFull = $firstYes && $rsvp === 'yes' && !$isSeated && $inviteStatus === 'approved'
          && $seatCap['capacity'] > 0 && $seatCap['filled'] >= $seatCap['capacity'];

$flipsSoFar   = (int)($invite['rsvp_token_flips'] ?? 0);
$rsvp_changed = ($invite['rsvp'] ?? '') !== $rsvp;
$label        = ucfirst($rsvp);
$date_str     = $invite['start_date'] . ($invite['start_time'] ? ' at ' . date('g:i A', strtotime($invite['start_time'])) : '');

// The invitee's account, if any, is the invite row's own link (user_id); the
// name is never resolved to whoever owns it now.

// ── GET: render confirmation form (no state change) ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($rsvp_changed && $flipsSoFar >= MAX_RSVP_TOKEN_FLIPS) {
        show_page('Link Exhausted',
            'This RSVP link has been used too many times. Please <a href="/login.php?redirect=' . urlencode('/event.php?id=' . (int)$invite['event_id']) . '">sign in</a> to change your RSVP for <strong>' . htmlspecialchars($invite['title']) . '</strong>.',
            'error');
        exit;
    }

    $csrf      = csrf_token();
    $alreadySet = !$rsvp_changed;
    $heading   = $alreadySet ? 'Confirm RSVP: ' . $label : 'Confirm Your RSVP';

    // Event details so the invitee can read what they're responding to before committing.
    // Logged-in viewers see it in THEIR timezone; logged-out RSVP-link viewers (no
    // account tz) see it in the event creator's timezone. Labeled either way.
    $_cu         = current_user();
    $_tz_uid     = !empty($_cu['id']) ? (int)$_cu['id'] : ((int)($invite['created_by'] ?? 0) ?: null);
    $_evt        = event_public_time_labels($invite['start_date'], $invite['start_time'] ?? null, $invite['end_time'] ?? null, $_tz_uid);
    $pretty_date = $_evt['date_lbl'];
    $pretty_time = $_evt['time_lbl'];

    // Who's coming: approved base invitees only (names, no contact info), and
    // only what guest_list_view_for_link() lets a visitor to this link see.
    $listView = guest_list_view_for_link($db, $invite, (int)$invite['event_id'], $_cu);
    $attStmt = $db->prepare("SELECT username, rsvp FROM event_invites
                             WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'approved'
                             ORDER BY COALESCE(sort_order, 999999), username");
    $attStmt->execute([(int)$invite['event_id']]);
    $going = []; $maybeList = [];
    // The names the event's league shows (issue 210).
    $lgNames = event_league_names($db, (int)$invite['event_id']);
    foreach ($attStmt->fetchAll() as $a) {
        $r  = strtolower((string)($a['rsvp'] ?? ''));
        $nm = $listView === 'short' ? public_short_name(event_guest_name_text((string)$a['username'], $lgNames, true))
                                    : event_guest_name_text((string)$a['username'], $lgNames);
        if ($r === 'yes')   $going[]     = $nm;
        if ($r === 'maybe') $maybeList[] = $nm;
    }
    $names_block = function(string $lbl, array $names, string $color): string {
        if (empty($names)) return '';
        $out  = '<div style="margin-top:.85rem"><div style="font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:' . $color . ';margin-bottom:.3rem">'
              . htmlspecialchars($lbl) . ' (' . count($names) . ')</div><div style="display:flex;flex-wrap:wrap;gap:.3rem;justify-content:center">';
        foreach ($names as $n) {
            $out .= '<span style="font-size:.82rem;color:var(--fg-334155, #334155);background:var(--bg-f1f5f9, #f1f5f9);border-radius:999px;padding:.18rem .65rem">' . htmlspecialchars($n) . '</span>';
        }
        return $out . '</div></div>';
    };

    $body  = '<div style="text-align:left;background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:10px;padding:1rem 1.1rem;margin-bottom:1.25rem">';
    $body .= '<div style="font-size:1.05rem;font-weight:800;color:var(--fg-1e293b, #1e293b);margin-bottom:.3rem">' . htmlspecialchars($invite['title']) . '</div>';
    $body .= '<div style="font-size:.9rem;color:var(--fg-475569, #475569)">' . htmlspecialchars($pretty_date) . '</div>';
    if ($pretty_time !== '') $body .= '<div style="font-size:.9rem;color:var(--fg-475569, #475569)">' . $pretty_time . '</div>';
    // Seats still open, the line the invite link and the personal link show.
    $seatsLbl = event_seats_label($seatCap, (int)($invite['is_poker'] ?? 0) === 1);
    if ($seatsLbl) {
        $body .= '<div style="display:inline-block;margin-top:.5rem;font-size:.85rem;font-weight:600;border-radius:8px;padding:.3rem .65rem;'
               . ($seatsLbl['full']
                    ? 'background:var(--bg-fffbeb, #fffbeb);color:var(--fg-92400e, #92400e);border:1px solid #f59e0b'
                    : 'background:var(--bg-f0fdf4, #f0fdf4);color:var(--fg-166534, #166534)')
               . '">' . htmlspecialchars($seatsLbl['text']) . '</div>';
        // First to say yes: an invitation is not a seat, so say how seats go.
        if ($firstYes) {
            $body .= '<div style="margin-top:.35rem;font-size:.82rem;color:var(--fg-64748b, #64748b)">Seats go to the first to say yes.</div>';
        }
    }
    if (!empty($invite['description'])) {
        $body .= '<div style="margin-top:.7rem;font-size:.9rem;color:var(--fg-334155, #334155);line-height:1.5">' . nl2br(htmlspecialchars($invite['description'])) . '</div>';
    }
    if ($listView !== 'count') {
        $body .= $names_block('Going', $going, '#16a34a');
        $body .= $names_block('Maybe', $maybeList, '#d97706');
    }
    $body .= '</div>';

    // Where a waiting guest stands, and what a Yes to a full event will do,
    // said before the button and not after it.
    $amber = 'text-align:left;background:var(--bg-fffbeb, #fffbeb);color:var(--fg-92400e, #92400e);border:1px solid #f59e0b;border-radius:8px;padding:.6rem .8rem;margin-bottom:1rem;font-size:.92rem';
    if ($inviteStatus === 'waitlisted') {
        $place = event_seat_place($db, (int)$invite['id']);
        $body .= '<div style="' . $amber . '">You said yes after it filled, so you are on the waiting list'
               . ($place ? ' (number ' . (int)$place . ')' : '') . ". We'll tell you if a seat opens up."
               . ($rsvp === 'yes' ? '' : ' Confirming below takes you off the waiting list.') . '</div>';
    } elseif ($yesIsFull && !$seatCap['waitlist']) {
        $body .= '<div style="' . $amber . "\">Sorry, it's full. Every seat has been taken.</div>";
        $body .= '<p style="margin-top:1rem"><a href="/event.php?token=' . urlencode($token) . '" style="color:var(--fg-64748b, #64748b);text-decoration:none;font-size:.875rem">Back to the event</a></p>';
        show_page("It's full", $body, 'error');
        exit;
    } elseif ($yesIsFull) {
        $body .= '<div style="' . $amber . "\">It's full. Say yes and you go on the waiting list, in the order answers come in. We'll tell you if a seat opens up.</div>";
    }

    $body     .= '<p>RSVP for this event as <strong>' . $label . '</strong>?</p>';
    $btnColor  = $rsvp === 'yes' ? '#16a34a' : ($rsvp === 'no' ? '#dc2626' : '#d97706');
    $body     .= '<form method="post" action="/rsvp.php" style="margin-top:1.5rem">'
              . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf) . '">'
              . '<input type="hidden" name="token" value="' . htmlspecialchars($token) . '">'
              . '<input type="hidden" name="r" value="' . htmlspecialchars($rsvp) . '">'
              // A word for the host with the answer (issue 211). Kept in the
              // box while the answer stays the same, so it can be changed.
              . '<label for="rsvpNote" style="display:block;text-align:left;font-size:.85rem;font-weight:600;color:var(--fg-334155, #334155);margin-bottom:.3rem">'
              . ($rsvp === 'no' ? "Let the host know why you can't make it" : 'Add a note for the host') . ' <span style="font-weight:400;color:var(--fg-64748b, #64748b)">(optional)</span></label>'
              . '<textarea id="rsvpNote" name="note" maxlength="200" rows="2" style="width:100%;box-sizing:border-box;padding:.5rem .6rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font:inherit;font-size:.95rem;background:var(--bg-ffffff, #ffffff);color:var(--fg-1e293b, #1e293b);resize:vertical">'
              . htmlspecialchars($alreadySet ? (string)($invite['rsvp_note'] ?? '') : '', ENT_QUOTES | ENT_SUBSTITUTE) . '</textarea>'
              . '<div style="text-align:left;font-size:.8rem;color:var(--fg-64748b, #64748b);margin:.25rem 0 1rem">Only the host sees this.</div>'
              . '<button type="submit" style="display:inline-block;padding:.7rem 2rem;border:none;border-radius:6px;background:' . $btnColor . ';color:#fff;font-weight:600;font-size:1rem;cursor:pointer">Confirm ' . $label . '</button>'
              . '</form>'
              . '<p style="margin-top:1rem"><a href="/event.php?token=' . urlencode($token) . '" style="color:var(--fg-64748b, #64748b);text-decoration:none;font-size:.875rem">Cancel</a></p>';
    show_page($heading, $body, 'success');
    exit;
}

// ── POST: apply the RSVP ─────────────────────────────────────────────────────
// csrf_verify() reads $_SESSION but doesn't start the session itself, so we
// must do it explicitly here (the GET branch starts it via csrf_token()).
session_start_safe();
if (!csrf_verify()) {
    http_response_code(400);
    show_page('Session Expired', 'Please tap the link again to confirm your RSVP.', 'error');
    exit;
}

if ($rsvp_changed && $flipsSoFar >= MAX_RSVP_TOKEN_FLIPS) {
    show_page('Link Exhausted',
        'This RSVP link has been used too many times. Please <a href="/login.php?redirect=' . urlencode('/event.php?id=' . (int)$invite['event_id']) . '">sign in</a> to change your RSVP for <strong>' . htmlspecialchars($invite['title']) . '</strong>.',
        'error');
    exit;
}

// Record the answer. event_rsvp_record() decides the seat (and moves the next
// guest up when one is given back), inside one transaction.
$res = event_rsvp_record($db, (int)$invite['id'], $rsvp, ['note' => (string)($_POST['note'] ?? ''), 'via' => 'link']);
if (!$res['ok']) {
    show_page('Link Expired', 'This RSVP link is no longer valid. The event may have been updated.', 'error');
    exit;
}
if ($res['seat'] === 'full') {
    // The last seat went between the confirm screen and this press.
    show_page("It's full",
        "Sorry, every seat for <strong>" . htmlspecialchars($invite['title']) . '</strong> has been taken.'
        . '<p style="margin-top:1rem"><a href="/event.php?token=' . urlencode($token) . '" style="color:var(--fg-64748b, #64748b);text-decoration:none;font-size:.875rem">Back to the event</a></p>',
        'error');
    exit;
}
// Bump the flip counter only when the value actually changed.
if ($rsvp_changed) {
    $db->prepare('UPDATE event_invites SET rsvp_token_flips = rsvp_token_flips + 1 WHERE id = ?')
       ->execute([$invite['id']]);
}

// Log every flip via tokenized link, even for pending (non-account) invitees,
// so future audits can see who clicked what. user_id=0 is the convention used
// elsewhere in activity_log for unattributable rows (e.g. walkin_rsvp).
if ($rsvp_changed) {
    if (!empty($invite['user_id'])) {
        db_log_activity((int)$invite['user_id'], "Email RSVP $rsvp for event id: " . $invite['event_id']);
    } else {
        db_log_anon_activity("Email RSVP $rsvp for event id: " . $invite['event_id'] . " (pending invitee: " . $invite['username'] . ", invite_id: " . $invite['id'] . ")");
    }

    // Notify the event owner AND every per-event manager (not just the creator).
    require_once __DIR__ . '/_notifications.php';
    queue_rsvp_reply_notifications($db, (int)$invite['event_id'], null, $invite['username'], $invite['username'], $rsvp,
        $res['seat'] === 'waitlisted' ? 'waitlist' : null, ['place' => $res['place'], 'note' => $res['note']]);
} elseif ($res['note_changed']) {
    // The same answer with a new note: the hosts are told the note.
    require_once __DIR__ . '/_notifications.php';
    queue_rsvp_reply_notifications($db, (int)$invite['event_id'], null, $invite['username'], $invite['username'], $rsvp,
        $res['seat'] === 'waitlisted' ? 'waitlist' : null, ['place' => $res['place'], 'note' => $res['note']]);
}

// Land the invitee on the public event page (no login required). It shows the event
// details, who's coming, and lets them change their RSVP. The `just` param surfaces a
// one-line "your RSVP is set" confirmation banner there.
header('Location: /event.php?token=' . urlencode($token) . '&just=' . urlencode($rsvp));
exit;

// ── Render a simple branded page ────────────────────────────────────────────
function show_page(string $title, string $body, string $type): void {
    global $site_name;
    $color = $type === 'success' ? '#16a34a' : '#dc2626';
    // Tokens, not bare colours: the text below is a token that turns light in
    // dark mode, and on a fixed pale card it could not be read.
    $bg    = $type === 'success' ? 'var(--bg-f0fdf4, #f0fdf4)' : 'var(--bg-fef2f2, #fef2f2)';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?> — <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
</head>
<body style="display:flex;align-items:center;justify-content:center;min-height:100vh;min-height:100dvh;padding:1rem">
    <div style="max-width:480px;width:100%;text-align:center">
        <div style="background:<?= $bg ?>;border:2px solid <?= $color ?>;border-radius:12px;padding:2rem 1.5rem;margin-bottom:1.5rem">
            <h1 style="font-size:1.5rem;color:<?= $color ?>;margin:0 0 .75rem"><?= htmlspecialchars($title) ?></h1>
            <div style="font-size:1rem;color:var(--fg-334155, #334155);line-height:1.6"><?= $body ?></div>
        </div>
        <a href="/" style="color:var(--fg-2563eb, #2563eb);text-decoration:none;font-size:.9rem">Go to <?= htmlspecialchars($site_name) ?></a>
    </div>
</body>
</html>
<?php } ?>
