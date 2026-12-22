<?php
/**
 * cron_drain.php — Fast drain of the pending_notifications queue.
 *
 * Invoked immediately after an enqueue via shell_exec(... &) so notifications
 * deliver in seconds instead of waiting up to 5 min for the next cron.php tick.
 * Also reachable via HTTP for the regular cron to call as a fallback.
 *
 * Handles every notify_type via dispatch_queued_notification(). Honors
 * scheduled_for (NULL = send ASAP; a future timestamp skips the row).
 * Also sends the chat (direct message) alerts, which have no queue row of
 * their own: messages_dl.php starts this drain after a send.
 *
 * Protected by the same cron_token as cron.php. The CLI spawn
 * (drain_queue_async) hands the token over in the CRON_TOKEN environment
 * variable, never as an argument (arguments are readable through /proc by
 * every user on the host); HTTP calls send the X-Cron-Token header, or
 * ?token= as the fallback cron.php also accepts.
 *
 * Safe to run concurrently with cron.php — the drain UPDATEs attempted_at
 * before sending, so duplicate invocations see 0 claimed rows.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/_notifications.php';

$cron_token = get_setting('cron_token', '');
$provided = (string)((getenv('CRON_TOKEN') ?: '') ?: ($_SERVER['HTTP_X_CRON_TOKEN'] ?? ($_GET['token'] ?? '')));
if ($cron_token === '' || $provided === '' || !hash_equals($cron_token, $provided)) {
    http_response_code(403);
    exit('Forbidden');
}

if (get_setting('notifications_enabled', '0') !== '1') {
    exit("OK: notifications disabled.\n");
}

// If the drain was paused recently due to a provider rate-limit, skip this run.
if (is_drain_paused()) {
    exit("Paused (provider rate limit).\n");
}

$db = get_db();

// Chat alerts first: a member who is not looking at a conversation is emailed
// or texted about a new message now, not at the next 5-minute sweep
// (dm_alert_drain() in _dm.php holds the rule, and claims each alert so this
// run and the sweep cannot both send it). They go ahead of the queue because
// there are few of them and a long invitation run must not hold them up.
$dm_alerts = 0;
try {
    require_once __DIR__ . '/sms.php';
    require_once __DIR__ . '/_dm.php';
    $dm_alerts = dm_alert_drain($db);
} catch (Throwable $e) {
    error_log('cron_drain dm alert drain failed: ' . $e->getMessage());
}

// League posts sent to the members (_league_post_notify.php): a big league
// is sent in one run here, up to 500 people; the 5-minute sweep picks up the rest.
$league_posts = 0;
try {
    require_once __DIR__ . '/sms.php';
    require_once __DIR__ . '/_league_post_notify.php';
    $league_posts = league_post_drain($db, 500);
} catch (Throwable $e) {
    error_log('cron_drain league post drain failed: ' . $e->getMessage());
}

// Replies to posts (_post_social.php): the email or text for a reply, or
// for the replies counted inside someone's hour once it is up.
$post_replies = 0;
try {
    require_once __DIR__ . '/sms.php';
    require_once __DIR__ . '/_post_social.php';
    $post_replies = post_reply_sweep($db, 300);
} catch (Throwable $e) {
    error_log('cron_drain post reply sweep failed: ' . $e->getMessage());
}

// Pick up unsent rows that are either unscheduled or due.
$pending = $db->prepare(
    "SELECT id, event_id, username, user_id, notify_type, occurrence_date, payload
     FROM pending_notifications
     WHERE attempted_at IS NULL
       AND attempts < 3
       AND (scheduled_for IS NULL OR scheduled_for <= CURRENT_TIMESTAMP)
     ORDER BY COALESCE(scheduled_for, created_at), id
     LIMIT 100"
);
$pending->execute();
$rows = $pending->fetchAll();

$sent = 0;
$failed = 0;
foreach ($rows as $qrow) {
    // Atomically claim the row: only the drain whose UPDATE actually flips
    // attempted_at (NULL → now) proceeds. A concurrent drain's UPDATE matches
    // zero rows (attempted_at already set), so rowCount() is 0 and it skips —
    // preventing the same notification from being sent twice. (A SELECT for
    // "attempted_at IS NOT NULL" is NOT sufficient: it's true for the loser too.)
    $claim = $db->prepare("UPDATE pending_notifications SET attempted_at = CURRENT_TIMESTAMP, attempts = attempts + 1 WHERE id = ? AND attempted_at IS NULL");
    $claim->execute([(int)$qrow['id']]);
    if ($claim->rowCount() < 1) continue;

    try {
        if (dispatch_queued_notification($db, $qrow)) {
            // Success — reset attempts so history rows don't block the 3-attempt cap
            $db->prepare("UPDATE pending_notifications SET attempts = 0 WHERE id = ?")
               ->execute([(int)$qrow['id']]);
            $sent++;
        } else {
            $db->prepare("UPDATE pending_notifications SET attempted_at = NULL WHERE id = ?")
               ->execute([(int)$qrow['id']]);
            $failed++;
        }
    } catch (Throwable $e) {
        // Release the claim so cron can retry it
        $db->prepare("UPDATE pending_notifications SET attempted_at = NULL WHERE id = ?")
           ->execute([(int)$qrow['id']]);
        $failed++;
        // If the provider indicated rate-limit, pause the whole drain to protect the account.
        if (looks_like_rate_limit($e->getMessage())) {
            pause_drain_on_rate_limit();
            break;
        }
    }
}

echo "Drain: $sent sent, $failed failed" . ($dm_alerts > 0 ? ", $dm_alerts chat alert(s)" : '') . ($league_posts > 0 ? ", $league_posts league post(s)" : '') . ($post_replies > 0 ? ", $post_replies post reply notice(s)" : '') . ".\n";
