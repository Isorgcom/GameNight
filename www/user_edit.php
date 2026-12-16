<?php
require_once __DIR__ . '/auth.php';

$current = require_login();
if ($current['role'] !== 'admin') {
    http_response_code(403);
    exit('Access denied.');
}

$db    = get_db();
$id    = (int)($_GET['id'] ?? 0);
$flash = ['type' => '', 'msg' => ''];

// Load target user
$stmt = $db->prepare('SELECT id, username, email, phone, role, preferred_contact, notes, created_at, last_login, email_verified, must_change_password, my_events_past_days, my_events_future_days, mfa_enabled, mfa_method FROM users WHERE id = ?');
$stmt->execute([$id]);
$target = $stmt->fetch();
$stmt->closeCursor();

if (!$target) {
    header('Location: /users.php');
    exit;
}

session_start_safe();
if (!empty($_SESSION['flash'])) {
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $flash = ['type' => 'error', 'msg' => 'Invalid request token.'];
    } else {
        $action = $_POST['action'] ?? '';

        // Changes that hand the account to someone need the admin's own password,
        // once per 10 minutes (v1.37.0): the password, two-factor, deleting it,
        // and on the profile its name, email, phone, role or verified flag.
        $sensitive = in_array($action, ['update_password', 'reset_mfa', 'delete'], true);
        if ($action === 'update_profile') {
            $pe = strtolower(trim($_POST['email'] ?? ''));
            $pp = trim($_POST['phone'] ?? ''); $pp = $pp !== '' ? normalize_phone($pp) : '';
            $sensitive = trim($_POST['username'] ?? '') !== (string)$target['username']
                || $pe !== strtolower((string)($target['email'] ?? ''))
                || $pp !== (string)($target['phone'] ?? '')
                || ($_POST['role'] ?? $target['role']) !== $target['role']
                || (int)($_POST['email_verified'] ?? $target['email_verified'] ?? 0) !== (int)($target['email_verified'] ?? 0);
        }
        if ($sensitive && ($reauthErr = admin_reauth_required((int)$current['id']))) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => $reauthErr];
            header("Location: /user_edit.php?id=$id");
            exit;
        }

        if ($action === 'update_profile') {
            $username = trim($_POST['username'] ?? '');
            $email    = strtolower(trim($_POST['email'] ?? ''));
            $phone    = trim($_POST['phone'] ?? '');
            $phone    = $phone !== '' ? normalize_phone($phone) : '';
            $role     = in_array($_POST['role'] ?? '', ['admin', 'user']) ? $_POST['role'] : 'user';
            $pref_contact = in_array($_POST['preferred_contact'] ?? '', ['email', 'sms', 'both', 'none']) ? $_POST['preferred_contact'] : 'email';
            $notes    = trim($_POST['notes'] ?? '');

            if ($username === '') {
                $flash = ['type' => 'error', 'msg' => 'Username cannot be empty.'];
            } elseif ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $flash = ['type' => 'error', 'msg' => 'A valid email address is required.'];
            } else {
                // Check email uniqueness (excluding this user)
                $chk = $db->prepare('SELECT id FROM users WHERE LOWER(email)=? AND id != ?');
                $chk->execute([$email, $id]);
                if (db_one($chk)) {
                    $flash = ['type' => 'error', 'msg' => 'That email is already in use.'];
                    $_SESSION['flash'] = $flash;
                    header("Location: /user_edit.php?id=$id");
                    exit;
                }
                // Guard: cannot demote last admin
                if ($role !== 'admin' && $target['role'] === 'admin') {
                    $adminCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
                    if ($adminCount <= 1) {
                        $flash = ['type' => 'error', 'msg' => 'Cannot demote the last admin.'];
                        $_SESSION['flash'] = $flash;
                        header("Location: /user_edit.php?id=$id");
                        exit;
                    }
                }
                $email_verified = (int)($_POST['email_verified'] ?? $target['email_verified'] ?? 0);
                $must_change_pw = (int)($_POST['must_change_password'] ?? 0);
                $past_days = (int)($_POST['my_events_past_days'] ?? 30);
                $future_days = (int)($_POST['my_events_future_days'] ?? 7);

                try {
                    $db->prepare('UPDATE users SET username=?, email=?, phone=?, role=?, preferred_contact=?, notes=?, email_verified=?, must_change_password=?, my_events_past_days=?, my_events_future_days=? WHERE id=?')
                       ->execute([$username, $email, $phone ?: null, $role, $pref_contact, $notes ?: null, $email_verified, $must_change_pw, $past_days, $future_days, $id]);
                    db_log_activity($current['id'], "admin updated profile for user id: $id");
                    $flash = ['type' => 'success', 'msg' => 'Profile updated.'];
                    // Reload target
                    $stmt->execute([$id]);
                    $target = $stmt->fetch();
                    $stmt->closeCursor();
                } catch (PDOException $e) {
                    $flash = ['type' => 'error', 'msg' => 'That username is already taken.'];
                }
            }
        }

        elseif ($action === 'delete') {
            $err = null;
            if ($id === (int)$current['id']) {
                $err = 'You cannot delete your own account.';
            } elseif ($target['role'] === 'admin') {
                $adminCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
                if ($adminCount <= 1) $err = 'Cannot delete the last admin.';
            }
            if ($err) {
                $flash = ['type' => 'error', 'msg' => $err];
            } else {
                delete_user_account($id);
                db_log_activity($current['id'], "admin deleted user: {$target['username']}");
                $_SESSION['flash'] = ['type' => 'success', 'msg' => "User \"{$target['username']}\" deleted."];
                header('Location: /users.php');
                exit;
            }
        }

        elseif ($action === 'update_password') {
            $new_pw     = $_POST['new_password'] ?? '';
            $confirm_pw = $_POST['confirm_password'] ?? '';

            if (strlen($new_pw) < MIN_PASSWORD_LENGTH) {
                $flash = ['type' => 'error', 'msg' => 'Password must be at least ' . MIN_PASSWORD_LENGTH . ' characters.'];
            } elseif ($new_pw !== $confirm_pw) {
                $flash = ['type' => 'error', 'msg' => 'Passwords do not match.'];
            } else {
                $hash = password_hash($new_pw, PASSWORD_BCRYPT);
                $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([$hash, $id]);
                // Every session and remember-me token of that account ends with the
                // old password (an admin changing their own keeps this session).
                invalidate_other_sessions((int)$id, (int)$id === (int)$current['id']);
                db_log_activity($current['id'], "admin reset password for user id: $id");
                $flash = ['type' => 'success', 'msg' => 'Password updated.'];
            }
        }

        elseif ($action === 'reset_mfa') {
            // Recovery path for a user locked out of 2FA (lost device + all
            // recovery codes). Admin verifies identity out-of-band, then clears
            // it so the user can sign in with their password and re-enroll.
            $db->prepare("UPDATE users SET mfa_enabled=0, mfa_method=NULL, mfa_totp_secret=NULL WHERE id=?")->execute([$id]);
            $db->prepare('DELETE FROM mfa_recovery_codes WHERE user_id=?')->execute([$id]);
            try { $db->prepare("DELETE FROM phone_verifications WHERE user_id=? AND method='mfa'")->execute([$id]); } catch (Exception $e) {}
            db_log_activity($current['id'], "admin reset two-factor for user id: $id", 'critical');
            $flash = ['type' => 'success', 'msg' => 'Two-factor authentication has been reset (disabled) for this user.'];
        }
    }

    $_SESSION['flash'] = $flash;
    header("Location: /user_edit.php?id=$id");
    exit;
}

$token = csrf_token();
$reauthFresh = admin_reauth_fresh();   // the admin entered their password in the last 10 minutes

// Leagues this account belongs to, each linked to its page.
$lq = $db->prepare(
    'SELECT l.id, l.name, l.is_hidden, lm.role, lm.joined_at
     FROM league_members lm
     JOIN leagues l ON l.id = lm.league_id
     WHERE lm.user_id = ?
     ORDER BY LOWER(l.name)'
);
$lq->execute([$id]);
$user_leagues = $lq->fetchAll();
$sel   = fn($a, $b) => $a === $b ? 'selected' : '';
$site_name = get_setting('site_name', 'Game Night');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .edit-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem; }
        @media (max-width: 640px) { .edit-grid { grid-template-columns: 1fr; } }
        select.form-select {
            width: 100%; padding: .6rem .85rem;
            border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 7px;
            font-size: .95rem; background: var(--bg-f8fafc, #f8fafc);
        }
        select.form-select:focus { border-color: #2563eb; background: var(--bg-ffffff, #ffffff); }
    </style>
</head>
<body>

<?php $nav_active = 'site-settings'; require __DIR__ . '/_nav.php'; ?>

<div role="main" class="dash-wrap">

    <div class="dash-header">
        <div style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap">
            <div>
                <h1>Edit User: <?= htmlspecialchars($target['username']) ?></h1>
                <p>
                    <a href="/admin_settings.php?tab=users">&larr; Back to Users</a>
                </p>
            </div>
        </div>
    </div>

    <?php if ($flash['msg']): ?>
        <div class="alert alert-<?= $flash['type'] === 'error' ? 'error' : 'success' ?>" style="margin-bottom:1.5rem">
            <?= htmlspecialchars($flash['msg']) ?>
        </div>
    <?php endif; ?>

    <div class="edit-grid">

        <!-- Profile + Role -->
        <div class="card" style="max-width:100%">
            <h2>Profile</h2>
            <p class="subtitle">Username, email, and role.</p>
            <form method="post" action="/user_edit.php?id=<?= $id ?>">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="update_profile">

                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username"
                           value="<?= htmlspecialchars($target['username']) ?>" required>
                </div>
                <div class="form-group">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email"
                           value="<?= htmlspecialchars($target['email'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label for="phone">Phone</label>
                    <input type="tel" id="phone" name="phone"
                           value="<?= htmlspecialchars($target['phone'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label for="role">Role</label>
                    <select id="role" name="role" class="form-select">
                        <option value="user"  <?= $sel($target['role'], 'user') ?>>User</option>
                        <option value="admin" <?= $sel($target['role'], 'admin') ?>>Admin</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="preferred_contact">Notification Preference</label>
                    <select id="preferred_contact" name="preferred_contact" class="form-select">
                        <option value="email" <?= $sel($target['preferred_contact'] ?? 'email', 'email') ?>>Email</option>
                        <option value="sms"   <?= $sel($target['preferred_contact'] ?? '', 'sms') ?>>SMS</option>
                        <option value="both"  <?= $sel($target['preferred_contact'] ?? '', 'both') ?>>Email &amp; SMS</option>
                        <option value="none"  <?= $sel($target['preferred_contact'] ?? '', 'none') ?>>None</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="notes">Notes</label>
                    <textarea id="notes" name="notes" rows="4"
                              style="width:100%;resize:vertical"><?= htmlspecialchars($target['notes'] ?? '') ?></textarea>
                </div>

                <hr style="margin:1rem 0;border:none;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">
                <h3 style="font-size:.9rem;color:var(--fg-475569, #475569);margin-bottom:.75rem">Account Settings</h3>

                <div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem">
                    <div class="form-group" style="margin-bottom:0">
                        <label for="email_verified">Email Verified</label>
                        <select id="email_verified" name="email_verified" class="form-select">
                            <option value="1" <?= $sel((int)($target['email_verified'] ?? 0), 1) ?>>Yes</option>
                            <option value="0" <?= $sel((int)($target['email_verified'] ?? 0), 0) ?>>No</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="must_change_password">Must Change Password</label>
                        <select id="must_change_password" name="must_change_password" class="form-select">
                            <option value="1" <?= $sel((int)($target['must_change_password'] ?? 0), 1) ?>>Yes</option>
                            <option value="0" <?= $sel((int)($target['must_change_password'] ?? 0), 0) ?>>No</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="my_events_past_days">My Events: Past Days</label>
                        <input type="number" id="my_events_past_days" name="my_events_past_days"
                               value="<?= (int)($target['my_events_past_days'] ?? 30) ?>" min="0" max="365">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="my_events_future_days">My Events: Future Days</label>
                        <input type="number" id="my_events_future_days" name="my_events_future_days"
                               value="<?= (int)($target['my_events_future_days'] ?? 7) ?>" min="0" max="365">
                    </div>
                </div>

                <?php if (!$reauthFresh): ?>
                <div class="form-group">
                    <label for="admin_password_p">Your password</label>
                    <input type="password" id="admin_password_p" name="admin_password" autocomplete="current-password">
                    <p class="hint">Needed only to change the username, email, phone, role or verified flag, and then not again for 10 minutes.</p>
                </div>
                <?php endif; ?>
                <button type="submit" class="btn btn-primary" style="width:100%;margin-top:1rem">Save Profile</button>
            </form>
        </div>

        <!-- Password reset: the admin's own password, not the user's (v1.37.0) -->
        <div class="card" style="max-width:100%">
            <h2>Reset Password</h2>
            <p class="subtitle">Set a new password for this user.</p>
            <form method="post" action="/user_edit.php?id=<?= $id ?>">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="update_password">

                <div class="form-group">
                    <label for="new_password">New Password</label>
                    <input type="password" id="new_password" name="new_password"
                           autocomplete="new-password" required>
                </div>
                <div class="form-group">
                    <label for="confirm_password">Confirm Password</label>
                    <input type="password" id="confirm_password" name="confirm_password"
                           autocomplete="new-password" required>
                </div>
                <?php if (!$reauthFresh): ?>
                <div class="form-group">
                    <label for="admin_password_pw">Your password</label>
                    <input type="password" id="admin_password_pw" name="admin_password" autocomplete="current-password" required>
                    <p class="hint">Your own admin password, not this user&rsquo;s. Not asked again for 10 minutes.</p>
                </div>
                <?php endif; ?>
                <button type="submit" class="btn btn-primary" style="width:100%">Update Password</button>
            </form>

            <hr style="margin:1.25rem 0;border:none;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">
            <h3 style="font-size:.9rem;color:var(--fg-475569, #475569);margin-bottom:.5rem">Two-Factor Authentication</h3>
            <?php if ((int)($target['mfa_enabled'] ?? 0) === 1): ?>
            <p class="subtitle" style="margin-bottom:.75rem">
                Enabled (<?= $target['mfa_method'] === 'sms' ? 'SMS' : 'authenticator app' ?>).
                If this user lost their device <em>and</em> their recovery codes, reset it so they can sign in with just their password and re-enroll.
            </p>
            <form method="post" action="/user_edit.php?id=<?= $id ?>"
                  data-confirm="<?= htmlspecialchars('Reset (disable) two-factor for ' . $target['username'] . '? They will sign in with just their password until they set it up again.', ENT_QUOTES | ENT_SUBSTITUTE) ?>" data-confirm-danger="1">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="reset_mfa">
                <?php if (!$reauthFresh): ?>
                <div class="form-group">
                    <label for="admin_password_mfa">Your password</label>
                    <input type="password" id="admin_password_mfa" name="admin_password" autocomplete="current-password" required>
                    <p class="hint">Your own admin password.</p>
                </div>
                <?php endif; ?>
                <button type="submit" class="btn" style="width:100%;background:#dc2626;color:#fff;border:none;font-weight:600">Reset Two-Factor</button>
            </form>
            <?php else: ?>
            <p class="subtitle" style="margin-bottom:0">Not enabled for this user.</p>
            <?php endif; ?>
        </div>

    </div>

    <!-- Read-only account info -->
    <div class="table-card" style="margin-top:1.5rem;max-width:540px">
        <h3>Account Info</h3>
        <table>
            <tbody>
                <tr><td style="color:var(--fg-64748b, #64748b);width:140px">User ID</td><td><?= (int)$target['id'] ?></td></tr>
                <tr><td style="color:var(--fg-64748b, #64748b)">Role</td>
                    <td><span class="badge badge-<?= $target['role'] === 'admin' ? 'admin' : 'user' ?>">
                        <?= htmlspecialchars($target['role']) ?></span></td></tr>
                <tr><td style="color:var(--fg-64748b, #64748b)">Email Verified</td>
                    <td><?= (int)($target['email_verified'] ?? 0) ? '<span style="color:var(--fg-22c55e, #22c55e);font-weight:600">Yes</span>' : '<span style="color:var(--fg-ef4444, #ef4444);font-weight:600">No</span>' ?></td></tr>
                <tr><td style="color:var(--fg-64748b, #64748b)">Two-Factor</td>
                    <td><?= (int)($target['mfa_enabled'] ?? 0)
                        ? '<span style="color:var(--fg-22c55e, #22c55e);font-weight:600">On (' . htmlspecialchars($target['mfa_method'] === 'sms' ? 'SMS' : 'app') . ')</span>'
                        : '<span style="color:var(--fg-64748b, #64748b)">Off</span>' ?></td></tr>
                <tr><td style="color:var(--fg-64748b, #64748b)">Member since</td><td><?= htmlspecialchars($target['created_at']) ?></td></tr>
                <tr><td style="color:var(--fg-64748b, #64748b)">Last login</td><td><?= htmlspecialchars($target['last_login'] ?? 'Never') ?></td></tr>
            </tbody>
        </table>
    </div>

    <!-- Leagues -->
    <div class="table-card" style="margin-top:1.5rem;max-width:540px">
        <h3>Leagues (<?= count($user_leagues) ?>)</h3>
        <?php if (!$user_leagues): ?>
            <p style="padding:0 1.5rem 1rem;color:var(--fg-64748b, #64748b);font-size:.875rem">Not a member of any league.</p>
        <?php else: ?>
        <table>
            <thead><tr><th scope="col">League</th><th scope="col">Role</th><th scope="col">Joined</th></tr></thead>
            <tbody>
            <?php foreach ($user_leagues as $l): ?>
                <tr>
                    <td><a href="/league.php?id=<?= (int)$l['id'] ?>"><?= htmlspecialchars($l['name']) ?></a><?= (int)$l['is_hidden'] ? ' <span style="color:var(--fg-64748b, #64748b);font-size:.8rem">(hidden)</span>' : '' ?></td>
                    <td><?= htmlspecialchars(ucfirst($l['role'])) ?></td>
                    <td style="white-space:nowrap"><?= htmlspecialchars($l['joined_at'] ? date('M j, Y', strtotime($l['joined_at'] . ' UTC')) : '') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <!-- Danger zone -->
    <?php if ($id !== $current['id']): ?>
    <div style="margin-top:2rem;max-width:540px;border:1.5px solid var(--bd-fca5a5, #fca5a5);border-radius:10px;padding:1.25rem 1.5rem;background:var(--bg-ffffff, #ffffff)">
        <h3 style="color:var(--fg-dc2626, #dc2626);margin-bottom:.4rem">Danger Zone</h3>
        <p style="font-size:.875rem;color:var(--fg-64748b, #64748b);margin-bottom:1rem">
            Permanently delete this account and all associated activity logs. This cannot be undone.
        </p>
        <form method="post" action="/user_edit.php?id=<?= $id ?>"
              data-confirm="<?= htmlspecialchars('Permanently delete ' . $target['username'] . '? This cannot be undone.', ENT_QUOTES | ENT_SUBSTITUTE) ?>" data-confirm-ok="Delete" data-confirm-danger="1">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
            <input type="hidden" name="action" value="delete">
            <?php if (!$reauthFresh): ?>
            <div class="form-group">
                <label for="admin_password_del">Your password</label>
                <input type="password" id="admin_password_del" name="admin_password" autocomplete="current-password" required>
                <p class="hint">Your own admin password.</p>
            </div>
            <?php endif; ?>
            <button type="submit" class="btn" style="background:#dc2626;color:#fff">
                Delete <?= htmlspecialchars($target['username']) ?>
            </button>
        </form>
    </div>
    <?php endif; ?>


</div>

<?php require __DIR__ . '/_footer.php'; ?>
<script src="/_phone_input.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/_phone_input.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>">initPhoneAutoFormat();</script>
</body>
</html>
