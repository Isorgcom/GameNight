<?php
/**
 * WhatsApp inbound webhook — handles RSVP replies from users via WhatsApp.
 *
 * Receives messages from WAHA (self-hosted WhatsApp HTTP API).
 * Configure WAHA env: WHATSAPP_HOOK_URL=http://gamenight/wa_webhook.php?token=$WAHA_WEBHOOK_TOKEN
 *
 * The token gate matches the pattern used by cron.php — without it, the
 * endpoint is reachable externally via NPM and an attacker can forge inbound
 * "WhatsApp" messages (RSVPs, STOP/START, waitlist promotions). The token
 * lives in the .env file alongside docker-compose.yml; both gamenight and
 * waha containers receive it as an env var.
 *
 * Supported reply keywords: YES, NO, MAYBE
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/sms.php';

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

// ── Token gate ───────────────────────────────────────────────────────────────
// Mirrors cron.php — fail closed if the token isn't configured or doesn't match.
$expected_token = (string) (getenv('WAHA_WEBHOOK_TOKEN') ?: '');
// Prefer an X-Webhook-Token header (stays out of access logs / referrers);
// fall back to the ?token= query param for the current WAHA config. Operators
// should migrate WAHA to send the header so the shared secret never lands in a
// URL where a log read would let someone forge inbound WhatsApp messages.
$provided_token = (string) ($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? ($_GET['token'] ?? ''));
if ($expected_token === '' || $provided_token === '' || !hash_equals($expected_token, $provided_token)) {
    http_response_code(403);
    exit;
}

// ── Handle inbound message (POST from WAHA) ─────────────────────────────────
$raw_input = file_get_contents('php://input');
$data      = json_decode($raw_input, true);

// Always respond 200 quickly
http_response_code(200);

// WAHA webhook format: { event: "message", payload: { from: "xxx@c.us", body: "YES", ... } }
$event   = $data['event'] ?? '';
$payload = $data['payload'] ?? [];

// Only process 'message' events (ignore 'message.any' duplicates and status updates)
if ($event !== 'message' || empty($payload)) {
    exit;
}

// Skip messages from ourselves (outbound echoes)
if (!empty($payload['fromMe'])) exit;

// Skip group messages (only process direct/private messages)
$fromRawCheck = $payload['from'] ?? '';
if (str_contains($fromRawCheck, '@g.us') || str_contains($fromRawCheck, '@broadcast')) exit;

// Dedup: use the WAHA event ID to prevent processing the same message twice.
// WAHA sometimes fires duplicate webhooks for the same message.
$eventId = $data['id'] ?? '';
if ($eventId) {
    $db = get_db();
    // Use a simple lock row — try to insert, if it already exists we're a duplicate
    try {
        $db->prepare("INSERT INTO site_settings (key, value) VALUES (?, datetime('now'))")
           ->execute(['_wa_dedup_' . $eventId]);
    } catch (Exception $e) {
        // Duplicate key = duplicate webhook — skip
        exit;
    }
    // Clean up old dedup keys (older than 1 minute)
    try { $db->exec("DELETE FROM site_settings WHERE key LIKE '_wa_dedup_%' AND value < datetime('now', '-1 minute')"); } catch (Exception $e) {}
}

// Extract phone and message body.
// NOWEB engine uses LID format (xxx@lid) for 'from' — the real phone is in _data.key.remoteJidAlt (xxx@s.whatsapp.net)
$fromRaw = $payload['from'] ?? '';
$body    = trim($payload['body'] ?? '');

if (str_contains($fromRaw, '@lid')) {
    // LID format — the real phone lives in an engine-specific alt-JID field:
    // NOWEB puts it in _data.key.remoteJidAlt, GOWS in _data.Info.SenderAlt.
    $altJid = $payload['_data']['key']['remoteJidAlt']
           ?? $payload['_data']['Info']['SenderAlt']
           ?? '';
    $from = preg_replace('/@s\.whatsapp\.net$/', '', $altJid);
} else {
    $from = preg_replace('/@c\.us$/', '', $fromRaw);
}

if ($from === '' || $body === '') exit;

// Normalize phone for DB lookup (strip country code prefix)
$digits = preg_replace('/\D/', '', $from);
if (strlen($digits) === 11 && $digits[0] === '1') $digits = substr($digits, 1);

// Log inbound
$inbound_log_id = sms_log_inbound('+' . $from, $body, 'whatsapp', $raw_input);

if (strlen($digits) !== 10) exit;

$normalized = substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6, 4);

// ── Look up user by phone ────────────────────────────────────────────────────
$db   = get_db();
$stmt = $db->prepare('SELECT id, username, role FROM users WHERE phone = ? OR phone = ?');
$stmt->execute([$normalized, $digits]);
$user = $stmt->fetch();
$stmt->closeCursor();

// Attribute to an event + person and tag the log row for the host conversation
// view (sms_conversations.php). Passive: never changes command handling below.
require_once __DIR__ . '/_sms_conversations.php';
$conv_attr = sms_conv_attribute($db, $digits, $user ?: null);
if ($inbound_log_id) sms_conv_tag_inbound($db, $inbound_log_id, $digits, $conv_attr);

// A numeric reply may be answering a pending "which event is your message
// about?" question - consume it before the RSVP flows can misread the number.
$choiceReply = sms_conv_handle_choice($db, $digits, $body, $user ?: null);
if ($choiceReply !== null) {
    send_whatsapp($from, $choiceReply);
    exit;
}

if (!$user) {
    // Poll answers work even without an account: phone-only invitees get polls
    // too, and their conversation state is keyed by phone, not user id.
    require_once __DIR__ . '/_polls.php';
    $pollReply = poll_handle_inbound($db, $from, $body);
    if ($pollReply !== null) {
        send_whatsapp($from, $pollReply);
        exit;
    }
    // Guest RSVP: the invite text tells everyone to reply YES/NO/MAYBE, so a
    // phone-only invitee's answer must set their RSVP — never get captured as
    // a conversation message.
    $guestReply = sms_guest_rsvp($db, $digits, $body);
    if ($guestReply !== null) {
        send_whatsapp($from, $guestReply);
        exit;
    }
    // WHICH/SWITCH work without an account too - phone-only invitees are
    // exactly who gets confused about where their messages go.
    $kw = strtolower(trim($body));
    if (in_array($kw, ['which', 'where'], true)) {
        send_whatsapp($from, sms_conv_which_text($db, $digits, null));
        exit;
    }
    if (in_array($kw, ['switch', 'change'], true)) {
        send_whatsapp($from, sms_conv_switch_text($db, $digits, null));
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
            send_whatsapp($from, 'Got it - we passed your message along to your host.');
            notif_log_context(null, null);
        }
        exit;
    }
    if (count($conv_attr['candidates'] ?? []) >= 2) {
        // Invited to several events: ask which one the message is about.
        $ask = sms_conv_offer_choices($db, $digits, $body, $conv_attr['candidates'],
            'Which event is your message about?', $inbound_log_id);
        if ($ask !== null) {
            send_whatsapp($from, $ask);
            exit;
        }
    }
    // Generic response — don't reveal whether phone is registered
    send_whatsapp($from, "Thanks for your message.");
    exit;
}

// ── Admin/host commands (ADMIN, PENDING, APPROVE, MSG, REMIND, CANCEL, CONFIRM) ──
// Same layer the SMS webhook uses; only elevated users (site admins + event
// owners/managers) match on an admin verb (or HELP) — everyone else, and any
// non-admin verb, falls through to the RSVP/EVENTS/HELP handling below. Replies
// route through respond_to_provider('whatsapp', …) → send_whatsapp().
require_once __DIR__ . '/sms_admin.php';
if (sms_handle_admin_command($db, $user, $body, 'whatsapp', $from)) {
    exit;
}

// ── Parse RSVP keyword ──────────────────────────────────────────────────────
$keyword = strtolower(trim($body));
$rsvpMap = [
    'yes'   => 'yes',   'y' => 'yes', 'going' => 'yes', 'attend' => 'yes',
    'no'    => 'no',     'n' => 'no',  'not going' => 'no', 'decline' => 'no',
    'maybe' => 'maybe',  'm' => 'maybe', 'unsure' => 'maybe',
];

// "Today" in the site timezone (so events don't expire early under UTC). Defined
// here, before any command handler, because EVENTS/STATUS below also filter on it —
// previously it was only set further down, so those commands ran with a null date
// and matched zero events ("you don't have any upcoming events").
$tz    = get_setting('timezone', 'UTC');
$today = (new DateTime('now', new DateTimeZone($tz)))->format('Y-m-d');

// Handle HELP command
if (in_array($keyword, ['help', 'h', '?', 'info', 'commands', 'menu'], true)) {
    $siteName = get_setting('site_name', 'Game Night');
    send_whatsapp($from, "$siteName Commands:\n\n"
        . "YES / NO / MAYBE — RSVP to your next event\n"
        . "2 YES or ALL YES — RSVP by event number\n"
        . "RSVP NO — change your RSVP while chatting\n"
        . "EVENTS — List your upcoming events\n"
        . "STATUS — Show your RSVP status\n"
        . "WHICH — Show which event your messages go to\n"
        . "SWITCH — Send your messages to a different event\n"
        . "STOP — Unsubscribe from notifications\n"
        . "START — Re-enable notifications\n"
        . "HELP — Show this message\n"
        . "Any other message is passed to your event's host.");
    exit;
}

// WHICH / SWITCH commands (conversation routing)
if (in_array($keyword, ['which', 'where'], true)) {
    send_whatsapp($from, sms_conv_which_text($db, $digits, $user));
    exit;
}
if (in_array($keyword, ['switch', 'change'], true)) {
    send_whatsapp($from, sms_conv_switch_text($db, $digits, $user));
    exit;
}

// STOP / START commands
if (in_array($keyword, ['stop', 'unsubscribe', 'quit', 'cancel'], true)) {
    $db->prepare("UPDATE users SET preferred_contact = 'none' WHERE id = ?")->execute([$user['id']]);
    send_whatsapp($from, "You've been unsubscribed from notifications. Reply START to re-enable.");
    exit;
}
if (in_array($keyword, ['start', 'resume', 'subscribe'], true)) {
    $db->prepare("UPDATE users SET preferred_contact = 'whatsapp' WHERE id = ?")->execute([$user['id']]);
    send_whatsapp($from, "Notifications re-enabled via WhatsApp.");
    exit;
}

// EVENTS / STATUS command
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
    $evStmt->execute([(int)$user['id'], $today]);
    $events = $evStmt->fetchAll();
    if (empty($events)) {
        send_whatsapp($from, "You don't have any upcoming event invites.");
        exit;
    }
    $reply = "Your upcoming events:\n";
    foreach ($events as $i => $ev) {
        $n = $i + 1;
        $date = date('M j', strtotime($ev['start_date']));
        $rsvpLabel = $ev['rsvp'] ? ucfirst($ev['rsvp']) : '—';
        $reply .= "$n. {$ev['title']} ($date) — RSVP: $rsvpLabel\n";
    }
    send_whatsapp($from, trim($reply));
    exit;
}

// ── Parse input: RSVP keyword, number, direct format ("1 yes", "all no") ────
$rsvp = $rsvpMap[$keyword] ?? null;
$isNumber = preg_match('/^\d+$/', $keyword);
$isAll    = in_array($keyword, ['all', 'a'], true);

// Direct format: "1 yes", "2 no", "all maybe"
$directNumber = null;
$directAll    = false;
if (preg_match('/^(\d+)\s+(yes|no|maybe|y|n|m)$/i', $keyword, $dm)) {
    $directNumber = (int)$dm[1];
    $rsvp = $rsvpMap[strtolower($dm[2])] ?? null;
} elseif (preg_match('/^(all|a)\s+(yes|no|maybe|y|n|m)$/i', $keyword, $dm)) {
    $directAll = true;
    $rsvp = $rsvpMap[strtolower($dm[2])] ?? null;
}

// Explicit "RSVP NO" always changes the RSVP, even mid-conversation.
$forceRsvp = false;
if (!$rsvp && preg_match('/^rsvp\s+(\S+)$/', $keyword, $mForce)) {
    $rsvp = $rsvpMap[$mForce[1]] ?? null;
    $forceRsvp = ($rsvp !== null);
}

// Bare yes/no/maybe mid-conversation answers the host, not the RSVP question
// ("need a ride?" - "no" must not flip attendance). Explicit forms (1 YES,
// ALL NO, RSVP NO) always RSVP, and sms_conv_active() yields to a fresh
// invite/nudge/reminder so "yes" right after one still RSVPs.
if ($rsvp && !$forceRsvp && $directNumber === null && !$directAll
    && !empty($conv_attr['event_id']) && sms_conv_active($db, $digits)
    && !sms_unanswered_invite($db, $user)) {
    sms_conv_mark($db, $inbound_log_id);
    sms_conv_notify_hosts($db, (int)$conv_attr['event_id'],
        $conv_attr['username'] ?: $user['username'], $body, $digits);
    if (sms_conv_should_ack($db, $digits)) {
        // No notif_log_context on purpose: this ack mentions "RSVP", and
        // event-context + that word is how sms_conv_active() spots solicits.
        send_whatsapp($from, 'Got it - passed along to your host. (To change your RSVP instead, reply RSVP ' . strtoupper($rsvp) . '.)');
    }
    exit;
}

// ── Fetch all upcoming approved invites ($tz/$today set above) ──────────────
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
$invStmt->execute([(int)$user['id'], $today]);
$invites = $invStmt->fetchAll();

$pendStmt = $db->prepare("
    SELECT COUNT(*) FROM event_invites ei
    JOIN events e ON e.id = ei.event_id
    WHERE ei.user_id = ?
      AND e.start_date >= ?
      AND e.cancelled_at IS NULL
      AND ei.approval_status = 'pending'
");
$pendStmt->execute([(int)$user['id'], $today]);
$has_pending = (int)$pendStmt->fetchColumn() > 0;
$pendStmt->closeCursor();

// ── Handle direct "N RSVP" or "ALL RSVP" format ────────────────────────────
if ($directNumber !== null || $directAll) {
    if (empty($invites)) {
        send_whatsapp($from, $has_pending
            ? 'Your invite is waiting for the host to approve.'
            : "You don't have any upcoming event invites.");
        exit;
    }
    if ($directAll) {
        $count = 0;
        foreach ($invites as $inv) {
            $db->prepare('UPDATE event_invites SET rsvp = ? WHERE id = ?')->execute([$rsvp, $inv['invite_id']]);
            if ($rsvp === 'no') maybe_promote_waitlisted($db, (int)$inv['event_id']);
            $db->prepare('INSERT INTO activity_log (user_id, action, ip) VALUES (?, ?, ?)')
               ->execute([$user['id'], "WhatsApp RSVP $rsvp for event id: " . $inv['event_id'], $from]);
            $count++;
            _wa_notify_creator($db, $user, $inv, $rsvp, $from);
        }
        send_whatsapp($from, "Updated all $count events to: " . ucfirst($rsvp) . ".");
        exit;
    }
    $idx = $directNumber - 1;
    if ($idx >= 0 && $idx < count($invites)) {
        $invite = $invites[$idx];
        $db->prepare('UPDATE event_invites SET rsvp = ? WHERE id = ?')->execute([$rsvp, $invite['invite_id']]);
        if ($rsvp === 'no') maybe_promote_waitlisted($db, (int)$invite['event_id']);
        $db->prepare('INSERT INTO activity_log (user_id, action, ip) VALUES (?, ?, ?)')
           ->execute([$user['id'], "WhatsApp RSVP $rsvp for event id: " . $invite['event_id'], $from]);
        send_whatsapp($from, "Got it! Your RSVP for \"{$invite['title']}\" on {$invite['start_date']} is now: " . ucfirst($rsvp) . ".");
        _wa_notify_creator($db, $user, $invite, $rsvp, $from);
        exit;
    }
    send_whatsapp($from, "Invalid selection. Reply with a number 1-" . count($invites) . ".");
    exit;
}

// ── Check for pending selection (number or ALL reply to a previous list) ────
if ($isNumber || $isAll) {
    $db->prepare("DELETE FROM sms_pending_rsvp WHERE created_at < datetime('now', '-10 minutes')")->execute();
    $pending = $db->prepare('SELECT rsvp_value FROM sms_pending_rsvp WHERE user_id = ?');
    $pending->execute([$user['id']]);
    $pendingRow = $pending->fetch();
    $pending->closeCursor();

    if ($pendingRow) {
        $rsvp = $pendingRow['rsvp_value'];
        $db->prepare('DELETE FROM sms_pending_rsvp WHERE user_id = ?')->execute([$user['id']]);

        if ($isAll) {
            $count = 0;
            foreach ($invites as $inv) {
                $db->prepare('UPDATE event_invites SET rsvp = ? WHERE id = ?')->execute([$rsvp, $inv['invite_id']]);
                if ($rsvp === 'no') maybe_promote_waitlisted($db, (int)$inv['event_id']);
                $db->prepare('INSERT INTO activity_log (user_id, action, ip) VALUES (?, ?, ?)')
                   ->execute([$user['id'], "WhatsApp RSVP $rsvp for event id: " . $inv['event_id'], $from]);
                $count++;
                _wa_notify_creator($db, $user, $inv, $rsvp, $from);
            }
            send_whatsapp($from, "Updated all $count events to: " . ucfirst($rsvp) . ".");
            exit;
        }

        $idx = (int)$keyword - 1;
        if ($idx >= 0 && $idx < count($invites)) {
            $invite = $invites[$idx];
            $db->prepare('UPDATE event_invites SET rsvp = ? WHERE id = ?')->execute([$rsvp, $invite['invite_id']]);
            if ($rsvp === 'no') maybe_promote_waitlisted($db, (int)$invite['event_id']);
            $db->prepare('INSERT INTO activity_log (user_id, action, ip) VALUES (?, ?, ?)')
               ->execute([$user['id'], "WhatsApp RSVP $rsvp for event id: " . $invite['event_id'], $from]);
            send_whatsapp($from, "Got it! Your RSVP for \"{$invite['title']}\" on {$invite['start_date']} is now: " . ucfirst($rsvp) . ".");
            _wa_notify_creator($db, $user, $invite, $rsvp, $from);
            exit;
        }

        send_whatsapp($from, "Invalid selection. Reply with a number 1-" . count($invites) . " or ALL.");
        exit;
    }
}

// ── Pending poll answer (bare number, active poll conversation) ─────────────
// Checked AFTER all RSVP flows so existing behavior is untouched.
require_once __DIR__ . '/_polls.php';
$pollReply = poll_handle_inbound($db, $from, $body);
if ($pollReply !== null) {
    send_whatsapp($from, $pollReply);
    exit;
}

// ── Not a valid keyword ─────────────────────────────────────────────────────
if (!$rsvp) {
    if (!empty($conv_attr['event_id'])) {
        // Attributed free text: save the conversation + tell the host instead of
        // replying with the help menu. Command vocabulary all exited above.
        // Only the first message of a session is acked; follow-ups stay silent.
        sms_conv_mark($db, $inbound_log_id);
        sms_conv_notify_hosts($db, (int)$conv_attr['event_id'],
            $conv_attr['username'] ?: $user['username'], $body, $digits);
        if (sms_conv_should_ack($db, $digits)) {
            notif_log_context((int)$conv_attr['event_id'], $conv_attr['username'] ?: $user['username'], 'auto_reply');
            send_whatsapp($from, 'Got it - passed along to your host. (Reply HELP for commands.)');
            notif_log_context(null, null);
        }
        exit;
    }
    if (count($conv_attr['candidates'] ?? []) >= 2) {
        // Invited to several events: ask which one the message is about.
        $ask = sms_conv_offer_choices($db, $digits, $body, $conv_attr['candidates'],
            'Which event is your message about?', $inbound_log_id);
        if ($ask !== null) {
            send_whatsapp($from, $ask);
            exit;
        }
    }
    send_whatsapp($from, "Reply YES, NO, or MAYBE to RSVP.\nReply HELP for commands.");
    exit;
}

// ── No upcoming invites ─────────────────────────────────────────────────────
if (empty($invites)) {
    send_whatsapp($from, $has_pending
        ? 'Your invite is waiting for the host to approve.'
        : "You don't have any upcoming event invites.");
    exit;
}

// ── Single invite: update immediately ───────────────────────────────────────
if (count($invites) === 1) {
    $invite = $invites[0];
    $db->prepare('UPDATE event_invites SET rsvp = ? WHERE id = ?')->execute([$rsvp, $invite['invite_id']]);
    if ($rsvp === 'no') maybe_promote_waitlisted($db, (int)$invite['event_id']);
    $db->prepare('INSERT INTO activity_log (user_id, action, ip) VALUES (?, ?, ?)')
       ->execute([$user['id'], "WhatsApp RSVP $rsvp for event id: " . $invite['event_id'], $from]);
    $label = ucfirst($rsvp);
    send_whatsapp($from, "Got it! Your RSVP for \"{$invite['title']}\" on {$invite['start_date']} is now: $label.");
    _wa_notify_creator($db, $user, $invite, $rsvp, $from);
    exit;
}

// ── Multiple invites: store intent and send numbered list ───────────────────
$db->prepare("INSERT OR REPLACE INTO sms_pending_rsvp (user_id, rsvp_value, created_at) VALUES (?, ?, datetime('now'))")
   ->execute([$user['id'], $rsvp]);

$label = ucfirst($rsvp);
$reply = "You have " . count($invites) . " upcoming events:\n";
foreach ($invites as $i => $inv) {
    $n = $i + 1;
    $date = date('M j', strtotime($inv['start_date']));
    $reply .= "$n. {$inv['title']} ($date)\n";
}
$reply .= "\nReply 1-" . count($invites) . " or ALL to RSVP $label.";
send_whatsapp($from, $reply);
exit;

// ── Notify event owner + managers of an RSVP change ─────────────────────────
function _wa_notify_creator($db, $user, $invite, $rsvp, $from): void {
    $rsvp_changed = ($invite['old_rsvp'] ?? '') !== $rsvp;
    if (!$rsvp_changed) return;
    require_once __DIR__ . '/_notifications.php';
    queue_rsvp_reply_notifications($db, (int)$invite['event_id'], null, $user['username'], $user['username'], $rsvp);
}
