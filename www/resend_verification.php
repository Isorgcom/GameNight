<?php
require_once __DIR__ . '/auth.php';

if (current_user()) { header('Location: /'); exit; }

$site_name = get_setting('site_name', 'Game Night');
$sent          = false;
$error         = '';
$resend_method = 'email';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    session_start_safe();
    if (!csrf_verify()) {
        $error = 'Invalid request. Please try again.';
    } else {
        $identifier = trim($_POST['identifier'] ?? $_POST['email'] ?? $_POST['phone'] ?? '');
        $db    = get_db();

        // Rate limit: max 3 resend requests per IP per hour
        $ip = function_exists('get_client_ip') ? get_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '');
        $rlStmt = $db->prepare("SELECT COUNT(*) FROM activity_log WHERE ip = ? AND action LIKE 'resend_verification%' AND created_at > datetime('now', '-1 hour')");
        $rlStmt->execute([$ip]);
        $recent = (int)$rlStmt->fetchColumn();
        $rlStmt->closeCursor();
        if ($identifier === '') {
            // A blank box names no account: refused with a message instead of
            // "sent", and neither logged nor counted against the hourly limit
            // (the same gap as forgot_password.php, 2026-12-01).
            $error = 'Enter the email or phone number on your account.';
        } elseif ($recent < 3) {
            db_log_anon_activity('resend_verification: ' . $identifier);
            $user = find_user_by_identifier($identifier);
            // A phone that matches no unverified account gets the decoy code
            // session (see verify_phone.php), so the "Enter your code" page
            // behaves the same whether or not the number is registered.
            if (preg_match('/^\+?[\d\s().-]{6,}$/', $identifier)) {
                session_start_safe();
                $_SESSION['verify_user_id'] = -1;
                $_SESSION['verify_method']  = 'sms';
            }

            if ($user) {
                $method = $user['verification_method'] ?? 'email';
                $emailVerified = (int)($user['email_verified'] ?? 0);
                $phoneVerified = (int)($user['phone_verified'] ?? 0);
                $needsVerify = ($method === 'email' && !$emailVerified)
                            || (in_array($method, ['sms', 'whatsapp'], true) && !$phoneVerified);

                if ($needsVerify) {
                    if (in_array($method, ['sms', 'whatsapp'], true) && ($user['phone'] ?? '') !== '') {
                        // Capped per account inside send_verification_code(); a
                        // refused send still lands on the code page (the last
                        // code sent is still valid for ten minutes).
                        send_verification_code($user['id'], $user['phone'], $method);
                        // Store session vars so verify_phone.php can pick them up
                        session_start_safe();
                        $_SESSION['verify_user_id'] = (int)$user['id'];
                        $_SESSION['verify_method']  = $method;
                        $resend_method = $method;
                    } elseif (!empty($user['email'])) {
                        send_verification_email($user['id'], $user['email'], $user['username']);
                    }
                }
            }
        } else {
            // Over the per-address limit: nothing is sent, the page still says
            // "sent", and the refusal is logged under its own name (it does not
            // count toward the limit) with the admins told once an hour (v1.19.9).
            db_log_anon_activity('resend_rate_limited', 'warning');
            security_alert('resend_limit');
        }
        $sent = ($error === ''); // always show success, except for a blank box
    }
}

$token        = csrf_token();
$prefill = htmlspecialchars($_GET['email'] ?? $_GET['phone'] ?? $_POST['identifier'] ?? $_POST['email'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
</head>
<body>
<nav><div class="nav-top"><a class="brand" href="/"><?= htmlspecialchars($site_name) ?></a></div></nav>
<div class="card-wrap">
    <div class="card">
        <h2>Resend Verification</h2>

        <?php if ($sent): ?>
            <?php // Always show the SAME confirmation regardless of whether the
                  // identifier matched an unverified account — otherwise the
                  // response (SMS-specific message + "Enter Code" button) reveals
                  // that the phone/email belongs to a registered account. Phone
                  // accounts still receive their code; the generic link below lets
                  // any legitimate phone user enter it. ?>
            <div class="alert alert-success">
                If that email or phone has an unverified account, a new verification has been sent.
            </div>
            <p style="text-align:center;margin-top:1rem;font-size:.875rem;color:var(--fg-64748b, #64748b)">
                Verifying a phone? <a href="/verify_phone.php">Enter your code</a>.
            </p>
            <p style="text-align:center;margin-top:1.25rem;font-size:.875rem;color:var(--fg-64748b, #64748b)">
                <a href="/login.php">&larr; Back to Sign In</a>
            </p>
        <?php else: ?>
            <p class="subtitle">Enter your email or phone to receive a new verification.</p>
            <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <form method="post" action="/resend_verification.php" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <div class="form-group">
                    <label for="identifier">Email or phone</label>
                    <input type="text" id="identifier" name="identifier" autofocus required
                           autocomplete="username" value="<?= $prefill ?>">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;margin-top:.5rem">
                    Resend Verification
                </button>
            </form>
            <p style="text-align:center;margin-top:1.25rem;font-size:.875rem;color:var(--fg-64748b, #64748b)">
                <a href="/login.php">&larr; Back to Sign In</a>
            </p>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
