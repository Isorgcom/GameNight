<?php
/**
 * A league's join link as a QR code, on a page of its own (issues 150 and 181):
 * to print as a card, or to leave up on a tablet at the table.
 *
 *   /league_qr.php?id=X              the viewer's own invite link (the owner,
 *                                    a manager, or a member when the owner
 *                                    lets members invite)
 *   /league_qr.php?id=X&link=league  the league's own link (owner or admin,
 *                                    as on the Settings tab)
 *
 * Regenerating the league's link stops both kinds, so a printed code dies
 * with it. The page stays light in dark mode, like walkin_display.php.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/sms.php'; // shorten_url()

$current = require_login();
$db      = get_db();
$uid     = (int)$current['id'];
$isAdmin = ($current['role'] ?? '') === 'admin';
$league_id = (int)($_GET['id'] ?? 0);

$L = $db->prepare('SELECT * FROM leagues WHERE id = ?');
$L->execute([$league_id]);
$league = db_one($L);
if (!$league) { header('Location: /leagues.php'); exit; }
$role = league_role($league_id, $uid);

$which = ($_GET['link'] ?? '') === 'league' ? 'league' : 'mine';
$from  = '';
if ($which === 'league') {
    if (!$isAdmin && $role !== 'owner') { header('Location: /league.php?id=' . $league_id); exit; }
    $url = shorten_url(get_site_url() . '/join_league.php?code=' . urlencode((string)$league['invite_code']));
} else {
    if ($role === null || !league_can_invite($league, $role)) { header('Location: /league.php?id=' . $league_id); exit; }
    $code = league_ref_code($db, $league_id, $uid);
    if (!$code) { header('Location: /league.php?id=' . $league_id); exit; }
    $url = shorten_url(league_ref_url($code));   // short, like the league's own link
    $k = $db->prepare('SELECT known_as FROM league_members WHERE league_id = ? AND user_id = ?');
    $k->execute([$league_id, $uid]);
    $from = trim((string)(db_val($k) ?: '')) ?: (string)$current['username'];
}
$auto = ($league['approval_mode'] ?? '') === 'auto';
$site = get_setting('site_name', 'Game Night');
?>
<!DOCTYPE html>
<html lang="en" data-theme="light"><?php /* own look; stays light in dark mode */ ?>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Join <?= htmlspecialchars($league['name']) ?> &mdash; <?= htmlspecialchars($site) ?></title>
    <link rel="icon" href="/favicon.php">
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        html, body { margin: 0; background: #f1f5f9; color: #0f172a; font-family: system-ui, -apple-system, sans-serif; }
        .lq-wrap { min-height: 100vh; min-height: 100dvh; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 1.5rem; box-sizing: border-box; }
        .lq-card { background: #ffffff; border-radius: 22px; overflow: hidden; text-align: center; width: min(92vw, 460px);
                   box-shadow: 0 18px 48px rgba(15,23,42,.18), 0 0 0 1px #e2e8f0; }
        .lq-band { background: linear-gradient(135deg, #2563eb 0%, #7c3aed 100%); color: #fff; padding: 1.25rem 1.25rem 1.1rem; }
        .lq-kicker { font-size: .78rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; opacity: .9; }
        .lq-title { font-weight: 800; font-size: clamp(1.4rem, 4vw, 2rem); line-height: 1.2; margin-top: .3rem; overflow-wrap: anywhere; }
        .lq-body { padding: 1.3rem 1.25rem 1.4rem; }
        .lq-frame { margin: 0 auto; width: min(72vw, 320px, 52vh); padding: 14px; background: #ffffff; border-radius: 16px; box-shadow: 0 0 0 2px #e2e8f0; }
        .lq-frame img { width: 100%; height: auto; image-rendering: pixelated; display: block; }
        .lq-how { font-size: 1.05rem; font-weight: 600; color: #334155; margin: 1.1rem 0 .3rem; }
        .lq-from { font-size: .9rem; color: #64748b; margin: 0 0 .5rem; }
        .lq-url { font-family: ui-monospace, monospace; font-size: .72rem; color: #64748b; overflow-wrap: anywhere; margin-top: .6rem; }
        .lq-actions { display: flex; gap: .5rem; flex-wrap: wrap; justify-content: center; margin-top: 1.1rem; }
        .lq-actions button, .lq-actions a { background: #ffffff; color: #1e293b; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: .5rem 1rem;
                   font-size: .9rem; font-weight: 600; cursor: pointer; text-decoration: none; }
        .lq-actions button:hover, .lq-actions a:hover { background: #f8fafc; }
        .lq-actions .lq-primary { background: #2563eb; border-color: #2563eb; color: #fff; }
        .lq-actions .lq-primary:hover { background: #1d4ed8; }
        @media print {
            html, body { background: #fff; }
            .lq-wrap { min-height: 0; padding: 0; }
            .lq-card { box-shadow: none; border: 1px solid #cbd5e1; }
            .lq-band { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .lq-actions { display: none; }
        }
    </style>
</head>
<body>
<main class="lq-wrap">
    <div class="lq-card">
        <div class="lq-band">
            <div class="lq-kicker"><?= $auto ? 'Join the league' : 'Ask to join the league' ?></div>
            <h1 class="lq-title"><?= htmlspecialchars($league['name']) ?></h1>
        </div>
        <div class="lq-body">
            <div class="lq-frame" id="lqImg"></div>
            <p class="lq-how">Point your phone's camera at the code to <?= $auto ? 'join' : 'ask to join' ?></p>
            <?php if ($from !== ''): ?><p class="lq-from">Invited by <?= htmlspecialchars($from) ?></p><?php endif; ?>
            <div class="lq-url"><?= htmlspecialchars($url) ?></div>
        </div>
    </div>
    <div class="lq-actions">
        <button type="button" class="lq-primary" data-act="lqPrint">Print</button>
        <button type="button" data-act="lqFullscreen">Full screen</button>
        <a href="/league.php?id=<?= $league_id ?>&amp;tab=<?= $which === 'league' ? 'settings' : 'members' ?>">Back to the league</a>
    </div>
</main>
<script src="/vendor/qr-code-styling.min.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/qr-code-styling.min.js') ?: 0)) ?>" defer></script>
<script src="/vendor/qrcode.min.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/qrcode.min.js') ?: 0)) ?>" defer></script>
<script src="/pk-qr.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/pk-qr.js') ?: 0)) ?>" defer></script>
<script nonce="<?= csp_nonce() ?>">
var LQ_URL = <?= js_json($url) ?>;
var LQ_ICON = <?= js_json(get_setting('banner_path', '')) ?>;
function lqPrint() { window.print(); }
function lqFullscreen() {
    var el = document.documentElement;
    if (el.requestFullscreen) el.requestFullscreen();
    else if (el.webkitRequestFullscreen) el.webkitRequestFullscreen();
}
// A tablet left showing the code keeps its screen on.
var lqWake = null;
function lqKeepAwake() {
    if (lqWake || !navigator.wakeLock || !navigator.wakeLock.request) return;
    navigator.wakeLock.request('screen').then(function (l) { lqWake = l; l.addEventListener('release', function () { lqWake = null; }); }).catch(function () {});
}
document.addEventListener('click', lqKeepAwake, true);
document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') lqKeepAwake(); });
document.addEventListener('DOMContentLoaded', function () {
    if (!window.pkQr) return;
    var img = pkQr.image(LQ_URL, { logo: LQ_ICON, margin: 2, alt: 'QR code to join the league' });
    if (img) document.getElementById('lqImg').replaceChildren(img);
});
</script>
<script src="/pk-dispatch.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/pk-dispatch.js') ?: 0)) ?>" defer></script>
</body>
</html>
