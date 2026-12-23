<?php
require_once __DIR__ . '/db.php';

// ── Security headers (sent on every request) ──────────────────────────────────
header_remove('X-Powered-By');
// X-Content-Type-Options comes from .htaccess for every response (v1.39.0:
// sending it here as well put two copies on each page).
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
// Powerful features no page here uses are switched off for this origin and for
// every frame it embeds (the timer's YouTube/Twitch/Vimeo/Kick/Prime players).
// Not fullscreen: the timer and its videos use it. Only names Chrome ships:
// an unknown one (bluetooth, focus-without-user-activation) is logged as a
// console error on every page.
header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=(), usb=(), serial=(), hid=()');
// Resources and windows: a cross-origin page can neither embed these responses
// as a no-cors subresource (CORP) nor keep a handle on a window we open or that
// opens us (COOP). allow-popups keeps the windows this site opens itself. The
// OAuth pages and the SSO hand-off are left out: the assistant's sign-in popup
// (claude.ai) and a connected app may rely on the opener link across origins.
// Uploaded images are served by Apache directly, not here, so email clients
// that load them cross-origin are unaffected.
header('Cross-Origin-Resource-Policy: same-origin');
$_script = $_SERVER['SCRIPT_NAME'] ?? '';
// HTTPS only: browsers ignore COOP on a plain-HTTP origin and log an error
// for it on every page (dev).
if (_is_https() && !str_starts_with($_script, '/oauth/') && $_script !== '/connect.php') {
    header('Cross-Origin-Opener-Policy: same-origin-allow-popups');
}
unset($_script);
// Where browsers send CSP violation reports (csp_report.php logs them). Without
// this a script the policy blocks fails silently: an inline handler added by
// mistake simply never fires, and nothing says why.
header('Reporting-Endpoints: csp="/csp_report.php"');
// CSP: allow inline scripts/styles (required by Jodit editor), block everything else external.
// frame-src allows the tournament-timer streaming panel to embed video (YouTube/Twitch/Prime).
$_frame_src = "frame-src 'self' https://www.youtube.com https://www.youtube-nocookie.com "
    . "https://player.twitch.tv https://www.twitch.tv "
    . "https://player.vimeo.com "
    . "https://player.kick.com https://kick.com "
    . "https://www.primevideo.com https://atv-ps.primevideo.com";
// Append any admin-configured custom stream hosts (validated to safe host patterns).
// Wrapped in try/catch so a not-yet-initialised DB (fresh install) can't break the header.
try {
    foreach (stream_allowed_hosts() as $_h) { $_frame_src .= ' https://' . $_h; }
} catch (\Throwable $e) { /* keep the built-in frame-src */ }
// connect-src must cover HLS. Without the directive the policy falls back to
// default-src 'self', which silently breaks HLS everywhere except Safari: a
// native <video> fetches .m3u8 segments under media-src, but hls.js pulls them
// over XHR, which is connect-src. Chrome and Firefox refuse every segment while
// Safari plays fine — a split that reads as a browser bug.
//
// 'https:' rather than a host list ON PURPOSE. A host picks the stream for
// their own game and must not need an admin to approve the URL first, and an
// allowlist here would make every new source a support ticket. This gives up
// less than it looks: media-src is already 'https:', so a page that could
// exfiltrate over connect-src could equally do it through a media URL. The
// real protections are script-src's nonce and script-src-attr 'none'.
// frame-src stays a closed list, because FRAMING an arbitrary origin is a
// different and genuinely dangerous thing.
$_connect_src = "connect-src 'self' https:";
// Per-request nonce for inline <script> blocks. See SECURITY.md.
// Why three script directives instead of one:
//   script-src       fallback for browsers without CSP3 granularity (Firefox).
//                    Carries the nonce, so 'unsafe-inline' is ignored there too
//                    and inline handlers are refused, same as everywhere else.
//   script-src-elem  script ELEMENTS must carry this nonce. Adding a nonce makes
//                    a browser ignore 'unsafe-inline', so an injected <script> is
//                    refused — which is the point.
//   script-src-attr  'none'. Event handler attributes cannot be nonced (there is
//                    no syntax for it), so the only way to allow them is
//                    'unsafe-inline' — which is what made CSP useless against
//                    XSS. All 401 of them became delegated listeners over
//                    v0.2073-v0.2078, so this can now be shut.
if (!defined('CSP_NONCE')) define('CSP_NONCE', base64_encode(random_bytes(16)));

$_csp = implode('; ', [
    "default-src 'self'",
    // The tree has no inline on* handlers left (v0.2078), so the browser can now
    // refuse them outright. Carrying the nonce on script-src as well is what
    // protects browsers with no CSP3 granularity: a nonce makes 'unsafe-inline'
    // ignored there too, so they get the same guarantee rather than none.
    "script-src 'self' 'nonce-" . CSP_NONCE . "' 'report-sample'",
    "script-src-elem 'self' 'nonce-" . CSP_NONCE . "' 'report-sample'",
    "script-src-attr 'none' 'report-sample'",
    "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data: https://*.ytimg.com https://*.twitch.tv https://*.jtvnw.net",
    "object-src 'none'",
    // Service worker for Web Push (sw.js). Workers don't fall back to
    // script-src in all browsers, so declare explicitly.
    //
    // `blob:` is required by hls.js, which runs its demuxer in a Worker created
    // from a blob URL. Without it Firefox refuses the worker outright and video
    // never decodes, while Chromium allows it — so the timer played in Edge and
    // showed nothing in Firefox, with the only clue a CSP violation in the
    // console. It concedes little: script-src carries a nonce, so an attacker
    // cannot run the script that would be needed to construct a blob worker.
    "worker-src 'self' blob:",
    "base-uri 'self'",
    "form-action 'self'",
    "frame-ancestors 'none'",
    $_frame_src,
    $_connect_src,
    // `blob:` for the same reason worker-src needs it: hls.js attaches to the
    // <video> through MediaSource, and this build has no srcObject path, so the
    // element's src is always a blob: URL that media-src governs. Without it
    // Chromium refuses with NotSupportedError and the cell never leaves
    // readyState 0 — while Safari, which plays HLS natively from the https: URL
    // and never builds a blob, works fine. That split is why it went unnoticed:
    // the directive was written in v0.2113 for native playback and hls.js was
    // never covered. Concedes nothing extra — media-src already allows https:,
    // and a blob: URL can only carry data this origin's own script produced.
    "media-src 'self' https: data: blob:",
    // report-to for current browsers (Reporting-Endpoints above), report-uri
    // for Firefox, which does not implement the Reporting API for CSP yet.
    "report-to csp",
    "report-uri /csp_report.php",
]);
header("Content-Security-Policy: {$_csp}");
// Trusted Types: the report-only header that was here (v1.33.2 to v1.53.6)
// is gone. It blocked nothing, and a timer screen redrawing every few seconds
// sent a report for every redraw, about a quarter of all requests on live.
// The places it listed, and the plan to enforce it, are in GitHub issue
// 183. For that work, put the header back on the branch only:
//   header("Content-Security-Policy-Report-Only: require-trusted-types-for 'script'; report-to csp; report-uri /csp_report.php");
if (!defined('CSP_POLICY')) define('CSP_POLICY', $_csp);
unset($_csp, $_frame_src, $_connect_src);
// HSTS: enforce HTTPS for 1 year (only sent when already on HTTPS)
if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// ── Mobile detection (available to all pages) ────────────────────────────────
$_is_mobile = (bool) preg_match('/Mobile|Android|iPhone|iPad|iPod|CriOS|FxiOS/i', $_SERVER['HTTP_USER_AGENT'] ?? '');

/**
 * Opt this response into being framed by our own pages. The default is
 * frame-ancestors 'none' + X-Frame-Options DENY sitewide; the Tournament
 * Timer's layout editor embeds the display page (?embed=1) as its preview,
 * which needs exactly same-origin framing and nothing wider. Call it before
 * any output. Do not loosen this to '*' or a host list.
 */
function csp_allow_same_origin_framing(): void {
    header('X-Frame-Options: SAMEORIGIN');
    _csp_amend("frame-ancestors 'none'", "frame-ancestors 'self'");
}

/**
 * Let a form on this response submit (via redirect) to one external origin.
 * The default form-action 'self' is right everywhere except connect.php, whose
 * confirm POST answers with a 302 to the connected app. Chromium checks
 * form-action against the redirect target as well as the action, so without
 * this the hand-off is refused in Chrome/Edge while Firefox lets it through.
 * The origin must come from the registered sso_apps.base_url, never from a
 * request parameter, and is validated to a bare scheme://host[:port] so the
 * header cannot be widened by a stray token. Call it before any output.
 */
function csp_allow_form_action_to(string $origin): void {
    if (!preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?$#', $origin)) return;
    _csp_amend("form-action 'self'", "form-action 'self' " . $origin);
}

/**
 * Re-send the CSP header with one directive fragment replaced. The amendments
 * accumulate on the policy as already amended, so two helpers on one page
 * (the Cast receiver's timer frame needs framing AND nothing else, the sender
 * page needs the SDK) do not silently undo each other, which re-deriving each
 * from CSP_POLICY would. Call before any output.
 */
function _csp_amend(string $from, string $to): void {
    static $policy = null;
    if ($policy === null) $policy = CSP_POLICY;
    $policy = str_replace($from, $to, $policy);
    header('Content-Security-Policy: ' . $policy);
}

/**
 * Let this response load Google's Cast SDK. Scoped to the two pages that need
 * it, never site-wide: timer.php as the SENDER (the Cast button) and
 * cast_receiver.php as the RECEIVER the Chromecast loads. The receiver also
 * talks to the device's own runtime over a websocket on localhost:8008.
 *
 * 'strict-dynamic', not a gstatic host allowlist. www.gstatic.com serves a
 * great many unrelated Google libraries, some of them known CSP-bypass gadgets,
 * so allowing the whole origin let any of them run here. With strict-dynamic a
 * CSP3 browser ignores 'self' and host sources and trusts only nonced script
 * elements plus whatever those load (the SDK pulls its framework from gstatic
 * that way, and timer_display.js injects hls.js). So on these two pages EVERY
 * <script> carries the nonce. The host stays listed for any CSP2 browser,
 * which ignores strict-dynamic instead.
 */
function csp_allow_cast_sdk(bool $receiver = false): void {
    $g = 'https://www.gstatic.com';
    _csp_amend("script-src 'self'", "script-src 'self' 'strict-dynamic' " . $g);
    _csp_amend("script-src-elem 'self'", "script-src-elem 'self' 'strict-dynamic' " . $g);
    if ($receiver) {
        _csp_amend("style-src 'self'", "style-src 'self' " . $g);
        _csp_amend("connect-src 'self'", "connect-src 'self' ws://localhost:8008");
    }
}

/**
 * Nonce for an inline script block: <script nonce="<?= csp_nonce() ?>">.
 * Required by script-src-elem. External <script src="/..."> does not need one,
 * it is covered by 'self'. A page that does not include auth.php gets no CSP
 * header and must NOT call this (there are none at present).
 */
function csp_nonce(): string {
    return defined('CSP_NONCE') ? CSP_NONCE : '';
}

function _is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function session_start_safe(): void {
    if (session_status() === PHP_SESSION_NONE) {
        // 8-hour server-side session lifetime so idle users within a browser
        // session don't get kicked out by PHP's default 24-minute GC.
        ini_set('session.gc_maxlifetime', '28800');
        // Only ids this server issued are accepted: an unknown cookie value gets
        // a fresh session instead of becoming one (session fixation).
        ini_set('session.use_strict_mode', '1');
        // Session files live beside the database, not in PHP's default /tmp.
        // /tmp is inside the container, so every rebuild (a PHP security
        // update, a Dockerfile change) signed out everyone who had not ticked
        // Remember me, and their open pages failed on the next background
        // request with a bare "Not authenticated" (a host's report,
        // 2026-10-21). dirname(DB_PATH) is a bind mount outside the web root,
        // the same place .app_secret is kept.
        $dir = dirname(DB_PATH) . '/sessions';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => _is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        // Over HTTPS the session cookie is __Host- prefixed: the browser then
        // only accepts it Secure, for path / and with no Domain, so a sibling
        // subdomain or a plain-HTTP response can never plant or overwrite it.
        // Plain HTTP (dev) keeps PHPSESSID: the prefix requires Secure. The old
        // PHPSESSID is no longer carried over (v1.35.0): adopting it let a
        // planted unprefixed cookie stand in for the __Host- one, which is the
        // guarantee the prefix exists to give.
        if (_is_https()) {
            session_name(SESSION_COOKIE_HTTPS);
        }
        // PHP's default cache limiter sends no-store on every page, which keeps
        // even the public pages (home, help, league directory) out of the
        // browser's back/forward cache. A visitor with no session and no
        // remember-me cookie gets no-cache instead: the page is revalidated on
        // every load but can be restored on Back. Anyone signed in keeps
        // no-store, so their pages never sit in a cache. A page may still send
        // its own Cache-Control afterwards (connect.php does).
        session_cache_limiter('');
        session_start();
        // Over HTTPS, expire the pre-1.33.1 cookies if the browser still has them.
        if (isset($_COOKIE['PHPSESSID']) && _is_https() && !headers_sent()) {
            setcookie('PHPSESSID', '', ['expires' => time() - 3600, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
        }
        _clear_legacy_remember_cookie();
        if (!headers_sent()) {
            $guest = empty($_SESSION['user_id']) && empty($_SESSION['mfa_user_id'])
                  && remember_cookie_value() === '';
            header($guest ? 'Cache-Control: private, no-cache' : 'Cache-Control: private, no-store');
        }
    }
}


// ── Persistent "Remember me" auth tokens ─────────────────────────────────────
// Two-layer auth: short PHP session for the active browser, plus an optional
// 30-day signed cookie that silently re-establishes the session after idle
// periods or browser restarts. Rotated on every use for theft detection.

const REMEMBER_COOKIE   = 'gn_remember';          // plain HTTP (dev), and the pre-1.33.1 name
const REMEMBER_COOKIE_HTTPS = '__Host-gn_remember';
const SESSION_COOKIE_HTTPS  = '__Host-gnsid';
const REMEMBER_LIFETIME = 2592000; // 30 days in seconds

/** The remember-me cookie's name for this request (__Host- prefixed on HTTPS). */
function remember_cookie_name(): string {
    return _is_https() ? REMEMBER_COOKIE_HTTPS : REMEMBER_COOKIE;
}

/**
 * The remember-me cookie's value, under its current name only. The old
 * unprefixed name stopped signing anyone in at v1.35.0 (a planted cookie under
 * it could stand in for the __Host- one); session_start_safe() expires it.
 */
function remember_cookie_value(): string {
    return (string)($_COOKIE[remember_cookie_name()] ?? '');
}

// Returned by register_user() when the email/phone is already registered. The
// caller must treat this like success (show the verification-pending screen)
// instead of an error, so registration can't be used to enumerate which
// contacts have accounts. A distinct, non-message value keeps it out of any
// user-facing error string.
const REGISTER_EXISTS_SENTINEL = '__account_exists__';

function issue_remember_token(int $user_id): void {
    $raw     = bin2hex(random_bytes(32));
    $hash    = hash('sha256', $raw);
    $expires = date('Y-m-d H:i:s', time() + REMEMBER_LIFETIME);
    $ua      = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
    $ip      = $_SERVER['REMOTE_ADDR'] ?? '';

    $db = get_db();
    $db->prepare('INSERT INTO remember_tokens (user_id, token_hash, expires_at, user_agent, ip) VALUES (?, ?, ?, ?, ?)')
       ->execute([$user_id, $hash, $expires, $ua, $ip]);
    _send_remember_cookie((int)$db->lastInsertId(), $raw);
}

/** Hand the browser its remember-me cookie: the token row's id, a colon, the secret. */
function _send_remember_cookie(int $row_id, string $raw): void {
    setcookie(remember_cookie_name(), $row_id . ':' . $raw, [
        'expires'  => time() + REMEMBER_LIFETIME,
        'path'     => '/',
        'secure'   => _is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[remember_cookie_name()] = $row_id . ':' . $raw;
    _clear_legacy_remember_cookie();
}

/** One remember-me token row, read and finished (see "Reads before writes" in CLAUDE.md). */
function _remember_row(int $id) {
    $stmt = get_db()->prepare('SELECT id, user_id, token_hash, prev_hash, prev_next, expires_at FROM remember_tokens WHERE id = ?');
    $stmt->execute([$id]);
    return db_one($stmt);
}

/**
 * The key that seals a new remember-me secret for the holder of the one it
 * replaces. It comes from the old secret itself, which the server never keeps:
 * the table holds only sha256(secret), and that hash cannot be turned into
 * this key. So the sealed value in remember_tokens.prev_next opens for a
 * browser that still presents the old cookie and for nobody who has only read
 * the database.
 */
function _remember_seal_key(string $old_raw): string {
    return hash_hkdf('sha256', $old_raw, 32, 'gamenight remember-me handover');
}

function _remember_seal(string $new_raw, string $old_raw): string {
    $nonce = random_bytes(12);
    $tag   = '';
    $ct    = openssl_encrypt($new_raw, 'aes-256-gcm', _remember_seal_key($old_raw), OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    return $ct === false ? '' : bin2hex($nonce . $tag . $ct);
}

/** The secret sealed by _remember_seal(), or null when $old_raw is not the one it was sealed for. */
function _remember_unseal(string $sealed, string $old_raw): ?string {
    if ($sealed === '' || strlen($sealed) % 2 !== 0 || !ctype_xdigit($sealed)) return null;
    $bin = hex2bin($sealed);
    if (strlen($bin) <= 28) return null;
    $pt = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', _remember_seal_key($old_raw), OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16));
    return ($pt === false || $pt === '') ? null : $pt;
}

/**
 * Sign a browser back in from its remember-me cookie, and give it a new one.
 *
 * The secret changes on every use, so a copied cookie stops working once the
 * real browser has moved on. It is changed IN PLACE, in one UPDATE that names
 * the secret it expects to find: of several requests that arrive together
 * with the same cookie, exactly one changes it.
 *
 * The secret that was replaced is not dead yet. It stays good until the new
 * one is used, and a request that presents it is signed in and handed that
 * same new cookie again (kept sealed in prev_next, see _remember_seal_key()).
 * Two things depend on that:
 *
 *  - A page left open on a device that went to sleep sends its refresh, its
 *    clock poll and its notification count in the same instant when the
 *    device wakes, all with the old cookie and no session. Until v1.49.2 the
 *    first deleted the token and the rest were answered "signed out", with an
 *    instruction to drop the cookie that could land last and leave the
 *    browser with none.
 *  - The answer that carries the new cookie can fail to arrive (a reload, a
 *    closed tab, a dropped connection). The browser then still holds the old
 *    one, and its next visit, a second or a week later, gets the new one.
 *
 * Every answer to the old secret carries the same value, so it does not
 * matter which of them the browser hears last. Once the new secret has been
 * presented, the one before it is gone for good.
 */
function consume_remember_cookie(): ?int {
    $cookie = remember_cookie_value();
    if ($cookie === '' || !str_contains($cookie, ':')) return null;

    [$id_part, $raw] = explode(':', $cookie, 2);
    $id = (int)$id_part;
    if ($id <= 0 || $raw === '') { clear_remember_cookie(); return null; }

    $db  = get_db();
    $row = _remember_row($id);
    if (!$row) { clear_remember_cookie(); return null; }

    // Expiry check
    if (strtotime($row['expires_at']) < time()) {
        $db->prepare('DELETE FROM remember_tokens WHERE id = ?')->execute([$id]);
        clear_remember_cookie();
        return null;
    }

    $hash = hash('sha256', $raw);

    // Constant-time compare with the current secret.
    if (hash_equals((string)$row['token_hash'], $hash)) {
        $new = bin2hex(random_bytes(32));
        $upd = $db->prepare('UPDATE remember_tokens
                                SET token_hash = ?, prev_hash = ?, prev_next = ?, expires_at = ?,
                                    last_used_at = CURRENT_TIMESTAMP, user_agent = ?, ip = ?
                              WHERE id = ? AND token_hash = ?');
        $upd->execute([
            hash('sha256', $new), $hash, _remember_seal($new, $raw),
            date('Y-m-d H:i:s', time() + REMEMBER_LIFETIME),
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255), $_SERVER['REMOTE_ADDR'] ?? '',
            $id, $hash,
        ]);
        if ($upd->rowCount() === 1) {
            _send_remember_cookie($id, $new);
            return (int)$row['user_id'];
        }
        // Another request with this same cookie changed the secret between our
        // read and our save. Look again: ours is now the replaced one.
        $row = _remember_row($id);
        if (!$row) { clear_remember_cookie(); return null; }
    }

    // The secret this row held before its current one, whose successor has not
    // been used yet: signed in, and handed that successor.
    if (is_string($row['prev_hash']) && $row['prev_hash'] !== '' && hash_equals($row['prev_hash'], $hash)) {
        $next = _remember_unseal((string)($row['prev_next'] ?? ''), $raw);
        if ($next !== null && hash_equals((string)$row['token_hash'], hash('sha256', $next))) {
            _send_remember_cookie($id, $next);
        }
        return (int)$row['user_id'];
    }

    // No match on a sequential, guessable row id. Do NOT delete the row here:
    // an unauthenticated attacker could otherwise force-log-out any "remember
    // me" user by iterating ids with a bogus secret. Just clear this client's
    // cookie; the row goes only at sign-out, a password change or expiry.
    clear_remember_cookie();
    return null;
}

function clear_remember_cookie(): void {
    // Clear ONLY the client cookie. Do not delete the DB token by the cookie's id
    // here: this also runs on unauthenticated paths (an invalid/mismatched cookie),
    // and the row id is a guessable sequential integer, so deleting on it alone
    // would let anyone force-log-out arbitrary "remember me" users. Server-side
    // token invalidation happens where the actor is authenticated — logout() below
    // and the password/profile-change flows (each scoped by user_id).
    setcookie(remember_cookie_name(), '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'secure'   => _is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    unset($_COOKIE[remember_cookie_name()]);
    _clear_legacy_remember_cookie();
}

/** On HTTPS, expire the pre-__Host- remember cookie if the browser still has it. */
function _clear_legacy_remember_cookie(): void {
    if (!_is_https() || !isset($_COOKIE[REMEMBER_COOKIE]) || headers_sent()) return;
    setcookie(REMEMBER_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    unset($_COOKIE[REMEMBER_COOKIE]);
}

/**
 * Act as a user for the rest of THIS request, without a session.
 *
 * The personal API authenticates a person by token (api/_auth.php). To run a
 * game it drives the check-in console's own endpoint in-process (see
 * gn_legacy_bridge() in svc/game.php), and that endpoint asks current_user()
 * who is calling and csrf_verify() whether the form was ours. Called with a
 * users row this makes both answer for that person; called with null it stops.
 * Called with no argument it only reports.
 *
 * The value lives in a static inside this function. Nothing a browser sends
 * can reach it: it is set by code that has already checked a token, and only
 * for the request that code is serving.
 */
function gn_act_as(?array $user = null): ?array {
    static $acting = null;
    if (func_num_args() > 0) $acting = $user;
    return $acting;
}

function current_user(): ?array {
    // A token-authenticated API request acting as its owner (see gn_act_as()).
    if (($acting = gn_act_as()) !== null) return $acting;
    session_start_safe();
    $id = $_SESSION['user_id'] ?? null;

    // No active session — try to restore via "Remember me" cookie.
    if ($id === null) {
        $remembered = consume_remember_cookie();
        if ($remembered !== null) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $remembered;
            $_SESSION['session_epoch'] = user_session_epoch($remembered);
            $id = $remembered;
        }
    }
    if ($id === null) return null;

    $stmt = get_db()->prepare('SELECT id, username, email, role, last_login, must_change_password, my_events_past_days, my_events_future_days, timezone, last_poker_default, mfa_enabled, mfa_method, mfa_offer_dismissed, avatar_path, beta_timer, push_prompt_dismissed, session_epoch, pending_email, theme FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch() ?: null;
    $stmt->closeCursor();
    // A password change or reset bumps users.session_epoch; a session still
    // carrying the old value (or none, from before the column existed) is
    // signed out here, on its next request, whatever device it is on.
    if ($row && (int)($_SESSION['session_epoch'] ?? 0) !== (int)($row['session_epoch'] ?? 0)) {
        unset($_SESSION['user_id'], $_SESSION['session_epoch']);
        $_SESSION['signed_out_notice'] = 'You were signed out on every device because the password changed. Sign in again.';
        return null;
    }
    // Personal timezone overrides the site default (which was set in get_db()).
    // Cron / webhooks / API endpoints don't call current_user(), so they keep site tz.
    if ($row && !empty($row['timezone']) && in_array($row['timezone'], DateTimeZone::listIdentifiers(), true)) {
        date_default_timezone_set($row['timezone']);
    }
    return $row;
}

/**
 * Where a signed-out visitor to this request is sent: the sign-in page,
 * carrying the page they asked for so that signing in returns them to it.
 * Without it a texted or emailed link to a chat, a ticket or a league ended
 * on the home page, and the thing the message was about was never opened.
 *
 * Only a page somebody navigated to is carried. Never a POST, never a data
 * endpoint (*_dl.php) and never a request made by script: signing in would
 * then land the browser on a JSON answer. login.php checks the value again
 * with safe_local_path() before following it.
 */
function login_url_for_request(): string {
    $plain = '/login.php';
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) return $plain;
    $uri = safe_local_path((string)($_SERVER['REQUEST_URI'] ?? ''), '');
    if ($uri === '') return $plain;
    $path = (string)strtok($uri, '?');
    if (in_array($path, ['/', '/index.php', '/login.php', '/logout.php'], true)) return $plain;
    if (str_ends_with($path, '_dl.php')) return $plain;
    if (request_made_by_script()) return $plain;
    return $plain . '?redirect=' . urlencode($uri);
}

/**
 * True when this request was made by script (a fetch, an XMLHttpRequest, an
 * image) and not by somebody navigating. A browser says how a request was
 * made in Sec-Fetch-Mode; the older X-Requested-With is what the site's own
 * scripts send. Such a request is not a page to come back to, and its caller
 * expects an answer it can read, not the sign-in page.
 */
function request_made_by_script(): bool {
    $mode = (string)($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '');
    if ($mode !== '' && $mode !== 'navigate') return true;
    return strcasecmp((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''), 'XMLHttpRequest') === 0;
}

function require_login(): array {
    $user = current_user();
    if ($user === null) {
        header('Location: ' . login_url_for_request());
        exit;
    }
    // Force password change before accessing anything else
    if (!empty($user['must_change_password'])) {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if (!str_starts_with($uri, '/settings.php') && !str_starts_with($uri, '/logout.php')) {
            header('Location: /settings.php?must_change=1');
            exit;
        }
    }
    return $user;
}

/**
 * Throttle MFA-code resends to at most 3 per user per 15 minutes, so someone who
 * knows a victim's password can't spam their phone (SMS toll / flooding) via the
 * resend links on the login and MFA-setup screens. Call before send_mfa_sms_code
 * in a resend path; returns true when the cap is hit (skip the send).
 */
/**
 * True when an account's second-factor screen is locked: 8 wrong codes in 15
 * minutes, or 30 in a day (v1.37.0; before, the 15-minute window alone allowed
 * about 768 guesses a day at a 6-digit code). Reaching the daily cap tells the
 * admins and the account's owner, once a day: a stranger at that screen knows
 * the password.
 */
const MFA_FAILS_PER_15MIN = 8;
const MFA_FAILS_PER_DAY   = 30;
function mfa_failures_locked(int $uid): bool {
    $db = get_db();
    $s = $db->prepare("SELECT SUM(created_at > datetime('now', '-15 minutes')), COUNT(*) FROM activity_log
                       WHERE action = ? AND created_at > datetime('now', '-1 day')");
    $s->execute(['failed_mfa: ' . $uid]);
    [$recent, $day] = array_map('intval', $s->fetch(PDO::FETCH_NUM) ?: [0, 0]);
    $s->closeCursor();
    if ($day >= MFA_FAILS_PER_DAY) {
        $told = $db->prepare("SELECT 1 FROM activity_log WHERE user_id = ? AND action = 'mfa_daily_lock' AND created_at > datetime('now', '-1 day') LIMIT 1");
        $told->execute([$uid]);
        if (!db_val($told)) {
            db_log_activity($uid, 'mfa_daily_lock', 'warning');
            security_alert('mfa_lock', 'account ' . $uid);
            send_account_notice($uid, 'Your sign-in code was guessed at',
                'Someone signed in with your password and then entered a wrong sign-in code ' . MFA_FAILS_PER_DAY . ' times today, so the code screen is locked for the rest of the day. '
                . 'Whoever it was knows your password: change it now.');
        }
        return true;
    }
    return $recent >= MFA_FAILS_PER_15MIN;
}

function mfa_sms_resend_rate_limited(int $uid): bool {
    if ($uid <= 0) return false;
    $db = get_db();
    $stmt = $db->prepare("SELECT COUNT(*) FROM activity_log WHERE user_id = ? AND action = 'mfa_sms_resend' AND created_at > datetime('now', '-15 minutes')");
    $stmt->execute([$uid]);
    return (int)$stmt->fetchColumn() >= 3;
}

// ── Security alerts (v1.19.9) ───────────────────────────────────────────────
// Every abuse guard leaves a row in the activity log; this tells the admins as
// it happens. kind => [the activity_log pattern counted for "N in the last
// hour", a title, a sentence with %d (the count) and %s (the plural s)].
const SECURITY_ALERT_KINDS = [
    'honeypot'     => ['register_honeypot',                  'Honeypot hit',           '%d sign-up post%s filled the honeypot field'],
    'noscript'     => ['register_noscript',                  'Scripted sign-up',       '%d sign-up post%s came from a client that never ran the page'],
    'signup_burst' => ['register_attempt%',                  'Sign-up burst',          '%d sign-up post%s from {ips} address{es}'],
    'signup_limit' => ['register_rate_limited',              'Sign-up limit hit',      '%d sign-up%s refused by the hourly per-address limit'],
    'resend_limit' => ['resend_rate_limited',                'Resend limit hit',       '%d resend-verification request%s refused by the hourly per-address limit'],
    'verify_cap'   => ['verification % withheld: too many%', 'Verification cap hit',   'verification mail or codes withheld %d time%s by the per-account cap'],
    'suppressed'   => ['register_suppressed%',               'Opted-out address used', '%d sign-up%s used an address that asked for no sign-up mail'],
    'login_lock'   => ['login_locked%',                      'Sign-in locked',         'sign-in locked %d time%s after repeated failed attempts'],
    'mfa_lock'     => ['mfa_daily_lock',                     'Sign-in code guessed',   'the sign-in code screen locked for the day %d time%s after 30 wrong codes (the password was right)'],
];

/**
 * Tell the admins that an abuse guard fired: the sign-up honeypot, the sign-up
 * and resend-verification limits, the per-account caps on verification mail and
 * codes, a sign-up on an address that opted out, the sign-in lock. At most one
 * message per kind per hour (the 2026-11-06 scan posted 70 requests in seven
 * seconds; one text about it is wanted, not seventy), saying how many hits the
 * hour had and the latest address. Off with the Security alerts switch in
 * Admin → Settings → General.
 *
 * Delivery: the alert phone named there gets one text (an operator channel, so
 * it waits on neither the master notification switch nor the opt-out footer);
 * without one, every admin is notified the way their Preferred Contact says.
 * Admins get the in-app inbox row and a browser push either way. This runs
 * inside sign-up and login requests, so nothing in it may reach the visitor.
 */
function security_alert(string $kind, string $detail = ''): void {
    try {
        if (!isset(SECURITY_ALERT_KINDS[$kind]) || get_setting('security_alerts', '1') !== '1') return;
        $db = get_db();
        [$pattern, $title, $tpl] = SECURITY_ALERT_KINDS[$kind];
        $q = $db->prepare("SELECT COUNT(*) FROM activity_log WHERE action LIKE ? AND created_at >= datetime('now', '-1 hour')");
        $q->execute(['security_alert: ' . $kind . '%']);
        $already = (int)$q->fetchColumn();
        $q->closeCursor();
        if ($already > 0) return;
        $q->execute([$pattern]);
        $n = max(1, (int)$q->fetchColumn());
        $q->closeCursor();
        // A kind whose sentence carries {ips} also says how many addresses the
        // hour's hits came from (the burst alarm: one address is a clumsy script,
        // six is the 2026-11-10 bot rotating through a hosting range).
        if (strpos($tpl, '{ips}') !== false) {
            $q2 = $db->prepare("SELECT COUNT(DISTINCT ip) FROM activity_log WHERE action LIKE ? AND created_at >= datetime('now', '-1 hour')");
            $q2->execute([$pattern]);
            $ips = max(1, (int)$q2->fetchColumn());
            $q2->closeCursor();
            $tpl = str_replace(['{ips}', '{es}'], [(string)$ips, $ips === 1 ? '' : 'es'], $tpl);
        }
        // The alert is itself a log row, written before sending so a second
        // hit arriving meanwhile sees it and stays quiet.
        db_log_anon_activity("security_alert: $kind", 'warning');
        $rowId = (int)$db->lastInsertId();

        $site  = get_setting('site_name', 'Game Night');
        $text  = sprintf($tpl, $n, $n === 1 ? '' : 's') . ' in the last hour, latest from ' . get_client_ip() . ($detail !== '' ? " ($detail)" : '') . '.';
        $url   = get_site_url() . '/admin_settings.php?tab=logs';
        $sms   = "$site security: $text $url";
        $html  = '<p>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE) . '</p>'
               . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE) . '">Open the activity log</a></p>';
        $phone = trim((string)get_setting('security_alert_phone', ''));

        require_once __DIR__ . '/_notifications.php';
        $admins = $db->query("SELECT id FROM users WHERE role = 'admin'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($admins as $aid) {
            notify_user_direct($db, (int)$aid, 'security_alert', "$site security: $title", $text,
                               '/admin_settings.php?tab=logs', $sms, $html, $phone === '');
        }
        $via = 'notified ' . count($admins) . ' admin' . (count($admins) === 1 ? '' : 's');
        if ($phone !== '') {
            require_once __DIR__ . '/sms.php';
            $err = send_sms($phone, $sms, false);
            $via = $err === null ? 'texted ***' . substr(preg_replace('/\D/', '', $phone), -4) : 'text failed: ' . $err;
        }
        $db->prepare('UPDATE activity_log SET action = ? WHERE id = ?')->execute(["security_alert: $kind ($via)", $rowId]);
    } catch (Throwable $e) {
        error_log("GameNight security alert ($kind) failed: " . $e->getMessage());
    }
}

const SIGNUP_BURST_PER_HOUR_DEFAULT = 10;

/**
 * The sign-up burst alarm (v1.21.3). Every guard above fires on one post or one
 * address; the 2026-11-10 bot tripped none of them by rotating six addresses at
 * one post each every ten minutes. This counts sign-up posts across every
 * address over the last hour and raises the "Sign-up burst" alert once the
 * count reaches the setting signup_burst_per_hour (Admin → Settings → General;
 * 0 turns it off). Called from register.php right after the post is logged, so
 * refused posts count too; security_alert() keeps it to one message per hour.
 */
function signup_burst_alarm(): void {
    try {
        $cap = (int)get_setting('signup_burst_per_hour', (string)SIGNUP_BURST_PER_HOUR_DEFAULT);
        if ($cap <= 0) return;
        $q = get_db()->query("SELECT COUNT(*) FROM activity_log WHERE action LIKE 'register_attempt%' AND created_at >= datetime('now', '-1 hour')");
        $n = (int)$q->fetchColumn();
        $q->closeCursor();
        if ($n >= $cap) security_alert('signup_burst');
    } catch (Throwable $e) {
        error_log('GameNight sign-up burst alarm failed: ' . $e->getMessage());
    }
}

function login_rate_limited(): bool {
    $ip = function_exists('get_client_ip') ? get_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '');
    $db = get_db();
    $stmt = $db->prepare("SELECT COUNT(*) FROM activity_log WHERE ip = ? AND action LIKE 'failed_login:%' AND created_at > datetime('now', '-15 minutes')");
    $stmt->execute([$ip]);
    return (int)$stmt->fetchColumn() >= 5;
}

/**
 * Per-identifier login rate limit: caps failed logins against a specific email /
 * username / phone across ALL IPs over the last hour. Blocks distributed
 * credential-stuffing attacks against a known user when the IP cap is bypassed
 * by rotating source IPs. Identifier is normalized (lowercased) so case
 * variations share the same counter.
 */
/**
 * The key failed sign-ins are counted under (v1.37.0): the account itself when
 * the identifier names one, so its email, username and a phone typed any way
 * share one count; otherwise the typed string, lowercased.
 */
function login_identifier_key(string $identifier, ?array $row): string {
    return $row ? 'user#' . (int)$row['id'] : strtolower(trim($identifier));
}

// A valid bcrypt hash of a random string nobody knows: compared against when
// there is no account, or the account has no password, so every failed
// sign-in costs the same one bcrypt check (v1.37.0).
const LOGIN_DUMMY_HASH = '$2y$12$j0G7oQVBUOf5O9N.pF8GkewyxZvKg65TgRkGMuuQliGzu4d3nxvUK';

function login_rate_limited_for_identifier(string $identifier): bool {
    $norm = strtolower(trim($identifier));
    if ($norm === '') return false;
    $cap  = defined('MAX_LOGIN_FAILURES_PER_USER_PER_HOUR') ? MAX_LOGIN_FAILURES_PER_USER_PER_HOUR : 5;
    $db   = get_db();
    $stmt = $db->prepare("SELECT COUNT(*) FROM activity_log WHERE action = ? AND created_at > datetime('now', '-1 hour')");
    $stmt->execute(['failed_login: ' . $norm]);
    return (int)$stmt->fetchColumn() >= $cap;
}

/**
 * Look up a user by an identifier that could be an email, a username, or a phone number.
 * Order: email (if it looks like an email) → username → phone (normalized).
 * Returns the user row or null.
 */
function find_user_by_identifier(string $identifier): ?array {
    $id = trim($identifier);
    if ($id === '') return null;
    $db = get_db();

    // Email path (contains '@')
    if (strpos($id, '@') !== false) {
        $s = $db->prepare('SELECT * FROM users WHERE LOWER(email) = LOWER(?)');
        $s->execute([$id]);
        $row = $s->fetch();
        $s->closeCursor();
        if ($row) return $row;
    }

    // Username path: allowed username charset is [a-zA-Z0-9_], so if the identifier matches
    // that shape, try it before phone to avoid normalize_phone stripping punctuation.
    if (preg_match('/^[a-zA-Z0-9_]{3,30}$/', $id)) {
        $s = $db->prepare('SELECT * FROM users WHERE LOWER(username) = LOWER(?)');
        $s->execute([$id]);
        $row = $s->fetch();
        $s->closeCursor();
        if ($row) return $row;
    }

    // Phone path: normalize (strips formatting) and exact-match against stored phone.
    $normalized = normalize_phone($id);
    $digits     = preg_replace('/\D/', '', $normalized);
    if ($digits !== '' && strlen($digits) >= 7 && strlen($digits) <= 15) {
        $s = $db->prepare('SELECT * FROM users WHERE phone = ?');
        $s->execute([$normalized]);
        $row = $s->fetch();
        $s->closeCursor();
        if ($row) return $row;
    }

    return null;
}

function attempt_login(string $identifier, string $password): bool|string {
    // Brute force protection: per-IP (15 min) AND per-identifier (1 hour).
    // Per-IP stops one machine from cycling through passwords quickly.
    // Per-identifier stops a botnet from attacking a single known user.
    // The account is looked up first so the per-account count is the account's,
    // however it was typed (v1.37.0); before, "Dave", "dave@x.com" and the phone
    // in three formats were five separate allowances.
    $row = find_user_by_identifier($identifier);
    $key = login_identifier_key($identifier, $row);
    if (login_rate_limited() || (login_rate_limited_for_identifier($key) && !($row && is_known_device((int)$row['id'])))) {
        return 'rate_limited';
    }

    // Constant-time guard against username enumeration: always perform exactly one
    // bcrypt operation whether or not the account exists. A real user gets a
    // password_verify; a missing user gets an equivalent password_hash at the same
    // default cost, whose result is discarded. (The previous hardcoded dummy hash
    // was malformed — 59 chars, algo "unknown" — so password_verify short-circuited
    // and leaked a ~4x timing difference that revealed which identifiers exist.)
    // One bcrypt comparison on every path (v1.37.0): an account with no password
    // (made at the door) used to fail in no time, and hashing the attempt for an
    // unknown name threw on a NUL byte, so the answer told the cases apart.
    $pw_hash = $row ? (string)($row['password_hash'] ?? '') : '';
    if ($pw_hash !== '') {
        $authed = password_verify($password, $pw_hash);
    } else {
        password_verify($password, LOGIN_DUMMY_HASH);   // burn equivalent time, discard
        $authed = false;
    }
    if (!$authed) {
        $id = strtolower(trim($identifier));
        db_log_anon_activity('failed_login: ' . $key, 'critical');
        // The failure that reaches the cap locks sign-in from this address for
        // 15 minutes (login_rate_limited()) or for this identifier for an hour;
        // later attempts are turned away above before reaching this point, so
        // the lock is logged once and the admins told once (v1.19.9).
        if (login_rate_limited() || login_rate_limited_for_identifier($key)) {
            $shown = strpos($id, '@') !== false ? email_masked($id)
                   : (preg_match('/^\+?[\d\s().-]{6,}$/', $id) ? '***' . substr(preg_replace('/\D/', '', $id), -4) : substr($id, 0, 1) . '***');
            db_log_anon_activity('login_locked: ' . $shown, 'warning');
            security_alert('login_lock', 'identifier ' . $shown);
            // The owner hears about it once, when the per-account lock trips.
            if ($row && login_rate_limited_for_identifier($key)) {
                send_account_notice((int)$row['id'], 'Sign-in to your account was paused',
                    'Someone typed the wrong password for your account five times in the last hour, so signing in to it is paused for an hour. '
                    . 'Any phone or computer you have signed in from before can still sign in. If this was not you, nothing is needed, but you may want to change your password.');
            }
        }
        return false;
    }
    // Verification gate keys off whichever channel this user signed up with.
    $method = $row['verification_method'] ?? 'email';
    if ($method === 'email' && !(int)($row['email_verified'] ?? 0)) {
        return 'unverified';
    }
    if (in_array($method, ['sms', 'whatsapp'], true) && !(int)($row['phone_verified'] ?? 0)) {
        return 'unverified';
    }

    // MFA gate: when a second factor is enabled, password success is NOT a full
    // login. Stash the pending user + method and defer to the code step on
    // login.php, which finalizes via complete_login() once the code or
    // a recovery code checks out. The "remember me" device-token path bypasses
    // this entirely (consume_remember_cookie sets user_id directly).
    if ((int)($row['mfa_enabled'] ?? 0) === 1) {
        session_start_safe();
        $_SESSION['mfa_user_id'] = (int)$row['id'];
        $_SESSION['mfa_method']  = $row['mfa_method'] ?: 'totp';
        return 'mfa_required';
    }

    complete_login((int)$row['id']);
    return true;
}

/**
 * Finalize a login once all factors have passed: regenerate the session,
 * mark the user logged in, bump last_login, and audit-log it. Shared by the
 * no-MFA password path (attempt_login) and the post-challenge path
 * (the code step on login.php). The caller is responsible for issuing a "remember me"
 * token if desired.
 */
function complete_login(int $user_id): void {
    session_start_safe();
    session_regenerate_id(true);
    // The signed-in session mints its own CSRF token: the one handed to the
    // anonymous session must not carry over into it.
    unset($_SESSION['csrf_token'], $_SESSION['signed_out_notice']);
    $_SESSION['user_id'] = $user_id;
    $_SESSION['session_epoch'] = user_session_epoch($user_id);
    get_db()->prepare('UPDATE users SET last_login = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$user_id]);
    db_log_activity($user_id, 'login');
    set_known_device_cookie($user_id);
}

// ── Devices that have signed in before (v1.37.0) ────────────────────────────
// Five wrong passwords lock an account's sign-in for an hour, and anyone can
// type them, so the lock could keep the owner out. A device that has signed
// in to the account carries a signed cookie, and the per-account lock does
// not apply to it (the per-address lock still does). The signature covers the
// account's session epoch, so a password change retires every such cookie.
function known_device_cookie_name(): string { return _is_https() ? '__Host-gn_kd' : 'gn_kd'; }

function known_device_sig(int $user_id): string {
    return hash_hmac('sha256', 'known-device:' . $user_id . ':' . user_session_epoch($user_id), APP_SECRET);
}

function set_known_device_cookie(int $user_id): void {
    if (headers_sent()) return;
    setcookie(known_device_cookie_name(), $user_id . '.' . known_device_sig($user_id), [
        'expires' => time() + 365 * 86400, 'path' => '/', 'secure' => _is_https(), 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

function is_known_device(int $user_id): bool {
    $v = (string)($_COOKIE[known_device_cookie_name()] ?? '');
    $dot = strpos($v, '.');
    if ($dot === false || (int)substr($v, 0, $dot) !== $user_id) return false;
    return hash_equals(known_device_sig($user_id), substr($v, $dot + 1));
}

function logout(): void {
    session_start_safe();
    $id = $_SESSION['user_id'] ?? null;
    if ($id) {
        db_log_activity($id, 'logout');
        // Invalidate this device's remember-me token server-side. Scoped by
        // user_id so a manipulated cookie id can only ever remove the current
        // (authenticated) user's own token — never someone else's.
        $cookie = remember_cookie_value();
        if ($cookie !== '' && str_contains($cookie, ':')) {
            $tid = (int)explode(':', $cookie, 2)[0];
            if ($tid > 0) {
                try { get_db()->prepare('DELETE FROM remember_tokens WHERE id = ? AND user_id = ?')->execute([$tid, $id]); } catch (Exception $e) {}
            }
        }
    }
    clear_remember_cookie();
    $_SESSION = [];
    session_destroy();
}

/** The account's current session epoch (0 for a row from before the column). */
function user_session_epoch(int $user_id): int {
    $s = get_db()->prepare('SELECT session_epoch FROM users WHERE id = ?');
    $s->execute([$user_id]);
    return (int)($s->fetchColumn() ?: 0);
}

/**
 * End every session of an account: bump its epoch (current_user() signs out
 * any session still carrying the old value on its next request) and purge its
 * remember-me tokens. With $keep_current the caller's own session takes the
 * new epoch, so the person who just changed their password stays signed in.
 */
function invalidate_other_sessions(int $user_id, bool $keep_current = false): void {
    $db = get_db();
    $db->prepare('UPDATE users SET session_epoch = session_epoch + 1 WHERE id = ?')->execute([$user_id]);
    try { $db->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$user_id]); } catch (Exception $e) {}
    // Personal API tokens are sessions that happen to live in another program:
    // a password change or "sign out everywhere" ends them too.
    try { $db->prepare('DELETE FROM api_tokens WHERE user_id = ?')->execute([$user_id]); } catch (Exception $e) {}
    // Every way back into the account that the old password's holder could
    // have set up ends too (v1.37.0): a pending email change (and its link),
    // any other unused verification or reset link, and a connected app's
    // sign-in code not yet redeemed. Otherwise whoever changed the email or
    // started a connection before the password changed could finish it after.
    try { $db->prepare('UPDATE users SET pending_email = NULL WHERE id = ?')->execute([$user_id]); } catch (Exception $e) {}
    try { $db->prepare('UPDATE email_verifications SET used = 1 WHERE user_id = ? AND used = 0')->execute([$user_id]); } catch (Exception $e) {}
    try { $db->prepare('UPDATE password_resets SET used = 1 WHERE user_id = ? AND used = 0')->execute([$user_id]); } catch (Exception $e) {}
    try { $db->prepare('DELETE FROM oauth_codes WHERE user_id = ? AND used_at IS NULL')->execute([$user_id]); } catch (Exception $e) {}
    // A paired DealerButton is a way in too, if a read-only one (v1.45.2):
    // one paired from a borrowed session would otherwise go on reading the
    // host's clock after the password changed. Marked removed rather than
    // deleted, so the button is answered 401 "revoked" and shows its pairing
    // screen; a pairing claimed but not yet collected ends with it, because
    // button_collect() hands a token only to a row that is not removed.
    try { $db->prepare("UPDATE button_devices SET revoked_at = datetime('now') WHERE user_id = ? AND revoked_at IS NULL")->execute([$user_id]); } catch (Exception $e) {}
    if ($keep_current) {
        session_start_safe();
        $_SESSION['session_epoch'] = user_session_epoch($user_id);
        set_known_device_cookie($user_id);   // its signature covers the epoch just bumped
    }
}

function csrf_token(): string {
    session_start_safe();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}


/**
 * The one username rule. Registration, the API and the self-service profile
 * editor must agree: authorization joins events to people by username string
 * (see can_manage_event() / event_visibility_sql() in db.php), so a username
 * that can contain spaces, an @, or a colon can be pointed at an invite row
 * belonging to someone else. settings.php used to check only non-emptiness,
 * which is how "pending:12" and "someone@example.com" became claimable.
 */
function username_format_error(string $username): ?string {
    if (!preg_match('/^[a-zA-Z0-9_]{3,30}$/', $username)) {
        return 'Username must be 3-30 characters (letters, numbers, underscores).';
    }
    return null;
}

/**
 * Register a new user. Returns null on success or an error string on failure.
 * New users are created with email_verified=0 and must verify before logging in.
 * $verify_method: 'email' (default), 'sms', or 'whatsapp'
 */
function register_user(string $username, string $email, string $password, string $phone = '', string $verify_method = 'email', string $timezone = ''): ?string {
    $username = trim($username);
    $email    = strtolower(trim($email));
    $phone    = $phone !== '' ? normalize_phone(trim($phone)) : '';
    $verify_method = in_array($verify_method, ['email', 'sms', 'whatsapp'], true) ? $verify_method : 'email';

    if ($username === '' || $password === '') {
        return 'Username and password are required.';
    }
    if ($err = username_format_error($username)) {
        return $err;
    }
    if (strlen($password) < MIN_PASSWORD_LENGTH) {
        return 'Password must be at least ' . MIN_PASSWORD_LENGTH . ' characters.';
    }
    // At least one contact channel required.
    if ($email === '' && $phone === '') {
        return 'Enter an email address or phone number.';
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'Invalid email address.';
    }
    // Phone validation: accept any format the user typed, but after digit extraction it must be 7–15 digits.
    // normalize_phone() formats US 10-digit numbers as "XXX-XXX-XXXX"; for international we keep the raw value.
    if ($phone !== '') {
        $__digits = preg_replace('/\D/', '', $phone);
        if (strlen($__digits) < 7 || strlen($__digits) > 15) {
            return 'Invalid phone number.';
        }
    }

    // Derive the verify method from what they supplied, overriding the form value if needed.
    if ($email === '' && $phone !== '') {
        // Phone-only signup: SMS unless the user explicitly chose WhatsApp at signup.
        $verify_method = $verify_method === 'whatsapp' ? 'whatsapp' : 'sms';
    } elseif ($email !== '' && $phone === '') {
        $verify_method = 'email';
    }

    $db = get_db();

    // Check email/phone uniqueness. Do NOT confirm to the caller that a contact
    // is already registered — that would let anyone probe which emails/phones
    // have accounts. Return a sentinel the page treats as success (showing the
    // same "verification pending" screen) while creating nothing. (Username
    // collisions below still return a plain message: the user must be told to
    // pick another handle, and usernames are already visible to league members.)
    // The username is checked FIRST (v1.37.0). Checked after the address, a taken
    // username paired with an address answered "does this address have an
    // account?": the sentinel's success screen for a registered one, the
    // "username taken" message for a free one.
    $stmt = $db->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?)');
    $stmt->execute([$username]);
    if (db_one($stmt)) {
        return 'That username is already taken.';
    }
    if ($email !== '') {
        $stmt = $db->prepare('SELECT id FROM users WHERE LOWER(email) = ?');
        $stmt->execute([$email]);
        if (db_one($stmt)) {
            return REGISTER_EXISTS_SENTINEL;
        }
    }
    // An address that used the stop link in a verification email (email_suppressions,
    // v1.19.8) gets the same answer as a registered one: nothing created, nothing sent.
    if ($email !== '' && email_suppressed($email)) {
        db_log_anon_activity('register_suppressed: ' . email_masked($email) . ' opted out of sign-up mail', 'warning');
        security_alert('suppressed', email_masked($email));
        return REGISTER_EXISTS_SENTINEL;
    }
    if ($phone !== '') {
        $stmt = $db->prepare('SELECT id FROM users WHERE phone = ?');
        $stmt->execute([$phone]);
        if (db_one($stmt)) {
            return REGISTER_EXISTS_SENTINEL;
        }
    }

    // Text is the default channel whenever a phone number is given, even alongside
    // an email address (WhatsApp when chosen at signup); email only when there is no
    // phone. The verification itself still goes by $verify_method.
    $preferred = $phone !== '' ? ($verify_method === 'whatsapp' ? 'whatsapp' : 'sms') : 'email';
    $hash = password_hash($password, PASSWORD_BCRYPT);
    try {
        $db->prepare('INSERT INTO users (username, password_hash, email, phone, role, email_verified, preferred_contact, verification_method, timezone) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)')
           ->execute([$username, $hash, $email !== '' ? $email : null, $phone !== '' ? $phone : null, 'user', $preferred, $verify_method, $timezone !== '' ? $timezone : null]);
    } catch (PDOException $e) {
        // Two sign-ups for the same name or address in the same second (a script
        // posting twice, 2026-11-06): both pass the checks above and the second
        // INSERT hits a unique index. That is the already-registered case, not a
        // crash: the first request made the account and sent the verification.
        if (stripos($e->getMessage(), 'UNIQUE constraint') !== false) {
            return REGISTER_EXISTS_SENTINEL;
        }
        throw $e;
    }

    $id = (int)$db->lastInsertId();
    db_log_activity($id, "registered (verify via $verify_method)");

    // Pending league and contact rows that carry this email or phone are claimed
    // only once the address is PROVEN: see claim_verified_contact(), called by
    // the verification pages. Until then anyone could have typed it (audit M6).

    // Send verification based on chosen method
    if ($verify_method === 'email') {
        send_verification_email($id, $email, $username);
    } else {
        send_verification_code($id, $phone, $verify_method);
    }

    return null;
}

/**
 * Send a 6-digit verification code via SMS or WhatsApp. Returns false, sending
 * nothing, once VERIFY_CODE_SENDS_PER_HOUR codes were issued to the account in
 * the last hour (phone_verifications rows, whatever their method): the resend
 * page's per-address limit does not stop a caller rotating addresses, and
 * every code is a paid message to a number the caller typed.
 */
const VERIFY_CODE_SENDS_PER_HOUR = 5;
function send_verification_code(int $user_id, string $phone, string $method): bool {
    $db   = get_db();
    $sent = $db->prepare("SELECT COUNT(*) FROM phone_verifications WHERE user_id = ? AND created_at >= datetime('now', '-1 hour')");
    $sent->execute([$user_id]);
    $issued = (int)$sent->fetchColumn();
    $sent->closeCursor();
    if ($issued >= VERIFY_CODE_SENDS_PER_HOUR) {
        db_log_activity($user_id, 'verification code withheld: too many sent to this account', 'warning');
        security_alert('verify_cap', 'account ' . $user_id);
        return false;
    }
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $hash = hash('sha256', $code);
    $exp  = date('Y-m-d H:i:s', strtotime('+10 minutes'));

    // Invalidate previous unused codes
    $db->prepare('UPDATE phone_verifications SET used=1 WHERE user_id=? AND used=0')->execute([$user_id]);
    $db->prepare('INSERT INTO phone_verifications (user_id, code_hash, method, expires_at) VALUES (?, ?, ?, ?)')
       ->execute([$user_id, $hash, $method, $exp]);

    $site = get_setting('site_name', 'Game Night');
    $msg  = "Your $site verification code is: $code\nThis code expires in 10 minutes.";

    require_once __DIR__ . '/sms.php';
    if ($method === 'whatsapp') {
        send_whatsapp($phone, $msg);
    } else {
        send_sms($phone, $msg);
    }
    return true;
}

/**
 * Verify a 6-digit code for a user. Returns 'ok', 'expired', 'incorrect', or 'exhausted'.
 */
function verify_code(int $user_id, string $code): string {
    $db = get_db();

    // Security: cap total attempts across all recent code rows so a user can't
    // burn through the 6-digit space by repeatedly resending (each resend
    // otherwise gave them a fresh 5-attempt budget). Sum attempts across the
    // last 24 hours and reject once over MAX_VERIFY_CODE_ATTEMPTS_PER_DAY.
    $cumCap  = defined('MAX_VERIFY_CODE_ATTEMPTS_PER_DAY') ? MAX_VERIFY_CODE_ATTEMPTS_PER_DAY : 20;
    $cumStmt = $db->prepare("SELECT COALESCE(SUM(attempts), 0) FROM phone_verifications WHERE user_id = ? AND created_at >= datetime('now', '-1 day')");
    $cumStmt->execute([$user_id]);
    if ((int)db_val($cumStmt) >= $cumCap) {
        return 'exhausted';
    }

    // Find the latest unused code for this user
    $stmt = $db->prepare('SELECT id, code_hash, expires_at, attempts FROM phone_verifications WHERE user_id=? AND used=0 ORDER BY id DESC LIMIT 1');
    $stmt->execute([$user_id]);
    $row = $stmt->fetch();
    $stmt->closeCursor();

    if (!$row) return 'expired';

    // Check expiry
    if (strtotime($row['expires_at']) < time()) {
        $db->prepare('UPDATE phone_verifications SET used=1 WHERE id=?')->execute([$row['id']]);
        return 'expired';
    }

    // Check attempt limit
    if ((int)$row['attempts'] >= 5) {
        $db->prepare('UPDATE phone_verifications SET used=1 WHERE id=?')->execute([$row['id']]);
        return 'exhausted';
    }

    // Increment attempts
    $db->prepare('UPDATE phone_verifications SET attempts = attempts + 1 WHERE id=?')->execute([$row['id']]);

    // Check code
    if (!hash_equals($row['code_hash'], hash('sha256', $code))) {
        return ((int)$row['attempts'] + 1 >= 5) ? 'exhausted' : 'incorrect';
    }

    // Success — mark code used and verify the user
    $db->prepare('UPDATE phone_verifications SET used=1 WHERE id=?')->execute([$row['id']]);
    $db->prepare('UPDATE users SET email_verified=1, phone_verified=1 WHERE id=?')->execute([$user_id]);
    // The phone is what was just proven; pending rows carrying it are claimed now.
    $pc = $db->prepare('SELECT phone FROM users WHERE id = ?'); $pc->execute([$user_id]);
    if ($pcPhone = db_val($pc)) claim_verified_contact($user_id, '', (string)$pcPhone);
    db_log_activity($user_id, 'phone verified');

    return 'ok';
}

// ── Multi-Factor Authentication helpers ──────────────────────────────────────
// SMS MFA reuses the phone_verifications table but tags rows with method='mfa'
// so they never collide with signup-verification codes, and verification here
// does NOT flip email_verified/phone_verified (those flags are already set for
// any MFA-enabled account — this is a login challenge, not account activation).

/**
 * Send a 6-digit MFA code by SMS, only to the account's VERIFIED phone. A
 * number changed on the profile has not been proven to belong to the account,
 * and texting the second factor there would hand it to whoever typed it.
 * Returns 'unverified', sending nothing, when users.phone_verified is 0 or
 * $phone is not the account's number (the login page then asks for a recovery
 * code); 'limited' once MFA_SMS_SENDS_PER_15MIN codes went out in the last 15
 * minutes (every send is counted here, in activity_log 'mfa_sms_send', so a
 * correct password alone cannot drive an SMS bill: the resend link's own
 * tighter gate, mfa_sms_resend_rate_limited(), sits on top); 'ok' otherwise.
 */
const MFA_SMS_SENDS_PER_15MIN = 5;
const PHONE_VERIFY_SENDS_PER_DAY = 20;

/**
 * True when this account has asked for too many phone verification texts:
 * 5 in 15 minutes or 20 in a day (v1.36.0). Each is a paid text, and Settings
 * sent one on every press.
 */
function phone_verify_send_limited(PDO $db, int $user_id): bool {
    $q = $db->prepare("SELECT
            SUM(CASE WHEN created_at > datetime('now', '-15 minutes') THEN 1 ELSE 0 END),
            COUNT(*)
        FROM activity_log WHERE user_id = ? AND action = 'phone_verify_send' AND created_at > datetime('now', '-1 day')");
    $q->execute([$user_id]);
    [$recent, $day] = array_map('intval', $q->fetch(PDO::FETCH_NUM) ?: [0, 0]);
    $q->closeCursor();
    return $recent >= MFA_SMS_SENDS_PER_15MIN || $day >= PHONE_VERIFY_SENDS_PER_DAY;
}
function send_mfa_sms_code(int $user_id, string $phone): string {
    $db   = get_db();
    $pv = $db->prepare('SELECT phone, phone_verified FROM users WHERE id = ?');
    $pv->execute([$user_id]);
    $acct = $pv->fetch();
    $pv->closeCursor();
    if (!$acct || (int)($acct['phone_verified'] ?? 0) !== 1 || (string)$acct['phone'] !== $phone) return 'unverified';
    $sent = $db->prepare("SELECT COUNT(*) FROM activity_log WHERE user_id = ? AND action = 'mfa_sms_send' AND created_at > datetime('now', '-15 minutes')");
    $sent->execute([$user_id]);
    if ((int)db_val($sent) >= MFA_SMS_SENDS_PER_15MIN) return 'limited';
    db_log_activity($user_id, 'mfa_sms_send');
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $hash = hash('sha256', $code);
    $exp  = date('Y-m-d H:i:s', strtotime('+10 minutes'));

    // Invalidate previous unused MFA codes for this user.
    $db->prepare("UPDATE phone_verifications SET used=1 WHERE user_id=? AND method='mfa' AND used=0")->execute([$user_id]);
    $db->prepare("INSERT INTO phone_verifications (user_id, code_hash, method, expires_at) VALUES (?, ?, 'mfa', ?)")
       ->execute([$user_id, $hash, $exp]);

    $site = get_setting('site_name', 'Game Night');
    $msg  = "Your $site login code is: $code\nThis code expires in 10 minutes.";

    require_once __DIR__ . '/sms.php';
    send_sms($phone, $msg);
    return 'ok';
}

/**
 * Verify a 6-digit MFA SMS code. Mirrors verify_code()'s rate-limit/expiry/
 * attempt logic (5 per code, MAX_VERIFY_CODE_ATTEMPTS_PER_DAY cumulative) but
 * only consults method='mfa' rows and has no account-activation side effects.
 * Returns 'ok', 'expired', 'incorrect', or 'exhausted'.
 */
function verify_mfa_sms_code(int $user_id, string $code): string {
    $db = get_db();

    $cumCap  = defined('MAX_VERIFY_CODE_ATTEMPTS_PER_DAY') ? MAX_VERIFY_CODE_ATTEMPTS_PER_DAY : 20;
    $cumStmt = $db->prepare("SELECT COALESCE(SUM(attempts), 0) FROM phone_verifications WHERE user_id = ? AND method='mfa' AND created_at >= datetime('now', '-1 day')");
    $cumStmt->execute([$user_id]);
    if ((int)db_val($cumStmt) >= $cumCap) {
        return 'exhausted';
    }

    $stmt = $db->prepare("SELECT id, code_hash, expires_at, attempts FROM phone_verifications WHERE user_id=? AND method='mfa' AND used=0 ORDER BY id DESC LIMIT 1");
    $stmt->execute([$user_id]);
    $row = $stmt->fetch();
    $stmt->closeCursor();
    if (!$row) return 'expired';

    if (strtotime($row['expires_at']) < time()) {
        $db->prepare('UPDATE phone_verifications SET used=1 WHERE id=?')->execute([$row['id']]);
        return 'expired';
    }
    if ((int)$row['attempts'] >= 5) {
        $db->prepare('UPDATE phone_verifications SET used=1 WHERE id=?')->execute([$row['id']]);
        return 'exhausted';
    }

    $db->prepare('UPDATE phone_verifications SET attempts = attempts + 1 WHERE id=?')->execute([$row['id']]);

    if (!hash_equals($row['code_hash'], hash('sha256', $code))) {
        return ((int)$row['attempts'] + 1 >= 5) ? 'exhausted' : 'incorrect';
    }

    $db->prepare('UPDATE phone_verifications SET used=1 WHERE id=?')->execute([$row['id']]);
    return 'ok';
}

/**
 * (Re)generate single-use recovery codes for a user. Deletes any existing
 * codes, stores fresh sha256 hashes, and returns the plaintext codes for a
 * one-time display. Format: xxxx-xxxx (10 hex chars, hyphenated).
 */
function mfa_generate_recovery_codes(int $user_id, int $count = 10): array {
    $db = get_db();
    $db->prepare('DELETE FROM mfa_recovery_codes WHERE user_id = ?')->execute([$user_id]);
    $codes = [];
    $ins = $db->prepare('INSERT INTO mfa_recovery_codes (user_id, code_hash) VALUES (?, ?)');
    for ($i = 0; $i < $count; $i++) {
        $hex  = bin2hex(random_bytes(5)); // 10 hex chars
        $code = substr($hex, 0, 5) . '-' . substr($hex, 5, 5);
        $codes[] = $code;
        $ins->execute([$user_id, hash('sha256', $code)]);
    }
    return $codes;
}

/**
 * Consume a recovery code: constant-time match against the user's unused codes.
 * Marks the matched code used and returns true on success.
 */
function mfa_consume_recovery_code(int $user_id, string $code): bool {
    $code = strtolower(trim($code));
    if ($code === '') return false;
    $target = hash('sha256', $code);
    $db = get_db();
    $stmt = $db->prepare('SELECT id, code_hash FROM mfa_recovery_codes WHERE user_id = ? AND used = 0');
    $stmt->execute([$user_id]);
    foreach ($stmt->fetchAll() as $row) {
        if (hash_equals($row['code_hash'], $target)) {
            $db->prepare('UPDATE mfa_recovery_codes SET used = 1 WHERE id = ?')->execute([$row['id']]);
            return true;
        }
    }
    return false;
}

/**
 * How many unused recovery codes a user has left (for Settings display).
 */
function mfa_recovery_codes_remaining(int $user_id): int {
    $stmt = get_db()->prepare('SELECT COUNT(*) FROM mfa_recovery_codes WHERE user_id = ? AND used = 0');
    $stmt->execute([$user_id]);
    return (int)$stmt->fetchColumn();
}

/**
 * Link an account to the pending league_members and user_contacts rows that
 * carry an email or phone it has just PROVEN: the verification link or code,
 * the Surge code in Settings, or an admin vouching for an imported account.
 * Never at registration, where the address is only a claim.
 */
function claim_verified_contact(int $user_id, string $email = '', string $phone = ''): void {
    if ($user_id <= 0) return;
    $db    = get_db();
    $email = strtolower(trim($email));
    $phone = $phone !== '' ? normalize_phone(trim($phone)) : '';
    // League rows, one at a time (v1.53.1): each becomes the account's
    // membership of that league, or is folded into the membership it already
    // has. This was one UPDATE per address, which the one-row-per-account
    // index refused as a whole whenever the person had already joined one of
    // the leagues by its link, so the host's row stayed beside the member and
    // the league listed them twice (issue 153).
    try {
        $where = []; $args = [];
        if ($email !== '') { $where[] = 'LOWER(contact_email) = LOWER(?)'; $args[] = $email; }
        if ($phone !== '') { $where[] = 'contact_phone = ?'; $args[] = $phone; }
        if ($where) {
            $st = $db->prepare('SELECT id FROM league_members
                                 WHERE user_id IS NULL AND (invited_user_id IS NULL OR invited_user_id = ?)
                                   AND (' . implode(' OR ', $where) . ') ORDER BY id');
            $st->execute(array_merge([$user_id], $args));
            foreach ($st->fetchAll() as $r) {
                try { league_link_pending($db, (int)$r['id'], $user_id); }
                catch (Throwable $e) { error_log('claim_verified_contact: league row ' . (int)$r['id'] . ' for user ' . $user_id . ': ' . $e->getMessage()); }
            }
            league_fold_pending($db, $user_id, 0, $email, $phone);
        }
    } catch (Throwable $e) { error_log('claim_verified_contact (leagues) for user ' . $user_id . ': ' . $e->getMessage()); }
    try {
        if ($email !== '') {
            $db->prepare("UPDATE user_contacts SET linked_user_id = ? WHERE linked_user_id IS NULL AND LOWER(contact_email) = LOWER(?)")
               ->execute([$user_id, $email]);
        }
        if ($phone !== '') {
            $db->prepare("UPDATE user_contacts SET linked_user_id = ? WHERE linked_user_id IS NULL AND contact_phone = ?")
               ->execute([$user_id, $phone]);
        }
    } catch (Exception $e) { /* non-fatal: a claim never blocks a verification */ }
    // Its own guard: a problem tying invitations must not undo the league and
    // contact claims above, and none of it may block the verification.
    try { claim_verified_invites($db, $user_id, $email, $phone); } catch (Throwable $e) {
        error_log('claim_verified_invites failed for user ' . $user_id . ': ' . $e->getMessage());
    }
}

/**
 * Tie an account to the invitations a host addressed to the email or phone it
 * has just PROVEN (called by claim_verified_contact(), so on the same proofs).
 *
 * A host can invite someone who has no account by typing a name and a phone
 * or an email. That row has no user_id, and a row with no user_id is a guest
 * with no account: the event is not on their calendar, they are not in the
 * event's chat, a texted RSVP from their phone finds no invitation. Before
 * this, signing up with the very number the host invited changed none of
 * that until the host happened to save the event again, and then only when
 * the typed name equalled the new username.
 *
 * The link is made by the proven address and never by the name (a name is
 * anyone's to register; see resolve_invite_user_id() in db.php). The row
 * keeps the name the host typed. _event_save.php carries the link across a
 * later save of the same event.
 *
 * Deliberately narrow:
 *   - only a plain guest row. A co-host row confers control of the event, so
 *     it stays the host's to confirm by saving the event.
 *   - only an event that has not happened yet. Whoever holds the phone or the
 *     mailbox was sent that invitation, so nothing new is shown to them; an
 *     old event is not handed to the next owner of a recycled number.
 *   - never a second row for an account that is already on the event.
 *
 * Returns how many invitations were tied.
 */
function claim_verified_invites(PDO $db, int $user_id, string $email, string $phone): int {
    $email = strtolower(trim($email));
    $phone = trim($phone);
    $match = []; $params = [];
    if ($email !== '') { $match[] = 'LOWER(ei.email) = ?'; $params[] = $email; }
    if ($phone !== '') { $match[] = 'ei.phone = ?';        $params[] = $phone; }
    if ($user_id <= 0 || !$match) return 0;

    $q = $db->prepare("SELECT ei.id, ei.event_id, ei.username, ei.occurrence_date
                       FROM event_invites ei
                       JOIN events e ON e.id = ei.event_id
                       WHERE ei.user_id IS NULL
                         AND COALESCE(ei.event_role, 'invitee') = 'invitee'
                         AND e.cancelled_at IS NULL
                         AND e.start_date >= date('now', '-1 day')
                         AND (" . implode(' OR ', $match) . ")
                       ORDER BY ei.id");
    $q->execute($params);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;

    $onEvent = $db->prepare("SELECT 1 FROM event_invites
                             WHERE event_id = ? AND user_id = ? AND COALESCE(occurrence_date, '') = ?");
    // The row keeps no address once it has an account: the account is how the
    // guest is reached from here on (the rule for every linked row, v1.35.0).
    $tie = $db->prepare('UPDATE event_invites SET user_id = ?, email = NULL, phone = NULL WHERE id = ? AND user_id IS NULL');
    // The game's roster row of the same name: results and tickets attach to
    // its user_id. Left alone when the account already has a seat there.
    $roster = $db->prepare("UPDATE poker_players SET user_id = ?
                            WHERE user_id IS NULL AND LOWER(display_name) = LOWER(?)
                              AND session_id IN (SELECT id FROM poker_sessions WHERE event_id = ?)
                              AND NOT EXISTS (SELECT 1 FROM poker_players p2
                                              WHERE p2.session_id = poker_players.session_id AND p2.user_id = ?)");
    // Reminders already queued were addressed to the typed-in row and would
    // look for the address that has just been cleared from it.
    $queued = $db->prepare("UPDATE pending_notifications SET user_id = ?
                            WHERE user_id IS NULL AND attempted_at IS NULL
                              AND event_id = ? AND LOWER(username) = LOWER(?)");
    $tied = 0;
    foreach ($rows as $r) {
        $eid = (int)$r['event_id'];
        $onEvent->execute([$eid, $user_id, (string)($r['occurrence_date'] ?? '')]);
        if (db_val($onEvent)) continue;
        $tie->execute([$user_id, (int)$r['id']]);
        if ($tie->rowCount() < 1) continue;
        try { $roster->execute([$user_id, (string)$r['username'], $eid, $user_id]); } catch (Exception $e) {}
        try { $queued->execute([$user_id, $eid, (string)$r['username']]); } catch (Exception $e) {}
        db_log_activity($user_id, "invitation tied to this account: event id: $eid");
        $tied++;
    }
    return $tied;
}

/**
 * A redirect target this site will follow: a single leading slash and then
 * printable ASCII only. "//host", "/\host" and "/<tab>/host" (which browsers
 * fold into "//host") are refused, as is anything absolute; $default comes
 * back instead. Empty input returns $default too, so pass '' as the default
 * where empty means "no redirect".
 */
function safe_local_path(string $value, string $default = '/'): string {
    if ($value === '' || strlen($value) > 2048) return $default;
    return preg_match('#^/(?![/\\\\])[\x21-\x7E]*$#', $value) ? $value : $default;
}

/**
 * The referring page as a local path (path and query) when it is on this
 * host, else $default. For the "go back where you were" redirects.
 */
function referer_local_path(string $default = '/'): string {
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref === '') return $default;
    $p = parse_url($ref);
    if (!$p || empty($p['host'])) return $default;
    $host = strtolower((string)$p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
    if ($host !== strtolower((string)($_SERVER['HTTP_HOST'] ?? ''))) return $default;
    $path = (string)($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    return safe_local_path($path, $default);
}

/**
 * The signup verification link, or (with $new_email) the confirmation link for
 * an email CHANGE requested from Settings: the token row records the address
 * it confirms, and verify_email.php applies it to users.email only then.
 */
/**
 * Send the sign-up verification link (or, with $new_email, the confirmation of
 * an email change from Settings). Returns false, sending nothing, when the
 * address asked for no sign-up mail (email_suppressions: the stop link in the
 * mail itself) or once VERIFY_EMAIL_SENDS_PER_HOUR / _PER_DAY mails went to
 * the account (activity_log 'verification email sent'): the resend page's
 * per-address limit does not stop a caller rotating addresses, and every mail
 * goes to an address the caller typed (v1.19.8).
 */
const VERIFY_EMAIL_SENDS_PER_HOUR = 3;
const VERIFY_EMAIL_SENDS_PER_DAY  = 6;
function send_verification_email(int $user_id, string $email, string $username, ?string $new_email = null): bool {
    $db = get_db();
    if (email_suppressed($new_email ?? $email)) {
        db_log_activity($user_id, 'verification email withheld: the address opted out of sign-up mail', 'warning');
        return false;
    }
    // The link carries a token: never built from a request's Host header (v1.39.0).
    if (trim(get_setting('site_url', '')) === '') {
        db_log_activity($user_id, 'verification email not sent: Site URL is not set (Admin > General > Site)', 'warning');
        return false;
    }
    $sent = $db->prepare("SELECT COALESCE(SUM(created_at >= datetime('now', '-1 hour')), 0), COUNT(*) FROM activity_log WHERE user_id = ? AND action = 'verification email sent' AND created_at >= datetime('now', '-1 day')");
    $sent->execute([$user_id]);
    [$hour, $day] = array_map('intval', $sent->fetch(PDO::FETCH_NUM));
    $sent->closeCursor();   // a stepped read holds a snapshot; the writes below must not wait on it
    if ($hour >= VERIFY_EMAIL_SENDS_PER_HOUR || $day >= VERIFY_EMAIL_SENDS_PER_DAY) {
        db_log_activity($user_id, 'verification email withheld: too many sent to this account', 'warning');
        security_alert('verify_cap', 'account ' . $user_id);
        return false;
    }
    $token = bin2hex(random_bytes(32));
    $hash  = hash('sha256', $token);
    // Store expiry in UTC: verify_email.php compares against SQLite datetime('now')
    // which is UTC, but the app's PHP default tz is the site tz (e.g. America/Chicago).
    // date() here would write a local wall-clock string, silently shrinking the
    // 24h window by the tz offset. gmdate() keeps both sides in UTC.
    $exp   = gmdate('Y-m-d H:i:s', strtotime('+24 hours'));

    // Invalidate any previous unused tokens
    $db->prepare('UPDATE email_verifications SET used=1 WHERE user_id=? AND used=0')
       ->execute([$user_id]);
    $db->prepare('INSERT INTO email_verifications (user_id, token_hash, expires_at, new_email) VALUES (?, ?, ?, ?)')
       ->execute([$user_id, $hash, $exp, $new_email]);

    $site  = get_setting('site_name', 'Game Night');
    $url   = get_site_url() . '/verify_email.php?token=' . $token;
    // The stop link: whoever holds this mail can refuse any further sign-up
    // mail to the address, whether or not they are the one who typed it.
    $stop  = htmlspecialchars(email_stop_url($new_email ?? $email), ENT_QUOTES | ENT_SUBSTITUTE);

    require_once __DIR__ . '/mail.php';
    if ($new_email !== null) {
        $html = '<p>Hi ' . htmlspecialchars($username) . ',</p>'
              . '<p>You asked to change the email address on your ' . htmlspecialchars($site) . ' account to this one. Confirm it below; until then the account keeps its old address.</p>'
              . '<p><a href="' . $url . '" style="background:#2563eb;color:#fff;padding:.5rem 1.2rem;border-radius:6px;text-decoration:none;font-weight:600">Confirm New Email Address</a></p>'
              . '<p style="color:#64748b;font-size:.875rem">This link expires in 24 hours. If you did not ask for this, ignore this email and nothing changes. Want no more mail like this from us? <a href="' . $stop . '">Stop mail to this address</a>.</p>';
        send_email($email, $username, 'Confirm your new ' . $site . ' email address', $html);
        db_log_activity($user_id, 'verification email sent');
        return true;
    }
    $html = '<p>Hi ' . htmlspecialchars($username) . ',</p>'
          . '<p>Thanks for signing up for ' . htmlspecialchars($site) . '! Please verify your email address to activate your account.</p>'
          . '<p><a href="' . $url . '" style="background:#2563eb;color:#fff;padding:.5rem 1.2rem;border-radius:6px;text-decoration:none;font-weight:600">Verify Email Address</a></p>'
          . '<p style="color:#64748b;font-size:.875rem">This link expires in 24 hours.</p>'
          . '<p style="color:#64748b;font-size:.875rem">Not you? Ignore this email: nobody can use the account without this link, and it is removed after ' . (int)UNVERIFIED_ACCOUNT_DAYS . ' days. Want no more sign-up mail from us? <a href="' . $stop . '">Stop mail to this address</a>.</p>';
    send_email($email, $username, 'Verify your ' . $site . ' email address', $html);
    db_log_activity($user_id, 'verification email sent');
    return true;
}

/**
 * Confirm the signed-in account's current password before a sensitive change
 * (contact details, two-factor, deleting the account, a new password). Returns
 * 'ok', 'wrong', 'locked' (five wrong guesses in 15 minutes, on any device) or
 * 'none' (no password on the account yet: walk-in and API accounts get their
 * first one through Forgot password). A wrong guess is logged so the lock
 * counts it, and shows in the admin's activity view like a failed login.
 */
function confirm_current_password(int $user_id, string $password): string {
    if ($user_id <= 0) return 'wrong';
    $db = get_db();
    $l = $db->prepare("SELECT COUNT(*) FROM activity_log WHERE user_id = ? AND action = 'failed_password_confirm' AND created_at > datetime('now', '-15 minutes')");
    $l->execute([$user_id]);
    if ((int)db_val($l) >= 5) return 'locked';
    $s = $db->prepare('SELECT password_hash FROM users WHERE id = ?');
    $s->execute([$user_id]);
    $hash = (string)($s->fetchColumn() ?: '');
    $s->closeCursor();
    if ($hash === '') return 'none';
    if ($password === '' || !password_verify($password, $hash)) {
        db_log_activity($user_id, 'failed_password_confirm');
        return 'wrong';
    }
    return 'ok';
}

// ── An admin re-confirming their password (v1.37.0) ─────────────────────────
// Changing another account's password, email, phone, role, verified flag or
// two-factor, or deleting it, hands that account to whoever holds the admin
// session: a borrowed laptop or a stolen cookie was enough. These now need the
// admin's own password, entered at most every 10 minutes.
const ADMIN_REAUTH_SECONDS = 600;

function admin_reauth_fresh(): bool {
    session_start_safe();
    return (int)($_SESSION['admin_reauth_at'] ?? 0) > time() - ADMIN_REAUTH_SECONDS;
}

/** Check the admin's password; on 'ok' the 10-minute window opens. Returns confirm_current_password()'s result. */
function admin_reauth_try(int $admin_id, string $password): string {
    $r = confirm_current_password($admin_id, $password);
    if ($r === 'ok') { session_start_safe(); $_SESSION['admin_reauth_at'] = time(); }
    return $r;
}

/** Null when the admin may make a sensitive change now (window open, or the posted admin_password is right), else the message to show. */
function admin_reauth_required(int $admin_id): ?string {
    if (admin_reauth_fresh()) return null;
    $pw = (string)($_POST['admin_password'] ?? '');
    if ($pw === '') return 'Enter your own password to make this change.';
    $r = admin_reauth_try($admin_id, $pw);
    return $r === 'ok' ? null : password_confirm_message($r);
}

/** The message for a confirm_current_password() result other than 'ok'. */
function password_confirm_message(string $result): string {
    return match ($result) {
        'locked' => 'Too many wrong password attempts. Try again in 15 minutes.',
        'none'   => 'Set a password first: sign out and use Forgot password.',
        default  => 'Current password is incorrect.',
    };
}

/**
 * A plain security notice to the account's email ("your password was changed",
 * "an email change was requested"), or to $to when given. Goes straight to
 * send_email(): these are not notifications a person can mute, and
 * send_notification() is gated by the site's notifications setting and the
 * recipient's channel choice. Never blocks the change it reports.
 */
function send_account_notice(int $user_id, string $subject, string $text, ?string $to = null): void {
    $s = get_db()->prepare('SELECT username, email FROM users WHERE id = ?');
    $s->execute([$user_id]);
    $u = $s->fetch();
    $s->closeCursor();
    $to = $to ?? (string)($u['email'] ?? '');
    if (!$u || $to === '') return;
    $site = get_setting('site_name', 'Game Night');
    require_once __DIR__ . '/mail.php';
    $html = '<p>Hi ' . htmlspecialchars((string)$u['username']) . ',</p>'
          . '<p>' . nl2br(htmlspecialchars($text)) . '</p>'
          . '<p style="color:#64748b;font-size:.875rem">If this was not you, sign in to ' . htmlspecialchars($site) . ', change your password, and check your contact details.</p>';
    try { send_email($to, (string)$u['username'], $site . ': ' . $subject, $html); } catch (Throwable $e) { /* a notice never blocks the change */ }
}

function csrf_verify(): bool {
    // An in-process API call has no form and no browser to forge one: the
    // bearer token it arrived with is not sent by a browser on its own.
    if (gn_act_as() !== null) return true;
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    // A token-less session must never validate — otherwise an empty POSTed
    // token would match an empty session token (hash_equals('','')===true).
    if ($sessionToken === '') return false;
    return hash_equals($sessionToken, $_POST['csrf_token'] ?? '');
}

/**
 * Send a notification via the user's preferred contact method.
 * Routes to email, SMS, or both depending on preference.
 */
// Module-level tracker: last-notification error. The queue drain reads this via
// get_last_notification_error() after each send so it can detect provider rate-limit
// responses and pause further sends. Callers that don't care (inline flows) ignore it.
$GLOBALS['_last_notification_error'] = null;

function get_last_notification_error(): ?string {
    return $GLOBALS['_last_notification_error'] ?? null;
}

function send_notification(string $username, string $email, string $phone, string $preferred_contact, string $subject, string $smsBody, string $htmlBody, ?string $waBody = null, array $attachments = []): void {
    $GLOBALS['_last_notification_error'] = null;
    if (get_setting('notifications_enabled', '0') !== '1') return;
    $doEmail    = in_array($preferred_contact, ['email', 'both'], true) && $email !== '';
    $doSms      = in_array($preferred_contact, ['sms',   'both'], true) && $phone !== '';
    $doWhatsApp = in_array($preferred_contact, ['whatsapp'], true) && $phone !== '';

    // A number that replied STOP is not texted (_sms_optout.php). With an
    // email on file the message goes there instead, so the invitation or the
    // reminder still arrives. With none, the text is still handed to
    // send_sms(), which holds it back and leaves the reason in the send log.
    if ($doSms && $email !== '') {
        require_once __DIR__ . '/sms.php';
        if (sms_optout_is_stopped($phone)) {
            $doSms   = false;
            $doEmail = true;
        }
    }

    $errors = [];
    if ($doEmail) {
        require_once __DIR__ . '/mail.php';
        $err = send_email($email, $username, $subject, $htmlBody, true, $attachments);
        if ($err !== null) $errors[] = 'email: ' . $err;
    }
    if ($doSms) {
        require_once __DIR__ . '/sms.php';
        $err = send_sms($phone, $smsBody);
        if ($err !== null && !$doEmail && $email !== '' && !empty($GLOBALS['_sms_refused_optout'])) {
            // The provider refused this text because the number replied STOP
            // before the site knew (send_sms() has just noted the stop). This
            // one message goes by email, as every later one will, instead of
            // being lost. The refused text stays in the send log.
            require_once __DIR__ . '/mail.php';
            $mailErr = send_email($email, $username, $subject, $htmlBody, true, $attachments);
            $err = $mailErr === null ? null : $err . ' (and by email: ' . $mailErr . ')';
        }
        if ($err !== null) $errors[] = 'sms: ' . $err;
    }
    if ($doWhatsApp) {
        require_once __DIR__ . '/sms.php';
        // WhatsApp can carry a different (typically longer) body than SMS; fall back to the SMS body.
        $err = send_whatsapp($phone, $waBody ?? $smsBody);
        if ($err !== null) $errors[] = 'whatsapp: ' . $err;
    }
    if (!empty($errors)) {
        $GLOBALS['_last_notification_error'] = implode('; ', $errors);
    }
}

/**
 * Send an event invite notification via the user's preferred contact method.
 */
function send_invite_notification(string $username, string $email, string $phone, string $preferred_contact, string $event_title, string $event_start, int $event_id = 0): void {
    if (get_setting('notifications_enabled', '0') !== '1') return;
    require_once __DIR__ . '/sms.php';
    $site  = get_setting('site_name', 'Game Night');
    $month = substr($event_start, 0, 7);
    $url   = get_site_url() . '/calendar.php'
           . ($event_id > 0 ? '?m=' . urlencode($month) . '&open=' . $event_id . '&date=' . urlencode($event_start) : '');
    if (get_setting('url_shortener_enabled') === '1') {
        $url = shorten_url($url);
    }

    $smsBody = "You've been invited to \"$event_title\" on $event_start. Reply YES, NO, or MAYBE to RSVP. View: $url";

    $htmlBody = '<p>Hi ' . htmlspecialchars($username) . ',</p>'
              . '<p>You have been invited to <strong>' . htmlspecialchars($event_title) . '</strong> on ' . htmlspecialchars($event_start) . '.</p>'
              . '<p style="margin-top:1.5rem"><a href="' . htmlspecialchars($url) . '" style="background:#2563eb;color:#fff;padding:.5rem 1.2rem;border-radius:6px;text-decoration:none;font-weight:600">View Event &amp; RSVP</a></p>'
              . '<p style="color:#64748b;font-size:.875rem">You can update your RSVP after signing in.</p>';

    send_notification($username, $email, $phone, $preferred_contact,
        "You're invited: " . $event_title . ' (' . $event_start . ')',
        $smsBody, $htmlBody);
}
