<?php
require_once __DIR__ . '/auth.php';

// Already logged in
if (current_user()) {
    header('Location: /');
    exit;
}

// Registration disabled
if (get_setting('allow_registration', '1') !== '1') {
    http_response_code(403);
    $site_name = get_setting('site_name', 'Game Night');
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Registration closed &mdash; <?= htmlspecialchars($site_name) ?></title>
        <meta name="robots" content="noindex,follow">
        <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    </head>
    <body>
    <?php $nav_active = ''; require __DIR__ . '/_nav.php'; ?>
    <div role="main" class="card-wrap">
        <div class="card" style="text-align:center">
            <h2>Registration Closed</h2>
            <p class="subtitle">New account registration is not currently available.</p>
            <a href="/login.php" class="btn btn-primary" style="margin-top:1rem;display:inline-block">Back to Sign In</a>
        </div>
    </div>
    </body>
    </html>
    <?php
    exit;
}

$error             = '';
$registered_email  = '';
$registered_method = 'email';
$registered_phone  = '';
$registered_uid    = 0;

// Optional post-auth destination (e.g. a public league page carrying join intent).
// Same rule as login.php (safe_local_path): a local path only.
$redirectIn = $_POST['redirect'] ?? $_GET['redirect'] ?? '';
$redirect   = safe_local_path(is_string($redirectIn) ? $redirectIn : '', '');
$login_url = '/login.php' . ($redirect !== '' ? '?redirect=' . urlencode($redirect) : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    session_start_safe();
    if (!csrf_verify()) {
        $error = 'Invalid request. Please try again.';
    } else {
        // Rate limit: registration attempts per IP per hour (MAX_REGISTRATION_ATTEMPTS_PER_HOUR).
        $db = get_db();
        $ip = function_exists('get_client_ip') ? get_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '');
        $rlStmt = $db->prepare("SELECT COUNT(*) FROM activity_log WHERE ip = ? AND action LIKE 'register_attempt%' AND created_at > datetime('now', '-1 hour')");
        $rlStmt->execute([$ip]);
        $rlAttempts = (int)$rlStmt->fetchColumn();
        // Close the read before the writes below: a statement left stepped at its first
        // row keeps a read lock, and a second sign-up arriving in the same second then
        // dies at once with "database is locked" instead of waiting its turn (2026-11-06).
        $rlStmt->closeCursor();
        if ($rlAttempts >= MAX_REGISTRATION_ATTEMPTS_PER_HOUR) {
            // Logged under its own name so the refusal shows in Admin → Logs
            // without extending the limit (which counts register_attempt rows),
            // and the admins are told once an hour (v1.19.9).
            db_log_anon_activity('register_rate_limited', 'warning');
            security_alert('signup_limit');
            $error = 'Too many registration attempts. Please try again in an hour.';
        } else {
            db_log_anon_activity('register_attempt');
            signup_burst_alarm();

            $username  = trim($_POST['username'] ?? '');
            $contact   = trim($_POST['contact'] ?? '');
            $password  = $_POST['password'] ?? '';
            $password2 = $_POST['password2'] ?? '';

            // Auto-detect: contains '@' → email, otherwise phone.
            $email = '';
            $phone = '';
            if ($contact !== '') {
                if (strpos($contact, '@') !== false) {
                    $email = strtolower($contact);
                } else {
                    $phone = normalize_phone($contact);
                }
            }
            $verify_method = $email !== '' ? 'email' : 'sms';
            // Phone signups may opt into WhatsApp instead of SMS for the code + notifications.
            if ($email === '' && $phone !== '') {
                $notify = $_POST['notify_by'] ?? '';
                if (in_array($notify, ['sms', 'whatsapp'], true)) {
                    $verify_method = $notify;
                }
            }

            // Resolve the new user's timezone: prefer the visible dropdown, then the
            // JS-detected IANA zone (covers zones outside our curated list), else leave
            // NULL so it falls back to the site default. Mirrors settings.php validation.
            $tz_select   = trim($_POST['timezone'] ?? '');
            $tz_detected = trim($_POST['tz_detected'] ?? '');
            $timezone    = '';
            if ($tz_select !== '' && in_array($tz_select, array_values(get_timezone_options()), true)) {
                $timezone = $tz_select;
            } elseif ($tz_detected !== '' && in_array($tz_detected, DateTimeZone::listIdentifiers(), true)) {
                $timezone = $tz_detected;
            }

            // Honeypot (v1.19.7). The form carries an off-screen "website" field that no
            // person sees or tabs into; a script that fills every field it finds fills it.
            // Such a post gets the normal "check your inbox" screen (the same answer as a
            // contact that is already registered, so the script learns nothing) and
            // creates no account. Logged at warning level for Admin → Settings → Logs.
            //
            // Scripted post (v1.21.2). The page's own script fills the hidden tz_detected
            // field with the browser's zone as soon as it runs, so a post that arrives with
            // it empty came from a client that fetched the form and replayed it without
            // ever running the page. The 2026-11-10 sign-up bot did exactly that: GET and
            // POST in the same second, not one script or stylesheet loaded, and its first
            // post went through every other check. Same treatment as the honeypot; logged
            // as register_noscript. A person with JavaScript off sees the <noscript> notice
            // above the form, since this screen would otherwise leave them waiting for mail.
            $scripted = '';
            if (trim((string)($_POST['website'] ?? '')) !== '') {
                $scripted = 'honeypot';
            } elseif ($tz_detected === '') {
                $scripted = 'noscript';
            }
            if ($scripted !== '') {
                db_log_anon_activity('register_' . $scripted, 'warning');
                security_alert($scripted);
                $registered_email  = $email;
                $registered_method = $verify_method;
                $registered_phone  = $phone;
                if ($verify_method !== 'email') {
                    $registered_uid = -1;
                    $_SESSION['verify_user_id'] = -1;
                    $_SESSION['verify_method']  = $verify_method;
                }
            } elseif ($password !== $password2) {
                $error = 'Passwords do not match.';
            } elseif ($contact === '') {
                $error = 'Enter an email address or phone number.';
            } else {
                $result = register_user($username, $email, $password, $phone, $verify_method, $timezone);
                if ($result === null || $result === REGISTER_EXISTS_SENTINEL) {
                    // Show the same "verification pending" screen whether the account
                    // was just created ($result === null) or the email/phone was
                    // already registered (sentinel) — so registration can't reveal
                    // which contacts exist. On the already-exists path we created
                    // nothing: the real owner keeps their account, and an attacker
                    // never receives the code/link either way.
                    $registered_email  = $email;
                    $registered_method = $verify_method;
                    $registered_phone  = $phone;
                    // For an SMS/WhatsApp signup, the code-entry page needs the
                    // user id. On the already-exists path it gets the DECOY id -1:
                    // verify_phone.php then answers "Incorrect code" exactly as it
                    // would for a real signup, instead of "Session expired", which
                    // used to tell the caller the number was already registered.
                    if ($verify_method !== 'email') {
                        $registered_uid = -1;
                        if ($result === null) {
                            $uidStmt = get_db()->prepare('SELECT id FROM users WHERE phone = ?');
                            $uidStmt->execute([$phone]);
                            $registered_uid = (int)$uidStmt->fetchColumn() ?: -1;
                            $uidStmt->closeCursor();
                        }
                        $_SESSION['verify_user_id'] = $registered_uid;
                        $_SESSION['verify_method']  = $verify_method;
                    }
                } else {
                    $error = $result;
                }
            }
        }
    }
}

$token     = csrf_token();
$site_name = get_setting('site_name', 'Game Night');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create a free account &mdash; <?= htmlspecialchars($site_name) ?></title>
    <?php render_seo_meta('Create a free account — ' . $site_name, 'Sign up free to schedule game nights, invite players, run the poker tournament timer, and track league standings.', 'register.php'); ?>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
</head>
<body>

<?php $nav_active = ''; require __DIR__ . '/_nav.php'; ?>

<div role="main" class="card-wrap">
    <div class="card">
        <?php
        $__resend_query = $registered_email !== ''
            ? ('email=' . urlencode($registered_email))
            : ($registered_phone !== '' ? ('phone=' . urlencode($registered_phone)) : '');
        ?>
        <?php if ($registered_email !== '' && $registered_method === 'email'): ?>
        <h2>Check Your Email</h2>
        <p class="subtitle">Account created!</p>
        <div class="alert alert-success">
            We've sent a verification link to <strong><?= htmlspecialchars($registered_email) ?></strong>.<br>
            Click the link in the email to activate your account.
        </div>
        <p style="text-align:center;margin-top:1.25rem;font-size:.875rem;color:var(--fg-64748b, #64748b)">
            Didn't get it? <a href="/resend_verification.php?<?= $__resend_query ?>">Resend verification email</a>
        </p>
        <?php if ($redirect !== ''): ?>
        <p style="text-align:center;margin-top:.5rem;font-size:.875rem;color:var(--fg-64748b, #64748b)">
            Once verified, <a href="<?= htmlspecialchars($login_url) ?>">sign in</a> to pick up where you left off.
        </p>
        <?php endif; ?>

        <?php elseif ($registered_phone !== '' && in_array($registered_method, ['sms', 'whatsapp'], true)): ?>
        <h2>Enter Verification Code</h2>
        <p class="subtitle">Account created!</p>
        <div class="alert alert-success">
            We sent a 6-digit code to <?php
                $masked = $registered_phone ? preg_replace('/(\d{3})\d{4}(\d{3,4})/', '$1****$2', $registered_phone) : 'your phone';
                echo '<strong>' . htmlspecialchars($masked) . '</strong>';
            ?> via <strong><?= ucfirst($registered_method) ?></strong>.
        </div>
        <form method="post" action="/verify_phone.php" style="margin-top:1rem">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
            <div class="form-group" style="text-align:center">
                <input type="text" name="code" aria-label="Verification code" placeholder="6-digit code" maxlength="6" pattern="\d{6}"
                       inputmode="numeric" autocomplete="one-time-code" required autofocus
                       style="width:180px;font-size:1.5rem;text-align:center;letter-spacing:.3em;padding:.6rem;border:2px solid var(--bd-e2e8f0, #e2e8f0);border-radius:10px">
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%">Verify</button>
        </form>
        <p style="text-align:center;margin-top:1rem;font-size:.875rem;color:var(--fg-64748b, #64748b)">
            Didn't get it? <a href="/resend_verification.php?<?= $__resend_query ?>">Resend code</a>
        </p>

        <?php else: ?>
        <?php $_reg_banner = get_setting('header_banner_path', ''); if ($_reg_banner): ?>
        <div style="text-align:center;margin-bottom:.75rem">
            <a href="/"><img src="<?= htmlspecialchars($_reg_banner) ?>" alt="<?= htmlspecialchars($site_name) ?>" style="max-height:60px;width:auto"></a>
        </div>
        <?php endif; ?>
        <h2>Create Account</h2>
        <p class="subtitle">Join <?= htmlspecialchars($site_name) ?>.</p>

        <?php if ($error): ?>
            <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php /* Shown only when the browser is not running scripts: the POST handler treats a
                 sign-up that never ran this page's script as a bot (v1.21.2), so a person with
                 JavaScript off is told why the form will not work for them. */ ?>
        <noscript><div class="alert alert-error">Signing up needs JavaScript turned on in your browser.</div></noscript>

        <form method="post" action="/register.php" novalidate data-act-submit="validateRegister">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
            <?php if ($redirect !== ''): ?>
            <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect) ?>">
            <?php endif; ?>
            <?php /* Honeypot (v1.19.7): parked off-screen by .hp-wrap, never display:none (a scripted
                     form-filler reads the HTML, not the layout, and fills every field it finds); a
                     person cannot see it or tab into it, and browsers do not autofill it. The POST
                     handler above treats a sign-up that fills it as a script: the usual next screen,
                     no account. */ ?>
            <div class="hp-wrap" aria-hidden="true">
                <label for="hp_website">Website</label>
                <input type="text" id="hp_website" name="website" value="" tabindex="-1" autocomplete="off">
            </div>

            <div class="form-group">
                <label for="username">Username</label>
                <input type="text" id="username" name="username"
                       value="<?= htmlspecialchars($_POST['username'] ?? '') ?>"
                       autocomplete="username" autofocus required
                       pattern="[a-zA-Z0-9_]{3,30}" maxlength="30">
                <p class="hint">Your display name — 3-30 characters, letters, numbers, underscores.</p>
            </div>

            <div class="form-group">
                <label for="contact">Email or phone</label>
                <input type="text" id="contact" name="contact" data-phone-contact="1"
                       value="<?= htmlspecialchars($_POST['contact'] ?? $_GET['email'] ?? $_GET['phone'] ?? '') ?>"
                       autocomplete="email" required
                       data-act-input="updateContactHint">
                <p class="hint" id="contactHint">We'll send a verification link by email, or a 6-digit code by text.</p>
                <div id="smsConsent" style="display:none;margin-top:.5rem;padding:.75rem;background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;font-size:.8rem;line-height:1.5;color:var(--fg-475569, #475569);align-items:flex-start;gap:.5rem">
                    <span>&#9888; By registering with a phone number you agree to receive event-related messages (invites, reminders, RSVP updates) via text. Message and data rates may apply. Reply STOP to unsubscribe, HELP for help. <a href="/privacy.php" target="_blank">Privacy Policy</a>.</span>
                </div>
            </div>

            <div class="form-group" id="notifyByGroup">
                <label>Notify me by</label>
                <div style="display:flex;gap:1.25rem;flex-wrap:wrap;margin-top:.35rem">
                    <label style="display:inline-flex;align-items:center;gap:.4rem;font-weight:400;cursor:pointer;margin:0">
                        <input type="radio" name="notify_by" value="email" id="notifyEmail" style="width:auto;flex:none;margin:0;padding:0"<?= (($_POST['notify_by'] ?? 'email') === 'email') ? ' checked' : '' ?>> Email
                    </label>
                    <label style="display:inline-flex;align-items:center;gap:.4rem;font-weight:400;cursor:pointer;margin:0">
                        <input type="radio" name="notify_by" value="sms" id="notifySms" style="width:auto;flex:none;margin:0;padding:0"<?= (($_POST['notify_by'] ?? '') === 'sms') ? ' checked' : '' ?>> Text (SMS)
                    </label>
                    <label style="display:inline-flex;align-items:center;gap:.4rem;font-weight:400;cursor:pointer;margin:0">
                        <input type="radio" name="notify_by" value="whatsapp" id="notifyWa" style="width:auto;flex:none;margin:0;padding:0"<?= (($_POST['notify_by'] ?? '') === 'whatsapp') ? ' checked' : '' ?>> WhatsApp
                    </label>
                </div>
                <p class="hint">How we'll verify your account and send event updates.</p>
            </div>

            <div class="form-group">
                <label for="timezone">Timezone</label>
                <select id="timezone" name="timezone" style="width:100%;padding:.5rem .75rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;font-size:.95rem;background:var(--bg-ffffff, #ffffff)">
                    <option value="">Use site default (<?= htmlspecialchars(get_setting('timezone', 'UTC')) ?>)</option>
                    <?php foreach (get_timezone_options() as $tz_label => $tz_id): ?>
                    <option value="<?= htmlspecialchars($tz_id) ?>"<?= ($_POST['timezone'] ?? '') === $tz_id ? ' selected' : '' ?>><?= htmlspecialchars($tz_label) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="hidden" name="tz_detected" id="tz_detected" value="<?= htmlspecialchars($_POST['tz_detected'] ?? '') ?>">
                <p class="hint">Detected automatically. Change if it's wrong. Event times display in this zone.</p>
            </div>

            <div class="form-group">
                <label for="password">Password</label>
                <div style="position:relative; display:block;">
                    <input type="password" id="password" name="password"
                           autocomplete="new-password" required minlength="8"
                           style="width:100%; padding-right:2.5rem;">
                    <button type="button" aria-label="Show password"
                            style="position:absolute; right:8px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; padding:4px; color:var(--fg-64748b, #64748b); display:flex; align-items:center; -webkit-tap-highlight-color:transparent;">
                        <svg class="eye-show" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="pointer-events:none; display:block;"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                        <svg class="eye-hide" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="pointer-events:none; display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                    </button>
                </div>
                <p class="hint">At least <?= MIN_PASSWORD_LENGTH ?> characters.</p>
            </div>

            <div class="form-group">
                <label for="password2">Confirm Password</label>
                <div style="position:relative; display:block;">
                    <input type="password" id="password2" name="password2"
                           autocomplete="new-password" required minlength="8"
                           style="width:100%; padding-right:2.5rem;">
                    <button type="button" aria-label="Show password"
                            style="position:absolute; right:8px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; padding:4px; color:var(--fg-64748b, #64748b); display:flex; align-items:center; -webkit-tap-highlight-color:transparent;">
                        <svg class="eye-show" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="pointer-events:none; display:block;"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                        <svg class="eye-hide" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="pointer-events:none; display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary" style="width:100%;margin-top:.5rem">
                Create Account
            </button>
        </form>

        <p style="text-align:center;margin-top:1rem;font-size:.8125rem;color:var(--fg-64748b, #64748b);line-height:1.5">
            By creating an account you agree to our
            <a href="/terms.php">Terms &amp; Conditions</a>
            and <a href="/privacy.php">Privacy Policy</a>.
        </p>

        <p style="text-align:center;margin-top:.75rem;font-size:.875rem;color:var(--fg-64748b, #64748b)">
            Already have an account? <a href="<?= htmlspecialchars($login_url) ?>">Sign in</a>
        </p>
        <?php endif; ?>
    </div>
</div>

<script nonce="<?= csp_nonce() ?>">
document.querySelectorAll('button[aria-label="Show password"], button[aria-label="Hide password"]').forEach(function(btn) {
    function toggle(e) {
        e.preventDefault();
        var input = btn.parentElement.querySelector('input');
        var show  = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.querySelector('.eye-show').style.display = show ? 'none' : 'block';
        btn.querySelector('.eye-hide').style.display = show ? 'block' : 'none';
        btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    }
    btn.addEventListener('click', toggle);
    btn.addEventListener('touchend', toggle);
});

function validateRegister() {
    var contact = document.getElementById('contact');
    var val = contact ? contact.value.trim() : '';
    if (val === '') { pkAlert('Enter an email address or phone number.'); contact && contact.focus(); return false; }
    if (val.indexOf('@') !== -1) {
        // Email
        if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(val)) { pkAlert('That does not look like a valid email address.'); contact.focus(); return false; }
    } else {
        // Phone: require at least 7 digits after stripping non-digits
        if ((val.replace(/\D/g, '')).length < 7) { pkAlert('That does not look like a valid phone number.'); contact.focus(); return false; }
    }
    return true;
}

// Update the hint + consent box based on whether the contact looks like email or phone.
function updateContactHint() {
    var contact = document.getElementById('contact');
    var hint    = document.getElementById('contactHint');
    var consent = document.getElementById('smsConsent');
    var val = contact ? contact.value.trim() : '';
    if (val === '') {
        if (hint) hint.textContent = "We'll send a verification link by email, or a 6-digit code by text.";
        if (consent) consent.style.display = 'none';
        return;
    }
    if (val.indexOf('@') !== -1) {
        if (hint) hint.textContent = "We'll email a verification link to confirm this address.";
        if (consent) consent.style.display = 'none';
    } else {
        if (hint) hint.textContent = "We'll text a 6-digit code to confirm this number.";
        if (consent) consent.style.display = 'flex';
    }
    syncNotify();
}

// Keep the "Notify me by" choice consistent with the contact type: an email
// address can only be reached by email; a phone number by SMS or WhatsApp.
function syncNotify() {
    var contact = document.getElementById('contact');
    var rEmail  = document.getElementById('notifyEmail');
    var rSms    = document.getElementById('notifySms');
    var rWa     = document.getElementById('notifyWa');
    if (!rEmail || !rSms || !rWa) return;
    var val     = contact ? contact.value.trim() : '';
    var isEmail = val.indexOf('@') !== -1;
    if (isEmail) {
        rEmail.disabled = false; rSms.disabled = true; rWa.disabled = true;
        rEmail.checked = true; rSms.checked = false; rWa.checked = false;
    } else {
        // Phone (or still empty): channel choice is SMS vs WhatsApp.
        rEmail.disabled = true; rSms.disabled = false; rWa.disabled = false;
        if (rEmail.checked || (!rSms.checked && !rWa.checked)) {
            rEmail.checked = false; rSms.checked = true;
        }
    }
}

// Pre-fill timezone from the browser. The hidden field always carries the raw
// IANA zone (server falls back to it if the dropdown was left on site default).
(function detectTimezone() {
    try {
        var tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
        if (!tz) return;
        var hid = document.getElementById('tz_detected');
        if (hid && !hid.value) hid.value = tz;
        var sel = document.getElementById('timezone');
        if (sel && !sel.value) {
            for (var i = 0; i < sel.options.length; i++) {
                if (sel.options[i].value === tz) { sel.selectedIndex = i; break; }
            }
        }
    } catch (e) {}
})();

updateContactHint();
</script>
<script src="/_phone_input.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/_phone_input.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>">initPhoneAutoFormat();</script>
<script src="/pk-dialogs.js?v=<?= @filemtime(__DIR__ . '/pk-dialogs.js') ?>" defer></script>
<script src="/pk-dispatch.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/pk-dispatch.js') ?: 0)) ?>" defer></script>
</body>
</html>
