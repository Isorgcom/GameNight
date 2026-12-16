<?php
require_once __DIR__ . '/auth.php';

$current = require_login();
if ($current['role'] !== 'admin') {
    http_response_code(403);
    exit('Access denied.');
}

$db = get_db();

// Named timezones (shared with user account settings) — DST-aware where applicable
$tz_offsets = get_timezone_options();

session_start_safe();
$flash = ['type' => '', 'msg' => ''];
if (!empty($_SESSION['flash'])) {
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
}

$tab = in_array($_GET['tab'] ?? '', ['dashboard', 'general', 'appearance', 'logs', 'users', 'email']) ? $_GET['tab'] : 'dashboard';

// ── WAHA AJAX actions (handled before main POST to guarantee JSON response) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['waha_status', 'waha_start', 'waha_stop', 'waha_qr', 'waha_logout'], true)) {
    header('Content-Type: application/json');
    if (!csrf_verify()) { echo json_encode(['ok' => false, 'error' => 'CSRF token mismatch']); exit; }
    $action = $_POST['action'];
    // fall through to WAHA handler below
}

// ── Activity snapshot (AJAX, JSON) — polled by the admin Activity tab ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'activity_snapshot') {
    header('Content-Type: application/json');
    if (!csrf_verify()) { echo json_encode(['ok' => false, 'error' => 'CSRF token mismatch']); exit; }
    echo json_encode(['ok' => true, 'data' => admin_activity_snapshot($db)]);
    exit;
}

// ── POST ─────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $post_tab = $_POST['tab'] ?? 'general';
    if (!csrf_verify()) {
        // For WAHA actions we already handled above; for others show flash
        if (!in_array($_POST['action'] ?? '', ['waha_status', 'waha_start', 'waha_stop', 'waha_qr', 'waha_logout'], true)) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid request token.'];
        }
    } else {
        $action = $_POST['action'] ?? '';

        // ── WAHA WhatsApp session management (AJAX, returns JSON) ────────────
        if (in_array($action, ['waha_status', 'waha_start', 'waha_stop', 'waha_qr', 'waha_logout'], true)) {
            header('Content-Type: application/json');
            $waha_url  = get_setting('waha_url', 'http://waha:3000');
            $waha_sess = get_setting('waha_session', 'default');
            require_once __DIR__ . '/sms.php';
            $waha_key  = waha_api_key();
            $waha_headers = ['Content-Type: application/json', 'X-Api-Key: ' . $waha_key];

            if ($action === 'waha_status') {
                $ch = curl_init(rtrim($waha_url, '/') . '/api/sessions/' . urlencode($waha_sess));
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $waha_headers]);
                $resp = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err  = curl_error($ch);
                curl_close($ch);
                if ($err) { echo json_encode(['ok' => false, 'error' => 'Cannot reach WAHA: ' . $err]); exit; }
                if ($code === 404) { echo json_encode(['ok' => true, 'status' => 'STOPPED']); exit; }
                $j = json_decode($resp, true);
                echo json_encode(['ok' => true, 'status' => $j['status'] ?? 'UNKNOWN', 'data' => $j]);
                exit;
            }

            if ($action === 'waha_start') {
                // Inbound replies arrive via the WAHA-level WHATSAPP_HOOK_URL webhook, which
                // carries the ?token= that wa_webhook.php's security gate requires. Do NOT
                // also register a per-session webhook: the one previously set here omitted the
                // token and so was rejected 403 by wa_webhook.php on every inbound message, and
                // a second *working* webhook would double-deliver (double-processing RSVP
                // replies). Start with no per-session webhook.

                // A FAILED session rejects 'start' with 422 ("already started") — it can
                // only be recovered via /restart. Probe first and pick the right call, so
                // this button actually works after a connection failure (July 2026 outage:
                // days of useless 422s from exactly this path).
                $ch = curl_init(rtrim($waha_url, '/') . '/api/sessions/' . urlencode($waha_sess));
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => $waha_headers]);
                $stResp = curl_exec($ch);
                $stCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                $curStatus = ($stCode === 200) ? strtoupper((string)(json_decode($stResp, true)['status'] ?? '')) : '';

                if (in_array($curStatus, ['FAILED', 'STARTING'], true)) {
                    $ch = curl_init(rtrim($waha_url, '/') . '/api/sessions/' . urlencode($waha_sess) . '/restart');
                    curl_setopt_array($ch, [
                        CURLOPT_POST => true, CURLOPT_POSTFIELDS => '',
                        CURLOPT_HTTPHEADER => $waha_headers,
                        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                    ]);
                } else {
                    $payload = json_encode(['name' => $waha_sess]);
                    $ch = curl_init(rtrim($waha_url, '/') . '/api/sessions/start');
                    curl_setopt_array($ch, [
                        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload,
                        CURLOPT_HTTPHEADER => $waha_headers,
                        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                    ]);
                }
                $resp = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                $j = json_decode($resp, true);
                echo json_encode(['ok' => ($code >= 200 && $code < 300), 'status' => $j['status'] ?? null, 'error' => $j['message'] ?? null]);
                exit;
            }

            if ($action === 'waha_stop') {
                $payload = json_encode(['name' => $waha_sess]);
                $ch = curl_init(rtrim($waha_url, '/') . '/api/sessions/stop');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload,
                    CURLOPT_HTTPHEADER => $waha_headers,
                    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
                ]);
                curl_exec($ch);
                curl_close($ch);
                echo json_encode(['ok' => true]);
                exit;
            }

            if ($action === 'waha_logout') {
                // Recover a dead/STOPPED/FAILED session: log out to clear the old
                // WhatsApp credentials, then start so it drops into SCAN_QR_CODE for
                // re-linking. (Plain "Start" can't recover a session whose stored
                // credentials were revoked — it just reconnects to the dead link.)
                $base = rtrim($waha_url, '/') . '/api/sessions/' . urlencode($waha_sess);
                $lo = curl_init($base . '/logout');
                curl_setopt_array($lo, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => $waha_headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
                curl_exec($lo);
                $loErr  = curl_error($lo);
                curl_close($lo);
                if ($loErr) { echo json_encode(['ok' => false, 'error' => 'Cannot reach WAHA: ' . $loErr]); exit; }
                // Nudge it to start (idempotent — a 422 "already started" is fine).
                $st = curl_init($base . '/start');
                curl_setopt_array($st, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => $waha_headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
                curl_exec($st);
                curl_close($st);
                db_log_activity((int)$current['id'], 'reset WhatsApp (WAHA) session for re-link');
                echo json_encode(['ok' => true]);
                exit;
            }

            if ($action === 'waha_qr') {
                $ch = curl_init(rtrim($waha_url, '/') . '/api/' . urlencode($waha_sess) . '/auth/qr');
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => array_merge($waha_headers, ['Accept: application/json'])]);
                $resp = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if ($code >= 200 && $code < 300) {
                    $j = json_decode($resp, true);
                    // WAHA returns { mimetype: "image/png", data: "base64..." }
                    $mime = $j['mimetype'] ?? 'image/png';
                    $data = $j['data'] ?? $j['value'] ?? $j['qr'] ?? null;
                    $qr = null;
                    if ($data) {
                        $qr = str_starts_with($data, 'data:') ? $data : "data:{$mime};base64,{$data}";
                    }
                    echo json_encode(['ok' => true, 'qr' => $qr]);
                } else {
                    echo json_encode(['ok' => false, 'error' => 'QR not available (session may not be in SCAN_QR state)']);
                }
                exit;
            }
        }

        if ($action === 'general') {
            $site_name = trim($_POST['site_name'] ?? '');
            $timezone  = trim($_POST['timezone'] ?? '');
            if ($site_name === '') {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Site name cannot be empty.'];
            } elseif ($timezone !== '' && !in_array($timezone, array_values($tz_offsets))) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid timezone selected.'];
            } else {
                set_setting('site_name', $site_name);
                if ($timezone !== '') {
                    // Re-anchor existing event times so changing the site tz preserves their
                    // real instants (never silently shifts displayed times). Must run before
                    // the new tz is persisted.
                    $old_tz = get_setting('timezone', 'UTC');
                    if ($timezone !== $old_tz) {
                        $rebased = rebase_event_times_for_tz_change($db, $old_tz, $timezone);
                        db_log_activity($current['id'], "changed timezone {$old_tz} -> {$timezone} (re-anchored {$rebased} event(s))");
                    }
                    set_setting('timezone', $timezone);
                }
                set_setting('allow_registration', isset($_POST['allow_registration']) ? '1' : '0');
                set_setting('show_landing_page', isset($_POST['show_landing_page']) ? '1' : '0');
                set_setting('show_upcoming_events', isset($_POST['show_upcoming_events']) ? '1' : '0');
                set_setting('show_calendar', isset($_POST['show_calendar']) ? '1' : '0');
                // Search & Sharing fields, same rules as admin_settings.php.
                if (array_key_exists('seo_title', $_POST))              set_setting('seo_title', mb_substr(trim(strip_tags($_POST['seo_title'])), 0, 70));
                if (array_key_exists('seo_description', $_POST))        set_setting('seo_description', mb_substr(trim(strip_tags($_POST['seo_description'])), 0, 160));
                if (array_key_exists('google_site_verification', $_POST)) set_setting('google_site_verification', seo_verification_token($_POST['google_site_verification']));
                if (array_key_exists('bing_site_verification', $_POST))   set_setting('bing_site_verification', seo_verification_token($_POST['bing_site_verification']));
                db_log_activity($current['id'], 'updated site settings');
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Settings saved.'];
            }
        }

        if ($action === 'clear_logs') {
            $db->exec('DELETE FROM activity_log');
            db_log_activity($current['id'], 'cleared all logs');
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Logs cleared.'];
            $post_tab = 'logs';
        }

        if ($action === 'add') {
            $username = trim($_POST['username'] ?? '');
            $email    = trim($_POST['email'] ?? '');
            $role     = in_array($_POST['role'] ?? '', ['admin', 'user']) ? $_POST['role'] : 'user';
            $password = $_POST['password'] ?? '';
            if ($username === '' || $password === '') {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Username and password are required.'];
            } elseif (strlen($password) < MIN_PASSWORD_LENGTH) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Password must be at least ' . MIN_PASSWORD_LENGTH . ' characters.'];
            } else {
                try {
                    $hash = password_hash($password, PASSWORD_BCRYPT);
                    $db->prepare('INSERT INTO users (username, password_hash, email, role) VALUES (?, ?, ?, ?)')
                       ->execute([$username, $hash, $email ?: null, $role]);
                    db_log_activity($current['id'], "created user: $username");
                    $_SESSION['flash'] = ['type' => 'success', 'msg' => "User \"$username\" created."];
                } catch (PDOException $e) {
                    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Username already exists.'];
                }
            }
            $post_tab = 'users';
        }

        // As in admin_settings.php (v1.37.0): deleting accounts needs the
        // admin's own password once per 10 minutes.
        if (in_array($action, ['delete', 'bulk_delete'], true) && ($reauthErr = admin_reauth_required((int)$current['id']))) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => $reauthErr];
            $action = '';
        }

        if ($action === 'delete') {
            $id  = (int)($_POST['id'] ?? 0);
            $err = null;
            if ($id <= 0) {
                $err = 'Invalid user.';
            } elseif ($id === (int)$current['id']) {
                $err = 'You cannot delete your own account.';
            } else {
                $urow = $db->prepare('SELECT role, username FROM users WHERE id = ?');
                $urow->execute([$id]);
                $urow = $urow->fetch();
                if ($urow && $urow['role'] === 'admin') {
                    $count = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
                    if ($count <= 1) $err = 'Cannot delete the last admin.';
                }
            }
            if ($err) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => $err];
            } else {
                delete_user_account($id);
                db_log_activity($current['id'], 'deleted user: ' . ($urow['username'] ?? $id));
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'User deleted.'];
            }
            $post_tab = 'users';
        }

        if ($action === 'bulk_delete') {
            $ids        = array_map('intval', (array)($_POST['ids'] ?? []));
            $ids        = array_filter($ids, fn($i) => $i > 0 && $i !== (int)$current['id']);
            $deleted    = 0;
            $skipped    = 0;
            $adminCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
            foreach ($ids as $id) {
                $urow = $db->prepare('SELECT role, username FROM users WHERE id = ?');
                $urow->execute([$id]);
                $urow = $urow->fetch();
                if (!$urow) continue;
                if ($urow['role'] === 'admin' && $adminCount <= 1) { $skipped++; continue; }
                if ($urow['role'] === 'admin') $adminCount--;
                delete_user_account($id);
                db_log_activity($current['id'], 'deleted user: ' . $urow['username']);
                $deleted++;
            }
            $msg = "Deleted $deleted user" . ($deleted !== 1 ? 's' : '') . '.';
            if ($skipped) $msg .= " $skipped skipped (last admin).";
            $_SESSION['flash'] = ['type' => $deleted > 0 ? 'success' : 'error', 'msg' => $msg];
            $post_tab = 'users';
        }

        if ($action === 'email_settings') {
            set_setting('smtp_host',      trim($_POST['smtp_host']      ?? ''));
            set_setting('smtp_port',      (string)(int)($_POST['smtp_port'] ?? 587));
            set_setting('smtp_username',  trim($_POST['smtp_username']  ?? ''));
            set_setting('smtp_from',      trim($_POST['smtp_from']      ?? ''));
            set_setting('smtp_from_name', trim($_POST['smtp_from_name'] ?? ''));
            if (trim($_POST['smtp_password'] ?? '') !== '') {
                set_setting('smtp_password', trim($_POST['smtp_password']));
            }
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Email settings saved.'];
            $post_tab = 'email';
        }

        if ($action === 'email_test') {
            require_once __DIR__ . '/mail.php';
            $to      = trim($_POST['test_to']      ?? '');
            $subject = trim($_POST['test_subject'] ?? 'Test Email from ' . get_setting('site_name', 'Game Night'));
            $body    = trim($_POST['test_body']    ?? 'This is a test email. Your SMTP settings are working correctly.');
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid test address.'];
            } else {
                $err = send_email($to, $to, $subject, nl2br(htmlspecialchars($body)), false);
                $_SESSION['flash'] = $err
                    ? ['type' => 'error',   'msg' => 'Send failed: ' . $err]
                    : ['type' => 'success', 'msg' => "Test email sent to $to."];
            }
            $post_tab = 'email';
        }

        if ($action === 'email_compose') {
            require_once __DIR__ . '/mail.php';
            $subject  = trim($_POST['compose_subject'] ?? '');
            $body     = trim($_POST['compose_body'] ?? '');
            $to_type  = $_POST['compose_to'] ?? 'all';

            if ($subject === '' || $body === '') {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Subject and message are required.'];
            } else {
                $recipients = [];
                if ($to_type === 'all') {
                    $rows = $db->query("SELECT email, username FROM users WHERE email IS NOT NULL AND email != ''")->fetchAll();
                    foreach ($rows as $r) $recipients[] = [$r['email'], $r['username']];
                } elseif ($to_type === 'custom') {
                    $addr = trim($_POST['compose_custom'] ?? '');
                    if (filter_var($addr, FILTER_VALIDATE_EMAIL)) $recipients[] = [$addr, $addr];
                    else { $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid email address.']; $post_tab = 'email'; goto done; }
                } else {
                    $uid = (int)$to_type;
                    $row = $db->prepare("SELECT email, username FROM users WHERE id=? AND email IS NOT NULL AND email != ''")->execute([$uid]) ? null : null;
                    $stmt2 = $db->prepare("SELECT email, username FROM users WHERE id=? AND email IS NOT NULL AND email != ''");
                    $stmt2->execute([$uid]);
                    $row = $stmt2->fetch();
                    $stmt2->closeCursor();
                    if ($row) $recipients[] = [$row['email'], $row['username']];
                }

                if (empty($recipients)) {
                    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No valid recipients found.'];
                } else {
                    $sent = 0; $errors = [];
                    $htmlBody = nl2br(htmlspecialchars($body));
                    foreach ($recipients as [$addr, $name]) {
                        $err = send_email($addr, $name, $subject, $htmlBody);
                        if ($err) $errors[] = "$addr: $err";
                        else $sent++;
                    }
                    if ($errors) $_SESSION['flash'] = ['type' => 'error', 'msg' => "$sent sent. Errors: " . implode('; ', $errors)];
                    else $_SESSION['flash'] = ['type' => 'success', 'msg' => "Email sent to $sent recipient" . ($sent !== 1 ? 's' : '') . "."];
                }
            }
            $post_tab = 'email';
        }
        if ($action === 'appearance') {
            foreach (['nav_bg_color', 'nav_text_color', 'accent_color'] as $key) {
                $val = trim($_POST[$key] ?? '');
                if ($val === '' || preg_match('/^#[0-9a-fA-F]{6}$/', $val)) {
                    set_setting($key, $val);
                }
            }
            db_log_activity($current['id'], 'updated appearance colors');
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Colors saved.'];
            $post_tab = 'appearance';
        }

        if ($action === 'banner_upload') {
            if (isset($_FILES['banner']) && $_FILES['banner']['error'] === UPLOAD_ERR_OK) {
                $tmp  = $_FILES['banner']['tmp_name'];
                $mime = mime_content_type($tmp);
                $allowed_mime = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
                if (isset($allowed_mime[$mime]) && $_FILES['banner']['size'] <= 2 * 1024 * 1024) {
                    $ext  = $allowed_mime[$mime];
                    $dest = __DIR__ . '/uploads/banner.' . $ext;
                    foreach (glob(__DIR__ . '/uploads/banner.*') ?: [] as $old) { @unlink($old); }
                    if (move_uploaded_file($tmp, $dest)) {
                        set_setting('banner_path', '/uploads/banner.' . $ext);
                        db_log_activity($current['id'], 'uploaded site banner');
                        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Banner uploaded.'];
                    } else {
                        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Upload failed — check directory permissions.'];
                    }
                } else {
                    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid file. Use JPEG, PNG, GIF, or WebP under 2 MB.'];
                }
            } else {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No file received.'];
            }
            $post_tab = 'appearance';
        }

        if ($action === 'banner_remove') {
            foreach (glob(__DIR__ . '/uploads/banner.*') ?: [] as $f) { @unlink($f); }
            set_setting('banner_path', '');
            db_log_activity($current['id'], 'removed site icon');
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Icon removed.'];
            $post_tab = 'appearance';
        }

        if ($action === 'header_banner_height') {
            $h = (int)($_POST['header_banner_height'] ?? 46);
            $h = max(20, min(200, $h));
            set_setting('header_banner_height', (string)$h);
            db_log_activity($current['id'], 'updated header banner height');
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Banner height saved.'];
            $post_tab = 'appearance';
        }

        if ($action === 'header_banner_upload') {
            if (isset($_FILES['header_banner']) && $_FILES['header_banner']['error'] === UPLOAD_ERR_OK) {
                $tmp  = $_FILES['header_banner']['tmp_name'];
                $mime = mime_content_type($tmp);
                $allowed_mime = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
                if (isset($allowed_mime[$mime]) && $_FILES['header_banner']['size'] <= 4 * 1024 * 1024) {
                    $ext  = $allowed_mime[$mime];
                    $dest = __DIR__ . '/uploads/header_banner.' . $ext;
                    foreach (glob(__DIR__ . '/uploads/header_banner.*') ?: [] as $old) { @unlink($old); }
                    if (move_uploaded_file($tmp, $dest)) {
                        set_setting('header_banner_path', '/uploads/header_banner.' . $ext);
                        db_log_activity($current['id'], 'uploaded header banner');
                        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Header banner uploaded.'];
                    } else {
                        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Upload failed — check directory permissions.'];
                    }
                } else {
                    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid file. Use JPEG, PNG, GIF, or WebP under 4 MB.'];
                }
            } else {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No file received.'];
            }
            $post_tab = 'appearance';
        }

        if ($action === 'header_banner_remove') {
            foreach (glob(__DIR__ . '/uploads/header_banner.*') ?: [] as $f) { @unlink($f); }
            set_setting('header_banner_path', '');
            db_log_activity($current['id'], 'removed header banner');
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Header banner removed.'];
            $post_tab = 'appearance';
        }

        done:
    }
    header("Location: /admin_settings.php?tab=$post_tab");
    exit;
}

// ── Logs data ─────────────────────────────────────────────────────────────────
$local_tz = new DateTimeZone(display_timezone());
$page     = max(1, (int)($_GET['page'] ?? 1));
$per_page = 50;
$offset   = ($page - 1) * $per_page;
$log_total = (int)$db->query('SELECT COUNT(*) FROM activity_log')->fetchColumn();
$log_pages = max(1, (int)ceil($log_total / $per_page));
$log_rows  = $db->prepare("
    SELECT a.action, a.ip, a.created_at, u.username
    FROM   activity_log a
    JOIN   users u ON u.id = a.user_id
    ORDER  BY a.id DESC
    LIMIT  ? OFFSET ?
");
$log_rows->execute([$per_page, $offset]);
$log_rows = $log_rows->fetchAll();

$site_name = get_setting('site_name', 'Game Night');
$timezone  = get_setting('timezone', 'UTC');
$token     = csrf_token();

// ── Users data ───────────────────────────────────────────────────────────────
$users = $db->query('SELECT id, username, email, role, created_at, last_login FROM users ORDER BY id')->fetchAll();

// ── Dashboard stats ───────────────────────────────────────────────────────────
$dash_users  = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
$dash_logins = (int)$db->query("SELECT COUNT(*) FROM activity_log WHERE action = 'login'")->fetchColumn();
$dash_events = (int)$db->query('SELECT COUNT(*) FROM activity_log')->fetchColumn();
$dash_posts  = (int)$db->query('SELECT COUNT(*) FROM posts')->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .hint { font-size: .78rem; color: var(--fg-64748b, #64748b); margin-top: .35rem; }

        .tabs {
            display: flex;
            gap: 0;
            border-bottom: 2px solid var(--bd-e2e8f0, #e2e8f0);
            margin-bottom: 1.75rem;
        }
        .tab-btn {
            padding: .6rem 1.25rem;
            font-size: .9rem;
            font-weight: 500;
            color: var(--fg-64748b, #64748b);
            background: none;
            border: none;
            border-bottom: 2px solid transparent;
            margin-bottom: -2px;
            cursor: pointer;
            text-decoration: none;
        }
        .tab-btn:hover { color: var(--fg-1e293b, #1e293b); }
        .tab-btn.active { color: var(--fg-2563eb, #2563eb); border-bottom-color: #2563eb; font-weight: 600; }

        .tab-panel { display: none; }
        .tab-panel.active { display: block; }

        .pagination { display:flex; gap:.4rem; margin-top:1rem; flex-wrap:wrap; }
        .pagination a, .pagination span {
            display:inline-block; padding:.3rem .75rem; border-radius:6px;
            font-size:.82rem; border:1px solid var(--bd-e2e8f0, #e2e8f0);
        }
        .pagination a { color:var(--fg-2563eb, #2563eb); }
        .pagination a:hover { background:var(--bg-eff6ff, #eff6ff); text-decoration:none; }
        .pagination .current { background:#2563eb; color:#fff; border-color:#2563eb; }

        /* ── Users tab ── */
        #bulkBar {
            display: none; align-items: center; gap: .75rem;
            background: var(--bg-eff6ff, #eff6ff); border: 1px solid var(--bd-bfdbfe, #bfdbfe);
            border-radius: 8px; padding: .5rem 1rem;
            font-size: .875rem; color: var(--fg-1e40af, #1e40af); margin-bottom: 1rem;
        }
        #bulkBar .bulk-label { font-weight: 600; }
        .cb-col { width: 40px; text-align: center; }
        input[type="checkbox"] { width: 16px; height: 16px; cursor: pointer; accent-color: #2563eb; }
        .action-btns { display: flex; gap: .4rem; }
        .btn-icon {
            display: inline-flex; align-items: center; justify-content: center;
            width: 32px; height: 32px; border-radius: 7px; font-size: 1rem;
            border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); background: var(--bg-ffffff, #ffffff); cursor: pointer;
            color: var(--fg-475569, #475569); text-decoration: none;
        }
        .btn-icon:hover { background: var(--bg-f1f5f9, #f1f5f9); border-color: var(--bd-cbd5e1, #cbd5e1); text-decoration: none; color: var(--fg-1e293b, #1e293b); }
        .btn-icon.danger { border-color: var(--bd-fca5a5, #fca5a5); color: var(--fg-ef4444, #ef4444); }
        .btn-icon.danger:hover { background: var(--bg-fee2e2, #fee2e2); border-color: #f87171; }
        .modal-overlay {
            display: none; position: fixed; inset: 0;
            background: rgba(0,0,0,.45); z-index: 200;
            align-items: center; justify-content: center; padding: 1rem;
        }
        .modal-overlay.open { display: flex; }
        .modal {
            background: var(--bg-ffffff, #ffffff); border-radius: 12px;
            box-shadow: 0 20px 60px rgba(0,0,0,.25);
            width: 100%; max-width: 440px; padding: 2rem;
            animation: modalIn .18s ease;
        }
        @keyframes modalIn {
            from { transform: translateY(-12px); opacity: 0; }
            to   { transform: none; opacity: 1; }
        }
        .modal-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 1.5rem; }
        .modal-header h2 { font-size: 1.25rem; }
        .modal-close {
            width: 32px; height: 32px; border-radius: 7px; border: none;
            background: var(--bg-f1f5f9, #f1f5f9); cursor: pointer; font-size: 1.1rem;
            color: var(--fg-475569, #475569); display: flex; align-items: center; justify-content: center;
        }
        .modal-close:hover { background: var(--bg-e2e8f0, #e2e8f0); }
        .modal select {
            width: 100%; padding: .6rem .85rem; border: 1.5px solid var(--bd-e2e8f0, #e2e8f0);
            border-radius: 7px; font-size: .95rem; background: var(--bg-f8fafc, #f8fafc);
        }
        .modal select:focus { border-color: #2563eb; background: var(--bg-ffffff, #ffffff); }
    </style>
</head>
<body>

<?php $nav_active = 'site-settings'; require __DIR__ . '/_nav.php'; ?>

<div role="main" class="dash-wrap">

    <div class="dash-header">
        <h1>Site Settings</h1>
    </div>

    <?php if ($flash['msg']): ?>
        <div class="alert alert-<?= $flash['type'] === 'error' ? 'error' : 'success' ?>"
             style="margin-bottom:1.5rem">
            <?= htmlspecialchars($flash['msg']) ?>
        </div>
    <?php endif; ?>

    <div class="tabs">
        <a href="/admin_settings.php?tab=dashboard"
           class="tab-btn <?= $tab === 'dashboard' ? 'active' : '' ?>">Dashboard</a>
        <a href="/admin_settings.php?tab=general"
           class="tab-btn <?= $tab === 'general' ? 'active' : '' ?>">General</a>
        <a href="/admin_settings.php?tab=appearance"
           class="tab-btn <?= $tab === 'appearance' ? 'active' : '' ?>">Appearance</a>
        <a href="/admin_settings.php?tab=logs"
           class="tab-btn <?= $tab === 'logs' ? 'active' : '' ?>">Logs</a>
        <a href="/admin_settings.php?tab=users"
           class="tab-btn <?= $tab === 'users' ? 'active' : '' ?>">Users</a>
        <a href="/admin_settings.php?tab=email"
           class="tab-btn <?= $tab === 'email' ? 'active' : '' ?>">Email</a>
    </div>

    <!-- ── Dashboard tab ── -->
    <div class="tab-panel <?= $tab === 'dashboard' ? 'active' : '' ?>">

        <p style="color:var(--fg-64748b, #64748b);font-size:.875rem;margin-bottom:1.5rem">
            Welcome back, <?= htmlspecialchars($current['username']) ?>.
            <?php if ($current['last_login']): ?>
                Last login: <?= htmlspecialchars($current['last_login']) ?>
            <?php endif; ?>
        </p>

        <div class="stats">
            <div class="stat-card">
                <div class="label">Total Users</div>
                <div class="value"><?= $dash_users ?></div>
            </div>
            <div class="stat-card">
                <div class="label">Total Logins</div>
                <div class="value"><?= $dash_logins ?></div>
            </div>
            <div class="stat-card">
                <div class="label">Log Entries</div>
                <div class="value"><?= $dash_events ?></div>
            </div>
            <div class="stat-card">
                <div class="label">Posts</div>
                <div class="value"><?= $dash_posts ?></div>
            </div>
        </div>

        <div style="display:flex;gap:.75rem;margin-top:1.5rem">
            <a href="/admin_settings.php?tab=users" class="btn btn-primary">Manage Users</a>
            <a href="/admin_settings.php?tab=logs" class="btn btn-outline">View Logs</a>
        </div>

    </div>

    <!-- ── General tab ── -->
    <div class="tab-panel <?= $tab === 'general' ? 'active' : '' ?>">
        <div class="card" style="max-width:480px">
            <h2>General</h2>
            <p class="subtitle">Basic site-wide configuration.</p>
            <form method="post" action="/admin_settings.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="general">
                <input type="hidden" name="tab" value="general">
                <div class="form-group">
                    <label for="site_name">Site Name</label>
                    <input type="text" id="site_name" name="site_name"
                           value="<?= htmlspecialchars($site_name) ?>"
                           autocomplete="off" required>
                    <p class="hint">Shown in the nav bar, page titles, and footer.</p>
                </div>
                <div class="form-group">
                    <label for="timezone">Timezone</label>
                    <select id="timezone" name="timezone" style="width:100%;padding:.6rem .85rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;font-size:.95rem;background:var(--bg-f8fafc, #f8fafc)">
                        <?php foreach ($tz_offsets as $label => $tz_id): ?>
                            <option value="<?= htmlspecialchars($tz_id) ?>"
                                <?= $tz_id === $timezone ? 'selected' : '' ?>>
                                <?= htmlspecialchars($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="hint">Current server time: <strong><?= date('Y-m-d H:i:s') ?></strong></p>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label style="display:flex;align-items:center;gap:.6rem;cursor:pointer;font-weight:500">
                        <input type="checkbox" name="allow_registration" value="1"
                               <?= get_setting('allow_registration', '1') === '1' ? 'checked' : '' ?>
                               style="width:16px;height:16px;accent-color:#2563eb">
                        Allow new user registration
                    </label>
                    <p class="hint">When unchecked, the Sign Up page returns a 403 and the link is hidden from the login page.</p>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label style="display:flex;align-items:center;gap:.6rem;cursor:pointer;font-weight:500">
                        <input type="checkbox" name="show_upcoming_events" value="1"
                               <?= get_setting('show_upcoming_events', '1') === '1' ? 'checked' : '' ?>
                               style="width:16px;height:16px;accent-color:#2563eb">
                        Show &ldquo;Upcoming Events&rdquo; on the landing page
                    </label>
                    <p class="hint">When unchecked, the upcoming-events section is hidden for all visitors.</p>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label style="display:flex;align-items:center;gap:.6rem;cursor:pointer;font-weight:500">
                        <input type="checkbox" name="show_calendar" value="1"
                               <?= get_setting('show_calendar', '1') === '1' ? 'checked' : '' ?>
                               style="width:16px;height:16px;accent-color:#2563eb">
                        Enable Calendar
                    </label>
                    <p class="hint">When unchecked, the Calendar page is disabled and the nav link is hidden.</p>
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;margin-top:.25rem">
                    Save
                </button>
            </form>
        </div>
    </div>

    <!-- ── Appearance tab ── -->
    <div class="tab-panel <?= $tab === 'appearance' ? 'active' : '' ?>">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:1.5rem;align-items:start;max-width:860px">

            <!-- Colors -->
            <div class="card">
                <h2>Colors</h2>
                <p class="subtitle">Customize the nav bar. Leave a field blank to use the default.</p>
                <form method="post" action="/admin_settings.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="appearance">
                    <input type="hidden" name="tab" value="appearance">
                    <div class="form-group">
                        <label>Nav Background</label>
                        <div style="display:flex;gap:.5rem;align-items:center">
                            <input type="color" id="nav_bg_picker"
                                   value="<?= htmlspecialchars(get_setting('nav_bg_color','') ?: '#0f172a') ?>"
                                   style="width:40px;height:38px;padding:2px;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;cursor:pointer;flex-shrink:0"
                                   data-act-input="syncTextPreview" data-input-a1="nav_bg_color" data-input-a2="@value">
                            <input type="text" name="nav_bg_color" id="nav_bg_color"
                                   value="<?= htmlspecialchars(get_setting('nav_bg_color','')) ?>"
                                   placeholder="#0f172a" maxlength="7" style="flex:1"
                                   data-act-input="syncPickerPreview" data-input-a1="nav_bg_picker" data-input-a2="@value">
                            <button type="button" class="btn btn-outline btn-sm"
                                    data-act="resetColor" data-a1="nav_bg_color" data-a2="nav_bg_picker" data-a3="#0f172a">Default</button>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Brand / Logo Text Color</label>
                        <div style="display:flex;gap:.5rem;align-items:center">
                            <input type="color" id="nav_text_picker"
                                   value="<?= htmlspecialchars(get_setting('nav_text_color','') ?: '#ffffff') ?>"
                                   style="width:40px;height:38px;padding:2px;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;cursor:pointer;flex-shrink:0"
                                   data-act-input="syncTextPreview" data-input-a1="nav_text_color" data-input-a2="@value">
                            <input type="text" name="nav_text_color" id="nav_text_color"
                                   value="<?= htmlspecialchars(get_setting('nav_text_color','')) ?>"
                                   placeholder="#ffffff" maxlength="7" style="flex:1"
                                   data-act-input="syncPickerPreview" data-input-a1="nav_text_picker" data-input-a2="@value">
                            <button type="button" class="btn btn-outline btn-sm"
                                    data-act="resetColor" data-a1="nav_text_color" data-a2="nav_text_picker" data-a3="#ffffff">Default</button>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Accent Color</label>
                        <div style="display:flex;gap:.5rem;align-items:center">
                            <input type="color" id="accent_picker"
                                   value="<?= htmlspecialchars(get_setting('accent_color','') ?: '#2563eb') ?>"
                                   style="width:40px;height:38px;padding:2px;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;cursor:pointer;flex-shrink:0"
                                   data-act-input="syncTextPreview" data-input-a1="accent_color" data-input-a2="@value">
                            <input type="text" name="accent_color" id="accent_color"
                                   value="<?= htmlspecialchars(get_setting('accent_color','')) ?>"
                                   placeholder="#2563eb" maxlength="7" style="flex:1"
                                   data-act-input="syncPickerPreview" data-input-a1="accent_picker" data-input-a2="@value">
                            <button type="button" class="btn btn-outline btn-sm"
                                    data-act="resetColor" data-a1="accent_color" data-a2="accent_picker" data-a3="#2563eb">Default</button>
                        </div>
                        <p class="hint">Used for buttons, active links, and highlights across the site.</p>
                    </div>
                    <button type="submit" class="btn btn-primary" style="width:100%">Save Colors</button>
                </form>
            </div>

            <!-- Site Icon / Logo -->
            <div class="card">
                <h2>Site Icon / Logo</h2>
                <p class="subtitle">Shown in the top-left nav bar, used as the browser tab icon (favicon), and set in the middle of every QR code the site draws. JPEG, PNG, GIF, or WebP &mdash; max 2 MB.</p>
                <?php $banner_path = get_setting('banner_path', ''); ?>
                <?php if ($banner_path): ?>
                <div style="background:<?= htmlspecialchars(get_setting('nav_bg_color','') ?: '#0f172a') ?>;padding:.65rem 1rem;border-radius:8px;margin-bottom:.85rem;display:flex;align-items:center">
                    <img src="<?= htmlspecialchars($banner_path) ?>?v=<?= time() ?>"
                         alt="Current icon" style="max-height:40px;max-width:100%;display:block">
                </div>
                <form method="post" action="/admin_settings.php" style="margin-bottom:1rem">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="banner_remove">
                    <input type="hidden" name="tab" value="appearance">
                    <button type="submit" class="btn btn-outline"
                            style="color:var(--fg-ef4444, #ef4444);border-color:var(--bd-fca5a5, #fca5a5);font-size:.82rem"
                            data-confirm="Remove the icon?" data-confirm-ok="Remove" data-confirm-danger="1">&#x2715; Remove Icon</button>
                </form>
                <?php endif; ?>
                <form method="post" action="/admin_settings.php" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="banner_upload">
                    <input type="hidden" name="tab" value="appearance">
                    <div class="form-group">
                        <label><?= $banner_path ? 'Replace Icon' : 'Upload Icon' ?></label>
                        <input type="file" name="banner" required
                               accept="image/jpeg,image/png,image/gif,image/webp"
                               style="display:block;width:100%;padding:.45rem 0;font-size:.875rem">
                        <p class="hint">Recommended: square PNG with transparency. 32&ndash;64 px is enough for the nav bar; 200 px or more keeps it sharp inside a QR code.</p>
                    </div>
                    <button type="submit" class="btn btn-primary" style="width:100%">Upload</button>
                </form>
            </div>

            <!-- Header Banner -->
            <div class="card">
                <h2>Header Banner</h2>
                <p class="subtitle">Wide image shown centered below the nav bar on every page. JPEG, PNG, GIF, or WebP &mdash; max 4 MB.</p>
                <?php $header_banner_path = get_setting('header_banner_path', ''); ?>
                <?php if ($header_banner_path): ?>
                <div style="background:var(--bg-f8fafc, #f8fafc);border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;padding:.5rem;margin-bottom:.85rem;text-align:center">
                    <img src="<?= htmlspecialchars($header_banner_path) ?>?v=<?= time() ?>"
                         alt="Current header banner" style="max-height:100px;max-width:100%;display:inline-block">
                </div>
                <form method="post" action="/admin_settings.php" style="margin-bottom:1rem">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="header_banner_remove">
                    <input type="hidden" name="tab" value="appearance">
                    <button type="submit" class="btn btn-outline"
                            style="color:var(--fg-ef4444, #ef4444);border-color:var(--bd-fca5a5, #fca5a5);font-size:.82rem"
                            data-confirm="Remove the header banner?" data-confirm-ok="Remove" data-confirm-danger="1">&#x2715; Remove Header Banner</button>
                </form>
                <?php endif; ?>
                <form method="post" action="/admin_settings.php" style="margin-bottom:1rem">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="header_banner_height">
                    <input type="hidden" name="tab" value="appearance">
                    <div class="form-group">
                        <label for="header_banner_height">Display Height (px)</label>
                        <div style="display:flex;gap:.5rem;align-items:center">
                            <input type="number" id="header_banner_height" name="header_banner_height"
                                   value="<?= (int)get_setting('header_banner_height', '46') ?>"
                                   min="20" max="200" style="width:90px">
                            <button type="submit" class="btn btn-primary btn-sm">Save</button>
                        </div>
                        <p class="hint">Height of the banner in the nav bar. Range: 20&ndash;200 px.</p>
                    </div>
                </form>
                <form method="post" action="/admin_settings.php" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="header_banner_upload">
                    <input type="hidden" name="tab" value="appearance">
                    <div class="form-group">
                        <label><?= $header_banner_path ? 'Replace Header Banner' : 'Upload Header Banner' ?></label>
                        <input type="file" name="header_banner" required
                               accept="image/jpeg,image/png,image/gif,image/webp"
                               style="display:block;width:100%;padding:.45rem 0;font-size:.875rem">
                        <p class="hint">Recommended: wide landscape image.</p>
                    </div>
                    <button type="submit" class="btn btn-primary" style="width:100%">Upload</button>
                </form>
            </div>

        </div>

        <!-- Live preview -->
        <div style="margin-top:1.5rem;max-width:860px">
            <p style="font-size:.82rem;font-weight:600;color:var(--fg-64748b, #64748b);margin-bottom:.5rem;text-transform:uppercase;letter-spacing:.04em">Live Preview</p>
            <div style="border-radius:10px;overflow:hidden;box-shadow:var(--shadow)">
                <div id="previewTop" style="display:flex;align-items:center;justify-content:space-between;padding:0 2rem;height:52px;background:<?= htmlspecialchars(get_setting('nav_bg_color','') ?: '#0f172a') ?>">
                    <span id="previewBrand" style="font-weight:700;font-size:1.15rem;color:<?= htmlspecialchars(get_setting('nav_text_color','') ?: '#ffffff') ?>">
                        <?= $banner_path ? '<img src="' . htmlspecialchars($banner_path) . '" style="max-height:36px;vertical-align:middle">' : htmlspecialchars($site_name) ?>
                    </span>
                    <span style="color:var(--fg-64748b, #64748b);font-size:.875rem"><?= htmlspecialchars($current['username']) ?> &#9776;</span>
                </div>
                <div id="previewLinks" style="height:40px;background:rgba(0,0,0,.2);padding:0 2rem;display:flex;align-items:center;gap:1.5rem">
                    <span id="previewAccent" style="font-size:.9rem;font-weight:600;color:<?= htmlspecialchars(get_setting('accent_color','') ?: 'var(--fg-2563eb, #2563eb)') ?>">Home</span>
                    <span style="font-size:.9rem;color:var(--fg-64748b, #64748b)">Calendar</span>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Logs tab ── -->
    <div class="tab-panel <?= $tab === 'logs' ? 'active' : '' ?>">

        <div style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:1rem;margin-bottom:1.25rem">
            <p style="color:var(--fg-64748b, #64748b);font-size:.875rem;margin:0">
                All user activity &mdash; <?= number_format($log_total) ?> total entries.
            </p>
            <form method="post" action="/admin_settings.php"
                  data-confirm="Clear all log entries? This cannot be undone." data-confirm-danger="1">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="clear_logs">
                <input type="hidden" name="tab" value="logs">
                <button type="submit" class="btn"
                        style="background:#ef4444;color:#fff">Clear Logs</button>
            </form>
        </div>

        <div class="table-card">
            <?php if (empty($log_rows)): ?>
                <p style="padding:1rem 1.5rem;color:var(--fg-64748b, #64748b);font-size:.875rem">No activity recorded yet.</p>
            <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>User</th>
                        <th>Action</th>
                        <th>IP</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($log_rows as $a): ?>
                    <tr>
                        <td style="white-space:nowrap">
                            <?= htmlspecialchars(
                                (new DateTime($a['created_at'], new DateTimeZone('UTC')))
                                    ->setTimezone($local_tz)
                                    ->format('M j, Y g:i A')
                            ) ?>
                        </td>
                        <td><?= htmlspecialchars($a['username']) ?></td>
                        <td><?= htmlspecialchars($a['action']) ?></td>
                        <td><?= htmlspecialchars($a['ip']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <?php if ($log_pages > 1): ?>
            <div style="padding:.75rem 1.5rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">
                <div class="pagination">
                    <?php if ($page > 1): ?>
                        <a href="?tab=logs&page=<?= $page - 1 ?>">&lsaquo; Prev</a>
                    <?php endif; ?>
                    <?php for ($i = max(1, $page - 3); $i <= min($log_pages, $page + 3); $i++): ?>
                        <?php if ($i === $page): ?>
                            <span class="current"><?= $i ?></span>
                        <?php else: ?>
                            <a href="?tab=logs&page=<?= $i ?>"><?= $i ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>
                    <?php if ($page < $log_pages): ?>
                        <a href="?tab=logs&page=<?= $page + 1 ?>">Next &rsaquo;</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- ── Users tab ── -->
    <div class="tab-panel <?= $tab === 'users' ? 'active' : '' ?>">

        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1.25rem;flex-wrap:wrap;gap:1rem">
            <span style="color:var(--fg-64748b, #64748b);font-size:.875rem"><?= count($users) ?> user<?= count($users) !== 1 ? 's' : '' ?></span>
            <button class="btn btn-primary" data-act="openUserModal">+ New User</button>
        </div>

        <div id="bulkBar">
            <span class="bulk-label"><span id="bulkCount">0</span> selected</span>
            <form id="bulkForm" method="post" action="/admin_settings.php"
                  data-confirm="Delete selected users? This cannot be undone." data-confirm-ok="Delete" data-confirm-danger="1">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="bulk_delete">
                <input type="hidden" name="tab" value="users">
                <button type="submit" class="btn btn-sm" style="background:#ef4444;color:#fff">Delete Selected</button>
            </form>
            <button class="btn btn-sm btn-outline" data-act="clearSelection">Clear</button>
        </div>

        <div class="table-card">
            <table id="userTable">
                <thead>
                    <tr>
                        <th class="cb-col"><input type="checkbox" id="selectAll" title="Select all"></th>
                        <th>#</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Last Login</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td class="cb-col">
                            <?php if ((int)$u['id'] !== (int)$current['id']): ?>
                            <input type="checkbox" class="row-check"
                                   name="ids[]" value="<?= (int)$u['id'] ?>" form="bulkForm">
                            <?php endif; ?>
                        </td>
                        <td><?= (int)$u['id'] ?></td>
                        <td><?= htmlspecialchars($u['username']) ?></td>
                        <td><?= htmlspecialchars($u['email'] ?? '') ?></td>
                        <td><span class="badge badge-<?= $u['role'] === 'admin' ? 'admin' : 'user' ?>">
                            <?= htmlspecialchars($u['role']) ?></span></td>
                        <td><?= htmlspecialchars($u['last_login'] ?? 'Never') ?></td>
                        <td>
                            <div class="action-btns">
                                <a href="/user_edit.php?id=<?= (int)$u['id'] ?>"
                                   class="btn-icon" title="Edit">&#9881;</a>
                                <?php if ((int)$u['id'] !== (int)$current['id']): ?>
                                <form method="post" action="/admin_settings.php"
                                      data-confirm="<?= htmlspecialchars('Delete ' . $u['username'] . '?', ENT_QUOTES | ENT_SUBSTITUTE) ?>" data-confirm-ok="Delete" data-confirm-danger="1">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="tab" value="users">
                                    <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                    <button aria-label="Delete" type="submit" class="btn-icon danger" title="Delete">&#128465;</button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

    </div>

    <!-- ── Email tab ── -->
    <div class="tab-panel <?= $tab === 'email' ? 'active' : '' ?>">
        <?php require_once __DIR__ . '/mail.php'; $smtp_configured = get_setting('smtp_host') && get_setting('smtp_username') && get_setting('smtp_from'); ?>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:1.5rem;align-items:start">

            <!-- SMTP Credentials -->
            <div class="card" style="max-width:100%">
                <h2>SMTP Settings</h2>
                <p class="subtitle">Twilio SendGrid: host <code>smtp.sendgrid.net</code>, port <code>587</code>, user <code>apikey</code>.</p>
                <form method="post" action="/admin_settings.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="email_settings">
                    <input type="hidden" name="tab" value="email">
                    <div class="form-group">
                        <label>SMTP Host</label>
                        <input type="text" name="smtp_host" value="<?= htmlspecialchars(get_setting('smtp_host','')) ?>" placeholder="smtp.sendgrid.net">
                    </div>
                    <div class="form-group">
                        <label>Port</label>
                        <input type="number" name="smtp_port" value="<?= htmlspecialchars(get_setting('smtp_port','587')) ?>">
                        <p class="hint">587 = TLS (recommended) &nbsp;&bull;&nbsp; 465 = SSL</p>
                    </div>
                    <div class="form-group">
                        <label>Username</label>
                        <input type="text" name="smtp_username" autocomplete="off" value="<?= htmlspecialchars(get_setting('smtp_username','')) ?>" placeholder="apikey">
                        <p class="hint">SendGrid: literally the word <code>apikey</code></p>
                    </div>
                    <div class="form-group">
                        <label>Password / API Key <span style="color:var(--fg-64748b, #64748b);font-weight:400">(leave blank to keep current)</span></label>
                        <input type="password" name="smtp_password" autocomplete="new-password">
                        <p class="hint">SendGrid: your API key starting with <code>SG.</code></p>
                    </div>
                    <div class="form-group">
                        <label>From Address</label>
                        <input type="email" name="smtp_from" value="<?= htmlspecialchars(get_setting('smtp_from','')) ?>" placeholder="noreply@yourdomain.com">
                    </div>
                    <div class="form-group">
                        <label>From Name</label>
                        <input type="text" name="smtp_from_name" value="<?= htmlspecialchars(get_setting('smtp_from_name', get_setting('site_name',''))) ?>">
                    </div>
                    <div style="display:flex;align-items:center;gap:.75rem">
                        <button type="submit" class="btn btn-primary">Save Settings</button>
                        <?php if ($smtp_configured): ?>
                            <span style="color:var(--fg-16a34a, #16a34a);font-size:.8rem;font-weight:600">&#10003; Configured</span>
                        <?php else: ?>
                            <span style="color:var(--fg-dc2626, #dc2626);font-size:.8rem;font-weight:600">&#9679; Not configured</span>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <!-- Right column: Test + Compose -->
            <div style="display:flex;flex-direction:column;gap:1.5rem">

                <!-- Send Test -->
                <div class="card" style="max-width:100%">
                    <h2>Send Test Email</h2>
                    <p class="subtitle">Verify your SMTP settings are working.</p>
                    <form method="post" action="/admin_settings.php">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                        <input type="hidden" name="action" value="email_test">
                        <input type="hidden" name="tab" value="email">
                        <div class="form-group">
                            <label>To</label>
                            <input type="email" name="test_to" required placeholder="recipient@example.com"
                                   value="<?= htmlspecialchars($current['email'] ?? '') ?>">
                        </div>
                        <div class="form-group">
                            <label>Subject</label>
                            <input type="text" name="test_subject" value="Test Email from <?= htmlspecialchars(get_setting('site_name','Game Night')) ?>">
                        </div>
                        <div class="form-group">
                            <label>Message</label>
                            <textarea name="test_body" rows="3" style="resize:vertical">This is a test email. Your SMTP settings are working correctly.</textarea>
                        </div>
                        <button type="submit" class="btn btn-primary" <?= !$smtp_configured ? 'disabled title="Configure SMTP first"' : '' ?>>Send Test</button>
                    </form>
                </div>

                <!-- Compose -->
                <div class="card" style="max-width:100%">
                    <h2>Compose Email</h2>
                    <p class="subtitle">Send a message to users or any address.</p>
                    <form method="post" action="/admin_settings.php">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                        <input type="hidden" name="action" value="email_compose">
                        <input type="hidden" name="tab" value="email">
                        <div class="form-group">
                            <label>To</label>
                            <select name="compose_to" class="form-select" data-act-change="toggleCustomTo" data-change-a1="@value">
                                <option value="all">All users (with email)</option>
                                <?php foreach ($users as $u): if (!$u['email']) continue; ?>
                                    <option value="<?= (int)$u['id'] ?>"><?= htmlspecialchars($u['username']) ?> &lt;<?= htmlspecialchars($u['email']) ?>&gt;</option>
                                <?php endforeach; ?>
                                <option value="custom">Custom address&hellip;</option>
                            </select>
                        </div>
                        <div class="form-group" id="customToWrap" style="display:none">
                            <label>Email Address</label>
                            <input type="email" name="compose_custom" placeholder="someone@example.com">
                        </div>
                        <div class="form-group">
                            <label>Subject</label>
                            <input type="text" name="compose_subject" required>
                        </div>
                        <div class="form-group">
                            <label>Message</label>
                            <textarea name="compose_body" rows="5" required style="resize:vertical"></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary" style="width:100%" <?= !$smtp_configured ? 'disabled title="Configure SMTP first"' : '' ?>>Send Email</button>
                    </form>
                </div>

            </div><!-- /right col -->
        </div>
    </div>

</div>

<!-- ── New User Modal ── -->
<div class="modal-overlay" id="newUserModal" data-act="overlayClick" data-a1="@event">
    <div class="modal">
        <div class="modal-header">
            <h2>New User</h2>
            <button aria-label="Close" class="modal-close" data-act="closeUserModal" title="Close">&#x2715;</button>
        </div>
        <form method="post" action="/admin_settings.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
            <input type="hidden" name="action" value="add">
            <input type="hidden" name="tab" value="users">
            <div class="form-group">
                <label for="m_username">Username</label>
                <input type="text" id="m_username" name="username" autocomplete="off" required>
            </div>
            <div class="form-group">
                <label for="m_email">Email</label>
                <input type="email" id="m_email" name="email">
            </div>
            <div class="form-group">
                <label for="m_role">Role</label>
                <select id="m_role" name="role">
                    <option value="user">User</option>
                    <option value="admin">Admin</option>
                </select>
            </div>
            <div class="form-group">
                <label for="m_password">Password</label>
                <input type="password" id="m_password" name="password" autocomplete="new-password" required>
            </div>
            <div style="display:flex;gap:.75rem;margin-top:1.5rem">
                <button type="submit" class="btn btn-primary" style="flex:1">Create User</button>
                <button type="button" class="btn btn-outline" data-act="closeUserModal">Cancel</button>
            </div>
        </form>
    </div>
</div>

<?php require __DIR__ . '/_footer.php'; ?>

<script nonce="<?= csp_nonce() ?>">
function openUserModal() {
    document.getElementById('newUserModal').classList.add('open');
    document.getElementById('m_username').focus();
}
function closeUserModal() {
    document.getElementById('newUserModal').classList.remove('open');
}
function overlayClick(e) {
    if (e.target === document.getElementById('newUserModal')) closeUserModal();
}
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeUserModal();
});

const selectAll = document.getElementById('selectAll');
const bulkBar   = document.getElementById('bulkBar');
const bulkCount = document.getElementById('bulkCount');

function getChecked() { return document.querySelectorAll('.row-check:checked'); }
function updateBulkBar() {
    const n = getChecked().length;
    bulkBar.style.display = n > 0 ? 'flex' : 'none';
    bulkCount.textContent = n;
    const all = document.querySelectorAll('.row-check');
    if (selectAll) {
        selectAll.indeterminate = n > 0 && n < all.length;
        selectAll.checked = n > 0 && n === all.length;
    }
}
function clearSelection() {
    document.querySelectorAll('.row-check').forEach(cb => cb.checked = false);
    if (selectAll) selectAll.checked = false;
    updateBulkBar();
}
if (selectAll) {
    selectAll.addEventListener('change', function() {
        document.querySelectorAll('.row-check').forEach(cb => cb.checked = this.checked);
        updateBulkBar();
    });
}
document.querySelectorAll('.row-check').forEach(cb => cb.addEventListener('change', updateBulkBar));

// ── Appearance tab ─────────────────────────────────────────────────────────────
function syncText(textId, val) {
    document.getElementById(textId).value = val;
}
function syncPicker(pickerId, val) {
    if (/^#[0-9a-fA-F]{6}$/.test(val)) {
        document.getElementById(pickerId).value = val;
    }
}
function resetColor(textId, pickerId, defaultVal) {
    document.getElementById(textId).value = '';
    document.getElementById(pickerId).value = defaultVal;
    updatePreview();
}
function updatePreview() {
    const bg   = document.getElementById('nav_bg_color')   ?.value || '#0f172a';
    const text = document.getElementById('nav_text_color') ?.value || '#ffffff';
    const acc  = document.getElementById('accent_color')   ?.value || '#2563eb';
    const top  = document.getElementById('previewTop');
    const brand = document.getElementById('previewBrand');
    const accentEl = document.getElementById('previewAccent');
    if (top)      top.style.background = /^#[0-9a-fA-F]{6}$/.test(bg)   ? bg   : '#0f172a';
    if (brand)    brand.style.color    = /^#[0-9a-fA-F]{6}$/.test(text) ? text : '#ffffff';
    if (accentEl) accentEl.style.color = /^#[0-9a-fA-F]{6}$/.test(acc)  ? acc  : 'var(--fg-2563eb, #2563eb)';
}
</script>
<script nonce="<?= csp_nonce() ?>">
// Named replacements for former inline expressions (CSP step 2, SECURITY.md).
function syncTextPreview(id, val)   { syncText(id, val);   updatePreview(); }
function syncPickerPreview(id, val) { syncPicker(id, val); updatePreview(); }
function setHeaderHeightLabel(val)  { var l = document.getElementById('hh_label'); if (l) l.textContent = val + 'px'; }
function toggleUgImport() {
    var w = document.getElementById('ugImportWrap');
    if (w) w.style.display = (w.style.display === 'none' || !w.style.display) ? '' : 'none';
}
function toggleCustomTo(val) {
    var w = document.getElementById('customToWrap');
    if (w) w.style.display = (val === 'custom') ? '' : 'none';
}
function copyWebhookUrl(btn) {
    pkCopy(document.getElementById('webhook-url-field').value).then(function (ok) {
        btn.textContent = ok ? 'Copied!' : 'Copy failed';
        setTimeout(function () { btn.textContent = 'Copy'; }, 1500);
    });
}
function generateCronToken() {
    var el = document.getElementById('cronTokenInput');
    if (el) el.value = Array.from(crypto.getRandomValues(new Uint8Array(20)))
        .map(function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
}
</script>
</body>
</html>
