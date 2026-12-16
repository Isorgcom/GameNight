<?php
/**
 * The Tournament Timer — the layout-engine display, and the doorway to Classic.
 *
 * DISPLAY-ONLY. State comes from timer_dl.php?action=get_state, the same read
 * path the remote viewer uses, so this page has no write surface at all. A
 * layout is a JSON tree of rows/columns/cells rendered into nested flexbox
 * (see timer_display.js); built-in layouts ship as starting points and the
 * editor (timer_layouts.php) builds custom ones.
 *
 * With ?event_id=N it shows that game's live state (host rights required).
 * Without one it runs on sample data so layouts can be judged without a game
 * in progress.
 *
 * This page was timer_beta.php until v1.1.0, when the layout timer became the
 * Tournament Timer and the old display became Tournament Timer Classic. It
 * holds the /timer.php address because that is the one printed on QR codes,
 * saved in bookmarks and linked from everywhere else in the app - see the
 * dispatch below, which sends the links that belong to Classic onward.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_poker_helpers.php';

$db = get_db();
$current = current_user();
$isAdmin = $current && $current['role'] === 'admin';

// ─── Classic's doorway ───────────────────────────────────────────────────
// Three kinds of link belong to Tournament Timer Classic, and all three are
// forwarded rather than broken: a cast/QR link it printed (?view=remote&key=,
// which must be caught BEFORE this page reads ?key= as its own cast key), the
// explicit ?classic=1 escape hatch, and a game whose Setup switch says
// Classic. timer_classic.php forwards back only in the opposite case
// (use_beta set), so the two can never bounce a request between them.
$_qs = (string)($_SERVER['QUERY_STRING'] ?? '');
if ((isset($_GET['view']) && $_GET['view'] === 'remote') || !empty($_GET['classic'])) {
    header('Location: /timer_classic.php' . ($_qs !== '' ? '?' . $_qs : ''));
    exit;
}
$_want_eid = (int)($_GET['event_id'] ?? 0);
if ($_want_eid > 0 && empty($_GET['embed'])) {
    $_u = $db->prepare('SELECT ts.use_beta FROM timer_state ts
                        JOIN poker_sessions ps ON ps.id = ts.session_id
                        WHERE ps.event_id = ?');
    $_u->execute([$_want_eid]);
    $_row = $_u->fetch();
    $_u->closeCursor();
    // No timer row yet means this game has never opened a timer: Classic owns
    // the code that creates the row from the host's own default, so send it
    // there and let it decide (it forwards back here when the answer is this
    // display).
    if (!$_row || empty($_row['use_beta'])) {
        header('Location: /timer_classic.php' . ($_qs !== '' ? '?' . $_qs : ''));
        exit;
    }
}

// ─── Key mode: a second screen, opened by scanning the display's QR ─────────
// Authorised by possessing the unguessable remote_key, exactly as
// timer_dl.php's ?key path and timer.php's remote view already are. The key
// buys VIEWING only: get_state computes can_control from the logged-in user,
// and every command re-checks can_manage_event server-side (see
// resolve_timer_from_post), so scanning while logged in as the host gives you
// the controls and scanning as anyone else gives you a viewer.
$remote_key = isset($_GET['key']) ? trim((string)$_GET['key']) : '';
$key_timer = null;
if ($remote_key !== '') {
    $kq = $db->prepare('SELECT id, session_id FROM timer_state WHERE remote_key = ?');
    $kq->execute([$remote_key]);
    $key_timer = $kq->fetch();
    $kq->closeCursor();
    if (!$key_timer) {
        http_response_code(404);
        exit('<!doctype html><meta charset="utf-8"><title>Invalid link</title><body style="background:#0f172a;color:#e2e8f0;font-family:sans-serif;text-align:center;padding-top:4rem"><h1>That timer link is not valid</h1><p>Ask the host to show the QR code again.</p></body>');
    }
}
if (!$current && !$key_timer) { header('Location: /login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'])); exit; }
$site_name = get_setting('site_name', 'Game Night');

$event_id = (int)($_GET['event_id'] ?? 0);
$session_id = 0;
$event_title = '';
// Embed mode: the layout editor loads this page in an iframe and drives the
// renderer through window.TBPreview. Sample state, no polling, no corner bar.
$is_embed = isset($_GET['embed']) && $_GET['embed'] === '1';
if ($is_embed) { $event_id = 0; csp_allow_same_origin_framing(); }
// Preview mode: the layout editor's Preview button opens this page in a new
// tab showing the layout being EDITED, read from this browser's localStorage
// (the editor writes it on every change and the page follows the storage
// event). No game, no polling, no picker: nothing here is saved or served.
// Login is still required, as for any display without a key.
$is_preview = isset($_GET['preview']) && $_GET['preview'] === '1';
if ($is_preview) $event_id = 0;
// Cast mode: this page inside cast_receiver.php on a Chromecast. Key screens
// only (the receiver has nothing else). It is a TV: no corner buttons nobody
// can press, no tap-to-stay-awake banner, sound on. Framed by our own receiver
// page, so it needs exactly same-origin framing.
$is_cast = $key_timer && isset($_GET['cast']) && $_GET['cast'] === '1';
if ($is_cast) csp_allow_same_origin_framing();
// Sent by Send to TV (tv.php): a key screen that is a TV, not a guest's
// phone, so it starts with sound on. Keeps its speaker button for the remote.
// tv.php keeps its own page and frames this one, so the full screen a press
// of OK bought on the code screen outlives the game arriving; the fullscreen
// button here then drives that outer page (timer_display.js).
$is_tv = $key_timer && isset($_GET['tv']) && $_GET['tv'] === '1';
if ($is_tv) csp_allow_same_origin_framing();

// A key names the session directly; no event id and no event-access check.
if ($key_timer) {
    $session_id = (int)($key_timer['session_id'] ?? 0);
    if ($session_id) {
        $eq = $db->prepare('SELECT e.id, e.title FROM poker_sessions ps JOIN events e ON e.id = ps.event_id WHERE ps.id = ?');
        $eq->execute([$session_id]);
        if ($erow = db_one($eq)) { $event_id = (int)$erow['id']; $event_title = (string)$erow['title']; }
    }
} elseif ($event_id) {
    $t = $db->prepare('SELECT title FROM events WHERE id = ?');
    $t->execute([$event_id]);
    $event_title = $t->fetchColumn();
    $t->closeCursor();
    // Minimal denial pages: this page keeps zero dependencies on partials, so
    // it renders on its own. Wording matches _event_denied.php.
    if ($event_title === false) {
        http_response_code(404);
        exit('<!doctype html><meta charset="utf-8"><title>Game not found</title><body style="background:#0f172a;color:#e2e8f0;font-family:sans-serif;text-align:center;padding-top:4rem"><h1>That game doesn&#8217;t exist</h1><p><a style="color:#60a5fa" href="/timer.php">Open the Tournament Timer with sample data</a></p></body>');
    }
    if (!check_event_access($db, $event_id, $current, $isAdmin)) {
        http_response_code(403);
        exit('<!doctype html><meta charset="utf-8"><title>Game not available</title><body style="background:#0f172a;color:#e2e8f0;font-family:sans-serif;text-align:center;padding-top:4rem"><h1>You can&#8217;t view this game&#8217;s timer</h1><p>Running or viewing a game timer takes host rights.</p><p><a style="color:#60a5fa" href="/timer.php">Open the Tournament Timer with sample data</a></p></body>');
    }
    $s = $db->prepare('SELECT id FROM poker_sessions WHERE event_id = ?');
    $s->execute([$event_id]);
    $session_id = (int)($s->fetchColumn() ?: 0);
    $s->closeCursor();
    $event_title = (string)$event_title;
}
// The remote_key a QR cell encodes so another screen can join. Same key the
// classic timer's remote QR uses; it authorises viewing, never control.
$cast_key = '';
if ($session_id) {
    $ck = $db->prepare('SELECT remote_key FROM timer_state WHERE session_id = ?');
    $ck->execute([$session_id]);
    $cast_key = (string)($ck->fetchColumn() ?: '');
    $ck->closeCursor();
}

// The event's chosen layout (event_display.php stores it on the timer row).
// Injected so the first paint uses it; get_state carries it thereafter so the
// display follows a change without a reload.
$event_layout_id = null;
$event_layout_key = null;
if ($session_id) {
    $lq = $db->prepare('SELECT layout_id, layout_builtin FROM timer_state WHERE session_id = ?');
    $lq->execute([$session_id]);
    $lrow = $lq->fetch();
    $lq->closeCursor();
    $event_layout_id = (int)($lrow['layout_id'] ?? 0) ?: null;
    $event_layout_key = ($lrow['layout_builtin'] ?? null) ?: null;
}

// The Cast button (sender side). Only when an admin has registered the
// receiver (site_settings.cast_app_id) and there is a game to send, never in
// the editor's frames, and not on the TV itself.
$cast_app_id = (string)get_setting('cast_app_id', '');
if (!preg_match('/^[0-9A-F]{8}$/i', $cast_app_id)) $cast_app_id = '';
$cast_sender = $cast_app_id !== '' && $cast_key !== '' && !$is_embed && !$is_preview && !$is_cast;
if ($cast_sender) csp_allow_cast_sdk();
?>
<!DOCTYPE html>
<html lang="en" data-theme="light"><?php /* own look; stays light in dark mode (style.css) */ ?>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <?php /* iOS has no element fullscreen — Safari implements it for video and
             nothing else — so the only way to a chrome-free display on an iPad
             is Add to Home Screen, which needs these to launch standalone. The
             saved icon keeps the URL it was added from, key and all, so a
             dedicated display device reopens THIS timer straight into it. */ ?>
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Timer">
    <?php /* The icon iOS puts on the home screen when someone adds this page
             by hand; without it Safari uses a screenshot of the page. */ ?>
    <link rel="apple-touch-icon" href="/img/app-icon-192.png">
    <title>Tournament Timer &mdash; <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/fonts.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/fonts.css') ?: 0)) ?>">
    <link rel="stylesheet" href="/timer_display.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/timer_display.css') ?: 0)) ?>">
</head>
<body>

<div id="tbRoot" aria-live="off"></div>

<?php /* Sample/library mode only. A scanned screen never gets the bar (the
         picker fetches a list the viewer has no rights to, and a cast display
         should not offer a stranger a dropdown), and a LIVE game doesn't
         either: the layout is chosen in the game's Setup, and the running
         board is a clean TV face — no picker, no chrome. */ ?>
<?php if ($is_preview): ?>
<div id="tbBar">
    <span class="tb-sample" title="Following the layout editor. Nothing shown here is saved.">preview</span>
</div>
<?php elseif (!$is_embed && $remote_key === '' && !$session_id): ?>
<div id="tbBar">
    <select id="tbLayoutSelect" title="Layout"></select>
    <span class="tb-sample" title="No game linked — showing sample data">sample</span>
</div>
<?php endif; ?>

<?php if (!$is_embed && !$is_cast): ?>
<!-- Fullscreen, for EVERY viewer. The tray's copy of this only appears once
     get_state confirms control rights, so a screen opened by scanning the QR
     code — which is the whole point of the QR cell, and is usually a device
     with no rights at all — had no way to go fullscreen. Auto-hides like the
     tray, and removes itself entirely when there is no browser chrome to
     escape (already fullscreen, or launched from the home screen). -->
<button type="button" id="tbFsBtn" data-tb="fullscreen" title="Fullscreen" aria-label="Fullscreen">&#9974;</button>
<?php /* Speaker toggle: trigger sounds and announcements obey it. A key-opened
         screen is someone's phone and starts muted; the choice persists per
         display. Fades with the tray like the fullscreen button. Its icon,
         label and pressed state are set by tbSyncSound() (timer_display.js),
         which also turns it amber when sound is on and cannot be heard. */ ?>
<button type="button" id="tbSndBtn" title="Sound on or off" aria-label="Sound on or off" aria-pressed="true">&#128266;</button>
<div id="tbFsHint" role="status" hidden></div>
<?php /* Shown while sound is on and the browser has not let it start: a page
         may play only after a press on it, and a TV or a propped-up tablet
         may never get one. Any press anywhere clears it; it is a button so a
         remote or a keyboard can reach it. */ ?>
<button type="button" id="tbSndBanner" hidden></button>
<?php if ($cast_sender): ?>
<?php /* Shown by pk-cast.js only once the Cast SDK reports a device nearby,
         so browsers without Cast (Safari, Firefox, iOS) never see it. */ ?>
<button type="button" id="tbCastBtn" hidden title="Cast to a TV" aria-label="Cast to a TV">
    <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" fill="currentColor"><path d="M21 3H3c-1.1 0-2 .9-2 2v3h2V5h18v14h-7v2h7c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zM1 18v3h3c0-1.66-1.34-3-3-3zm0-4v2c2.76 0 5 2.24 5 5h2c0-3.87-3.13-7-7-7zm0-4v2c4.97 0 9 4.03 9 9h2c0-6.08-4.93-11-11-11z"/></svg>
</button>
<?php endif; ?>
<?php endif; ?>

<?php if ($session_id && !$is_embed): ?>
<!-- Control tray: shown by timer_display.js only once get_state confirms the
     viewer can control this game. Every button posts the same `command` the
     main timer uses; the server re-checks manage rights on each. -->
<div id="tbControls" hidden>
    <button type="button" data-cmd="skip_prev" title="Previous level (Left)" aria-label="Previous level">&#9198;</button>
    <button type="button" id="tbPlayBtn" class="tb-ctrl-play" data-cmd="toggle_play" title="Start / stop (Space)" aria-label="Start or stop">&#9654;</button>
    <button type="button" data-cmd="skip_next" title="Next level (Right)" aria-label="Next level">&#9197;</button>
    <span class="tb-ctrl-sep"></span>
    <button type="button" data-cmd="sub_time" title="Remove one minute" aria-label="Remove one minute">&#8722;1m</button>
    <button type="button" data-cmd="add_time" title="Add one minute" aria-label="Add one minute">&#43;1m</button>
    <span class="tb-ctrl-sep"></span>
    <button type="button" data-cmd="reset_level" title="Reset this level" aria-label="Reset level">&#8635;</button>
    <button type="button" data-cmd="undo" title="Undo last action" aria-label="Undo">&#8630;</button>
    <span class="tb-ctrl-sep"></span>
    <button type="button" data-tb="fullscreen" title="Fullscreen" aria-label="Fullscreen">&#9974;</button>
    <?php /* The way out. Installed as an app there is no address bar and no
             back button, and in standalone mode the corner fullscreen button
             removes itself, so without this a host on the timer can only close
             the app. Goes to the game's check-in console, the same place the
             classic timer's "Back to Check-in" link goes. */ ?>
    <span class="tb-ctrl-sep"></span>
    <button type="button" class="tb-ctrl-exit" data-tb="exit" title="Leave the timer (back to the game)" aria-label="Leave the timer">Exit</button>
</div>
<?php endif; ?>

<script nonce="<?= csp_nonce() ?>">
var TB_SESSION_ID  = <?= js_json($session_id ?: null) ?>;
// The key this screen was opened with (if any), and the one a QR cell should
// encode. Read from the timer row rather than echoed back from the URL, so a
// screen opened by event_id can still show a QR — and so nothing user-supplied
// is ever reflected into the page.
var TB_KEY      = <?= js_json($remote_key !== '' ? $remote_key : null) ?>;
// The build stamp this page booted with; get_state carries the current one.
var TB_ASSET_V  = <?= (int) (@filemtime(__DIR__ . '/timer_display.js') ?: 0) ?>;
var TB_CAST_KEY = <?= js_json($cast_key ?: null) ?>;
// The site icon pk-qr.js sets in the middle of the QR cell's code.
var TB_SITE_ICON = <?= js_json(get_setting('banner_path', '')) ?>;
var TB_EVENT_TITLE = <?= js_json($event_title) ?>;
var TB_EMBED       = <?= js_json($is_embed) ?>;
var TB_PREVIEW     = <?= js_json($is_preview) ?>;
var TB_CAST        = <?= js_json($is_cast) ?>;
var TB_TV          = <?= js_json($is_tv) ?>;
var TB_EVENT_LAYOUT_ID = <?= js_json($event_layout_id) ?>;
// Admin-configured extra stream hosts for video cells (mirrors the CSP
// frame-src allowlist built in auth.php, same as the classic timer's page).
var TB_STREAM_HOSTS = <?= js_json(stream_allowed_hosts()) ?>;
var TB_EVENT_LAYOUT_KEY = <?= js_json($event_layout_key) ?>;
// Where the tray's Exit button goes: this game's console, or the calendar for
// a timer with no game behind it. Built here from the resolved event id, never
// from anything in the URL.
var TB_EXIT_URL = <?= js_json($event_id ? '/checkin.php?event_id=' . (int)$event_id : '/calendar.php') ?>;
</script>
<?php if (!$is_embed && !$is_cast): ?>
<?php /* Keep-awake, same pair the classic timer uses: navigator.wakeLock where
         it exists, and NoSleep.js (a hidden silent video) for iPhone Safari,
         which has no Wake Lock API over plain HTTP at all. Skipped in embed
         mode — the editor preview is an iframe, not a screen anyone watches. */ ?>
<div id="tbWakeBanner">Tap anywhere to keep this screen awake</div>
<script nonce="<?= csp_nonce() ?>" src="/vendor/nosleep.min.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/nosleep.min.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>" src="/pk-keepawake.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/pk-keepawake.js') ?: 0)) ?>"></script>
<?php endif; ?>
<script nonce="<?= csp_nonce() ?>" src="/vendor/qr-code-styling.min.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/qr-code-styling.min.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>" src="/vendor/qrcode.min.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/qrcode.min.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>" src="/pk-qr.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/pk-qr.js') ?: 0)) ?>"></script>
<?php /* hls.js (~125 KB compressed) is fetched by attachHls() only when a
         layout actually has a video cell; most timers never need it. Vendored,
         so the injected script is script-src 'self'. If it fails to load, the
         renderer falls back to a native src (Safari and iOS play HLS directly). */ ?>
<script nonce="<?= csp_nonce() ?>">window.TB_HLS_URL = <?= js_json('/vendor/hls.min.js?v=' . APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/hls.min.js') ?: 0), JSON_HEX_TAG) ?>;</script>
<script nonce="<?= csp_nonce() ?>" src="/pk-payouts.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/pk-payouts.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>" src="/timer_display.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/timer_display.js') ?: 0)) ?>"></script>
<?php if ($cast_sender): ?>
<script nonce="<?= csp_nonce() ?>">
var TB_CAST_APP_ID = <?= js_json($cast_app_id) ?>;
</script>
<?php /* pk-cast.js defines __onGCastApiAvailable, so it must run before the
         SDK, which calls it once loaded. */ ?>
<script nonce="<?= csp_nonce() ?>" src="/pk-cast.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/pk-cast.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>" src="https://www.gstatic.com/cv/js/sender/v1/cast_sender.js?loadCastFramework=1"></script>
<?php endif; ?>
</body>
</html>
