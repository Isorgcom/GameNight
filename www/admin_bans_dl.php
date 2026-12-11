<?php
/**
 * Admin: banned addresses (POST → JSON). The page is admin_bans.php; the logic
 * is in _ip_bans.php and, for the list itself and its enforcement, db.php.
 *
 * Actions: list | check | add | update | delete. Every answer that is not a
 * question carries the whole list and the firewall line, so the page redraws
 * from one place. The three that change the list need the admin's own password
 * within the last 10 minutes (admin_reauth_required(), v1.37.0): on a server
 * running the firewall helper, this list is what the firewall drops.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_ip_bans.php';

header('Content-Type: application/json');

$current = require_login();
if (($current['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Access denied.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid request token.']);
    exit;
}

$action = (string)($_POST['action'] ?? '');

/** Send the answer with the current list attached, and stop. */
function ip_bans_dl_answer(array $r): void {
    echo json_encode($r + ip_bans_admin_payload(), JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Stop with "ask for the password" unless the 10-minute window is open or the posted password opens it. */
function ip_bans_dl_reauth(int $admin_id): void {
    $msg = admin_reauth_required($admin_id);
    if ($msg === null) return;
    // 'error' only when a password was sent and was wrong; the first ask has nothing to complain about.
    $tried = (string)($_POST['admin_password'] ?? '') !== '';
    echo json_encode(['ok' => false, 'reauth' => true, 'error' => $tried ? $msg : '']);
    exit;
}

// Expired bans go, and refusals since the last look are counted, before anything is read or changed.
try {
    ip_bans_maintain();
} catch (Throwable $e) {
    error_log('GameNight: banned-address upkeep failed: ' . $e->getMessage());
}

if ($action === 'list') {
    ip_bans_dl_answer(['ok' => true]);
}

if ($action === 'check') {
    ip_bans_dl_answer(ip_bans_admin_check((string)($_POST['address'] ?? '')));
}

if ($action === 'add' || $action === 'update' || $action === 'delete') {
    ip_bans_dl_reauth((int)$current['id']);
    try {
        if ($action === 'add') {
            $r = ip_bans_admin_add(
                $current,
                (string)($_POST['addresses'] ?? ''),
                (string)($_POST['note'] ?? ''),
                (string)($_POST['expiry'] ?? ''),
                !empty($_POST['widen']),
                !empty($_POST['confirmed'])
            );
        } elseif ($action === 'update') {
            $r = ip_bans_admin_update($current, (int)($_POST['id'] ?? 0), (string)($_POST['note'] ?? ''), (string)($_POST['expiry'] ?? ''));
        } else {
            $r = ip_bans_admin_delete($current, (int)($_POST['id'] ?? 0));
        }
    } catch (Throwable $e) {
        // Most likely the export: the table changed but a file beside the
        // database could not be rewritten. Say so; cron retries the export.
        error_log('GameNight: banned-address change failed: ' . $e->getMessage());
        $r = ['ok' => false, 'error' => 'That did not finish: ' . $e->getMessage() . '. Reload the page to see what was saved.'];
    }
    ip_bans_dl_answer($r);
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
