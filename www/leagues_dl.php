<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/svc/leagues.php';
require_once __DIR__ . '/sms.php'; // for shorten_url() used throughout notification bodies
header('Content-Type: application/json');

$current = require_login();
$db      = get_db();
$uid     = (int)$current['id'];
$isAdmin = ($current['role'] ?? '') === 'admin';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required']);
    exit;
}
if (!csrf_verify()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

$action = $_POST['action'] ?? '';

function fail(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

function ok(array $extra = []): void {
    echo json_encode(array_merge(['ok' => true], $extra));
    exit;
}

function league_role_or_fail(PDO $db, int $league_id, int $user_id, array $allowed, bool $isAdmin): string {
    if ($isAdmin) return 'admin';
    $role = league_role($league_id, $user_id);
    if ($role === null || !in_array($role, $allowed, true)) {
        fail('Not allowed', 403);
    }
    return $role;
}

function notify_user(PDO $db, int $user_id, string $subject, string $smsBody, string $htmlBody): void {
    $stmt = $db->prepare('SELECT username, email, phone, preferred_contact FROM users WHERE id = ?');
    $stmt->execute([$user_id]);
    $u = $stmt->fetch();
    $stmt->closeCursor();
    if (!$u) return;
    send_notification(
        $u['username'] ?? '',
        $u['email'] ?? '',
        $u['phone'] ?? '',
        $u['preferred_contact'] ?? 'email',
        $subject, $smsBody, $htmlBody
    );
}

function generate_invite_code(): string {
    return substr(bin2hex(random_bytes(6)), 0, 10);
}

/**
 * Dedupe a base slug against the leagues table by appending -2, -3, ...
 * Returns the first free variant (excluding $excludeId's own row).
 */
function league_unique_slug(PDO $db, string $base, int $excludeId = 0): string {
    if ($base === '') $base = 'league';
    $chk  = $db->prepare('SELECT 1 FROM leagues WHERE slug = ? AND id <> ?');
    $slug = $base;
    $n    = 2;
    while (true) {
        $chk->execute([$slug, $excludeId]);
        if (!db_val($chk)) return $slug;
        $slug = $base . '-' . $n++;
    }
}

// league_add_one_contact() lives in svc/leagues.php, shared with the API.

switch ($action) {

case 'create_league': {
    $name  = trim($_POST['name']  ?? '');
    $desc  = trim($_POST['description'] ?? '');
    // League events are always league-scoped; public events are not allowed via leagues.
    $dv    = 'league';
    $mode  = in_array($_POST['approval_mode']      ?? '', ['manual', 'auto'],    true) ? $_POST['approval_mode']      : 'manual';
    $hidden = !empty($_POST['is_hidden']) ? 1 : 0;
    if ($name === '') fail('Name required');
    if (strlen($name) > 120) fail('Name too long');

    $db->exec('BEGIN IMMEDIATE');
    try {
        $ins = $db->prepare(
            'INSERT INTO leagues (name, description, owner_id, default_visibility, approval_mode, is_hidden, invite_code, slug)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $slug = league_unique_slug($db, league_slugify($name) ?: 'league');
        $ins->execute([$name, $desc, $uid, $dv, $mode, $hidden, generate_invite_code(), $slug]);
        $league_id = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO league_members (league_id, user_id, role) VALUES (?, ?, ?)')
            ->execute([$league_id, $uid, 'owner']);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        fail('Failed to create league', 500);
    }
    db_log_activity($uid, "created league: $name (id=$league_id)");
    ok(['league_id' => $league_id]);
}

case 'update_league': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);
    $name = trim($_POST['name'] ?? '');
    $desc = trim($_POST['description'] ?? '');
    $dv   = 'league';
    $mode = in_array($_POST['approval_mode']      ?? '', ['manual', 'auto'],    true) ? $_POST['approval_mode']      : 'manual';
    $hidden = !empty($_POST['is_hidden']) ? 1 : 0;
    if ($name === '') fail('Name required');

    $db->prepare(
        'UPDATE leagues SET name = ?, description = ?, default_visibility = ?, approval_mode = ?, is_hidden = ? WHERE id = ?'
    )->execute([$name, $desc, $dv, $mode, $hidden, $league_id]);
    // Hiding a league kills its public landing page. (Kept as a separate statement:
    // a CASE WHEN ? = 1 comparison fails in SQLite because PDO binds params as text.)
    if ($hidden === 1) {
        $db->prepare('UPDATE leagues SET public_page = 0 WHERE id = ?')->execute([$league_id]);
    }
    db_log_activity($uid, "updated league id=$league_id");
    ok();
}

case 'set_notify_joins': {
    // Tell the owner (and whoever added them) when someone joins (v1.53.4).
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);
    $on = ($_POST['on'] ?? '1') === '1' ? 1 : 0;
    $db->prepare('UPDATE leagues SET notify_joins = ? WHERE id = ?')->execute([$on, $league_id]);
    db_log_activity($uid, 'turned ' . ($on ? 'on' : 'off') . " join notices for league id=$league_id");
    ok(['on' => $on]);
}

case 'set_known_as_first': {
    // How the league shows its members (v1.58.0): 0 screen name first,
    // 1 known-as name first, 2 known-as name only.
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);
    $mode = isset($_POST['mode']) ? (int)$_POST['mode'] : (($_POST['on'] ?? '0') === '1' ? 1 : 0);
    if ($mode < 0 || $mode > 2) fail('Invalid choice.');
    $db->prepare('UPDATE leagues SET known_as_first = ? WHERE id = ?')->execute([$mode, $league_id]);
    db_log_activity($uid, 'set members\' names to ' . ['screen name first', 'known-as first', 'known-as only'][$mode] . " for league id=$league_id");
    ok(['mode' => $mode, 'on' => $mode > 0 ? 1 : 0]);
}

case 'set_game_notices': {
    // A manager (or the owner) gets every league game's host notices and
    // chat without a seat (issue 190). Owner only, per person.
    $league_id = (int)($_POST['league_id'] ?? 0);
    $r = gn_league_game_notices_set($db, gn_web_actor($current), $league_id, (int)($_POST['member_id'] ?? 0), ($_POST['on'] ?? '0') === '1');
    if (empty($r['ok'])) fail((string)($r['message'] ?? 'Failed'), (int)($r['http'] ?? 400));
    ok(['on' => (bool)$r['game_notices']]);
}

case 'set_members_can_invite': {
    // Members can share their own invite link and QR (issues 150 and 181).
    // Owners and managers always can; turning it off stops members' links.
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);
    $on = ($_POST['on'] ?? '0') === '1' ? 1 : 0;
    $db->prepare('UPDATE leagues SET members_can_invite = ? WHERE id = ?')->execute([$on, $league_id]);
    db_log_activity($uid, 'turned ' . ($on ? 'on' : 'off') . " member invites for league id=$league_id");
    ok(['on' => $on]);
}

case 'update_league_public': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);

    $L = $db->prepare('SELECT name, is_hidden FROM leagues WHERE id = ?');
    $L->execute([$league_id]);
    $league = $L->fetch();
    $L->closeCursor();
    if (!$league) fail('League not found', 404);

    $enable = !empty($_POST['public_page']) ? 1 : 0;
    if ($enable && (int)$league['is_hidden'] === 1) {
        fail('Hidden leagues cannot have a public page. Unhide the league first.');
    }

    $slug = strtolower(trim($_POST['slug'] ?? ''));
    if ($slug === '') $slug = league_unique_slug($db, league_slugify((string)$league['name']) ?: 'league-' . $league_id, $league_id);
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,58}[a-z0-9])?$/', $slug)) {
        fail('URL name can only use lowercase letters, numbers, and hyphens (no leading/trailing hyphen).');
    }
    if (in_array($slug, LEAGUE_RESERVED_SLUGS, true)) fail('That URL name is reserved. Pick another.');

    $chk = $db->prepare('SELECT 1 FROM leagues WHERE slug = ? AND id <> ?');
    $chk->execute([$slug, $league_id]);
    if (db_val($chk)) fail('That URL name is already taken by another league.');

    // Search-engine listing is opt-in and only meaningful with a public page;
    // turning the page off clears it so it cannot silently survive a re-enable.
    $seoIndex = ($enable && !empty($_POST['seo_index'])) ? 1 : 0;
    try {
        $db->prepare('UPDATE leagues SET slug = ?, public_page = ?, seo_index = ? WHERE id = ?')
            ->execute([$slug, $enable, $seoIndex, $league_id]);
    } catch (Throwable $e) {
        // Unique-index backstop for a save race on the same slug.
        fail('That URL name is already taken by another league.');
    }
    db_log_activity($uid, "updated public page for league id=$league_id (public_page=$enable, seo_index=$seoIndex, slug=$slug)");
    ok(['slug' => $slug, 'public_page' => $enable, 'seo_index' => $seoIndex, 'url' => get_site_url() . '/league/' . $slug]);
}

case 'league_banner_upload': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);

    if (!isset($_FILES['banner']) || $_FILES['banner']['error'] !== UPLOAD_ERR_OK) fail('No file received.');
    $tmp  = $_FILES['banner']['tmp_name'];
    $mime = mime_content_type($tmp);
    $allowed_mime = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    if (!isset($allowed_mime[$mime]) || $_FILES['banner']['size'] > 4 * 1024 * 1024) {
        fail('Invalid file. Use JPEG, PNG, GIF, or WebP under 4 MB.');
    }
    // Destination filename is fully server-controlled (league id + sniffed extension).
    $ext  = $allowed_mime[$mime];
    $dest = __DIR__ . '/uploads/league_banner_' . $league_id . '.' . $ext;
    foreach (glob(__DIR__ . '/uploads/league_banner_' . $league_id . '.*') ?: [] as $old) { @unlink($old); }
    if (!move_uploaded_file($tmp, $dest)) fail('Upload failed — check directory permissions.', 500);
    $path = '/uploads/league_banner_' . $league_id . '.' . $ext;
    $db->prepare('UPDATE leagues SET banner_path = ? WHERE id = ?')->execute([$path, $league_id]);
    db_log_activity($uid, "uploaded banner for league id=$league_id");
    ok(['banner_path' => $path]);
}

case 'league_banner_fit': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);
    $fit = in_array($_POST['banner_fit'] ?? '', ['cover', 'contain'], true) ? $_POST['banner_fit'] : 'cover';
    $db->prepare('UPDATE leagues SET banner_fit = ? WHERE id = ?')->execute([$fit, $league_id]);
    db_log_activity($uid, "set banner fit=$fit for league id=$league_id");
    ok(['banner_fit' => $fit]);
}

case 'league_banner_remove': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);
    foreach (glob(__DIR__ . '/uploads/league_banner_' . $league_id . '.*') ?: [] as $f) { @unlink($f); }
    $db->prepare('UPDATE leagues SET banner_path = NULL WHERE id = ?')->execute([$league_id]);
    db_log_activity($uid, "removed banner for league id=$league_id");
    ok();
}

case 'delete_league_preview': {
    // Returns a summary of what a delete would destroy. Does not mutate anything.
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);

    $L = $db->prepare('SELECT name FROM leagues WHERE id = ?');
    $L->execute([$league_id]);
    $name = (string)$L->fetchColumn();
    $L->closeCursor();

    $mStmt = $db->prepare('SELECT COUNT(*) FROM league_members WHERE league_id = ?');
    $mStmt->execute([$league_id]);
    $members = (int)$mStmt->fetchColumn();
    $mStmt->closeCursor();
    $rStmt = $db->prepare('SELECT COUNT(*) FROM league_join_requests WHERE league_id = ?');
    $rStmt->execute([$league_id]);
    $requests = (int)$rStmt->fetchColumn();
    $rStmt->closeCursor();

    $evRows = $db->prepare(
        "SELECT e.id, e.title, e.start_date, e.is_poker,
                (SELECT COUNT(*) FROM poker_players pp
                  JOIN poker_sessions ps ON ps.id = pp.session_id
                  WHERE ps.event_id = e.id AND pp.bought_in = 1) AS paid_players
         FROM events e
         WHERE e.league_id = ?
         ORDER BY e.start_date DESC"
    );
    $evRows->execute([$league_id]);
    $events = $evRows->fetchAll();

    $poker_with_data = 0;
    foreach ($events as $e) if ((int)$e['paid_players'] > 0) $poker_with_data++;

    ok([
        'name'              => $name,
        'event_count'       => count($events),
        'member_count'      => $members,
        'request_count'     => $requests,
        'poker_with_data'   => $poker_with_data,
        'events'            => array_map(function($e) {
            return [
                'id'           => (int)$e['id'],
                'title'        => (string)$e['title'],
                'start_date'   => (string)$e['start_date'],
                'is_poker'     => (int)$e['is_poker'],
                'paid_players' => (int)$e['paid_players'],
            ];
        }, $events),
    ]);
}

case 'delete_league': {
    $league_id   = (int)($_POST['league_id'] ?? 0);
    $confirmName = trim($_POST['confirm_name'] ?? '');
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);

    // Safety rail: require the user to type the exact league name to confirm.
    $L = $db->prepare('SELECT name FROM leagues WHERE id = ?');
    $L->execute([$league_id]);
    $actualName = (string)$L->fetchColumn();
    $L->closeCursor();
    if ($actualName === '')                                     fail('League not found', 404);
    if (strcasecmp($confirmName, $actualName) !== 0)            fail('Confirmation name did not match.');

    // Count events before delete so we can log it
    $evStmt = $db->prepare('SELECT COUNT(*) FROM events WHERE league_id = ?');
    $evStmt->execute([$league_id]);
    $evCount = (int)$evStmt->fetchColumn();
    $evStmt->closeCursor();

    $db->exec('BEGIN IMMEDIATE');
    try {
        delete_league_cascade($db, $league_id);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        fail('Delete failed: ' . $e->getMessage(), 500);
    }

    db_log_activity($uid, 'deleted league "' . $actualName . '" (' . $evCount . ' event(s))');
    ok(['deleted_events' => $evCount]);
}

case 'request_join': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    // A note to the league's managers, read by people and by their assistants:
    // 500 characters is plenty (v1.38.0; it had no limit).
    $msg = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 500);
    $L = $db->prepare('SELECT * FROM leagues WHERE id = ?');
    $L->execute([$league_id]);
    $league = $L->fetch();
    $L->closeCursor();
    if (!$league) fail('League not found', 404);

    // Hidden leagues are excluded from Browse and from viewing, so an enumerated
    // id must not be joinable via a request either. Joining a hidden league
    // requires an invite (join_league.php?code=…).
    if ((int)$league['is_hidden'] === 1) fail('This league is invite-only.', 403);

    // Already a member?
    if (league_role($league_id, $uid) !== null) fail('Already a member');

    if ($league['approval_mode'] === 'auto') {
        // Auto-join: skip the request row; just add as member.
        $db->prepare('INSERT INTO league_members (league_id, user_id, role) VALUES (?, ?, ?)')
            ->execute([$league_id, $uid, 'member']);
        league_fold_pending($db, $uid, $league_id);   // a row the host added for them (v1.53.1)
        league_tell_joined($db, $league_id, $uid, 'button');   // the owner is told (v1.53.4)
        db_log_activity($uid, "joined league id=$league_id (auto-approve)");
        ok(['joined' => true]);
    }

    // Manual: insert pending request (UNIQUE prevents duplicates at same status)
    try {
        $db->prepare(
            'INSERT INTO league_join_requests (league_id, user_id, message, status) VALUES (?, ?, ?, ?)'
        )->execute([$league_id, $uid, $msg, 'pending']);
    } catch (Throwable $e) {
        fail('Request already pending');
    }

    // Notify owner + managers
    $reviewUrl = get_site_url() . '/league.php?id=' . $league_id . '&tab=requests';
    if (get_setting('url_shortener_enabled') === '1') { $reviewUrl = shorten_url($reviewUrl); }
    $approvers = $db->prepare(
        "SELECT user_id FROM league_members WHERE league_id = ? AND role IN ('owner','manager')"
    );
    $approvers->execute([$league_id]);
    foreach ($approvers->fetchAll() as $a) {
        notify_user($db, (int)$a['user_id'],
            'New join request for ' . $league['name'],
            $current['username'] . ' requested to join "' . $league['name'] . '".' . ($msg !== '' ? ' They said: "' . mb_substr($msg, 0, 160) . '"' : '') . ' Review: ' . $reviewUrl,
            '<p><strong>' . htmlspecialchars($current['username']) . '</strong> has requested to join <strong>' . htmlspecialchars($league['name']) . '</strong>.</p>'
            . ($msg !== '' ? '<p><em>They said:</em> ' . htmlspecialchars($msg, ENT_QUOTES | ENT_SUBSTITUTE) . '</p>' : '')
            . '<p><a href="' . htmlspecialchars($reviewUrl) . '">Review request</a></p>'
        );
    }
    db_log_activity($uid, "requested to join league id=$league_id");
    ok(['requested' => true]);
}

case 'cancel_request': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    $db->prepare("DELETE FROM league_join_requests WHERE league_id = ? AND user_id = ? AND status = 'pending'")
        ->execute([$league_id, $uid]);
    db_log_activity($uid, "cancelled join request for league id=$league_id");
    ok();
}

case 'approve_request':
case 'deny_request': {
    $res = gn_join_request_decide($db, gn_web_actor($current), (int)($_POST['request_id'] ?? 0), $action === 'approve_request');
    if (empty($res['ok'])) {
        // The page's own wording for the two answers it has always given.
        $c = (string)$res['code'];
        fail($c === 'request_not_found' ? 'Request not found' : ($c === 'already_decided' ? 'Already decided' : ($c === 'not_league_manager' ? 'Not allowed' : (string)$res['message'])), (int)$res['http'] === 409 ? 400 : (int)$res['http']);
    }
    ok();
}

case 'remove_member': {
    // By league_members.id (the page), or by user_id (older callers).
    $league_id = (int)($_POST['league_id'] ?? 0);
    // notify=0: remove a member without telling them (v1.53.1).
    $res = gn_league_member_remove($db, gn_web_actor($current), $league_id, (int)($_POST['member_id'] ?? 0), (int)($_POST['user_id'] ?? 0),
                                   ($_POST['notify'] ?? '1') !== '0');
    if (empty($res['ok'])) fail((string)$res['message'], (int)($res['http'] ?? 400) === 409 ? 400 : (int)($res['http'] ?? 400));
    ok();
}

case 'merge_member': {
    // A pending row folded into a member who has joined (v1.53.1, issue 153).
    $league_id = (int)($_POST['league_id'] ?? 0);
    $res = gn_league_member_merge($db, gn_web_actor($current), $league_id, (int)($_POST['member_id'] ?? 0), (int)($_POST['into_id'] ?? 0));
    if (empty($res['ok'])) fail((string)$res['message'], (int)($res['http'] ?? 400) === 409 ? 400 : (int)($res['http'] ?? 400));
    ok(['into_member_id' => (int)$res['into_member_id']]);
}

case 'add_contact': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner', 'manager'], $isAdmin);

    $name  = trim($_POST['contact_name']  ?? '');
    $email = strtolower(trim($_POST['contact_email'] ?? ''));
    $phoneRaw = trim($_POST['contact_phone'] ?? '');

    // Keep the specific single-add error messages.
    if ($name === '')                    fail('Name is required.');
    if ($email === '' && $phoneRaw === '') fail('Provide at least an email or a phone number.');
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Invalid email address.');

    $L = $db->prepare('SELECT name FROM leagues WHERE id = ?');
    $L->execute([$league_id]);
    $lname = (string)$L->fetchColumn();
    $L->closeCursor();   // a read left open would make the writes below fail at once (see db_append())

    try {
        $res = league_add_one_contact($db, $league_id, $lname, $name, $email, $phoneRaw, $uid);
    } catch (PDOException $e) {
        if (!db_is_lock_error($e)) throw $e;
        fail('The site is busy right now and could not add them. Try again in a moment.', 503);
    }
    if ($res === 'already') fail('Already in this league.');
    if ($res === 'invalid') fail('Provide a valid name and an email or phone number.');
    ok($res === 'invited' ? ['invited' => true] : ['pending' => true]);
}

case 'import_contacts': {
    // Bulk-add selected personal contacts to the league. Each contact runs the
    // exact single-add logic (linked → member + notice; pending → invite), so
    // behavior and notifications match the Add button. Per-contact outcomes are
    // tallied; a skip never aborts the batch.
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner', 'manager'], $isAdmin);

    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['contact_ids'] ?? [])))));
    if (empty($ids)) fail('No contacts selected.');

    $L = $db->prepare('SELECT name FROM leagues WHERE id = ?');
    $L->execute([$league_id]);
    $lname = (string)$L->fetchColumn();
    // Each contact below is a write and a message sent over the network. A
    // read left open across them pins this request to the database as it was
    // when the batch began, and the first save anyone else makes then fails
    // every write here at once (see db_append()). So each read is finished.
    $L->closeCursor();

    // Only the caller's own contacts are importable.
    $sel = $db->prepare('SELECT contact_name, contact_email, contact_phone FROM user_contacts WHERE id = ? AND owner_user_id = ?');
    $added = 0; $invited = 0; $skipped = 0;
    foreach ($ids as $cid) {
        $sel->execute([$cid, $uid]);
        $c = $sel->fetch();
        $sel->closeCursor();
        if (!$c) { $skipped++; continue; }
        // "A skip never aborts the batch": one contact that cannot be saved
        // is counted as skipped and noted, and the rest still go.
        try {
            $res = league_add_one_contact(
                $db, $league_id, $lname,
                (string)$c['contact_name'],
                (string)($c['contact_email'] ?? ''),
                (string)($c['contact_phone'] ?? ''),
                $uid
            );
        } catch (Throwable $e) {
            error_log('GameNight: import_contacts could not add one contact to league id=' . $league_id . ': ' . $e->getMessage());
            $res = 'error';
        }
        if ($res === 'invited' || $res === 'pending') $invited++;
        else $skipped++;
    }
    db_log_activity($uid, "imported contacts to league id=$league_id: $added added, $invited invited, $skipped skipped");
    ok(['added' => $added, 'invited' => $invited, 'skipped' => $skipped]);
}

case 'update_member': {
    // Inline single-field update from the spreadsheet grid.
    // Allowed fields:
    //   - linked rows:  role  (only owner can change; owner role cannot be set here — use transfer_ownership)
    //                   known_as (owner or manager: the name this league knows the member by)
    //   - pending rows: contact_name, contact_email, contact_phone, known_as (kept when they join)
    $league_id = (int)($_POST['league_id'] ?? 0);
    $member_id = (int)($_POST['member_id'] ?? 0);
    $field     = (string)($_POST['field'] ?? '');
    $value     = trim((string)($_POST['value'] ?? ''));
    $myRole    = league_role_or_fail($db, $league_id, $uid, ['owner', 'manager'], $isAdmin);

    $rs = $db->prepare('SELECT * FROM league_members WHERE id = ? AND league_id = ?');
    $rs->execute([$member_id, $league_id]);
    $row = $rs->fetch();
    $rs->closeCursor();
    if (!$row) fail('Member not found', 404);

    // Roles stay here; everything else the grid edits is shared with the API
    // (gn_league_member_update in svc/leagues.php), so the two cannot drift.
    if (!empty($row['user_id']) && $field === 'role') {
        if (!$isAdmin && $myRole !== 'owner') fail('Only the owner can change roles.');
        if ($row['role'] === 'owner') fail('Use Transfer Ownership to change the owner.');
        if (!in_array($value, ['member', 'manager'], true)) fail('Invalid role.');
        $db->prepare('UPDATE league_members SET role = ? WHERE id = ?')->execute([$value, $member_id]);
        // A member is no longer sent game notices, and does not get them back by being made a manager again (issue 190).
        if ($value === 'member') $db->prepare('UPDATE league_members SET game_notices = 0 WHERE id = ?')->execute([$member_id]);

        // Notify the user
        $L = $db->prepare('SELECT name FROM leagues WHERE id = ?');
        $L->execute([$league_id]);
        $lname = (string)$L->fetchColumn();
        $L->closeCursor();
        notify_user($db, (int)$row['user_id'],
            'Role changed in ' . $lname,
            'You are now a ' . $value . ' in "' . $lname . '".',
            '<p>Your role in <strong>' . htmlspecialchars($lname) . '</strong> is now <strong>' . htmlspecialchars($value) . '</strong>.</p>'
        );
        db_log_activity($uid, "changed member role to $value in league id=$league_id (user #" . (int)$row['user_id'] . ")");
        ok();
    }
    $map = !empty($row['user_id']) ? ['known_as' => 'known_as'] : ['contact_name' => 'name', 'contact_email' => 'email', 'contact_phone' => 'phone', 'known_as' => 'known_as'];
    if (!isset($map[$field])) fail(!empty($row['user_id']) ? 'This field is not editable on a linked member.' : 'This field is not editable.');
    $res = gn_league_member_update($db, gn_web_actor($current), $league_id, $member_id, [$map[$field] => $value]);
    if (empty($res['ok'])) fail((string)$res['message'], (int)($res['http'] ?? 400) === 409 ? 400 : (int)($res['http'] ?? 400));
    if ($field === 'known_as') ok(['known_as' => (string)($res['member']['known_as'] ?? '')]);
    ok();
}

case 'resend_contact_invite': {
    // due_only: one step of a bulk resend, which leaves out anyone a bulk
    // resend skips (answered with skipped + reason, not as a failure).
    $dueOnly = !empty($_POST['due_only']);
    $res = gn_league_invite_resend($db, gn_web_actor($current), (int)($_POST['league_id'] ?? 0), (int)($_POST['member_id'] ?? 0), ['due_only' => $dueOnly]);
    if (empty($res['ok']) && ($res['code'] ?? '') === 'not_due') ok(['skipped' => true, 'reason' => $res['reason'], 'why' => GN_LEAGUE_RESEND_SKIPS[$res['reason']], 'name' => $res['name']]);
    if (empty($res['ok'])) fail($res['code'] === 'member_not_found' || $res['code'] === 'already_member' ? 'Pending contact not found.' : (string)$res['message'], (int)($res['http'] ?? 400) === 409 ? 400 : (int)($res['http'] ?? 400));
    ok(['name' => $res['name'], 'channel' => $res['channel']] + (isset($res['delivery_error']) ? ['delivery_error' => $res['delivery_error']] : []));
}

case 'resend_plan': {
    // Who a bulk resend would reach (all pending, or member_ids[]), for the
    // page's confirm. Sends nothing.
    $ids = isset($_POST['member_ids']) && is_array($_POST['member_ids']) ? array_map('intval', $_POST['member_ids']) : null;
    $res = gn_league_invite_resend_plan($db, gn_web_actor($current), (int)($_POST['league_id'] ?? 0), $ids);
    if (empty($res['ok'])) fail((string)$res['message'], (int)($res['http'] ?? 400));
    ok(['send' => $res['send'], 'skipped' => $res['skipped'], 'counts' => $res['counts']]);
}

case 'leave_league': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    $myRole = league_role($league_id, $uid);
    if ($myRole === null) fail('Not a member');
    if ($myRole === 'owner') fail('Transfer ownership before leaving');
    $db->prepare('DELETE FROM league_members WHERE league_id = ? AND user_id = ?')->execute([$league_id, $uid]);
    $db->prepare("DELETE FROM league_join_requests WHERE league_id = ? AND user_id = ?")->execute([$league_id, $uid]);
    db_log_activity($uid, "left league id=$league_id");
    ok();
}

case 'promote_manager':
case 'demote_manager': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    $target    = (int)($_POST['user_id']   ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);
    if ($target <= 0) fail('Pending contacts cannot hold a role — they must sign up first.');
    $tRole = league_role($league_id, $target);
    if ($tRole === null) fail('Not a member');
    if ($tRole === 'owner') fail('Cannot change owner role directly');
    $newRole = $action === 'promote_manager' ? 'manager' : 'member';
    $db->prepare('UPDATE league_members SET role = ? WHERE league_id = ? AND user_id = ?')
        ->execute([$newRole, $league_id, $target]);

    $L = $db->prepare('SELECT name FROM leagues WHERE id = ?');
    $L->execute([$league_id]);
    $lname = (string)$L->fetchColumn();
    $L->closeCursor();
    notify_user($db, $target,
        'Role changed in ' . $lname,
        'You are now a ' . $newRole . ' in "' . $lname . '".',
        '<p>Your role in <strong>' . htmlspecialchars($lname) . '</strong> is now <strong>' . htmlspecialchars($newRole) . '</strong>.</p>'
    );
    db_log_activity($uid, "$action in league id=$league_id (user #$target -> $newRole)");
    ok();
}

case 'transfer_ownership': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    $target    = (int)($_POST['user_id']   ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);
    if ($target === $uid) fail('You are already the owner');
    $tRole = league_role($league_id, $target);
    if ($tRole === null) fail('Target user is not a member');
    // The owner types the league's name, as for deleting it (v1.53.3, issue 165):
    // this cannot be undone by the person doing it.
    $L = $db->prepare('SELECT name FROM leagues WHERE id = ?');
    $L->execute([$league_id]);
    $actualName = (string)db_val($L);
    if ($actualName === '' || strcasecmp(trim((string)($_POST['confirm_name'] ?? '')), $actualName) !== 0) fail('Type the league\'s name to confirm.');

    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare('UPDATE league_members SET role = ? WHERE league_id = ? AND user_id = ?')
            ->execute(['member', $league_id, $uid]);
        $db->prepare('UPDATE league_members SET role = ? WHERE league_id = ? AND user_id = ?')
            ->execute(['owner',  $league_id, $target]);
        $db->prepare('UPDATE leagues SET owner_id = ? WHERE id = ?')
            ->execute([$target, $league_id]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        fail('Transfer failed', 500);
    }

    $L = $db->prepare('SELECT name FROM leagues WHERE id = ?');
    $L->execute([$league_id]);
    $lname = (string)$L->fetchColumn();
    $L->closeCursor();
    notify_user($db, $target,
        'You are now owner of ' . $lname,
        'Ownership of "' . $lname . '" was transferred to you.',
        '<p>You are now the owner of <strong>' . htmlspecialchars($lname) . '</strong>.</p>'
    );
    notify_user($db, $uid,
        'Ownership transferred — ' . $lname,
        'You transferred ownership of "' . $lname . '".',
        '<p>You transferred ownership of <strong>' . htmlspecialchars($lname) . '</strong>.</p>'
    );
    db_log_activity($uid, "transfer_ownership of league id=$league_id (to user #$target)");
    ok();
}

case 'regenerate_invite_code': {
    $league_id = (int)($_POST['league_id'] ?? 0);
    league_role_or_fail($db, $league_id, $uid, ['owner'], $isAdmin);
    $code = generate_invite_code();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare('UPDATE leagues SET invite_code = ? WHERE id = ?')->execute([$code, $league_id]);
        // Every member's own link (and any QR printed from it) stops working too;
        // each gets a new one the next time they open the league (issue 181).
        $db->prepare('UPDATE league_members SET ref_code = NULL WHERE league_id = ?')->execute([$league_id]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    $full  = get_site_url() . '/join_league.php?code=' . urlencode($code);
    $short = shorten_url($full);
    db_log_activity($uid, "regenerated invite code for league id=$league_id");
    ok(['invite_code' => $code, 'invite_url' => $short]);
}

default:
    fail('Unknown action');
}
