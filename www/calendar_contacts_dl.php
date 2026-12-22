<?php
/**
 * Returns the list of "invite suggestions" for the event editor.
 *
 *   GET /calendar_contacts_dl.php?league_id=0    → user's personal contacts only
 *   GET /calendar_contacts_dl.php?league_id=N    → league roster MERGED with user's personal contacts
 *       &members_only=1                          → only that league's members ("All members of ...")
 *       &member_of=M                             → say Member / Not a member about league M (the
 *                                                  event's own), when the picker shows another league
 *   GET /calendar_contacts_dl.php?group_id=G     → the people of one group (svc/groups.php), same row shape
 *
 * Admins always get the full user list regardless of league_id.
 * Response: {ok: true, users: [{username, email, phone, display_name, is_pending, is_league_member, pref, groups}],
 *            groups: [{id, name, scope, league_id, league_name, count}]}
 * `pref` is how that person is notified (email / sms / whatsapp / both / none),
 * or '' for the default rule; the editor lights the matching contact glyph.
 * `groups` on a row are the ids of the caller's groups that person is in: the
 * caller's own, and the shown league's when the caller runs it. A plain
 * member is never told a league's groups.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/svc/groups.php';
header('Content-Type: application/json');

$current = require_login();
$db      = get_db();
$uid     = (int)$current['id'];
$isAdmin = ($current['role'] ?? '') === 'admin';

$league_id   = (int)($_GET['league_id'] ?? 0);
$group_id    = (int)($_GET['group_id'] ?? 0);
$membersOnly = $league_id > 0 && !empty($_GET['members_only']);
$actor       = gn_web_actor($current);
// "Member / Not a member" is said about the event's own league, which need not
// be the league the picker is showing (the editor's "People from").
$memberOf = (int)($_GET['member_of'] ?? 0);
if ($memberOf <= 0 || ($memberOf !== $league_id && !$isAdmin && league_role($memberOf, $uid) === null)) $memberOf = $league_id;

$users = [];
$seen  = []; // dedup by username-key

// Pre-compute the league's registered-member user_ids so each emitted row
// can be tagged is_league_member. Empty when no league selected.
$leagueMemberIds = [];
if ($memberOf > 0) {
    $lm = $db->prepare('SELECT user_id FROM league_members WHERE league_id = ? AND user_id IS NOT NULL');
    $lm->execute([$memberOf]);
    foreach ($lm->fetchAll(PDO::FETCH_COLUMN) as $mid) {
        $leagueMemberIds[(int)$mid] = true;
    }
}

// Which picker rows are accounts, and whether each account has an email and a
// phone (v1.35.0). The editor shows those guests as reachable through their
// account; it never needs the address, and the save keeps none on the invite.
function _mark_accounts(PDO $db, array &$users): void {
    $names = [];
    foreach ($users as $u) { $n = strtolower((string)($u['username'] ?? '')); if ($n !== '') $names[$n] = true; }
    $acct = [];
    foreach (array_chunk(array_keys($names), 400) as $chunk) {
        $q = $db->prepare("SELECT LOWER(username) AS n, (COALESCE(email, '') <> '') AS e, (COALESCE(phone, '') <> '') AS p
                           FROM users WHERE LOWER(username) IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")");
        $q->execute($chunk);
        foreach ($q->fetchAll() as $r) $acct[$r['n']] = $r;
    }
    foreach ($users as &$u) {
        $a = $acct[strtolower((string)($u['username'] ?? ''))] ?? null;
        $u['is_account'] = $a ? 1 : 0;
        $u['has_email']  = $a ? (int)$a['e'] : 0;
        $u['has_phone']  = $a ? (int)$a['p'] : 0;
    }
    unset($u);
}

function _add_seen(array &$users, array &$seen, array $row): void {
    $key = strtolower($row['username'] ?? '');
    if ($key === '' || isset($seen[$key])) return;
    $seen[$key] = true;
    $users[] = $row;
}

// The signed-in user's own contacts decide a typed-in guest's channel (the
// way guest_invite_channel() reads them at send time); pending league rows
// below look their name up here.
$hostPrefs = host_contact_prefs($db, $uid);
$prefOf = function (array $r) use ($hostPrefs): string {
    return $hostPrefs[strtolower(trim((string)($r['display_name'] ?? '')))] ?? '';
};

// Every answer leaves through here: by name, only the league's members when
// that was asked for, each row marked as an account or not, and tagged with
// the caller's groups it is in.
$finish = function (array $users) use ($db, $actor, $league_id, $membersOnly, $memberOf): void {
    usort($users, function ($a, $b) { return strcasecmp($a['display_name'] ?? '', $b['display_name'] ?? ''); });
    if ($membersOnly) $users = array_values(array_filter($users, fn($u) => !empty($u['is_league_member'])));
    _mark_accounts($db, $users);
    $pick = gn_groups_for_picker($db, $actor, $league_id);
    foreach ($users as &$u) $u['groups'] = $pick['by_key'][strtolower((string)($u['username'] ?? ''))] ?? [];
    unset($u);
    // Known-as names (v1.58.0): whether the picker's league leads with them,
    // and the event's own league's names and switch for the guest list
    // (member_of is checked above: the caller is in it, or it is league_id).
    $eventKnown = [];
    if ($memberOf > 0) {
        $kq = $db->prepare("SELECT LOWER(u.username) AS n, lm.known_as FROM league_members lm JOIN users u ON u.id = lm.user_id WHERE lm.league_id = ? AND lm.known_as IS NOT NULL AND lm.known_as <> ''");
        $kq->execute([$memberOf]);
        foreach ($kq->fetchAll() as $r) { if (strcasecmp((string)$r['known_as'], (string)$r['n']) !== 0) $eventKnown[$r['n']] = (string)$r['known_as']; }
        // Pending contacts, by the name the league typed: for those who see them in the picker.
        if (!empty($actor['is_admin']) || in_array(league_role($memberOf, (int)$actor['id']), ['owner', 'manager'], true)) $eventKnown += league_pending_known($db, $memberOf);
    }
    echo json_encode(['ok' => true, 'users' => $users, 'groups' => $pick['groups'],
                      'pick_known_first' => league_known_first($db, $league_id),
                      'event_known' => (object)$eventKnown, 'event_known_first' => league_known_first($db, $memberOf)]);
    exit;
};

// ── One group's people ("+ Add a group" in the editor) ──────────────────
if ($group_id > 0) {
    $g = gn_group_guard($db, $actor, $group_id);
    if (isset($g['ok'])) { echo json_encode(['ok' => false, 'error' => 'No such group.']); exit; }
    $rows  = gn_group_guest_rows($db, $g);
    $names = array_map(fn($r) => strtolower($r[0]), array_filter($rows, fn($r) => $r[1] === '' && $r[2] === ''));
    $accts = [];
    foreach (array_chunk(array_values($names), 400) as $chunk) {
        $q = $db->prepare('SELECT id, LOWER(username) AS n, LOWER(preferred_contact) AS pref FROM users WHERE LOWER(username) IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $q->execute($chunk);
        foreach ($q->fetchAll() as $r) $accts[$r['n']] = $r;
    }
    $sameLeague = $g['league_id'] !== null && (int)$g['league_id'] === $memberOf;
    foreach ($rows as [$name, $email, $phone]) {
        $a = $accts[strtolower($name)] ?? null;
        if ($a) {
            _add_seen($users, $seen, ['username' => $name, 'email' => '', 'phone' => '', 'display_name' => $name, 'is_pending' => 0,
                                      'is_league_member' => isset($leagueMemberIds[(int)$a['id']]) ? 1 : 0, 'pref' => (string)($a['pref'] ?: 'email')]);
        } else {
            $row = ['username' => strtolower($email) ?: ($phone ?: $name), 'email' => $email, 'phone' => $phone, 'display_name' => $name,
                    'is_pending' => 1, 'is_league_member' => $sameLeague ? 1 : 0];
            $row['pref'] = $prefOf($row);
            _add_seen($users, $seen, $row);
        }
    }
    usort($users, function ($a, $b) { return strcasecmp($a['display_name'] ?? '', $b['display_name'] ?? ''); });
    _mark_accounts($db, $users);
    echo json_encode(['ok' => true, 'users' => $users, 'group' => ['id' => (int)$g['id'], 'name' => (string)$g['name']]]);
    exit;
}

if ($isAdmin) {
    $rows = $db->query('SELECT id, username, email, phone, preferred_contact FROM users ORDER BY LOWER(username)')->fetchAll();
    // The shown league's known-as names (v1.58.0), as the member path has them.
    $adminKnown = [];
    if ($league_id > 0) {
        $ak = $db->prepare("SELECT user_id, known_as FROM league_members WHERE league_id = ? AND user_id IS NOT NULL AND known_as IS NOT NULL AND known_as <> ''");
        $ak->execute([$league_id]);
        foreach ($ak->fetchAll() as $r) $adminKnown[(int)$r['user_id']] = (string)$r['known_as'];
    }
    foreach ($rows as $r) {
        _add_seen($users, $seen, [
            'username'         => $r['username'],
            'email'            => $r['email'] ?? '',
            'phone'            => $r['phone'] ?? '',
            'display_name'     => $r['username'],
            'is_pending'       => 0,
            'is_league_member' => isset($leagueMemberIds[(int)$r['id']]) ? 1 : 0,
            'pref'             => strtolower((string)($r['preferred_contact'] ?? 'email')),
            'known_as'         => $adminKnown[(int)$r['id']] ?? null,
        ]);
    }
    // Admins also need pending (not-yet-signed-up) league members in the picker
    // when a league is selected, so they can invite the same not-yet-registered
    // people non-admins can.
    if ($league_id > 0) {
        $q = $db->prepare(
            "SELECT COALESCE(NULLIF(LOWER(contact_email), ''),
                             NULLIF(contact_phone, ''),
                             'pending:' || id) AS username,
                    contact_email AS email,
                    contact_phone AS phone,
                    contact_name  AS display_name,
                    known_as,
                    1             AS is_pending,
                    " . ($memberOf === $league_id ? 1 : 0) . " AS is_league_member
             FROM league_members
             WHERE league_id = ? AND user_id IS NULL
             ORDER BY LOWER(contact_name)"
        );
        $q->execute([$league_id]);
        foreach ($q->fetchAll() as $r) { $r['pref'] = $prefOf($r); _add_seen($users, $seen, $r); }
    }
    $finish($users);
}

// The current user should always appear in their own picker so they can invite
// themselves. current_user() carries no phone or contact preference, so read them.
$meRow = $db->prepare('SELECT phone, preferred_contact FROM users WHERE id = ?');
$meRow->execute([$uid]);
$me = $meRow->fetch() ?: [];
$meRow->closeCursor();
_add_seen($users, $seen, [
    'username'         => $current['username'],
    'email'            => $current['email']    ?? '',
    'phone'            => $me['phone'] ?? '',
    'display_name'     => $current['username'] . ' (you)',
    'is_pending'       => 0,
    'is_league_member' => ($memberOf > 0 && isset($leagueMemberIds[$uid])) ? 1 : 0,
    'pref'             => strtolower((string)($me['preferred_contact'] ?? 'email')),
]);

// ── Personal contacts (always included for non-admin) ──────────────────
$pc = $db->prepare(
    "SELECT COALESCE(u.username,
                     NULLIF(LOWER(c.contact_email), ''),
                     NULLIF(c.contact_phone, ''),
                     'contact:' || c.id) AS username,
            c.contact_email AS email,
            c.contact_phone AS phone,
            c.contact_name  AS display_name,
            CASE WHEN c.linked_user_id IS NULL THEN 1 ELSE 0 END AS is_pending,
            LOWER(COALESCE(NULLIF(u.preferred_contact, ''), CASE WHEN c.invite_via = 'sms' THEN 'sms' ELSE 'email' END)) AS pref,
            c.linked_user_id AS _linked_uid
     FROM user_contacts c
     LEFT JOIN users u ON u.id = c.linked_user_id
     WHERE c.owner_user_id = ?
     ORDER BY LOWER(c.contact_name)"
);
$pc->execute([$uid]);
$personal = $pc->fetchAll();
foreach ($personal as &$_pcRow) {
    $_pcRow['is_league_member'] = ($memberOf > 0
        && !empty($_pcRow['_linked_uid'])
        && isset($leagueMemberIds[(int)$_pcRow['_linked_uid']])) ? 1 : 0;
    unset($_pcRow['_linked_uid']);
}
unset($_pcRow);

if ($league_id > 0) {
    // Must be a member of this league to see its roster. Contact details are
    // for the league's owner and managers: a plain member gets names only
    // (an account is reached through the account itself; no address is ever
    // copied onto the invite) and never the typed-in details of pending contacts.
    $role = league_role($league_id, $uid);
    if ($role === null) {
        echo json_encode(['ok' => false, 'error' => 'Not a member of that league.']);
        exit;
    }
    $canManage = in_array($role, ['owner', 'manager'], true);

    // Linked members of the league
    $q1 = $db->prepare(
        "SELECT u.username, " . ($canManage ? "u.email, u.phone, LOWER(u.preferred_contact) AS pref" : "'' AS email, '' AS phone, '' AS pref") . ", u.username AS display_name, lm.known_as,
                0 AS is_pending, u.id AS _uid
         FROM league_members lm
         JOIN users u ON u.id = lm.user_id
         WHERE lm.league_id = ? AND u.id <> ?
         ORDER BY LOWER(u.username)"
    );
    $q1->execute([$league_id, $uid]);
    foreach ($q1->fetchAll() as $r) {
        $r['is_league_member'] = isset($leagueMemberIds[(int)$r['_uid']]) ? 1 : 0;
        unset($r['_uid']);
        _add_seen($users, $seen, $r);
    }

    // Pending league contacts (not yet signed up). Some pending invitees were added
    // with phone only (no email), so contact_email may be NULL — fall back to phone,
    // then to a synthetic key from the row id, so they still appear in the picker.
    if ($canManage) {
    $q2 = $db->prepare(
        "SELECT COALESCE(NULLIF(LOWER(contact_email), ''),
                         NULLIF(contact_phone, ''),
                         'pending:' || id) AS username,
                contact_email AS email,
                contact_phone AS phone,
                contact_name  AS display_name,
                known_as,
                1             AS is_pending,
                " . ($memberOf === $league_id ? 1 : 0) . " AS is_league_member
         FROM league_members
         WHERE league_id = ? AND user_id IS NULL
         ORDER BY LOWER(contact_name)"
    );
    $q2->execute([$league_id]);
    foreach ($q2->fetchAll() as $r) { $r['pref'] = $prefOf($r); _add_seen($users, $seen, $r); }
    }

    // Merge personal contacts (deduped by username-key)
    foreach ($personal as $r) { _add_seen($users, $seen, $r); }
    $finish($users);
}

// No league picked → personal contacts only.
foreach ($personal as $r) { _add_seen($users, $seen, $r); }
$finish($users);
