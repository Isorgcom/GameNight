<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_posts.php';
require_once __DIR__ . '/sms.php'; // shorten_url() used in share-panel render and league invite flows

$current   = require_login();
$db        = get_db();
$site_name = get_setting('site_name', 'Game Night');
$uid       = (int)$current['id'];
$isAdmin   = ($current['role'] ?? '') === 'admin';

$league_id = (int)($_GET['id'] ?? 0);
if ($league_id <= 0) { header('Location: /leagues.php'); exit; }

$L = $db->prepare('SELECT * FROM leagues WHERE id = ?');
$L->execute([$league_id]);
$league = $L->fetch();
$L->closeCursor();
if (!$league) { http_response_code(404); echo 'League not found'; exit; }

$myRole = league_role($league_id, $uid);
$canViewHidden = $isAdmin || $myRole !== null;
if ((int)$league['is_hidden'] === 1 && !$canViewHidden) {
    http_response_code(403);
    $denyReason = 'hidden_non_member';
    require __DIR__ . '/_league_denied.php';
    exit;
}

$canManageMembers = $isAdmin || in_array($myRole, ['owner', 'manager'], true);
$isOwner          = $isAdmin || $myRole === 'owner';
$canPost          = user_can_author_league_post($db, $league_id, $uid, $isAdmin);

// Rules post lookup: shown as a prominent button in the header when present.
$rulesStmt = $db->prepare('SELECT id, title, content, created_at, author_id, league_id, is_rules_post FROM posts WHERE league_id = ? AND is_rules_post = 1 AND hidden = 0 LIMIT 1');
$rulesStmt->execute([$league_id]);
$rulesPost = $rulesStmt->fetch() ?: null;
$rulesStmt->closeCursor();

// ── CSV Export (must happen before any output) ────────────────────────────────
if ($canManageMembers && (($_GET['action'] ?? '') === 'export_members')) {
    $rows = $db->prepare(
        "SELECT lm.role, lm.joined_at, lm.invited_at, lm.known_as,
                u.username, u.email, u.phone,
                lm.contact_name, lm.contact_email, lm.contact_phone,
                CASE WHEN lm.user_id IS NULL THEN 'pending' ELSE 'linked' END AS status
         FROM league_members lm
         LEFT JOIN users u ON u.id = lm.user_id
         WHERE lm.league_id = ?
         ORDER BY CASE lm.role WHEN 'owner' THEN 0 WHEN 'manager' THEN 1 ELSE 2 END,
                  LOWER(COALESCE(u.username, lm.contact_name))"
    );
    $rows->execute([$league_id]);
    $rows = $rows->fetchAll();

    $safeName = preg_replace('/[^a-zA-Z0-9]+/', '_', $league['name']);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="league_' . $safeName . '_members_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['name', 'known_as', 'email', 'phone', 'role', 'status', 'joined_at', 'invited_at']);
    foreach ($rows as $r) {
        // csv_cell(): a typed name or address never opens as a formula.
        fputcsv($out, array_map('csv_cell', [
            $r['username'] ?? $r['contact_name'] ?? '',
            $r['known_as'] ?? '',
            $r['email']    ?? $r['contact_email'] ?? '',
            $r['phone']    ?? $r['contact_phone'] ?? '',
            $r['role'],
            $r['status'],
            $r['joined_at']  ?? '',
            $r['invited_at'] ?? '',
        ]));
    }
    fclose($out);
    exit;
}

// ── CSV Import (also pre-output; redirects back on completion) ────────────────
// ── Seasons: manager-defined date windows for standings/champions ─────────────
if ($canManageMembers && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'season_add') {
    $back = '/league.php?id=' . $league_id . '&tab=stats';
    if (!csrf_verify()) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid request token.'];
        header('Location: ' . $back); exit;
    }
    // The rules for a season (and the insert) are in svc/leagues.php, shared with the API.
    require_once __DIR__ . '/svc/leagues.php';
    $res = gn_season_add($db, gn_web_actor($current), $league_id, [
        'name' => (string)($_POST['season_name'] ?? ''), 'start_date' => (string)($_POST['season_start'] ?? ''), 'end_date' => (string)($_POST['season_end'] ?? ''),
    ]);
    if (empty($res['ok'])) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => (string)$res['message']];
        header('Location: ' . $back); exit;
    }
    $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Season added.'];
    header('Location: ' . $back . '&range=season:' . (int)$res['season']['id']); exit;
}
if ($canManageMembers && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'season_delete') {
    $back = '/league.php?id=' . $league_id . '&tab=stats';
    if (!csrf_verify()) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid request token.'];
        header('Location: ' . $back); exit;
    }
    require_once __DIR__ . '/svc/leagues.php';
    gn_season_delete($db, gn_web_actor($current), $league_id, (int)($_POST['season_id'] ?? 0));
    $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Season deleted.'];
    header('Location: ' . $back); exit;
}

if ($canManageMembers && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_members') {
    if (!csrf_verify()) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid request token.'];
        header('Location: /league.php?id=' . $league_id . '&tab=members'); exit;
    }
    $file = $_FILES['csv_file'] ?? null;
    if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No file uploaded.'];
        header('Location: /league.php?id=' . $league_id . '&tab=members'); exit;
    }

    $send_invites = !empty($_POST['send_invites']);
    $handle = fopen($file['tmp_name'], 'r');
    $header = fgetcsv($handle);
    // Detect columns by header (case-insensitive). Fall back to first three cols in order.
    $colIdx = ['name' => 0, 'email' => 1, 'phone' => 2];
    if ($header) {
        $normalized = array_map(function ($h) { return strtolower(trim((string)$h)); }, $header);
        foreach (['name','email','phone'] as $key) {
            $match = array_search($key, $normalized, true);
            if ($match === false && $key === 'name') {
                $match = array_search('display_name', $normalized, true);
                if ($match === false) $match = array_search('username', $normalized, true);
            }
            if ($match !== false) $colIdx[$key] = (int)$match;
        }
    }

    $lname = (string)$league['name'];
    $imported = 0; $linked = 0; $pending = 0; $skipped = 0; $errors = [];

    while (($row = fgetcsv($handle)) !== false) {
        $name  = trim((string)($row[$colIdx['name']]  ?? ''));
        $email = strtolower(trim((string)($row[$colIdx['email']] ?? '')));
        $phoneRaw = trim((string)($row[$colIdx['phone']] ?? ''));
        $phone = $phoneRaw !== '' ? normalize_phone($phoneRaw) : '';

        if ($name === '' && $email === '' && $phone === '') continue;     // blank line
        if ($name === '')                    { $errors[] = 'missing name ' . ($email ?: $phone); continue; }
        if ($email === '' && $phone === '')  { $errors[] = $name . ' (no email/phone)'; continue; }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors[] = $name . ' (bad email)'; continue; }

        // Does a user account exist for this email/phone?
        $existing = null;
        if ($email !== '') {
            $u = $db->prepare('SELECT id, username, email, phone, preferred_contact FROM users WHERE LOWER(email) = ? LIMIT 1');
            $u->execute([$email]);
            $existing = $u->fetch() ?: null;
            $u->closeCursor();   // finished before the writes below (see db_append() in db.php)
        }
        if (!$existing && $phone !== '') {
            $u = $db->prepare('SELECT id, username, email, phone, preferred_contact FROM users WHERE phone = ? LIMIT 1');
            $u->execute([$phone]);
            $existing = $u->fetch() ?: null;
            $u->closeCursor();
        }

        if ($existing) {
            // A registered account is invited (accept link), never enrolled outright.
            // One row the database was too busy to take is reported with the
            // other rows that could not be imported; the rest of the file still goes.
            try {
                $res = league_invite_account($db, $league_id, (int)$existing['id'], $email, $phone, $uid, $send_invites);
            } catch (PDOException $e) {
                if (!db_is_lock_error($e)) throw $e;
                $errors[] = $name . ' (the site was busy, try this one again)';
                continue;
            }
            if ($res === 'invited') { $linked++; $imported++; } else { $skipped++; }
            continue;
        }

        // Duplicate pending row for this email?
        if ($email !== '') {
            $dup = $db->prepare('SELECT 1 FROM league_members WHERE league_id = ? AND user_id IS NULL AND LOWER(contact_email) = ? LIMIT 1');
            $dup->execute([$league_id, $email]);
            if (db_val($dup)) { $skipped++; continue; }
        }

        $token = bin2hex(random_bytes(16));
        try {
            $db->prepare(
                "INSERT INTO league_members (league_id, user_id, role, contact_name, contact_email, contact_phone, invited_by, invited_at, invite_token)
                 VALUES (?, NULL, 'member', ?, ?, ?, ?, CURRENT_TIMESTAMP, ?)"
            )->execute([$league_id, $name, $email ?: null, $phone ?: null, $uid, $token]);
            $pending++; $imported++;
            if ($send_invites) {
                $inviteUrl = get_site_url() . '/league_invite.php?token=' . $token;
                if (get_setting('url_shortener_enabled') === '1') { $inviteUrl = shorten_url($inviteUrl); }
                send_notification(
                    $name, $email, $phone,
                    $email !== '' ? 'email' : 'sms',
                    'Invitation to join ' . $lname,
                    'You have been invited to join the league "' . $lname . '". Sign up: ' . $inviteUrl,
                    '<p>Hi ' . htmlspecialchars($name) . ',</p>'
                    . '<p>You have been invited to join the league <strong>' . htmlspecialchars($lname) . '</strong>.</p>'
                    . '<p><a href="' . htmlspecialchars($inviteUrl) . '">Accept invite &amp; sign up</a></p>'
                );
            }
        } catch (Throwable $e) { $errors[] = $name; }
    }
    fclose($handle);

    $msg = "Imported $imported ($linked accounts invited, $pending pending contacts).";
    if ($skipped) $msg .= " Skipped $skipped (already a member or invited).";
    if ($errors)  $msg .= ' Errors: ' . implode(', ', array_slice($errors, 0, 5)) . (count($errors) > 5 ? '…' : ''); // escaped at render
    $_SESSION['flash'] = ['type' => $imported > 0 ? 'success' : 'error', 'msg' => $msg];
    header('Location: /league.php?id=' . $league_id . '&tab=members');
    exit;
}

$allowed_tabs = ['members', 'events', 'posts', 'stats', 'requests', 'settings', 'rules', 'api'];
// Events is the first tab and the one a league opens on (issue 205): a member
// arriving at a league usually wants the next game. Posts links carry tab=posts.
$tab = $_GET['tab'] ?? 'events';
if (!in_array($tab, $allowed_tabs, true)) $tab = 'events';
if ($tab === 'requests' && !$canManageMembers) $tab = 'events';
if ($tab === 'settings' && !$isOwner)          $tab = 'events';
if ($tab === 'api'      && !$isOwner)          $tab = 'events';

// Membership gate: a visible (non-hidden) league still exposes its member-only
// content — posts, roster, events, stats, rules — to members and admins only.
// (Hidden leagues are blocked entirely above.) A non-member gets a preview with
// a pointer to join. Without this, any logged-in user could read a league's
// posts, comment threads, member roster, and leaderboard via ?id=…&tab=….
$isMember = ($myRole !== null) || $isAdmin;
if (!$isMember) $tab = 'preview';

// Load members (includes pending contacts — rows with user_id IS NULL)
$mStmt = $db->prepare(
    "SELECT lm.*,
            u.username         AS user_username,
            u.email            AS user_email,
            u.phone            AS phone,
            COALESCE(lm.known_as, u.username, lm.contact_name) AS display_name,
            COALESCE(NULLIF(rm.known_as, ''), ru.username) AS referrer
     FROM league_members lm
     LEFT JOIN users u ON u.id = lm.user_id
     LEFT JOIN users ru ON ru.id = lm.referred_by
     LEFT JOIN league_members rm ON rm.league_id = lm.league_id AND rm.user_id = lm.referred_by
     WHERE lm.league_id = ?
     ORDER BY CASE lm.role WHEN 'owner' THEN 0 WHEN 'manager' THEN 1 ELSE 2 END,
              CASE WHEN lm.user_id IS NULL THEN 1 ELSE 0 END,
              LOWER(COALESCE(u.username, lm.contact_name))"
);
$mStmt->execute([$league_id]);
$members = $mStmt->fetchAll();
// Pending contacts on the roster, for the bulk resend bar.
$pendingCount = count(array_filter($members, fn($m) => empty($m['user_id'])));
// "2 hours ago" for a UTC time from the database (the Members tab's
// reminder line and the resend button's question).
const LG_VIA = ['email' => ' by email', 'text' => ' by text', 'both' => ' by email and text', 'whatsapp' => ' by WhatsApp'];
function lg_ago(?string $utc): string {
    $t = $utc ? strtotime($utc . ' UTC') : false;
    if (!$t) return '';
    $d = max(0, time() - $t);
    if ($d < 90)     return 'just now';
    if ($d < 5400)   return round($d / 60) . ' minutes ago';
    if ($d < 129600) { $h = (int)round($d / 3600); return $h . ($h === 1 ? ' hour ago' : ' hours ago'); }
    $dd = (int)round($d / 86400); return $dd . ($dd === 1 ? ' day ago' : ' days ago');
}
// The league's known-as names by account id (v1.13.0): post and comment
// authors are shown as "screen name (known as)" like everywhere else here.
$knownById = [];
foreach ($members as $_m) { if (!empty($_m['user_id']) && !empty($_m['known_as']) && (string)$_m['known_as'] !== (string)($_m['user_username'] ?? '')) $knownById[(int)$_m['user_id']] = (string)$_m['known_as']; }
$knownTag = function ($uid) use ($knownById): string { $k = $knownById[(int)$uid] ?? ''; return $k !== '' ? ' <span class="pk-known" title="Known as">(' . htmlspecialchars($k) . ')</span>' : ''; };
// The league's switch (v1.58.0): lead with the known-as name, screen name in the tag.
$knownFirst = max(0, min(2, (int)($league['known_as_first'] ?? 0)));   // 0 screen name first, 1 known-as first, 2 known-as only
$lgName = function (string $name, $uid) use ($knownById, $knownFirst): string { return league_name_html($name, $knownById[(int)$uid] ?? null, $knownFirst, 'Known as'); };

// Load events visible to viewer (scoped to this league)
$vis = event_visibility_sql('e', $uid);
$evStmt = $db->prepare(
    "SELECT e.id, e.title, e.start_date, e.end_date,
            e.start_time, e.end_time, e.color, e.visibility, e.cancelled_at
     FROM events e
     WHERE e.league_id = ? AND {$vis['sql']}
     ORDER BY e.start_date ASC, e.start_time ASC"
);
$evStmt->execute(array_merge([$league_id], $vis['params']));
$leagueEvents = $evStmt->fetchAll();

// Split into upcoming / past using full datetime (mirrors my_events.php)
$ev_local_tz = new DateTimeZone(get_setting('timezone', 'UTC'));
$ev_viewer_tz = new DateTimeZone(display_timezone());
$ev_now      = new DateTime('now', $ev_local_tz);
// Enrich each event with viewer-tz formatted time strings for display below.
foreach ($leagueEvents as &$_e) { $_e = event_display_times($_e, $ev_local_tz, $ev_viewer_tz); }
unset($_e);

$allowed_past_lg = [7, 14, 30, 60, 90, 180, 365];
$lg_past_days = (int)($_GET['past_days'] ?? 30);
if (!in_array($lg_past_days, $allowed_past_lg, true)) $lg_past_days = 30;
$lg_cutoff_past = (clone $ev_now)->modify("-{$lg_past_days} days")->format('Y-m-d');

$leagueUpcoming = [];
$leaguePast     = [];
foreach ($leagueEvents as $ev) {
    $end_t  = $ev['end_time'] ?: $ev['start_time'] ?: '23:59';
    $end_d  = $ev['end_date'] ?: $ev['start_date'];
    $end_dt = new DateTime($end_d . ' ' . $end_t, $ev_local_tz);
    // No end time: assume a running game night lasts 4 hours so it stays in
    // Upcoming while it's plausibly still going (mirrors my_events.php).
    if (empty($ev['end_time']) && !empty($ev['start_time'])) $end_dt->modify('+4 hours');
    if ($end_dt >= $ev_now) {
        $leagueUpcoming[] = $ev;
    } elseif ($ev['start_date'] >= $lg_cutoff_past) {
        $leaguePast[] = $ev;
    }
}
// Past section: most recent first
usort($leaguePast, function($a, $b) use ($ev_local_tz) {
    $da = new DateTime($a['start_date'] . ' ' . ($a['start_time'] ?? '00:00'), $ev_local_tz);
    $dbt = new DateTime($b['start_date'] . ' ' . ($b['start_time'] ?? '00:00'), $ev_local_tz);
    return $dbt <=> $da;
});

// Load join requests (only if manager+)
$requests = [];
if ($canManageMembers) {
    $rqStmt = $db->prepare(
        "SELECT r.*, u.username, u.created_at AS user_since,
                (SELECT COUNT(*) FROM league_members om WHERE om.user_id = r.user_id) AS other_leagues,
                COALESCE(NULLIF(rm.known_as, ''), ru.username) AS referrer
         FROM league_join_requests r
         JOIN users u ON u.id = r.user_id
         LEFT JOIN users ru ON ru.id = r.referred_by
         LEFT JOIN league_members rm ON rm.league_id = r.league_id AND rm.user_id = r.referred_by
         WHERE r.league_id = ? AND r.status = 'pending'
         ORDER BY r.requested_at ASC"
    );
    $rqStmt->execute([$league_id]);
    $requests = $rqStmt->fetchAll();
}

$csrf = csrf_token();
$member_count = count($members);

// Inviting people (issues 150 and 181): the owner and managers always, a
// member when the owner allows it. Each has their own link, made the first
// time they open the Members tab; the owner's Settings tab keeps the league's
// own link. Both can be shown as a QR code or printed (league_qr.php).
$lgCanInvite = $myRole !== null && league_can_invite($league, $myRole);
$lgMyInvite  = '';
if ($lgCanInvite && $tab === 'members') {
    $__rc = league_ref_code($db, $league_id, $uid);
    // Through the URL shortener, like the league's own link (cached in
    // short_links, so Short.io is asked once per member's link).
    if ($__rc) { require_once __DIR__ . '/sms.php'; $lgMyInvite = shorten_url(league_ref_url($__rc)); }
}
$lgAuto = ($league['approval_mode'] ?? '') === 'auto';

// Groups: named sets of this league's members, for its owner and managers
// (svc/groups.php). A plain member never sees them or their names.
$lgGroups = []; $lgChips = [];
if ($canManageMembers && $tab === 'members') {
    require_once __DIR__ . '/svc/groups.php';
    $lgGroups = gn_groups_list($db, gn_web_actor($current), ['league_id' => $league_id, 'people' => true])['groups'] ?? [];
    foreach ($lgGroups as $_g) foreach ($_g['people'] as $_p) $lgChips[(int)$_p['member_id']][] = $_g['name'];
}
// Pending rows that look like a member who has joined: the same person
// listed twice, offered to the owner or manager to merge (v1.53.1, issue 153).
$lgAlike = ($canManageMembers && $tab === 'members') ? league_pending_lookalikes($db, $league_id) : [];
const LG_ALIKE_WHY = ['invited' => 'invited to their account', 'phone' => 'same phone', 'email' => 'same email', 'name' => 'same name'];

// ── Stats data (only when the Stats tab is active) ────────────────────
$leaderboard = [];
$myStats     = null;
$_st_range   = 'all';
$_st_from_in = '';
$_st_to_in   = '';
$_st_from_date = null;
$_st_to_date   = null;
$_st_seasons   = [];
$_st_season    = null;

if ($tab === 'stats') {
    // Manager-defined seasons, selectable as pseudo-ranges ("season:<id>").
    $ssStmt = $db->prepare('SELECT * FROM league_seasons WHERE league_id = ? ORDER BY start_date DESC, id DESC');
    $ssStmt->execute([$league_id]);
    $_st_seasons = $ssStmt->fetchAll();
    $_st_season  = null;

    $allowed_ranges = ['7', '30', '90', '365', 'ytd', 'all', 'custom'];
    $_st_range   = $_GET['range'] ?? 'all';
    $_st_from_in = trim($_GET['from'] ?? '');
    $_st_to_in   = trim($_GET['to']   ?? '');
    if (preg_match('/^season:(\d+)$/', $_st_range, $_sm)) {
        foreach ($_st_seasons as $_s) {
            if ((int)$_s['id'] === (int)$_sm[1]) { $_st_season = $_s; break; }
        }
        if (!$_st_season) $_st_range = 'all';
    } elseif (!in_array($_st_range, $allowed_ranges, true)) {
        $_st_range = 'all';
    }

    $tz    = new DateTimeZone(get_setting('timezone', 'UTC'));
    $today = new DateTime('now', $tz);

    if ($_st_season) {
        $_st_from_date = DateTime::createFromFormat('Y-m-d', $_st_season['start_date'], $tz) ?: null;
        $_st_to_date   = DateTime::createFromFormat('Y-m-d', $_st_season['end_date'],   $tz) ?: null;
    } elseif ($_st_range === 'custom') {
        $_st_from_date = DateTime::createFromFormat('Y-m-d', $_st_from_in, $tz) ?: null;
        $_st_to_date   = DateTime::createFromFormat('Y-m-d', $_st_to_in,   $tz) ?: null;
    } elseif ($_st_range === 'ytd') {
        $_st_from_date = new DateTime($today->format('Y-01-01'), $tz);
        $_st_to_date   = $today;
    } elseif ($_st_range !== 'all') {
        $days = (int)$_st_range;
        $_st_from_date = (clone $today)->modify("-{$days} days");
        $_st_to_date   = $today;
    }

    $from_sql = $_st_from_date ? $_st_from_date->format('Y-m-d') : null;
    $to_sql   = $_st_to_date   ? $_st_to_date->format('Y-m-d')   : null;

    // Ranking metric (?rank=): score (tournament placement quality, default),
    // net (money won/lost), wins or points. The query itself, and the rule
    // that players under the minimum sort last, live in svc/stats.php, shared
    // with the player page, the public teaser and the API.
    require_once __DIR__ . '/svc/stats.php';
    $LB_MIN_GAMES = GN_STANDINGS_MIN_GAMES;
    $_st_rank = in_array($_GET['rank'] ?? 'score', ['score', 'net', 'wins', 'points'], true) ? ($_GET['rank'] ?? 'score') : 'score';
    $leaderboard = gn_standings_rows($db, $league_id, $from_sql, $to_sql, $_st_rank);

    $myKey = (string)$uid;
    foreach ($leaderboard as $row) {
        if ($row['player_key'] === $myKey) { $myStats = $row; break; }
    }
}

// Cents → signed short dollar string for the money columns ("+$40", "-$12.50").
function lg_money(int $cents): string {
    $v = abs($cents) / 100;
    $s = '$' . ($v == (int)$v ? number_format($v, 0) : number_format($v, 2));
    return ($cents < 0 ? '-' : ($cents > 0 ? '+' : '')) . $s;
}

function ordinal($n) {
    $n = (int)$n;
    if ($n <= 0) return '—';
    $s = ['th','st','nd','rd'];
    $v = $n % 100;
    return $n . ($s[($v - 20) % 10] ?? $s[$v] ?? $s[0]);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($league['name']) ?> — <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .lg-wrap { max-width: 960px; margin: 1.5rem auto; padding: 0 1rem; }
        .lg-head { background: var(--bg-ffffff, #ffffff); border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 10px; padding: 1.2rem; margin-bottom: 1rem; }
        .lg-head h1 { font-size: 1.5rem; font-weight: 700; margin: 0 0 .25rem; }
        .lg-head p { color: var(--fg-64748b, #64748b); margin: 0 0 .5rem; font-size: .9rem; }
        .lg-head .lg-meta { font-size: .8rem; color: var(--fg-64748b, #64748b); }
        .lg-pill { display: inline-block; font-size: .7rem; font-weight: 700; padding: .15rem .5rem; border-radius: 999px; background: var(--bg-e2e8f0, #e2e8f0); color: var(--fg-475569, #475569); }
        .lg-pill.hidden { background: var(--bg-fef3c7, #fef3c7); color: var(--fg-92400e, #92400e); }
        .lg-tabs { display: flex; gap: .25rem; border-bottom: 1.5px solid var(--bd-e2e8f0, #e2e8f0); margin-bottom: 1rem; overflow-x: auto; }
        .lg-tab { padding: .6rem 1rem; font-weight: 600; color: var(--fg-64748b, #64748b); border-bottom: 2.5px solid transparent; text-decoration: none; white-space: nowrap; }
        .lg-tab.active { color: var(--fg-2563eb, #2563eb); border-bottom-color: #2563eb; }
        /* Phones: the tabs as a grid of buttons, owner and manager tabs under Manage. */
        .lg-tabgrid { display: none; }
        @media (max-width: 720px) {
            .lg-tabs { display: none; }
            .lg-tabgrid { display: grid; grid-template-columns: repeat(3, 1fr); gap: .4rem; margin-bottom: 1rem; }
            .lg-tg { display: flex; align-items: center; justify-content: center; gap: .3rem; min-block-size: 44px; padding: .45rem .25rem;
                     border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 9px; background: var(--bg-ffffff, #ffffff);
                     color: var(--fg-475569, #475569); font: inherit; font-size: .82rem; font-weight: 600; text-align: center;
                     text-decoration: none; white-space: nowrap; cursor: pointer; }
            .lg-tg:hover { text-decoration: none; border-color: var(--bd-cbd5e1, #cbd5e1); }
            .lg-tg.active { background: #2563eb; border-color: #2563eb; color: #ffffff; }
            .lg-tg-mng { border-style: dashed; }
            .lg-tg-mng.active { border-style: solid; }
            .lg-tg-mng[aria-expanded="true"] span { display: inline-block; transform: rotate(180deg); }
            .lg-tg-panel { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(3, 1fr); gap: .4rem; padding: .4rem;
                           border: 1.5px dashed var(--bd-cbd5e1, #cbd5e1); border-radius: 10px; }
            .lg-tg-panel[hidden] { display: none; }
        }
        .lg-card { background: var(--bg-ffffff, #ffffff); border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 10px; padding: .9rem 1.1rem; margin-bottom: .5rem; display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; }
        .lg-btn { background: #2563eb; color: #fff; border: none; border-radius: 6px; padding: .4rem .8rem; font-size: .8rem; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; }
        .lg-btn:hover { background: #1d4ed8; }
        .lg-btn-ghost { background: transparent; color: var(--fg-475569, #475569); border: 1.5px solid var(--bd-cbd5e1, #cbd5e1); }
        .lg-btn-ghost:hover { background: var(--bg-f1f5f9, #f1f5f9); }
        .lg-btn-danger { background: #dc2626; }
        .lg-btn-danger:hover { background: #b91c1c; }
        .lg-role { font-size: .7rem; font-weight: 700; text-transform: uppercase; padding: .15rem .5rem; border-radius: 999px; }
        .lg-role-owner   { background: var(--bg-fef3c7, #fef3c7); color: var(--fg-92400e, #92400e); }
        .lg-role-manager { background: var(--bg-dbeafe, #dbeafe); color: var(--fg-1e40af, #1e40af); }
        .lg-role-member  { background: var(--bg-e2e8f0, #e2e8f0); color: var(--fg-475569, #475569); }
        .lg-actions { display: flex; gap: .4rem; flex-wrap: wrap; }
        .lg-empty { text-align: center; padding: 2rem; color: var(--fg-64748b, #64748b); }
        .lg-form label { display: block; margin-bottom: 1rem; font-weight: 600; color: var(--fg-334155, #334155); font-size: .9rem; }
        .lg-form input[type=text], .lg-form textarea, .lg-form select { width: 100%; padding: .5rem; border: 1.5px solid var(--bd-cbd5e1, #cbd5e1); border-radius: 6px; font: inherit; margin-top: .3rem; }
        .lg-form textarea { min-height: 80px; resize: vertical; }
        .lg-hint { font-size: .75rem; font-weight: normal; color: var(--fg-64748b, #64748b); }

        /* ── Groups of members (owner and managers) ── */
        .lg-group-list { list-style: none; margin: 0; padding: 0; border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 8px; overflow: hidden; background: var(--bg-ffffff, #ffffff); }
        .lg-group-list li + li { border-top: 1px solid var(--bd-e2e8f0, #e2e8f0); }
        .lg-group-list a { display: flex; align-items: baseline; gap: .75rem; padding: .55rem .75rem; text-decoration: none; color: var(--fg-1e293b, #1e293b); }
        .lg-group-list a:hover { background: var(--bg-f8fafc, #f8fafc); text-decoration: none; }
        .lg-group-name { font-weight: 700; color: var(--fg-2563eb, #2563eb); white-space: nowrap; }
        .lg-group-count { font-size: .8rem; font-weight: 600; color: var(--fg-475569, #475569); white-space: nowrap; }
        .lg-group-names { flex: 1; min-width: 0; font-size: .8rem; color: var(--fg-64748b, #64748b); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .lp-notify { display: flex; gap: .55rem; align-items: flex-start; margin-top: .75rem; padding: .6rem .75rem; border-radius: 8px; cursor: pointer;
                     background: var(--bg-f8fafc, #f8fafc); border: 1px solid var(--bd-e2e8f0, #e2e8f0); font-size: .85rem; color: var(--fg-1e293b, #1e293b); }
        .lp-notify input { margin-top: .2rem; width: 1rem; height: 1rem; flex: none; }
        .lp-notify-hint { display: block; font-size: .76rem; color: var(--fg-64748b, #64748b); margin-top: .15rem; }
        .lp-notify[hidden] { display: none; }
        .lp-rules { display: flex; gap: .65rem; align-items: flex-start; margin-top: .75rem; padding: .6rem .75rem; border-radius: 8px; cursor: pointer;
                    background: var(--bg-fffbeb, #fffbeb); border: 1px solid var(--bd-fde68a, #fde68a); font-size: .85rem; color: var(--fg-1e293b, #1e293b); }
        .lp-switch { appearance: none; -webkit-appearance: none; flex: none; inline-size: 44px; block-size: 26px; margin: 0; border-radius: 13px; background: #94a3b8; position: relative; cursor: pointer; transition: background .15s; }
        .lp-switch::after { content: ""; position: absolute; inset-block-start: 3px; inset-inline-start: 3px; inline-size: 20px; block-size: 20px; border-radius: 50%; background: #ffffff; box-shadow: 0 1px 2px rgba(15,23,42,.3); transition: translate .15s; }
        .lp-switch:checked { background: #d97706; }
        .lp-switch:checked::after { translate: 18px 0; }
        .lp-switch:focus-visible { outline: 3px solid #1d4ed8; outline-offset: 3px; }
        @media (forced-colors: active) { .lp-switch { appearance: auto; -webkit-appearance: auto; inline-size: auto; block-size: auto; } .lp-switch::after { display: none; } }
        @media (prefers-reduced-motion: reduce) { .lp-switch, .lp-switch::after { transition: none; } }
        .lp-sent { font-size: .7rem; font-weight: 600; color: var(--fg-1e40af, #1e40af); background: var(--bg-eff6ff, #eff6ff); border: 1px solid var(--bd-bfdbfe, #bfdbfe); border-radius: 999px; padding: .1rem .55rem; }
        .lp-sent.has-failed { color: var(--fg-92400e, #92400e); background: var(--bg-fffbeb, #fffbeb); border-color: var(--bd-fde68a, #fde68a); }
        .lg-chip { display: inline-block; font-size: .72rem; font-weight: 600; padding: .1rem .5rem; margin: .08rem .2rem .08rem 0; border-radius: 999px;
                   background: var(--bg-eff6ff, #eff6ff); color: var(--fg-1e40af, #1e40af); border: 1px solid var(--bd-bfdbfe, #bfdbfe); white-space: nowrap; }
        .mg-groups-col { min-width: 110px; }
        @media (max-width: 720px) {
            .lg-group-list a { flex-wrap: wrap; row-gap: .15rem; }
            .lg-group-names { flex-basis: 100%; }
        }

        /* ── Members spreadsheet-style grid ── */
        #membersGrid { border-collapse: collapse; width: 100%; font-size: .85rem; }
        #membersGrid th {
            background: var(--bg-f1f5f9, #f1f5f9); color: var(--fg-475569, #475569); font-weight: 600;
            font-size: .72rem; text-transform: uppercase; letter-spacing: .04em;
            padding: .55rem .75rem; border-bottom: 2px solid var(--bd-e2e8f0, #e2e8f0);
            border-right: 1px solid var(--bd-e2e8f0, #e2e8f0); text-align: left; white-space: nowrap;
            position: sticky; top: 0; z-index: 2;
        }
        #membersGrid td {
            padding: 0; border-bottom: 1px solid var(--bd-e2e8f0, #e2e8f0); border-right: 1px solid var(--bd-e2e8f0, #e2e8f0);
            vertical-align: middle;
        }
        #membersGrid tr:last-child td { border-bottom: none; }
        #membersGrid td:last-child, #membersGrid th:last-child { border-right: none; }
        #membersGrid tr:hover td { background: var(--bg-f8fafc, #f8fafc); }
        #membersGrid tr.mg-pending td { background: #fffbeb33; }
        /* Bulk resend (v1.52.0): the buttons in the Bulk card and the tick boxes on pending rows. */
        #mgResendSel[hidden] { display:none; }   /* .lg-btn's inline-block would beat the attribute */
        .mg-resend-status { flex-basis:100%; font-size:.8rem; color:var(--fg-475569, #475569); }
        .mg-resend-status:empty { display:none; }
        .mg-pick-wrap { display:inline-flex; align-items:center; gap:.35rem; cursor:pointer; }
        .mg-pick { width:16px; height:16px; margin:0; cursor:pointer; }
        /* A pending row's reminder status: how the last one went, or how this run is going. */
        .mg-sent { display:block; width:max-content; max-width:8.5rem; margin-top:.3rem; font-size:.72rem; font-weight:600; line-height:1.3; padding:.15rem .5rem; border-radius:8px; white-space:normal; }
        .mg-sent:empty { display:none; }
        .mg-sent.is-sent    { background:var(--bg-dcfce7, #dcfce7); color:var(--fg-166534, #166534); }
        .mg-sent.is-failed  { background:var(--bg-fee2e2, #fee2e2); color:var(--fg-b91c1c, #b91c1c); }
        .mg-sent.is-skipped { background:var(--bg-fef3c7, #fef3c7); color:var(--fg-92400e, #92400e); white-space:normal; }
        .mg-sent.is-sending { background:var(--bg-e2e8f0, #e2e8f0); color:var(--fg-475569, #475569); }
        #membersGrid tr.mg-pending:hover td { background: var(--bg-fef3c7, #fef3c7); }

        .mg-status-col { width: 90px;  text-align: center; }
        .mg-status-col, .mg-status-col + td { text-align: left; }
        .mg-status-col .lg-role { display: inline-block; margin-left: .5rem; }
        .mg-name-col   { min-width: 140px; }
        .mg-contact-col { min-width: 200px; }
        /* style.css stops every table cell wrapping at 1024px and under; this grid has to wrap to fit (v1.53.2). */
        #membersGrid td { white-space: normal; }
        #membersGrid .mg-cell-ro { overflow-wrap: break-word; }
        .mg-contact-col .mg-cell-input { display: block; padding: .3rem .6rem; }
        .mg-contact-col .mg-cell-ro { padding: .35rem .75rem; word-break: break-word; }
        .mg-line { display: block; }
        .mg-when-label { font-size: .68rem; text-transform: uppercase; letter-spacing: .04em; }
        .mg-ref, .lg-req-ref { font-size: .72rem; color: var(--fg-64748b, #64748b); margin-top: .15rem; }
        .lg-invite-hint { font-size: .82rem; color: var(--fg-64748b, #64748b); margin: 0 0 .65rem; }
        .lg-invite-row { display: flex; gap: .5rem; flex-wrap: wrap; align-items: center; }
        .lg-invite-row input { flex: 1; min-width: 240px; padding: .5rem .6rem; border: 1.5px solid var(--bd-cbd5e1, #cbd5e1); border-radius: 6px; font-family: ui-monospace, monospace; font-size: .8rem; background: var(--bg-f8fafc, #f8fafc); color: var(--fg-334155, #334155); }
        .lg-invite-flash { margin-top: .35rem; font-size: .78rem; color: var(--fg-16a34a, #16a34a); min-height: 1em; }
        /* The join QR, full screen (issue 181): the event page's share poster, in the league's words. */
        .pk-modal-overlay.lg-qr { z-index: 1300; padding: 1rem; overflow: hidden; align-items: center !important;
            background: radial-gradient(120% 70% at 50% 0%, #1d4ed8 0%, #1e1b4b 55%, #020617 100%) !important; }
        .lg-qr-suit { position: absolute; font-size: 9rem; line-height: 1; color: rgba(255,255,255,.06); pointer-events: none; user-select: none; }
        .lg-qr-suit.s1 { top: -1.5rem; left: -1rem; transform: rotate(-14deg); }
        .lg-qr-suit.s2 { top: 12%; right: -1.5rem; transform: rotate(18deg); color: rgba(248,113,113,.09); }
        .lg-qr-suit.s3 { bottom: 6%; left: -1.25rem; transform: rotate(12deg); }
        .lg-qr-suit.s4 { bottom: -2rem; right: 8%; transform: rotate(-10deg); color: rgba(248,113,113,.09); }
        .lg-qr-card { position: relative; background: var(--bg-ffffff, #ffffff); border-radius: 22px; overflow: hidden; text-align: center;
            width: min(92vw, 420px); max-height: calc(100vh - 2rem); max-height: calc(100dvh - 2rem); overflow-y: auto; box-sizing: border-box;
            box-shadow: 0 24px 60px rgba(0,0,0,.45), 0 0 0 1px rgba(255,255,255,.08); }
        .lg-qr-band { background: linear-gradient(135deg, #2563eb 0%, #7c3aed 100%); color: #fff; padding: 1.1rem 1.25rem 1rem; }
        .lg-qr-kicker { font-size: .72rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; opacity: .85; }
        .lg-qr-title { font-weight: 800; font-size: 1.45rem; line-height: 1.2; margin: .25rem 0 0; overflow-wrap: anywhere; }
        .lg-qr-body { padding: 1rem 1.25rem 1.2rem; }
        .lg-qr-frame { position: relative; margin: 0 auto; width: min(68vw, 280px, 46vh); padding: 12px; background: #ffffff; border-radius: 16px;
            box-shadow: 0 0 0 2px #e2e8f0, 0 6px 18px rgba(15,23,42,.12); }
        .lg-qr-frame::before, .lg-qr-frame::after { content: ''; position: absolute; width: 34px; height: 34px; border: 4px solid #2563eb; pointer-events: none; }
        .lg-qr-frame::before { top: -6px; left: -6px; border-right: 0; border-bottom: 0; border-top-left-radius: 18px; }
        .lg-qr-frame::after { bottom: -6px; right: -6px; border-left: 0; border-top: 0; border-bottom-right-radius: 18px; border-color: #7c3aed; }
        .lg-qr-frame img { width: 100%; height: auto; image-rendering: pixelated; display: block; }
        .lg-qr-sub { font-size: .9rem; color: var(--fg-475569, #475569); margin: 1rem 0 .3rem; }
        .lg-qr-from { font-size: .82rem; color: var(--fg-64748b, #64748b); margin: 0 0 .9rem; }
        .lg-qr-done { display: block; width: 100%; min-height: 44px; font-size: 1rem; }
        @media (max-width: 640px), (max-height: 720px) {
            .lg-qr-band { padding: .85rem 1rem .8rem; } .lg-qr-title { font-size: 1.2rem; }
            .lg-qr-body { padding: .8rem 1rem 1rem; } .lg-qr-frame { width: min(64vw, 280px, 40vh); padding: 10px; }
        }
        .mg-role-col   { width: 104px; text-align: center; }
        .mg-gn { display: flex; align-items: center; justify-content: center; gap: .25rem; margin-top: .3rem; font-size: .7rem; color: var(--fg-475569, #475569); cursor: pointer; white-space: nowrap; }
        .mg-gn input { margin: 0; }
        .mg-gn-tag { display: block; margin-top: .3rem; font-size: .68rem; color: var(--fg-1e40af, #1e40af); white-space: nowrap; }
        .mg-joined-col { width: 96px; color: var(--fg-64748b, #64748b); padding: .5rem .6rem !important; font-size: .78rem; white-space: nowrap; }
        .mg-act-col    { width: 86px; text-align: center; }

        .mg-cell-input, .mg-cell-select {
            width: 100%; padding: .45rem .6rem; border: none; background: transparent;
            font: inherit; color: var(--fg-1e293b, #1e293b); box-sizing: border-box; outline: none;
        }
        .mg-cell-input:focus, .mg-cell-select:focus {
            background: var(--bg-eff6ff, #eff6ff); outline: 2px solid #2563eb; outline-offset: -2px; border-radius: 2px;
        }
        .mg-cell-ro { padding: .5rem .75rem; color: var(--fg-334155, #334155); }
        .mg-cell-ro.mg-own { color: var(--fg-64748b, #64748b); cursor: help; }
        .mg-own-note { margin: .6rem 0 0; font-size: .78rem; color: var(--fg-64748b, #64748b); }
        tr.mg-dup td { background: var(--bg-fffbeb, #fffbeb); }
        .mg-alike { margin: 0 .6rem .45rem; font-size: .78rem; color: var(--fg-92400e, #92400e); line-height: 1.5; }
        .mg-alike-why { color: var(--fg-92400e, #92400e); opacity: .8; }
        .mg-alike-btn { margin-left: .25rem; padding: .1rem .55rem; font: inherit; font-weight: 600; border-radius: 5px; cursor: pointer;
                        border: 1px solid #f59e0b; background: var(--bg-ffffff, #ffffff); color: var(--fg-92400e, #92400e); }
        .mg-alike-btn:hover { background: var(--bg-fef3c7, #fef3c7); }
        .lg-joins { display: flex; gap: .55rem; align-items: flex-start; font-size: .9rem; color: var(--fg-1e293b, #1e293b); cursor: pointer; }
        .lg-joins input { margin-top: .2rem; width: 1rem; height: 1rem; flex: none; }
        .lg-joins-hint { display: block; font-size: .78rem; color: var(--fg-64748b, #64748b); margin-top: .15rem; }
        .lg-joins-saved { font-size: .78rem; color: var(--fg-16a34a, #16a34a); margin-top: .35rem; min-height: 1em; }
        .lg-xfer { padding: 0 0 1rem; margin: 0 0 1rem; border-bottom: 1px solid var(--bd-fecaca, #fecaca); }
        .lg-xfer h4, .lg-xfer-h { margin: 0 0 .35rem; font-size: .92rem; color: var(--fg-1e293b, #1e293b); }
        .lg-xfer p { font-size: .85rem; color: var(--fg-64748b, #64748b); margin: 0 0 .6rem; }
        .lg-xfer-row { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
        .lg-xfer-row select { flex: 1 1 14rem; max-width: 22rem; padding: .45rem .55rem; border: 1.5px solid var(--bd-cbd5e1, #cbd5e1); border-radius: 6px; font: inherit;
                              background: var(--bg-ffffff, #ffffff); color: var(--fg-1e293b, #1e293b); }
        .lg-btn-danger:disabled { opacity: .5; cursor: not-allowed; }
        .mg-tell { display: flex; gap: .45rem; align-items: center; margin-top: .8rem; font-size: .9rem; cursor: pointer; }

        .mg-act-wrap { display: inline-flex; gap: .25rem; padding: .3rem; }
        .mg-iconbtn {
            width: 28px; height: 28px; border: 1px solid var(--bd-cbd5e1, #cbd5e1); background: var(--bg-ffffff, #ffffff); color: var(--fg-475569, #475569);
            border-radius: 6px; cursor: pointer; font-size: 1rem; line-height: 1;
            display: inline-flex; align-items: center; justify-content: center;
        }
        .mg-iconbtn:hover { background: var(--bg-f1f5f9, #f1f5f9); color: var(--fg-1e293b, #1e293b); }
        .mg-iconbtn-danger { color: var(--fg-dc2626, #dc2626); border-color: var(--bd-fecaca, #fecaca); }
        .mg-iconbtn-danger:hover { background: var(--bg-fee2e2, #fee2e2); }
    </style>
<style>
/* Was onmouseover/onmouseout setting inline styles; a hover belongs in CSS, and
   inline handlers cannot be authorised by a CSP nonce. */
.lg-danger-hover:hover { background: var(--bg-fee2e2, #fee2e2) !important; border-color: #dc2626 !important; }
</style>
</head>
<body>

<?php $nav_active = 'leagues'; $nav_user = $current; require __DIR__ . '/_nav.php'; ?>

<div role="main" class="lg-wrap">
    <?php if (!empty($_SESSION['flash'])):
        $_flash = $_SESSION['flash']; unset($_SESSION['flash']);
        if (($_flash['type'] ?? '') === 'created' && !empty($_flash['plaintext'])): ?>
        <div style="padding:1rem 1.25rem;border-radius:10px;font-size:.9rem;margin-bottom:.75rem;background:var(--bg-f0fdf4, #f0fdf4);color:var(--fg-0f172a, #0f172a);border:1.5px solid var(--bd-86efac, #86efac)">
            <strong>New API key for <?= htmlspecialchars($_flash['label'] ?? '') ?></strong>
            <p style="margin:.5rem 0 .35rem;font-size:.85rem;color:var(--fg-475569, #475569)">Copy this token now and store it in the consumer's config. You will not be able to see it again.</p>
            <div id="newApiKeyBox" style="font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.85rem;background:var(--bg-ffffff, #ffffff);border:1.5px dashed #16a34a;border-radius:6px;padding:.6rem .8rem;word-break:break-all"><?= htmlspecialchars($_flash['plaintext']) ?></div>
            <button type="button" class="lg-btn" style="margin-top:.6rem;font-size:.78rem;padding:.35rem .8rem"
                    data-act="copyApiKeyBox" data-a1="@self">Copy key</button>
        </div>
        <?php else:
            $_fcls  = $_flash['type'] === 'success' ? 'background:var(--bg-dcfce7, #dcfce7);color:var(--fg-14532d, #14532d);border:1px solid var(--bd-86efac, #86efac)'
                     : ($_flash['type'] === 'error' ? 'background:var(--bg-fee2e2, #fee2e2);color:var(--fg-7f1d1d, #7f1d1d);border:1px solid var(--bd-fca5a5, #fca5a5)'
                     : 'background:var(--bg-f1f5f9, #f1f5f9);color:var(--fg-334155, #334155);border:1px solid var(--bd-cbd5e1, #cbd5e1)'); ?>
        <div style="padding:.6rem .9rem;border-radius:8px;font-size:.85rem;margin-bottom:.75rem;<?= $_fcls ?>"><?= htmlspecialchars($_flash['msg'] ?? '') ?></div>
        <?php endif; ?>
    <?php endif; ?>
    <div class="lg-head">
        <a href="/leagues.php" style="font-size:.85rem;color:var(--fg-64748b, #64748b);text-decoration:none">&larr; All Leagues</a>
        <h1 style="margin-top:.4rem">
            <?= htmlspecialchars($league['name']) ?>
            <?php if ($myRole): ?><span class="lg-role lg-role-<?= htmlspecialchars($myRole) ?>" style="font-size:.65rem;vertical-align:middle;margin-left:.4rem"><?= htmlspecialchars($myRole) ?></span><?php endif; ?>
            <?php if ((int)$league['is_hidden'] === 1): ?><span class="lg-pill hidden" style="margin-left:.4rem">Hidden</span><?php endif; ?>
        </h1>
        <?php if ($league['description']): ?><p><?= nl2br(htmlspecialchars($league['description'])) ?></p><?php endif; ?>
        <?php
        // League progressive jackpot: shown on every tab once the fund exists
        // (a $0 balance after a hit is itself news). Funded by optional per-
        // player entries at tournament games; hits recorded from check-in.
        $_hj = false; $_hjBal = 0;
        try {
            $_hjq = $db->prepare("SELECT balance FROM league_jackpots WHERE league_id = ? AND jackpot_type = 'main'");
            $_hjq->execute([$league_id]);
            $_hjRow = $_hjq->fetchColumn();
            $_hjq->closeCursor();
            if ($_hjRow !== false) { $_hj = true; $_hjBal = (int)$_hjRow; }
        } catch (Exception $e) { /* pre-migration DB */ }
        if ($_hj): ?>
        <div style="display:inline-flex;align-items:center;gap:.45rem;background:var(--bg-f5f3ff, #f5f3ff);border:1px solid var(--bd-ddd6fe, #ddd6fe);border-radius:999px;padding:.3rem .85rem;margin:.35rem 0 .2rem;font-size:.88rem;color:var(--fg-4c1d95, #4c1d95)">
            💎 <strong>Jackpot:</strong> <strong><?= '$' . number_format($_hjBal / 100, ($_hjBal % 100) ? 2 : 0) ?></strong>
            <span style="color:var(--fg-7c6bb0, #7c6bb0);font-size:.75rem">bad beat / royal flush</span>
        </div>
        <?php endif; ?>
        <div class="lg-meta">
            <?= $member_count ?> member<?= $member_count === 1 ? '' : 's' ?>
            &middot; Join mode: <?= htmlspecialchars($league['approval_mode']) ?>
            <?php if ($rulesPost && $isMember): ?>
                &middot; <a class="lg-btn lg-btn-rules" href="?id=<?= $league_id ?>&tab=rules" style="padding:.25rem .7rem;font-size:.75rem;background:var(--bg-fef3c7, #fef3c7);color:var(--fg-92400e, #92400e);border:1px solid var(--bd-fcd34d, #fcd34d);border-radius:6px;text-decoration:none;font-weight:600">&#128220; League Rules</a>
            <?php endif; ?>
            <?php if ($myRole !== null && $myRole !== 'owner'): ?>
                <button class="lg-btn lg-danger-hover" style="margin-left:.6rem;padding:.3rem .8rem;font-size:.78rem;font-weight:600;background:var(--bg-ffffff, #ffffff);color:var(--fg-dc2626, #dc2626);border:1.5px solid var(--bd-fca5a5, #fca5a5);border-radius:6px;cursor:pointer" data-act="leaveLeague">&#10060; Leave league</button>
            <?php endif; ?>
        </div>
    </div>

    <?php
    // One list of tabs, drawn twice: the strip on a computer, and on a phone a
    // grid of buttons with the owner and manager tabs under Manage (issue 205).
    $lgTabList = [];
    if ($isMember) {
        $lgTabList[] = ['events',  'Events (' . count($leagueEvents) . ')'];
        $lgTabList[] = ['posts',   'Posts'];
        if ($rulesPost || $canPost) $lgTabList[] = ['rules', 'Rules'];
        $lgTabList[] = ['members', 'Members (' . $member_count . ')'];
        $lgTabList[] = ['stats',   'Stats'];
    }
    if ($canManageMembers) $lgTabList[] = ['requests', 'Requests (' . count($requests) . ')', true];
    if ($isOwner) { $lgTabList[] = ['settings', 'Settings', true]; $lgTabList[] = ['api', 'API', true]; }
    $lgTabMain   = array_values(array_filter($lgTabList, fn($t) => empty($t[2])));
    $lgTabManage = array_values(array_filter($lgTabList, fn($t) => !empty($t[2])));
    $lgMngOn     = in_array($tab, array_column($lgTabManage, 0), true);
    $lgTabLink   = function (array $t, string $cls) use ($tab, $league_id): string {
        $on = $tab === $t[0];
        return '<a class="' . $cls . ($on ? ' active' : '') . '" href="?id=' . $league_id . '&amp;tab=' . $t[0] . '"'
             . ($on ? ' aria-current="page"' : '') . '>' . htmlspecialchars($t[1]) . '</a>';
    };
    ?>
    <div class="lg-tabs">
        <?php foreach ($lgTabList as $t) echo $lgTabLink($t, 'lg-tab'); ?>
    </div>
    <?php if ($lgTabList): ?>
    <div class="lg-tabgrid" role="navigation" aria-label="League sections">
        <?php foreach ($lgTabMain as $t) echo $lgTabLink($t, 'lg-tg'); ?>
        <?php if ($lgTabManage): ?>
        <button type="button" class="lg-tg lg-tg-mng<?= $lgMngOn ? ' active' : '' ?>" aria-expanded="<?= $lgMngOn ? 'true' : 'false' ?>" aria-controls="lgMngPanel"
                data-act="toggleLgManage" data-a1="@self">Manage<?= ($canManageMembers && count($requests)) ? ' (' . count($requests) . ')' : '' ?> <span aria-hidden="true">&#9662;</span></button>
        <div class="lg-tg-panel" id="lgMngPanel"<?= $lgMngOn ? '' : ' hidden' ?>>
            <?php foreach ($lgTabManage as $t) echo $lgTabLink($t, 'lg-tg'); ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($tab === 'preview'): ?>
        <div class="lg-card" style="display:block">
            <h3 style="margin:0 0 .5rem;font-size:1rem">Members only</h3>
            <p style="font-size:.85rem;color:var(--fg-475569, #475569);margin:0 0 .75rem">
                This league's posts, members, events, and stats are visible to members only.
                <?php if ($league['approval_mode'] === 'auto'): ?>Anyone can join.<?php else: ?>Joining requires the owner's approval.<?php endif; ?>
            </p>
            <a class="lg-btn" href="/leagues.php" style="text-decoration:none">Find &amp; join leagues</a>
        </div>
    <?php elseif ($tab === 'members'): ?>
        <?php if ($lgMyInvite !== ''): ?>
        <div class="lg-card lg-invite" style="display:block">
            <h3 style="margin:0 0 .35rem;font-size:1rem">Invite players</h3>
            <p class="lg-invite-hint">Your own link to this league. Anyone who opens it or scans its code can <?= $lgAuto ? '<strong>join straight away</strong>' : '<strong>ask to join</strong>, and the owner or a manager says yes' ?>. It does not add them to any game.<?= (int)($league['notify_joins'] ?? 1) === 1 ? ' You are told when someone joins with it.' : '' ?></p>
            <div class="lg-invite-row">
                <input type="text" id="myInviteField" readonly value="<?= htmlspecialchars($lgMyInvite) ?>" data-select-all-on-focus="1" aria-label="Your invite link">
                <button class="lg-btn" type="button" data-act="copyLgLink" data-a1="myInviteField">Copy</button>
                <button class="lg-btn lg-btn-ghost" type="button" data-act="showLgQr" data-a1="mine">Show QR</button>
                <button class="lg-btn lg-btn-ghost" type="button" data-act="openLgPrint" data-a1="mine">Print</button>
            </div>
            <div class="lg-invite-flash" id="myInviteFieldFlash" role="status"></div>
        </div>
        <?php endif; ?>
        <?php if ($canManageMembers): ?>
        <div class="lg-card" style="display:block;background:var(--bg-f8fafc, #f8fafc)">
            <h3 style="margin:0 0 .5rem;font-size:1rem">Add a member</h3>
            <p style="font-size:.8rem;color:var(--fg-64748b, #64748b);margin:0 0 .5rem">
                Add people by email or phone. If they already have an account, they're added instantly.
                Otherwise they're saved as a pending contact and will receive an invite to sign up —
                once they do, they become a full member automatically.
            </p>
            <div style="display:grid;grid-template-columns:1fr 1fr 1fr auto;gap:.5rem;align-items:end">
                <label style="font-size:.8rem;color:var(--fg-475569, #475569)">Name
                    <input type="text" id="acName" placeholder="Display name"
                           style="width:100%;padding:.4rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font:inherit;margin-top:.2rem">
                </label>
                <label style="font-size:.8rem;color:var(--fg-475569, #475569)">Email
                    <input type="email" id="acEmail" placeholder="name@example.com"
                           style="width:100%;padding:.4rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font:inherit;margin-top:.2rem">
                </label>
                <label style="font-size:.8rem;color:var(--fg-475569, #475569)">Phone
                    <input type="tel" id="acPhone" placeholder="(optional)"
                           style="width:100%;padding:.4rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font:inherit;margin-top:.2rem">
                </label>
                <button class="lg-btn" type="button" data-act="addContact" style="height:fit-content">Add</button>
            </div>
        </div>
        <div class="lg-card" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center;background:var(--bg-f8fafc, #f8fafc)">
            <strong style="font-size:.9rem">Bulk</strong>
            <a class="lg-btn lg-btn-ghost" href="/league.php?id=<?= $league_id ?>&action=export_members">&#8681; Export CSV</a>
            <button class="lg-btn lg-btn-ghost" type="button"
                    data-act="toggleLgWrap" data-a1="lgImportWrap" data-a2="flex">
                &#8679; Import CSV
            </button>
            <button class="lg-btn lg-btn-ghost" type="button"
                    data-act="toggleLgWrap" data-a1="lgContactsWrap" data-a2="block">
                &#128101; Import from Contacts
            </button>
            <?php if ($pendingCount > 0): ?>
            <button type="button" class="lg-btn" id="mgResendAll" data-act="bulkResend" data-a1="all"
                    title="Send the invitation again to everyone who has not joined yet">&#9993; Resend invites (<?= (int)$pendingCount ?> pending)</button>
            <button type="button" class="lg-btn lg-btn-ghost" id="mgResendSel" data-act="bulkResend" data-a1="selected" hidden>&#9993; Resend to selected (<span id="mgSelCount">0</span>)</button>
            <?php endif; ?>
            <span style="color:var(--fg-64748b, #64748b);font-size:.78rem">CSV columns: <code>name, email, phone</code></span>
            <span class="mg-resend-status" id="mgResendStatus" role="status"></span>
        </div>
        <div id="lgImportWrap" class="lg-card" style="display:none;gap:.75rem;flex-wrap:wrap;align-items:center;background:var(--bg-fffbeb, #fffbeb);border-color:var(--bd-fde68a, #fde68a)">
            <form method="post" action="/league.php?id=<?= $league_id ?>" enctype="multipart/form-data"
                  style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;flex:1">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="import_members">
                <input type="file" name="csv_file" accept=".csv" required
                       style="font-size:.82rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:6px;padding:.3rem .5rem;background:var(--bg-ffffff, #ffffff)">
                <label style="display:inline-flex;align-items:center;gap:.3rem;font-size:.82rem;color:var(--fg-475569, #475569);cursor:pointer">
                    <input type="checkbox" name="send_invites" value="1" checked> Send invite emails/SMS
                </label>
                <button type="submit" class="lg-btn">Import</button>
            </form>
            <div style="font-size:.78rem;color:var(--fg-92400e, #92400e);flex-basis:100%">
                Existing members are skipped. Rows with a matching email/phone that already have a user account become full members; everyone else becomes a pending contact and receives an invite link.
            </div>
        </div>
        <?php
        // ── Import from Contacts panel ────────────────────────────────────
        // Load the host's personal contacts and flag which are already in this
        // league (matched against the already-loaded $members by linked user id,
        // email, or phone) so they can be greyed out.
        $myContacts = $db->prepare('SELECT id, contact_name, contact_email, contact_phone, linked_user_id FROM user_contacts WHERE owner_user_id = ? ORDER BY LOWER(contact_name)');
        $myContacts->execute([$uid]);
        $myContacts = $myContacts->fetchAll();
        $memUserIds = []; $memEmails = []; $memPhones = [];
        foreach ($members as $_mm) {
            if (!empty($_mm['user_id'])) $memUserIds[(int)$_mm['user_id']] = true;
            $_e = strtolower(trim((string)($_mm['user_email'] ?? $_mm['contact_email'] ?? '')));
            if ($_e !== '') $memEmails[$_e] = true;
            $_p = trim((string)($_mm['phone'] ?? $_mm['contact_phone'] ?? ''));
            if ($_p !== '') $memPhones[normalize_phone($_p)] = true;
        }
        ?>
        <div id="lgContactsWrap" class="lg-card" style="display:none;background:var(--bg-eff6ff, #eff6ff);border-color:var(--bd-bfdbfe, #bfdbfe)">
            <div style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;margin-bottom:.5rem">
                <strong style="font-size:.9rem">Import from your Contacts</strong>
                <span style="color:var(--fg-64748b, #64748b);font-size:.78rem">Add people saved in your Contacts to this league. Already-member contacts are greyed out. Imported people are notified just like the Add button.</span>
            </div>
            <?php if (empty($myContacts)): ?>
                <p style="color:var(--fg-64748b, #64748b);font-size:.85rem;margin:0">You don't have any saved contacts yet. Add some on the <a href="/contacts.php">Contacts</a> page.</p>
            <?php else: ?>
                <div style="display:flex;gap:.5rem;align-items:center;margin-bottom:.5rem;flex-wrap:wrap">
                    <input type="text" id="lgcSearch" placeholder="Search contacts&hellip;" data-act-input="lgcFilter" data-input-a1="@value"
                           style="flex:1;min-width:160px;padding:.4rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font:inherit">
                    <button type="button" class="lg-btn lg-btn-ghost" data-act="lgcSelectAll">Select all shown</button>
                </div>
                <div id="lgcList" style="max-height:280px;overflow-y:auto;border:1.5px solid var(--bd-dbeafe, #dbeafe);border-radius:8px;background:var(--bg-ffffff, #ffffff)">
                    <?php foreach ($myContacts as $c):
                        $ce  = strtolower(trim((string)($c['contact_email'] ?? '')));
                        $cp  = trim((string)($c['contact_phone'] ?? ''));
                        $cpn = $cp !== '' ? normalize_phone($cp) : '';
                        $already = (!empty($c['linked_user_id']) && isset($memUserIds[(int)$c['linked_user_id']]))
                                || ($ce !== '' && isset($memEmails[$ce]))
                                || ($cpn !== '' && isset($memPhones[$cpn]));
                        $hasContact = ($ce !== '' || $cpn !== '');
                        $disabled = $already || !$hasContact;
                        $sub = trim((string)($c['contact_email'] ?? '')
                             . ((!empty($c['contact_email']) && !empty($c['contact_phone'])) ? '  ·  ' : '')
                             . (string)($c['contact_phone'] ?? ''));
                        $searchKey = strtolower(($c['contact_name'] ?? '') . ' ' . ($c['contact_email'] ?? '') . ' ' . ($c['contact_phone'] ?? ''));
                    ?>
                    <label class="lgc-row" data-search="<?= htmlspecialchars($searchKey) ?>"
                           style="display:flex;align-items:center;gap:.6rem;padding:.4rem .6rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);<?= $disabled ? 'opacity:.5;' : 'cursor:pointer;' ?>">
                        <input type="checkbox" class="lgc-cb" value="<?= (int)$c['id'] ?>" <?= $disabled ? 'disabled' : '' ?>>
                        <span style="flex:1;min-width:0">
                            <span style="font-size:.88rem;font-weight:600;color:var(--fg-1e293b, #1e293b)"><?= htmlspecialchars($c['contact_name'] ?: '(no name)') ?></span>
                            <?php if ($sub !== ''): ?><span style="font-size:.76rem;color:var(--fg-64748b, #64748b);margin-left:.4rem"><?= htmlspecialchars($sub) ?></span><?php endif; ?>
                        </span>
                        <?php if ($already): ?><span style="font-size:.7rem;color:var(--fg-16a34a, #16a34a);font-weight:700;white-space:nowrap">already a member</span>
                        <?php elseif (!$hasContact): ?><span style="font-size:.7rem;color:var(--fg-b91c1c, #b91c1c);white-space:nowrap">no email/phone</span><?php endif; ?>
                    </label>
                    <?php endforeach; ?>
                </div>
                <div style="display:flex;align-items:center;gap:.6rem;margin-top:.6rem;flex-wrap:wrap">
                    <button type="button" class="lg-btn" id="lgcImportBtn" data-act="importContacts">Import selected</button>
                    <span id="lgcStatus" style="font-size:.8rem;color:var(--fg-64748b, #64748b)"></span>
                </div>
            <?php endif; ?>
        </div>

        <div class="lg-card" style="display:block" id="lgGroupsCard">
            <div style="display:flex;align-items:center;gap:.75rem;flex-wrap:wrap;margin-bottom:.4rem">
                <h3 style="margin:0;font-size:1rem;flex:1">Groups</h3>
                <a class="lg-btn" href="/group_edit.php?league_id=<?= (int)$league_id ?>" style="text-decoration:none">+ New group</a>
            </div>
            <p style="font-size:.8rem;color:var(--fg-64748b, #64748b);margin:0 0 .6rem">
                Sets of members you can add to an event's guest list in one go: your regulars, your backups.
                Only the owner and managers see groups and their names.
            </p>
            <?php if (!$lgGroups): ?>
                <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin:0">No groups yet.</p>
            <?php else: ?>
                <ul class="lg-group-list">
                <?php foreach ($lgGroups as $_g): ?>
                    <li><a href="/group_edit.php?id=<?= (int)$_g['id'] ?>">
                        <span class="lg-group-name"><?= htmlspecialchars($_g['name']) ?></span>
                        <span class="lg-group-count"><?= (int)$_g['count'] ?> <?= (int)$_g['count'] === 1 ? 'member' : 'members' ?></span>
                        <span class="lg-group-names"><?= htmlspecialchars(implode(', ', array_map(fn($_p) => (string)$_p['name'], $_g['people']))) ?></span>
                    </a></li>
                <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div style="background:var(--bg-ffffff, #ffffff);border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:10px;overflow-x:auto">
        <table id="membersGrid">
            <thead>
                <tr>
                    <th class="mg-status-col">Status</th>
                    <th class="mg-known-col" title="The name this league knows the member by (their known-as name)">Name</th>
                    <th class="mg-name-col" title="Their screen name on the site, or the name you typed for someone who has not joined">Username</th>
                    <?php if ($lgGroups): ?><th class="mg-groups-col" title="Groups this member is in. Only the owner and managers see them.">Groups</th><?php endif; ?>
                    <?php if ($canManageMembers): ?><th class="mg-contact-col">Email / Phone</th><?php endif; ?>
                    <th class="mg-role-col">Role</th>
                    <th class="mg-joined-col">Joined</th>
                    <?php if ($canManageMembers): ?><th class="mg-act-col"></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($members as $m):
                $isPending = empty($m['user_id']);
                $memId     = (int)$m['id'];
                $targetUid = (int)($m['user_id'] ?? 0);
                $dispName  = $isPending ? ($m['contact_name']  ?? '') : ($m['user_username'] ?? '');
                $dispEmail = $isPending ? ($m['contact_email'] ?? '') : ($m['user_email']    ?? '');
                $dispPhone = $isPending ? ($m['contact_phone'] ?? '') : ($m['phone']          ?? '');
                // Editability: managers+owners can edit pending rows; only owner can change linked role.
                $editPending = $canManageMembers && $isPending;
                $editRole    = $canManageMembers && !$isPending && $m['role'] !== 'owner' && $isOwner;
                // Known as: owners and managers name a member for the whole league;
                // on a pending row it waits there and is kept when they join (v1.58.0).
                $knownAs     = (string)($m['known_as'] ?? '');
                $editKnown   = $canManageMembers;
            ?>
                <tr data-member-id="<?= $memId ?>"<?= $isPending ? ' class="mg-pending' . (isset($lgAlike[$memId]) ? ' mg-dup' : '') . '"' : '' ?>>
                    <td class="mg-status-col">
                        <?php if ($isPending && $canManageMembers): ?>
                            <label class="mg-pick-wrap"><input type="checkbox" class="mg-pick" value="<?= $memId ?>" aria-label="Select <?= htmlspecialchars($dispName, ENT_QUOTES | ENT_SUBSTITUTE) ?> to resend their invite"><span class="lg-role" style="background:var(--bg-fef3c7, #fef3c7);color:var(--fg-92400e, #92400e)">Pending</span></label>
                            <?php
                                // How the last reminder went (and, during a resend, how this one is going).
                                $_via = (string)($m['last_resent_via'] ?? '');
                                $_sentCls = empty($m['last_resent_at']) ? '' : ($_via === 'failed' ? 'is-failed' : 'is-sent');
                                $_sentTxt = empty($m['last_resent_at']) ? '' : ($_via === 'failed' ? '✗ Not sent' : '✓ Sent' . (LG_VIA[$_via] ?? '')) . ' · ' . lg_ago($m['last_resent_at']);
                            ?>
                            <span class="mg-sent <?= $_sentCls ?>" id="mgSent<?= $memId ?>" role="status"><?= htmlspecialchars($_sentTxt) ?></span>
                        <?php elseif ($isPending): ?>
                            <span class="lg-role" style="background:var(--bg-fef3c7, #fef3c7);color:var(--fg-92400e, #92400e)">Pending</span>
                        <?php else: ?>
                            <span class="lg-role lg-role-member" style="background:var(--bg-dcfce7, #dcfce7);color:var(--fg-166534, #166534)">Member</span>
                        <?php endif; ?>
                    </td>
                    <td class="mg-known-col">
                        <?php if ($editKnown): ?>
                            <input type="text" class="mg-cell-input" data-field="known_as" value="<?= htmlspecialchars($knownAs, ENT_QUOTES | ENT_SUBSTITUTE) ?>" placeholder="Known as" maxlength="60" aria-label="Known as, <?= htmlspecialchars($dispName, ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                        <?php else: ?>
                            <div class="mg-cell-ro"><?= htmlspecialchars($knownAs) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="mg-name-col">
                        <?php if ($editPending): ?>
                            <input type="text" class="mg-cell-input" data-field="contact_name" value="<?= htmlspecialchars($dispName) ?>" placeholder="Name">
                            <?php if (isset($lgAlike[$memId])): $_al = $lgAlike[$memId]; $_alName = $_al['known_as'] ?? $_al['name']; ?>
                            <div class="mg-alike">Same person as <strong><?= htmlspecialchars($_alName) ?></strong>? <span class="mg-alike-why">(<?= htmlspecialchars(LG_ALIKE_WHY[$_al['reason']] ?? $_al['reason']) ?>)</span>
                                <button type="button" class="mg-alike-btn" data-act="mergeMember" data-a1="<?= $memId ?>" data-a2="<?= (int)$_al['member_id'] ?>" data-a3="<?= htmlspecialchars($_alName, ENT_QUOTES | ENT_SUBSTITUTE) ?>" data-a4="<?= htmlspecialchars($dispName, ENT_QUOTES | ENT_SUBSTITUTE) ?>">Merge</button></div>
                            <?php endif; ?>
                        <?php else: ?>
                            <div class="mg-cell-ro"><?= htmlspecialchars($dispName) ?></div>
                            <?php if ($canManageMembers && !$isPending && !empty($m['referrer'])): ?><div class="mg-ref">Invited by <?= htmlspecialchars($m['referrer']) ?></div><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <?php if ($lgGroups): ?><td class="mg-groups-col"><div class="mg-cell-ro"><?php foreach ($lgChips[$memId] ?? [] as $_gn): ?><span class="lg-chip"><?= htmlspecialchars($_gn) ?></span><?php endforeach; ?></div></td><?php endif; ?>
                    <?php if ($canManageMembers): ?>
                    <td class="mg-contact-col">
                        <?php // Email over phone in one column (v1.53.2): side by side the grid was wider than the page. ?>
                        <?php if ($editPending): ?>
                            <input type="email" class="mg-cell-input" data-field="contact_email" value="<?= htmlspecialchars($dispEmail) ?>" placeholder="Email" aria-label="Email for <?= htmlspecialchars($dispName, ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                            <input type="tel" class="mg-cell-input" data-field="contact_phone" value="<?= htmlspecialchars($dispPhone) ?>" placeholder="Phone" aria-label="Phone for <?= htmlspecialchars($dispName, ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                        <?php else: ?>
                            <div class="mg-cell-ro mg-own" title="From their account. They change it in Settings."><?php if ($dispEmail !== ''): ?><span class="mg-line"><?= str_replace('@', '<wbr>@', htmlspecialchars($dispEmail)) ?></span><?php endif; ?><?php if ($dispPhone !== ''): ?><span class="mg-line"><?= htmlspecialchars($dispPhone) ?></span><?php endif; ?></div>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                    <td class="mg-role-col">
                        <?php if ($editRole): ?>
                            <select class="mg-cell-select" data-field="role">
                                <option value="member"  <?= $m['role']==='member'  ? 'selected' : '' ?>>Member</option>
                                <option value="manager" <?= $m['role']==='manager' ? 'selected' : '' ?>>Manager</option>
                            </select>
                        <?php else: ?>
                            <span class="lg-role lg-role-<?= htmlspecialchars($m['role']) ?>"><?= htmlspecialchars($m['role']) ?></span>
                        <?php endif; ?>
                        <?php // Game notices (issue 190): the owner picks which managers get every game's host notices and chat without a seat.
                        if (!$isPending && $canManageMembers && in_array($m['role'], ['owner', 'manager'], true)): $_gn = (int)($m['game_notices'] ?? 0) === 1; ?>
                            <?php if ($isOwner): ?>
                            <label class="mg-gn" title="Gets the host's notices (RSVP replies, waves, comments) and the event chat on every game in this league, without being on its guest list or taking a seat">
                                <input type="checkbox" class="mg-gn-cb" data-act-change="setGameNotices" data-change-a1="<?= $memId ?>" data-change-a2="@self"<?= $_gn ? ' checked' : '' ?> aria-label="Game notices for <?= htmlspecialchars($dispName, ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                                <span>Game notices</span>
                            </label>
                            <?php elseif ($_gn): ?>
                            <span class="mg-gn-tag" title="Gets the host's notices and the event chat on every game in this league">Game notices</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <?php $_when = (string)($isPending ? ($m['invited_at'] ?? $m['joined_at']) : $m['joined_at']); $_wt = $_when !== '' ? strtotime($_when . ' UTC') : false; ?>
                    <td class="mg-joined-col"<?= $_wt ? ' title="' . ($isPending ? 'Invited ' : 'Joined ') . htmlspecialchars(date('M j, Y g:i a', $_wt)) . '"' : '' ?>><?php if ($isPending && $_wt): ?><span class="mg-line mg-when-label">Invited</span><?php endif; ?><?= $_wt ? htmlspecialchars(date('M j, Y', $_wt)) : '' ?></td>
                    <?php if ($canManageMembers): ?>
                    <td class="mg-act-col">
                        <?php if ($targetUid === $uid || $m['role'] === 'owner'): ?>
                            &nbsp;
                        <?php else: ?>
                            <div class="mg-act-wrap">
                                <?php if ($isPending): ?>
                                    <?php
                                        // Invited or reminded under a day ago: the button asks before sending another.
                                        $_lastSent = max((string)($m['invited_at'] ?? ''), (string)($m['last_resent_at'] ?? ''));
                                        $_recent = $_lastSent !== '' && strtotime($_lastSent . ' UTC') > time() - 86400;
                                        $_ask = $_recent ? (($m['last_resent_at'] ?? '') === $_lastSent ? 'Sent a reminder ' : 'Invited ') . lg_ago($_lastSent) . '. Send another reminder now?' : '';
                                    ?>
                                    <button aria-label="Resend invite" class="mg-iconbtn" title="Resend invite" data-act="resendInvite" data-a1="<?= $memId ?>" data-a2="<?= htmlspecialchars($_ask, ENT_QUOTES | ENT_SUBSTITUTE) ?>">&#9993;</button>
                                <?php endif; ?>
                                <button aria-label="Remove" class="mg-iconbtn mg-iconbtn-danger" title="Remove" data-act="removeMember" data-a1="<?= (int)$memId ?>" data-a2="<?= htmlspecialchars($isPending ? 'Remove this pending contact?' : 'Remove ' . $dispName . ' from the league?', ENT_QUOTES | ENT_SUBSTITUTE) ?>" data-a3="<?= $isPending ? '' : '1' ?>">&times;</button>
                            </div>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (empty($members)):
                $colCount = 5 + ($canManageMembers ? 2 : 0) + ($lgGroups ? 1 : 0); // status+name+known as+role+date + (email/phone+actions) + groups
            ?>
                <tr><td colspan="<?= $colCount ?>" style="padding:1.5rem;text-align:center;color:var(--fg-64748b, #64748b)">No members yet.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
        <div id="mgSaved" style="display:none;margin-top:.5rem;font-size:.75rem;color:var(--fg-16a34a, #16a34a)">&#10003; Saved</div>
        <?php if ($canManageMembers): ?>
        <p class="mg-own-note">A member who has joined keeps their own name, email and phone, and changes them in Settings on their account. You can set the name this league knows them by<?php if ($knownFirst): ?>, and the league shows members by that name<?= $knownFirst === 2 ? ' only (this list keeps their name on the site, for you)' : ' first' ?><?php elseif ($isOwner): ?>; to show members by that name first, turn on <a href="?id=<?= $league_id ?>&amp;tab=settings#knownFirst">Members' names</a> in Settings<?php endif; ?>.
            <?php if ($lgAlike): ?> Someone marked <strong>Same person as</strong> was added by hand and has also joined: <strong>Merge</strong> folds the two into one, without telling them.<?php endif; ?></p>
        <?php endif; ?>

    <?php elseif ($tab === 'events'): ?>
        <?php if (empty($leagueUpcoming) && empty($leaguePast)): ?>
            <?php if ($leagueEvents): /* older games exist, past the window: say so, now that a league opens here */ ?>
            <div class="lg-empty">No upcoming games, and none in the last <?= $lg_past_days ?> days.
                <?php if ($lg_past_days < 365): ?><a href="?id=<?= $league_id ?>&amp;tab=events&amp;past_days=365">Show the past year</a>.<?php endif; ?></div>
            <?php else: ?>
            <div class="lg-empty">No events yet. <a href="/calendar.php?league_id=<?= $league_id ?>">Create one</a>.</div>
            <?php endif; ?>
        <?php else: ?>

            <h3 style="font-size:.8rem;font-weight:600;color:var(--fg-64748b, #64748b);text-transform:uppercase;letter-spacing:.07em;margin:.25rem 0 .75rem">
                Upcoming &mdash; <?= count($leagueUpcoming) ?>
            </h3>
            <?php if (empty($leagueUpcoming)): ?>
                <div class="lg-empty" style="margin-bottom:1.25rem">No upcoming events.</div>
            <?php else: foreach ($leagueUpcoming as $e): ?>
                <div class="lg-card">
                    <div>
                        <strong><?= htmlspecialchars($e['title']) ?></strong><?php if (!empty($e['cancelled_at'])): ?> <span class="pk-cancelled-tag">Cancelled</span><?php endif; ?>
                        <div style="font-size:.8rem;color:var(--fg-64748b, #64748b)">
                            <?= htmlspecialchars($e['start_date_input'] ?: $e['start_date']) ?>
                            <?php if (!empty($e['start_time'])): ?> &middot; <?= htmlspecialchars($e['start_time_display'] ?: substr($e['start_time'], 0, 5)) ?><?php endif; ?>
                            &middot; <?= htmlspecialchars($e['visibility']) ?>
                        </div>
                    </div>
                    <a class="lg-btn lg-btn-ghost" href="/calendar.php?open=<?= (int)$e['id'] ?>&date=<?= urlencode($e['start_date']) ?>">Open</a>
                </div>
            <?php endforeach; endif; ?>

            <details style="margin-top:1.5rem">
                <summary style="cursor:pointer;display:flex;align-items:center;gap:.75rem;font-size:.8rem;font-weight:600;color:var(--fg-64748b, #64748b);text-transform:uppercase;letter-spacing:.07em;margin-bottom:.75rem">
                    <span>Past &mdash; <?= count($leaguePast) ?></span>
                    <span style="margin-left:auto;font-weight:400;text-transform:none;letter-spacing:0;color:var(--fg-64748b, #64748b)">
                        Past:
                        <select data-act-change="goEventsPastDays" data-change-a1="<?= (int)$league_id ?>" data-change-a2="@value"
                                style="padding:.2rem .4rem;border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:5px;font-size:.8rem;background:var(--bg-ffffff, #ffffff)">
                            <?php foreach ([7=>'7d',14=>'14d',30=>'30d',60=>'60d',90=>'90d',180=>'6mo',365=>'1yr'] as $v=>$l): ?>
                                <option value="<?= $v ?>"<?= $lg_past_days === $v ? ' selected' : '' ?>><?= $l ?></option>
                            <?php endforeach; ?>
                        </select>
                    </span>
                </summary>
                <?php if (empty($leaguePast)): ?>
                    <div class="lg-empty">No past events in this range.</div>
                <?php else: foreach ($leaguePast as $e): ?>
                    <div class="lg-card" style="opacity:.85">
                        <div>
                            <strong><?= htmlspecialchars($e['title']) ?></strong><?php if (!empty($e['cancelled_at'])): ?> <span class="pk-cancelled-tag">Cancelled</span><?php endif; ?>
                            <div style="font-size:.8rem;color:var(--fg-64748b, #64748b)">
                                <?= htmlspecialchars($e['start_date_input'] ?: $e['start_date']) ?>
                                <?php if (!empty($e['start_time'])): ?> &middot; <?= htmlspecialchars($e['start_time_display'] ?: substr($e['start_time'], 0, 5)) ?><?php endif; ?>
                                &middot; <?= htmlspecialchars($e['visibility']) ?>
                            </div>
                        </div>
                        <a class="lg-btn lg-btn-ghost" href="/calendar.php?open=<?= (int)$e['id'] ?>&date=<?= urlencode($e['start_date']) ?>">Open</a>
                    </div>
                <?php endforeach; endif; ?>
            </details>
        <?php endif; ?>

    <?php elseif ($tab === 'requests' && $canManageMembers): ?>
        <?php if (empty($requests)): ?>
            <div class="lg-empty">No pending requests.</div>
        <?php else: foreach ($requests as $r): ?>
            <div class="lg-card">
                <div>
                    <strong><?= htmlspecialchars($r['username']) ?></strong>
                    <?php if (!empty($r['referrer'])): ?><div class="lg-req-ref">Invited by <?= htmlspecialchars($r['referrer']) ?></div><?php endif; ?>
                    <?php if ($r['message']): ?><div style="font-size:.85rem;color:var(--fg-475569, #475569);margin-top:.2rem"><em>"<?= htmlspecialchars($r['message']) ?>"</em></div><?php endif; ?>
                    <div style="font-size:.75rem;color:var(--fg-64748b, #64748b);margin-top:.2rem">Requested <?= htmlspecialchars($r['requested_at']) ?></div>
                    <?php $rqSince = !empty($r['user_since']) ? strtotime($r['user_since'] . ' UTC') : false; $rqLg = (int)$r['other_leagues']; ?>
                    <div class="lg-req-about" style="font-size:.75rem;color:var(--fg-64748b, #64748b);margin-top:.1rem"><?= $rqSince ? 'On ' . htmlspecialchars($site_name ?? get_setting('site_name', 'Game Night')) . ' since ' . date('M Y', $rqSince) . ' &middot; ' : '' ?><?= $rqLg === 0 ? 'in no other league' : 'in ' . $rqLg . ' other league' . ($rqLg === 1 ? '' : 's') ?></div>
                </div>
                <div class="lg-actions">
                    <a class="lg-btn lg-btn-ghost lg-req-msg" href="/message_thread.php?user=<?= (int)$r['user_id'] ?>">Message</a>
                    <button class="lg-btn"            data-act="decide" data-a1="<?= (int)$r['id'] ?>" data-a2="approve_request">Approve</button>
                    <button class="lg-btn lg-btn-ghost" data-act="decide" data-a1="<?= (int)$r['id'] ?>" data-a2="deny_request">Deny</button>
                </div>
            </div>
        <?php endforeach; endif; ?>

    <?php elseif ($tab === 'stats'): ?>
        <style>
            .stats-filter { display:flex; flex-wrap:wrap; gap:.5rem; align-items:center; font-size:.85rem; color:var(--fg-475569, #475569); margin-bottom:1rem; }
            .stats-filter label { display:inline-flex; align-items:center; gap:.4rem; font-weight:600; }
            .stats-filter select, .stats-filter input[type="date"] { font-size:.85rem; padding:.35rem .5rem; border:1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius:6px; background:var(--bg-ffffff, #ffffff); color:var(--fg-1e293b, #1e293b); }
            .stats-filter button { font-size:.8rem; font-weight:600; padding:.4rem .75rem; border:none; border-radius:6px; background:#2563eb; color:#fff; cursor:pointer; }
            .stats-filter button:hover { background:#1d4ed8; }
            .stats-filter .custom-range { display:inline-flex; align-items:center; gap:.4rem; }
            .my-stats { display:grid; grid-template-columns:repeat(auto-fit,minmax(120px,1fr)); gap:.5rem; margin-bottom:1.5rem; background:var(--bg-ffffff, #ffffff); border:1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius:10px; padding:1rem; }
            .stat-item { text-align:center; padding:.5rem .25rem; }
            .stat-value { font-size:1.4rem; font-weight:800; color:var(--fg-1e293b, #1e293b); line-height:1.2; }
            .stat-label { font-size:.7rem; font-weight:600; text-transform:uppercase; letter-spacing:.04em; color:var(--fg-64748b, #64748b); margin-top:.15rem; }
            .stat-gold { color:var(--fg-f59e0b, #f59e0b); }
            .stat-negative { color:var(--fg-dc2626, #dc2626); }
            .lb-table { width:100%; border-collapse:collapse; background:var(--bg-ffffff, #ffffff); border:1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius:10px; overflow:hidden; }
            .lb-table th { background:var(--bg-f8fafc, #f8fafc); font-size:.72rem; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:var(--fg-64748b, #64748b); padding:.5rem .6rem; text-align:left; border-bottom:1.5px solid var(--bd-e2e8f0, #e2e8f0); }
            .lb-table td { padding:.5rem .6rem; font-size:.85rem; border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9); }
            .lb-table tr:last-child td { border-bottom:none; }
            .lb-table tr.is-me { background:var(--bg-eff6ff, #eff6ff); }
            .lb-rank { font-weight:700; color:var(--fg-64748b, #64748b); width:2rem; text-align:center; }
            .lb-rank-1 { color:var(--fg-f59e0b, #f59e0b); } .lb-rank-2 { color:var(--fg-64748b, #64748b); } .lb-rank-3 { color:var(--fg-b45309, #b45309); }
            .lb-name { font-weight:600; }
            .no-stats { text-align:center; padding:2.5rem 1rem; color:var(--fg-64748b, #64748b); }
            .no-stats .icon { font-size:3rem; margin-bottom:.75rem; }
            @media(max-width:640px) {
                .my-stats { grid-template-columns:repeat(3,1fr); gap:.35rem; padding:.6rem; }
                .stat-value { font-size:1.1rem; } .stat-label { font-size:.6rem; }
                .lb-table th,.lb-table td { padding:.35rem .4rem; font-size:.75rem; }
                .lb-table .lb-hide-mobile { display:none; }
            }
        </style>

        <p style="color:var(--fg-64748b, #64748b);font-size:.9rem;margin:0 0 .75rem">
        <?php if ($_st_range === 'all'): ?>
            Lifetime poker statistics from finished league games.
        <?php elseif ($_st_range === 'custom' && $_st_from_date && $_st_to_date): ?>
            Stats from <?= htmlspecialchars($_st_from_date->format('M j, Y')) ?> to <?= htmlspecialchars($_st_to_date->format('M j, Y')) ?>.
        <?php elseif ($_st_range === 'ytd'): ?>
            Stats for year to date.
        <?php else: ?>
            Stats for the last <?= (int)$_st_range ?> days.
        <?php endif; ?>
        </p>

        <form method="get" class="stats-filter" id="stats-filter">
            <input type="hidden" name="id" value="<?= $league_id ?>">
            <input type="hidden" name="tab" value="stats">
            <label>Range:
                <select name="range" data-act-change="onRangeChange" data-change-a1="@self">
                    <option value="all"    <?= $_st_range==='all'    ? 'selected' : '' ?>>All time</option>
                    <option value="7"      <?= $_st_range==='7'      ? 'selected' : '' ?>>Last 7 days</option>
                    <option value="30"     <?= $_st_range==='30'     ? 'selected' : '' ?>>Last 30 days</option>
                    <option value="90"     <?= $_st_range==='90'     ? 'selected' : '' ?>>Last 90 days</option>
                    <option value="365"    <?= $_st_range==='365'    ? 'selected' : '' ?>>Last year</option>
                    <option value="ytd"    <?= $_st_range==='ytd'    ? 'selected' : '' ?>>Year to date</option>
                    <option value="custom" <?= $_st_range==='custom' ? 'selected' : '' ?>>Custom&hellip;</option>
                    <?php if (!empty($_st_seasons)): ?>
                    <optgroup label="Seasons">
                        <?php foreach ($_st_seasons as $s): $sv = 'season:' . (int)$s['id']; ?>
                        <option value="<?= $sv ?>" <?= $_st_range === $sv ? 'selected' : '' ?>><?= htmlspecialchars($s['name']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                </select>
            </label>
            <span class="custom-range" id="custom-range" style="<?= $_st_range==='custom' ? '' : 'display:none' ?>">
                <input type="date" name="from" value="<?= htmlspecialchars($_st_from_in) ?>">
                <span>&rarr;</span>
                <input type="date" name="to"   value="<?= htmlspecialchars($_st_to_in) ?>">
                <button type="submit">Apply</button>
            </span>
        </form>
        <script nonce="<?= csp_nonce() ?>">
        function onRangeChange(sel) {
            var cr = document.getElementById('custom-range');
            if (sel.value === 'custom') { cr.style.display = ''; }
            else {
                var form = document.getElementById('stats-filter');
                form.querySelector('input[name="from"]').value = '';
                form.querySelector('input[name="to"]').value = '';
                form.submit();
            }
        }
        </script>

        <?php if ($canManageMembers): ?>
        <details style="margin:-.4rem 0 1rem">
            <summary style="cursor:pointer;font-size:.8rem;color:var(--fg-64748b, #64748b);font-weight:600">Manage seasons</summary>
            <div style="background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;padding:.75rem;margin-top:.5rem">
                <?php if (!empty($_st_seasons)): ?>
                <div style="display:flex;flex-direction:column;gap:.35rem;margin-bottom:.75rem">
                    <?php foreach ($_st_seasons as $s): ?>
                    <div style="display:flex;align-items:center;gap:.6rem;font-size:.83rem;color:var(--fg-334155, #334155)">
                        <strong style="min-width:0"><?= htmlspecialchars($s['name']) ?></strong>
                        <span style="color:var(--fg-64748b, #64748b)"><?= htmlspecialchars($s['start_date']) ?> &rarr; <?= htmlspecialchars($s['end_date']) ?></span>
                        <form method="post" action="/league.php?id=<?= $league_id ?>" style="margin:0 0 0 auto"
                              data-confirm="Delete this season? Standings history is unaffected — only the saved date window is removed." data-confirm-ok="Delete" data-confirm-danger="1">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                            <input type="hidden" name="action" value="season_delete">
                            <input type="hidden" name="season_id" value="<?= (int)$s['id'] ?>">
                            <button type="submit" style="background:none;border:none;color:var(--fg-dc2626, #dc2626);font-size:.78rem;cursor:pointer;font-weight:600">Delete</button>
                        </form>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <form method="post" action="/league.php?id=<?= $league_id ?>" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center;margin:0">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <input type="hidden" name="action" value="season_add">
                    <input type="text" name="season_name" placeholder="Season name (e.g. 2026 Fall)" required maxlength="60"
                           style="font-size:.83rem;padding:.35rem .5rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:6px;flex:1;min-width:160px">
                    <input type="date" name="season_start" required style="font-size:.83rem;padding:.35rem .5rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:6px">
                    <span style="color:var(--fg-64748b, #64748b)">&rarr;</span>
                    <input type="date" name="season_end" required style="font-size:.83rem;padding:.35rem .5rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:6px">
                    <button type="submit" style="font-size:.8rem;font-weight:600;padding:.4rem .75rem;border:none;border-radius:6px;background:#2563eb;color:#fff;cursor:pointer">Add season</button>
                </form>
            </div>
        </details>
        <?php endif; ?>

        <?php
        // Season header + champion. The champion is always the top QUALIFIED player
        // by avg score (the league's standard ranking) regardless of the current
        // rank-by toggle, and only once the season has actually ended.
        if ($_st_season):
            $_season_over = $_st_season['end_date'] < $today->format('Y-m-d');
            // Champion: by season POINTS when any were awarded in the window
            // (points payouts are the competitive season metric); tie-break wins
            // then avg_score. Pre-points seasons fall back to the avg_score rule.
            $_has_points = false;
            foreach ($leaderboard as $_r) { if ((int)$_r['points'] > 0) { $_has_points = true; break; } }
            $_champ = null;
            foreach ($leaderboard as $_r) {
                if ((int)$_r['qualified'] !== 1) continue;
                if ($_has_points) {
                    if ($_champ === null
                        || (int)$_r['points'] > (int)$_champ['points']
                        || ((int)$_r['points'] === (int)$_champ['points'] && (int)$_r['wins'] > (int)$_champ['wins'])
                        || ((int)$_r['points'] === (int)$_champ['points'] && (int)$_r['wins'] === (int)$_champ['wins'] && (float)$_r['avg_score'] > (float)$_champ['avg_score'])) {
                        $_champ = $_r;
                    }
                } else {
                    if ($_champ === null
                        || (float)$_r['avg_score'] > (float)$_champ['avg_score']
                        || ((float)$_r['avg_score'] === (float)$_champ['avg_score'] && (int)$_r['wins'] > (int)$_champ['wins'])) {
                        $_champ = $_r;
                    }
                }
            }
        ?>
        <div style="background:<?= $_season_over ? 'var(--bg-fffbeb, #fffbeb)' : 'var(--bg-eff6ff, #eff6ff)' ?>;border:1px solid <?= $_season_over ? 'var(--bd-fde68a, #fde68a)' : 'var(--bd-bfdbfe, #bfdbfe)' ?>;border-radius:8px;padding:.6rem .8rem;margin-bottom:1rem;font-size:.88rem;color:var(--fg-334155, #334155)">
            <strong><?= htmlspecialchars($_st_season['name']) ?></strong>
            <span style="color:var(--fg-64748b, #64748b)">(<?= htmlspecialchars($_st_season['start_date']) ?> &rarr; <?= htmlspecialchars($_st_season['end_date']) ?>)</span>
            <?php if ($_season_over && $_champ): ?>
                &mdash; &#127942; Champion: <strong><?= league_name_html((string)$_champ['display_name'], $_champ['known_as'] ?? null, $knownFirst, 'Known as') ?></strong>
                <span style="color:var(--fg-64748b, #64748b)">(<?= $_has_points ? (int)$_champ['points'] . ' pts, ' : 'score ' . $_champ['avg_score'] . ', ' ?><?= (int)$_champ['wins'] ?> win<?= (int)$_champ['wins'] === 1 ? '' : 's' ?>, <?= lg_money((int)$_champ['net']) ?>)</span>
            <?php elseif ($_season_over): ?>
                &mdash; season complete (no player reached the <?= $LB_MIN_GAMES ?>-game minimum)
            <?php else: ?>
                &mdash; in progress
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (empty($leaderboard)): ?>
        <div class="no-stats">
            <div class="icon">&#128200;</div>
            <?php if ($_st_range === 'all'): ?>
            <p>No finished games yet. Stats will appear after your first completed game (tournament or cash).</p>
            <?php else: ?>
            <p>No finished games in this date range. Try a wider range or select <strong>All time</strong>.</p>
            <?php endif; ?>
        </div>
        <?php else: ?>

        <?php if ($myStats): ?>
        <div class="my-stats">
            <?php
            $games   = (int)$myStats['games'];
            $tGames  = (int)$myStats['t_games'];
            $wins    = (int)$myStats['wins'];
            $winPct  = $tGames > 0 ? round($wins / $tGames * 100) : 0;
            $itmPct  = $tGames > 0 ? round((int)$myStats['itm'] / $tGames * 100) : 0;
            $net     = (int)$myStats['net'];
            $roi     = (int)$myStats['invested'] > 0 ? round($net / (int)$myStats['invested'] * 100) : 0;
            ?>
            <div class="stat-item"><div class="stat-value"><?= $games ?></div><div class="stat-label">Games</div></div>
            <div class="stat-item"><div class="stat-value stat-gold"><?= $wins ?></div><div class="stat-label">Wins</div></div>
            <div class="stat-item"><div class="stat-value"><?= $winPct ?>%</div><div class="stat-label">Win Rate</div></div>
            <div class="stat-item"><div class="stat-value"><?= $itmPct ?>%</div><div class="stat-label">In the $</div></div>
            <div class="stat-item"><div class="stat-value <?= $net >= 0 ? 'stat-gold' : 'stat-negative' ?>"><?= lg_money($net) ?></div><div class="stat-label">Net</div></div>
            <div class="stat-item"><div class="stat-value <?= $roi >= 0 ? 'stat-gold' : 'stat-negative' ?>"><?= $roi ?>%</div><div class="stat-label">ROI</div></div>
            <?php if ((int)$myStats['points'] > 0): ?>
            <div class="stat-item"><div class="stat-value" style="color:var(--fg-7c3aed, #7c3aed)"><?= (int)$myStats['points'] ?></div><div class="stat-label">Points</div></div>
            <?php endif; ?>
            <?php if ($tGames > 0): ?>
            <div class="stat-item"><div class="stat-value"><?= ordinal($myStats['best_finish']) ?></div><div class="stat-label">Best Finish</div></div>
            <div class="stat-item"><div class="stat-value stat-gold"><?= $myStats['avg_score'] ?></div><div class="stat-label">Avg Score</div></div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div style="display:flex;align-items:baseline;gap:1rem;flex-wrap:wrap;margin-bottom:.75rem">
            <h2 style="font-size:1.1rem;font-weight:700;margin:0">Leaderboard</h2>
            <?php
            $_rank_qs = 'id=' . $league_id . '&tab=stats&range=' . urlencode($_st_range)
                      . ($_st_from_in !== '' ? '&from=' . urlencode($_st_from_in) : '')
                      . ($_st_to_in   !== '' ? '&to='   . urlencode($_st_to_in)   : '');
            ?>
            <span style="font-size:.8rem;color:var(--fg-64748b, #64748b)">Rank by:
                <?php foreach (['points' => 'Points', 'score' => 'Score', 'net' => 'Net $', 'wins' => 'Wins'] as $rk => $rl): ?>
                    <?php if ($rk === $_st_rank): ?><strong style="color:var(--fg-1e293b, #1e293b)"><?= $rl ?></strong><?php else: ?><a href="?<?= $_rank_qs ?>&rank=<?= $rk ?>"><?= $rl ?></a><?php endif; ?><?= $rk !== 'wins' ? ' · ' : '' ?>
                <?php endforeach; ?>
            </span>
        </div>
        <table class="lb-table">
            <thead><tr>
                <th>#</th><th>Player</th><th>Games</th><th>Wins</th><th>Win%</th>
                <th class="lb-hide-mobile" title="Finished in the money (tournaments)">ITM%</th>
                <th title="League points from tournament payouts and bounties">Pts</th>
                <th>Net</th>
                <th class="lb-hide-mobile" title="Net / total buy-ins">ROI</th>
                <th title="Placement quality across tournaments (20-100)">Score</th>
                <th class="lb-hide-mobile">Best</th><th class="lb-hide-mobile">Avg</th>
            </tr></thead>
            <tbody>
            <?php $shownRank = 0; foreach ($leaderboard as $row):
                $qualified = (int)$row['qualified'] === 1;
                if ($qualified) $shownRank++;
                $games   = (int)$row['games'];
                $tGames  = (int)$row['t_games'];
                $wins    = (int)$row['wins'];
                $winPct  = $tGames > 0 ? round($wins / $tGames * 100) : null;
                $itmPct  = $tGames > 0 ? round((int)$row['itm'] / $tGames * 100) : null;
                $net     = (int)$row['net'];
                $roi     = (int)$row['invested'] > 0 ? round($net / (int)$row['invested'] * 100) : null;
                $isMe    = $row['player_key'] === (string)$uid;
                $isGuest = empty($row['user_id']);
                $rankCls = ($qualified && $shownRank <= 3) ? ' lb-rank-' . $shownRank : '';
                $histUrl = '/league_player.php?id=' . $league_id . '&pk=' . urlencode($row['player_key'])
                         . ($_st_season
                             ? '&range=custom&from=' . urlencode($_st_season['start_date']) . '&to=' . urlencode($_st_season['end_date'])
                             : '&range=' . urlencode($_st_range)
                               . ($_st_from_in !== '' ? '&from=' . urlencode($_st_from_in) : '')
                               . ($_st_to_in   !== '' ? '&to='   . urlencode($_st_to_in)   : ''));
            ?>
                <tr class="<?= $isMe ? 'is-me' : '' ?>"<?= $qualified ? '' : ' style="opacity:.55"' ?>>
                    <td class="lb-rank<?= $rankCls ?>"><?= $qualified ? $shownRank : '<span title="Needs ' . $LB_MIN_GAMES . ' games to rank">–</span>' ?></td>
                    <td class="lb-name"><a href="<?= htmlspecialchars($histUrl) ?>" style="color:inherit;text-decoration:none;border-bottom:1px dotted var(--bd-cbd5e1, #cbd5e1)"><?php $_lk = !empty($row['known_as']) && strcasecmp((string)$row['known_as'], (string)$row['display_name']) !== 0 ? (string)$row['known_as'] : ''; $_ln = !empty($row['known_as']) && $_lk === '' ? trim((string)$row['known_as']) : (string)$row['display_name']; ?><?= htmlspecialchars($_lk !== '' && $knownFirst ? $_lk : $_ln) ?></a><?= $_lk !== '' && $knownFirst !== 2 ? ' <span class="pk-known" title="' . ($knownFirst ? 'Their name on the site' : 'Known as') . '">(' . htmlspecialchars($knownFirst ? $row['display_name'] : $_lk) . ')</span>' : '' ?><?= $isGuest ? ' <span style="font-size:.68rem;color:var(--fg-64748b, #64748b);font-weight:600" title="Guest / walk-in (no account)">guest</span>' : '' ?></td>
                    <td><?= $games ?><?= $tGames > 0 && $games > $tGames ? '<span class="lb-hide-mobile" style="color:var(--fg-64748b, #64748b);font-size:.75rem"> (' . $tGames . 'T)</span>' : '' ?></td>
                    <td class="stat-gold"><?= $tGames > 0 ? $wins : '—' ?></td>
                    <td><?= $winPct !== null ? $winPct . '%' : '—' ?></td>
                    <td class="lb-hide-mobile"><?= $itmPct !== null ? $itmPct . '%' : '—' ?></td>
                    <td style="font-weight:700;color:var(--fg-7c3aed, #7c3aed)"><?= (int)$row['points'] > 0 ? (int)$row['points'] : '—' ?></td>
                    <td style="font-weight:700;color:<?= $net > 0 ? 'var(--fg-16a34a, #16a34a)' : ($net < 0 ? 'var(--fg-dc2626, #dc2626)' : 'var(--fg-64748b, #64748b)') ?>"><?= lg_money($net) ?></td>
                    <td class="lb-hide-mobile" style="color:<?= ($roi ?? 0) >= 0 ? 'var(--fg-16a34a, #16a34a)' : 'var(--fg-dc2626, #dc2626)' ?>"><?= $roi !== null ? $roi . '%' : '—' ?></td>
                    <td class="stat-gold" style="font-weight:700"><?= $row['avg_score'] !== null ? $row['avg_score'] : '—' ?></td>
                    <td class="lb-hide-mobile"><?= $tGames > 0 ? ordinal($row['best_finish']) : '—' ?></td>
                    <td class="lb-hide-mobile"><?= $tGames > 0 ? $row['avg_finish'] : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p style="font-size:.75rem;color:var(--fg-64748b, #64748b);margin-top:.5rem">
            Net counts tournament buy-ins/rebuys/add-ons vs recorded payouts, and cash-game buy-ins vs cash-outs, across finished games.
            Players need <?= $LB_MIN_GAMES ?> games to be ranked. Click a player for their game history.
        </p>
        <?php endif; ?>

    <?php elseif ($tab === 'rules'): ?>
        <div class="lg-card" style="display:block">
            <?php if (!$rulesPost): ?>
                <p style="color:var(--fg-64748b, #64748b)">No league rules have been set yet.</p>
                <?php if ($canPost): ?>
                <a href="?id=<?= $league_id ?>&tab=posts&new=rules" class="lg-btn lg-btn-primary" style="display:inline-block;margin-top:.25rem">Write the rules</a>
                <?php endif; ?>
            <?php else: ?>
                <?php $canEditRules = user_can_edit_post($db, $rulesPost, $uid, $isAdmin); ?>
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.75rem;gap:.5rem;flex-wrap:wrap">
                    <h2 style="margin:0;font-size:1.3rem;color:var(--fg-92400e, #92400e)">&#128220; <?= htmlspecialchars($rulesPost['title']) ?></h2>
                    <?php if ($canEditRules || $canPost): ?>
                    <div style="display:flex;gap:.5rem;flex-wrap:wrap">
                        <?php if ($canEditRules): ?>
                        <a href="?id=<?= $league_id ?>&tab=posts&edit=<?= (int)$rulesPost['id'] ?>"
                           class="lg-btn lg-btn-ghost" style="font-size:.75rem">Edit</a>
                        <?php endif; ?>
                        <?php if ($canPost): ?>
                        <form method="post" action="/league_posts_dl.php" style="margin:0"
                              data-confirm="Unset this post as the league rules? It will reappear in the main feed.">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                            <input type="hidden" name="action" value="clear_rules">
                            <input type="hidden" name="post_id" value="<?= (int)$rulesPost['id'] ?>">
                            <input type="hidden" name="redirect" value="/league.php?id=<?= $league_id ?>&tab=posts">
                            <button type="submit" class="lg-btn lg-btn-ghost" style="font-size:.75rem">Unset rules flag</button>
                        </form>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="post-body" style="line-height:1.75;color:var(--fg-334155, #334155)"><?= sanitize_html($rulesPost['content']) ?></div>
            <?php endif; ?>
        </div>

    <?php elseif ($tab === 'posts'): ?>
        <?php
        // Load league posts for this tab (excluding rules-flagged, excluding hidden — admins included).
        $lpStmt = $db->prepare("SELECT p.id, p.title, p.content, p.created_at, p.pinned, p.league_id, p.author_id, p.share_token, p.notified_at, p.notified_count, u.username AS author_name
                                FROM posts p LEFT JOIN users u ON u.id = p.author_id
                                WHERE p.league_id = ? AND p.is_rules_post = 0 AND p.hidden = 0
                                ORDER BY p.pinned DESC, p.created_at DESC");
        $lpStmt->execute([$league_id]);
        $leaguePosts = $lpStmt->fetchAll();

        // Sending a post to the members (issue 174): who it would reach, and
        // how each post already sent went (league_post_sends.result).
        $lpNotifyOn = $canPost && get_setting('notifications_enabled', '0') === '1';
        $lpAudN = 0; $lpAudPending = 0;
        if ($lpNotifyOn) {
            require_once __DIR__ . '/svc/leagues.php';
            $__aud = gn_league_post_audience($db, $league_id, $uid);
            $lpAudN = count($__aud['rows']); $lpAudPending = (int)$__aud['pending'];
        }
        $lpTally = [];
        if ($canPost) {
            $__t = $db->prepare("SELECT s.post_id, COALESCE(s.result, CASE WHEN s.attempted_at IS NULL THEN 'waiting' ELSE 'sending' END) AS r, COUNT(*) AS n
                                 FROM league_post_sends s JOIN posts p ON p.id = s.post_id WHERE p.league_id = ? GROUP BY s.post_id, r");
            $__t->execute([$league_id]);
            foreach ($__t->fetchAll() as $__r) $lpTally[(int)$__r['post_id']][$__r['r']] = (int)$__r['n'];
        }
        $lpPeople = fn(int $n) => $n . ' ' . ($n === 1 ? 'member' : 'members');

        $editPostId = (int)($_GET['edit'] ?? 0);
        $editPost   = null;
        if ($editPostId > 0) {
            $ep = $db->prepare('SELECT * FROM posts WHERE id = ? AND league_id = ?');
            $ep->execute([$editPostId, $league_id]);
            $editPost = $ep->fetch() ?: null;
            $ep->closeCursor();
            if ($editPost && !user_can_edit_post($db, $editPost, $uid, $isAdmin)) $editPost = null;
        }
        ?>

        <?php
        // When editing the rules post, round-trip the user back to the Rules tab on save/cancel.
        $backTab = ($editPost && !empty($editPost['is_rules_post'])) ? 'rules' : 'posts';
        // The "League rules" switch (issue 160): on when editing the rules post,
        // or when "Write the rules" on the empty Rules tab sent the host here.
        $lpNewRules = !$editPost && $canPost && ($_GET['new'] ?? '') === 'rules';
        $lpRulesOn  = $editPost ? !empty($editPost['is_rules_post']) : $lpNewRules;
        // Another post is the rules now: turning the switch on replaces it.
        $lpOtherRules = ($rulesPost && (!$editPost || (int)$rulesPost['id'] !== (int)$editPost['id'])) ? (string)$rulesPost['title'] : '';
        ?>
        <?php if ($canPost || ($editPost && $backTab === 'rules')):
            // Default the form to collapsed; expand if the user is editing an existing post
            // (they clicked Edit, so they want it open) or if their last submit failed and
            // bounced back with flash content (rare; assume open is safer than closing on them).
            $__post_form_open = ($editPost || $lpNewRules) ? true : false;
        ?>
        <?php if (!$__post_form_open): ?>
        <div class="lg-card" id="newPostToggleCard" style="display:block">
            <button type="button" id="newPostToggle"
                    data-act="openNewPostForm"
                    class="lg-btn lg-btn-primary"
                    style="width:100%;text-align:left;display:flex;align-items:center;gap:.5rem;padding:.75rem 1rem">
                <span style="font-size:1.1rem;line-height:1">&#43;</span>
                <span>New post</span>
            </button>
        </div>
        <?php endif; ?>
        <div class="lg-card" id="newPostFormCard" style="display:<?= $__post_form_open ? 'block' : 'none' ?>">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.75rem">
                <h3 style="margin:0" id="lpFormHeading" data-mode="<?= $editPost ? 'edit' : 'new' ?>"><?= $editPost ? ($lpRulesOn ? 'Edit rules' : 'Edit post') : ($lpRulesOn ? 'New rules' : 'New post') ?></h3>
                <?php if (!$editPost): ?>
                <button type="button" data-act="closeNewPostForm" class="lg-btn lg-btn-ghost"
                        style="font-size:.78rem;padding:.3rem .7rem"
                        title="Close without saving">&times; Close</button>
                <?php endif; ?>
            </div>
            <form method="post" action="/league_posts_dl.php" id="leaguePostForm">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <input type="hidden" name="action" value="<?= $editPost ? 'update' : 'create' ?>">
                <input type="hidden" name="league_id" value="<?= $league_id ?>">
                <?php if ($editPost): ?>
                    <input type="hidden" name="post_id" value="<?= (int)$editPost['id'] ?>">
                <?php endif; ?>
                <input type="hidden" name="redirect" value="/league.php?id=<?= $league_id ?>&tab=<?= $backTab ?>">
                <label style="display:block;font-size:.8rem;font-weight:600;margin-bottom:.25rem">Title</label>
                <input type="text" name="title" required maxlength="200" value="<?= htmlspecialchars($editPost['title'] ?? '') ?>"
                       style="width:100%;padding:.5rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;margin-bottom:.75rem;font:inherit">
                <label style="display:block;font-size:.8rem;font-weight:600;margin-bottom:.25rem">Content</label>
                <textarea id="lp-editor" name="content"><?= htmlspecialchars($editPost['content'] ?? '') ?></textarea>
                <?php if ($canPost): ?>
                <input type="hidden" name="rules_field" value="1">
                <label class="lp-rules">
                    <input type="checkbox" switch role="switch" class="lp-switch" name="rules" value="1" id="lpRules"
                           data-act-change="onLpRulesChange" data-was="<?= ($editPost && !empty($editPost['is_rules_post'])) ? '1' : '0' ?>"
                           data-other="<?= htmlspecialchars($lpOtherRules, ENT_QUOTES | ENT_SUBSTITUTE) ?>"<?= $lpRulesOn ? ' checked' : '' ?>>
                    <span><strong>League rules</strong>
                        <span class="lp-notify-hint">Shown on the Rules tab and the League Rules button, not in the feed<?= $lpOtherRules !== '' ? '. Replaces &ldquo;' . htmlspecialchars($lpOtherRules) . '&rdquo;, which goes back to the feed' : '' ?>.</span></span>
                </label>
                <?php endif; ?>
                <?php if (!$editPost && $lpNotifyOn && $lpAudN > 0): ?>
                <label class="lp-notify" id="lpNotifyRow"<?= $lpRulesOn ? ' hidden' : '' ?>>
                    <input type="checkbox" name="notify" value="1" id="lpNotify" data-count="<?= $lpAudN ?>">
                    <span><strong>Also send it to the members</strong> by email or text (<?= $lpPeople($lpAudN) ?>)
                        <span class="lp-notify-hint">Each member gets it the way they usually hear from the site<?= $lpAudPending > 0 ? ', and those who have not joined yet get a link to read it without signing in' : '' ?>. A post can be sent only once.</span></span>
                </label>
                <?php endif; ?>
                <div style="display:flex;gap:.5rem;margin-top:.75rem">
                    <button type="submit" class="lg-btn lg-btn-primary"><?= $editPost ? 'Save changes' : 'Publish' ?></button>
                    <?php if ($editPost): ?>
                    <a href="?id=<?= $league_id ?>&tab=<?= $backTab ?>" class="lg-btn lg-btn-ghost">Cancel</a>
                    <?php elseif ($lpNewRules): ?>
                    <a href="?id=<?= $league_id ?>&tab=rules" class="lg-btn lg-btn-ghost">Cancel</a>
                    <?php else: ?>
                    <button type="button" data-act="closeNewPostForm" class="lg-btn lg-btn-ghost">Cancel</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
        <script src="/vendor/jodit/jodit.min.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/jodit/jodit.min.js') ?: 0)) ?>" defer></script>
        <link rel="stylesheet" href="/vendor/jodit/jodit.min.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/jodit/jodit.min.css') ?: 0)) ?>">
        <script nonce="<?= csp_nonce() ?>">
            // Jodit must be initialized only after the editor's container is visible;
            // initializing inside a display:none parent causes height/toolbar glitches.
            // For edit mode the form starts open, so we init immediately. For "new post"
            // mode the form is collapsed; we init the first time the user expands it.
            let _joditReady = false;
            function _initLeaguePostEditor() {
                if (_joditReady || typeof Jodit === 'undefined') return;
                _joditReady = true;
                Jodit.make('#lp-editor', {
                    theme: (typeof pkIsDark === 'function' && pkIsDark()) ? 'dark' : 'default',   // dark mode (v1.34.0)
                    // Jodit pulls js-beautify and ACE from cdnjs on load. script-src is 'self',
                    // so both are refused and the features never worked here — this just stops
                    // two dead cross-origin requests and the console noise on every page with an
                    // editor. Source view still opens, as a plain textarea without highlighting.
                    beautifyHTML: false,
                    sourceEditor: 'area',
                    height: 340,
                    toolbarAdaptive: false,
                    buttons: ['bold','italic','underline','|','ul','ol','|','outdent','indent','|','link','image','|','hr','brush','|','source','|','undo','redo'],
                    uploader: {
                        url: '/upload.php',
                        headers: {},
                        format: 'json',
                        prepareData: function(fd) { fd.append('csrf_token', '<?= htmlspecialchars(csrf_token()) ?>'); fd.append('feature', 'posts'); return fd; },
                        isSuccess: function(r){ return r && r.ok; },
                        process: function(r){ return { files: [r.url], baseurl: '' }; },
                        defaultHandlerSuccess: function(data){ var img = this.j.createInside.element('img'); img.setAttribute('src', data.files[0]); this.j.s.insertImage(img); }
                    }
                });
            }
            function openNewPostForm() {
                const toggle = document.getElementById('newPostToggleCard');
                const form   = document.getElementById('newPostFormCard');
                if (toggle) toggle.style.display = 'none';
                if (form)   form.style.display = 'block';
                _initLeaguePostEditor();
                const titleInput = document.querySelector('#leaguePostForm input[name="title"]');
                if (titleInput) titleInput.focus();
            }
            // The "League rules" switch (issue 160): the rules are not sent out,
            // so it hides "Also send it to the members", and the heading follows it.
            function onLpRulesChange() {
                var sw = document.getElementById('lpRules');
                var on = !!(sw && sw.checked);
                var row = document.getElementById('lpNotifyRow');
                if (row) { row.hidden = on; if (on) { var nb = document.getElementById('lpNotify'); if (nb) nb.checked = false; } }
                var h = document.getElementById('lpFormHeading');
                if (h) h.textContent = (h.dataset.mode === 'edit' ? 'Edit ' : 'New ') + (on ? 'rules' : 'post');
            }
            // Saving asks first when it replaces the league's rules post, or
            // when "Also send it to the members" is ticked.
            (function () {
                var f = document.getElementById('leaguePostForm');
                if (!f) return;
                var asked = false;
                var esc = function (t) { return String(t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
                f.addEventListener('submit', async function (e) {
                    if (asked) return;
                    var sw = document.getElementById('lpRules');
                    var replacing = sw && sw.checked && sw.dataset.was !== '1' && sw.dataset.other;
                    var box = document.getElementById('lpNotify');
                    var sending = box && box.checked && !(sw && sw.checked);
                    if (!replacing && !sending) return;
                    e.preventDefault();
                    if (replacing && !(await pkConfirm('This replaces <strong>' + esc(sw.dataset.other) + '</strong> as the league rules. That post goes back to the feed.',
                            { title: 'Replace the league rules', okLabel: 'Replace them' }))) return;
                    if (sending) {
                        var n = parseInt(box.dataset.count, 10) || 0;
                        var t = (f.querySelector('input[name="title"]').value || '').trim();
                        if (!(await pkConfirm('Send <strong>' + esc(t) + '</strong> to ' + n + (n === 1 ? ' member' : ' members') + ' by email or text? A post can be sent only once.',
                                { title: 'Send to members', okLabel: 'Post and send' }))) return;
                    }
                    asked = true;
                    if (f.requestSubmit) f.requestSubmit(); else f.submit();
                });
            })();
            function closeNewPostForm() {
                const toggle = document.getElementById('newPostToggleCard');
                const form   = document.getElementById('newPostFormCard');
                if (form)   form.style.display = 'none';
                if (toggle) toggle.style.display = 'block';
            }
            <?php if ($__post_form_open): ?>
            // Edit mode: form is already visible. jodit.min.js is deferred, so
            // init on DOMContentLoaded (deferred scripts have run by then).
            document.addEventListener('DOMContentLoaded', _initLeaguePostEditor);
            <?php endif; ?>
        </script>
        <?php endif; ?>

        <?php if (empty($leaguePosts)): ?>
            <div class="lg-card" style="display:block;text-align:center;color:var(--fg-64748b, #64748b);padding:2.5rem 1rem">
                <div style="font-size:2rem">&#128196;</div>
                <p style="margin-top:.5rem">No posts yet.</p>
            </div>
        <?php else: foreach ($leaguePosts as $lp):
            $lp_can_edit = user_can_edit_post($db, $lp, $uid, $isAdmin);
            $lp_comments_stmt = $db->prepare("SELECT c.*, u.username, u.avatar_path FROM comments c JOIN users u ON u.id = c.user_id WHERE c.type='post' AND c.content_id = ? ORDER BY c.created_at ASC");
            $lp_comments_stmt->execute([$lp['id']]);
            $lp_comments = $lp_comments_stmt->fetchAll();
            // Reactions and Mute replies (issue 199, _post_social.php).
            require_once __DIR__ . '/_post_social.php';
            $lp_react  = post_reactions_for($db, 'post', [(int)$lp['id']], $uid, $knownById, $knownFirst)[(int)$lp['id']] ?? [];
            $lp_creact = post_reactions_for($db, 'comment', array_column($lp_comments, 'id'), $uid, $knownById, $knownFirst);
            $lp_reply  = post_reply_state($db, (int)$lp['id'], $uid);
        ?>
        <div class="lg-card" style="display:block" id="post-<?= (int)$lp['id'] ?>">
            <div style="display:flex;align-items:center;gap:.75rem;margin-bottom:.5rem;font-size:.78rem;color:var(--fg-64748b, #64748b);flex-wrap:wrap">
                <?php if ($lp['pinned']): ?><span class="pin-badge">&#128204; Pinned</span><?php endif; ?>
                <?php if (!empty($lp['share_token'])): ?>
                    <span title="This post has a public share link" style="font-size:.7rem;font-weight:600;color:var(--fg-166534, #166534);background:var(--bg-dcfce7, #dcfce7);border:1px solid var(--bd-86efac, #86efac);border-radius:999px;padding:.1rem .5rem">&#128279; Public link</span>
                <?php endif; ?>
                <span>&#128197; <?= htmlspecialchars((new DateTime($lp['created_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(display_timezone()))->format('F j, Y')) ?></span>
                <?php if (!empty($lp['author_name'])): ?><span>by <?= $lgName((string)$lp['author_name'], $lp['author_id'] ?? 0) ?></span><?php endif; ?>
                <?php if ($canPost && !empty($lp['notified_at'])):
                    $__tl = $lpTally[(int)$lp['id']] ?? [];
                    $__left = ($__tl['waiting'] ?? 0) + ($__tl['sending'] ?? 0);
                    $__bits = [];
                    if (!empty($__tl['sent']))    $__bits[] = $__tl['sent'] . ' sent';
                    if (!empty($__tl['queued']))  $__bits[] = $__tl['queued'] . ' waiting on the mail server';
                    if (!empty($__tl['muted']))   $__bits[] = $__tl['muted'] . ' turned League news off (bell only)';
                    if (!empty($__tl['bell']))    $__bits[] = $__tl['bell'] . ' with no email or text set (bell only)';
                    if ($__left)                  $__bits[] = $__left . ' still sending';
                    if (!empty($__tl['failed']))  $__bits[] = $__tl['failed'] . ' failed';
                    if (!empty($__tl['skipped'])) $__bits[] = $__tl['skipped'] . ' could not be reached';
                    if (!empty($__tl['dropped'])) $__bits[] = $__tl['dropped'] . ' left the league first';
                    $__when = (new DateTime($lp['notified_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(display_timezone()))->format('M j, g:i a'); ?>
                <span class="lp-sent<?= !empty($__tl['failed']) ? ' has-failed' : '' ?>">&#9993; Sent to <?= $lpPeople((int)$lp['notified_count']) ?> &middot; <?= htmlspecialchars($__when) ?><?= $__bits ? ' (' . htmlspecialchars(implode(', ', $__bits)) . ')' : '' ?></span>
                <?php endif; ?>
                <?php if ($lp_can_edit): ?>
                <?php $__pbtn = 'font-size:.72rem;padding:.25rem .7rem;min-width:72px;text-align:center;line-height:1.2;box-sizing:border-box;display:inline-flex;align-items:center;justify-content:center'; ?>
                <div style="margin-left:auto;display:flex;gap:.4rem;align-items:center;flex-wrap:wrap">
                    <a href="?id=<?= $league_id ?>&tab=posts&edit=<?= (int)$lp['id'] ?>" class="lg-btn lg-btn-ghost" style="<?= $__pbtn ?>">Edit</a>
                    <form method="post" action="/league_posts_dl.php" style="margin:0" data-confirm="Delete this post?" data-confirm-ok="Delete" data-confirm-danger="1">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="post_id" value="<?= (int)$lp['id'] ?>">
                        <input type="hidden" name="redirect" value="/league.php?id=<?= $league_id ?>&tab=posts">
                        <button type="submit" class="lg-btn lg-btn-ghost" style="<?= $__pbtn ?>;color:var(--fg-ef4444, #ef4444)">Delete</button>
                    </form>
                    <?php if ($lpNotifyOn && empty($lp['notified_at']) && $lpAudN > 0): ?>
                    <form method="post" action="/league_posts_dl.php" style="margin:0"
                          data-confirm="<?= htmlspecialchars('Send "' . $lp['title'] . '" to ' . $lpPeople($lpAudN) . ' by email or text?' . ($lpAudPending > 0 ? ' Those who have not joined yet get a link to read it without signing in, so the post gets a public link.' : '') . ' A post can be sent only once.', ENT_QUOTES | ENT_SUBSTITUTE) ?>"
                          data-confirm-ok="Send">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <input type="hidden" name="action" value="notify">
                        <input type="hidden" name="post_id" value="<?= (int)$lp['id'] ?>">
                        <input type="hidden" name="redirect" value="/league.php?id=<?= $league_id ?>&tab=posts#post-<?= (int)$lp['id'] ?>">
                        <button type="submit" class="lg-btn lg-btn-ghost" style="<?= $__pbtn ?>;color:var(--fg-1d4ed8, #1d4ed8)">&#9993; Send to members</button>
                    </form>
                    <?php endif; ?>
                    <?php if ($canPost): ?>
                    <form method="post" action="/league_posts_dl.php" style="margin:0"
                          data-confirm="<?= htmlspecialchars($rulesPost ? 'This will replace the current league rules post. Continue?' : 'Mark this post as the league rules? It will be moved out of the main feed and accessible via the League Rules button.', ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <input type="hidden" name="action" value="set_rules">
                        <input type="hidden" name="post_id" value="<?= (int)$lp['id'] ?>">
                        <input type="hidden" name="redirect" value="/league.php?id=<?= $league_id ?>&tab=rules">
                        <button type="submit" class="lg-btn lg-btn-ghost" style="<?= $__pbtn ?>;color:var(--fg-92400e, #92400e)">Set as rules</button>
                    </form>
                    <?php if (empty($lp['share_token'])): ?>
                    <form method="post" action="/league_posts_dl.php" style="margin:0"
                          data-confirm="Make this post readable by anyone with the link? It will not appear in any public feed.";">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <input type="hidden" name="action" value="share_enable">
                        <input type="hidden" name="post_id" value="<?= (int)$lp['id'] ?>">
                        <input type="hidden" name="redirect" value="/league.php?id=<?= $league_id ?>&tab=posts#post-<?= (int)$lp['id'] ?>">
                        <button type="submit" class="lg-btn lg-btn-ghost" style="<?= $__pbtn ?>;color:var(--fg-166534, #166534)">Make public</button>
                    </form>
                    <?php else: ?>
                    <button type="button" class="lg-btn lg-btn-ghost" style="<?= $__pbtn ?>;color:var(--fg-166534, #166534)"
                            data-act="toggleSharePanel" data-a1="<?= (int)$lp['id'] ?>">
                        Share link
                    </button>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php if ($canPost && !empty($lp['share_token'])):
                $__share_url = get_site_url() . '/post_public.php?token=' . $lp['share_token'];
                if (get_setting('url_shortener_enabled') === '1') { $__share_url = shorten_url($__share_url); }
            ?>
            <div id="share-panel-<?= (int)$lp['id'] ?>" style="display:none;background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;padding:.75rem 1rem;margin-bottom:.75rem;font-size:.82rem;color:var(--fg-475569, #475569)">
                <div style="margin-bottom:.5rem"><strong>Public link</strong> &mdash; anyone with this URL can read the post (it stays hidden from feeds).</div>
                <div style="display:flex;gap:.4rem;align-items:center;flex-wrap:wrap">
                    <input type="text" readonly value="<?= htmlspecialchars($__share_url) ?>"
                           id="share-url-<?= (int)$lp['id'] ?>"
                           data-select-all-on-focus="1"
                           style="flex:1;min-width:200px;font-family:monospace;font-size:.78rem;padding:.35rem .5rem;border:1px solid var(--bd-cbd5e1, #cbd5e1);border-radius:5px;background:var(--bg-ffffff, #ffffff)">
                    <button type="button" class="lg-btn lg-btn-ghost" style="font-size:.72rem;padding:.25rem .7rem"
                            data-act="copySharePanelUrl" data-a1="@self" data-a2="<?= (int)$lp['id'] ?>">Copy</button>
                    <form method="post" action="/league_posts_dl.php" style="margin:0"
                          data-confirm="Generate a new link? The current link will stop working.";">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <input type="hidden" name="action" value="share_regen">
                        <input type="hidden" name="post_id" value="<?= (int)$lp['id'] ?>">
                        <input type="hidden" name="redirect" value="/league.php?id=<?= $league_id ?>&tab=posts#post-<?= (int)$lp['id'] ?>">
                        <button type="submit" class="lg-btn lg-btn-ghost" style="font-size:.72rem;padding:.25rem .7rem;color:var(--fg-92400e, #92400e)">Regenerate</button>
                    </form>
                    <form method="post" action="/league_posts_dl.php" style="margin:0"
                          data-confirm="Disable the public link? The URL will stop working immediately.";">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <input type="hidden" name="action" value="share_disable">
                        <input type="hidden" name="post_id" value="<?= (int)$lp['id'] ?>">
                        <input type="hidden" name="redirect" value="/league.php?id=<?= $league_id ?>&tab=posts#post-<?= (int)$lp['id'] ?>">
                        <button type="submit" class="lg-btn lg-btn-ghost" style="font-size:.72rem;padding:.25rem .7rem;color:var(--fg-ef4444, #ef4444)">Disable</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
            <h3 style="margin:0 0 .5rem;font-size:1.15rem"><?= htmlspecialchars($lp['title']) ?></h3>
            <div class="post-body" style="line-height:1.75;color:var(--fg-334155, #334155)"><?= sanitize_html($lp['content']) ?></div>
            <?= post_react_bar_html('post', (int)$lp['id'], $lp_react, true) ?>

            <div class="comments-section" id="csec-<?= (int)$lp['id'] ?>" style="margin-top:1rem;padding-top:.75rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">
                <div class="comments-heading" data-act="toggleComments" data-a1="<?= (int)$lp['id'] ?>" role="button" tabindex="0" aria-expanded="false" aria-controls="cmts-body-<?= (int)$lp['id'] ?>" style="cursor:pointer;user-select:none">
                    <span class="cmts-toggle-label" style="display:flex;align-items:center;gap:.4rem;color:var(--fg-475569, #475569);font-size:.85rem;font-weight:600">
                        <span class="cmts-chevron" style="font-size:.65rem;color:var(--fg-64748b, #64748b)">&#9658;</span>
                        <?= count($lp_comments) ?> Comment<?= count($lp_comments) !== 1 ? 's' : '' ?>
                    </span>
                </div>
                <div class="comments-body" id="cmts-body-<?= (int)$lp['id'] ?>" style="display:none;margin-top:.65rem">
                    <?php foreach ($lp_comments as $c): ?>
                    <div class="comment" id="cmt-<?= (int)$c['id'] ?>" style="display:flex;gap:.6rem;margin-bottom:.6rem">
                        <?= avatar_html($c['username'], $c['avatar_path'] ?? null, 30) ?>
                        <div class="comment-content" style="flex:1;min-width:0">
                            <div style="font-size:.75rem;color:var(--fg-64748b, #64748b);margin-bottom:.15rem">
                                <strong style="color:var(--fg-334155, #334155)"><?= $lgName((string)$c['username'], $c['user_id'] ?? 0) ?></strong>
                                <?= htmlspecialchars((new DateTime($c['created_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(display_timezone()))->format('M j, Y g:i A')) ?>
                            </div>
                            <div style="font-size:.9rem;color:var(--fg-334155, #334155)"><?= htmlspecialchars($c['body']) ?></div>
                            <?= pictures_html(attachment_list($c['attachment'] ?? null), COMMENT_UPLOAD_URL) ?>
                            <?= post_react_bar_html('comment', (int)$c['id'], $lp_creact[(int)$c['id']] ?? [], true) ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?= post_reply_mute_html((int)$lp['id'], $lp_reply) ?>
                    <form method="post" action="/comment.php" enctype="multipart/form-data" class="comment-form cm-form" style="margin-top:.5rem">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <input type="hidden" name="action" value="add">
                        <input type="hidden" name="type" value="post">
                        <input type="hidden" name="content_id" value="<?= (int)$lp['id'] ?>">
                        <input type="hidden" name="redirect" value="/league.php?id=<?= $league_id ?>&tab=posts#post-<?= (int)$lp['id'] ?>">
                        <div class="cm-compose">
                            <textarea name="body" class="cm-body" placeholder="Write a comment… (paste a screenshot to attach it)" maxlength="2000" style="min-height:60px"></textarea>
                            <div class="cm-thumbs" hidden></div>
                        </div>
                        <input type="file" name="image[]" class="cm-file" accept="image/jpeg,image/png,image/gif,image/webp" multiple hidden>
                        <div style="display:flex;gap:.4rem;align-items:center;margin-top:.35rem">
                            <button type="button" class="lg-btn lg-btn-ghost cm-pick" title="Attach pictures" aria-label="Attach pictures" style="font-size:.95rem;min-width:40px">&#128247;</button>
                            <button type="submit" class="lg-btn lg-btn-primary" style="font-size:.8rem">Post</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <?php endforeach; endif; ?>

        <script nonce="<?= csp_nonce() ?>">
        function toggleComments(pid) {
            var body = document.getElementById('cmts-body-' + pid);
            if (!body) return;
            body.style.display = body.style.display === 'none' ? '' : 'none';
            var head = document.querySelector('[data-act="toggleComments"][data-a1="' + pid + '"]');
            if (head) head.setAttribute('aria-expanded', body.style.display === 'none' ? 'false' : 'true');
        }
        </script>

    <?php elseif ($tab === 'api' && $isOwner): ?>
        <?php
        $akStmt = $db->prepare(
            "SELECT id, label, created_at, last_used_at, scopes
               FROM api_keys
              WHERE league_id = ? AND revoked_at IS NULL
              ORDER BY created_at DESC"
        );
        $akStmt->execute([$league_id]);
        $api_keys = $akStmt->fetchAll();
        $ak_local_tz = new DateTimeZone(display_timezone());
        $ak_fmt = function (?string $utc) use ($ak_local_tz): string {
            if (!$utc) return '—';
            try { return (new DateTime($utc, new DateTimeZone('UTC')))->setTimezone($ak_local_tz)->format('M j, Y g:i A'); }
            catch (Exception $e) { return $utc; }
        };
        ?>
        <div class="lg-card" style="display:block">
            <h3 style="margin:0 0 .5rem">API keys</h3>
            <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin:0 0 1rem;line-height:1.55">
                Issue API keys for sister sites or other trusted consumers. Each key
                is bound to <strong><?= htmlspecialchars($league['name']) ?></strong>. A read-only key can
                read this league's events, posts, and member roster; a read + write key can also change them, via
                <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.1rem .35rem;border-radius:4px">/api/v1/...</code>.
                Keys are hashed at rest; the plaintext is shown exactly once at creation.
                Personal contact info (emails, phones) is never returned by the API.
            </p>
            <form method="post" action="/league_api_keys_dl.php" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:flex-end;margin-bottom:1.25rem">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="league_id" value="<?= $league_id ?>">
                <input type="hidden" name="redirect" value="/league.php?id=<?= $league_id ?>&tab=api">
                <label style="display:flex;flex-direction:column;gap:.25rem;font-size:.8rem;font-weight:600;color:var(--fg-475569, #475569);flex:1;min-width:240px">
                    Label
                    <input type="text" name="label" maxlength="80" required
                           placeholder="e.g. westside-poker sister site"
                           style="padding:.5rem .65rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font:inherit">
                </label>
                <label style="display:flex;flex-direction:column;gap:.25rem;font-size:.8rem;font-weight:600;color:var(--fg-475569, #475569);min-width:170px">
                    Scope
                    <select name="scopes" style="padding:.5rem .65rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font:inherit;background:var(--bg-ffffff, #ffffff)">
                        <option value="read">Read-only</option>
                        <option value="read,write">Read + write (events, guests, posts, members)</option>
                    </select>
                </label>
                <button type="submit" class="lg-btn">Mint key</button>
            </form>

            <?php if (empty($api_keys)): ?>
                <p style="color:var(--fg-64748b, #64748b);font-size:.9rem;margin:0">No keys yet.</p>
            <?php else: ?>
            <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                <thead>
                    <tr style="text-align:left">
                        <th style="font-size:.7rem;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-64748b, #64748b);padding:.55rem .6rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)">Label</th>
                        <th style="font-size:.7rem;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-64748b, #64748b);padding:.55rem .6rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)">Scope</th>
                        <th style="font-size:.7rem;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-64748b, #64748b);padding:.55rem .6rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)">Created</th>
                        <th style="font-size:.7rem;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-64748b, #64748b);padding:.55rem .6rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)">Last used</th>
                        <th style="border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($api_keys as $k): $hasWrite = strpos((string)($k['scopes'] ?? 'read'), 'write') !== false; ?>
                    <tr>
                        <td style="padding:.55rem .6rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)"><?= htmlspecialchars($k['label']) ?></td>
                        <td style="padding:.55rem .6rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)">
                            <?php if ($hasWrite): ?>
                                <span title="Read + write" style="display:inline-block;font-size:.7rem;font-weight:700;padding:.1rem .5rem;border-radius:999px;background:var(--bg-fef3c7, #fef3c7);color:var(--fg-92400e, #92400e)">read,write</span>
                            <?php else: ?>
                                <span title="Read-only" style="display:inline-block;font-size:.7rem;font-weight:700;padding:.1rem .5rem;border-radius:999px;background:var(--bg-e0e7ff, #e0e7ff);color:var(--fg-3730a3, #3730a3)">read</span>
                            <?php endif; ?>
                        </td>
                        <td style="padding:.55rem .6rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)"><?= htmlspecialchars($ak_fmt($k['created_at'])) ?></td>
                        <td style="padding:.55rem .6rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)"><?= htmlspecialchars($ak_fmt($k['last_used_at'])) ?></td>
                        <td style="padding:.55rem .6rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);text-align:right">
                            <form method="post" action="/league_api_keys_dl.php" style="margin:0;display:inline" data-confirm="Delete this API key permanently? Consumers using it will start getting 401 immediately. This cannot be undone." data-confirm-ok="Delete" data-confirm-danger="1">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                <input type="hidden" name="action" value="revoke">
                                <input type="hidden" name="key_id" value="<?= (int)$k['id'] ?>">
                                <input type="hidden" name="redirect" value="/league.php?id=<?= $league_id ?>&tab=api">
                                <button type="submit" class="lg-btn lg-btn-ghost" style="font-size:.78rem;padding:.3rem .8rem;color:var(--fg-dc2626, #dc2626)">Revoke</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>

        <?php $api_base = rtrim(get_site_url(), '/') . '/api/v1'; ?>
        <div class="lg-card" style="display:block">
            <h3 style="margin:0 0 .75rem">Quick reference</h3>
            <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin:0 0 1rem;line-height:1.55">
                Use the key in an <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.1rem .35rem;border-radius:4px">Authorization</code>
                header. Every endpoint returns JSON with <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.1rem .35rem;border-radius:4px">{"ok": true, "data": ...}</code>
                on success or <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.1rem .35rem;border-radius:4px">{"ok": false, "error": "..."}</code>
                on failure. The read endpoints are listed below. A read + write key can also create and change events, guest lists, posts and members; those endpoints are in the full reference.
            </p>

            <h4 style="font-size:.85rem;font-weight:700;color:var(--fg-0f172a, #0f172a);margin:1.25rem 0 .5rem">Authentication</h4>
            <pre style="background:#0f172a;color:#e2e8f0;border-radius:6px;padding:.75rem 1rem;font-size:.78rem;line-height:1.55;overflow-x:auto;margin:0 0 .5rem"><code>curl -H 'Authorization: Bearer YOUR_KEY' \
     <?= htmlspecialchars($api_base) ?>/league</code></pre>
            <p style="font-size:.78rem;color:var(--fg-64748b, #64748b);margin:0 0 1rem">
                Header is preferred. If your client can't set headers,
                <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.1rem .35rem;border-radius:4px">?key=YOUR_KEY</code>
                works as a fallback (still over HTTPS).
            </p>

            <h4 style="font-size:.85rem;font-weight:700;color:var(--fg-0f172a, #0f172a);margin:1.25rem 0 .5rem">Endpoints</h4>
            <table style="width:100%;border-collapse:collapse;font-size:.82rem">
                <thead>
                    <tr style="text-align:left;color:var(--fg-64748b, #64748b);font-size:.7rem;text-transform:uppercase;letter-spacing:.05em">
                        <th style="padding:.45rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);width:32%">Path</th>
                        <th style="padding:.45rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9)">What it returns</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);font-family:ui-monospace,monospace;color:var(--fg-0f172a, #0f172a)">GET /api/v1/league</td>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);color:var(--fg-475569, #475569)">Name, description, member count, created_at.</td>
                    </tr>
                    <tr>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);font-family:ui-monospace,monospace;color:var(--fg-0f172a, #0f172a)">GET /api/v1/members</td>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);color:var(--fg-475569, #475569)">Display name, role, joined_at, pending flag. <strong>No emails or phones</strong>.</td>
                    </tr>
                    <tr>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);font-family:ui-monospace,monospace;color:var(--fg-0f172a, #0f172a)">GET /api/v1/events</td>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);color:var(--fg-475569, #475569)">
                            Events with RSVP yes/no/maybe counts.<br>
                            Optional: <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px;font-size:.75rem">?from=YYYY-MM-DD&amp;to=YYYY-MM-DD</code>
                            (default: today through +90 days, capped at 366).
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);font-family:ui-monospace,monospace;color:var(--fg-0f172a, #0f172a)">GET /api/v1/posts</td>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);color:var(--fg-475569, #475569)">
                            League posts (excludes hidden, drafts, rules post).<br>
                            Optional: <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px;font-size:.75rem">?limit=20&amp;offset=0</code> (max limit 50).
                            Posts with public share links include <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px;font-size:.75rem">share_url</code>.
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);font-family:ui-monospace,monospace;color:var(--fg-0f172a, #0f172a)">GET /api/v1/rules</td>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);color:var(--fg-475569, #475569)">
                            The league's rules post (sanitized HTML).
                            Returns <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px;font-size:.75rem">rules: null</code> when no rules post is set.
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);font-family:ui-monospace,monospace;color:var(--fg-0f172a, #0f172a)">GET /api/v1/</td>
                        <td style="padding:.5rem .55rem;border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9);color:var(--fg-475569, #475569)">Discovery: lists endpoints + auth instructions. No key required.</td>
                    </tr>
                </tbody>
            </table>

            <h4 style="font-size:.85rem;font-weight:700;color:var(--fg-0f172a, #0f172a);margin:1.25rem 0 .5rem">Error codes</h4>
            <ul style="font-size:.82rem;color:var(--fg-475569, #475569);margin:0 0 .5rem 1.25rem;padding:0;line-height:1.7">
                <li><code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px">401</code> &mdash; missing, malformed, or revoked key.</li>
                <li><code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px">400</code> &mdash; bad parameter (e.g. <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px">from</code> after <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px">to</code>, window over 366 days).</li>
                <li><code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px">404</code> &mdash; the league bound to the key was deleted.</li>
                <li><code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px">403</code> &mdash; a read-only key used on a write endpoint.</li>
                <li><code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px">405</code> &mdash; a method the endpoint does not accept.</li>
                <li><code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px">429</code> &mdash; more than 120 requests in a minute, or 60 writes in an hour on one endpoint.</li>
            </ul>

            <h4 style="font-size:.85rem;font-weight:700;color:var(--fg-0f172a, #0f172a);margin:1.25rem 0 .5rem">Caching &amp; rate limits</h4>
            <p style="font-size:.82rem;color:var(--fg-475569, #475569);margin:0;line-height:1.6">
                Responses set <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px">Cache-Control: public, max-age=60</code>,
                so consumers should cache for at least a minute. CORS is allowed from any origin
                (<code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.05rem .3rem;border-radius:3px">Access-Control-Allow-Origin: *</code>).
                There is no hard rate limit yet, but every request is logged &mdash; abuse will
                result in the key being revoked.
            </p>

            <h4 style="font-size:.85rem;font-weight:700;color:var(--fg-0f172a, #0f172a);margin:1.25rem 0 .5rem">If your key leaks</h4>
            <p style="font-size:.82rem;color:var(--fg-475569, #475569);margin:0;line-height:1.6">
                Click <strong>Revoke</strong> on the row above. Consumers using that key will
                start getting 401 responses immediately. Mint a new key (label it differently
                so you can tell them apart in the table) and roll the consumer over to it.
                Keys cannot be undeleted &mdash; revocation is permanent.
            </p>

            <p style="font-size:.78rem;color:var(--fg-64748b, #64748b);margin:1.25rem 0 0">
                Full developer reference is in <a href="https://github.com/Isorgcom/GameNight/blob/main/DOCS.md#api-for-sister-sites" target="_blank" rel="noopener" style="color:var(--fg-2563eb, #2563eb)">DOCS.md</a>
                under "API for Sister Sites".
            </p>
        </div>

    <?php elseif ($tab === 'settings' && $isOwner): ?>
        <div class="lg-card" style="display:block">
            <h3 style="margin:0 0 .75rem">League settings</h3>
            <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin:0 0 .75rem">Edit your league details. <a href="/league_edit.php?id=<?= $league_id ?>">Full edit form &rarr;</a></p>
        </div>
        <div class="lg-card" style="display:block">
            <h3 style="margin:0 0 .5rem">Shareable invite link</h3>
            <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin:0 0 .75rem">
                Anyone with this link can
                <?= $league['approval_mode'] === 'auto' ? '<strong>join instantly</strong>' : '<strong>request to join</strong>' ?>.
                Share it in a chat, group email, or printed card, or let people scan its code. Regenerating the link stops the old one,
                every member's own invite link and any code printed from them.
            </p>
            <?php
                $inviteLinkFull = get_site_url() . '/join_league.php?code=' . urlencode($league['invite_code'] ?? '');
                require_once __DIR__ . '/sms.php';
                $inviteLink = shorten_url($inviteLinkFull);
            ?>
            <div style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center">
                <input type="text" id="inviteLinkField" readonly value="<?= htmlspecialchars($inviteLink) ?>"
                       data-select-all-on-focus="1"
                       style="flex:1;min-width:260px;padding:.5rem .6rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font-family:ui-monospace,monospace;font-size:.82rem;background:var(--bg-f8fafc, #f8fafc);color:var(--fg-334155, #334155)">
                <button class="lg-btn" type="button" data-act="copyInviteLink">Copy</button>
                <button class="lg-btn lg-btn-ghost" type="button" data-act="showLgQr" data-a1="league">Show QR</button>
                <button class="lg-btn lg-btn-ghost" type="button" data-act="openLgPrint" data-a1="league">Print</button>
                <button class="lg-btn lg-btn-ghost" type="button" data-act="regen">Regenerate</button>
            </div>
            <div id="inviteLinkFlash" style="display:none;margin-top:.4rem;font-size:.78rem;color:var(--fg-16a34a, #16a34a)">&#10003; Copied to clipboard.</div>
        </div>
        <div class="lg-card" style="display:block">
            <h3 style="margin:0 0 .5rem">Members can invite people</h3>
            <label class="lg-joins">
                <input type="checkbox" id="membersInvite" data-act-change="saveMembersInvite"<?= (int)($league['members_can_invite'] ?? 0) === 1 ? ' checked' : '' ?>>
                <span>Let every member share their own invite link and QR code
                    <span class="lg-joins-hint">It is on their Members tab. Whoever joins with it <?= $lgAuto ? 'joins straight away' : 'asks to join, and you or a manager say yes' ?>, as with your link, and you see who invited them. Managers can always invite. Turning this off stops members' links.</span></span>
            </label>
            <div id="membersInviteSaved" role="status" class="lg-joins-saved"></div>
        </div>
        <div class="lg-card" style="display:block">
            <h3 style="margin:0 0 .5rem">Members' names</h3>
            <p class="lg-joins-hint" style="margin:0 0 .5rem">How this league's pages and its games show a member who has a known-as name (set on the Members tab): the guest lists, Manage Game, the Table Manager, the timer, results and standings. Everyone who looks sees the same. Members without one always show by their name on the site.</p>
            <div role="radiogroup" aria-label="Members' names" class="lg-known-modes">
            <?php foreach ([0 => ['Their name on the site first', 'mike42 <span class="pk-known">(Big Mike)</span>'],
                            1 => ['The known-as name first', 'Big Mike <span class="pk-known">(mike42)</span>'],
                            2 => ['The known-as name only', 'Big Mike']] as $_km => [$_kl, $_kx]): ?>
                <label class="lg-joins">
                    <input type="radio" name="knownMode" value="<?= $_km ?>" data-act-change="saveKnownFirst"<?= $knownFirst === $_km ? ' checked' : '' ?>>
                    <span><?= $_kl ?> <span class="lg-joins-hint" style="display:inline">&middot; <?= $_kx ?></span></span>
                </label>
            <?php endforeach; ?>
            </div>
            <div id="knownFirstSaved" role="status" class="lg-joins-saved"></div>
        </div>
        <div class="lg-card" style="display:block">
            <h3 style="margin:0 0 .5rem">When someone joins</h3>
            <label class="lg-joins">
                <input type="checkbox" id="notifyJoins" data-act-change="saveNotifyJoins"<?= (int)($league['notify_joins'] ?? 1) === 1 ? ' checked' : '' ?>>
                <span>Tell me, and whoever added or invited them, when someone joins this league
                    <span class="lg-joins-hint">By the league's link or a member's own link, from the league's page, by joining one of its events, or when someone you added by email or phone signs up. A bell notice, plus email or text by each person's own preference.</span></span>
            </label>
            <div id="notifyJoinsSaved" role="status" class="lg-joins-saved"></div>
        </div>
        <div class="lg-card" style="display:block">
            <h3 style="margin:0 0 .5rem">Public page</h3>
            <?php if ((int)$league['is_hidden'] === 1): ?>
                <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin:0">
                    Hidden leagues can't have a public page. Unhide the league (in
                    <a href="/league_edit.php?id=<?= $league_id ?>">league settings</a>) to enable one.
                </p>
            <?php else: ?>
                <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin:0 0 .75rem">
                    Give your league a public landing page anyone can visit without logging in.
                    It shows your league name, description, banner, upcoming event dates/times/titles/locations,
                    posts you've shared with a public link, and a top-5 leaderboard with shortened names
                    &mdash; never member contact info, attendee lists, or the invite link.
                </p>
                <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin:0 0 .75rem">
                    Only games set to <strong>All League Members</strong> are listed there. A game set to
                    <strong>Invited Players Only</strong> stays private and is left off.
                </p>
                <label style="display:flex;align-items:center;gap:.5rem;font-size:.9rem;margin-bottom:.65rem">
                    <input type="checkbox" id="ppEnabled" data-act-change="ppToggleSeo" <?= (int)($league['public_page'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <span>Enable public page</span>
                </label>
                <label style="display:flex;align-items:flex-start;gap:.5rem;font-size:.9rem;margin-bottom:.65rem">
                    <input type="checkbox" id="ppSeoIndex" style="margin-top:.2rem" <?= (int)($league['seo_index'] ?? 0) === 1 ? 'checked' : '' ?> <?= (int)($league['public_page'] ?? 0) === 1 ? '' : 'disabled' ?>>
                    <span>Let search engines list this page
                        <span style="display:block;font-size:.78rem;color:var(--fg-64748b, #64748b)">Off, the page is reachable only by its link or QR code. On, Google and Bing may show it in results; remember the leaderboard shows first names and last initials.</span>
                    </span>
                </label>
                <div style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center;margin-bottom:.5rem">
                    <span style="font-family:ui-monospace,monospace;font-size:.82rem;color:var(--fg-64748b, #64748b)"><?= htmlspecialchars(preg_replace('#^https?://#', '', get_site_url())) ?>/league/</span>
                    <input type="text" id="ppSlug" value="<?= htmlspecialchars((string)($league['slug'] ?? '')) ?>"
                           maxlength="60" autocomplete="off" spellcheck="false"
                           style="flex:1;min-width:160px;padding:.5rem .6rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font-family:ui-monospace,monospace;font-size:.82rem">
                    <button class="lg-btn" type="button" data-act="savePublicPage">Save</button>
                </div>
                <div id="ppUrlRow" style="<?= (int)($league['public_page'] ?? 0) === 1 ? '' : 'display:none;' ?>margin-bottom:.75rem">
                    <div style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center">
                        <input type="text" id="ppUrlField" readonly
                               value="<?= htmlspecialchars(get_site_url() . '/league/' . (string)($league['slug'] ?? '')) ?>"
                               data-select-all-on-focus="1"
                               style="flex:1;min-width:260px;padding:.5rem .6rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font-family:ui-monospace,monospace;font-size:.82rem;background:var(--bg-f8fafc, #f8fafc);color:var(--fg-334155, #334155)">
                        <button class="lg-btn" type="button" data-act="copyPublicUrl">Copy</button>
                        <a class="lg-btn lg-btn-ghost" id="ppOpenLink" target="_blank"
                           href="/league/<?= htmlspecialchars((string)($league['slug'] ?? '')) ?>">Open</a>
                    </div>
                    <div id="ppUrlFlash" style="display:none;margin-top:.4rem;font-size:.78rem;color:var(--fg-16a34a, #16a34a)">&#10003; Copied to clipboard.</div>
                </div>
                <div id="ppStatus" style="display:none;font-size:.8rem;margin-bottom:.5rem"></div>
                <div style="border-top:1px solid var(--bd-e2e8f0, #e2e8f0);padding-top:.75rem;margin-top:.25rem">
                    <div style="font-size:.85rem;font-weight:600;color:var(--fg-475569, #475569);margin-bottom:.5rem">Banner image</div>
                    <?php $ppFit = ($league['banner_fit'] ?? 'cover') === 'contain' ? 'contain' : 'cover'; ?>
                    <?php if (!empty($league['banner_path'])): ?>
                        <div id="ppBannerBox" style="background:var(--bg-f1f5f9, #f1f5f9);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;overflow:hidden;margin-bottom:.5rem;max-width:420px">
                            <img id="ppBannerPreview" src="<?= htmlspecialchars($league['banner_path']) ?>" alt="League banner"
                                 style="display:block;width:100%;height:140px;object-fit:<?= $ppFit ?>">
                        </div>
                    <?php endif; ?>
                    <div style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center">
                        <input type="file" id="ppBannerFile" accept="image/jpeg,image/png,image/gif,image/webp" style="font-size:.82rem">
                        <button class="lg-btn" type="button" data-act="uploadLeagueBanner">Upload</button>
                        <?php if (!empty($league['banner_path'])): ?>
                            <button class="lg-btn lg-btn-ghost" type="button" data-act="removeLeagueBanner">Remove</button>
                        <?php endif; ?>
                    </div>
                    <div style="margin-top:.6rem;display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
                        <label for="ppBannerFit" style="font-size:.82rem;color:var(--fg-475569, #475569)">Image sizing</label>
                        <select id="ppBannerFit" data-act-change="saveBannerFit"
                                style="padding:.35rem .5rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font-size:.82rem;background:var(--bg-ffffff, #ffffff)">
                            <option value="cover"<?= $ppFit === 'cover'   ? ' selected' : '' ?>>Fill the space (crops edges)</option>
                            <option value="contain"<?= $ppFit === 'contain' ? ' selected' : '' ?>>Fit whole image (no cropping)</option>
                        </select>
                    </div>
                    <div style="font-size:.75rem;color:var(--fg-64748b, #64748b);margin-top:.35rem">
                        JPEG, PNG, GIF, or WebP up to 4 MB. Shown on the public page and in link previews.
                        Wide banner images look best on Fill; logos and tall images usually want Fit.
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <div class="lg-card" style="display:block;border-color:var(--bd-fecaca, #fecaca)">
            <h3 style="margin:0 0 .75rem;color:var(--fg-dc2626, #dc2626)">Danger zone</h3>
            <?php
                // Transfer ownership (v1.53.3, issue 165): here, not a button on every member row.
                $_xfer = array_values(array_filter($members, fn($_m) => !empty($_m['user_id']) && (int)$_m['user_id'] !== $uid));
            ?>
            <div class="lg-xfer">
                <h4>Transfer ownership</h4>
                <?php if ($_xfer): ?>
                <p>Make another member the owner. You become a member and cannot take it back unless they give it back.</p>
                <div class="lg-xfer-row">
                    <select id="xferPick" data-act-change="onXferPick" aria-label="New owner">
                        <option value="">Choose a member&hellip;</option>
                        <?php foreach ($_xfer as $_m):
                            $_n = (string)($_m['user_username'] ?? ''); $_k = (string)($_m['known_as'] ?? '');
                            $_label = $_n . ($_k !== '' && strcasecmp($_k, $_n) !== 0 ? ' (' . $_k . ')' : '') . ($_m['role'] === 'manager' ? ', manager' : '');
                        ?>
                        <option value="<?= (int)$_m['user_id'] ?>"><?= htmlspecialchars($_label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" id="xferOpen" class="lg-btn lg-btn-danger" data-act="openTransfer" disabled>Transfer ownership&hellip;</button>
                </div>
                <?php else: ?>
                <p>Only a member who has joined can become the owner, and nobody else has joined yet.</p>
                <?php endif; ?>
            </div>
            <h4 class="lg-xfer-h">Delete league</h4>
            <p style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin:0 0 .75rem">Deleting a league is <strong>permanent</strong> and will also delete every event attached to it (including poker sessions, buy-ins, and results). You'll be shown a full summary before you confirm.</p>
            <button class="lg-btn lg-btn-danger" data-act="openDeleteLeague">Delete league&hellip;</button>
        </div>
    <?php endif; ?>
</div>

<!-- Transfer-ownership confirmation (v1.53.3): type the league name, like delete. -->
<div id="xferModal" class="modal-overlay" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.65);z-index:200;align-items:center;justify-content:center;padding:1rem">
    <div class="modal" style="background:var(--bg-ffffff, #ffffff);border-radius:10px;padding:1.25rem;max-width:520px;width:100%;max-height:90vh;overflow:auto">
        <h3 style="margin:0 0 .5rem;color:var(--fg-dc2626, #dc2626)">Transfer <?= htmlspecialchars($league['name']) ?>?</h3>
        <p style="font-size:.88rem;color:var(--fg-334155, #334155);margin:0 0 .75rem"><strong id="xferWho"></strong> becomes the owner of <strong><?= htmlspecialchars($league['name']) ?></strong>, with its settings, members and money. You become a member, and you <strong>cannot undo this</strong>: only the new owner can give it back. Both of you are told.</p>
        <p style="font-size:.85rem;color:var(--fg-475569, #475569);margin:0 0 .4rem">
            To confirm, type the league name <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.1rem .3rem;border-radius:3px"><?= htmlspecialchars($league['name']) ?></code> below:
        </p>
        <input type="text" id="xferConfirmName" placeholder="Type the league name" autocomplete="off" aria-label="League name"
               data-act-input="onXferTyping"
               style="width:100%;padding:.55rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font:inherit;margin-bottom:.75rem;box-sizing:border-box">
        <div style="display:flex;gap:.5rem;justify-content:flex-end">
            <button class="lg-btn lg-btn-ghost" data-act="closeTransfer">Cancel</button>
            <button id="xferConfirmBtn" class="lg-btn lg-btn-danger" disabled data-act="confirmTransfer">Transfer ownership</button>
        </div>
    </div>
</div>

<!-- Delete-league confirmation modal -->
<div id="delModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.65);z-index:200;align-items:center;justify-content:center;padding:1rem">
    <div style="background:var(--bg-ffffff, #ffffff);border-radius:10px;padding:1.25rem;max-width:520px;width:100%;max-height:90vh;overflow:auto">
        <h3 style="margin:0 0 .5rem;color:var(--fg-dc2626, #dc2626)">Delete <?= htmlspecialchars($league['name']) ?>?</h3>
        <p style="font-size:.88rem;color:var(--fg-334155, #334155);margin:0 0 .75rem">This action is <strong>permanent</strong> and cannot be undone.</p>
        <div id="delSummary" style="background:var(--bg-fef2f2, #fef2f2);border:1px solid var(--bd-fecaca, #fecaca);border-radius:8px;padding:.75rem 1rem;font-size:.85rem;color:var(--fg-7f1d1d, #7f1d1d);margin:0 0 .75rem">Loading summary&hellip;</div>
        <div id="delEventList" style="max-height:200px;overflow:auto;border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:6px;padding:.5rem .75rem;font-size:.82rem;color:var(--fg-475569, #475569);background:var(--bg-f8fafc, #f8fafc);margin:0 0 .75rem;display:none"></div>
        <div id="delPokerWarn" style="display:none;background:var(--bg-fef3c7, #fef3c7);border:1px solid var(--bd-fcd34d, #fcd34d);border-radius:8px;padding:.65rem .85rem;font-size:.82rem;color:var(--fg-92400e, #92400e);margin:0 0 .75rem">
            <strong>Poker data will be lost.</strong> At least one event has recorded buy-ins or results. Deleting wipes the historical record.
        </div>
        <p style="font-size:.85rem;color:var(--fg-475569, #475569);margin:0 0 .4rem">
            To confirm, type the league name <code style="background:var(--bg-f1f5f9, #f1f5f9);padding:.1rem .3rem;border-radius:3px"><?= htmlspecialchars($league['name']) ?></code> below:
        </p>
        <input type="text" id="delConfirmName" placeholder="Type the league name" autocomplete="off"
               data-act-input="onDelTyping"
               style="width:100%;padding:.55rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;font:inherit;margin-bottom:.75rem">
        <div style="display:flex;gap:.5rem;justify-content:flex-end">
            <button class="lg-btn lg-btn-ghost" data-act="closeDeleteLeague">Cancel</button>
            <button id="delConfirmBtn" class="lg-btn lg-btn-danger" disabled
                    style="opacity:.5;pointer-events:none"
                    data-act="confirmDeleteLeague">Permanently delete</button>
        </div>
    </div>
</div>

<?php if ($lgMyInvite !== '' || ($tab === 'settings' && $isOwner)): ?>
<div class="pk-modal-overlay lg-qr" id="lgQr" role="dialog" aria-modal="true" aria-labelledby="lgQrTitle" data-act-self="closeLgQr">
    <span class="lg-qr-suit s1" aria-hidden="true">&spades;</span>
    <span class="lg-qr-suit s2" aria-hidden="true">&hearts;</span>
    <span class="lg-qr-suit s3" aria-hidden="true">&clubs;</span>
    <span class="lg-qr-suit s4" aria-hidden="true">&diams;</span>
    <div class="lg-qr-card">
        <div class="lg-qr-band">
            <div class="lg-qr-kicker"><?= $lgAuto ? 'Join the league' : 'Ask to join the league' ?></div>
            <div class="lg-qr-title" id="lgQrTitle"><?= htmlspecialchars($league['name']) ?></div>
        </div>
        <div class="lg-qr-body">
            <div class="lg-qr-frame"><div id="lgQrImg"></div></div>
            <div class="lg-qr-sub"><span aria-hidden="true">&#128247;</span> Point your phone's camera at the code to <?= $lgAuto ? 'join' : 'ask to join' ?></div>
            <div class="lg-qr-from" id="lgQrFrom">Invited by <?= htmlspecialchars((string)($knownById[$uid] ?? $current['username'])) ?></div>
            <button type="button" class="lg-btn lg-qr-done" data-act="closeLgQr">Done</button>
        </div>
    </div>
</div>
<script src="/vendor/qr-code-styling.min.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/qr-code-styling.min.js') ?: 0)) ?>" defer></script>
<script src="/vendor/qrcode.min.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/qrcode.min.js') ?: 0)) ?>" defer></script>
<script src="/pk-qr.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/pk-qr.js') ?: 0)) ?>" defer></script>
<?php endif; ?>
<script nonce="<?= csp_nonce() ?>">
var CSRF      = <?= js_json($csrf) ?>;
var LEAGUE_ID = <?= $league_id ?>;

function post(data) {
    var fd = new FormData();
    fd.append('csrf_token', CSRF);
    for (var k in data) fd.append(k, data[k]);
    return fetch('/leagues_dl.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); });
}
async function act(action, targetId, confirmMsg) {
    if (confirmMsg && !(await pkConfirm(confirmMsg))) return;
    post({ action: action, league_id: LEAGUE_ID, user_id: targetId }).then(function(j) {
        if (j.ok) location.reload(); else pkAlert(j.error || 'Failed');
    });
}
async function removeMember(memberId, confirmMsg, joined) {
    // A member who has joined is told unless the host unticks the box (v1.53.1).
    var msg = escH(confirmMsg || 'Remove?');
    if (joined) msg += '<label class="mg-tell"><input type="checkbox" id="mgTellBox" checked> Tell them they were removed</label>';
    if (!(await pkConfirm(msg, { title: 'Remove', okLabel: 'Remove', danger: true }))) return;
    var box = document.getElementById('mgTellBox');
    var notify = joined && box && !box.checked ? '0' : '1';
    post({ action: 'remove_member', league_id: LEAGUE_ID, member_id: memberId, notify: notify }).then(function(j) {
        if (j.ok) location.reload(); else pkAlert(escH(j.error || 'Failed'));
    });
}
async function mergeMember(pendingId, intoId, intoName, pendingName) {
    var ok = await pkConfirm('Merge <strong>' + escH(pendingName || 'this row') + '</strong> into <strong>' + escH(intoName) + '</strong>? '
        + 'The row you added is removed and its groups move to ' + escH(intoName) + '. Nobody is told.', { title: 'Same person', okLabel: 'Merge' });
    if (!ok) return;
    post({ action: 'merge_member', league_id: LEAGUE_ID, member_id: pendingId, into_id: intoId }).then(function(j) {
        if (j.ok) location.reload(); else pkAlert(escH(j.error || 'Failed'));
    });
}
async function resendInvite(memberId, ask) {
    if (ask && !(await pkConfirm(escH(ask), { okLabel: 'Send' }))) return;
    post({ action: 'resend_contact_invite', league_id: LEAGUE_ID, member_id: memberId }).then(function(j) {
        if (!j.ok) { pkAlert(escH(j.error || 'Failed')); return; }
        if (j.delivery_error) { mgMark(memberId, 'failed', '✗ Not sent · just now'); pkAlert('The reminder could not be sent: ' + escH(j.delivery_error)); return; }
        mgMark(memberId, 'sent', '✓ Sent' + (VIA_WORDS[j.channel] || '') + ' · just now');
        // The next press is a second reminder within the day: ask then.
        var b = document.querySelector('#membersGrid tr[data-member-id="' + memberId + '"] [data-act="resendInvite"]');
        if (b) b.setAttribute('data-a2', 'Sent a reminder just now. Send another reminder now?');
        pkAnnounce('Reminder sent to ' + (j.name || 'them') + '.');
    });
}

// ── Bulk resend (v1.52.0) ────────────────────────────────────────────────
// The page asks the server who would get it (resend_plan), asks the host,
// then sends one person at a time so a long list shows its progress and
// never runs into a time limit. Each step passes due_only, so anyone sent a
// reminder in the meantime (another screen) is skipped, not sent twice.
function escH(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
var VIA_WORDS = { email: ' by email', text: ' by text', both: ' by email and text', whatsapp: ' by WhatsApp' };
// The row's short reason; the summary carries the full one.
var SHORT_WHY = { recent: 'sent in last 24h', stopped: 'replied STOP', no_contact: 'no email or phone' };
// Set a pending row's reminder status (sent | failed | skipped | sending).
function mgMark(memberId, kind, text) {
    var el = document.getElementById('mgSent' + memberId);
    if (!el) return;
    el.className = 'mg-sent is-' + kind;
    el.textContent = text;
}
function mgPicked() { return Array.from(document.querySelectorAll('#membersGrid .mg-pick:checked')).map(function (c) { return c.value; }); }
function mgSyncPicked() {
    var n = mgPicked().length, b = document.getElementById('mgResendSel');
    if (!b) return;
    b.hidden = n === 0;
    document.getElementById('mgSelCount').textContent = n;
}
document.addEventListener('change', function (e) { if (e.target && e.target.classList && e.target.classList.contains('mg-pick')) mgSyncPicked(); });
function resendCountsText(c) {
    var parts = [];
    [['text', 'by text'], ['email', 'by email'], ['both', 'by email and text'], ['whatsapp', 'by WhatsApp']].forEach(function (p) { if (c[p[0]]) parts.push(c[p[0]] + ' ' + p[1]); });
    return parts.join(', ');
}
function resendSkippedHtml(list) {
    if (!list.length) return '';
    return '<p style="margin:.6rem 0 .2rem;font-weight:600">Left out (' + list.length + '):</p><ul style="margin:0;padding-left:1.1rem">'
         + list.map(function (k) { return '<li>' + escH(k.name || 'someone no longer pending') + ': ' + escH(k.why) + '</li>'; }).join('') + '</ul>';
}
async function bulkResend(which) {
    var ids = which === 'selected' ? mgPicked() : null;
    if (which === 'selected' && !ids.length) return;
    var fd = new FormData();
    fd.append('csrf_token', CSRF); fd.append('action', 'resend_plan'); fd.append('league_id', LEAGUE_ID);
    if (ids) ids.forEach(function (id) { fd.append('member_ids[]', id); });
    var plan;
    try { plan = await (await fetch('/leagues_dl.php', { method: 'POST', body: fd, credentials: 'same-origin' })).json(); }
    catch (e) { pkAlert('Could not reach the server. Nothing was sent.'); return; }
    if (!plan.ok) { pkAlert(escH(plan.error || 'Failed')); return; }
    if (!plan.send.length) { pkAlert('<p style="margin:0">Nobody to send to.</p>' + resendSkippedHtml(plan.skipped), { title: 'Resend invites' }); return; }
    var n = plan.send.length;
    var ok = await pkConfirm('<p style="margin:0">Send the invitation again to <strong>' + n + '</strong> ' + (n === 1 ? 'person' : 'people')
        + ' (' + escH(resendCountsText(plan.counts)) + '). Each gets a fresh link.</p>' + resendSkippedHtml(plan.skipped),
        { title: 'Resend invites', okLabel: 'Send ' + n });
    if (!ok) return;
    var status = document.getElementById('mgResendStatus');
    var btns = [document.getElementById('mgResendAll'), document.getElementById('mgResendSel')];
    btns.forEach(function (b) { if (b) b.disabled = true; });
    var sent = 0, skipped = plan.skipped.slice(), failed = [];
    for (var i = 0; i < plan.send.length; i++) {
        var p = plan.send[i];
        status.textContent = 'Sending ' + (i + 1) + ' of ' + n + ': ' + p.name;
        mgMark(p.member_id, 'sending', 'Sending…');
        var j = null;
        try {
            j = await post({ action: 'resend_contact_invite', league_id: LEAGUE_ID, member_id: p.member_id, due_only: 1 });
            if (j.ok && j.skipped) { skipped.push({ name: j.name, why: j.why }); mgMark(p.member_id, 'skipped', 'Left out: ' + (SHORT_WHY[j.reason] || j.why)); }
            else if (j.ok && j.delivery_error) { failed.push({ name: p.name, why: j.delivery_error }); mgMark(p.member_id, 'failed', '✗ Not sent · just now'); }
            else if (j.ok) { sent++; mgMark(p.member_id, 'sent', '✓ Sent' + (VIA_WORDS[j.channel] || '') + ' · just now'); }
            else { failed.push({ name: p.name, why: j.error || 'failed' }); mgMark(p.member_id, 'failed', '✗ Not sent: ' + (j.error || 'failed')); }
        } catch (e) { failed.push({ name: p.name, why: 'no answer from the server' }); mgMark(p.member_id, 'failed', '✗ Not sent: no answer from the server'); }
        var picked = document.querySelector('#membersGrid .mg-pick[value="' + p.member_id + '"]');
        if (picked) picked.checked = false;
        var b1 = document.querySelector('#membersGrid tr[data-member-id="' + p.member_id + '"] [data-act="resendInvite"]');
        if (b1 && j && j.ok && !j.skipped) b1.setAttribute('data-a2', 'Sent a reminder just now. Send another reminder now?');
    }
    // Rows left out before the run started say so too.
    // A row that already shows its last reminder keeps it (that is the reason it was left out).
    plan.skipped.forEach(function (k) {
        if (!k.member_id || k.reason === 'not_pending') return;
        var el = document.getElementById('mgSent' + k.member_id);
        if (k.reason === 'recent' && el && el.textContent.trim() !== '') return;
        mgMark(k.member_id, 'skipped', 'Left out: ' + (SHORT_WHY[k.reason] || k.why));
    });
    mgSyncPicked();
    btns.forEach(function (b) { if (b) b.disabled = false; });
    var summary = 'Sent ' + sent + (sent === 1 ? ' reminder.' : ' reminders.')
                + (skipped.length ? ' Left out ' + skipped.length + '.' : '') + (failed.length ? ' Could not send ' + failed.length + '.' : '');
    status.textContent = summary;
    pkAnnounce(summary);
    var html = '<p style="margin:0">' + escH(summary) + '</p>' + resendSkippedHtml(skipped)
             + (failed.length ? '<p style="margin:.6rem 0 .2rem;font-weight:600">Not sent (' + failed.length + '):</p><ul style="margin:0;padding-left:1.1rem">'
                + failed.map(function (k) { return '<li>' + escH(k.name) + ': ' + escH(k.why) + '</li>'; }).join('') + '</ul>' : '');
    await pkAlert(html, { title: 'Resend invites' });
}
function addContact() {
    var name  = document.getElementById('acName').value.trim();
    var email = document.getElementById('acEmail').value.trim();
    var phone = document.getElementById('acPhone').value.trim();
    if (!name) { pkAlert('Please enter a name.'); return; }
    if (!email && !phone) { pkAlert('Please enter an email or a phone number.'); return; }
    post({
        action: 'add_contact',
        league_id: LEAGUE_ID,
        contact_name: name,
        contact_email: email,
        contact_phone: phone
    }).then(function(j) {
        if (j.ok) location.reload(); else pkAlert(j.error || 'Failed');
    });
}

// ── Import from Contacts panel ───────────────────────────────────────────
function lgcFilter(q) {
    q = (q || '').toLowerCase();
    document.querySelectorAll('#lgcList .lgc-row').forEach(function(row) {
        row.style.display = (!q || (row.dataset.search || '').indexOf(q) !== -1) ? '' : 'none';
    });
}
function lgcSelectAll() {
    // Toggle: if every visible+enabled box is already checked, clear them; else check them.
    var boxes = Array.prototype.filter.call(
        document.querySelectorAll('#lgcList .lgc-cb:not([disabled])'),
        function(cb) { return cb.closest('.lgc-row').style.display !== 'none'; }
    );
    var allOn = boxes.length > 0 && boxes.every(function(cb) { return cb.checked; });
    boxes.forEach(function(cb) { cb.checked = !allOn; });
}
function importContacts() {
    var ids = Array.prototype.map.call(
        document.querySelectorAll('#lgcList .lgc-cb:checked'),
        function(cb) { return cb.value; }
    );
    if (!ids.length) { pkAlert('Select at least one contact.'); return; }
    var status = document.getElementById('lgcStatus');
    var btn = document.getElementById('lgcImportBtn');
    if (btn) { btn.disabled = true; }
    if (status) { status.textContent = 'Importing ' + ids.length + '…'; }
    var fd = new FormData();
    fd.append('csrf_token', CSRF);
    fd.append('action', 'import_contacts');
    fd.append('league_id', LEAGUE_ID);
    ids.forEach(function(id) { fd.append('contact_ids[]', id); });
    fetch('/leagues_dl.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(j) {
            if (!j.ok) { if (btn) btn.disabled = false; if (status) status.textContent = j.error || 'Failed'; return; }
            var parts = [];
            if (j.added)   parts.push(j.added + ' added');
            if (j.invited) parts.push(j.invited + ' invited');
            if (j.skipped) parts.push(j.skipped + ' skipped');
            if (status) status.textContent = parts.length ? parts.join(', ') + '. Reloading…' : 'Done. Reloading…';
            location.reload();
        })
        .catch(function() { if (btn) btn.disabled = false; if (status) status.textContent = 'Network error.'; });
}

// ── Inline cell edits on the members grid ────────────────────────────────
(function() {
    var grid = document.getElementById('membersGrid');
    if (!grid) return;
    var savedInd = document.getElementById('mgSaved');
    var savedTimer = null;
    function flashSaved() {
        if (!savedInd) return;
        savedInd.style.display = 'block';
        if (typeof pkAnnounce === 'function') pkAnnounce(savedInd.textContent || 'Saved');
        clearTimeout(savedTimer);
        savedTimer = setTimeout(function() { savedInd.style.display = 'none'; }, 1500);
    }
    function updateCell(el) {
        var row = el.closest('tr');
        var memberId = row && row.dataset.memberId;
        if (!memberId) return;
        var orig = el.dataset.orig != null ? el.dataset.orig : '';
        if (orig === el.value) return;
        post({
            action: 'update_member',
            league_id: LEAGUE_ID,
            member_id: memberId,
            field: el.dataset.field,
            value: el.value
        }).then(function(j) {
            if (j.ok) {
                el.dataset.orig = el.value;
                flashSaved();
            } else {
                pkAlert(j.error || 'Save failed');
                el.value = orig;
            }
        });
    }
    grid.querySelectorAll('.mg-cell-input').forEach(function(inp) {
        inp.dataset.orig = inp.value;
        inp.addEventListener('change', function() { updateCell(this); });
    });
    grid.querySelectorAll('.mg-cell-select').forEach(function(sel) {
        sel.dataset.orig = sel.value;
        sel.addEventListener('change', function() { updateCell(this); });
    });
})();
function decide(reqId, action) {
    post({ action: action, request_id: reqId }).then(function(j) {
        if (j.ok) location.reload(); else pkAlert(j.error || 'Failed');
    });
}
// Phone tab grid: Manage opens the owner and manager tabs below it.
function toggleLgManage(btn) {
    var p = document.getElementById('lgMngPanel');
    if (!p) return;
    p.hidden = !p.hidden;
    btn.setAttribute('aria-expanded', p.hidden ? 'false' : 'true');
}
async function leaveLeague() {
    if (!(await pkConfirm('Leave this league? You can request to rejoin later.'))) return;
    post({ action: 'leave_league', league_id: LEAGUE_ID }).then(function(j) {
        if (j.ok) location.href = '/leagues.php'; else pkAlert(j.error || 'Failed');
    });
}
async function regen() {
    if (!(await pkConfirm('Regenerate the invite link? The old link will stop working immediately.'))) return;
    post({ action: 'regenerate_invite_code', league_id: LEAGUE_ID }).then(function(j) {
        if (j.ok) {
            var f = document.getElementById('inviteLinkField');
            if (f && j.invite_url) {
                f.value = j.invite_url;
            } else {
                location.reload();
            }
        } else {
            pkAlert(j.error || 'Failed');
        }
    });
}
function copyInviteLink() {
    var f = document.getElementById('inviteLinkField');
    if (!f) return;
    f.select();
    // Was reporting success the moment writeText() was CALLED, so a denied
    // clipboard still flashed "Copied!". pkCopy resolves with what happened.
    pkCopy(f.value).then(function(ok) {
        if (!ok) return;
        var flash = document.getElementById('inviteLinkFlash');
        flash.style.display = 'block';
        setTimeout(function() { flash.style.display = 'none'; }, 1800);
    });
}
// ── Public page (settings tab) ───────────────────────────────────────────
function ppFlash(msg, isError) {
    var s = document.getElementById('ppStatus');
    if (!s) return;
    s.textContent = msg;
    s.style.color = isError ? 'var(--fg-dc2626, #dc2626)' : 'var(--fg-16a34a, #16a34a)';
    s.style.display = 'block';
    setTimeout(function() { s.style.display = 'none'; }, 4000);
}
// The search-listing box only means something with a public page: it follows
// the public toggle, and clears when the page goes off so a stale tick cannot
// survive a later re-enable.
function ppToggleSeo() {
    var on  = document.getElementById('ppEnabled').checked;
    var seo = document.getElementById('ppSeoIndex');
    if (!seo) return;
    seo.disabled = !on;
    if (!on) seo.checked = false;
}
function savePublicPage() {
    var enabled = document.getElementById('ppEnabled').checked ? 1 : 0;
    var slug    = document.getElementById('ppSlug').value.trim();
    var seoEl   = document.getElementById('ppSeoIndex');
    var seo     = (enabled && seoEl && seoEl.checked) ? 1 : 0;
    post({ action: 'update_league_public', league_id: LEAGUE_ID, public_page: enabled, slug: slug, seo_index: seo }).then(function(j) {
        if (!j.ok) { ppFlash(j.error || 'Failed', true); return; }
        document.getElementById('ppSlug').value = j.slug;
        if (seoEl) { seoEl.checked = !!j.seo_index; seoEl.disabled = !j.public_page; }
        var row = document.getElementById('ppUrlRow');
        if (j.public_page) {
            document.getElementById('ppUrlField').value = j.url;
            document.getElementById('ppOpenLink').href = '/league/' + j.slug;
            row.style.display = '';
            ppFlash('Saved. Your public page is live.');
        } else {
            row.style.display = 'none';
            ppFlash('Saved. Public page is off.');
        }
    });
}
function copyPublicUrl() {
    var f = document.getElementById('ppUrlField');
    if (!f) return;
    f.select();
    // Was reporting success the moment writeText() was CALLED, so a denied
    // clipboard still flashed "Copied!". pkCopy resolves with what happened.
    pkCopy(f.value).then(function(ok) {
        if (!ok) return;
        var flash = document.getElementById('ppUrlFlash');
        flash.style.display = 'block';
        setTimeout(function() { flash.style.display = 'none'; }, 1800);
    });
}
function uploadLeagueBanner() {
    var inp = document.getElementById('ppBannerFile');
    if (!inp || !inp.files.length) { pkAlert('Choose an image file first.'); return; }
    var fd = new FormData();
    fd.append('csrf_token', CSRF);
    fd.append('action', 'league_banner_upload');
    fd.append('league_id', LEAGUE_ID);
    fd.append('banner', inp.files[0]);
    fetch('/leagues_dl.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(j) {
            if (j.ok) location.reload(); else pkAlert(j.error || 'Upload failed');
        });
}
function saveBannerFit() {
    var sel = document.getElementById('ppBannerFit');
    var fit = sel.value;
    var img = document.getElementById('ppBannerPreview');
    if (img) img.style.objectFit = fit;   // preview matches the public page immediately
    post({ action: 'league_banner_fit', league_id: LEAGUE_ID, banner_fit: fit }).then(function(j) {
        ppFlash(j.ok ? 'Image sizing saved.' : (j.error || 'Failed'), !j.ok);
    });
}
async function removeLeagueBanner() {
    if (!(await pkConfirm('Remove the league banner?'))) return;
    post({ action: 'league_banner_remove', league_id: LEAGUE_ID }).then(function(j) {
        if (j.ok) location.reload(); else pkAlert(j.error || 'Failed');
    });
}

var LEAGUE_NAME = <?= js_json($league['name']) ?>;

function openDeleteLeague() {
    document.getElementById('delModal').style.display = 'flex';
    document.getElementById('delConfirmName').value = '';
    document.getElementById('delSummary').textContent = 'Loading summary\u2026';
    document.getElementById('delEventList').style.display = 'none';
    document.getElementById('delPokerWarn').style.display = 'none';
    onDelTyping();
    // Fetch the preview
    post({ action: 'delete_league_preview', league_id: LEAGUE_ID }).then(function(j) {
        if (!j.ok) { document.getElementById('delSummary').textContent = j.error || 'Failed to load preview'; return; }
        var parts = [];
        parts.push(j.event_count + ' event' + (j.event_count === 1 ? '' : 's'));
        parts.push(j.member_count + ' member' + (j.member_count === 1 ? '' : 's'));
        if (j.request_count > 0) parts.push(j.request_count + ' pending request' + (j.request_count === 1 ? '' : 's'));
        document.getElementById('delSummary').innerHTML = 'This will permanently delete: <strong>' + parts.join(', ') + '</strong>.';
        if (j.events && j.events.length) {
            var list = document.getElementById('delEventList');
            list.innerHTML = j.events.map(function(e) {
                var label = '<div style="padding:.15rem 0">'
                          + '<span style="font-weight:600">' + escapeHtml(e.title) + '</span>'
                          + ' <span style="color:var(--fg-64748b, #64748b)">&middot; ' + escapeHtml(e.start_date) + '</span>';
                if (e.is_poker) label += ' <span style="color:var(--fg-b45309, #b45309)">(poker)</span>';
                if (e.paid_players > 0) label += ' <span style="color:var(--fg-dc2626, #dc2626)">&middot; ' + e.paid_players + ' paid player' + (e.paid_players === 1 ? '' : 's') + '</span>';
                return label + '</div>';
            }).join('');
            list.style.display = '';
        }
        if (j.poker_with_data > 0) document.getElementById('delPokerWarn').style.display = '';
    });
}
function saveMembersInvite() {
    var box = document.getElementById('membersInvite'), out = document.getElementById('membersInviteSaved');
    post({ action: 'set_members_can_invite', league_id: LEAGUE_ID, on: box.checked ? '1' : '0' }).then(function(j) {
        if (!j.ok) { box.checked = !box.checked; pkAlert(escapeHtml(j.error || 'Failed')); return; }
        out.textContent = j.on ? '\u2713 Saved: members can invite people.' : '\u2713 Saved: only you and managers can invite.';
        if (typeof pkAnnounce === 'function') pkAnnounce(out.textContent);
    }).catch(function() { box.checked = !box.checked; pkAlert('Network error.'); });
}
// ── Invite link as a QR code (issues 150 and 181) ────────────────────────
var LG_QR_MINE = <?= js_json($lgMyInvite) ?>;
var LG_SITE_ICON = <?= js_json(get_setting('banner_path', '')) ?>;
var lgQrWake = null, lgQrFrom = null;
function copyLgLink(fieldId) {
    var f = document.getElementById(fieldId);
    if (!f) return;
    f.select();
    pkCopy(f.value).then(function(ok) {
        var flash = document.getElementById(fieldId + 'Flash');
        if (!ok || !flash) return;
        flash.textContent = '\u2713 Copied to clipboard.';
        if (typeof pkAnnounce === 'function') pkAnnounce(flash.textContent);
        setTimeout(function() { flash.textContent = ''; }, 1800);
    });
}
function showLgQr(which) {
    var url = which === 'league' ? ((document.getElementById('inviteLinkField') || {}).value || '') : LG_QR_MINE;
    var ov = document.getElementById('lgQr');
    if (!url || !ov || !window.pkQr) return;
    var img = pkQr.image(url, { logo: LG_SITE_ICON, alt: 'QR code to join the league' });
    if (!img) return;
    document.getElementById('lgQrImg').replaceChildren(img);
    var from = document.getElementById('lgQrFrom');
    if (from) from.hidden = which === 'league';
    lgQrFrom = document.activeElement;
    ov.classList.add('open');
    var done = ov.querySelector('.lg-qr-done'); if (done) done.focus();
    if (navigator.wakeLock && navigator.wakeLock.request) {
        navigator.wakeLock.request('screen').then(function (l) { lgQrWake = l; }).catch(function () {});
    }
}
// The print page opens in a new tab, so the league page stays where it was.
function openLgPrint(which) {
    window.open('/league_qr.php?id=' + LEAGUE_ID + (which === 'league' ? '&link=league' : ''), '_blank', 'noopener');
}
function closeLgQr() {
    var ov = document.getElementById('lgQr');
    if (!ov || !ov.classList.contains('open')) return;
    ov.classList.remove('open');
    if (lgQrWake) { lgQrWake.release().catch(function () {}); lgQrWake = null; }
    if (lgQrFrom && lgQrFrom.focus) lgQrFrom.focus();
}
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeLgQr(); });
function setGameNotices(memberId, box) {
    post({ action: 'set_game_notices', league_id: LEAGUE_ID, member_id: memberId, on: box.checked ? '1' : '0' }).then(function(j) {
        if (!j.ok) { box.checked = !box.checked; pkAlert(escapeHtml(j.error || 'Failed')); return; }
        var el = document.getElementById('mgSaved');
        if (el) { el.style.display = 'block'; setTimeout(function () { el.style.display = 'none'; }, 1500); }
        if (typeof pkAnnounce === 'function') pkAnnounce(j.on ? 'Game notices on' : 'Game notices off');
    }).catch(function() { box.checked = !box.checked; pkAlert('Network error.'); });
}
var _knownModeSaved = <?= $knownFirst ?>;
function saveKnownFirst() {
    var pick = document.querySelector('input[name="knownMode"]:checked'), out = document.getElementById('knownFirstSaved');
    if (!pick) return;
    var back = function () { var r = document.querySelector('input[name="knownMode"][value="' + _knownModeSaved + '"]'); if (r) r.checked = true; };
    post({ action: 'set_known_as_first', league_id: LEAGUE_ID, mode: pick.value }).then(function(j) {
        if (!j.ok) { back(); pkAlert(escapeHtml(j.error || 'Failed')); return; }
        _knownModeSaved = j.mode;
        out.textContent = ['\u2713 Saved: names on the site come first.', '\u2713 Saved: known-as names come first.', '\u2713 Saved: known-as names only.'][j.mode] || '\u2713 Saved';
        if (typeof pkAnnounce === 'function') pkAnnounce(out.textContent);
    }).catch(function() { back(); pkAlert('Network error.'); });
}
function saveNotifyJoins() {
    var box = document.getElementById('notifyJoins'), out = document.getElementById('notifyJoinsSaved');
    post({ action: 'set_notify_joins', league_id: LEAGUE_ID, on: box.checked ? '1' : '0' }).then(function(j) {
        if (!j.ok) { box.checked = !box.checked; pkAlert(escapeHtml(j.error || 'Failed')); return; }
        out.textContent = j.on ? '\u2713 Saved: you will be told.' : '\u2713 Saved: no notices when someone joins.';
        if (typeof pkAnnounce === 'function') pkAnnounce(out.textContent);
    }).catch(function() { box.checked = !box.checked; pkAlert('Network error.'); });
}
function onXferPick() {
    document.getElementById('xferOpen').disabled = !document.getElementById('xferPick').value;
}
function openTransfer() {
    var pick = document.getElementById('xferPick');
    if (!pick || !pick.value) return;
    document.getElementById('xferWho').textContent = pick.options[pick.selectedIndex].text.replace(/, manager$/, '');
    document.getElementById('xferConfirmName').value = '';
    onXferTyping();
    document.getElementById('xferModal').style.display = 'flex';
}
function closeTransfer() {
    document.getElementById('xferModal').style.display = 'none';
}
function onXferTyping() {
    var match = document.getElementById('xferConfirmName').value.trim().toLowerCase() === LEAGUE_NAME.toLowerCase();
    document.getElementById('xferConfirmBtn').disabled = !match;
}
function confirmTransfer() {
    var btn = document.getElementById('xferConfirmBtn');
    btn.disabled = true;
    post({ action: 'transfer_ownership', league_id: LEAGUE_ID, user_id: document.getElementById('xferPick').value,
           confirm_name: document.getElementById('xferConfirmName').value.trim() }).then(function(j) {
        if (j.ok) { location.href = '/league.php?id=' + LEAGUE_ID + '&tab=members'; return; }
        btn.disabled = false;
        pkAlert(escapeHtml(j.error || 'Failed'));
    }).catch(function() { btn.disabled = false; pkAlert('Network error.'); });
}
function closeDeleteLeague() {
    document.getElementById('delModal').style.display = 'none';
}
function onDelTyping() {
    var match = document.getElementById('delConfirmName').value.trim().toLowerCase() === LEAGUE_NAME.toLowerCase();
    var btn = document.getElementById('delConfirmBtn');
    btn.disabled = !match;
    btn.style.opacity = match ? '1' : '.5';
    btn.style.pointerEvents = match ? '' : 'none';
}
function confirmDeleteLeague() {
    var name = document.getElementById('delConfirmName').value.trim();
    post({ action: 'delete_league', league_id: LEAGUE_ID, confirm_name: name }).then(function(j) {
        if (j.ok) {
            pkAlert('League deleted. ' + (j.deleted_events || 0) + ' event(s) removed.');
            location.href = '/leagues.php';
        } else {
            pkAlert(j.error || 'Failed');
        }
    });
}
function escapeHtml(s) {
    var d = document.createElement('div');
    d.appendChild(document.createTextNode(String(s == null ? '' : s)));
    return d.innerHTML;
}
</script>

<?php require __DIR__ . '/_footer.php'; ?>
<script src="/_phone_input.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/_phone_input.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>">initPhoneAutoFormat();</script>
<script nonce="<?= csp_nonce() ?>">
// Named replacements for former inline expressions (CSP step 2, SECURITY.md).
function copyApiKeyBox(btn) {
    pkCopy(document.getElementById('newApiKeyBox').textContent).then(function (ok) {
        btn.textContent = ok ? 'Copied!' : 'Copy failed';
        setTimeout(function () { btn.textContent = 'Copy'; }, 1500);
    });
}
function copySharePanelUrl(btn, id) {
    pkCopy(document.getElementById('share-url-' + id).value).then(function (ok) {
        btn.textContent = ok ? 'Copied!' : 'Copy failed';
        setTimeout(function () { btn.textContent = 'Copy'; }, 1500);
    });
}
function toggleSharePanel(id) {
    var el = document.getElementById('share-panel-' + id);
    if (el) el.style.display = (el.style.display === 'none' || !el.style.display) ? '' : 'none';
}
function toggleLgWrap(id, shown) {
    var w = document.getElementById(id);
    if (w) w.style.display = (w.style.display === 'none' || !w.style.display) ? shown : 'none';
}
function goEventsPastDays(leagueId, days) {
    window.location = '?id=' + leagueId + '&tab=events&past_days=' + days;
}
</script>
</body>
</html>
