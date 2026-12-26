<?php
/**
 * League invite landing page.
 * URL: /league_invite.php?token=XYZ
 *
 * Looks up a pending league_members row by invite_token. A signed-in viewer is
 * asked first ("Join <league>?") and the row is linked to them only when they
 * press Join: a POST with a CSRF token. Opening the link changes nothing.
 * Otherwise, bounce the visitor to /register.php with their contact info pre-filled
 * — the signup hook in auth.php will claim the pending row automatically.
 */
require_once __DIR__ . '/auth.php';

$db    = get_db();
$token = trim($_GET['token'] ?? '');
$site  = get_setting('site_name', 'Game Night');

$row = null;
if ($token !== '') {
    $s = $db->prepare(
        "SELECT lm.*, l.name AS league_name, l.description AS league_description
         FROM league_members lm
         JOIN leagues l ON l.id = lm.league_id
         WHERE lm.invite_token = ? AND lm.user_id IS NULL
         LIMIT 1"
    );
    $s->execute([$token]);
    $row = $s->fetch() ?: null;
    $s->closeCursor();
}

$current = current_user();

if (!$row) {
    http_response_code(404);
    // Fall through to render a friendly error (below).
} else {
    // Joining is a state change, so it takes a press of Join: a POST with a
    // CSRF token. From 1.59.2 until this fix the link joined on a bare GET
    // for any signed-in account, so a league owner could hand someone a link
    // (SameSite=Lax still sends the cookie on a clicked link) and one click
    // made them a member, with their email and phone on the owner's Members
    // tab. The same GET-renders / POST-writes split as join_league.php.
    $forMe = empty($row['invited_user_id']) || ($current && (int)$row['invited_user_id'] === (int)$current['id']);
    if ($current && !$forMe) {
        // An invitation addressed to one account is that account's alone.
        $mismatch = true;
        $mismatchAccount = true;
    } elseif ($current && league_role((int)$row['league_id'], (int)$current['id']) === null
              && ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify())) {
        $confirm = true;   // rendered below
    } elseif ($current) {
        // Pressed Join, or already a member (the hand-added row is only folded
        // into the membership they have, which shows the owner nothing new).
        // The link is the proof, whether or not the account's proven email or
        // phone matches the contact (a new number, say: v1.59.2, issue 202);
        // it is used up here (the link clears invite_token). The typed name
        // becomes the league's known-as name unless it is the screen name.
        league_link_pending($db, (int)$row['id'], (int)$current['id']);
        league_fold_pending($db, (int)$current['id'], (int)$row['league_id']);
        db_log_activity((int)$current['id'], 'accepted league invitation by its link (league id=' . (int)$row['league_id'] . ')');
        header('Location: /league.php?id=' . (int)$row['league_id']);
        exit;
    } else {
        // An invitation to an account: sign in first, then come back here.
        if (!empty($row['invited_user_id'])) {
            header('Location: /login.php?redirect=' . urlencode('/league_invite.php?token=' . $token));
            exit;
        }
        // Not logged in: send them to register with email pre-filled. Signup hook handles the claim.
        // The link comes back after sign-up, so an account made with other
        // details (a new phone) is still seen opening it (v1.59.2).
        $qs = http_build_query([
            'email'    => $row['contact_email'] ?? '',
            'phone'    => $row['contact_phone'] ?? '',
            'redirect' => '/league_invite.php?token=' . $token,
        ]);
        header('Location: /register.php?' . $qs);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invitation — <?= htmlspecialchars($site) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .li-wrap { max-width: 520px; margin: 3rem auto; padding: 0 1rem; }
        .li-card { background: var(--bg-ffffff, #ffffff); border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 10px; padding: 1.5rem; text-align: center; }
        .li-card h1 { font-size: 1.35rem; margin: 0 0 .75rem; color: var(--fg-1e293b, #1e293b); }
        .li-card p  { color: var(--fg-64748b, #64748b); margin: 0 0 1rem; font-size: .95rem; }
        .li-btn { background: #2563eb; color: #fff; padding: .55rem 1.1rem; border-radius: 6px; text-decoration: none; font-weight: 600; display: inline-block; border: 0; font-size: 1rem; font-family: inherit; cursor: pointer; }
        .li-note { font-size: .88rem; }
        .li-skip { display: inline-block; margin-top: .9rem; color: var(--fg-64748b, #64748b); font-size: .9rem; }
    </style>
</head>
<body>
<div class="li-wrap">
    <div class="li-card">
        <?php if (!$row): ?>
            <h1>Invitation not found</h1>
            <p>This invite link is invalid, expired, or has already been accepted.</p>
            <a class="li-btn" href="/">Home</a>
        <?php elseif (!empty($confirm)): ?>
            <h1>Join <?= htmlspecialchars((string)$row['league_name'], ENT_QUOTES | ENT_SUBSTITUTE) ?>?</h1>
            <p>You have been invited to join <strong><?= htmlspecialchars((string)$row['league_name'], ENT_QUOTES | ENT_SUBSTITUTE) ?></strong>. You are signed in as <strong><?= htmlspecialchars((string)$current['username'], ENT_QUOTES | ENT_SUBSTITUTE) ?></strong>.</p>
            <p class="li-note">Joining adds you to the league straight away. The owner will be able to see your account's email address and phone number.</p>
            <form method="post" action="/league_invite.php?token=<?= htmlspecialchars(rawurlencode($token), ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                <button type="submit" class="li-btn" id="liJoin">Join league</button>
            </form>
            <a class="li-skip" href="/leagues.php">Not now</a>
        <?php elseif (!empty($mismatch)): ?>
            <h1>Account mismatch</h1>
            <?php if (!empty($mismatchAccount)): ?>
            <p>This invitation was sent to a different account than the one you are signed in with.</p>
            <?php else: ?>
            <p>This invitation was sent to <strong><?= htmlspecialchars($row['contact_email'] ?: $row['contact_phone']) ?></strong>, which doesn't match your current account.</p>
            <?php endif; ?>
            <p>If that email or phone is on your profile but not yet verified, verify it in <a href="/settings.php">Settings</a> and open the link again. Otherwise <a href="/logout.php">sign out</a> and use the invite link again, or ask the league owner to send a new invite.</p>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
