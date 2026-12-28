<?php
/**
 * Shareable league invite handler.
 * URL: /join_league.php?code=XYZ (the league's own link, on the owner's Settings tab)
 *      /join_league.php?ref=ABC  (a member's own link, issues 150 and 181: the join or
 *                                 the request records who brought the person in)
 *
 * - Not logged in → redirects to /login.php with a return URL so the invite completes after auth.
 * - Logged in + auto-approval league → adds the user as a member immediately.
 * - Logged in + manual-approval league → creates a pending join request.
 * - Already a member → sends to the league page.
 * - Invalid / hidden-without-access code → friendly error page.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/sms.php'; // for shorten_url()

$db   = get_db();
$site = get_setting('site_name', 'Game Night');
$code = trim($_GET['code'] ?? '');
$ref  = strtolower(trim($_GET['ref'] ?? ''));

$league = null;
$referrer_id = 0; $referrer = '';
if ($code !== '') {
    $s = $db->prepare('SELECT * FROM leagues WHERE invite_code = ? LIMIT 1');
    $s->execute([$code]);
    $league = $s->fetch() ?: null;
    $s->closeCursor();
} elseif ($ref !== '') {
    // A member's own link: it works while they are in the league and may
    // invite (members only while the owner allows it).
    if ($hit = league_ref_lookup($db, $ref)) {
        $league = $hit['league']; $referrer_id = $hit['referrer_id']; $referrer = $hit['referrer'];
    }
}
// The link this page answers to, for the form and the sign-in round trip.
$selfUrl = '/join_league.php?' . ($code !== '' ? 'code=' . urlencode($code) : 'ref=' . urlencode($ref));

$current = current_user();

// Not found
if (!$league) {
    http_response_code(404);
    $message_title = 'Invite not found';
    $message_body  = $ref !== '' && $code === ''
        ? 'This invite link no longer works. Ask whoever sent it for a fresh one.'
        : 'This invite link is invalid or has been regenerated. Ask the league owner for a fresh link.';
    render_page($site, $message_title, $message_body);
    exit;
}

// Not logged in → bounce through login with a return path that brings them back here.
if (!$current) {
    $ret = $selfUrl;
    header('Location: /login.php?redirect=' . urlencode($ret));
    exit;
}

$uid = (int)$current['id'];
$league_id = (int)$league['id'];

// Already a member
if (league_role($league_id, $uid) !== null) {
    header('Location: /league.php?id=' . $league_id);
    exit;
}

// Joining is a state change, so it needs an explicit POST with a CSRF token.
// On a bare GET this used to insert straight into league_members: one top-level
// navigation (SameSite=Lax still sends the cookie) silently made the victim a
// member of an attacker-owned league, and a league owner can export every
// member's email and phone. Same GET-renders / POST-writes split that rsvp.php,
// verify_email.php and poll.php already use.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
    $auto = $league['approval_mode'] === 'auto';
    $body = '<p>' . ($referrer !== '' ? '<strong>' . htmlspecialchars($referrer) . '</strong> invited you' : 'You have been invited') . ' to join <strong>' . htmlspecialchars($league['name']) . '</strong>.</p>'
          . '<p style="color:var(--fg-64748b, #64748b);font-size:.9rem">'
          . ($auto ? 'Joining adds you to the league straight away.'
                   : 'Your request will be sent to the league owner for approval.')
          . ' The owner will be able to see your account\'s email address and phone number.</p>'
          . '<form method="post" action="' . htmlspecialchars($selfUrl) . '" style="margin-top:1rem">'
          . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">'
          . ($auto ? '' : '<label for="jlMsg" class="jl-label">A note for the league owner (optional): who you are and where you are from.</label>'
                        . '<textarea id="jlMsg" name="message" class="jl-text" maxlength="500" rows="3"></textarea>')
          . '<button type="submit" class="jl-btn">'
          . ($auto ? 'Join league' : 'Request to join')
          . '</button></form>';
    render_page($site, $auto ? 'Join league' : 'Request to join', $body, '/leagues.php', 'Not now', true);
    exit;
}

// Handle the join based on approval mode.
if ($league['approval_mode'] === 'auto') {
    $db->prepare('INSERT INTO league_members (league_id, user_id, role, invited_by, invited_at, referred_by) VALUES (?, ?, ?, NULL, CURRENT_TIMESTAMP, ?)')
        ->execute([$league_id, $uid, 'member', $referrer_id ?: null]);
    // The host may have added them by hand too: fold that row in (v1.53.1).
    league_fold_pending($db, $uid, $league_id);
    db_log_activity($uid, "joined league id=$league_id via invite link (auto-approve)" . ($referrer_id ? " from user #$referrer_id" : ''));

    // The owner is told, by the league's own switch (v1.53.4), and so is the
    // member whose link it was.
    if ($referrer_id) league_tell_joined($db, $league_id, $uid, 'ref', $referrer_id);
    else league_tell_joined($db, $league_id, $uid, 'link');

    header('Location: /league.php?id=' . $league_id);
    exit;
}

// Manual: create a pending join request if one doesn't already exist.
// The person's own note for the owner (v1.64.0), 500 characters like the button's.
$note = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 500);
$chk = $db->prepare("SELECT 1 FROM league_join_requests WHERE league_id = ? AND user_id = ? AND status = 'pending'");
$chk->execute([$league_id, $uid]);
if (!db_val($chk)) {
    try {
        $db->prepare(
            "INSERT INTO league_join_requests (league_id, user_id, message, status, referred_by) VALUES (?, ?, ?, 'pending', ?)"
        )->execute([$league_id, $uid, $note !== '' ? $note : 'Requested via invite link.', $referrer_id ?: null]);
    } catch (Throwable $e) { /* duplicate → fine */ }
    db_log_activity($uid, "requested to join league id=$league_id via invite link" . ($referrer_id ? " from user #$referrer_id" : ''));
    $viaTxt  = $referrer !== '' ? ' with ' . $referrer . '\'s invite link' : ' via invite link';

    // Notify owner + managers
    $reviewUrl = get_site_url() . '/league.php?id=' . $league_id . '&tab=requests';
    if (get_setting('url_shortener_enabled') === '1') { $reviewUrl = shorten_url($reviewUrl); }
    $approvers = $db->prepare("SELECT user_id FROM league_members WHERE league_id = ? AND role IN ('owner','manager') AND user_id IS NOT NULL");
    $approvers->execute([$league_id]);
    foreach ($approvers->fetchAll() as $a) {
        $u = $db->prepare('SELECT username, email, phone, preferred_contact FROM users WHERE id = ?');
        $u->execute([(int)$a['user_id']]);
        if ($row = db_one($u)) {
            send_notification(
                $row['username'] ?? '',
                $row['email']    ?? '',
                $row['phone']    ?? '',
                $row['preferred_contact'] ?? 'email',
                'New join request for ' . $league['name'],
                $current['username'] . ' requested to join "' . $league['name'] . '"' . $viaTxt . '.' . ($note !== '' ? ' They said: "' . mb_substr($note, 0, 160) . '"' : '') . ' Review: ' . $reviewUrl,
                '<p><strong>' . htmlspecialchars($current['username']) . '</strong> requested to join <strong>' . htmlspecialchars($league['name']) . '</strong>' . htmlspecialchars($viaTxt) . '.</p>'
                . ($note !== '' ? '<p><em>They said:</em> ' . htmlspecialchars($note, ENT_QUOTES | ENT_SUBSTITUTE) . '</p>' : '')
                . '<p><a href="' . htmlspecialchars($reviewUrl) . '">Review request</a></p>'
            );
        }
    }
}

render_page($site,
    'Request sent',
    'Your request to join <strong>' . htmlspecialchars($league['name']) . '</strong> has been sent. You\'ll be notified when the league owner approves it.',
    '/leagues.php?tab=requests',
    'View my requests'
);
exit;

function render_page(string $site, string $title, string $body_html, string $action_url = '/', string $action_label = 'Home', bool $quiet_action = false): void { ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?> — <?= htmlspecialchars($site) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .jl-wrap { max-width: 520px; margin: 3rem auto; padding: 0 1rem; }
        .jl-card { background: var(--bg-ffffff, #ffffff); border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 10px; padding: 1.75rem; text-align: center; }
        .jl-card h1 { margin: 0 0 .75rem; font-size: 1.3rem; }
        .jl-card p  { color: var(--fg-475569, #475569); margin: 0 0 1rem; }
        .jl-btn { background: #2563eb; color: #fff; padding: .55rem 1.2rem; border-radius: 6px; text-decoration: none; font-weight: 600; display: inline-block;
                  border: none; font: inherit; font-weight: 600; font-size: 1rem; cursor: pointer; min-height: 44px; }
        .jl-btn:hover { background: #1d4ed8; }
        .jl-label { display: block; text-align: left; font-size: .85rem; color: var(--fg-475569, #475569); margin-bottom: .3rem; }
        .jl-text { display: block; width: 100%; box-sizing: border-box; margin-bottom: 1rem; padding: .5rem .6rem; border: 1.5px solid var(--bd-cbd5e1, #cbd5e1); border-radius: 8px; font: inherit; font-size: .95rem; background: var(--bg-ffffff, #ffffff); color: var(--fg-1e293b, #1e293b); }
        /* "Not now" beside the join button: a plain link, so the join is the one obvious press. */
        .jl-quiet { color: var(--fg-64748b, #64748b); font-size: .9rem; text-decoration: underline; }
    </style>
</head>
<body>
<div class="jl-wrap">
    <div class="jl-card">
        <h1><?= htmlspecialchars($title) ?></h1>
        <p><?= $body_html ?></p>
        <a class="<?= $quiet_action ? 'jl-quiet' : 'jl-btn' ?>" href="<?= htmlspecialchars($action_url) ?>"><?= htmlspecialchars($action_label) ?></a>
    </div>
</div>
</body>
</html>
<?php }
