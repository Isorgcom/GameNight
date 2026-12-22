<?php
/**
 * cron.php — Periodic background work.
 *
 * 1. Queue reminders for upcoming events that haven't had reminders enqueued yet.
 * 2. Drain pending_notifications (safety net — fire-and-forget drains already
 *    spawn on enqueue).
 * 3. RSVP deadline processor — demote non-responders, promote waitlisters.
 * 4. Prune stale auxiliary tables.
 *
 * Recommended cron schedule: every 5 minutes, fetch
 * https://yourdomain.com/cron.php?token=YOUR_CRON_TOKEN with curl.
 *
 * Protected by cron_token in site_settings.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/_notifications.php';

// ── Token protection ──────────────────────────────────────────────────────────
// The token comes in the X-Cron-Token header (the container's own scheduler
// sends it that way, so it never lands in the access log); ?token= is kept
// for an external cron that cannot set a header.
$cron_token = get_setting('cron_token', '');
$provided   = (string)($_SERVER['HTTP_X_CRON_TOKEN'] ?? ($_GET['token'] ?? ''));
if ($cron_token === '' || $provided === '' || !hash_equals($cron_token, $provided)) {
    http_response_code(403);
    exit('Forbidden');
}

$db       = get_db();

// Heartbeat: record that cron actually ran so the admin Cron tab can show real
// status instead of just "a token exists". Written before any work so a mid-run
// failure still proves the scheduler is alive.
set_setting('last_cron_run_ts', (string)time());

$local_tz = new DateTimeZone(get_setting('timezone', 'UTC'));
$now      = new DateTime('now', $local_tz);
$today    = $now->format('Y-m-d');
// Queue reminders for events up to 2 weeks out (covers the 1-week preset).
$in2weeks = (clone $now)->modify('+14 days')->format('Y-m-d');

$notifications_on = (get_setting('notifications_enabled', '0') === '1');

// ── 1. Queue reminders for upcoming events (idempotent: queue_reminders_for_event dedups internally) ──
$queued_count = 0;
if ($notifications_on) {
    $upcoming = $db->prepare(
        "SELECT id FROM events
         WHERE reminders_enabled = 1
           AND start_date >= ? AND start_date <= ?"
    );
    $upcoming->execute([$today, $in2weeks]);
    foreach ($upcoming->fetchAll() as $ev) {
        $queued_count += queue_reminders_for_event($db, (int)$ev['id'], null);
        $db->prepare('UPDATE events SET reminders_queued = 1 WHERE id = ?')->execute([(int)$ev['id']]);
    }
}
if ($queued_count > 0) {
    echo "Queued $queued_count reminder row(s).\n";
}

// ── 1b. Waves of invitations whose time has come ─────────────────────────────
// Before the drain, so a wave's invitations go out in this same run. A wave is
// sent when a seat is open and the first invitations have gone out; otherwise
// it is passed over once and the host is told (svc/waves.php).
try {
    require_once __DIR__ . '/svc/waves.php';
    foreach (event_waves_run_due($db) as $line) echo "Waves: $line\n";
} catch (\Throwable $e) {
    error_log('GameNight cron: the wave timers failed: ' . $e->getMessage());
}

// ── 2. Drain the notification queue (safety net for retries) ─────────────────
$queue_sent = 0;
$queue_failed = 0;
$drain_paused = is_drain_paused();
if ($drain_paused) echo "Drain paused (provider rate limit).\n";
if ($notifications_on && !$drain_paused) {
    $pending = $db->prepare(
        "SELECT id, event_id, username, user_id, notify_type, occurrence_date, payload
         FROM pending_notifications
         WHERE attempted_at IS NULL
           AND attempts < 3
           AND (scheduled_for IS NULL OR scheduled_for <= CURRENT_TIMESTAMP)
         ORDER BY COALESCE(scheduled_for, created_at), id LIMIT 100"
    );
    $pending->execute();
    foreach ($pending->fetchAll() as $qrow) {
        // Atomic claim: only the drain whose UPDATE flips attempted_at proceeds;
        // a concurrent drain matches zero rows (rowCount 0) and skips. Using a
        // SELECT for "attempted_at IS NOT NULL" would let both drains through.
        $claim = $db->prepare("UPDATE pending_notifications SET attempted_at = CURRENT_TIMESTAMP, attempts = attempts + 1 WHERE id = ? AND attempted_at IS NULL");
        $claim->execute([(int)$qrow['id']]);
        if ($claim->rowCount() < 1) continue;

        try {
            if (dispatch_queued_notification($db, $qrow)) {
                $db->prepare("UPDATE pending_notifications SET attempts = 0 WHERE id = ?")->execute([(int)$qrow['id']]);
                $queue_sent++;
            } else {
                $db->prepare("UPDATE pending_notifications SET attempted_at = NULL WHERE id = ?")->execute([(int)$qrow['id']]);
                $queue_failed++;
            }
        } catch (Throwable $e) {
            $db->prepare("UPDATE pending_notifications SET attempted_at = NULL WHERE id = ?")->execute([(int)$qrow['id']]);
            $queue_failed++;
            if (looks_like_rate_limit($e->getMessage())) {
                pause_drain_on_rate_limit();
                break;
            }
        }
    }
}
if ($queue_sent > 0 || $queue_failed > 0) {
    echo "Queue: $queue_sent sent, $queue_failed failed.\n";
}

// Prune old pending_notifications older than 7 days (sent successfully — attempted_at
// holds the last claim time and is not nulled on success).
try { $db->exec("DELETE FROM pending_notifications WHERE attempted_at < datetime('now', '-7 days')"); } catch (Exception $e) {}
// Prune dead rows that exhausted their retries. A failed drain resets attempted_at to
// NULL, so a maxed-out row (attempts >= 3) is never re-claimed (claim needs attempts < 3)
// AND never matched by the attempted_at prune above (NULL is never < a date) — without
// this it would live forever. Age it out by created_at instead.
try { $db->exec("DELETE FROM pending_notifications WHERE attempts >= 3 AND created_at < datetime('now', '-7 days')"); } catch (Exception $e) {}
// Safety-net: rows pointing at deleted events. delete_events() cascades, but events
// can also disappear via other paths, leaving zombie reminders/cancellations queued.
try { $db->exec("DELETE FROM pending_notifications WHERE event_id NOT IN (SELECT id FROM events)"); } catch (Exception $e) {}

// ── 2b. Drain the email retry queue ──────────────────────────────────────────
// Runs regardless of notifications_enabled: password resets, email verification,
// and invites all go through send_email and may have been parked here. Each due
// row is re-attempted on a backoff until it delivers or exhausts its attempts.
$email_q = process_email_retry_queue($db);
if ($email_q['sent'] || $email_q['failed'] || $email_q['requeued']) {
    echo "Email retry queue: {$email_q['sent']} sent, {$email_q['requeued']} requeued, {$email_q['failed']} gave up.\n";
}

// ── 2c. WhatsApp (WAHA) session watchdog ─────────────────────────────────────
// Probes the session, auto-restarts FAILED ones, and emails admins when it
// stays down (see waha_watchdog() in sms.php). Guarded: a WAHA hiccup must
// never break the rest of cron.
try {
    require_once __DIR__ . '/sms.php';
    $wd = waha_watchdog();
    if (($wd['action'] ?? '') !== '') {
        echo "WAHA watchdog: {$wd['status']} -> {$wd['action']}\n";
    }
} catch (\Throwable $e) {
    error_log('cron waha watchdog failed: ' . $e->getMessage());
}

// ── 2d. Unseen direct-message alerts ─────────────────────────────────────────
// A DM send writes the in-app bell and starts the background drain, which
// emails or texts whoever is not looking at the conversation (dm_alert_drain
// in _dm.php). This is the same call as the safety net: it catches a drain
// that never started, a message left unread by someone who was watching, and
// the next alert once the 30-minute floor has passed.
if ($notifications_on && !$drain_paused) {
    try {
        require_once __DIR__ . '/sms.php';
        require_once __DIR__ . '/_dm.php';
        $dm_alerts = dm_alert_drain($db);
        if ($dm_alerts > 0) echo "DM alerts: $dm_alerts unseen-message alert(s) sent.\n";
    } catch (\Throwable $e) {
        error_log('cron dm alert drain failed: ' . $e->getMessage());
    }
}

// ── 2d2. League posts sent to the members ────────────────────────────────────
// gn_league_post_notify() queues one row per person and starts the background
// drain; this sends whatever that drain did not reach (league_post_drain() in
// _league_post_notify.php claims each row, so the two never both send it).
if ($notifications_on && !$drain_paused) {
    try {
        require_once __DIR__ . '/sms.php';
        require_once __DIR__ . '/_league_post_notify.php';
        $lp_sent = league_post_drain($db, 300);
        if ($lp_sent > 0) echo "League posts: $lp_sent member(s) sent a post.\n";
    } catch (\Throwable $e) {
        error_log('cron league post drain failed: ' . $e->getMessage());
    }
}

// ── 2d3. Replies to posts ────────────────────────────────────────────────────
// A reply starts the background drain, which sends whoever is due; this sends
// the replies counted inside someone's hour once the hour is up
// (post_reply_sweep() in _post_social.php claims each one).
if ($notifications_on && !$drain_paused) {
    try {
        require_once __DIR__ . '/sms.php';
        require_once __DIR__ . '/_post_social.php';
        $pr_sent = post_reply_sweep($db, 300);
        if ($pr_sent > 0) echo "Post replies: $pr_sent email(s) or text(s) sent.\n";
    } catch (\Throwable $e) {
        error_log('cron post reply sweep failed: ' . $e->getMessage());
    }
}

// ── 2e. Guests who replied STOP, and whose hosts were not told ───────────────
// A host is told by the request that learns of the stop, once it has finished
// its own work (sms_optout_flush() in _sms_optout.php). This catches a request
// that died before it got that far.
try {
    require_once __DIR__ . '/sms.php';
    $optout_told = sms_optout_tell_hosts_pending($db);
    if ($optout_told > 0) echo "Text opt-outs: $optout_told host notice(s) sent.\n";
} catch (\Throwable $e) {
    error_log('cron text opt-out notices failed: ' . $e->getMessage());
}

// ── 3. RSVP deadline processor: demote non-responders, promote waitlisters ─────
// List order only. In first-to-say-yes seating a guest who has not answered
// holds no seat, so there is nobody to move down.
$deadline_processed = 0;
$now_local = new DateTime('now', $local_tz);

$deadlineEvents = $db->prepare(
    "SELECT e.id, e.title, e.start_date, e.start_time, e.rsvp_deadline_hours,
            ps.seats_per_table, ps.num_tables
     FROM events e
     JOIN poker_sessions ps ON ps.event_id = e.id
     WHERE e.is_poker = 1
       AND e.rsvp_deadline_hours IS NOT NULL
       AND e.rsvp_deadline_hours > 0
       AND e.rsvp_deadline_processed = 0
       AND e.cancelled_at IS NULL
       AND COALESCE(e.seat_mode, 'list') <> 'first_yes'
       AND e.start_date >= ?"
);
$deadlineEvents->execute([$now_local->format('Y-m-d')]);

foreach ($deadlineEvents->fetchAll() as $de) {
    $startTime = $de['start_time'] ?: '23:59';
    $eventStart = new DateTime($de['start_date'] . ' ' . $startTime, $local_tz);
    $deadline = (clone $eventStart)->modify('-' . (int)$de['rsvp_deadline_hours'] . ' hours');

    if ($now_local < $deadline) continue; // not past deadline yet

    $eid = (int)$de['id'];

    // Find priority invitees who never responded
    $noResponse = $db->prepare(
        "SELECT id, username FROM event_invites
         WHERE event_id = ? AND occurrence_date IS NULL
           AND approval_status = 'approved' AND rsvp IS NULL AND sort_order IS NOT NULL
         ORDER BY sort_order ASC"
    );
    $noResponse->execute([$eid]);
    $demoted = [];
    foreach ($noResponse->fetchAll() as $nr) {
        $db->prepare("UPDATE event_invites SET approval_status = 'waitlisted', sort_order = 9999 WHERE id = ?")
           ->execute([(int)$nr['id']]);
        $demoted[] = $nr;
        queue_event_notification($db, $eid, $nr['username'], 'rsvp_deadline_demoted');
    }

    if (!empty($demoted)) {
        maybe_promote_waitlisted($db, $eid);
    }

    $db->prepare('UPDATE events SET rsvp_deadline_processed = 1 WHERE id = ?')->execute([$eid]);
    $deadline_processed++;
}

if ($deadline_processed > 0) echo "Processed $deadline_processed RSVP deadline(s).\n";

// ── 4. Database maintenance: prune stale data ──────────────────────────────────
$pruned = 0;

// Tokens: delete used or expired (>24h old)
$pruned += $db->exec("DELETE FROM password_resets WHERE used = 1 OR expires_at < datetime('now', '-1 day')");
$pruned += $db->exec("DELETE FROM email_verifications WHERE used = 1 OR expires_at < datetime('now', '-1 day')");
$pruned += $db->exec("DELETE FROM phone_verifications WHERE used = 1 OR expires_at < datetime('now', '-1 day')");

// Sign-ups that never verified (v1.19.8): a password was set, no sign-in ever,
// nothing attached, older than UNVERIFIED_ACCOUNT_DAYS (db.php). The address is
// freed and stops being a target for repeat verification mail.
try {
    $swept = sweep_unverified_accounts();
    if ($swept) echo 'Removed ' . count($swept) . ' unverified sign-up(s): ' . implode(', ', $swept) . "\n";
} catch (Exception $e) { error_log('GameNight cron: the unverified sign-up sweep failed: ' . $e->getMessage()); }

// Notification dedup: older than 30 days, plus rows for deleted events.
// (Column is sent_at, not created_at — earlier version had this wrong and silently pruned nothing.)
$pruned += $db->exec("DELETE FROM event_notifications_sent WHERE sent_at < datetime('now', '-30 days')");
$pruned += $db->exec("DELETE FROM event_notifications_sent WHERE event_id NOT IN (SELECT id FROM events)");

// Logs: older than 90 days
$pruned += $db->exec("DELETE FROM sms_log WHERE created_at < datetime('now', '-90 days')");
// Connected-app registrations (a fetched client document or /oauth/register)
// that never got a token in 30 days are dropped (v1.38.0): both can be made
// by anyone before signing in, and nothing else ever removed them.
try { $pruned += $db->exec("DELETE FROM oauth_clients WHERE created_at < datetime('now', '-30 days')
                             AND id NOT IN (SELECT client_id FROM api_tokens WHERE client_id IS NOT NULL)
                             AND id NOT IN (SELECT client_pk FROM oauth_codes)"); } catch (Exception $e) {}
try { $pruned += $db->exec("DELETE FROM confirm_codes WHERE expires_at < datetime('now', '-1 day')"); } catch (Exception $e) {}
// Guest (signed-out) standalone timers nobody has touched in a week (v1.39.0).
try { $pruned += $db->exec("DELETE FROM timer_state WHERE user_id = 0 AND session_id < 0 AND updated_at < datetime('now', '-7 days')"); } catch (Exception $e) {}
// 35 days: enough to count a calendar month of a host's sends.
try { $pruned += $db->exec("DELETE FROM host_sends WHERE created_at < datetime('now', '-35 days')"); } catch (Exception $e) {}
// Sticky SMS conversation bindings: stale after 30 days or when the event is gone.
try { $pruned += $db->exec("DELETE FROM sms_conversation_bind WHERE updated_at < datetime('now', '-30 days') OR event_id NOT IN (SELECT id FROM events)"); } catch (Exception $e) {}
// Unanswered "which event?" questions (30-min TTL is enforced at read; this is the sweep).
try { $pruned += $db->exec("DELETE FROM sms_pending_conv WHERE created_at < datetime('now', '-1 day')"); } catch (Exception $e) {}
$pruned += $db->exec("DELETE FROM activity_log WHERE created_at < datetime('now', '-90 days')");
try { $pruned += $db->exec("DELETE FROM user_notifications WHERE created_at < datetime('now', '-90 days')"); } catch (Exception $e) {}

// API request log: older than 30 days. Dominant table by row count (~28k/day);
// rate limiting only needs the last minute, so 30d is purely forensic headroom.
$pruned += $db->exec("DELETE FROM api_request_log WHERE created_at < datetime('now', '-30 days')");
// FinalTable deliveries seen: the dedupe only needs the day a retry can span.
try { $pruned += $db->exec("DELETE FROM finaltable_deliveries WHERE received_at < datetime('now', '-30 days')"); } catch (Exception $e) {}
// Heal contact links pointing at deleted accounts — they'd otherwise render as
// "Linked" with a Message button that leads nowhere.
try { $db->exec("UPDATE user_contacts SET linked_user_id = NULL
                 WHERE linked_user_id IS NOT NULL AND linked_user_id NOT IN (SELECT id FROM users)"); } catch (Exception $e) {}

// Banned addresses (v1.47.0): drop the bans whose time is up, count the
// requests turned away since the last run, and rewrite the two files the ban
// is enforced from (ip_ban_enforce() and the host's firewall helper read them).
try { $pruned += ip_bans_maintain(); } catch (Throwable $e) { error_log('GameNight cron: banned-address upkeep failed: ' . $e->getMessage()); }

// Short links: older than 90 days
$pruned += $db->exec("DELETE FROM short_links WHERE created_at < datetime('now', '-90 days')");

// timer_state: drop event-linked rows whose poker_session is gone. Standalone
// rows use negative sentinel session_ids and must be preserved.
$pruned += $db->exec("DELETE FROM timer_state WHERE session_id > 0 AND session_id NOT IN (SELECT id FROM poker_sessions)");

// ── 4b. Sweep orphaned Tournament Timer uploads ──────────────────────────────
// A timer image or sound only becomes "referenced" when the layout using it is
// SAVED. Upload one and abandon it (swap a background before saving, replace a
// sound with another) and it is invisible to the delete-time GC in
// timer_layouts_dl.php, which only sweeps names the deleted layout referenced. Left
// alone those files sit on disk forever.
//
// This unlinks real files, so it is deliberately conservative:
//   - References are matched by BASENAME against the raw stored text. Slashes
//     are escaped inside the layout JSON (`\/uploads\/…`), so path matching
//     silently matches nothing; the 16-random-byte basename does not have that
//     problem and cannot collide.
//   - EVERY column that can hold one of these paths is consulted, not just
//     timer_layouts: chip photos live in the same folder but are referenced from
//     poker_sessions.chip_set / payout_structures.chip_set (see
//     pk_clean_chip_set()). A new column storing one of these paths MUST be
//     added here or its files will be swept 24h later.
//   - activity_log is deliberately NOT a reference: it records the upload, it
//     does not use the file.
//   - Files newer than 24h are never touched, so an upload belonging to an edit
//     in progress is safe.
//   - Any DB error aborts the whole sweep before a single unlink: an empty
//     reference set from a failed query must never read as "delete everything".
$swept = 0;
try {
    $refs = '';
    $sources = [
        ['timer_layouts',     'layout'],
        ['poker_sessions',    'chip_set'],
        ['payout_structures', 'chip_set'],
        ['dm_messages',       'attachment'],   // message pictures (uploads/dm), v1.13.0
        ['comments',          'attachment'],   // comment pictures (uploads/comments), v1.13.0
    ];
    foreach ($sources as [$tbl, $col]) {
        try {
            foreach ($db->query("SELECT \"$col\" FROM \"$tbl\" WHERE \"$col\" IS NOT NULL")->fetchAll() as $r) {
                $refs .= (string)$r[$col] . "\n";
            }
        } catch (Exception $e) {
            // A missing table/column is fine (older installs); a real failure is
            // not — bail rather than sweep against an incomplete reference set.
            if (stripos($e->getMessage(), 'no such') === false) throw $e;
        }
    }
    $cutoff = time() - 86400;
    foreach (['timer_layouts', 'timer_sounds', 'dm', 'comments'] as $sub) {
        $dir = __DIR__ . '/uploads/' . $sub;
        if (!is_dir($dir)) continue;
        foreach ((array)scandir($dir) as $f) {
            if ($f === '.' || $f === '..') continue;
            // Never anything that could be a path, and never a dotfile.
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,159}$/', $f)) continue;
            $path = $dir . '/' . $f;
            if (!is_file($path) || is_link($path)) continue;
            if (filemtime($path) > $cutoff) continue;   // too new to judge
            if (strpos($refs, $f) !== false) continue;  // referenced somewhere
            if (@unlink($path)) {
                $swept++;
                error_log("cron: swept orphaned upload $sub/$f");
            }
        }
    }
} catch (\Throwable $e) {
    error_log('cron timer upload sweep failed (no files removed this run): ' . $e->getMessage());
}
if ($swept > 0) echo "Swept $swept orphaned timer upload(s).\n";

// Weekly VACUUM so deleted pages actually return to the OS. SQLite VACUUM rewrites
// the whole file, so we gate it to once per week via a site_settings timestamp.
try {
    $last_vacuum = (int)get_setting('last_vacuum_ts', '0');
    if (time() - $last_vacuum > 7 * 86400) {
        $db->exec('VACUUM');
        set_setting('last_vacuum_ts', (string)time());
        echo "Vacuumed.\n";
    }
} catch (Exception $e) {
    error_log('cron vacuum failed: ' . $e->getMessage());
}

// Check GitHub for a newer release (at most once per 24h). Guarded so a network
// hang or error can never break the rest of cron. Admins see a nav dot when behind.
try {
    run_update_check();
} catch (\Throwable $e) {
    error_log('cron update check failed: ' . $e->getMessage());
}

echo "OK: done.\n";
