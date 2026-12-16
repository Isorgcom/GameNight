<?php
/**
 * Inbound SMS webhook — handles RSVP replies from users.
 *
 * Configure your SMS provider to POST to:
 *   https://yourdomain.com/sms_webhook.php
 *
 * Supported reply keywords: YES, NO, MAYBE
 * Looks up the user by phone number and updates their most recent pending invite.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/sms.php';

$provider = get_setting('sms_provider', 'twilio');

// ── Capture raw payload before any parsing (php://input can only be read once) ─
$raw_input  = file_get_contents('php://input');
$raw_post   = !empty($_POST) ? json_encode($_POST, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '';

// ── Ignore outbound delivery receipt events (e.g. Telnyx message.finalized) ──
if ($raw_input !== '') {
    $event_check = json_decode($raw_input, true);
    $event_type  = $event_check['data']['event_type'] ?? $event_check['event_type'] ?? $event_check['type'] ?? '';
    if ($event_type !== '' && $event_type !== 'message.received') {
        // Delivery receipt or other status event — acknowledge and stop
        http_response_code(200);
        exit;
    }
}

// ── Authenticate the inbound request ────────────────────────────────────────
// This endpoint is public and the sender's identity comes from a POST field, so
// an unauthenticated request can impersonate any member or host (RSVP changes,
// conversation injection, and the CANCEL / MSG host commands). A request must
// therefore prove it is legitimate by ONE of:
//   1. a valid provider signature — implemented for Surge, or
//   2. the shared webhook token, which works with any provider.
// Anything else is rejected. This used to fall through to full processing for
// any non-Surge provider, or when the Surge secret was simply left blank, and
// nothing anywhere reported that inbound was unauthenticated.
$webhook_verified = false;

// ── Verify webhook signature (Surge) ─────────────────────────────────────────
if ($provider === 'surge') {
    $secret = get_setting('sms_webhook_secret');
    // Fail closed: once a signing secret is configured, EVERY inbound request must
    // carry a fresh, valid signature. Previously this whole block was also gated on
    // the header being present, so an attacker could bypass verification simply by
    // omitting the Surge-Signature header and forge inbound SMS / host commands.
    if ($secret !== '') {
        $sigHeader = $_SERVER['HTTP_SURGE_SIGNATURE'] ?? '';
        // Parse t= and v1= from header
        $parts = [];
        foreach (explode(',', $sigHeader) as $part) {
            [$k, $v] = explode('=', $part, 2) + [1 => ''];
            $parts[$k] = $v;
        }
        $timestamp = $parts['t'] ?? '';
        $signature = $parts['v1'] ?? '';
        // Require a timestamp and signature, and reject anything older than 5 minutes.
        if ($timestamp === '' || $signature === '' || abs(time() - (int)$timestamp) > 300) {
            http_response_code(403);
            exit;
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $raw_input, $secret);
        if (!hash_equals($expected, $signature)) {
            http_response_code(403);
            exit;
        }
        $webhook_verified = true;   // signature checked out
    }
}

// ── Shared-secret fallback (any provider) ───────────────────────────────────
// Same pattern as cron.php and wa_webhook.php: a token on the webhook URL (or
// an X-Webhook-Token header). Fails closed — an unset token authenticates
// nobody, it does not wave everyone through.
if (!$webhook_verified) {
    $expected_token = (string)get_setting('sms_webhook_token', '');
    $provided_token = (string)($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? ($_GET['token'] ?? ''));
    if ($expected_token !== '' && $provided_token !== '' && hash_equals($expected_token, $provided_token)) {
        $webhook_verified = true;
    }
}

if (!$webhook_verified) {
    // Deliberately terse to the caller; the operator-facing explanation lives
    // in the SMS settings tab, which warns when the active provider has no
    // usable credential configured.
    http_response_code(403);
    exit;
}

// ── Parse inbound message from the provider ──────────────────────────────────
$from = '';
$body = '';
$raw  = '';

switch ($provider) {
    case 'twilio':
        // Twilio sends form-encoded POST
        $from = $_POST['From'] ?? '';
        $body = trim($_POST['Body'] ?? '');
        $raw  = $raw_post;
        break;
    case 'plivo':
        // Plivo sends form-encoded POST
        $from = $_POST['From'] ?? '';
        $body = trim($_POST['Text'] ?? '');
        $raw  = $raw_post;
        break;
    case 'telnyx':
        // Telnyx sends JSON POST
        $json = json_decode($raw_input, true);
        $payload = $json['data']['payload'] ?? [];
        $from = $payload['from']['phone_number'] ?? '';
        $body = trim($payload['text'] ?? '');
        $raw  = $raw_input;
        break;
    case 'vonage':
        // Vonage sends JSON or form-encoded depending on config
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_contains($contentType, 'json')) {
            $json = json_decode($raw_input, true);
            $from = $json['msisdn'] ?? '';
            $body = trim($json['text'] ?? '');
            $raw  = $raw_input;
        } else {
            $from = $_POST['msisdn'] ?? '';
            $body = trim($_POST['text'] ?? '');
            $raw  = $raw_post;
        }
        break;
    case 'surge':
        // Surge sends JSON with message.received event
        $json = json_decode($raw_input, true);
        $from = $json['data']['conversation']['contact']['phone_number'] ?? '';
        $body = trim($json['data']['body'] ?? '');
        $raw  = $raw_input;
        break;
}

// Normalize incoming phone number for lookup
$digits = preg_replace('/\D/', '', $from);
if (strlen($digits) === 11 && $digits[0] === '1') $digits = substr($digits, 1);

if (strlen($digits) !== 10 || $body === '') {
    // Respond with 200 to acknowledge receipt (prevent retries)
    http_response_code(200);
    respond_to_provider($provider, 'Sorry, we could not process your message.');
    exit;
}

// Cap what an inbound message can store. post_max_size is 22M, and both the
// body and the raw payload were persisted verbatim — a handful of oversized
// requests could fill the disk on a small host. A concatenated SMS tops out
// around 1600 characters; anything beyond that is not a real message.
if (mb_strlen($body) > 1600) $body = mb_substr($body, 0, 1600);
if (strlen($raw)   > 16384)  $raw  = substr($raw, 0, 16384);

// Log inbound message with full raw payload
$inbound_log_id = sms_log_inbound($from, $body, $provider, $raw);

// ── Inbound flood guard ─────────────────────────────────────────────────────
// Every inbound message can trigger an auto-reply to the sender AND a
// notification to every host by email and SMS. That fan-out had no ceiling, so
// one number texting in a loop costs money on both legs and puts the shared
// 10DLC number's reputation at risk. Past the cap we still LOG the message (so
// the host's conversation view misses nothing) but stop processing and send
// nothing back, which is what breaks the amplification.
try {
    $rl = get_db()->prepare("SELECT COUNT(*) FROM sms_log
                             WHERE direction = 'inbound' AND phone_digits = ?
                               AND created_at > datetime('now', '-1 hour')");
    $rl->execute([$digits]);
    if ((int)db_val($rl) > 25) {
        http_response_code(200);   // 200 so the provider does not retry
        exit;
    }
} catch (Exception $e) { /* never let the guard itself break inbound */ }

// Normalize to XXX-XXX-XXXX for DB lookup
$normalized = substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6, 4);

// ── Look up user by phone ────────────────────────────────────────────────────
$db   = get_db();
$stmt = $db->prepare('SELECT id, username, role FROM users WHERE phone = ? OR phone = ?');
$stmt->execute([$normalized, $digits]);
$user = $stmt->fetch();
$stmt->closeCursor();

// Attribute this inbound to an event + person and tag the log row so the
// host's conversation view (sms_conversations.php) picks it up. Passive:
// never changes the command handling below.
require_once __DIR__ . '/_sms_conversations.php';
$conv_attr = sms_conv_attribute($db, $digits, $user ?: null);
if ($inbound_log_id) sms_conv_tag_inbound($db, $inbound_log_id, $digits, $conv_attr);

// A numeric reply may be answering a pending "which event is your message
// about?" question - consume it before the RSVP flows can misread the number.
$choiceReply = sms_conv_handle_choice($db, $digits, $body, $user ?: null);
if ($choiceReply !== null) {
    http_response_code(200);
    respond_to_provider($provider, $choiceReply, false);
    exit;
}

if (!$user) {
    // Poll answers work even without an account: phone-only invitees get polls
    // too, and their conversation state is keyed by phone, not user id.
    require_once __DIR__ . '/_polls.php';
    $pollReply = poll_handle_inbound($db, $from, $body);
    if ($pollReply !== null) {
        http_response_code(200);
        respond_to_provider($provider, $pollReply);
        exit;
    }
    http_response_code(200);
    // Guest RSVP: the invite text tells everyone to reply YES/NO/MAYBE, so a
    // phone-only invitee's answer must set their RSVP — never get captured as
    // a conversation message (a real "Yes" was once forwarded to the host
    // while the invite stayed unanswered).
    $guestReply = sms_guest_rsvp($db, $digits, $body);
    if ($guestReply !== null) {
        respond_to_provider($provider, $guestReply);
        exit;
    }
    // WHICH/SWITCH work without an account too - phone-only invitees are
    // exactly who gets confused about where their texts go.
    $kw = strtolower(trim($body));
    if (in_array($kw, ['which', 'where'], true)) {
        respond_to_provider($provider, sms_conv_which_text($db, $digits, null), false);
        exit;
    }
    if (in_array($kw, ['switch', 'change'], true)) {
        respond_to_provider($provider, sms_conv_switch_text($db, $digits, null), false);
        exit;
    }
    if (!empty($conv_attr['event_id'])) {
        // Attributed free text from an unregistered invitee: save + tell the host.
        // Only the first message of a session is acked; follow-ups stay silent.
        sms_conv_mark($db, $inbound_log_id);
        sms_conv_notify_hosts($db, (int)$conv_attr['event_id'],
            $conv_attr['username'] ?: $normalized, $body, $digits);
        if (sms_conv_should_ack($db, $digits)) {
            notif_log_context((int)$conv_attr['event_id'], $conv_attr['username'], 'auto_reply');
            respond_to_provider($provider, 'Got it - we passed your message along to your host.', false);
            notif_log_context(null, null);
        }
        exit;
    }
    if (count($conv_attr['candidates'] ?? []) >= 2) {
        // Invited to several events: ask which one the message is about.
        $ask = sms_conv_offer_choices($db, $digits, $body, $conv_attr['candidates'],
            'Which event is your message about?', $inbound_log_id);
        if ($ask !== null) {
            respond_to_provider($provider, $ask, false);
            exit;
        }
    }
    // Generic response — don't reveal whether phone is registered
    respond_to_provider($provider, 'Thanks for your message.');
    exit;
}

// ── Admin/host commands (WHO, MSG, REMIND, CANCEL, APPROVE, ...) ─────────────
// Handled only for site admins and event owners/managers; everyone else (and
// any non-admin verb) falls through to the normal RSVP/HELP handling below.
require_once __DIR__ . '/sms_admin.php';
if (sms_handle_admin_command($db, $user, $body, $provider, $from)) {
    exit;
}

// ── Parse keyword ────────────────────────────────────────────────────────────
$keyword = strtolower(trim($body));

$helpText = "Commands:\nYES/NO/MAYBE - RSVP to your next event\n2 YES or ALL YES - RSVP by event number\nRSVP NO - change your RSVP while chatting\nEVENTS - List upcoming events\nSTATUS - Show your RSVP status\nWHICH - Show which event your texts go to\nSWITCH - Send your texts to a different event\nSTOP - Opt out of SMS\nSTART - Re-enable SMS\nHELP - Show this message\nAny other text is passed to your event's host.";

// ── HELP command ────────────────────────────────────────────────────────────
// MENU/INFO/COMMANDS matter: SMS platforms (Surge included) intercept the
// reserved HELP keyword with their own compliance auto-reply, so HELP may
// never reach this webhook. The aliases are the reliable way in.
if (in_array($keyword, ['help', 'h', '?', 'commands', 'menu', 'info'], true)) {
    http_response_code(200);
    respond_to_provider($provider, $helpText);
    exit;
}

// ── WHICH / SWITCH commands (conversation routing) ──────────────────────────
if (in_array($keyword, ['which', 'where'], true)) {
    http_response_code(200);
    respond_to_provider($provider, sms_conv_which_text($db, $digits, $user), false);
    exit;
}
if (in_array($keyword, ['switch', 'change'], true)) {
    http_response_code(200);
    respond_to_provider($provider, sms_conv_switch_text($db, $digits, $user), false);
    exit;
}

// Use configured timezone for "today" so events don't expire early in UTC
$_sms_tz = get_setting('timezone', 'UTC');
$_sms_today = (new DateTime('now', new DateTimeZone($_sms_tz)))->format('Y-m-d');

// ── EVENTS / STATUS command ─────────────────────────────────────────────────
if (in_array($keyword, ['events', 'list', 'e', 'status', 's'], true)) {
    $evStmt = $db->prepare("
        SELECT e.title, e.start_date, ei.rsvp
        FROM event_invites ei
        JOIN events e ON e.id = ei.event_id
        WHERE ei.user_id = ?
          AND e.start_date >= ?
          AND e.cancelled_at IS NULL
        ORDER BY e.start_date ASC
        LIMIT 10
    ");
    $evStmt->execute([(int)$user['id'], $_sms_today]);
    $events = $evStmt->fetchAll();
    if (empty($events)) {
        http_response_code(200);
        respond_to_provider($provider, "You don't have any upcoming event invites.");
        exit;
    }
    $reply = "Your upcoming events:\n";
    foreach ($events as $i => $ev) {
        $n = $i + 1;
        $date = date('M j', strtotime($ev['start_date']));
        $rsvpLabel = $ev['rsvp'] ? ucfirst($ev['rsvp']) : '(none)';
        $reply .= "$n. {$ev['title']} ($date) - RSVP: $rsvpLabel\n";
    }
    http_response_code(200);
    respond_to_provider($provider, trim($reply));
    exit;
}

// ── STOP command ────────────────────────────────────────────────────────────
if (in_array($keyword, ['stop', 'unsubscribe', 'quit'], true)) {
    $db->prepare('UPDATE users SET preferred_contact = ? WHERE id = ?')->execute(['email', $user['id']]);
    db_log_activity($user['id'], 'SMS opt-out via STOP command');
    http_response_code(200);
    respond_to_provider($provider, "You've been unsubscribed from SMS notifications. You'll still receive emails. Text START to re-enable.");
    exit;
}

// ── START command ───────────────────────────────────────────────────────────
if (in_array($keyword, ['start', 'subscribe'], true)) {
    $db->prepare('UPDATE users SET preferred_contact = ? WHERE id = ?')->execute(['sms', $user['id']]);
    db_log_activity($user['id'], 'SMS opt-in via START command');
    http_response_code(200);
    respond_to_provider($provider, 'SMS notifications re-enabled.');
    exit;
}

// ── Parse RSVP keyword ───────────────────────────────────────────────────────
$rsvpMap = [
    'yes'   => 'yes',   'y' => 'yes', 'going' => 'yes', 'attend' => 'yes',
    'no'    => 'no',     'n' => 'no',  'not going' => 'no', 'decline' => 'no',
    'maybe' => 'maybe',  'm' => 'maybe', 'unsure' => 'maybe',
];

$rsvp = $rsvpMap[$keyword] ?? null;
$isNumber = preg_match('/^\d+$/', $keyword);
$isAll = $keyword === 'all';

// ── Parse combined "N RSVP" format (e.g. "1 yes", "2 no", "all maybe") ─────
$directNumber = null;
$directAll = false;
if (!$rsvp && !$isNumber && !$isAll) {
    $parts = preg_split('/\s+/', $keyword, 2);
    if (count($parts) === 2) {
        $partRsvp = $rsvpMap[$parts[1]] ?? null;
        if ($partRsvp) {
            if (preg_match('/^\d+$/', $parts[0])) {
                $directNumber = (int)$parts[0];
                $rsvp = $partRsvp;
            } elseif ($parts[0] === 'all') {
                $directAll = true;
                $rsvp = $partRsvp;
            }
        }
    }
}

// ── Explicit "RSVP NO" always changes the RSVP, even mid-conversation ──────
$forceRsvp = false;
if (!$rsvp && preg_match('/^rsvp\s+(\S+)$/', $keyword, $mForce)) {
    $rsvp = $rsvpMap[$mForce[1]] ?? null;
    $forceRsvp = ($rsvp !== null);
}

// ── Bare yes/no/maybe mid-conversation answers the host, not the RSVP ───────
// "Need a ride?" - "no" must not flip attendance. Explicit forms (1 YES,
// ALL NO, RSVP NO) always RSVP, and sms_conv_active() yields to a fresh
// invite/nudge/reminder so "yes" right after one still RSVPs.
if ($rsvp && !$forceRsvp && $directNumber === null && !$directAll
    && !empty($conv_attr['event_id']) && sms_conv_active($db, $digits)
    && !sms_unanswered_invite($db, $user)) {
    sms_conv_mark($db, $inbound_log_id);
    sms_conv_notify_hosts($db, (int)$conv_attr['event_id'],
        $conv_attr['username'] ?: $user['username'], $body, $digits);
    http_response_code(200);
    if (sms_conv_should_ack($db, $digits)) {
        // No notif_log_context here on purpose: this ack mentions "RSVP" and
        // event-context + that word is how sms_conv_active() spots solicits.
        respond_to_provider($provider,
            'Got it - passed along to your host. (To change your RSVP instead, reply RSVP ' . strtoupper($rsvp) . '.)', false);
    }
    exit;
}

// ── Fetch all upcoming invites for this user ────────────────────────────────
// Pending/denied invites are excluded so SMS RSVP replies can't bypass the host approval gate.
$invStmt = $db->prepare("
    SELECT ei.event_id, ei.id as invite_id, ei.rsvp as old_rsvp, e.title, e.start_date
    FROM event_invites ei
    JOIN events e ON e.id = ei.event_id
    WHERE ei.user_id = ?
      AND e.start_date >= ?
      AND e.cancelled_at IS NULL
      AND ei.approval_status = 'approved'
    ORDER BY e.start_date ASC
    LIMIT 10
");
$invStmt->execute([(int)$user['id'], $_sms_today]);
$invites = $invStmt->fetchAll();

// Check whether the user has any pending invites so we can give a helpful reply if they have nothing approved.
$pendStmt = $db->prepare("
    SELECT COUNT(*) FROM event_invites ei
    JOIN events e ON e.id = ei.event_id
    WHERE ei.user_id = ?
      AND e.start_date >= ?
      AND e.cancelled_at IS NULL
      AND ei.approval_status = 'pending'
");
$pendStmt->execute([(int)$user['id'], $_sms_today]);
$has_pending_invites = (int)$pendStmt->fetchColumn() > 0;
$pendStmt->closeCursor();

// ── Handle direct "N RSVP" format (e.g. "1 yes", "all no") ─────────────────
if ($directNumber !== null || $directAll) {
    if (empty($invites)) {
        http_response_code(200);
        $msg = $has_pending_invites
            ? 'Your invite is waiting for the host to approve. You will be notified when you have been approved.'
            : 'You don\'t have any upcoming event invites to RSVP for.';
        respond_to_provider($provider, $msg);
        exit;
    }
    if ($directAll) {
        $count = 0;
        foreach ($invites as $inv) {
            $db->prepare('UPDATE event_invites SET rsvp = ? WHERE id = ?')->execute([$rsvp, $inv['invite_id']]);
            if ($rsvp === 'no') maybe_promote_waitlisted($db, (int)$inv['event_id']);
            $db->prepare('INSERT INTO activity_log (user_id, action, ip) VALUES (?, ?, ?)')
               ->execute([$user['id'], "SMS RSVP $rsvp for event id: " . $inv['event_id'], $from]);
            $count++;
            notify_creator_of_rsvp($db, $user, $inv, $rsvp, $from);
        }
        http_response_code(200);
        respond_to_provider($provider, "Updated all $count events to: " . ucfirst($rsvp) . ".");
        exit;
    }
    $idx = $directNumber - 1;
    if ($idx >= 0 && $idx < count($invites)) {
        $invite = $invites[$idx];
        $db->prepare('UPDATE event_invites SET rsvp = ? WHERE id = ?')->execute([$rsvp, $invite['invite_id']]);
        if ($rsvp === 'no') maybe_promote_waitlisted($db, (int)$invite['event_id']);
        $db->prepare('INSERT INTO activity_log (user_id, action, ip) VALUES (?, ?, ?)')
           ->execute([$user['id'], "SMS RSVP $rsvp for event id: " . $invite['event_id'], $from]);
        $label = ucfirst($rsvp);
        http_response_code(200);
        respond_to_provider($provider, "Got it! Your RSVP for \"{$invite['title']}\" on {$invite['start_date']} is now: $label.");
        notify_creator_of_rsvp($db, $user, $invite, $rsvp, $from);
        exit;
    }
    http_response_code(200);
    respond_to_provider($provider, "Invalid selection. Reply with a number 1-" . count($invites) . ".");
    exit;
}

// ── Check for pending RSVP selection (number or ALL reply) ──────────────────
if ($isNumber || $isAll) {
    // Clean up expired pending RSVPs (older than 10 minutes)
    $db->prepare("DELETE FROM sms_pending_rsvp WHERE created_at < datetime('now', '-10 minutes')")->execute();

    $pending = $db->prepare('SELECT rsvp_value FROM sms_pending_rsvp WHERE user_id = ?');
    $pending->execute([$user['id']]);
    $pendingRow = $pending->fetch();
    $pending->closeCursor();

    if ($pendingRow) {
        $rsvp = $pendingRow['rsvp_value'];
        $db->prepare('DELETE FROM sms_pending_rsvp WHERE user_id = ?')->execute([$user['id']]);

        if ($isAll) {
            // Update all upcoming invites
            $count = 0;
            foreach ($invites as $inv) {
                $db->prepare('UPDATE event_invites SET rsvp = ? WHERE id = ?')->execute([$rsvp, $inv['invite_id']]);
                if ($rsvp === 'no') maybe_promote_waitlisted($db, (int)$inv['event_id']);
                $db->prepare('INSERT INTO activity_log (user_id, action, ip) VALUES (?, ?, ?)')
                   ->execute([$user['id'], "SMS RSVP $rsvp for event id: " . $inv['event_id'], $from]);
                $count++;
                notify_creator_of_rsvp($db, $user, $inv, $rsvp, $from);
            }
            http_response_code(200);
            respond_to_provider($provider, "Updated all $count events to: " . ucfirst($rsvp) . ".");
            exit;
        }

        $idx = (int)$keyword - 1;
        if ($idx >= 0 && $idx < count($invites)) {
            $invite = $invites[$idx];
            $db->prepare('UPDATE event_invites SET rsvp = ? WHERE id = ?')->execute([$rsvp, $invite['invite_id']]);
            if ($rsvp === 'no') maybe_promote_waitlisted($db, (int)$invite['event_id']);
            $db->prepare('INSERT INTO activity_log (user_id, action, ip) VALUES (?, ?, ?)')
               ->execute([$user['id'], "SMS RSVP $rsvp for event id: " . $invite['event_id'], $from]);
            $label = ucfirst($rsvp);
            http_response_code(200);
            respond_to_provider($provider, "Got it! Your RSVP for \"{$invite['title']}\" on {$invite['start_date']} is now: $label.");
            notify_creator_of_rsvp($db, $user, $invite, $rsvp, $from);
            exit;
        }

        http_response_code(200);
        respond_to_provider($provider, "Invalid selection. Reply with a number 1-" . count($invites) . " or ALL.");
        exit;
    }
}

// ── Pending poll answer (bare number, active poll conversation) ─────────────
// Checked AFTER all RSVP flows so existing behavior is untouched: a bare number
// only reaches here when there was no pending RSVP menu to consume it.
require_once __DIR__ . '/_polls.php';
$pollReply = poll_handle_inbound($db, $from, $body);
if ($pollReply !== null) {
    http_response_code(200);
    respond_to_provider($provider, $pollReply);
    exit;
}

// ── Not a valid RSVP keyword, number, or ALL ────────────────────────────────
if (!$rsvp) {
    http_response_code(200);
    if (!empty($conv_attr['event_id'])) {
        // Attributed free text: save the conversation + tell the host instead of
        // replying with the help menu. Command vocabulary all exited above.
        // Only the first message of a session is acked; follow-ups stay silent.
        sms_conv_mark($db, $inbound_log_id);
        sms_conv_notify_hosts($db, (int)$conv_attr['event_id'],
            $conv_attr['username'] ?: $user['username'], $body, $digits);
        if (sms_conv_should_ack($db, $digits)) {
            notif_log_context((int)$conv_attr['event_id'], $conv_attr['username'] ?: $user['username'], 'auto_reply');
            respond_to_provider($provider, 'Got it - passed along to your host. (Reply HELP for commands.)', false);
            notif_log_context(null, null);
        }
        exit;
    }
    if (count($conv_attr['candidates'] ?? []) >= 2) {
        // Invited to several events: ask which one the message is about.
        $ask = sms_conv_offer_choices($db, $digits, $body, $conv_attr['candidates'],
            'Which event is your message about?', $inbound_log_id);
        if ($ask !== null) {
            respond_to_provider($provider, $ask, false);
            exit;
        }
    }
    respond_to_provider($provider, $helpText);
    exit;
}

// ── No upcoming invites ─────────────────────────────────────────────────────
if (empty($invites)) {
    http_response_code(200);
    $msg = $has_pending_invites
        ? 'Your invite is waiting for the host to approve. You will be notified when you have been approved.'
        : 'You don\'t have any upcoming event invites to RSVP for.';
    respond_to_provider($provider, $msg);
    exit;
}

// ── Single invite: update immediately ───────────────────────────────────────
if (count($invites) === 1) {
    $invite = $invites[0];
    $db->prepare('UPDATE event_invites SET rsvp = ? WHERE id = ?')->execute([$rsvp, $invite['invite_id']]);
    if ($rsvp === 'no') maybe_promote_waitlisted($db, (int)$invite['event_id']);
    $db->prepare('INSERT INTO activity_log (user_id, action, ip) VALUES (?, ?, ?)')
       ->execute([$user['id'], "SMS RSVP $rsvp for event id: " . $invite['event_id'], $from]);
    $label = ucfirst($rsvp);
    http_response_code(200);
    respond_to_provider($provider, "Got it! Your RSVP for \"{$invite['title']}\" on {$invite['start_date']} is now: $label.");
    notify_creator_of_rsvp($db, $user, $invite, $rsvp, $from);
    exit;
}

// ── Multiple invites: store intent and send numbered list ───────────────────
$db->prepare('INSERT OR REPLACE INTO sms_pending_rsvp (user_id, rsvp_value, created_at) VALUES (?, ?, datetime(\'now\'))')
   ->execute([$user['id'], $rsvp]);

$label = ucfirst($rsvp);
$reply = "You have " . count($invites) . " upcoming events:\n";
foreach ($invites as $i => $inv) {
    $n = $i + 1;
    $date = date('M j', strtotime($inv['start_date']));
    $reply .= "$n. {$inv['title']} ($date)\n";
}
$reply .= "Reply 1-" . count($invites) . " or ALL to RSVP $label.";

http_response_code(200);
respond_to_provider($provider, $reply);

exit;

// ── Notify event owner + managers of an RSVP change ─────────────────────────
function notify_creator_of_rsvp($db, $user, $invite, $rsvp, $from): void {
    $rsvp_changed = ($invite['old_rsvp'] ?? '') !== $rsvp;
    if (!$rsvp_changed) return;
    require_once __DIR__ . '/_notifications.php';
    queue_rsvp_reply_notifications($db, (int)$invite['event_id'], null, $user['username'], $user['username'], $rsvp);
}

// ── Provider-specific response helpers ───────────────────────────────────────
// respond_to_provider() now lives in sms.php (required above) so the SMS webhook,
// the WhatsApp webhook, and sms_admin.php can all share it — including the
// 'whatsapp' reply channel.
