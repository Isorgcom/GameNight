<?php
require_once __DIR__ . '/auth.php';

$current = require_login();
if ($current['role'] !== 'admin') {
    http_response_code(403);
    exit('Access denied.');
}

$db = get_db();

// ── CSV Export (must happen before any output) ────────────────────────────────
if (($_GET['action'] ?? '') === 'export_users') {
    $rows = $db->query('SELECT id, username, email, phone, role, preferred_contact, notes, created_at, last_login FROM users ORDER BY id')->fetchAll();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="users_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['id', 'username', 'email', 'phone', 'role', 'preferred_contact', 'notes', 'created_at', 'last_login']);
    foreach ($rows as $r) {
        // csv_cell(): a member's notes or address never opens as a formula.
        fputcsv($out, array_map('csv_cell', [$r['id'], $r['username'], $r['email'] ?? '', $r['phone'] ?? '', $r['role'], $r['preferred_contact'] ?? 'email', $r['notes'] ?? '', $r['created_at'] ?? '', $r['last_login'] ?? '']));
    }
    fclose($out);
    exit;
}

// Named timezones — DST-aware where applicable
$tz_offsets = [
    'UTC-12:00 — International Date Line West'          => 'Etc/GMT+12',
    'UTC-11:00 — American Samoa'                        => 'Pacific/Pago_Pago',
    'UTC-10:00 — Hawaii'                                => 'Pacific/Honolulu',
    'UTC-09:30 — Marquesas Islands'                     => 'Pacific/Marquesas',
    'UTC-09:00 — Alaska'                                => 'America/Anchorage',
    'UTC-08:00 — Pacific Time (US & Canada)'            => 'America/Los_Angeles',
    'UTC-07:00 — Mountain Time (US & Canada)'           => 'America/Denver',
    'UTC-07:00 — Arizona (no DST)'                      => 'America/Phoenix',
    'UTC-06:00 — Central Time (US & Canada)'            => 'America/Chicago',
    'UTC-05:00 — Eastern Time (US & Canada)'            => 'America/New_York',
    'UTC-04:00 — Atlantic Time (Canada)'                => 'America/Halifax',
    'UTC-03:30 — Newfoundland'                          => 'America/St_Johns',
    'UTC-03:00 — Buenos Aires'                          => 'America/Argentina/Buenos_Aires',
    'UTC-03:00 — Sao Paulo'                             => 'America/Sao_Paulo',
    'UTC-02:00 — Mid-Atlantic'                          => 'Etc/GMT+2',
    'UTC-01:00 — Azores'                                => 'Atlantic/Azores',
    'UTC+00:00 — London, Dublin, Lisbon'                => 'Europe/London',
    'UTC+00:00 — Reykjavik (no DST)'                   => 'Atlantic/Reykjavik',
    'UTC+01:00 — Paris, Berlin, Rome, Madrid'           => 'Europe/Paris',
    'UTC+02:00 — Helsinki, Cairo, Johannesburg'         => 'Europe/Helsinki',
    'UTC+03:00 — Moscow, Nairobi'                       => 'Europe/Moscow',
    'UTC+03:00 — Baghdad'                               => 'Asia/Baghdad',
    'UTC+03:30 — Tehran'                                => 'Asia/Tehran',
    'UTC+04:00 — Dubai, Abu Dhabi'                      => 'Asia/Dubai',
    'UTC+04:00 — Baku'                                  => 'Asia/Baku',
    'UTC+04:30 — Kabul'                                 => 'Asia/Kabul',
    'UTC+05:00 — Karachi, Islamabad'                    => 'Asia/Karachi',
    'UTC+05:30 — Mumbai, Kolkata, New Delhi'            => 'Asia/Kolkata',
    'UTC+05:45 — Kathmandu'                             => 'Asia/Kathmandu',
    'UTC+06:00 — Dhaka, Almaty'                         => 'Asia/Dhaka',
    'UTC+06:30 — Yangon'                                => 'Asia/Yangon',
    'UTC+07:00 — Bangkok, Hanoi, Jakarta'               => 'Asia/Bangkok',
    'UTC+08:00 — Beijing, Singapore, Hong Kong'         => 'Asia/Shanghai',
    'UTC+08:00 — Perth'                                 => 'Australia/Perth',
    'UTC+08:45 — Eucla'                                 => 'Australia/Eucla',
    'UTC+09:00 — Tokyo, Osaka'                          => 'Asia/Tokyo',
    'UTC+09:00 — Seoul'                                 => 'Asia/Seoul',
    'UTC+09:30 — Darwin (no DST)'                       => 'Australia/Darwin',
    'UTC+09:30 — Adelaide'                              => 'Australia/Adelaide',
    'UTC+10:00 — Sydney, Melbourne'                     => 'Australia/Sydney',
    'UTC+10:00 — Brisbane (no DST)'                     => 'Australia/Brisbane',
    'UTC+10:30 — Lord Howe Island'                      => 'Australia/Lord_Howe',
    'UTC+11:00 — Solomon Islands, New Caledonia'        => 'Pacific/Guadalcanal',
    'UTC+12:00 — Auckland, Wellington'                  => 'Pacific/Auckland',
    'UTC+12:00 — Fiji'                                  => 'Pacific/Fiji',
    'UTC+12:45 — Chatham Islands'                       => 'Pacific/Chatham',
    'UTC+13:00 — Tonga'                                 => 'Pacific/Tongatapu',
    'UTC+13:00 — Samoa'                                 => 'Pacific/Apia',
    'UTC+14:00 — Line Islands (Kiribati)'               => 'Pacific/Kiritimati',
];

session_start_safe();
$flash = ['type' => '', 'msg' => ''];
if (!empty($_SESSION['flash'])) {
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
}

// The General tab's sections, in order (v1.36.0): key => button label.
const GS_PANES = ['site' => 'Site', 'features' => 'Features', 'notifications' => 'Notifications',
                  'security' => 'Security', 'public' => 'Public pages', 'timer' => 'Timer'];

$tab = in_array($_GET['tab'] ?? '', ['dashboard', 'reports', 'activity', 'general', 'appearance', 'logs', 'users', 'events', 'leagues', 'email', 'sms', 'whatsapp', 'cron', 'backup']) ? $_GET['tab'] : 'dashboard';
$isCommTab = in_array($tab, ['email', 'sms', 'whatsapp']);
// The General section to open: the one a form was just saved from, else Site.
// A link can name one (/admin_settings.php?tab=general#security); script
// handles the hash. hidden="until-found" keeps a closed section searchable
// with find-in-page.
$gs_pane = (string)($_SESSION['gs_pane'] ?? 'site');
unset($_SESSION['gs_pane']);
if (!isset(GS_PANES[$gs_pane])) $gs_pane = 'site';
$gs_panel = fn(string $p) => 'class="gs-pane" id="gs-' . $p . '" data-pane="' . $p . '" role="tabpanel" aria-labelledby="gs-tab-' . $p . '"' . ($p === $gs_pane ? '' : ' hidden="until-found"');

// ── POST ─────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $post_tab = $_POST['tab'] ?? 'general';
    if (!csrf_verify()) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid request token.'];
    } else {
        $action = $_POST['action'] ?? '';

        // ── Backup download (streams file, exits early) ──
        if ($action === 'backup_download') {
            db_log_activity($current['id'], 'downloaded database backup');
            $dbPath = DB_PATH;
            // Close PDO to release locks
            // PDO connection released on exit/redirect
            $filename = 'gamenight_backup_' . date('Y-m-d_His') . '.db';
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . filesize($dbPath));
            readfile($dbPath);
            exit;
        }

        // ── Check GitHub for a newer version now (admin "Check now") ──
        if ($action === 'check_update') {
            if (run_update_check(true)) {
                $_SESSION['flash'] = update_available()
                    ? ['type' => 'success', 'msg' => 'Update available: v' . get_setting('latest_version') . ' — you are running v' . APP_VERSION . '.']
                    : ['type' => 'success', 'msg' => 'You are running the latest version (v' . APP_VERSION . ').'];
            } else {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Could not reach the update server. Please try again later.'];
            }
        }

        // ── Backup restore (upload) ──
        if ($action === 'backup_restore') {
            if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No file uploaded.'];
            } else {
                $tmp = $_FILES['backup_file']['tmp_name'];
                // Validate: must be a valid SQLite database with a users table
                try {
                    $testDb = new PDO('sqlite:' . $tmp);
                    $testDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                    $check = $testDb->query("SELECT name FROM sqlite_master WHERE type='table' AND name='users'");
                    if (!db_one($check)) {
                        throw new Exception('Not a valid GameNight database (missing users table).');
                    }
                    $testDb = null;

                    // Auto-backup current DB before restore
                    $backupPath = DB_PATH . '.before_restore';
                    copy(DB_PATH, $backupPath);

                    // Close current DB connection and replace
                    // PDO connection released on exit/redirect
                    if (copy($tmp, DB_PATH)) {
                        db_log_activity($current['id'], 'restored database from backup');
                        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Database restored successfully. Previous database saved as backup.'];
                    } else {
                        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Failed to write database file. Check permissions.'];
                    }
                } catch (Exception $e) {
                    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid backup file: ' . $e->getMessage()];
                }
            }
            $post_tab = 'backup';
        }

        if ($action === 'general') {
            // General is in sections (v1.36.0), each with its own form, and a save
            // writes only the fields of the section it came from: an unticked
            // switch in another section must not read as "turned off". A form
            // with no section (a page cached before the split) saves them all.
            $gsp = (string)($_POST['gs_pane'] ?? '');
            if (!isset(GS_PANES[$gsp])) $gsp = 'all';
            $in = fn(string $p) => $gsp === 'all' || $gsp === $p;
            $err = null;
            if ($in('site')) {
                $site_name = trim($_POST['site_name'] ?? '');
                $timezone  = trim($_POST['timezone'] ?? '');
                if ($site_name === '') {
                    $err = 'Site name cannot be empty.';
                } elseif ($timezone !== '' && !in_array($timezone, array_values($tz_offsets))) {
                    $err = 'Invalid timezone selected.';
                } else {
                    set_setting('site_name', $site_name);
                    $site_url = trim($_POST['site_url'] ?? '');
                    set_setting('site_url', $site_url);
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
                }
            }
            if ($err === null && $in('features')) {
                set_setting('allow_registration', isset($_POST['allow_registration']) ? '1' : '0');
                set_setting('allow_user_events', isset($_POST['allow_user_events']) ? '1' : '0');
                set_setting('show_calendar', isset($_POST['show_calendar']) ? '1' : '0');
                set_setting('allow_maybe_rsvp', isset($_POST['allow_maybe_rsvp']) ? '1' : '0');
            }
            if ($err === null && $in('notifications')) {
                set_setting('notifications_enabled', isset($_POST['notifications_enabled']) ? '1' : '0');
                // Site default reminders: the same rows as the event editor, posted
                // in minutes; an empty list means new events start with none.
                set_setting('default_reminder_offsets', json_encode(reminder_offsets_clean($_POST['reminder_default_offsets'] ?? [])));
                // Daily caps on messages from hosts to guests (svc/messages.php); 0 = no limit.
                require_once __DIR__ . '/svc/messages.php';
                set_setting('host_message_daily_cap', (string)max(0, min(1000, (int)($_POST['host_message_daily_cap'] ?? GN_HOST_MESSAGE_EVENT_CAP_DEFAULT))));
                set_setting('host_message_sender_daily_cap', (string)max(0, min(1000, (int)($_POST['host_message_sender_daily_cap'] ?? GN_HOST_MESSAGE_SENDER_CAP_DEFAULT))));
                set_setting('host_delivery_cap_enabled', isset($_POST['host_delivery_cap_enabled']) ? '1' : '0');
                set_setting('host_delivery_daily_cap', (string)max(1, min(100000, (int)($_POST['host_delivery_daily_cap'] ?? GN_HOST_DELIVERY_CAP_DEFAULT))));
                // Extra browser-push service hosts (comma list; a leading dot matches
                // subdomains). Hostnames only: the server POSTs to these.
                $__ph = [];
                foreach (explode(',', (string)($_POST['push_extra_hosts'] ?? '')) as $__h) {
                    $__h = strtolower(trim($__h));
                    if ($__h !== '' && preg_match('/^\.?[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $__h)) $__ph[] = $__h;
                }
                set_setting('push_extra_hosts', implode(',', array_unique($__ph)));
            }
            if ($err === null && $in('security')) {
                // Security alerts (security_alert() in auth.php): the switch and the
                // phone that is texted; the number is stored the way accounts store
                // theirs (normalize_phone), send_sms() makes it E.164 when it sends.
                set_setting('security_alerts', isset($_POST['security_alerts']) ? '1' : '0');
                $__sap = trim((string)($_POST['security_alert_phone'] ?? ''));
                set_setting('security_alert_phone', $__sap === '' ? '' : normalize_phone($__sap));
                // The sign-up burst alarm (signup_burst_alarm() in auth.php): posts per
                // hour across every address before the admins are told; 0 turns it off.
                set_setting('signup_burst_per_hour', (string)max(0, min(1000, (int)($_POST['signup_burst_per_hour'] ?? SIGNUP_BURST_PER_HOUR_DEFAULT))));
            }
            if ($err === null && $in('public')) {
                set_setting('show_landing_page', isset($_POST['show_landing_page']) ? '1' : '0');
                set_setting('show_upcoming_events', isset($_POST['show_upcoming_events']) ? '1' : '0');
                set_setting('donation_url', trim($_POST['donation_url'] ?? ''));
                set_setting('donation_message', trim($_POST['donation_message'] ?? ''));
                // Search & Sharing: what search engines and link previews show for
                // the landing page, plus the ownership proofs for Search Console and
                // Bing Webmaster Tools. Plain text only; a pasted whole <meta> tag is
                // reduced to its token by seo_verification_token().
                set_setting('seo_title', mb_substr(trim(strip_tags($_POST['seo_title'] ?? '')), 0, 70));
                set_setting('seo_description', mb_substr(trim(strip_tags($_POST['seo_description'] ?? '')), 0, 160));
                set_setting('google_site_verification', seo_verification_token($_POST['google_site_verification'] ?? ''));
                set_setting('bing_site_verification', seo_verification_token($_POST['bing_site_verification'] ?? ''));
            }
            if ($err === null && $in('timer')) {
                // Extra hosts the timer streaming panel may embed. Store raw; it is
                // strictly re-validated on read by stream_allowed_hosts() before use.
                set_setting('stream_allowed_hosts', trim($_POST['stream_allowed_hosts'] ?? ''));
                // Google Cast receiver app id: eight hex characters from the Cast
                // console. Anything else is stored as blank, which hides the button.
                $__castId = strtoupper(trim($_POST['cast_app_id'] ?? ''));
                set_setting('cast_app_id', preg_match('/^[0-9A-F]{8}$/', $__castId) ? $__castId : '');
            }
            if ($err !== null) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => $err];
            } else {
                db_log_activity($current['id'], 'updated site settings' . ($gsp !== 'all' ? " ($gsp)" : ''));
                $_SESSION['flash'] = ['type' => 'success', 'msg' => ($gsp !== 'all' ? GS_PANES[$gsp] . ' settings saved.' : 'Settings saved.')];
            }
            if ($gsp !== 'all') $_SESSION['gs_pane'] = $gsp;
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
            $phone    = trim($_POST['phone'] ?? '');
            $phone    = $phone !== '' ? normalize_phone($phone) : '';
            $notes    = trim($_POST['notes'] ?? '');
            if ($username === '' || $password === '') {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Username and password are required.'];
            } elseif (strlen($password) < MIN_PASSWORD_LENGTH) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Password must be at least ' . MIN_PASSWORD_LENGTH . ' characters.'];
            } else {
                try {
                    $hash = password_hash($password, PASSWORD_BCRYPT);
                    // Text is the default channel when a phone is given, email otherwise.
                    $db->prepare('INSERT INTO users (username, password_hash, email, role, phone, notes, preferred_contact) VALUES (?, ?, ?, ?, ?, ?, ?)')
                       ->execute([$username, $hash, $email ?: null, $role, $phone ?: null, $notes ?: null, $phone ? 'sms' : 'email']);
                    db_log_activity($current['id'], "created user: $username");
                    $_SESSION['flash'] = ['type' => 'success', 'msg' => "User \"$username\" created."];
                } catch (PDOException $e) {
                    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Username already exists.'];
                }
            }
            $post_tab = 'users';
        }

        // Deleting a user, bulk role and bulk delete need the admin's own password once per 10
        // minutes (v1.37.0); the forms carry a field for it when it is due.
        if (in_array($action, ['delete', 'bulk_role', 'bulk_delete'], true) && ($reauthErr = admin_reauth_required((int)$current['id']))) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => $reauthErr];
            header('Location: /admin_settings.php?tab=users');
            exit;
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

        // The Users grid asks for the admin's password when a change needs it,
        // then retries (v1.37.0). Answers JSON.
        if ($action === 'admin_reauth') {
            $r = admin_reauth_try((int)$current['id'], (string)($_POST['admin_password'] ?? ''));
            header('Content-Type: application/json');
            echo json_encode($r === 'ok' ? ['ok' => true] : ['ok' => false, 'error' => password_confirm_message($r)]);
            exit;
        }

        if ($action === 'update_user') {
            $id    = (int)($_POST['id'] ?? 0);
            $field = $_POST['field'] ?? '';
            $value = trim($_POST['value'] ?? '');
            // Who the account is and where it is recovered need the admin's own
            // password within the last 10 minutes (v1.37.0); 401 tells the grid to ask.
            if (in_array($field, ['username', 'email', 'phone', 'role'], true) && !admin_reauth_fresh()) {
                http_response_code(401); exit('reauth');
            }
            $allowed_fields = ['username', 'email', 'phone', 'role', 'tier', 'preferred_contact', 'notes'];
            if ($id > 0 && in_array($field, $allowed_fields, true)) {
                if ($field === 'role') {
                    if (!in_array($value, ['admin', 'user'], true)) {
                        http_response_code(400); exit;
                    }
                    // Guard: cannot demote last admin
                    if ($value !== 'admin') {
                        $urow = $db->prepare('SELECT role FROM users WHERE id = ?');
                        $urow->execute([$id]);
                        $urow = $urow->fetch();
                        if ($urow && $urow['role'] === 'admin') {
                            $adminCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
                            if ($adminCount <= 1) { http_response_code(409); exit('last_admin'); }
                        }
                    }
                }
                if ($field === 'tier') {
                    if (!in_array($value, TIER_VALID, true)) {
                        http_response_code(400); exit('invalid_tier');
                    }
                    // Manual admin grants stamp source + grantor; do not touch tier_expires_at
                    // (manual grants don't expire — Stripe/cron will own that field later).
                    $db->prepare('UPDATE users SET tier = ?, tier_source = ?, tier_granted_by = ? WHERE id = ?')
                       ->execute([$value, 'manual', (int)$current['id'], $id]);
                    db_log_activity((int)$current['id'], "admin set user #$id tier to $value");
                    http_response_code(200); exit;
                }
                if ($field === 'preferred_contact' && !in_array($value, ['email','sms','both','none'], true)) {
                    http_response_code(400); exit;
                }
                if ($field === 'phone' && $value !== '') {
                    $value = normalize_phone($value);
                }
                $db->prepare("UPDATE users SET $field = ? WHERE id = ?")->execute([$value ?: null, $id]);
                db_log_activity($current['id'], "admin inline-updated user #$id $field");
            }
            http_response_code(200); exit;
        }

        if ($action === 'bulk_role') {
            $ids  = array_map('intval', (array)($_POST['ids'] ?? []));
            $ids  = array_filter($ids, fn($i) => $i > 0);
            $role = in_array($_POST['role'] ?? '', ['admin', 'user']) ? $_POST['role'] : null;
            if ($role && $ids) {
                $adminCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
                $skipped = 0;
                foreach ($ids as $id) {
                    if ($role !== 'admin') {
                        $urow = $db->prepare('SELECT role FROM users WHERE id = ?');
                        $urow->execute([$id]);
                        $urow = $urow->fetch();
                        if ($urow && $urow['role'] === 'admin' && $adminCount <= 1) { $skipped++; continue; }
                        if ($urow && $urow['role'] === 'admin') $adminCount--;
                    }
                    $db->prepare("UPDATE users SET role = ? WHERE id = ?")->execute([$role, $id]);
                    db_log_activity($current['id'], "admin bulk set role=$role for user #$id");
                }
                $msg = 'Role updated.';
                if ($skipped) $msg .= " $skipped skipped (last admin).";
                $_SESSION['flash'] = ['type' => 'success', 'msg' => $msg];
            }
            $post_tab = 'users';
        }

        if ($action === 'import_users') {
            $file = $_FILES['csv_file'] ?? null;
            if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No file uploaded.'];
            } else {
                $handle = fopen($file['tmp_name'], 'r');
                $header = fgetcsv($handle); // skip header row
                $imported = 0; $skipped = 0; $errors = [];
                while (($row = fgetcsv($handle)) !== false) {
                    if (count($row) < 2) continue;
                    // Support both full export format and simple username,email,phone,role,notes
                    // Detect by header: if first col is 'id' treat as full export (skip col 0)
                    $offset = (isset($header[0]) && strtolower(trim($header[0])) === 'id') ? 1 : 0;
                    $username = trim($row[$offset] ?? '');
                    $email    = strtolower(trim($row[$offset + 1] ?? ''));
                    $phone    = trim($row[$offset + 2] ?? '');
                    $role     = in_array(trim($row[$offset + 3] ?? ''), ['admin','user']) ? trim($row[$offset + 3]) : 'user';
                    $pref     = in_array(trim($row[$offset + 4] ?? ''), ['email','sms','both','none']) ? trim($row[$offset + 4]) : ($phone !== '' ? 'sms' : 'email');
                    $notes    = trim($row[$offset + 5] ?? '');
                    if ($username === '') continue;
                    $phone = $phone !== '' ? normalize_phone($phone) : '';
                    // Check if username already exists
                    $exists = $db->prepare('SELECT id FROM users WHERE LOWER(username)=?');
                    $exists->execute([$username]);
                    if (db_one($exists)) { $skipped++; continue; }
                    // Generate a random temp password
                    $tmp_pw = bin2hex(random_bytes(8));
                    $hash   = password_hash($tmp_pw, PASSWORD_BCRYPT);
                    try {
                        $db->prepare('INSERT INTO users (username, password_hash, email, phone, role, preferred_contact, notes, must_change_password, email_verified) VALUES (?,?,?,?,?,?,?,1,1)')
                           ->execute([$username, $hash, $email ?: null, $phone ?: null, $role, $pref, $notes ?: null]);
                        // Imported as verified: the admin vouches for the address.
                        claim_verified_contact((int)$db->lastInsertId(), (string)($email ?: ''));
                        db_log_activity($current['id'], "imported user: $username");
                        $imported++;
                    } catch (PDOException $e) {
                        $errors[] = $username;
                    }
                }
                fclose($handle);
                $msg = "Imported $imported user" . ($imported !== 1 ? 's' : '') . ".";
                if ($skipped) $msg .= " $skipped skipped (already exist).";
                if ($errors)  $msg .= " Failed: " . implode(', ', $errors) . ".";
                $_SESSION['flash'] = ['type' => $imported > 0 ? 'success' : 'error', 'msg' => $msg];
            }
            $post_tab = 'users';
        }

        if ($action === 'delete_event') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id > 0) {
                $erow = $db->prepare('SELECT title FROM events WHERE id = ?');
                $erow->execute([$id]);
                $erow = $erow->fetch();
                // The event's invite cover picture goes with it (v1.45.2):
                // read while the row exists, removed once it is gone.
                require_once __DIR__ . '/_invite_design.php';
                $ecover = invite_design_for_event($db, $id)['cover'];
                $db->prepare('DELETE FROM event_invites WHERE event_id = ?')->execute([$id]);
                $db->prepare('DELETE FROM event_exceptions WHERE event_id = ?')->execute([$id]);
                $db->prepare('DELETE FROM pending_notifications WHERE event_id = ? AND attempted_at IS NOT NULL')->execute([$id]);
                $db->prepare('DELETE FROM event_notifications_sent WHERE event_id = ?')->execute([$id]);
                $db->prepare('DELETE FROM events WHERE id = ?')->execute([$id]);
                if ($ecover !== '') invite_design_cover_unlink($ecover);
                db_log_activity($current['id'], 'deleted event: ' . ($erow['title'] ?? $id));
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Event deleted.'];
            }
            $post_tab = 'events';
        }

        if ($action === 'update_event') {
            $id    = (int)($_POST['id'] ?? 0);
            $field = $_POST['field'] ?? '';
            $value = trim($_POST['value'] ?? '');
            $allowed_fields = ['title', 'start_date', 'end_date', 'start_time', 'end_time'];
            if ($id > 0 && in_array($field, $allowed_fields, true)) {
                $db->prepare("UPDATE events SET $field = ? WHERE id = ?")->execute([$value ?: null, $id]);
                db_log_activity($current['id'], "updated event #$id $field");
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Event updated.'];
            }
            $post_tab = 'events';
        }

        if ($action === 'email_settings') {
            require_once __DIR__ . '/mail.php';
            set_setting('smtp_host',       trim($_POST['smtp_host'] ?? ''));
            set_setting('smtp_port',       (string)(int)($_POST['smtp_port'] ?? 587));
            set_setting('smtp_user',       trim($_POST['smtp_user'] ?? ''));
            set_setting('smtp_from',       trim($_POST['smtp_from'] ?? ''));
            set_setting('smtp_from_name',  trim($_POST['smtp_from_name'] ?? ''));
            set_setting('smtp_encryption', in_array($_POST['smtp_encryption'] ?? '', ['tls','ssl','none']) ? $_POST['smtp_encryption'] : 'tls');
            if (trim($_POST['smtp_pass'] ?? '') !== '') {
                set_setting('smtp_pass', trim($_POST['smtp_pass']));
            }
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Email settings saved.'];
            $post_tab = 'email';
        }

        if ($action === 'email_test') {
            require_once __DIR__ . '/mail.php';
            $to  = trim($_POST['test_to'] ?? '');
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid test address.'];
            } else {
                $err = send_email($to, $to, 'Test Email from ' . get_setting('site_name', 'Game Night'), '<p>This is a test email. Your SMTP settings are working correctly.</p>');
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
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($tmp);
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

        if ($action === 'sms_credentials') {
            require_once __DIR__ . '/sms.php';
            $prov = trim($_POST['sms_provider'] ?? 'twilio');
            $providers = get_sms_providers();
            if (!isset($providers[$prov])) $prov = 'twilio';
            set_setting('sms_provider', $prov);
            foreach ($providers[$prov]['fields'] as $key => $def) {
                $val = trim($_POST[$key] ?? '');
                if ($def['type'] === 'password' && $val === '') continue; // keep current
                set_setting($key, $val);
            }
            db_log_activity($current['id'], "updated SMS credentials ($prov)");
            $_SESSION['flash'] = ['type' => 'success', 'msg' => ucfirst($prov) . ' credentials saved.'];
            $post_tab = 'sms';
        }

        if ($action === 'sms_test') {
            require_once __DIR__ . '/sms.php';
            $to   = normalize_phone(trim($_POST['to']   ?? ''));
            $body = trim($_POST['body'] ?? '');

            if (!$to || !$body) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Phone number and message are required.'];
            } else {
                $err = send_sms($to, $body);
                if ($err === null) {
                    db_log_activity($current['id'], "sent test SMS to $to");
                    $_SESSION['flash'] = ['type' => 'success', 'msg' => 'SMS sent successfully!'];
                } else {
                    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Send failed: ' . $err];
                }
            }
            $post_tab = 'sms';
        }

        if ($action === 'url_shortener') {
            $enabled = isset($_POST['url_shortener_enabled']) ? '1' : '0';
            set_setting('url_shortener_enabled', $enabled);
            $url_shortener_enabled = $enabled === '1';
            set_setting('shortio_api_key', trim($_POST['shortio_api_key'] ?? ''));
            set_setting('shortio_domain',  trim($_POST['shortio_domain']  ?? ''));
            db_log_activity($current['id'], 'updated URL shortener settings');
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'URL shortener settings saved.'];
            $post_tab = 'sms';
        }

        if ($action === 'sms_clear_log') {
            get_db()->exec('DELETE FROM sms_log');
            db_log_activity($current['id'], 'cleared SMS log');
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'SMS log cleared.'];
            $post_tab = 'sms';
        }

        if ($action === 'cron_settings') {
            $tok = trim($_POST['cron_token'] ?? '');
            if ($tok !== '') set_setting('cron_token', $tok);
            db_log_activity($current['id'], 'updated cron token');
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Cron token saved.'];
            $post_tab = 'cron';
        }

        if ($action === 'wa_credentials') {
            $url     = trim($_POST['waha_url'] ?? 'http://waha:3000');
            $session = trim($_POST['waha_session'] ?? 'default');
            set_setting('waha_url', $url);
            set_setting('waha_session', $session);
            db_log_activity($current['id'], 'updated WAHA WhatsApp settings');
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'WhatsApp settings saved.'];
            $post_tab = 'whatsapp';
        }

        if ($action === 'wa_test') {
            require_once __DIR__ . '/sms.php';
            $to   = normalize_phone(trim($_POST['to'] ?? ''));
            $body = trim($_POST['body'] ?? '');
            if (!$to || !$body) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Phone number and message are required.'];
            } else {
                $err = send_whatsapp($to, $body);
                if ($err === null) {
                    db_log_activity($current['id'], "sent test WhatsApp to $to");
                    $_SESSION['flash'] = ['type' => 'success', 'msg' => 'WhatsApp message sent!'];
                } else {
                    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Send failed: ' . $err];
                }
            }
            $post_tab = 'whatsapp';
        }

        if ($action === 'banner_remove') {
            foreach (glob(__DIR__ . '/uploads/banner.*') ?: [] as $f) { @unlink($f); }
            set_setting('banner_path', '');
            db_log_activity($current['id'], 'removed site banner');
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Banner removed.'];
            $post_tab = 'appearance';
        }

        if ($action === 'header_banner_upload') {
            if (isset($_FILES['header_banner']) && $_FILES['header_banner']['error'] === UPLOAD_ERR_OK) {
                $tmp  = $_FILES['header_banner']['tmp_name'];
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($tmp);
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

        if ($action === 'header_banner_height') {
            $h = max(20, min(200, (int)($_POST['header_banner_height'] ?? 46)));
            set_setting('header_banner_height', (string)$h);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Header height saved.'];
            $post_tab = 'appearance';
        }

        // Share image for search results and link previews (og:image). The nav
        // banner is 3:1 and gets cropped on every social card; this wants the
        // 1.91:1 card shape (1200x630) and is checked for it, so a wrong upload
        // fails here instead of looking wrong on every share.
        if ($action === 'seo_share_image_upload') {
            if (isset($_FILES['seo_share_image']) && $_FILES['seo_share_image']['error'] === UPLOAD_ERR_OK) {
                $tmp   = $_FILES['seo_share_image']['tmp_name'];
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime  = $finfo->file($tmp);
                $allowed_mime = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                $dims  = @getimagesize($tmp) ?: [0, 0];
                $w = (int)($dims[0] ?? 0); $h = (int)($dims[1] ?? 0);
                $cardShape = $w >= 600 && $h > 0 && abs(($w / $h) - 1.91) <= 0.12;
                if (!isset($allowed_mime[$mime]) || $_FILES['seo_share_image']['size'] > 4 * 1024 * 1024) {
                    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid file. Use JPEG, PNG, or WebP under 4 MB.'];
                } elseif (!$cardShape) {
                    $_SESSION['flash'] = ['type' => 'error', 'msg' => "Share image must be card-shaped: 1200×630 (1.91:1) and at least 600 px wide. This one is {$w}×{$h}."];
                } else {
                    $ext  = $allowed_mime[$mime];
                    $dest = __DIR__ . '/uploads/og_image.' . $ext;
                    foreach (glob(__DIR__ . '/uploads/og_image.*') ?: [] as $old) { @unlink($old); }
                    if (move_uploaded_file($tmp, $dest)) {
                        set_setting('seo_og_image_path', '/uploads/og_image.' . $ext);
                        db_log_activity($current['id'], 'uploaded share image');
                        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Share image uploaded.'];
                    } else {
                        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Upload failed — check directory permissions.'];
                    }
                }
            } else {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No file received.'];
            }
            $_SESSION['gs_pane'] = 'public';
            $post_tab = 'general';
        }

        if ($action === 'seo_share_image_remove') {
            foreach (glob(__DIR__ . '/uploads/og_image.*') ?: [] as $f) { @unlink($f); }
            set_setting('seo_og_image_path', '');
            db_log_activity($current['id'], 'removed share image');
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Share image removed.'];
            $_SESSION['gs_pane'] = 'public';
            $post_tab = 'general';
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
    SELECT a.action, a.ip, a.created_at, a.severity, u.id AS uid, COALESCE(u.username, '—') AS username
    FROM   activity_log a
    LEFT JOIN users u ON u.id = a.user_id AND a.user_id != 0
    ORDER  BY a.id DESC
    LIMIT  ? OFFSET ?
");
$log_rows->execute([$per_page, $offset]);
$log_rows = $log_rows->fetchAll();

// Event ids referenced on this page → keep only those that still exist,
// so log rows can deep-link to the editor (deleted events stay plain text).
$log_event_ids = [];
foreach ($log_rows as $__a) {
    if (preg_match_all('/event id: (\d+)/', $__a['action'], $__m)) {
        foreach ($__m[1] as $__id) $log_event_ids[] = (int)$__id;
    }
}
$log_event_ids = array_values(array_unique($log_event_ids));
if ($log_event_ids) {
    $ph = implode(',', array_fill(0, count($log_event_ids), '?'));
    $st = $db->prepare("SELECT id FROM events WHERE id IN ($ph)");
    $st->execute($log_event_ids);
    $log_event_ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

$smsLogCount = (int)$db->query('SELECT COUNT(*) FROM sms_log')->fetchColumn();

$site_name    = get_setting('site_name', 'Game Night');
$timezone     = get_setting('timezone', 'UTC');
$token        = csrf_token();
$twilio_sid   = get_setting('twilio_sid');
$twilio_token = get_setting('twilio_token');
$twilio_from  = get_setting('twilio_from');

// SMS provider settings
require_once __DIR__ . '/sms.php';
$sms_provider  = get_setting('sms_provider', 'twilio');
$sms_providers = get_sms_providers();
$sms_sid       = get_setting('sms_sid')   ?: $twilio_sid;
$sms_token     = get_setting('sms_token') ?: $twilio_token;
$sms_from      = get_setting('sms_from')  ?: $twilio_from;
$sms_configured = $sms_token && $sms_from;
$url_shortener_enabled = get_setting('url_shortener_enabled') === '1';

// WhatsApp (WAHA) settings
$waha_url        = get_setting('waha_url', 'http://waha:3000');
$waha_session    = get_setting('waha_session', 'default');

// ── Users data ───────────────────────────────────────────────────────────────
// Sort column comes from ?us=, direction from ?ud=. Whitelist + col map keeps
// user input out of the SQL string. Default: id ASC. id tiebreaker on every
// other column so the sort is stable (no random row reordering between loads).
$users_sort = in_array($_GET['us'] ?? '', ['id','username','email','phone','role','tier','preferred_contact','last_login'], true)
    ? $_GET['us'] : 'id';
$users_dir  = (($_GET['ud'] ?? 'asc') === 'desc') ? 'DESC' : 'ASC';
$users_col_map = [
    'id'                => 'id',
    'username'          => 'LOWER(username)',
    'email'             => "LOWER(COALESCE(email,''))",
    'phone'             => "COALESCE(phone,'')",
    'role'              => 'role',
    'tier'              => "CASE tier WHEN 'Free' THEN 0 WHEN 'Personal' THEN 1 WHEN 'League' THEN 2 WHEN 'OriginalSupporters' THEN 3 ELSE 0 END",
    'preferred_contact' => 'preferred_contact',
    'last_login'        => 'last_login',
];
$users_order = $users_col_map[$users_sort] . ' ' . $users_dir;
if ($users_sort !== 'id') $users_order .= ', id ASC';
$users = $db->query(
    "SELECT id, username, email, phone, role, tier, preferred_contact, notes, created_at, last_login
       FROM users
       ORDER BY $users_order"
)->fetchAll();

// ── Events data ──────────────────────────────────────────────────────────────
$events_filter = trim($_GET['ef'] ?? '');
$events_sort   = in_array($_GET['es'] ?? '', ['id','title','start_date','creator','invites']) ? $_GET['es'] : 'start_date';
$events_dir    = ($_GET['ed'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
$events_sql = "
    SELECT e.id, e.title, e.start_date, e.end_date, e.start_time, e.end_time,
           COALESCE(u.username,'—') AS creator,
           (SELECT COUNT(*) FROM event_invites WHERE event_id = e.id) AS invites
    FROM   events e
    LEFT JOIN users u ON u.id = e.created_by
";
$events_params = [];
if ($events_filter !== '') {
    $events_sql .= " WHERE e.title LIKE ? OR COALESCE(u.username,'') LIKE ?";
    $events_params = ["%$events_filter%", "%$events_filter%"];
}
$col_map = ['id'=>'e.id','title'=>'e.title','start_date'=>'e.start_date','creator'=>'u.username','invites'=>'invites'];
$events_sql .= " ORDER BY {$col_map[$events_sort]} $events_dir";
$stmt = $db->prepare($events_sql);
$stmt->execute($events_params);
$admin_events = $stmt->fetchAll();

// ── Dashboard stats ───────────────────────────────────────────────────────────
$dash_users  = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
$dash_logins = (int)$db->query("SELECT COUNT(*) FROM activity_log WHERE action = 'login'")->fetchColumn();
$dash_events = (int)$db->query('SELECT COUNT(*) FROM activity_log')->fetchColumn();
$dash_posts  = (int)$db->query('SELECT COUNT(*) FROM posts')->fetchColumn();

// ── Reports tab metrics (computed only when the tab is active) ─────────────────
if ($tab === 'reports') {
    $rep = [
        'total'         => (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn(),
        'email_ver'     => (int)$db->query('SELECT COUNT(*) FROM users WHERE email_verified = 1')->fetchColumn(),
        'phone_ver'     => (int)$db->query('SELECT COUNT(*) FROM users WHERE phone_verified = 1')->fetchColumn(),
        'mfa'           => (int)$db->query('SELECT COUNT(*) FROM users WHERE mfa_enabled = 1')->fetchColumn(),
        'paid'          => (int)$db->query("SELECT COUNT(*) FROM users WHERE tier <> 'Free'")->fetchColumn(),
        'active_24h'    => (int)$db->query("SELECT COUNT(*) FROM users WHERE last_login >= datetime('now','-1 day')")->fetchColumn(),
        'active_7d'     => (int)$db->query("SELECT COUNT(*) FROM users WHERE last_login >= datetime('now','-7 days')")->fetchColumn(),
        'new_7d'        => (int)$db->query("SELECT COUNT(*) FROM users WHERE created_at >= datetime('now','-7 days')")->fetchColumn(),
        'new_30d'       => (int)$db->query("SELECT COUNT(*) FROM users WHERE created_at >= datetime('now','-30 days')")->fetchColumn(),
        'ev_total'      => (int)$db->query('SELECT COUNT(*) FROM events')->fetchColumn(),
        'ev_7d'         => (int)$db->query("SELECT COUNT(*) FROM events WHERE created_at >= datetime('now','-7 days')")->fetchColumn(),
        'ev_upcoming'   => (int)$db->query("SELECT COUNT(*) FROM events WHERE start_date >= date('now')")->fetchColumn(),
        'inv_total'     => (int)$db->query('SELECT COUNT(*) FROM event_invites')->fetchColumn(),
        'rsvp_yes'      => (int)$db->query("SELECT COUNT(*) FROM event_invites WHERE rsvp = 'yes'")->fetchColumn(),
    ];

    // Signups-per-day for the last 21 days, zero-filled so empty days render as blank bars.
    $signup_rows = $db->query("SELECT date(created_at) d, COUNT(*) n FROM users WHERE created_at >= date('now','-20 days') GROUP BY d")->fetchAll(PDO::FETCH_KEY_PAIR);
    $signups_by_day = [];
    for ($i = 20; $i >= 0; $i--) {
        $d = gmdate('Y-m-d', strtotime("-$i days")); // UTC to match SQLite date(created_at)
        $signups_by_day[$d] = (int)($signup_rows[$d] ?? 0);
    }
    $signups_max = max(1, max($signups_by_day));

    $rep_newest = $db->query('SELECT id, username, email, role, tier, email_verified, phone_verified, created_at, last_login FROM users ORDER BY id DESC LIMIT 15')->fetchAll();
}

// ── Activity tab live snapshot (computed only when the tab is active) ──────────
$act = ($tab === 'activity') ? admin_activity_snapshot($db) : null;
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
        .pk-toggle-input { display:none; }
        .pk-toggle-slider { position:relative;width:36px;height:20px;background:var(--bg-cbd5e1, #cbd5e1);border-radius:99px;transition:background .2s;flex-shrink:0;cursor:pointer; }
        .pk-toggle-slider::after { content:'';position:absolute;top:2px;left:2px;width:16px;height:16px;background:var(--bg-ffffff, #ffffff);border-radius:50%;transition:transform .2s;box-shadow:0 1px 3px rgba(0,0,0,.2); }
        .pk-toggle-input:checked + .pk-toggle-slider { background:#22c55e; }
        .pk-toggle-input:checked + .pk-toggle-slider::after { transform:translateX(16px); }
        .form-group .setting-toggle { display:flex !important;align-items:center;gap:.6rem;cursor:pointer;font-weight:500;margin-bottom:0; }
        .sms-grid { display:grid; grid-template-columns:1fr 1fr; gap:1.5rem; }
        @media (max-width:640px) { .sms-grid { grid-template-columns:1fr; } }
        .cred-note { font-size:.78rem; color:var(--fg-64748b, #64748b); margin-top:.25rem; }

        /* .tabs / .tab-btn styles live in style.css (shared with API Keys + Help Tips pages) */
        .tab-panel { display: none; }
        .tab-panel.active { display: block; }

        .bar-row { display:flex; align-items:center; gap:.6rem; margin:.2rem 0; font-size:.8rem; }
        .bar-row .bar-label { width:3.5rem; color:var(--fg-64748b, #64748b); flex:none; }
        .bar-row .bar-track { flex:1; background:var(--bg-f1f5f9, #f1f5f9); border-radius:4px; height:1rem; overflow:hidden; }
        .bar-row .bar-fill  { display:block; background:#2563eb; height:100%; border-radius:4px; }
        .bar-row .bar-n     { width:2rem; text-align:right; color:var(--fg-1e293b, #1e293b); flex:none; }

        .subtabs { display:flex; gap:0; margin-bottom:1.5rem; }
        .subtab-btn {
            padding:.45rem 1rem; font-size:.82rem; font-weight:500; color:var(--fg-64748b, #64748b);
            background:var(--bg-f8fafc, #f8fafc); border:1px solid var(--bd-e2e8f0, #e2e8f0); border-bottom:none;
            cursor:pointer; text-decoration:none; margin-right:-1px;
        }
        .subtab-btn:first-child { border-radius:8px 0 0 0; }
        .subtab-btn:last-child  { border-radius:0 8px 0 0; margin-right:0; }
        .subtab-btn.active { background:var(--bg-ffffff, #ffffff); color:var(--fg-2563eb, #2563eb); font-weight:600; border-bottom:1px solid #fff; position:relative; z-index:1; }

        .pagination { display:flex; gap:.4rem; margin-top:1rem; flex-wrap:wrap; }
        .pagination a, .pagination span {
            display:inline-block; padding:.3rem .75rem; border-radius:6px;
            font-size:.82rem; border:1px solid var(--bd-e2e8f0, #e2e8f0);
        }
        .pagination a { color:var(--fg-2563eb, #2563eb); }
        .pagination a:hover { background:var(--bg-eff6ff, #eff6ff); text-decoration:none; }
        .pagination .current { background:#2563eb; color:#fff; border-color:#2563eb; }

        /* ── Users tab ── */
        #usersTabPanel { margin: 0 -1.5rem; }
        .ug-wrap {
            width: 100%; overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            border: 1px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 10px; background: var(--bg-ffffff, #ffffff);
        }
        .ug-toolbar {
            display: flex; align-items: center; gap: .75rem; flex-wrap: wrap;
            padding: .9rem 1rem; border-bottom: 1px solid var(--bd-e2e8f0, #e2e8f0);
            background: var(--bg-f8fafc, #f8fafc); border-radius: 10px 10px 0 0;
        }
        #usersGrid {
            border-collapse: collapse; width: 100%; font-size: .85rem;
        }
        #usersGrid th {
            background: var(--bg-f1f5f9, #f1f5f9); color: var(--fg-475569, #475569); font-weight: 600;
            font-size: .78rem; text-transform: uppercase; letter-spacing: .04em;
            padding: .6rem .75rem; border-bottom: 2px solid var(--bd-e2e8f0, #e2e8f0);
            border-right: 1px solid var(--bd-e2e8f0, #e2e8f0); white-space: nowrap;
            position: sticky; top: 0; z-index: 2;
        }
        #usersGrid td {
            padding: 0; border-bottom: 1px solid var(--bd-e2e8f0, #e2e8f0);
            border-right: 1px solid var(--bd-e2e8f0, #e2e8f0); vertical-align: middle;
        }
        #usersGrid tr:last-child td { border-bottom: none; }
        #usersGrid td:last-child, #usersGrid th:last-child { border-right: none; }
        #usersGrid tr:hover td { background: var(--bg-f8fafc, #f8fafc); }
        #usersGrid tr.ug-selected td { background: var(--bg-eff6ff, #eff6ff) !important; }
        .ug-cell-input {
            width: 100%; padding: .42rem .6rem; border: none;
            background: transparent; font-size: .85rem; font-family: inherit;
            color: var(--fg-1e293b, #1e293b); box-sizing: border-box; outline: none; cursor: text;
        }
        .ug-cell-input:focus {
            background: var(--bg-eff6ff, #eff6ff); outline: 2px solid #2563eb;
            outline-offset: -2px; border-radius: 2px;
        }
        .ug-cell-select {
            width: 100%; padding: .42rem .4rem; border: none;
            background: transparent; font-size: .85rem; font-family: inherit;
            color: var(--fg-1e293b, #1e293b); cursor: pointer; box-sizing: border-box;
            outline: none; appearance: auto;
        }
        .ug-cell-select:focus {
            background: var(--bg-eff6ff, #eff6ff); outline: 2px solid #2563eb;
            outline-offset: -2px; border-radius: 2px;
        }
        .ug-id-cell   { color: var(--fg-64748b, #64748b); font-size: .78rem; text-align: center; width: 44px; }
        .ug-cb-cell   { width: 36px; text-align: center; }
        .ug-act-cell  { text-align: center; width: 44px; }
        .ug-del-btn {
            background: none; border: none; cursor: pointer;
            color: var(--fg-ef4444, #ef4444); font-size: 1rem; padding: .3rem .5rem;
            border-radius: 5px; line-height: 1;
        }
        .ug-del-btn:hover { background: var(--bg-fee2e2, #fee2e2); }
        .ug-edit-btn {
            background: none; border: none; cursor: pointer;
            color: var(--fg-2563eb, #2563eb); font-size: .8rem; padding: .3rem .5rem;
            border-radius: 5px; line-height: 1; text-decoration: none;
            display: inline-block;
        }
        .ug-edit-btn:hover { background: var(--bg-eff6ff, #eff6ff); }
        #ugBulkBar {
            display: none; align-items: center; gap: .75rem; flex-wrap: wrap;
            background: var(--bg-eff6ff, #eff6ff); border: 1px solid var(--bd-bfdbfe, #bfdbfe);
            border-radius: 8px; padding: .5rem 1rem;
            font-size: .875rem; color: var(--fg-1e40af, #1e40af); margin: .75rem 1.5rem;
        }
        #ugBulkBar .bulk-label { font-weight: 600; }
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
        .ug-save-indicator {
            display: none; position: fixed; bottom: 1.5rem; right: 1.5rem;
            background: #16a34a; color: #fff; padding: .5rem 1rem;
            border-radius: 8px; font-size: .85rem; font-weight: 600;
            box-shadow: 0 4px 12px rgba(0,0,0,.15); z-index: 999;
            animation: fadeInUp .2s ease;
        }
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

        /* ── Mobile/tablet touch optimization ── */
        @media (max-width: 1024px) {
            #usersGrid { font-size:.9rem; }
            .ug-cell-input { font-size:1rem;padding:.5rem .6rem;min-height:44px; }
            .ug-cell-select { font-size:1rem;padding:.5rem .4rem;min-height:44px; }
            input[type="checkbox"] { width:22px;height:22px; }
            .ug-del-btn, .ug-edit-btn { padding:.4rem .6rem; }
            .btn-icon { width:40px;height:40px; }
            .ug-toolbar { padding:.75rem .75rem;gap:.5rem; }
            .ug-toolbar input { font-size:1rem;min-height:44px; }
            .ug-toolbar .btn, .ug-toolbar button { min-height:44px;font-size:.85rem; }
            #ugBulkBar { margin:.75rem .75rem;font-size:.9rem; }
            #ugBulkBar select { font-size:1rem;min-height:40px;padding:.35rem .5rem; }
            #ugBulkBar button { min-height:40px; }
            .modal select { font-size:1rem;min-height:44px; }
        }
        /* General: six sections behind the house segmented control (v1.36.0),
           the same pattern as Account Settings. */
        .gs-wrap { max-width: 680px; }
        /* The strip scrolls sideways on a phone; each end fades while there is
           more beyond it (the same mask as Account Settings' switcher). */
        @property --gs-fade-start { syntax: "<length>"; inherits: false; initial-value: 0px; }
        @property --gs-fade-end   { syntax: "<length>"; inherits: false; initial-value: 0px; }
        .gs-nav { overflow-x: auto; margin-bottom: 1.1rem; scrollbar-width: none; -webkit-overflow-scrolling: touch; scroll-padding-inline: 2rem;
            --gs-fade: 2rem;
            mask:
                linear-gradient(black, black) no-clip subtract,
                linear-gradient(to right, black, transparent) 0 0 / var(--gs-fade-start) 100% no-repeat no-clip,
                linear-gradient(to right, transparent, black) 100% 0 / var(--gs-fade-end) 100% no-repeat no-clip;
            transition: --gs-fade-start .2s, --gs-fade-end .2s; }
        .gs-nav::-webkit-scrollbar { display: none; }
        @supports (animation-timeline: scroll()) {
            .gs-nav { animation: gs-fade-in linear both, gs-fade-out linear both; animation-timeline: scroll(self inline);
                animation-range: 0 var(--gs-fade), calc(100% - var(--gs-fade)) 100%; }
        }
        @keyframes gs-fade-in  { to   { --gs-fade-start: var(--gs-fade); } }
        @keyframes gs-fade-out { from { --gs-fade-end:   var(--gs-fade); } }
        .gs-nav.more-start { --gs-fade-start: var(--gs-fade); }
        .gs-nav.more-end   { --gs-fade-end:   var(--gs-fade); }
        @media (prefers-reduced-motion: reduce) { .gs-nav { transition: none; } }
        .gs-nav .pk-seg { display: flex; width: max-content; min-width: 100%; }
        .gs-nav .pk-seg button { flex: 1 0 auto; min-block-size: 40px; padding: .5rem .85rem; font-size: .86rem; }
        .gs-pane { display: flex; flex-direction: column; gap: 1.25rem; }
        .gs-pane[hidden]:not([hidden="until-found"]) { display: none; }
        .gs-wrap .card { max-width: 100%; margin: 0; }
        .gs-h3 { font-size: .95rem; margin: 0 0 .5rem; }
        .gs-hr { border: none; border-top: 1px solid var(--bd-e2e8f0, #e2e8f0); margin: 1.1rem 0; }
        .gs-save { width: 100%; margin-top: .5rem; }
        @media (max-width: 600px) { .gs-nav .pk-seg button { padding: .5rem .55rem; font-size: .78rem; } }
    </style>
</head>
<body>

<?php $nav_active = 'site-settings'; require __DIR__ . '/_nav.php'; ?>

<div role="main" class="dash-wrap">

    <?php if ($flash['msg']): ?>
        <div class="alert alert-<?= $flash['type'] === 'error' ? 'error' : 'success' ?>"
             style="margin-bottom:1.5rem">
            <?= htmlspecialchars($flash['msg']) ?>
        </div>
    <?php endif; ?>

    <?php $admin_tab = $isCommTab ? 'communication' : $tab; require __DIR__ . '/_admin_tabs.php'; ?>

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
            <div class="stat-card">
                <div class="label">Version</div>
                <div class="value" style="font-size:1.1rem"><?= htmlspecialchars(APP_VERSION) ?></div>
                <?php if (update_available()): ?>
                <div style="margin-top:.35rem;font-size:.78rem;color:var(--fg-92400e, #92400e)">
                    Update available: v<?= htmlspecialchars(get_setting('latest_version')) ?>
                    &middot; <a href="<?= htmlspecialchars(CHANGELOG_URL) ?>" target="_blank" rel="noopener">changelog</a>
                </div>
                <?php endif; ?>
                <form method="post" action="/admin_settings.php?tab=dashboard" style="margin-top:.4rem">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <input type="hidden" name="tab" value="dashboard">
                    <input type="hidden" name="action" value="check_update">
                    <button type="submit" class="btn btn-outline" style="padding:.15rem .6rem;font-size:.72rem">Check now</button>
                </form>
            </div>
        </div>

        <div style="display:flex;gap:.75rem;margin-top:1.5rem;flex-wrap:wrap">
            <a href="/admin_settings.php?tab=users" class="btn btn-primary">Manage Users</a>
            <a href="/admin_settings.php?tab=events" class="btn btn-outline">Manage Events</a>
            <a href="/admin_settings.php?tab=logs" class="btn btn-outline">View Logs</a>
            <a href="/admin_settings.php?tab=reports" class="btn btn-outline">Reports</a>
            <a href="/phpadmin/" class="btn btn-outline" target="_blank">Database Admin</a>
        </div>

    </div>

    <!-- ── Reports tab ── -->
    <div class="tab-panel <?= $tab === 'reports' ? 'active' : '' ?>">
        <?php if ($tab === 'reports'): ?>

        <p style="color:var(--fg-64748b, #64748b);font-size:.875rem;margin-bottom:1.5rem">
            User growth, verification, and event engagement at a glance.
        </p>

        <div class="stats">
            <div class="stat-card">
                <div class="label">Total Users</div>
                <div class="value"><?= $rep['total'] ?></div>
            </div>
            <div class="stat-card">
                <div class="label">New (7 days)</div>
                <div class="value"><?= $rep['new_7d'] ?></div>
            </div>
            <div class="stat-card">
                <div class="label">Active (7 days)</div>
                <div class="value"><?= $rep['active_7d'] ?></div>
            </div>
            <div class="stat-card">
                <div class="label">Active (24 hours)</div>
                <div class="value"><?= $rep['active_24h'] ?></div>
            </div>
            <div class="stat-card">
                <div class="label">Email Verified</div>
                <div class="value"><?= $rep['email_ver'] ?></div>
            </div>
            <div class="stat-card">
                <div class="label">Phone Verified</div>
                <div class="value"><?= $rep['phone_ver'] ?></div>
            </div>
            <div class="stat-card">
                <div class="label">MFA Enabled</div>
                <div class="value"><?= $rep['mfa'] ?></div>
            </div>
            <div class="stat-card">
                <div class="label">Paid Tier</div>
                <div class="value"><?= $rep['paid'] ?></div>
            </div>
        </div>

        <div class="card" style="margin-top:1.5rem">
            <h2>Signups per day</h2>
            <div class="subtitle">Last 21 days (UTC)</div>
            <?php foreach ($signups_by_day as $day => $count): ?>
            <div class="bar-row">
                <span class="bar-label"><?= htmlspecialchars(date('M j', strtotime($day))) ?></span>
                <span class="bar-track"><span class="bar-fill" style="width:<?= $count > 0 ? round($count / $signups_max * 100) : 0 ?>%"></span></span>
                <span class="bar-n"><?= $count ?></span>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="card" style="margin-top:1.5rem">
            <h2>Newest users</h2>
            <div class="subtitle">15 most recent signups</div>
            <div class="table-card">
                <table>
                    <thead>
                        <tr>
                            <th>ID</th><th>Username</th><th>Email</th><th>Role</th><th>Tier</th>
                            <th>Email&nbsp;✓</th><th>Phone&nbsp;✓</th><th>Joined</th><th>Last login</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rep_newest as $u): ?>
                        <tr>
                            <td><?= (int)$u['id'] ?></td>
                            <td><?= htmlspecialchars($u['username']) ?></td>
                            <td><?= htmlspecialchars($u['email'] ?? '') ?></td>
                            <td><?= htmlspecialchars($u['role']) ?></td>
                            <td><?= htmlspecialchars($u['tier'] ?? 'Free') ?></td>
                            <td style="text-align:center"><?= $u['email_verified'] ? '<span style="color:var(--fg-16a34a, #16a34a)">✓</span>' : '<span style="color:#cbd5e1">—</span>' ?></td>
                            <td style="text-align:center"><?= $u['phone_verified'] ? '<span style="color:var(--fg-16a34a, #16a34a)">✓</span>' : '<span style="color:#cbd5e1">—</span>' ?></td>
                            <td><?= htmlspecialchars($u['created_at'] ? date('M j, Y', strtotime($u['created_at'])) : '') ?></td>
                            <td><?= htmlspecialchars($u['last_login'] ? date('M j, Y', strtotime($u['last_login'])) : '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card" style="margin-top:1.5rem">
            <h2>Event engagement</h2>
            <div class="subtitle">Events and RSVPs across the site</div>
            <div class="stats">
                <div class="stat-card">
                    <div class="label">Events Total</div>
                    <div class="value"><?= $rep['ev_total'] ?></div>
                </div>
                <div class="stat-card">
                    <div class="label">Events (7 days)</div>
                    <div class="value"><?= $rep['ev_7d'] ?></div>
                </div>
                <div class="stat-card">
                    <div class="label">Upcoming Events</div>
                    <div class="value"><?= $rep['ev_upcoming'] ?></div>
                </div>
                <div class="stat-card">
                    <div class="label">Invites Total</div>
                    <div class="value"><?= $rep['inv_total'] ?></div>
                </div>
                <div class="stat-card">
                    <div class="label">Yes RSVPs</div>
                    <div class="value"><?= $rep['rsvp_yes'] ?></div>
                </div>
            </div>
        </div>

        <?php endif; ?>
    </div>

    <!-- ── Activity tab ── -->
    <div class="tab-panel <?= $tab === 'activity' ? 'active' : '' ?>">
        <?php if ($tab === 'activity'): ?>
        <p style="color:var(--fg-64748b, #64748b);font-size:.875rem;margin-bottom:1rem">
            Live snapshot of current site usage &mdash; auto-refreshes every 30s.
            <button type="button" class="btn btn-outline" id="actRefresh" style="margin-left:.5rem;padding:.2rem .6rem;font-size:.8rem">Refresh now</button>
            <span id="actAsOf" style="color:var(--fg-64748b, #64748b);font-size:.8rem;margin-left:.5rem">as of <?= htmlspecialchars($act['as_of']) ?></span>
        </p>

        <div class="stats">
            <div class="stat-card"><div class="label">Live timers</div><div class="value" id="actTimers"><?= (int)$act['timers_running'] ?></div></div>
            <div class="stat-card"><div class="label">Active games</div><div class="value" id="actGames"><?= (int)$act['active_games'] ?></div><div class="subtitle" id="actPlaying"><?= (int)$act['still_playing'] ?> playing</div></div>
            <div class="stat-card"><div class="label">Active users &middot; 1h</div><div class="value" id="actUsers"><?= (int)$act['active_users_1h'] ?></div></div>
            <div class="stat-card"><div class="label">API calls &middot; 1h</div><div class="value" id="actApi"><?= (int)$act['api_calls_1h'] ?></div></div>
            <div class="stat-card"><div class="label">Notif queue</div><div class="value" id="actQueue"><?= (int)$act['notif_queue'] ?></div></div>
            <div class="stat-card"><div class="label">Failed &middot; 24h</div><div class="value" id="actFailed" style="<?= (int)$act['notif_failed_24h'] > 0 ? 'color:var(--fg-dc2626, #dc2626)' : '' ?>"><?= (int)$act['notif_failed_24h'] ?></div></div>
            <div class="stat-card" id="actWahaCard" style="<?= $act['waha_status'] === '' ? 'display:none' : '' ?>">
                <div class="label">WhatsApp</div>
                <div class="value" id="actWaha" style="font-size:1rem;<?= $act['waha_status'] === 'WORKING' ? 'color:var(--fg-16a34a, #16a34a)' : 'color:var(--fg-dc2626, #dc2626)' ?>"><?= htmlspecialchars($act['waha_status'] ?: '—') ?></div>
                <div class="subtitle" id="actWahaAge"><?= $act['waha_status_age'] >= 0 ? 'checked ' . (int)ceil($act['waha_status_age'] / 60) . 'm ago' : '' ?></div>
            </div>
        </div>
        <div id="actDrainPaused" style="<?= $act['drain_paused_until'] !== '' ? '' : 'display:none;' ?>margin-top:.75rem;padding:.55rem .75rem;background:var(--bg-fef2f2, #fef2f2);border:1px solid var(--bd-fca5a5, #fca5a5);border-radius:8px;font-size:.83rem;color:var(--fg-dc2626, #dc2626);font-weight:600">
            &#9888; Notification sending is paused (provider rate limit) until <span id="actDrainUntil"><?= htmlspecialchars($act['drain_paused_until']) ?></span> UTC. Queued messages resume automatically.
        </div>
        <div id="actDeadRows" style="<?= (int)$act['notif_dead'] > 0 ? '' : 'display:none;' ?>margin-top:.75rem;padding:.55rem .75rem;background:var(--bg-fffbeb, #fffbeb);border:1px solid var(--bd-fcd34d, #fcd34d);border-radius:8px;font-size:.83rem;color:var(--fg-b45309, #b45309);font-weight:600">
            &#9888; <span id="actDeadCount"><?= (int)$act['notif_dead'] ?></span> notification(s) gave up after 3 retries. <a href="/sms_log.php?status=failed" style="color:var(--fg-b45309, #b45309)">View the delivery log</a> for errors; resend from the event roster.
        </div>
        <p style="color:var(--fg-64748b, #64748b);font-size:.78rem;margin-top:.5rem">
            &ldquo;Active users&rdquo; is an estimate from logged activity in the last hour (individual connections aren&rsquo;t tracked). &ldquo;Live timers&rdquo; counts tournament clocks that have polled within the last 2 minutes. &ldquo;Failed &middot; 24h&rdquo; counts provider-level delivery failures in the notification log.
        </p>

        <div class="card" style="margin-top:1.25rem">
            <h2>Live tournament timers</h2>
            <div class="subtitle" id="actTimersEmpty" style="<?= $act['timers'] ? 'display:none' : '' ?>">No timers running right now.</div>
            <ul id="actTimersList" style="list-style:none;padding:0;margin:.5rem 0 0">
                <?php foreach ($act['timers'] as $t): ?>
                <li style="padding:.3rem 0;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)"><?= htmlspecialchars($t['title']) ?> <span style="color:var(--fg-64748b, #64748b)">&mdash; Level <?= (int)$t['level'] ?></span></li>
                <?php endforeach; ?>
            </ul>
        </div>

        <div class="card" style="margin-top:1.25rem">
            <h2>Recent activity</h2>
            <div class="subtitle">Last 15 logged actions</div>
            <div class="table-card">
                <table>
                    <thead><tr><th>Time</th><th>User</th><th>Action</th></tr></thead>
                    <tbody id="actRecent">
                    <?php foreach ($act['recent'] as $r): ?>
                        <tr><td><?= htmlspecialchars($r['time']) ?></td><td><?= htmlspecialchars($r['user']) ?></td><td><?= htmlspecialchars($r['action']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <script nonce="<?= csp_nonce() ?>">
        (function(){
            var CSRF = <?= js_json($token) ?>;
            function esc(s){ var d=document.createElement('div'); d.textContent=(s==null?'':String(s)); return d.innerHTML; }
            function paint(d){
                document.getElementById('actTimers').textContent = d.timers_running;
                document.getElementById('actGames').textContent  = d.active_games;
                document.getElementById('actPlaying').textContent = d.still_playing + ' playing';
                document.getElementById('actUsers').textContent  = d.active_users_1h;
                document.getElementById('actApi').textContent    = d.api_calls_1h;
                document.getElementById('actQueue').textContent  = d.notif_queue;
                var af = document.getElementById('actFailed');
                af.textContent = d.notif_failed_24h;
                af.style.color = (parseInt(d.notif_failed_24h) > 0) ? 'var(--fg-dc2626, #dc2626)' : '';
                document.getElementById('actDrainPaused').style.display = d.drain_paused_until ? '' : 'none';
                document.getElementById('actDrainUntil').textContent = d.drain_paused_until || '';
                document.getElementById('actDeadRows').style.display = (parseInt(d.notif_dead) > 0) ? '' : 'none';
                document.getElementById('actDeadCount').textContent = d.notif_dead;
                var wc = document.getElementById('actWahaCard');
                if (wc) {
                    wc.style.display = d.waha_status ? '' : 'none';
                    var wv = document.getElementById('actWaha');
                    wv.textContent = d.waha_status || '—';
                    wv.style.color = d.waha_status === 'WORKING' ? 'var(--fg-16a34a, #16a34a)' : 'var(--fg-dc2626, #dc2626)';
                    document.getElementById('actWahaAge').textContent =
                        (d.waha_status_age >= 0) ? 'checked ' + Math.ceil(d.waha_status_age / 60) + 'm ago' : '';
                }
                document.getElementById('actAsOf').textContent   = 'as of ' + d.as_of;
                var timers = d.timers || [];
                document.getElementById('actTimersList').innerHTML = timers.map(function(t){
                    return '<li style="padding:.3rem 0;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)">' + esc(t.title) + ' <span style="color:var(--fg-64748b, #64748b)">&mdash; Level ' + esc(t.level) + '</span></li>';
                }).join('');
                document.getElementById('actTimersEmpty').style.display = timers.length ? 'none' : '';
                var recent = d.recent || [];
                document.getElementById('actRecent').innerHTML = recent.map(function(r){
                    return '<tr><td>' + esc(r.time) + '</td><td>' + esc(r.user) + '</td><td>' + esc(r.action) + '</td></tr>';
                }).join('');
            }
            function poll(){
                if (document.hidden) return;
                var fd = new FormData(); fd.append('csrf_token', CSRF); fd.append('action', 'activity_snapshot');
                fetch('/admin_settings_dl.php', { method:'POST', body:fd, credentials:'same-origin' })
                    .then(function(r){ return r.json(); })
                    .then(function(j){ if (j && j.ok && j.data) paint(j.data); })
                    .catch(function(){});
            }
            var btn = document.getElementById('actRefresh');
            if (btn) btn.addEventListener('click', poll);
            setInterval(poll, 30000);
            poll();
        })();
        </script>
        <?php endif; ?>
    </div>

    <!-- ── General tab: six sections, switched like Account Settings (v1.36.0) ── -->
    <div class="tab-panel <?= $tab === 'general' ? 'active' : '' ?>">
    <div class="gs-wrap" id="gsWrap">
    <div class="gs-nav">
        <div class="pk-seg" id="gsSeg" data-seg-role="tablist" aria-label="General settings sections">
            <span class="pk-seg-thumb"></span>
            <?php foreach (GS_PANES as $_p => $_label): ?>
            <button type="button" id="gs-tab-<?= $_p ?>" data-pane="<?= $_p ?>" data-act="gsTab" role="tab" aria-selected="<?= $_p === $gs_pane ? 'true' : 'false' ?>"<?= $_p === $gs_pane ? ' class="active"' : '' ?>><?= $_label ?></button>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ═══ Site ═══ -->
    <section <?= $gs_panel('site') ?>>
        <div class="card">
            <h2>Site</h2>
            <p class="subtitle">The site&rsquo;s name, its address and the timezone events are anchored to.</p>
            <form method="post" action="/admin_settings.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="general">
                <input type="hidden" name="tab" value="general">
                <input type="hidden" name="gs_pane" value="site">
                <div class="form-group">
                    <label for="site_name">Site Name</label>
                    <input type="text" id="site_name" name="site_name"
                           value="<?= htmlspecialchars($site_name) ?>"
                           autocomplete="off" required>
                    <p class="hint">Shown in the nav bar, page titles, and footer.</p>
                </div>
                <div class="form-group">
                    <label for="site_url">Site URL</label>
                    <input type="url" id="site_url" name="site_url"
                           value="<?= htmlspecialchars(get_setting('site_url')) ?>"
                           placeholder="https://yourdomain.com"
                           autocomplete="off">
                    <p class="hint">Full URL (e.g. <code>https://gamenight.example.com</code>). Used in emails and notifications. Leave blank to auto-detect from request.</p>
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
                    <p class="hint">The home timezone all events are anchored to. Changing it re-anchors every existing event so their actual times are preserved (no event shifts). Current server time: <strong><?= date('Y-m-d H:i:s') ?></strong></p>
                </div>
                <button type="submit" class="btn btn-primary gs-save">Save</button>
            </form>
        </div>
    </section>

    <!-- ═══ Features ═══ -->
    <section <?= $gs_panel('features') ?>>
        <div class="card">
            <h2>Features</h2>
            <p class="subtitle">What members can do, and which parts of the site are on.</p>
            <form method="post" action="/admin_settings.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="general">
                <input type="hidden" name="tab" value="general">
                <input type="hidden" name="gs_pane" value="features">
                <div class="form-group" style="margin-top:.5rem">
                    <label class="setting-toggle">
                        <input type="checkbox" name="allow_registration" value="1" class="pk-toggle-input"
                               <?= get_setting('allow_registration', '1') === '1' ? 'checked' : '' ?>>
                        <span class="pk-toggle-slider"></span>
                        Allow new user registration
                    </label>
                    <p class="hint">When off, the Sign Up page returns a 403 and the link is hidden from the login page.</p>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label class="setting-toggle">
                        <input type="checkbox" name="allow_user_events" value="1" class="pk-toggle-input"
                               <?= get_setting('allow_user_events', '0') === '1' ? 'checked' : '' ?>>
                        <span class="pk-toggle-slider"></span>
                        Allow users to create events
                    </label>
                    <p class="hint">When on, registered users can create events and invite others. Users can only edit/delete their own events.</p>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label class="setting-toggle">
                        <input type="checkbox" name="allow_maybe_rsvp" value="1" class="pk-toggle-input"
                               <?= get_setting('allow_maybe_rsvp', '1') === '1' ? 'checked' : '' ?>>
                        <span class="pk-toggle-slider"></span>
                        Allow &ldquo;Maybe&rdquo; RSVP response
                    </label>
                    <p class="hint">When off, the Maybe option is removed from RSVP buttons and invite emails.</p>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label class="setting-toggle">
                        <input type="checkbox" name="show_calendar" value="1" class="pk-toggle-input"
                               <?= get_setting('show_calendar', '1') === '1' ? 'checked' : '' ?>>
                        <span class="pk-toggle-slider"></span>
                        Enable Calendar
                    </label>
                    <p class="hint">When off, the Calendar page is disabled and the nav link is hidden.</p>
                </div>
                <button type="submit" class="btn btn-primary gs-save">Save</button>
            </form>
        </div>
    </section>

    <!-- ═══ Notifications ═══ -->
    <section <?= $gs_panel('notifications') ?>>
        <div class="card">
            <h2>Notifications</h2>
            <p class="subtitle">Email, text and WhatsApp to members and guests: the master switch, the reminders new events start with, and the daily limits on hosts&rsquo; messages.</p>
            <form method="post" action="/admin_settings.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="general">
                <input type="hidden" name="tab" value="general">
                <input type="hidden" name="gs_pane" value="notifications">
                <div class="form-group" style="margin-top:.5rem">
                    <label class="setting-toggle">
                        <input type="checkbox" name="notifications_enabled" value="1" class="pk-toggle-input"
                               <?= get_setting('notifications_enabled', '0') === '1' ? 'checked' : '' ?>>
                        <span class="pk-toggle-slider"></span>
                        Enable Notifications
                    </label>
                    <p class="hint">When off, no email, SMS, or WhatsApp notifications will be sent (invites, reminders, updates). Test messages from the Email/SMS tabs still work.</p>
                </div>
                <hr class="gs-hr">
                <h3 class="gs-h3">Event reminders</h3>
                <p class="hint" style="margin-bottom:.75rem">Every new event starts with these reminders; the host changes them on the event itself. Each is a number and a unit before the start, up to <?= REMINDER_OFFSETS_MAX ?>.</p>
                <?php
                $__defs = json_decode(get_setting('default_reminder_offsets', '[2880,720]'), true);
                if (!is_array($__defs)) $__defs = [2880, 720];
                ?>
                <div class="form-group">
                    <label id="remDefaultsLabel">Site default reminders</label>
                    <div class="pk-rem-list" id="remDefaults" role="group" aria-labelledby="remDefaultsLabel" style="max-width:360px;margin-top:.3rem"
                         data-name="reminder_default_offsets[]" data-max="<?= REMINDER_OFFSETS_MAX ?>"
                         data-empty="New events start with no reminders."
                         data-offsets="<?= implode(',', array_map('intval', $__defs)) ?>"></div>
                </div>
                <hr class="gs-hr">
                <h3 class="gs-h3">Sending limits</h3>
                <p class="hint" style="margin-bottom:.75rem">Hosts&rsquo; messages and polls go to every guest at once, so they have their own daily limits, on the site, through a connected app and by text command.</p>
                <?php require_once __DIR__ . '/svc/messages.php'; ?>
                <div class="form-group" style="margin-top:.5rem">
                    <label for="host_message_daily_cap">Messages per event per day</label>
                    <input type="number" id="host_message_daily_cap" name="host_message_daily_cap" min="0" max="1000" step="1" inputmode="numeric" style="max-width:8rem"
                           value="<?= (int)get_setting('host_message_daily_cap', (string)GN_HOST_MESSAGE_EVENT_CAP_DEFAULT) ?>">
                    <p class="hint">How many messages and polls a host can send to one event's guests in 24 hours, from the site, a connected app or a text command. Each one goes to every guest at once. 0 means no limit.</p>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label for="host_message_sender_daily_cap">Messages per host per day</label>
                    <input type="number" id="host_message_sender_daily_cap" name="host_message_sender_daily_cap" min="0" max="1000" step="1" inputmode="numeric" style="max-width:8rem"
                           value="<?= (int)get_setting('host_message_sender_daily_cap', (string)GN_HOST_MESSAGE_SENDER_CAP_DEFAULT) ?>">
                    <p class="hint">The same count for one person across all their events, so making more events does not get around the limit above. 0 means no limit.</p>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label class="setting-toggle">
                        <input type="checkbox" name="host_delivery_cap_enabled" value="1" class="pk-toggle-input"
                               <?= get_setting('host_delivery_cap_enabled', '1') === '1' ? 'checked' : '' ?>>
                        <span class="pk-toggle-slider"></span>
                        Limit guests reached per host per day
                    </label>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label for="host_delivery_daily_cap">Guests reached per host per day</label>
                    <input type="number" id="host_delivery_daily_cap" name="host_delivery_daily_cap" min="1" max="100000" step="1" inputmode="numeric" style="max-width:8rem"
                           value="<?= (int)get_setting('host_delivery_daily_cap', (string)GN_HOST_DELIVERY_CAP_DEFAULT) ?>">
                    <p class="hint">Counts people, not sends: a message to 80 guests uses 80. Every email and text costs per person, so this is what keeps one account from sending in bulk. A host with 80 guests can still send them 12 messages a day at 1,000. Used only while the switch above is on.</p>
                </div>
                <hr class="gs-hr">
                <h3 class="gs-h3">Browser notifications</h3>
                <div class="form-group" style="margin-top:.5rem">
                    <label for="push_extra_hosts">Extra browser-push services</label>
                    <input type="text" id="push_extra_hosts" name="push_extra_hosts" placeholder="push.example.com, .example.net"
                           value="<?= htmlspecialchars(get_setting('push_extra_hosts', ''), ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                    <p class="hint">Browser notifications are delivered only through the known push services (Google, Mozilla, Microsoft, Apple). A browser that uses another service needs its host listed here, comma-separated; a leading dot covers subdomains.</p>
                </div>
                <button type="submit" class="btn btn-primary gs-save">Save</button>
            </form>
        </div>
    </section>

    <!-- ═══ Security ═══ -->
    <section <?= $gs_panel('security') ?>>
        <div class="card">
            <h2>Security</h2>
            <p class="subtitle">Who is told about suspicious sign-ups and sign-ins, and how.</p>
            <form method="post" action="/admin_settings.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="general">
                <input type="hidden" name="tab" value="general">
                <input type="hidden" name="gs_pane" value="security">
                <div class="form-group" style="margin-top:.5rem">
                    <label class="setting-toggle">
                        <input type="checkbox" name="security_alerts" value="1" class="pk-toggle-input"
                               <?= get_setting('security_alerts', '1') === '1' ? 'checked' : '' ?>>
                        <span class="pk-toggle-slider"></span>
                        Security alerts
                    </label>
                    <p class="hint">Tell the admins when the sign-up honeypot is hit, a sign-up is posted by a client that never ran the page, the sign-up or resend-verification limit refuses someone, verification mail is withheld by its per-account cap, an opted-out address is used, sign-in is locked after failed attempts, or sign-up posts in one hour reach the burst alarm below. At most one message per kind per hour; every hit is in the Logs tab regardless.</p>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label for="security_alert_phone">Text security alerts to</label>
                    <input type="tel" id="security_alert_phone" name="security_alert_phone" placeholder="555-123-4567" autocomplete="off"
                           value="<?= htmlspecialchars(get_setting('security_alert_phone', ''), ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                    <p class="hint">A mobile number for the alerts, texted through the SMS provider even while Enable Notifications is off. Leave it blank and each admin is notified the way their Preferred Contact says. Admins see every alert in their inbox either way.</p>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label for="signup_burst_per_hour">Sign-up burst alarm</label>
                    <input type="number" id="signup_burst_per_hour" name="signup_burst_per_hour" min="0" max="1000" step="1" inputmode="numeric" style="max-width:8rem"
                           value="<?= (int)get_setting('signup_burst_per_hour', (string)SIGNUP_BURST_PER_HOUR_DEFAULT) ?>">
                    <p class="hint">Alert when this many sign-up posts arrive within one hour, counted across every address, refused posts included. The message says how many posts came from how many addresses. A normal day sees one or two posts; a bot that paces each of its addresses under the per-address limit still adds up here. 0 turns it off.</p>
                </div>
                <button type="submit" class="btn btn-primary gs-save">Save</button>
            </form>
        </div>
    </section>

    <!-- ═══ Public pages ═══ -->
    <section <?= $gs_panel('public') ?>>
        <div class="card">
            <h2>Public pages</h2>
            <p class="subtitle">What visitors who are not signed in see, how the site shows in search results and shared links, and the donation banner.</p>
            <form method="post" action="/admin_settings.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="general">
                <input type="hidden" name="tab" value="general">
                <input type="hidden" name="gs_pane" value="public">
                <h3 class="gs-h3">Landing page</h3>
                <div class="form-group" style="margin-top:.5rem">
                    <label class="setting-toggle">
                        <input type="checkbox" name="show_landing_page" value="1" class="pk-toggle-input"
                               <?= get_setting('show_landing_page', '0') === '1' ? 'checked' : '' ?>>
                        <span class="pk-toggle-slider"></span>
                        Show Landing Page
                    </label>
                    <p class="hint">When on, visitors who are not logged in see a marketing-style landing page instead of the posts feed. Logged-in users always see the normal home page.</p>
                </div>
                <div class="form-group" style="margin-top:.5rem">
                    <label class="setting-toggle">
                        <input type="checkbox" name="show_upcoming_events" value="1" class="pk-toggle-input"
                               <?= get_setting('show_upcoming_events', '1') === '1' ? 'checked' : '' ?>>
                        <span class="pk-toggle-slider"></span>
                        Show &ldquo;Upcoming Events&rdquo; on the landing page
                    </label>
                    <p class="hint">When off, the upcoming-events section is hidden for all visitors.</p>
                </div>
                <hr class="gs-hr">
                <h3 class="gs-h3">Search &amp; sharing</h3>
                <p class="hint" style="margin-bottom:.75rem">What search engines and link previews show for the landing page, and the ownership proofs for Google Search Console and Bing Webmaster Tools.</p>
                <div class="form-group">
                    <label for="seo_title">Search title</label>
                    <input type="text" name="seo_title" id="seo_title" maxlength="70"
                           value="<?= htmlspecialchars(get_setting('seo_title', ''), ENT_QUOTES | ENT_SUBSTITUTE) ?>"
                           placeholder="Free Poker Tournament Timer &amp; League Manager | <?= htmlspecialchars($site_name, ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                    <p class="hint">The landing page's <code>&lt;title&gt;</code> and headline in search results. About 60 characters show in full. Blank uses the default shown here.</p>
                </div>
                <div class="form-group">
                    <label for="seo_description">Search description</label>
                    <textarea name="seo_description" id="seo_description" rows="2" maxlength="160"
                              placeholder="Free poker tournament timer with blind schedules, game-night invites and RSVP tracking, walk-in QR check-in, payouts, and league leaderboards."><?= htmlspecialchars(get_setting('seo_description', ''), ENT_QUOTES | ENT_SUBSTITUTE) ?></textarea>
                    <p class="hint">The snippet under the headline, and the text on shared links. Up to 160 characters. Blank uses the default.</p>
                </div>
                <div class="form-group">
                    <label for="google_site_verification">Google Search Console verification</label>
                    <input type="text" name="google_site_verification" id="google_site_verification" autocomplete="off" spellcheck="false"
                           value="<?= htmlspecialchars(get_setting('google_site_verification', ''), ENT_QUOTES | ENT_SUBSTITUTE) ?>"
                           placeholder="Paste the token, or the whole &lt;meta&gt; tag Google gives you">
                    <p class="hint">Search Console → Add property → HTML tag method. Paste, save, then click Verify there. The tag is emitted on the landing page only.</p>
                </div>
                <div class="form-group">
                    <label for="bing_site_verification">Bing Webmaster Tools verification</label>
                    <input type="text" name="bing_site_verification" id="bing_site_verification" autocomplete="off" spellcheck="false"
                           value="<?= htmlspecialchars(get_setting('bing_site_verification', ''), ENT_QUOTES | ENT_SUBSTITUTE) ?>"
                           placeholder="msvalidate.01 token (or import from Search Console and leave this blank)">
                </div>
                <hr class="gs-hr">
                <h3 class="gs-h3">Donation banner</h3>
                <p class="hint" style="margin-bottom:.75rem">When a donation URL is set, a banner appears on the home page above the posts and a small link appears in the footer.</p>
                <div class="form-group">
                    <label for="donation_url">Donation URL</label>
                    <input type="url" name="donation_url" id="donation_url"
                           value="<?= htmlspecialchars(get_setting('donation_url', '')) ?>"
                           placeholder="https://paypal.me/yourname or https://venmo.com/yourname">
                    <p class="hint">PayPal.me, Venmo, Cash App, Buy Me a Coffee, etc. Leave blank to disable.</p>
                </div>
                <div class="form-group">
                    <label for="donation_message">Donation Message</label>
                    <input type="text" name="donation_message" id="donation_message"
                           value="<?= htmlspecialchars(get_setting('donation_message', '')) ?>"
                           placeholder="Enjoying Game Night? Help keep the lights on.">
                    <p class="hint">Custom text shown on the banner. If blank, a default message is used.</p>
                </div>
                <button type="submit" class="btn btn-primary gs-save">Save</button>
            </form>
        </div>
        <div class="card">
            <h2>Share image</h2>
            <p class="subtitle">The picture shown when the site is shared on social media or in chat apps, and the image search engines pair with the landing page. Card-shaped: <strong>1200 &times; 630</strong> pixels (1.91:1). Without one, the header banner is used and gets cropped.</p>
            <?php /* Share image (og:image). Its own forms: a file upload cannot
                     ride inside the general settings form. */ ?>
            <?php $seo_og_image_path = get_setting('seo_og_image_path', ''); if ($seo_og_image_path): ?>
            <div style="background:var(--bg-f1f5f9, #f1f5f9);padding:.65rem;border-radius:8px;margin-bottom:.85rem;text-align:center">
                <img src="<?= htmlspecialchars($seo_og_image_path, ENT_QUOTES | ENT_SUBSTITUTE) ?>?v=<?= time() ?>"
                     alt="Current share image" style="max-width:100%;max-height:200px;border-radius:6px">
            </div>
            <form method="post" action="/admin_settings.php" style="margin-bottom:1rem">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="seo_share_image_remove">
                <input type="hidden" name="tab" value="general">
                <button type="submit" class="btn btn-outline"
                        style="color:var(--fg-ef4444, #ef4444);border-color:var(--bd-fca5a5, #fca5a5);font-size:.82rem"
                        data-confirm="Remove the share image? Shared links fall back to the header banner." data-confirm-ok="Remove" data-confirm-danger="1">&#x2715; Remove Share Image</button>
            </form>
            <?php endif; ?>
            <form method="post" action="/admin_settings.php" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="seo_share_image_upload">
                <input type="hidden" name="tab" value="general">
                <div class="form-group">
                    <label><?= $seo_og_image_path ? 'Replace Share Image' : 'Upload Share Image' ?></label>
                    <input type="file" name="seo_share_image" required
                           accept="image/jpeg,image/png,image/webp"
                           style="display:block;width:100%;padding:.45rem 0;font-size:.875rem">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%">Upload</button>
            </form>
        </div>
    </section>

    <!-- ═══ Timer ═══ -->
    <section <?= $gs_panel('timer') ?>>
        <div class="card">
            <h2>Tournament timer</h2>
            <p class="subtitle">What the timer may show from other sites, and casting it to a TV.</p>
            <form method="post" action="/admin_settings.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="general">
                <input type="hidden" name="tab" value="general">
                <input type="hidden" name="gs_pane" value="timer">
                <div class="form-group">
                    <label for="stream_allowed_hosts">Allowed video stream hosts</label>
                    <textarea name="stream_allowed_hosts" id="stream_allowed_hosts" rows="2"
                              placeholder="pytv.example.com&#10;*.example.com"><?= htmlspecialchars(get_setting('stream_allowed_hosts', '')) ?></textarea>
                    <p class="hint">Extra hosts the timer's streaming panel may embed, in addition to the built-in
                       YouTube, Twitch, Vimeo, Kick and Prime Video support. One host per line (or comma-separated).
                       Use <code>*.example.com</code> to allow all subdomains (handy when a stream redirects through an
                       auth proxy on a sibling subdomain). Only <code>https</code> embeds work, and the host must permit
                       being framed. Leave blank to allow only the built-in providers.</p>
                    <p class="hint"><strong>This list is only for embeds.</strong> A <em>direct</em> video URL
                       ending in <code>.m3u8</code> (HLS, what a restreamer publishes) or <code>.mp4</code> needs
                       no entry here and no approval from you: hosts paste their own stream into a layout and it
                       plays. Only pages that must be put in an <code>&lt;iframe&gt;</code> need listing, because
                       framing an arbitrary site is a real hazard and a direct video source is not.</p>
                </div>
                <div class="form-group">
                    <label for="cast_app_id">Google Cast app ID</label>
                    <input type="text" name="cast_app_id" id="cast_app_id" autocomplete="off" spellcheck="false"
                           maxlength="8" pattern="[0-9A-Fa-f]{8}" placeholder="e.g. 1A2B3C4D"
                           value="<?= htmlspecialchars(get_setting('cast_app_id', ''), ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                    <p class="hint">Turns on the Cast button on the Tournament Timer, which sends the display
                       to a Chromecast or Google TV. Register a <strong>Custom Receiver</strong> in the
                       <a href="https://cast.google.com/publish" target="_blank" rel="noopener">Google Cast SDK Developer Console</a>
                       with the receiver URL
                       <code><?= htmlspecialchars(rtrim(get_site_url(), '/') . '/cast_receiver.php', ENT_QUOTES | ENT_SUBSTITUTE) ?></code>
                       and paste the eight-character app ID it gives you. Until the app is published there,
                       only Chromecasts registered as test devices in that console can receive. Blank hides the button.</p>
                </div>
                <button type="submit" class="btn btn-primary gs-save">Save</button>
            </form>
        </div>
    </section>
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

            <!-- Banner -->
            <div class="card">
                <h2>Banner / Logo Image</h2>
                <p class="subtitle">Replaces the site name text in the nav bar. JPEG, PNG, GIF, or WebP &mdash; max 2 MB.</p>
                <?php $banner_path = get_setting('banner_path', ''); ?>
                <?php if ($banner_path): ?>
                <div style="background:<?= htmlspecialchars(get_setting('nav_bg_color','') ?: '#0f172a') ?>;padding:.65rem 1rem;border-radius:8px;margin-bottom:.85rem;display:flex;align-items:center">
                    <img src="<?= htmlspecialchars($banner_path) ?>?v=<?= time() ?>"
                         alt="Current banner" style="max-height:40px;max-width:100%;display:block">
                </div>
                <form method="post" action="/admin_settings.php" style="margin-bottom:1rem">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="banner_remove">
                    <input type="hidden" name="tab" value="appearance">
                    <button type="submit" class="btn btn-outline"
                            style="color:var(--fg-ef4444, #ef4444);border-color:var(--bd-fca5a5, #fca5a5);font-size:.82rem"
                            data-confirm="Remove the banner?" data-confirm-ok="Remove" data-confirm-danger="1">&#x2715; Remove Banner</button>
                </form>
                <?php endif; ?>
                <form method="post" action="/admin_settings.php" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="banner_upload">
                    <input type="hidden" name="tab" value="appearance">
                    <div class="form-group">
                        <label><?= $banner_path ? 'Replace Banner' : 'Upload Banner' ?></label>
                        <input type="file" name="banner" required
                               accept="image/jpeg,image/png,image/gif,image/webp"
                               style="display:block;width:100%;padding:.45rem 0;font-size:.875rem">
                        <p class="hint">Recommended: transparent PNG, ~36–44 px tall.</p>
                    </div>
                    <button type="submit" class="btn btn-primary" style="width:100%">Upload</button>
                </form>
            </div>
        </div>

        <!-- Header Banner -->
        <div class="card" style="max-width:860px;margin-top:1.5rem">
            <h2>Header Banner</h2>
            <p class="subtitle">Large banner displayed in the center of the nav bar. JPEG, PNG, GIF, or WebP &mdash; max 4 MB.</p>
            <?php $header_banner_path = get_setting('header_banner_path', ''); ?>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:1.5rem;align-items:start">
                <div>
                    <?php if ($header_banner_path): ?>
                    <div style="background:<?= htmlspecialchars(get_setting('nav_bg_color','') ?: '#0f172a') ?>;padding:.65rem 1rem;border-radius:8px;margin-bottom:.85rem;text-align:center">
                        <img src="<?= htmlspecialchars($header_banner_path) ?>?v=<?= time() ?>"
                             alt="Current header banner" style="max-height:<?= max(20, min(200, (int)get_setting('header_banner_height','140'))) - 10 ?>px;max-width:100%">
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
                    <form method="post" action="/admin_settings.php" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                        <input type="hidden" name="action" value="header_banner_upload">
                        <input type="hidden" name="tab" value="appearance">
                        <div class="form-group">
                            <label><?= $header_banner_path ? 'Replace Header Banner' : 'Upload Header Banner' ?></label>
                            <input type="file" name="header_banner" required
                                   accept="image/jpeg,image/png,image/gif,image/webp"
                                   style="display:block;width:100%;padding:.45rem 0;font-size:.875rem">
                        </div>
                        <button type="submit" class="btn btn-primary" style="width:100%">Upload</button>
                    </form>
                </div>
                <div>
                    <form method="post" action="/admin_settings.php">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                        <input type="hidden" name="action" value="header_banner_height">
                        <input type="hidden" name="tab" value="appearance">
                        <div class="form-group">
                            <label>Header Height: <strong id="hh_label"><?= (int)get_setting('header_banner_height','140') ?>px</strong></label>
                            <input type="range" name="header_banner_height" id="hh_slider"
                                   min="20" max="200" value="<?= (int)get_setting('header_banner_height','140') ?>"
                                   style="width:100%;margin:.5rem 0"
                                   data-act-input="setHeaderHeightLabel" data-input-a1="@value">
                            <p class="hint">Controls the nav bar height when a header banner is displayed (20–200 px, default 46).</p>
                        </div>
                        <button type="submit" class="btn btn-primary" style="width:100%">Save Height</button>
                    </form>
                </div>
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
            <div style="display:flex;gap:.5rem;flex-wrap:wrap">
                <a href="/sms_log.php" class="btn btn-outline" style="font-size:.85rem;padding:.5rem 1rem">
                    View Notification Log (<?= $smsLogCount ?>)
                </a>
                <form method="post" action="/admin_settings.php"
                      data-confirm="Clear all log entries? This cannot be undone." data-confirm-danger="1">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="clear_logs">
                    <input type="hidden" name="tab" value="logs">
                    <button type="submit" class="btn"
                            style="background:#ef4444;color:#fff">Clear Logs</button>
                </form>
            </div>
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
                    <tr<?= $a['severity'] === 'critical' ? ' style="background:var(--bg-fef2f2, #fef2f2);color:var(--fg-991b1b, #991b1b);font-weight:500"' : '' ?>>
                        <td style="white-space:nowrap">
                            <?= htmlspecialchars(
                                (new DateTime($a['created_at'], new DateTimeZone('UTC')))
                                    ->setTimezone($local_tz)
                                    ->format('M j, Y g:i A')
                            ) ?>
                        </td>
                        <td><?php if (!empty($a['uid'])): ?><a href="/user_edit.php?id=<?= (int)$a['uid'] ?>"><?= htmlspecialchars($a['username']) ?></a><?php else: ?><?= htmlspecialchars($a['username']) ?><?php endif; ?></td>
                        <td><?= preg_replace_callback('/event id: (\d+)/', function ($m) use ($log_event_ids) {
                                $id = (int)$m[1];
                                return in_array($id, $log_event_ids, true)
                                    ? '<a href="/event_edit.php?id=' . $id . '">' . $m[0] . '</a>'
                                    : $m[0];
                            }, htmlspecialchars($a['action'])) ?></td>
                        <td style="white-space:nowrap"><?= htmlspecialchars((string)$a['ip']) ?><?php
                            // A way to the Banned Addresses page for an address
                            // that can be banned (v1.47.0). A link, never an
                            // action: the ban is made, and confirmed, over there.
                            $log_ip = (string)$a['ip'];
                            if ($log_ip !== '' && ip_ban_match($log_ip) !== null): ?>
                            <a href="/admin_bans.php" style="margin-left:.4rem;font-size:.75rem;font-weight:600;color:var(--fg-b91c1c, #b91c1c)">banned</a><?php
                            elseif ($log_ip !== '' && ip_ban_protected($log_ip) === null): ?>
                            <a href="/admin_bans.php?ip=<?= htmlspecialchars(rawurlencode($log_ip), ENT_QUOTES | ENT_SUBSTITUTE) ?>" style="margin-left:.4rem;font-size:.75rem;font-weight:600">Ban</a><?php
                            endif; ?></td>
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
    <div class="tab-panel <?= $tab === 'users' ? 'active' : '' ?>" id="usersTabPanel">

        <div class="ug-wrap">
            <div class="ug-toolbar">
                <input type="search" id="ugFilter" placeholder="Filter users…"
                       style="padding:.45rem .8rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;font-size:.85rem;width:220px">
                <span style="color:var(--fg-64748b, #64748b);font-size:.82rem;margin-left:auto" id="ugCount">
                    <?= count($users) ?> user<?= count($users) !== 1 ? 's' : '' ?>
                </span>
                <span style="color:var(--fg-64748b, #64748b);font-size:.75rem">Click any cell to edit &bull; Changes save automatically</span>
                <a href="/admin_settings.php?action=export_users" class="btn btn-outline btn-sm" style="padding:.4rem .85rem;font-size:.82rem">&#8681; Export CSV</a>
                <button class="btn btn-outline btn-sm" data-act="toggleUgImport" style="padding:.4rem .85rem;font-size:.82rem">&#8679; Import CSV</button>
                <button class="btn btn-primary btn-sm" data-act="openUserModal" style="padding:.4rem .85rem;font-size:.82rem">+ New User</button>
            </div>

            <div id="ugImportWrap" style="display:none;align-items:center;gap:.75rem;flex-wrap:wrap;padding:.75rem 1rem;border-bottom:1px solid var(--bd-e2e8f0, #e2e8f0);background:var(--bg-f8fafc, #f8fafc)">
                <form method="post" action="/admin_settings.php" enctype="multipart/form-data"
                      style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="import_users">
                    <input type="hidden" name="tab" value="users">
                    <input type="file" name="csv_file" accept=".csv" required
                           style="font-size:.82rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;padding:.3rem .5rem;background:var(--bg-ffffff, #ffffff)">
                    <button type="submit" class="btn btn-primary btn-sm" style="padding:.4rem .85rem;font-size:.82rem">Import</button>
                </form>
                <span style="font-size:.78rem;color:var(--fg-64748b, #64748b)">
                    CSV columns: <code>username, email, phone, role, preferred_contact, notes</code>
                    &bull; Existing usernames are skipped &bull; Imported users must change password on first login
                    &bull; <a href="/sample_users.csv" download style="color:var(--fg-2563eb, #2563eb)">Download sample CSV</a>
                </span>
            </div>

            <?php if (!admin_reauth_fresh()): ?>
            <div class="alert" role="note" style="background:var(--bg-fffbeb, #fffbeb);border:1px solid #f59e0b;color:var(--fg-92400e, #92400e);display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;justify-content:space-between;margin-bottom:.75rem">
                <span>Changing a user&rsquo;s name, email, phone or role, or deleting accounts, needs your own password, then not again for 10 minutes.</span>
                <button type="button" class="btn btn-sm btn-outline" data-act="ugReauthNow">Confirm it&rsquo;s you</button>
            </div>
            <?php endif; ?>
            <div id="ugBulkBar">
                <span class="bulk-label"><span id="ugBulkCount">0</span> selected</span>
                <form id="ugBulkDeleteForm" method="post" action="/admin_settings.php"
                      data-confirm="Delete selected users? This cannot be undone." data-confirm-ok="Delete" data-confirm-danger="1">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="bulk_delete">
                    <input type="hidden" name="tab" value="users">
                    <?php if (!admin_reauth_fresh()): ?><input type="password" name="admin_password" required autocomplete="current-password" placeholder="Your password" aria-label="Your password" style="padding:.3rem .5rem;border:1px solid var(--bd-bfdbfe, #bfdbfe);border-radius:6px;font-size:.82rem;width:9rem"><?php endif; ?>
                    <button type="submit" class="btn btn-sm" style="background:#ef4444;color:#fff">Delete Selected</button>
                </form>
                <form id="ugBulkRoleForm" method="post" action="/admin_settings.php" style="display:flex;gap:.4rem;align-items:center">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="bulk_role">
                    <input type="hidden" name="tab" value="users">
                    <?php if (!admin_reauth_fresh()): ?><input type="password" name="admin_password" required autocomplete="current-password" placeholder="Your password" aria-label="Your password" style="padding:.3rem .5rem;border:1px solid var(--bd-bfdbfe, #bfdbfe);border-radius:6px;font-size:.82rem;width:9rem"><?php endif; ?>
                    <select name="role" style="padding:.3rem .5rem;border:1px solid var(--bd-bfdbfe, #bfdbfe);border-radius:6px;font-size:.82rem;background:var(--bg-ffffff, #ffffff)">
                        <option value="user">Set role: User</option>
                        <option value="admin">Set role: Admin</option>
                    </select>
                    <button type="submit" class="btn btn-sm btn-outline">Apply</button>
                </form>
                <button class="btn btn-sm btn-outline" data-act="ugClearSelection">Clear</button>
            </div>

            <?php
            // Sortable header for the Users grid. Mirrors ev_sort_link() in
            // the events tab below: clicking a column toggles direction;
            // clicking a different column resets to ASC. The active column
            // shows an up/down triangle.
            function ug_sort_link(string $col, string $label, string $cur_sort, string $cur_dir): string {
                $dir   = ($cur_sort === $col && $cur_dir === 'ASC') ? 'desc' : 'asc';
                $arrow = $cur_sort === $col ? ($cur_dir === 'ASC' ? ' &#9650;' : ' &#9660;') : '';
                return '<a href="/admin_settings.php?tab=users&us=' . urlencode($col)
                     . '&ud=' . urlencode($dir) . '" style="color:inherit;text-decoration:none">'
                     . htmlspecialchars($label) . $arrow . '</a>';
            }
            ?>
            <table id="usersGrid">
                <thead>
                    <tr>
                        <th class="ug-cb-cell"><input type="checkbox" id="ugSelectAll" title="Select all"></th>
                        <th class="ug-id-cell"><?= ug_sort_link('id', '#', $users_sort, $users_dir) ?></th>
                        <th style="min-width:130px"><?= ug_sort_link('username', 'Username', $users_sort, $users_dir) ?></th>
                        <th style="min-width:180px"><?= ug_sort_link('email', 'Email', $users_sort, $users_dir) ?></th>
                        <th style="min-width:120px"><?= ug_sort_link('phone', 'Phone', $users_sort, $users_dir) ?></th>
                        <th style="min-width:90px"><?= ug_sort_link('role', 'Role', $users_sort, $users_dir) ?></th>
                        <th style="min-width:130px"><?= ug_sort_link('tier', 'Tier', $users_sort, $users_dir) ?></th>
                        <th style="min-width:110px"><?= ug_sort_link('preferred_contact', 'Notification', $users_sort, $users_dir) ?></th>
                        <th style="min-width:200px">Notes</th>
                        <th style="min-width:120px"><?= ug_sort_link('last_login', 'Last Login', $users_sort, $users_dir) ?></th>
                        <th class="ug-act-cell"></th>
                        <th class="ug-act-cell"></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u): $uid = (int)$u['id']; $isSelf = $uid === (int)$current['id']; ?>
                    <tr data-id="<?= $uid ?>" data-username="<?= htmlspecialchars(strtolower($u['username'])) ?>">
                        <td class="ug-cb-cell">
                            <?php if (!$isSelf): ?>
                            <input type="checkbox" class="ug-row-check" value="<?= $uid ?>"
                                   form="ugBulkDeleteForm">
                            <?php endif; ?>
                        </td>
                        <td class="ug-id-cell"><?= $uid ?></td>

                        <td><input class="ug-cell-input" type="text"
                                data-field="username" data-id="<?= $uid ?>"
                                value="<?= htmlspecialchars($u['username']) ?>"></td>

                        <td><input class="ug-cell-input" type="email"
                                data-field="email" data-id="<?= $uid ?>"
                                value="<?= htmlspecialchars($u['email'] ?? '') ?>"></td>

                        <td><input class="ug-cell-input" type="tel"
                                data-field="phone" data-id="<?= $uid ?>"
                                value="<?= htmlspecialchars($u['phone'] ?? '') ?>"></td>

                        <td>
                            <select class="ug-cell-select" data-field="role" data-id="<?= $uid ?>"
                                    <?= $isSelf ? 'disabled title="Cannot change your own role"' : '' ?>>
                                <option value="user"  <?= $u['role'] === 'user'  ? 'selected' : '' ?>>user</option>
                                <option value="admin" <?= $u['role'] === 'admin' ? 'selected' : '' ?>>admin</option>
                            </select>
                        </td>

                        <td>
                            <select class="ug-cell-select" data-field="tier" data-id="<?= $uid ?>">
                                <?php $cur_tier = $u['tier'] ?? 'Free'; foreach (TIER_LABELS as $tv => $tl): ?>
                                <option value="<?= $tv ?>" <?= $cur_tier === $tv ? 'selected' : '' ?>><?= htmlspecialchars($tl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>

                        <td>
                            <select class="ug-cell-select" data-field="preferred_contact" data-id="<?= $uid ?>">
                                <?php foreach (['email'=>'email','sms'=>'sms','both'=>'both','none'=>'none'] as $v=>$l): ?>
                                <option value="<?= $v ?>" <?= ($u['preferred_contact'] ?? 'email') === $v ? 'selected' : '' ?>><?= $l ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>

                        <td><input class="ug-cell-input" type="text"
                                data-field="notes" data-id="<?= $uid ?>"
                                value="<?= htmlspecialchars($u['notes'] ?? '') ?>"
                                placeholder="—"></td>

                        <td style="padding:.45rem .6rem;color:var(--fg-64748b, #64748b);font-size:.8rem;white-space:nowrap">
                            <?= htmlspecialchars($u['last_login'] ?? 'Never') ?>
                        </td>

                        <td class="ug-act-cell">
                            <a href="/user_edit.php?id=<?= $uid ?>" class="ug-edit-btn" title="Full edit">&#9881;</a>
                        </td>

                        <td class="ug-act-cell">
                            <?php if (!$isSelf): ?>
                            <form method="post" action="/admin_settings.php"
                                  data-confirm="<?= htmlspecialchars('Delete ' . $u['username'] . '? This cannot be undone.', ENT_QUOTES | ENT_SUBSTITUTE) ?>" data-confirm-ok="Delete" data-confirm-danger="1">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="tab" value="users">
                                <input type="hidden" name="id" value="<?= $uid ?>">
                                <button aria-label="Delete" type="submit" class="ug-del-btn" title="Delete">&#128465;</button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($users)): ?>
                    <tr><td colspan="12" style="text-align:center;color:var(--fg-64748b, #64748b);padding:2rem">No users found.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="ug-save-indicator" id="ugSaveIndicator">Saved</div>

        <script nonce="<?= csp_nonce() ?>">
        (function () {
            const csrf = <?= js_json($token) ?>;
            const ind  = document.getElementById('ugSaveIndicator');
            let saveTimer;

            function showSaved() {
                ind.style.display = 'block';
                clearTimeout(saveTimer);
                saveTimer = setTimeout(() => { ind.style.display = 'none'; }, 1800);
            }

            // Username, email, phone and role need the admin's own password once
            // per 10 minutes (v1.37.0): a 401 asks for it, then the save is retried.
            // Cancelling puts the old value back.
            function reauth() {
                return pkPrompt('Enter your own password to change this. It is not asked again for 10 minutes.',
                                { title: 'Confirm it is you', okLabel: 'Confirm', inputType: 'password' })
                    .then(pw => {
                        if (pw === null || pw === undefined || pw === '') return false;
                        const fd = new FormData();
                        fd.append('csrf_token', csrf); fd.append('action', 'admin_reauth'); fd.append('admin_password', pw);
                        return fetch('/admin_settings.php', { method: 'POST', body: fd }).then(r => r.json())
                            .then(j => { if (j && j.ok) return true; pkAlert((j && j.error) || 'That password did not work.'); return false; });
                    });
            }

            // The note's button: open the 10-minute window, then reload so the
            // row and bulk forms drop their password fields.
            window.ugReauthNow = function () { reauth().then(ok => { if (ok) location.reload(); }); };

            function saveField(id, field, value, el, prev, retried) {
                const fd = new FormData();
                fd.append('csrf_token', csrf);
                fd.append('action', 'update_user');
                fd.append('tab', 'users');
                fd.append('id', id);
                fd.append('field', field);
                fd.append('value', value);
                fetch('/admin_settings.php', { method: 'POST', body: fd })
                    .then(r => {
                        if (r.ok) { showSaved(); if (el) el.dataset.orig = value; }
                        else if (r.status === 401 && !retried) {
                            reauth().then(ok => {
                                if (ok) saveField(id, field, value, el, prev, true);
                                else if (el) { el.value = prev; el.dataset.orig = prev; }
                            });
                        }
                        else if (r.status === 409 && el) {
                            // last admin — revert
                            el.value = prev; el.dataset.orig = prev;
                            pkAlert('Cannot demote the last admin.');
                        }
                        else if (el) { el.value = prev; el.dataset.orig = prev; }
                    });
            }

            // Text inputs — save on change (blur or enter)
            document.querySelectorAll('#usersGrid .ug-cell-input').forEach(inp => {
                inp.dataset.orig = inp.value;
                inp.addEventListener('change', function () {
                    saveField(this.dataset.id, this.dataset.field, this.value, this, this.dataset.orig);
                });
            });

            // Selects — save immediately
            document.querySelectorAll('#usersGrid .ug-cell-select').forEach(sel => {
                sel.dataset.orig = sel.value;
                sel.addEventListener('change', function () {
                    saveField(this.dataset.id, this.dataset.field, this.value, this, this.dataset.orig);
                });
            });

            // ── Multi-select ──────────────────────────────────────────────
            const selectAll  = document.getElementById('ugSelectAll');
            const bulkBar    = document.getElementById('ugBulkBar');
            const bulkCount  = document.getElementById('ugBulkCount');
            const deleteForm = document.getElementById('ugBulkDeleteForm');
            const roleForm   = document.getElementById('ugBulkRoleForm');

            function getChecked() { return document.querySelectorAll('.ug-row-check:checked'); }

            function syncHiddenIds() {
                // keep both bulk forms' ids[] in sync
                [deleteForm, roleForm].forEach(form => {
                    form.querySelectorAll('input[name="ids[]"]').forEach(i => i.remove());
                    getChecked().forEach(cb => {
                        const h = document.createElement('input');
                        h.type = 'hidden'; h.name = 'ids[]'; h.value = cb.value;
                        form.appendChild(h);
                    });
                });
            }

            function updateBulkBar() {
                const n   = getChecked().length;
                const all = document.querySelectorAll('.ug-row-check');
                bulkBar.style.display = n > 0 ? 'flex' : 'none';
                bulkCount.textContent = n;
                if (selectAll) {
                    selectAll.indeterminate = n > 0 && n < all.length;
                    selectAll.checked = n > 0 && n === all.length;
                }
                // highlight rows
                document.querySelectorAll('#usersGrid tbody tr').forEach(tr => {
                    const cb = tr.querySelector('.ug-row-check');
                    tr.classList.toggle('ug-selected', !!(cb && cb.checked));
                });
                syncHiddenIds();
            }

            window.ugClearSelection = function () {
                document.querySelectorAll('.ug-row-check').forEach(cb => cb.checked = false);
                if (selectAll) selectAll.checked = false;
                updateBulkBar();
            };

            if (selectAll) {
                selectAll.addEventListener('change', function () {
                    document.querySelectorAll('.ug-row-check').forEach(cb => cb.checked = this.checked);
                    updateBulkBar();
                });
            }
            document.querySelectorAll('.ug-row-check').forEach(cb => cb.addEventListener('change', updateBulkBar));

            // ── Client-side filter ────────────────────────────────────────
            document.getElementById('ugFilter').addEventListener('input', function () {
                const q = this.value.toLowerCase();
                let visible = 0;
                document.querySelectorAll('#usersGrid tbody tr[data-id]').forEach(tr => {
                    const text = tr.querySelectorAll('.ug-cell-input, .ug-cell-select');
                    let match = !q;
                    if (q) {
                        tr.querySelectorAll('.ug-cell-input').forEach(inp => {
                            if (inp.value.toLowerCase().includes(q)) match = true;
                        });
                        tr.querySelectorAll('.ug-cell-select').forEach(sel => {
                            if (sel.value.toLowerCase().includes(q)) match = true;
                        });
                    }
                    tr.style.display = match ? '' : 'none';
                    if (match) visible++;
                });
                document.getElementById('ugCount').textContent = visible + ' user' + (visible !== 1 ? 's' : '');
            });
        })();
        </script>

    </div>

    <!-- ── Events tab ── -->
    <div class="tab-panel <?= $tab === 'events' ? 'active' : '' ?>" id="eventsTabPanel">
        <style>
            /* Break out of the 960px dash-wrap for the events grid */
            #eventsTabPanel { margin: 0 -1.5rem; }
            .ev-grid-wrap {
                width: 100%;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
                border: 1px solid var(--bd-e2e8f0, #e2e8f0);
                border-radius: 10px;
                background: var(--bg-ffffff, #ffffff);
            }
            .ev-toolbar {
                display: flex;
                align-items: center;
                gap: .75rem;
                flex-wrap: wrap;
                padding: .9rem 1rem;
                border-bottom: 1px solid var(--bd-e2e8f0, #e2e8f0);
                background: var(--bg-f8fafc, #f8fafc);
                border-radius: 10px 10px 0 0;
            }
            #eventsGrid {
                border-collapse: collapse;
                width: 100%;
                font-size: .85rem;
            }
            #eventsGrid th {
                background: var(--bg-f1f5f9, #f1f5f9);
                color: var(--fg-475569, #475569);
                font-weight: 600;
                font-size: .78rem;
                text-transform: uppercase;
                letter-spacing: .04em;
                padding: .6rem .75rem;
                border-bottom: 2px solid var(--bd-e2e8f0, #e2e8f0);
                border-right: 1px solid var(--bd-e2e8f0, #e2e8f0);
                white-space: nowrap;
                position: sticky;
                top: 0;
                z-index: 2;
            }
            #eventsGrid th a { color: inherit; text-decoration: none; }
            #eventsGrid th a:hover { color: var(--fg-2563eb, #2563eb); }
            #eventsGrid td {
                padding: 0;
                border-bottom: 1px solid var(--bd-e2e8f0, #e2e8f0);
                border-right: 1px solid var(--bd-e2e8f0, #e2e8f0);
                vertical-align: middle;
            }
            #eventsGrid tr:last-child td { border-bottom: none; }
            #eventsGrid td:last-child, #eventsGrid th:last-child { border-right: none; }
            #eventsGrid tr:hover td { background: var(--bg-f8fafc, #f8fafc); }

            /* Cell contents */
            .ev-cell {
                display: block;
                width: 100%;
                padding: .45rem .75rem;
                box-sizing: border-box;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }
            /* Editable cells — text inputs */
            .ev-cell-input {
                width: 100%;
                padding: .42rem .6rem;
                border: none;
                background: transparent;
                font-size: .85rem;
                font-family: inherit;
                color: var(--fg-1e293b, #1e293b);
                box-sizing: border-box;
                outline: none;
                cursor: text;
            }
            .ev-cell-input:focus {
                background: var(--bg-eff6ff, #eff6ff);
                outline: 2px solid #2563eb;
                outline-offset: -2px;
                border-radius: 2px;
            }
            /* Editable cells — select boxes */
            .ev-cell-select {
                width: 100%;
                padding: .42rem .4rem;
                border: none;
                background: transparent;
                font-size: .85rem;
                font-family: inherit;
                color: var(--fg-1e293b, #1e293b);
                cursor: pointer;
                box-sizing: border-box;
                outline: none;
                appearance: auto;
            }
            .ev-cell-select:focus {
                background: var(--bg-eff6ff, #eff6ff);
                outline: 2px solid #2563eb;
                outline-offset: -2px;
                border-radius: 2px;
            }
            .ev-id-cell { color: var(--fg-64748b, #64748b); font-size: .78rem; text-align: center; width: 44px; }
            .ev-invites-cell { text-align: center; width: 60px; color: var(--fg-475569, #475569); }
            .ev-creator-cell { color: var(--fg-475569, #475569); }
            .ev-del-cell { text-align: center; width: 44px; }
            .ev-open-cell { text-align: center; width: 44px; }
            .ev-open-btn {
                background: none; border: none; cursor: pointer;
                color: var(--fg-2563eb, #2563eb); font-size: 1rem; padding: .3rem .5rem;
                border-radius: 5px; line-height: 1; text-decoration: none;
                display: inline-block;
            }
            .ev-open-btn:hover { background: var(--bg-eff6ff, #eff6ff); }
            .ev-del-btn {
                background: none; border: none; cursor: pointer;
                color: var(--fg-ef4444, #ef4444); font-size: 1rem; padding: .3rem .5rem;
                border-radius: 5px; line-height: 1;
            }
            .ev-del-btn:hover { background: var(--bg-fee2e2, #fee2e2); }
            .ev-save-indicator {
                display: none;
                position: fixed;
                bottom: 1.5rem;
                right: 1.5rem;
                background: #16a34a;
                color: #fff;
                padding: .5rem 1rem;
                border-radius: 8px;
                font-size: .85rem;
                font-weight: 600;
                box-shadow: 0 4px 12px rgba(0,0,0,.15);
                z-index: 999;
                animation: fadeInUp .2s ease;
            }
            @keyframes fadeInUp {
                from { opacity: 0; transform: translateY(6px); }
                to   { opacity: 1; transform: none; }
            }
        </style>

        <?php
        function ev_sort_link(string $col, string $label, string $cur_sort, string $cur_dir, string $filter): string {
            $dir = ($cur_sort === $col && $cur_dir === 'ASC') ? 'desc' : 'asc';
            $arrow = $cur_sort === $col ? ($cur_dir === 'ASC' ? ' &#9650;' : ' &#9660;') : '';
            $f = htmlspecialchars($filter);
            return "<a href=\"/admin_settings.php?tab=events&es=$col&ed=$dir&ef=$f\">$label$arrow</a>";
        }
        ?>

        <div class="ev-grid-wrap">
            <div class="ev-toolbar">
                <form method="get" action="/admin_settings.php"
                      style="display:contents">
                    <input type="hidden" name="tab" value="events">
                    <input type="hidden" name="es" value="<?= htmlspecialchars($events_sort) ?>">
                    <input type="hidden" name="ed" value="<?= htmlspecialchars($events_dir === 'DESC' ? 'desc' : 'asc') ?>">
                    <input type="search" name="ef" value="<?= htmlspecialchars($events_filter) ?>"
                           placeholder="Filter by title or creator…"
                           style="padding:.45rem .8rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;font-size:.85rem;width:240px">
                    <button type="submit" class="btn btn-outline" style="padding:.45rem .9rem;font-size:.85rem">Filter</button>
                    <?php if ($events_filter !== ''): ?>
                        <a href="/admin_settings.php?tab=events" class="btn btn-outline" style="padding:.45rem .9rem;font-size:.85rem">Clear</a>
                    <?php endif; ?>
                </form>
                <span style="color:var(--fg-64748b, #64748b);font-size:.82rem;margin-left:auto">
                    <?= count($admin_events) ?> event<?= count($admin_events) !== 1 ? 's' : '' ?>
                </span>
                <span style="color:var(--fg-64748b, #64748b);font-size:.75rem">Click any cell to edit &bull; Changes save automatically</span>
            </div>

            <table id="eventsGrid">
                <thead>
                    <tr>
                        <th class="ev-id-cell"><?= ev_sort_link('id', '#', $events_sort, $events_dir, $events_filter) ?></th>
                        <th style="min-width:220px"><?= ev_sort_link('title', 'Title', $events_sort, $events_dir, $events_filter) ?></th>
                        <th style="min-width:110px"><?= ev_sort_link('start_date', 'Start Date', $events_sort, $events_dir, $events_filter) ?></th>
                        <th style="min-width:110px">End Date</th>
                        <th style="min-width:90px">Start Time</th>
                        <th style="min-width:90px">End Time</th>
                        <th style="min-width:110px"><?= ev_sort_link('creator', 'Created By', $events_sort, $events_dir, $events_filter) ?></th>
                        <th class="ev-invites-cell"><?= ev_sort_link('invites', 'Invites', $events_sort, $events_dir, $events_filter) ?></th>
                        <th class="ev-open-cell"></th>
                        <th class="ev-del-cell"></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($admin_events as $ev): $eid = (int)$ev['id']; ?>
                    <tr data-id="<?= $eid ?>">
                        <td class="ev-id-cell"><span class="ev-cell"><?= $eid ?></span></td>

                        <td><input class="ev-cell-input" type="text"
                                data-field="title" data-id="<?= $eid ?>"
                                value="<?= htmlspecialchars($ev['title']) ?>"></td>

                        <td><input class="ev-cell-input" type="date"
                                data-field="start_date" data-id="<?= $eid ?>"
                                value="<?= htmlspecialchars($ev['start_date']) ?>"></td>

                        <td><input class="ev-cell-input" type="date"
                                data-field="end_date" data-id="<?= $eid ?>"
                                value="<?= htmlspecialchars($ev['end_date'] ?? '') ?>"></td>

                        <td><input class="ev-cell-input" type="time"
                                data-field="start_time" data-id="<?= $eid ?>"
                                value="<?= htmlspecialchars($ev['start_time'] ?? '') ?>"></td>

                        <td><input class="ev-cell-input" type="time"
                                data-field="end_time" data-id="<?= $eid ?>"
                                value="<?= htmlspecialchars($ev['end_time'] ?? '') ?>"></td>

                        <td class="ev-creator-cell"><span class="ev-cell"><?= htmlspecialchars($ev['creator']) ?></span></td>

                        <td class="ev-invites-cell"><span class="ev-cell"><?= (int)$ev['invites'] ?></span></td>

                        <td class="ev-open-cell">
                            <?php
                            $ev_month = substr($ev['start_date'], 0, 7);
                            $ev_edit_url = '/calendar.php?m=' . urlencode($ev_month) . '&open=' . $eid . '&date=' . urlencode($ev['start_date']);
                            ?>
                            <a href="<?= htmlspecialchars($ev_edit_url) ?>" class="ev-open-btn" title="View/edit event" target="_blank">&#9654;</a>
                        </td>

                        <td class="ev-del-cell">
                            <form method="post" action="/admin_settings.php"
                                  data-confirm="<?= htmlspecialchars('Delete event "' . $ev['title'] . '"? This cannot be undone.', ENT_QUOTES | ENT_SUBSTITUTE) ?>" data-confirm-ok="Delete" data-confirm-danger="1">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                                <input type="hidden" name="action" value="delete_event">
                                <input type="hidden" name="tab" value="events">
                                <input type="hidden" name="id" value="<?= $eid ?>">
                                <button aria-label="Delete event" type="submit" class="ev-del-btn" title="Delete event">&#128465;</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($admin_events)): ?>
                    <tr><td colspan="10" style="text-align:center;color:var(--fg-64748b, #64748b);padding:2rem">No events found.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="ev-save-indicator" id="evSaveIndicator">Saved</div>

        <script nonce="<?= csp_nonce() ?>">
        (function () {
            const csrf   = <?= js_json($token) ?>;
            const ind    = document.getElementById('evSaveIndicator');
            let saveTimer;

            function showSaved() {
                ind.style.display = 'block';
                clearTimeout(saveTimer);
                saveTimer = setTimeout(() => { ind.style.display = 'none'; }, 1800);
            }

            function saveField(id, field, value) {
                const fd = new FormData();
                fd.append('csrf_token', csrf);
                fd.append('action', 'update_event');
                fd.append('tab', 'events');
                fd.append('id', id);
                fd.append('field', field);
                fd.append('value', value);
                fetch('/admin_settings.php', { method: 'POST', body: fd })
                    .then(r => { if (r.ok) showSaved(); });
            }

            // Text / date / time inputs — save on blur if changed
            document.querySelectorAll('#eventsGrid .ev-cell-input').forEach(inp => {
                const orig = inp.value;
                inp.dataset.orig = orig;
                inp.addEventListener('change', function () {
                    saveField(this.dataset.id, this.dataset.field, this.value);
                });
            });

            // Select boxes — save immediately on change
            document.querySelectorAll('#eventsGrid .ev-cell-select').forEach(sel => {
                sel.addEventListener('change', function () {
                    saveField(this.dataset.id, this.dataset.field, this.value);
                });
            });
        })();
        </script>

    </div>

    <!-- ── Leagues tab ── -->
    <?php
    $all_leagues = [];
    if ($tab === 'leagues') {
        $all_leagues = $db->query(
            "SELECT l.*,
                    u.username AS owner_username,
                    (SELECT COUNT(*) FROM league_members WHERE league_id = l.id) AS member_count,
                    (SELECT COUNT(*) FROM events         WHERE league_id = l.id) AS event_count,
                    (SELECT COUNT(*) FROM league_join_requests WHERE league_id = l.id AND status = 'pending') AS pending_count
             FROM leagues l
             LEFT JOIN users u ON u.id = l.owner_id
             ORDER BY LOWER(l.name)"
        )->fetchAll();
    }
    ?>
    <div class="tab-panel <?= $tab === 'leagues' ? 'active' : '' ?>">
        <div class="card" style="max-width:100%">
            <h2>Leagues (<?= count($all_leagues) ?>)</h2>
            <p style="color:var(--fg-64748b, #64748b);font-size:.875rem;margin:0 0 1rem">All leagues, including hidden ones. As an admin, clicking a league opens its normal management page, where you have full owner-level privileges regardless of your actual role.</p>
            <?php if (empty($all_leagues)): ?>
                <p style="color:var(--fg-64748b, #64748b);text-align:center;padding:1.5rem 0">No leagues have been created yet.</p>
            <?php else: ?>
            <div style="margin-bottom:.75rem">
                <input type="search" id="adminLgSearch" placeholder="Search by name, description, or owner&hellip;" autocomplete="off"
                       data-act-input="filterAdminLeagues" data-input-a1="@value"
                       style="width:100%;padding:.5rem .75rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font:inherit">
            </div>
            <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse;font-size:.875rem" id="adminLeagueTbl">
                <thead>
                    <tr style="background:var(--bg-f8fafc, #f8fafc);border-bottom:1.5px solid var(--bd-e2e8f0, #e2e8f0)">
                        <th style="text-align:left;padding:.6rem .5rem">Name</th>
                        <th style="text-align:left;padding:.6rem .5rem">Owner</th>
                        <th style="text-align:center;padding:.6rem .5rem">Members</th>
                        <th style="text-align:center;padding:.6rem .5rem">Events</th>
                        <th style="text-align:center;padding:.6rem .5rem">Pending</th>
                        <th style="text-align:center;padding:.6rem .5rem">Join mode</th>
                        <th style="text-align:center;padding:.6rem .5rem">Hidden</th>
                        <th style="text-align:right;padding:.6rem .5rem">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($all_leagues as $l): ?>
                    <tr class="admin-lg-row" style="border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)"
                        data-name="<?= htmlspecialchars(strtolower($l['name'])) ?>"
                        data-desc="<?= htmlspecialchars(strtolower($l['description'] ?? '')) ?>"
                        data-owner="<?= htmlspecialchars(strtolower($l['owner_username'] ?? '')) ?>">
                        <td style="padding:.55rem .5rem">
                            <strong><?= htmlspecialchars($l['name']) ?></strong>
                            <?php if (!empty($l['description'])): ?>
                                <div style="color:var(--fg-64748b, #64748b);font-size:.78rem;margin-top:.15rem"><?= htmlspecialchars(mb_strimwidth($l['description'], 0, 80, '…')) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="padding:.55rem .5rem"><?= htmlspecialchars($l['owner_username'] ?? '—') ?></td>
                        <td style="padding:.55rem .5rem;text-align:center"><?= (int)$l['member_count'] ?></td>
                        <td style="padding:.55rem .5rem;text-align:center"><?= (int)$l['event_count'] ?></td>
                        <td style="padding:.55rem .5rem;text-align:center"><?= (int)$l['pending_count'] ?></td>
                        <td style="padding:.55rem .5rem;text-align:center"><?= htmlspecialchars($l['approval_mode']) ?></td>
                        <td style="padding:.55rem .5rem;text-align:center"><?= (int)$l['is_hidden'] === 1 ? 'Yes' : 'No' ?></td>
                        <td style="padding:.55rem .5rem;text-align:right;white-space:nowrap">
                            <a class="btn btn-outline" style="font-size:.78rem;padding:.3rem .65rem" href="/league.php?id=<?= (int)$l['id'] ?>">View</a>
                            <a class="btn btn-outline" style="font-size:.78rem;padding:.3rem .65rem" href="/league_edit.php?id=<?= (int)$l['id'] ?>">Edit</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div id="adminLgNoResults" style="display:none;text-align:center;color:var(--fg-64748b, #64748b);padding:1rem">No leagues match your search.</div>
            </div>
            <?php endif; ?>
        </div>

        <script nonce="<?= csp_nonce() ?>">
        function filterAdminLeagues(q) {
            q = (q || '').trim().toLowerCase();
            var rows = document.querySelectorAll('.admin-lg-row');
            var shown = 0;
            rows.forEach(function(r) {
                var m = q === '' || r.dataset.name.indexOf(q) !== -1 || r.dataset.desc.indexOf(q) !== -1 || r.dataset.owner.indexOf(q) !== -1;
                r.style.display = m ? '' : 'none';
                if (m) shown++;
            });
            var nr = document.getElementById('adminLgNoResults');
            if (nr) nr.style.display = (shown === 0 && rows.length > 0) ? 'block' : 'none';
        }
        </script>
    </div>

    <!-- ── Email tab ── -->
    <div class="tab-panel <?= $tab === 'email' ? 'active' : '' ?>">
        <div class="subtabs">
            <a href="/admin_settings.php?tab=email" class="subtab-btn active">Email</a>
            <a href="/admin_settings.php?tab=sms" class="subtab-btn">SMS</a>
            <a href="/admin_settings.php?tab=whatsapp" class="subtab-btn">WhatsApp</a>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:1.5rem;align-items:start">

            <!-- SMTP settings -->
            <div class="card" style="max-width:100%">
                <h2>SMTP Settings</h2>
                <?php require_once __DIR__ . '/mail.php'; $smtp_in_config = smtp_from_config(); ?>
                <?php if ($smtp_in_config): ?>
                <div class="alert alert-success" style="margin-bottom:1.25rem;font-size:.875rem">
                    SMTP is configured in <code>/var/config/config.php</code>. Edit that file to change settings.
                </div>
                <table style="width:100%;font-size:.875rem;border-collapse:collapse">
                    <?php
                    $cfg_rows = [
                        'Host'       => defined('SMTP_HOST')       ? SMTP_HOST       : '',
                        'Port'       => defined('SMTP_PORT')        ? SMTP_PORT        : '',
                        'Encryption' => defined('SMTP_ENCRYPTION')  ? SMTP_ENCRYPTION  : '',
                        'Username'   => defined('SMTP_USER')        ? SMTP_USER        : '',
                        'Password'   => defined('SMTP_PASS')        ? str_repeat('&bull;', 10) : '',
                        'From'       => defined('SMTP_FROM')        ? SMTP_FROM        : '',
                        'From Name'  => defined('SMTP_FROM_NAME')   ? SMTP_FROM_NAME   : '',
                    ];
                    foreach ($cfg_rows as $label => $val): ?>
                    <tr style="border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)">
                        <td style="padding:.45rem .5rem .45rem 0;color:var(--fg-64748b, #64748b);white-space:nowrap;width:30%"><?= $label ?></td>
                        <td style="padding:.45rem 0;font-family:monospace;word-break:break-all"><?= $label === 'Password' ? $val : htmlspecialchars((string)$val) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
                <?php else: ?>
                <p class="subtitle">Configure outgoing email settings.</p>
                <form method="post" action="/admin_settings.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="email_settings">
                    <input type="hidden" name="tab" value="email">
                    <div class="form-group">
                        <label>SMTP Host</label>
                        <input type="text" name="smtp_host" value="<?= htmlspecialchars(get_setting('smtp_host','')) ?>" placeholder="smtp.example.com">
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem">
                        <div class="form-group">
                            <label>Port</label>
                            <input type="number" name="smtp_port" value="<?= htmlspecialchars(get_setting('smtp_port','587')) ?>">
                        </div>
                        <div class="form-group">
                            <label>Encryption</label>
                            <select name="smtp_encryption" class="form-select">
                                <?php foreach (['tls'=>'TLS (STARTTLS)','ssl'=>'SSL','none'=>'None'] as $v=>$l): ?>
                                    <option value="<?= $v ?>"<?= get_setting('smtp_encryption','tls')===$v?' selected':'' ?>><?= $l ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Username</label>
                        <input type="text" name="smtp_user" autocomplete="off" value="<?= htmlspecialchars(get_setting('smtp_user','')) ?>">
                    </div>
                    <div class="form-group">
                        <label>Password <span style="color:var(--fg-64748b, #64748b);font-weight:400">(leave blank to keep current)</span></label>
                        <input type="password" name="smtp_pass" autocomplete="new-password">
                    </div>
                    <div class="form-group">
                        <label>From Address</label>
                        <input type="email" name="smtp_from" value="<?= htmlspecialchars(get_setting('smtp_from','')) ?>" placeholder="no-reply@example.com">
                    </div>
                    <div class="form-group">
                        <label>From Name</label>
                        <input type="text" name="smtp_from_name" value="<?= htmlspecialchars(get_setting('smtp_from_name', get_setting('site_name',''))) ?>">
                    </div>
                    <button type="submit" class="btn btn-primary" style="width:100%">Save Settings</button>
                </form>
                <?php endif; ?>

                <hr style="margin:1.5rem 0;border:none;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">

                <h3 style="margin-bottom:.75rem">Effective Settings (from DB)</h3>
                <table style="width:100%;font-size:.8rem;border-collapse:collapse;margin-bottom:1rem">
                <?php
                $diag = [
                    'Host'       => get_setting('smtp_host',''),
                    'Port'       => get_setting('smtp_port',''),
                    'Encryption' => get_setting('smtp_encryption',''),
                    'Username'   => get_setting('smtp_user',''),
                    'Password'   => get_setting('smtp_pass','') !== '' ? str_repeat('•',10) : '<em style="color:var(--fg-ef4444, #ef4444)">not set</em>',
                    'From'       => get_setting('smtp_from',''),
                    'From Name'  => get_setting('smtp_from_name',''),
                ];
                foreach ($diag as $label => $val): ?>
                <tr style="border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)">
                    <td style="padding:.3rem .5rem;color:var(--fg-64748b, #64748b);white-space:nowrap"><?= $label ?></td>
                    <td style="padding:.3rem .5rem;font-family:monospace"><?= $val !== '' ? htmlspecialchars($val) : '<em style="color:var(--fg-ef4444, #ef4444)">not set</em>' ?></td>
                </tr>
                <?php endforeach; ?>
                </table>

                <hr style="margin:1.5rem 0;border:none;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">

                <h3 style="margin-bottom:.75rem">Send Test Email</h3>
                <form method="post" action="/admin_settings.php" style="display:flex;gap:.5rem">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="email_test">
                    <input type="hidden" name="tab" value="email">
                    <input type="email" name="test_to" required placeholder="recipient@example.com"
                           value="<?= htmlspecialchars($current['email'] ?? '') ?>" style="flex:1">
                    <button type="submit" class="btn btn-outline">Send Test</button>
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
                        <textarea name="compose_body" rows="8" required style="resize:vertical"></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary" style="width:100%">Send Email</button>
                </form>
            </div>

        </div>

    </div>

    <!-- ── SMS tab ── -->
    <div class="tab-panel <?= $tab === 'sms' ? 'active' : '' ?>">
        <div class="subtabs">
            <a href="/admin_settings.php?tab=email" class="subtab-btn">Email</a>
            <a href="/admin_settings.php?tab=sms" class="subtab-btn active">SMS</a>
            <a href="/admin_settings.php?tab=whatsapp" class="subtab-btn">WhatsApp</a>
        </div>
        <div class="sms-grid">

            <!-- SMS Provider Credentials -->
            <div class="card" style="max-width:100%">
                <h2>SMS Provider</h2>
                <p class="subtitle">Choose your SMS provider and enter credentials.</p>
                <form method="post" action="/admin_settings.php" id="smsCredForm">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="sms_credentials">
                    <input type="hidden" name="tab" value="sms">

                    <div class="form-group">
                        <label for="sms_provider">Provider</label>
                        <select id="sms_provider" name="sms_provider"
                                style="width:100%;padding:.5rem .75rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;font-size:.95rem;background:var(--bg-ffffff, #ffffff)"
                                data-act-change="toggleSmsFields">
                            <?php foreach ($sms_providers as $key => $prov): ?>
                            <option value="<?= $key ?>"<?= $sms_provider === $key ? ' selected' : '' ?>><?= htmlspecialchars($prov['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php $wh_auth = sms_webhook_auth_status(); ?>
                    <div style="margin:.75rem 0;padding:.6rem .75rem;border-radius:8px;font-size:.85rem;line-height:1.45;
                                <?= $wh_auth['ok']
                                    ? 'background:var(--bg-f0fdf4, #f0fdf4);border:1px solid var(--bd-bbf7d0, #bbf7d0);color:var(--fg-166534, #166534)'
                                    : 'background:var(--bg-fef2f2, #fef2f2);border:1px solid var(--bd-fecaca, #fecaca);color:var(--fg-991b1b, #991b1b)' ?>">
                        <b><?= $wh_auth['ok'] ? '&#10003; Inbound texts authenticated' : '&#9888; Inbound texts are being rejected' ?></b><br>
                        <?= $wh_auth['msg'] /* fixed operator copy from sms_webhook_auth_status(), no user input */ ?>
                    </div>

                    <?php
                    // Current values for each field
                    $sms_field_values = [
                        'sms_sid'            => $sms_sid,
                        'sms_token'          => $sms_token,
                        'sms_from'           => $sms_from,
                        'sms_webhook_secret' => get_setting('sms_webhook_secret'),
                        'sms_webhook_token'  => get_setting('sms_webhook_token'),
                    ];
                    foreach ($sms_providers as $pkey => $prov):
                        foreach ($prov['fields'] as $fkey => $fdef):
                    ?>
                    <div class="form-group sms-field sms-field-<?= $pkey ?>" style="<?= $sms_provider !== $pkey ? 'display:none' : '' ?>">
                        <label for="<?= $fkey ?>_<?= $pkey ?>"><?= htmlspecialchars($fdef['label']) ?></label>
                        <input type="<?= $fdef['type'] ?>" id="<?= $fkey ?>_<?= $pkey ?>"
                               name="<?= $fkey ?>"
                               value="<?= $sms_provider === $pkey ? htmlspecialchars($sms_field_values[$fkey] ?? '') : '' ?>"
                               placeholder="<?= htmlspecialchars($fdef['placeholder']) ?>"
                               autocomplete="<?= $fdef['type'] === 'password' ? 'new-password' : 'off' ?>"
                               <?= $sms_provider !== $pkey ? 'disabled' : '' ?>>
                        <?php if ($fdef['type'] === 'password'): ?>
                        <p class="cred-note">Leave blank to keep current value.</p>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; endforeach; ?>

                    <div style="display:flex;align-items:center;gap:.75rem;margin-top:.25rem">
                        <button type="submit" class="btn btn-primary">Save Credentials</button>
                        <?php if ($sms_configured): ?>
                            <span style="color:var(--fg-16a34a, #16a34a);font-size:.8rem;font-weight:600">&#10003; Configured</span>
                        <?php else: ?>
                            <span style="color:var(--fg-dc2626, #dc2626);font-size:.8rem;font-weight:600">&#9679; Not configured</span>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <!-- Send Test SMS -->
            <div class="card" style="max-width:100%">
                <h2>Send Test Message</h2>
                <p class="subtitle">Send a one-off SMS to verify delivery.</p>
                <form method="post" action="/admin_settings.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="sms_test">
                    <input type="hidden" name="tab" value="sms">

                    <div class="form-group">
                        <label for="sms_to">To (phone number)</label>
                        <input type="tel" id="sms_to" name="to"
                               placeholder="+12015550199" required>
                    </div>
                    <div class="form-group">
                        <label for="sms_body">Message</label>
                        <textarea id="sms_body" name="body" rows="4"
                                  style="width:100%;resize:vertical"
                                  placeholder="Hello from <?= htmlspecialchars($site_name) ?>!"
                                  required>Hello from <?= htmlspecialchars($site_name) ?>! This is a test message.</textarea>
                    </div>
                    <button type="submit" class="btn btn-primary"
                            <?= !$sms_configured ? 'disabled title="Configure credentials first"' : '' ?>>
                        Send SMS
                    </button>
                </form>
            </div>

            <!-- URL Shortener -->
            <div class="card" style="max-width:100%">
                <h2>URL Shortener</h2>
                <p class="subtitle">Powered by <a href="https://short.io" target="_blank" rel="noopener">Short.io</a> &mdash; use your own custom short domain with analytics.</p>
                <form method="post" action="/admin_settings.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="url_shortener">
                    <input type="hidden" name="tab" value="sms">

                    <label style="display:flex;align-items:center;gap:.6rem;cursor:pointer;font-weight:500;margin-bottom:.75rem">
                        <input type="checkbox" name="url_shortener_enabled" value="1"
                               <?= $url_shortener_enabled ? 'checked' : '' ?>
                               style="width:1.1rem;height:1.1rem;accent-color:#2563eb">
                        Automatically shorten URLs in outgoing notifications
                    </label>
                    <p style="font-size:.8rem;color:var(--fg-64748b, #64748b);margin:0 0 .75rem">
                        When enabled, links in SMS messages and notification emails are shortened via Short.io. Also used for league invite links.
                    </p>

                    <div class="form-group" style="margin-bottom:.75rem">
                        <label for="shortio_api_key">Short.io API Key</label>
                        <input type="password" name="shortio_api_key" id="shortio_api_key"
                               value="<?= htmlspecialchars(get_setting('shortio_api_key', '')) ?>"
                               placeholder="pk_xxxxxxxxxxxxxxxx" autocomplete="off">
                        <p class="hint">Found at <a href="https://app.short.io/settings/integrations/api-key" target="_blank" rel="noopener">Short.io &rarr; Integrations &rarr; API Key</a>. Stored encrypted.</p>
                    </div>
                    <div class="form-group" style="margin-bottom:.75rem">
                        <label for="shortio_domain">Short.io Domain</label>
                        <input type="text" name="shortio_domain" id="shortio_domain"
                               value="<?= htmlspecialchars(get_setting('shortio_domain', '')) ?>"
                               placeholder="yourdomain.short.gy">
                        <p class="hint">Your custom short domain configured in Short.io (e.g. <code>link.yourdomain.com</code> or <code>yourdomain.short.gy</code>).</p>
                    </div>

                    <button type="submit" class="btn btn-primary">Save</button>
                </form>
            </div>

        </div>

        <!-- Quick reference (dynamic per provider) -->
        <?php $activeProv = $sms_providers[$sms_provider] ?? $sms_providers['twilio']; ?>
        <?php foreach ($sms_providers as $pkey => $prov): ?>
        <div class="table-card sms-help sms-help-<?= $pkey ?>" style="margin-top:1.5rem;max-width:620px;<?= $sms_provider !== $pkey ? 'display:none' : '' ?>">
            <h3><?= htmlspecialchars($prov['label']) ?> Quick Reference</h3>
            <table>
                <tbody>
                    <?php foreach ($prov['help'] as $row): ?>
                    <tr>
                        <td style="color:var(--fg-64748b, #64748b);width:160px"><?= htmlspecialchars($row[0]) ?></td>
                        <td><?php
                            if (str_starts_with($row[1], 'http')) {
                                echo '<a href="' . htmlspecialchars($row[1]) . '" target="_blank" rel="noopener">' . htmlspecialchars($row[1]) . '</a>';
                            } else {
                                echo htmlspecialchars($row[1]);
                            }
                        ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endforeach; ?>

        <!-- Inbound Webhook URL -->
        <?php $webhook_url = get_site_url() . '/sms_webhook.php'; ?>
        <div class="table-card" style="margin-top:1.5rem;max-width:620px">
            <h3>Inbound Webhook URL</h3>
            <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin:.25rem 0 .75rem">
                Paste this URL into your provider's inbound message webhook / messaging profile so incoming SMS replies are received by this app.
            </p>
            <div style="display:flex;gap:.5rem;align-items:center">
                <input type="text" id="webhook-url-field" readonly value="<?= htmlspecialchars($webhook_url) ?>"
                       style="flex:1;font-family:monospace;font-size:.85rem;background:var(--bg-f1f5f9, #f1f5f9);border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;padding:.5rem .75rem;color:var(--fg-1e293b, #1e293b);cursor:text">
                <button type="button" data-act="copyWebhookUrl" data-a1="@self" style="white-space:nowrap" class="btn btn-outline btn-sm">Copy</button>
            </div>
            <p style="font-size:.78rem;color:var(--fg-64748b, #64748b);margin-top:.6rem">
                <strong>Telnyx:</strong> Messaging &rsaquo; Messaging Profiles &rsaquo; your profile &rsaquo; Inbound Settings &rsaquo; Webhook URL<br>
                <strong>Twilio:</strong> Phone Numbers &rsaquo; your number &rsaquo; Messaging &rsaquo; Webhook (HTTP POST)<br>
                <strong>Plivo:</strong> Phone Numbers &rsaquo; your number &rsaquo; Message URL<br>
                <strong>Vonage:</strong> Numbers &rsaquo; your number &rsaquo; Edit &rsaquo; Inbound Webhook URL
            </p>
        </div>


        <script nonce="<?= csp_nonce() ?>">
        function toggleSmsFields() {
            var p = document.getElementById('sms_provider').value;
            document.querySelectorAll('.sms-field').forEach(function(el) {
                el.style.display = el.classList.contains('sms-field-' + p) ? '' : 'none';
                el.querySelectorAll('input').forEach(function(inp) {
                    inp.disabled = !el.classList.contains('sms-field-' + p);
                });
            });
            document.querySelectorAll('.sms-help').forEach(function(el) {
                el.style.display = el.classList.contains('sms-help-' + p) ? '' : 'none';
            });
        }
        </script>
    </div>

    <!-- ── WhatsApp tab ── -->
    <div class="tab-panel <?= $tab === 'whatsapp' ? 'active' : '' ?>">
        <div class="subtabs">
            <a href="/admin_settings.php?tab=email" class="subtab-btn">Email</a>
            <a href="/admin_settings.php?tab=sms" class="subtab-btn">SMS</a>
            <a href="/admin_settings.php?tab=whatsapp" class="subtab-btn active">WhatsApp</a>
        </div>

        <div class="sms-grid">
            <!-- WAHA Connection -->
            <div class="card" style="max-width:100%">
                <h2>WhatsApp Connection</h2>
                <p class="subtitle">Connect via <a href="https://github.com/devlikeapro/waha" target="_blank" rel="noopener">WAHA</a> (self-hosted WhatsApp Web API). Scan a QR code to link a WhatsApp account.</p>

                <form method="post" action="/admin_settings.php" style="margin-bottom:1.25rem">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="wa_credentials">
                    <input type="hidden" name="tab" value="whatsapp">
                    <div class="form-group">
                        <label for="waha_url">WAHA URL</label>
                        <input type="text" id="waha_url" name="waha_url"
                               value="<?= htmlspecialchars($waha_url) ?>"
                               placeholder="http://waha:3000" autocomplete="off">
                        <p class="cred-note">Internal Docker URL. Usually no need to change.</p>
                    </div>
                    <div class="form-group">
                        <label for="waha_session">Session Name</label>
                        <input type="text" id="waha_session" name="waha_session"
                               value="<?= htmlspecialchars($waha_session) ?>"
                               placeholder="default" autocomplete="off">
                    </div>
                    <button type="submit" class="btn btn-primary">Save Settings</button>
                </form>

                <!-- Session status + QR code area -->
                <div style="border-top:1px solid var(--bd-e2e8f0, #e2e8f0);padding-top:1rem">
                    <div style="display:flex;align-items:center;gap:.75rem;margin-bottom:.75rem">
                        <span style="font-weight:700;font-size:.9rem">Session Status:</span>
                        <span id="wahaStatus" style="font-weight:600;font-size:.85rem;color:var(--fg-64748b, #64748b)">Checking...</span>
                    </div>
                    <div id="wahaQrWrap" style="display:none;text-align:center;margin:1rem 0">
                        <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin-bottom:.75rem">Scan this QR code with your WhatsApp app:</p>
                        <img id="wahaQrImg" src="" alt="QR Code" style="max-width:280px;border:2px solid var(--bd-e2e8f0, #e2e8f0);border-radius:10px">
                        <div style="text-align:left;max-width:320px;margin:1rem auto 0;background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;padding:.75rem 1rem">
                            <p style="font-size:.78rem;font-weight:700;color:var(--fg-334155, #334155);margin-bottom:.4rem">How to scan:</p>
                            <ol style="font-size:.75rem;color:var(--fg-64748b, #64748b);margin:0;padding-left:1.2rem;line-height:1.6">
                                <li>Open <strong>WhatsApp</strong> on your phone</li>
                                <li>Tap <strong>Settings</strong> (gear icon, bottom right on iPhone &mdash; three dots, top right on Android)</li>
                                <li>Tap <strong>Linked Devices</strong></li>
                                <li>Tap <strong>Link a Device</strong></li>
                                <li>Point your phone camera at the QR code above</li>
                            </ol>
                            <p style="font-size:.72rem;color:var(--fg-64748b, #64748b);margin-top:.5rem;margin-bottom:0">Use a dedicated WhatsApp number for GameNight to keep your personal account separate.</p>
                        </div>
                    </div>
                    <div style="display:flex;gap:.5rem;flex-wrap:wrap">
                        <button type="button" id="wahaStartBtn" class="btn btn-primary" data-act="wahaStart" style="display:none">Start Session</button>
                        <button type="button" id="wahaStopBtn" class="btn btn-outline" data-act="wahaStop" style="display:none;color:var(--fg-dc2626, #dc2626);border-color:var(--bd-fca5a5, #fca5a5)">Disconnect</button>
                        <button type="button" class="btn btn-outline" data-act="wahaCheckStatus">Refresh Status</button>
                        <button type="button" class="btn btn-outline" data-act="wahaReset" style="color:var(--fg-dc2626, #dc2626);border-color:var(--bd-fca5a5, #fca5a5)">Reset &amp; re-link</button>
                    </div>
                </div>
            </div>

            <!-- Send Test WhatsApp -->
            <div class="card" style="max-width:100%">
                <h2>Send Test WhatsApp</h2>
                <p class="subtitle">Send a one-off WhatsApp message to verify delivery.</p>
                <form method="post" action="/admin_settings.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="wa_test">
                    <input type="hidden" name="tab" value="whatsapp">
                    <div class="form-group">
                        <label for="wa_to">To (phone number)</label>
                        <input type="tel" id="wa_to" name="to" placeholder="+12015550199" required>
                    </div>
                    <div class="form-group">
                        <label for="wa_body">Message</label>
                        <textarea id="wa_body" name="body" rows="4" style="width:100%;resize:vertical"
                                  placeholder="Hello from <?= htmlspecialchars($site_name) ?>!"
                                  required>Hello from <?= htmlspecialchars($site_name) ?>! This is a test message.</textarea>
                    </div>
                    <button type="submit" class="btn btn-primary">Send WhatsApp</button>
                </form>
            </div>
        </div>
    </div>

    <script nonce="<?= csp_nonce() ?>">
    var WAHA_URL = <?= js_json($waha_url, JSON_HEX_TAG) ?>;
    var WAHA_SESSION = <?= js_json($waha_session, JSON_HEX_TAG) ?>;
    var WAHA_CSRF = <?= js_json($token, JSON_HEX_TAG) ?>;

    function wahaCheckStatus() {
        document.getElementById('wahaStatus').textContent = 'Connecting to WAHA...';
        document.getElementById('wahaStatus').style.color = 'var(--fg-2563eb, #2563eb)';
        fetch('/admin_settings_dl.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'},
            body: 'csrf_token=' + encodeURIComponent(WAHA_CSRF) + '&action=waha_status'
        })
        .then(function(r) { return r.json(); })
        .then(function(j) {
            var el = document.getElementById('wahaStatus');
            var startBtn = document.getElementById('wahaStartBtn');
            var stopBtn  = document.getElementById('wahaStopBtn');
            var qrWrap   = document.getElementById('wahaQrWrap');
            if (!j.ok) {
                el.textContent = j.error || 'Cannot reach WAHA';
                el.style.color = 'var(--fg-dc2626, #dc2626)';
                startBtn.style.display = '';
                stopBtn.style.display = 'none';
                qrWrap.style.display = 'none';
                return;
            }
            if (j.status === 'WORKING') {
                el.textContent = 'Connected \u2714';
                el.style.color = 'var(--fg-16a34a, #16a34a)';
                startBtn.style.display = 'none';
                stopBtn.style.display = '';
                qrWrap.style.display = 'none';
                if (_wahaQrInterval) { clearInterval(_wahaQrInterval); _wahaQrInterval = null; }
            } else if (j.status === 'SCAN_QR_CODE') {
                el.textContent = 'Waiting for QR scan...';
                el.style.color = 'var(--fg-d97706, #d97706)';
                startBtn.style.display = 'none';
                stopBtn.style.display = '';
                qrWrap.style.display = '';
                wahaLoadQr();
            } else if (j.status === 'STOPPED' || j.status === 'FAILED') {
                el.textContent = j.status;
                el.style.color = 'var(--fg-dc2626, #dc2626)';
                startBtn.style.display = '';
                stopBtn.style.display = 'none';
                qrWrap.style.display = 'none';
            } else {
                el.textContent = j.status || 'Unknown';
                el.style.color = '#94a3b8';
                startBtn.style.display = '';
                stopBtn.style.display = '';
                qrWrap.style.display = 'none';
            }
        })
        .catch(function() {
            document.getElementById('wahaStatus').textContent = 'Error contacting server';
            document.getElementById('wahaStatus').style.color = 'var(--fg-dc2626, #dc2626)';
        });
    }

    // Recover a dead/stuck session: log out the old WhatsApp link and drop into
    // QR-scan state so a fresh device can be linked (what "Start" alone can't do).
    async function wahaReset() {
        if (!(await pkConfirm('Log out the current WhatsApp link and start over?<br><br>You will need to scan a new QR code (Linked Devices → Link a Device) to reconnect, and WhatsApp messages will not send until you do.'))) return;
        var el = document.getElementById('wahaStatus');
        el.textContent = 'Resetting…'; el.style.color = 'var(--fg-2563eb, #2563eb)';
        if (_wahaQrInterval) { clearInterval(_wahaQrInterval); _wahaQrInterval = null; }
        fetch('/admin_settings_dl.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'},
            body: 'csrf_token=' + encodeURIComponent(WAHA_CSRF) + '&action=waha_logout'
        })
        .then(function(r) { return r.json(); })
        .then(function(j) {
            if (!j.ok) { el.textContent = j.error || 'Reset failed'; el.style.color = 'var(--fg-dc2626, #dc2626)'; return; }
            // WAHA needs a moment to drop into SCAN_QR_CODE; then refresh (loads the QR).
            el.textContent = 'Preparing QR code…'; el.style.color = 'var(--fg-d97706, #d97706)';
            setTimeout(wahaCheckStatus, 3000);
        })
        .catch(function() { el.textContent = 'Error contacting server'; el.style.color = 'var(--fg-dc2626, #dc2626)'; });
    }

    var _wahaQrInterval = null;

    function wahaLoadQr() {
        fetch('/admin_settings_dl.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'},
            body: 'csrf_token=' + encodeURIComponent(WAHA_CSRF) + '&action=waha_qr'
        })
        .then(function(r) { return r.json(); })
        .then(function(j) {
            if (j.ok && j.qr) {
                document.getElementById('wahaQrImg').src = j.qr;
                document.getElementById('wahaQrWrap').style.display = '';
                // Auto-refresh QR every 15 seconds (QR codes expire)
                if (!_wahaQrInterval) {
                    _wahaQrInterval = setInterval(function() {
                        wahaLoadQr();
                        // Also check if session connected (stop QR refresh)
                        wahaCheckStatus();
                    }, 15000);
                }
            } else {
                document.getElementById('wahaQrWrap').style.display = 'none';
                if (_wahaQrInterval) { clearInterval(_wahaQrInterval); _wahaQrInterval = null; }
            }
        })
        .catch(function() {
            document.getElementById('wahaQrWrap').style.display = 'none';
        });
    }

    function wahaStart() {
        var btn = document.getElementById('wahaStartBtn');
        btn.disabled = true;
        btn.textContent = 'Starting... (this may take a minute)';
        document.getElementById('wahaStatus').textContent = 'Starting session...';
        document.getElementById('wahaStatus').style.color = 'var(--fg-d97706, #d97706)';
        fetch('/admin_settings_dl.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'},
            body: 'csrf_token=' + encodeURIComponent(WAHA_CSRF) + '&action=waha_start'
        })
        .then(function(r) { return r.json(); })
        .then(function(j) {
            btn.disabled = false;
            btn.textContent = 'Start Session';
            if (j.ok) {
                setTimeout(wahaCheckStatus, 2000);
            } else {
                pkAlert(j.error || 'Failed to start session');
                wahaCheckStatus();
            }
        })
        .catch(function() {
            btn.disabled = false;
            btn.textContent = 'Start Session';
            wahaCheckStatus();
        });
    }

    async function wahaStop() {
        if (!(await pkConfirm('Disconnect WhatsApp session?'))) return;
        fetch('/admin_settings_dl.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'},
            body: 'csrf_token=' + encodeURIComponent(WAHA_CSRF) + '&action=waha_stop'
        })
        .then(function(r) { return r.json(); })
        .then(function(j) {
            wahaCheckStatus();
        });
    }

    // Check status on page load and poll every 10 seconds if on WhatsApp tab
    if (<?= js_json($tab === 'whatsapp') ?>) {
        wahaCheckStatus();
        setInterval(wahaCheckStatus, 10000);
    }
    </script>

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
                <label for="m_phone">Phone</label>
                <input type="tel" id="m_phone" name="phone">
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
            <div class="form-group">
                <label for="m_notes">Notes</label>
                <textarea id="m_notes" name="notes" rows="3" style="width:100%;resize:vertical"></textarea>
            </div>
            <div style="display:flex;gap:.75rem;margin-top:1.5rem">
                <button type="submit" class="btn btn-primary" style="flex:1">Create User</button>
                <button type="button" class="btn btn-outline" data-act="closeUserModal">Cancel</button>
            </div>
        </form>
    </div>
</div>

    <!-- ── Scheduled Tasks (Cron) tab ── -->
    <div class="tab-panel <?= $tab === 'cron' ? 'active' : '' ?>">
        <?php $cronToken = get_setting('cron_token', ''); ?>
        <?php if ($cronToken === ''): ?>
        <div style="margin-bottom:1rem;padding:.6rem .75rem;background:var(--bg-fef2f2, #fef2f2);border:1px solid var(--bd-fca5a5, #fca5a5);border-radius:6px;font-size:.82rem;color:var(--fg-dc2626, #dc2626);font-weight:600">
            &#9888; No cron token set. Generate one below, or restart the container to auto-generate one.
        </div>
        <?php else: ?>
        <?php
            $lastCronRun = (int)get_setting('last_cron_run_ts', '0');
            $cronAgeSec  = $lastCronRun > 0 ? (time() - $lastCronRun) : -1;
            if ($cronAgeSec >= 0) {
                if ($cronAgeSec < 60)        $cronAgeStr = 'under a minute ago';
                elseif ($cronAgeSec < 3600)  $cronAgeStr = floor($cronAgeSec / 60) . ' min ago';
                elseif ($cronAgeSec < 86400) $cronAgeStr = floor($cronAgeSec / 3600) . ' hour(s) ago';
                else                         $cronAgeStr = floor($cronAgeSec / 86400) . ' day(s) ago';
            }
        ?>
        <?php if ($lastCronRun <= 0): ?>
        <div style="margin-bottom:1rem;padding:.6rem .75rem;background:var(--bg-fffbeb, #fffbeb);border:1px solid var(--bd-fcd34d, #fcd34d);border-radius:6px;font-size:.82rem;color:var(--fg-b45309, #b45309);font-weight:600">
            &#9888; Cron token configured, but cron has <strong>never run</strong>. Check that the container's background scheduler (or your crontab entry) is actually hitting <code>/cron.php</code>.
        </div>
        <?php elseif ($cronAgeSec > 900): ?>
        <div style="margin-bottom:1rem;padding:.6rem .75rem;background:var(--bg-fef2f2, #fef2f2);border:1px solid var(--bd-fca5a5, #fca5a5);border-radius:6px;font-size:.82rem;color:var(--fg-dc2626, #dc2626);font-weight:600">
            &#9888; Cron last ran <?= htmlspecialchars($cronAgeStr) ?> (<?= date('M j, g:i A', $lastCronRun) ?>) &mdash; expected every 5 minutes. The scheduler may be down; reminders and queued notifications are not being processed.
        </div>
        <?php else: ?>
        <div style="margin-bottom:1rem;padding:.6rem .75rem;background:var(--bg-f0fdf4, #f0fdf4);border:1px solid var(--bd-bbf7d0, #bbf7d0);border-radius:6px;font-size:.82rem;color:var(--fg-16a34a, #16a34a);font-weight:600">
            &#10003; Scheduled tasks are active. Last run: <?= date('M j, g:i A', $lastCronRun) ?> (<?= htmlspecialchars($cronAgeStr) ?>).
        </div>
        <?php endif; ?>
        <?php endif; ?>
        <div class="sms-grid">
            <!-- What is the cron job? -->
            <div class="card" style="max-width:100%">
                <h2>Scheduled Tasks</h2>
                <p class="subtitle">GameNight uses a scheduled background task (cron job) that runs every 5 minutes to handle automated work.</p>

                <div style="margin-bottom:1.5rem">
                    <h3 style="font-size:.9rem;margin-bottom:.5rem">What does it do?</h3>
                    <div style="font-size:.85rem;color:var(--fg-475569, #475569);line-height:1.7">
                        <p><strong>Event Reminders</strong> &mdash; Sends the reminders set on each event (the site default, 2 days and 12 hours before, is under General &rarr; Event Reminders). Uses each person's preferred contact method (email, SMS, or WhatsApp). Each reminder only fires once per event per person.</p>
                        <p style="margin-top:.5rem"><strong>Database Maintenance</strong> &mdash; Cleans up stale data to keep the database lean:</p>
                        <ul style="margin:.25rem 0 0 1.25rem;padding:0">
                            <li>Expired verification tokens (password resets, email/phone codes) &mdash; deleted after 24 hours</li>
                            <li>Notification dedup records &mdash; deleted after 30 days</li>
                            <li>SMS/email/WhatsApp logs &mdash; deleted after 90 days</li>
                            <li>Activity log entries &mdash; deleted after 90 days</li>
                            <li>URL shortener links &mdash; deleted after 90 days</li>
                        </ul>
                    </div>
                </div>
            </div>

            <!-- Cron Token -->
            <div class="card" style="max-width:100%">
                <h2>Cron Token</h2>
                <p class="subtitle">A secret password that protects the cron endpoint from unauthorized access.</p>

                <div style="margin-bottom:1rem;padding:.75rem;background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;font-size:.82rem;color:var(--fg-475569, #475569);line-height:1.6">
                    <strong>Why is this needed?</strong> The cron job runs by visiting a URL (<code>cron.php?token=...</code>). Without a token, anyone who guessed the URL could trigger reminder emails. The token acts like a password &mdash; only requests with the correct token are processed. Everything else is ignored.
                </div>

                <form method="post" action="/admin_settings.php" style="margin-bottom:1rem">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="action" value="cron_settings">
                    <input type="hidden" name="tab" value="cron">
                    <div class="form-group">
                        <label>Token</label>
                        <div style="display:flex;gap:.5rem">
                            <input type="text" name="cron_token" id="cronTokenInput"
                                   value="<?= htmlspecialchars(get_setting('cron_token','')) ?>"
                                   placeholder="Click Generate to create one"
                                   autocomplete="off" style="flex:1;font-family:monospace">
                            <button type="button" class="btn btn-outline" style="white-space:nowrap"
                                    data-act="generateCronToken">
                                Generate
                            </button>
                        </div>
                        <p class="hint">Click Generate to create a random token. Save it, then paste it into the cron job command below.</p>
                    </div>
                    <button type="submit" class="btn btn-primary">Save Token</button>
                </form>
            </div>
        </div>

        <!-- Setup instructions -->
        <div class="card" style="max-width:100%;margin-top:1rem">
            <h2>Setup Instructions</h2>
            <p class="subtitle">How to activate scheduled tasks on your server.</p>

            <div style="padding:.75rem;background:var(--bg-eff6ff, #eff6ff);border:1px solid var(--bd-bfdbfe, #bfdbfe);border-radius:8px;margin-bottom:1rem">
                <p style="font-size:.85rem;font-weight:700;color:var(--fg-1e40af, #1e40af);margin-bottom:.4rem">&#128051; Docker Installation</p>
                <p style="font-size:.82rem;color:var(--fg-475569, #475569);line-height:1.6;margin:0">
                    <strong>No setup needed.</strong> The GameNight container has a built-in background scheduler that automatically runs every 5 minutes. On first start, it generates a secure cron token and saves it. The scheduler runs inside the container alongside Apache &mdash; no external cron job, no manual configuration. Just <code>docker compose up</code> and everything works.
                </p>
                <p style="font-size:.78rem;color:var(--fg-64748b, #64748b);margin-top:.4rem;margin-bottom:0">
                    Technical detail: <code>docker-entrypoint.sh</code> launches a background loop that curls <code>http://localhost/cron.php?token=...</code> every 300 seconds (5 min). The loop runs as a child process of the entrypoint and dies automatically when the container stops.
                </p>
            </div>

            <div style="padding:.75rem;background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px">
                <p style="font-size:.85rem;font-weight:700;color:var(--fg-334155, #334155);margin-bottom:.4rem">&#128421; Manual Server (non-Docker)</p>
                <p style="font-size:.82rem;color:var(--fg-475569, #475569);line-height:1.6">
                    If you're running GameNight without Docker (e.g., on XAMPP, Laragon, or a bare Apache/PHP server), you need to set up a cron job manually. First, generate and save a token above. Then add this line to your server's crontab (<code>crontab -e</code> via SSH):
                </p>

                <pre style="background:#0f172a;color:#e2e8f0;border-radius:7px;padding:.75rem 1rem;font-size:.78rem;overflow-x:auto;margin:.75rem 0">*/5 * * * * curl -s "<?= htmlspecialchars(get_site_url()) ?>/cron.php?token=<?= htmlspecialchars(get_setting('cron_token','YOUR_TOKEN_HERE')) ?>" > /dev/null</pre>

                <div style="font-size:.78rem;color:var(--fg-64748b, #64748b);line-height:1.6">
                    <p><strong>What each part means:</strong></p>
                    <ul style="margin:.25rem 0 0 1.25rem;padding:0">
                        <li><code>*/5 * * * *</code> &mdash; Run every 5 minutes, 24/7</li>
                        <li><code>curl -s "..."</code> &mdash; Silently visit the cron URL (like opening it in a browser)</li>
                        <li><code>?token=...</code> &mdash; The secret token that proves you're authorized to run tasks</li>
                        <li><code>> /dev/null</code> &mdash; Don't save the output anywhere (run silently)</li>
                    </ul>
                </div>
            </div>

        </div>
    </div>

    <!-- ── Backup tab ── -->
    <div class="tab-panel <?= $tab === 'backup' ? 'active' : '' ?>">
        <h2>Database Backup &amp; Restore</h2>
        <p class="subtitle">Download a full backup of the database or restore from a previous backup.</p>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:1.5rem;max-width:700px;margin-top:1.5rem">
            <!-- Download backup -->
            <div class="card" style="max-width:100%">
                <h3 style="margin-top:0">Download Backup</h3>
                <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin-bottom:1rem">Download a copy of the entire database including all users, events, settings, and game data.</p>
                <form method="post" action="/admin_settings.php?tab=backup">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <input type="hidden" name="action" value="backup_download">
                    <input type="hidden" name="tab" value="backup">
                    <button type="submit" class="btn btn-primary" style="width:100%">Download Backup</button>
                </form>
                <?php
                    $dbSize = file_exists(DB_PATH) ? filesize(DB_PATH) : 0;
                    $dbSizeStr = $dbSize < 1024*1024
                        ? round($dbSize / 1024, 1) . ' KB'
                        : round($dbSize / (1024*1024), 2) . ' MB';
                ?>
                <p style="font-size:.75rem;color:var(--fg-64748b, #64748b);margin-top:.75rem">Database size: <?= $dbSizeStr ?></p>
            </div>

            <!-- Restore backup -->
            <div class="card" style="max-width:100%;border-color:var(--bd-fca5a5, #fca5a5)">
                <h3 style="margin-top:0;color:var(--fg-dc2626, #dc2626)">Restore from Backup</h3>
                <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin-bottom:1rem">Upload a previously downloaded <code>.db</code> backup file. This will <strong>replace all current data</strong>.</p>
                <form method="post" action="/admin_settings.php?tab=backup" enctype="multipart/form-data"
                      data-confirm="This will REPLACE ALL current data with the backup. The current database will be saved as a safety copy. Continue?" data-confirm-ok="Restore" data-confirm-danger="1">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <input type="hidden" name="action" value="backup_restore">
                    <input type="hidden" name="tab" value="backup">
                    <div class="form-group" style="margin-bottom:1rem">
                        <input type="file" name="backup_file" accept=".db" required
                               style="width:100%;padding:.4rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:6px;font-size:.85rem">
                    </div>
                    <button type="submit" class="btn" style="width:100%;background:#dc2626;color:#fff;border:none">Restore Backup</button>
                </form>
                <?php if (file_exists(DB_PATH . '.before_restore')): ?>
                <p style="font-size:.75rem;color:var(--fg-64748b, #64748b);margin-top:.75rem">Pre-restore backup saved: <?= date('Y-m-d H:i:s', filemtime(DB_PATH . '.before_restore')) ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div>

<?php require __DIR__ . '/_footer.php'; ?>

<script nonce="<?= csp_nonce() ?>">
// ── General: section switcher (v1.36.0), as on Account Settings ─────────────
// The server rendered the open section; this only switches. A closed section
// is hidden="until-found": find-in-page can reach into it (beforematch).
var GS_PANES = <?= js_json(array_keys(GS_PANES)) ?>;
var gsCurrent = <?= js_json($gs_pane) ?>;
function gsShow(name, animate) {
    if (GS_PANES.indexOf(name) < 0 || name === gsCurrent) return;
    var from = gsCurrent; gsCurrent = name;
    var btns = document.querySelectorAll('#gsSeg button');
    for (var i = 0; i < btns.length; i++) btns[i].classList.toggle('active', btns[i].getAttribute('data-pane') === name);
    var shown = null;
    for (var j = 0; j < GS_PANES.length; j++) {
        var pane = document.getElementById('gs-' + GS_PANES[j]);
        if (!pane) continue;
        if (GS_PANES[j] === name) { pane.hidden = false; shown = pane; } else pane.hidden = 'until-found';
    }
    positionSegThumb('gsSeg', !!animate);
    if (animate && shown) slideViewIn(shown, segTravelDirection('gsSeg', 'data-pane', from, name));
    var active = document.querySelector('#gsSeg button.active');
    if (active && active.scrollIntoView) active.scrollIntoView({ block: 'nearest', inline: 'nearest', container: 'nearest' });
    try { history.replaceState(null, '', location.pathname + location.search + '#' + name); } catch (e) {}
}
function gsTab() { gsShow(this.getAttribute('data-pane'), true); }
(function () {
    var wrap = document.getElementById('gsWrap');
    if (!wrap) return;
    function fromHash(animate) {
        var h = (location.hash || '').replace('#', '');
        if (GS_PANES.indexOf(h) >= 0) gsShow(h, animate);
    }
    positionSegThumb('gsSeg', false);
    fromHash(false);
    window.addEventListener('hashchange', function () { fromHash(true); });
    wrap.addEventListener('beforematch', function (e) {
        var pane = e.target.closest ? e.target.closest('.gs-pane') : null;
        if (pane) gsShow(pane.getAttribute('data-pane'), false);
    });
    // Edge fades where scroll-driven animations are missing.
    var nav = wrap.querySelector('.gs-nav'), seg = document.getElementById('gsSeg');
    if (nav && seg && window.IntersectionObserver && !(window.CSS && CSS.supports && CSS.supports('animation-timeline', 'scroll()'))) {
        var tabs = seg.querySelectorAll('button'), first = tabs[0], last = tabs[tabs.length - 1];
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) { nav.classList.toggle(en.target === first ? 'more-start' : 'more-end', en.intersectionRatio < 1); });
        }, { root: nav, threshold: 1, rootMargin: '1px' });
        io.observe(first); io.observe(last);
    }
})();
</script>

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
<script src="/_phone_input.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/_phone_input.js') ?: 0)) ?>"></script>
<script src="/pk-reminders.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/pk-reminders.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>">initPhoneAutoFormat();</script>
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
