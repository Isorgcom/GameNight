<?php
/**
 * Service layer: leagues. Read side.
 *
 * A league is readable by its members and by site admins. To anyone else it
 * does not exist (404), hidden or not: browsing public leagues is a page on
 * the site, not something a token needs.
 */

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../auth.php';      // send_notification(), shorten_url()
require_once __DIR__ . '/../_posts.php';

function gn_league_shape(array $l, ?string $my_role, int $member_count): array {
    $site = rtrim(get_site_url(), '/');
    return [
        'id'          => (int)$l['id'],
        'name'        => (string)$l['name'],
        'description' => (string)($l['description'] ?? ''),
        'my_role'     => $my_role,                    // owner | manager | member | admin
        'member_count' => $member_count,
        'approval_mode' => (string)($l['approval_mode'] ?? 'manual'),
        'members_can_invite' => (int)($l['members_can_invite'] ?? 0) === 1,   // issue 150: members may share their own invite link
        'hidden'      => (int)($l['is_hidden'] ?? 0) === 1,
        'public_page' => (int)($l['public_page'] ?? 0) === 1 && !empty($l['slug']) ? $site . '/league/' . $l['slug'] : null,
        'created_at'  => gn_iso($l['created_at'] ?? null),
        'url'         => $site . '/league.php?id=' . (int)$l['id'],
    ];
}

/** The leagues the actor belongs to, with their role in each. */
function gn_leagues_list(PDO $db, array $actor): array {
    $st = $db->prepare(
        "SELECT l.*, lm.role AS my_role,
                (SELECT COUNT(*) FROM league_members m WHERE m.league_id = l.id AND m.user_id IS NOT NULL) AS member_count
           FROM league_members lm JOIN leagues l ON l.id = lm.league_id
          WHERE lm.user_id = ? ORDER BY LOWER(l.name)");
    $st->execute([(int)$actor['id']]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) $out[] = gn_league_shape($l, (string)$l['my_role'], (int)$l['member_count']);
    return gn_ok(['count' => count($out), 'leagues' => $out]);
}

/** The league row when the actor may read it, else a failure array (test with isset($r['ok'])). */
function gn_league_guard(PDO $db, array $actor, int $league_id, array $need_roles = []): array {
    $st = $db->prepare('SELECT * FROM leagues WHERE id = ?');
    $st->execute([$league_id]);
    $l = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    $standing = $l ? gn_league_standing($actor, $league_id) : null;
    if (!$l || $standing === null) return gn_err('league_not_found', 'No such league.', 404);
    if ($need_roles && $standing !== 'admin' && !in_array($standing, $need_roles, true)) {
        return gn_err('not_league_manager', 'Only the league\'s ' . implode(' or ', $need_roles) . ' can do that.', 403);
    }
    $l['_standing'] = $standing;
    return $l;
}

function gn_league_get(PDO $db, array $actor, int $league_id): array {
    $l = gn_league_guard($db, $actor, $league_id);
    if (isset($l['ok'])) return $l;
    $c = $db->prepare('SELECT COUNT(*) FROM league_members WHERE league_id = ? AND user_id IS NOT NULL');
    $c->execute([$league_id]);
    $out = gn_league_shape($l, $l['_standing'], (int)$c->fetchColumn());
    $c->closeCursor();
    $s = $db->prepare('SELECT id, name, start_date, end_date FROM league_seasons WHERE league_id = ? ORDER BY start_date DESC, id DESC');
    $s->execute([$league_id]);
    $out['seasons'] = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'],
        'start_date' => (string)$r['start_date'], 'end_date' => (string)$r['end_date']], $s->fetchAll(PDO::FETCH_ASSOC));
    // The league's rules post (issue 160), as the Rules tab shows it: not in the posts list.
    $r = $db->prepare('SELECT p.id, p.title, p.content, p.pinned, p.created_at, p.notified_at, p.notified_count, u.username AS author
                         FROM posts p LEFT JOIN users u ON u.id = p.author_id
                        WHERE p.league_id = ? AND p.is_rules_post = 1 AND p.hidden = 0 LIMIT 1');
    $r->execute([$league_id]);
    $rp = db_one($r, PDO::FETCH_ASSOC);
    $out['rules'] = $rp ? gn_post_shape($rp) : null;
    return gn_ok(['league' => $out]);
}

/**
 * The roster. Every member sees names and roles. The owner and managers also
 * see people who were added by contact and have not joined yet, with the
 * contact details the league itself entered for them.
 */
function gn_league_members(PDO $db, array $actor, int $league_id): array {
    $l = gn_league_guard($db, $actor, $league_id);
    if (isset($l['ok'])) return $l;
    $manages = in_array($l['_standing'], ['owner', 'manager', 'admin'], true);
    $st = $db->prepare(
        "SELECT lm.id AS member_id, lm.role, lm.joined_at, lm.user_id, lm.invited_at, lm.known_as,
                lm.contact_name, lm.contact_email, lm.contact_phone, lm.last_resent_at, lm.last_resent_via, u.username, lm.game_notices,
                lm.referred_by, COALESCE(NULLIF(rm.known_as, ''), ru.username) AS referrer
           FROM league_members lm LEFT JOIN users u ON u.id = lm.user_id
           LEFT JOIN users ru ON ru.id = lm.referred_by
           LEFT JOIN league_members rm ON rm.league_id = lm.league_id AND rm.user_id = lm.referred_by
          WHERE lm.league_id = ?
          ORDER BY CASE lm.role WHEN 'owner' THEN 0 WHEN 'manager' THEN 1 ELSE 2 END,
                   CASE WHEN lm.user_id IS NULL THEN 1 ELSE 0 END,
                   LOWER(COALESCE(u.username, lm.contact_name))");
    $st->execute([$league_id]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $alike = $manages ? league_pending_lookalikes($db, $league_id) : [];
    $out = [];
    foreach ($rows as $r) {
        $pending = $r['user_id'] === null;
        if ($pending && !$manages) continue;
        $name = trim((string)($pending ? $r['contact_name'] : $r['username']));
        if ($name === '') continue;
        $row = [
            'member_id' => (int)$r['member_id'],
            'user_id'   => $pending ? null : (int)$r['user_id'],
            'name'      => $name,
            'known_as'  => ($r['known_as'] ?? '') !== '' ? (string)$r['known_as'] : null,
            'role'      => (string)$r['role'],
            'pending'   => $pending,
            'joined_at' => $pending ? null : gn_iso($r['joined_at']),
        ];
        // Who brought them in with their own invite link (issue 150): owner and managers only.
        if ($manages && !$pending) $row['invited_by'] = !empty($r['referred_by']) && $r['referrer'] !== null ? ['user_id' => (int)$r['referred_by'], 'name' => (string)$r['referrer']] : null;
        // Gets the host's notices and chat on every league game (issue 190): owner and managers' rows, seen by those who run the league.
        if ($manages && !$pending && in_array($r['role'], ['owner', 'manager'], true)) $row['game_notices'] = (int)($r['game_notices'] ?? 0) === 1;
        if ($pending) {
            $row['invited_at'] = gn_iso($r['invited_at']);
            $row['last_resent_at'] = gn_iso($r['last_resent_at'] ?? null);
            $row['last_resent_via'] = $r['last_resent_via'] ?? null;   // email | text | both | whatsapp | failed
            $row['email'] = $r['contact_email'] ?: null;
            $row['phone'] = $r['contact_phone'] ?: null;
            // Looks like a member who has joined (same phone, email, name, or
            // an invitation to their account): merge_league_members folds it in.
            $lk = $alike[(int)$r['member_id']] ?? null;
            $row['looks_like'] = $lk ? ['member_id' => $lk['member_id'], 'name' => $lk['known_as'] ?? $lk['name'], 'reason' => $lk['reason']] : null;
        }
        $out[] = $row;
    }
    return gn_ok(['league_id' => $league_id, 'count' => count($out), 'members' => $out]);
}

// ═════════════════════════════════════════════════════════════════════════════
// Write side: seasons, join requests, adding people, posts. Creating, renaming
// and deleting a league, and changing who runs it, stay on the site.
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Add ONE contact to a league using the same rules as the single "Add" action:
 * resolve to an existing user by email/phone (linked path: add as member +
 * "Added to {league}" notice) or create a pending invited member (pending path:
 * + "invite to join" link). Dedups against current membership. Returns:
 *   'linked'  — added an existing user as a member (notified)
 *   'invited' — the email/phone belongs to an account: it was invited (accept link sent)
 *   'pending' — created a pending invite (invite sent)
 *   'already' — already a member, or already a pending contact for that email
 *   'invalid' — missing name, no email/phone, or a malformed email
 * Notifications run through send_notification(), which honors the site
 * notifications toggle and each recipient's preferred contact method.
 * Used by both the single add_contact action and bulk import_contacts.
 */
function league_add_one_contact(PDO $db, int $league_id, string $lname, string $name, string $email, string $phone, int $invitedBy): string {
    $name  = trim($name);
    $email = strtolower(trim($email));
    $phone = trim($phone) !== '' ? normalize_phone(trim($phone)) : '';
    if ($name === '') return 'invalid';
    if ($email === '' && $phone === '') return 'invalid';
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return 'invalid';

    // Resolve to an existing user by email, then phone.
    $existing = null;
    if ($email !== '') {
        $u = $db->prepare('SELECT id, username, email, phone, preferred_contact FROM users WHERE LOWER(email) = ? LIMIT 1');
        $u->execute([$email]);
        $existing = $u->fetch() ?: null;
        $u->closeCursor();   // finished before the writes and the send below (see db_append())
    }
    if (!$existing && $phone !== '') {
        $u = $db->prepare('SELECT id, username, email, phone, preferred_contact FROM users WHERE phone = ? LIMIT 1');
        $u->execute([$phone]);
        $existing = $u->fetch() ?: null;
        $u->closeCursor();
    }

    if ($existing) {
        // A registered account is invited, never enrolled by someone else's act:
        // it gets an accept link addressed to it (league_invite_account()).
        return league_invite_account($db, $league_id, (int)$existing['id'], $email, $phone, $invitedBy, true);
    }

    // Pending path — dedup against an existing pending row for this email.
    if ($email !== '') {
        $dup = $db->prepare('SELECT 1 FROM league_members WHERE league_id = ? AND user_id IS NULL AND LOWER(contact_email) = ? LIMIT 1');
        $dup->execute([$league_id, $email]);
        $isDup = (bool)$dup->fetchColumn();
        $dup->closeCursor();
        if ($isDup) return 'already';
    }
    $token = bin2hex(random_bytes(16));
    $db->prepare(
        "INSERT INTO league_members (league_id, user_id, role, contact_name, contact_email, contact_phone, invited_by, invited_at, invite_token)
         VALUES (?, NULL, 'member', ?, ?, ?, ?, CURRENT_TIMESTAMP, ?)"
    )->execute([$league_id, $name, $email ?: null, $phone ?: null, $invitedBy, $token]);
    $inviteUrl = get_site_url() . '/league_invite.php?token=' . $token;
    if (get_setting('url_shortener_enabled') === '1') { $inviteUrl = shorten_url($inviteUrl); }
    send_notification(
        $name, $email, $phone,
        $email !== '' ? 'email' : 'sms',
        'Invitation to join ' . $lname,
        'You have been invited to join the league "' . $lname . '". Sign up: ' . $inviteUrl,
        '<p>Hi ' . htmlspecialchars($name) . ',</p>'
        . '<p>You have been invited to join the league <strong>' . htmlspecialchars($lname) . '</strong>.</p>'
        . '<p><a href="' . htmlspecialchars($inviteUrl) . '" style="background:#2563eb;color:#fff;padding:.5rem 1rem;border-radius:6px;text-decoration:none;font-weight:600">Accept invite &amp; sign up</a></p>'
    );
    db_log_activity($invitedBy, "invited contact to league id=$league_id (" . ($email !== '' ? $email : $name) . ")");
    return 'pending';
}


/**
 * Add someone to a league by name and email or phone (owner or manager).
 * Someone with an account is sent an invitation to accept; anyone else is
 * added as a pending member and sent a link to sign up. Either way a message
 * goes out, which is why the API asks for the messages permission.
 */
function gn_league_member_add(PDO $db, array $actor, int $league_id, array $body): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    $bad = array_diff(array_keys($body), ['name', 'email', 'phone']);
    if ($bad) return gn_err('unknown_field', 'Unknown field: ' . implode(', ', $bad) . '.', 400);
    $name = trim((string)($body['name'] ?? '')); $email = strtolower(trim((string)($body['email'] ?? ''))); $phone = trim((string)($body['phone'] ?? ''));
    if ($name === '' || mb_strlen($name) > 60) return gn_err('bad_field', 'A name of up to 60 characters is required.', 400);
    if ($email === '' && $phone === '') return gn_err('bad_field', 'Provide at least an email or a phone number.', 400);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return gn_err('bad_field', 'That is not an email address.', 400);
    $res = league_add_one_contact($db, $league_id, (string)$l['name'], $name, $email, $phone, (int)$actor['id']);
    if ($res === 'invalid') return gn_err('bad_field', 'Provide a valid name and an email or phone number.', 400);
    return gn_ok(['league_id' => $league_id, 'name' => $name,
                  // already: on the roster or already invited. invited: sent an invitation
                  // (to accept, or to sign up first). Whether the address has an account is
                  // not said (v1.38.0): the two answers used to tell anyone that.
                  'result' => $res === 'already' ? 'already' : 'invited',
                  'message_sent' => $res !== 'already' && get_setting('notifications_enabled', '0') === '1']);
}

/**
 * Remove someone from a league (owner or manager): a member, or a person who
 * was added by contact and has not joined. The owner cannot be removed, and a
 * manager cannot remove another manager. A member with an account is told
 * and is signed out of the league's online tables; a pending contact is not
 * told (their invitation is simply withdrawn). $member_id is
 * league_members.id; $user_id is the older way to name a member. With
 * $notify false (v1.53.1) a member is removed without being told, which
 * then needs no messages permission.
 */
function gn_league_member_remove(PDO $db, array $actor, int $league_id, int $member_id, int $user_id = 0, bool $notify = true): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    if ($member_id > 0) {
        $rs = $db->prepare('SELECT * FROM league_members WHERE id = ? AND league_id = ?');
        $rs->execute([$member_id, $league_id]);
    } else {
        $rs = $db->prepare('SELECT * FROM league_members WHERE league_id = ? AND user_id = ?');
        $rs->execute([$league_id, $user_id]);
    }
    $row = $rs->fetch(PDO::FETCH_ASSOC);
    $rs->closeCursor();
    if (!$row) return gn_err('member_not_found', 'Not a member', 404);
    $tRole = $row['role'] ?? 'member';
    if ($tRole === 'owner') return gn_err('cannot_remove_owner', 'Cannot remove the owner — transfer ownership first', 409);
    if ($l['_standing'] === 'manager' && $tRole === 'manager') return gn_err('forbidden', 'Managers cannot remove other managers', 403);
    // A member who has joined is told (v1.36.0: needs the messages scope).
    if ($notify && !empty($row['user_id']) && ($e = gn_needs_messages($actor, 'Removing a league member'))) return $e;

    $db->prepare('DELETE FROM league_members WHERE id = ?')->execute([(int)$row['id']]);
    $linked = !empty($row['user_id']);
    $name = (string)($row['contact_name'] ?? '');
    if ($linked) {
        $u = $db->prepare('SELECT username, email, phone, preferred_contact FROM users WHERE id = ?');
        $u->execute([(int)$row['user_id']]);
        $who = $u->fetch(PDO::FETCH_ASSOC) ?: [];
        $u->closeCursor();
        $name = (string)(($who['username'] ?? '') ?: $name);
        // Linked member: clean up any historic join-request rows and notify.
        $db->prepare('DELETE FROM league_join_requests WHERE league_id = ? AND user_id = ?')->execute([$league_id, (int)$row['user_id']]);
        $lname = (string)$l['name'];
        if ($who && $notify) send_notification((string)($who['username'] ?? ''), (string)($who['email'] ?? ''), (string)($who['phone'] ?? ''), (string)($who['preferred_contact'] ?? 'email'),
            'Removed from ' . $lname,
            'You were removed from "' . $lname . '".',
            '<p>You were removed from the league <strong>' . htmlspecialchars($lname) . '</strong>.</p>'
        );
        // Out of the league is out of its online games: end their sessions on
        // every FinalTable that has a key. Best effort, never blocks the removal.
        require_once __DIR__ . '/../_finaltable.php';
        finaltable_sign_out_everywhere($db, (int)$row['user_id']);
    }
    db_log_activity((int)$actor['id'], "removed member from league id=$league_id (member id=" . (int)$row['id'] . ($linked ? ', user #' . (int)$row['user_id'] . ($notify ? '' : ', not told') : ', pending contact') . ')');
    return gn_ok(['league_id' => $league_id, 'member_id' => (int)$row['id'], 'name' => $name, 'removed' => true, 'was_pending' => !$linked, 'told' => $linked && $notify]);
}

/**
 * Merge a pending row (someone added by contact who has not joined, or an
 * invitation to an account) into a member who has joined the same league
 * (owner or manager; v1.53.1, issue 153). For a person who joined by the
 * league's link after the host had added them by hand, so the league listed
 * them twice. The pending row goes, its groups move to the member, the name
 * the host typed becomes their known-as name if they have none. Nobody is
 * told. $pending_id and $into_id are league_members ids.
 */
function gn_league_member_merge(PDO $db, array $actor, int $league_id, int $pending_id, int $into_id): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    $rs = $db->prepare('SELECT id, user_id, contact_name FROM league_members WHERE id = ? AND league_id = ?');
    $rs->execute([$pending_id, $league_id]);
    $p = db_one($rs, PDO::FETCH_ASSOC);
    $rs->execute([$into_id, $league_id]);
    $m = db_one($rs, PDO::FETCH_ASSOC);
    if (!$p) return gn_err('member_not_found', 'No such person on this league\'s roster.', 404);
    if (!empty($p['user_id'])) return gn_err('not_pending', 'Only someone who has not joined can be merged into a member. Two accounts cannot be merged here.', 409);
    if (!$m) return gn_err('into_not_found', 'The member to merge into is not on this league\'s roster.', 404);
    if (empty($m['user_id'])) return gn_err('into_pending', 'Merge into a member who has joined, not into another pending contact.', 409);
    if (!league_fold_pending_into($db, $pending_id, $into_id)) return gn_err('member_not_found', 'That row is gone.', 409);
    db_log_activity((int)$actor['id'], "merged pending member id=$pending_id into member id=$into_id (user #" . (int)$m['user_id'] . ") in league id=$league_id");
    $members = gn_league_members($db, $actor, $league_id);
    $into = null;
    foreach ($members['members'] ?? [] as $x) { if ($x['member_id'] === $into_id) { $into = $x; break; } }
    return gn_ok(['league_id' => $league_id, 'merged' => true, 'removed_member_id' => $pending_id, 'into_member_id' => $into_id, 'member' => $into]);
}

/**
 * Change someone on a league's roster (owner or manager). The fields follow
 * the Members grid: a member with an account has only the name the league
 * knows them by (known_as); a pending contact, someone added by contact who
 * has not joined, has name, email and phone. Only what is sent changes. The
 * Members grid saves through here too (leagues_dl.php update_member), so the
 * two cannot drift. Roles stay on the site.
 */
/**
 * Game notices for one of the league's owner or managers (issue 190): the
 * host's notices (RSVP replies, waves, comments, guests' text replies and
 * STOPs) and the event chat on every game in the league, without a place on
 * any guest list (event_offlist_hosts()). The owner switches it, per person.
 * Turned on, the person is told on their bell; a member who is no longer
 * owner or manager gets nothing from it (the role is read each time), and
 * becoming a member again clears it (leagues_dl.php update_member).
 */
function gn_league_game_notices_set(PDO $db, array $actor, int $league_id, int $member_id, bool $on): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner']);
    if (isset($l['ok'])) return $l;
    $rs = $db->prepare('SELECT lm.id, lm.user_id, lm.role, COALESCE(lm.game_notices, 0) AS game_notices, u.username
                        FROM league_members lm LEFT JOIN users u ON u.id = lm.user_id WHERE lm.id = ? AND lm.league_id = ?');
    $rs->execute([$member_id, $league_id]);
    $row = db_one($rs, PDO::FETCH_ASSOC);
    if (!$row) return gn_err('member_not_found', 'No such person on this league\'s roster.', 404);
    if (empty($row['user_id'])) return gn_err('not_joined', 'They have not joined yet: game notices are for the owner and managers.', 400);
    if (!in_array($row['role'], ['owner', 'manager'], true)) return gn_err('not_manager', 'Game notices are for the owner and managers. Make them a manager first.', 400);
    $was = (int)$row['game_notices'] === 1;
    if ($was !== $on) {
        $db->prepare('UPDATE league_members SET game_notices = ? WHERE id = ?')->execute([$on ? 1 : 0, $member_id]);
        db_log_activity((int)$actor['id'], 'turned ' . ($on ? 'on' : 'off') . " game notices for member id=$member_id in league id=$league_id");
        if ($on && (int)$row['user_id'] !== (int)$actor['id']) {
            $uid = (int)$row['user_id']; $lname = (string)$l['name'];
            $bq = $db->prepare('SELECT username FROM users WHERE id = ?');
            $bq->execute([(int)$actor['id']]);
            $by = (string)(db_val($bq) ?: 'The owner');
            $by = event_guest_name_text($by, league_names($db, $league_id), true);   // the league's name for them (issue 210)
            register_shutdown_function(function () use ($uid, $lname, $by, $league_id) {
                try {
                    require_once __DIR__ . '/../_notifications.php';
                    notify_user_direct(get_db(), $uid, 'league_game_notices', "Game notices for $lname",
                        "$by turned on game notices for you in $lname: you will get the host's notices (RSVP replies and comments) and be in the event chat for every game in the league, without taking a seat. You can mute RSVP replies in your Settings.",
                        '/league.php?id=' . $league_id, null, null, false);
                } catch (Throwable $e) { error_log("game notices notice: league $league_id: " . $e->getMessage()); }
            });
        }
    }
    return gn_ok(['league_id' => $league_id, 'member_id' => $member_id, 'game_notices' => $on, 'changed' => $was !== $on]);
}

function gn_league_member_update(PDO $db, array $actor, int $league_id, int $member_id, array $body): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    $rs = $db->prepare('SELECT * FROM league_members WHERE id = ? AND league_id = ?');
    $rs->execute([$member_id, $league_id]);
    $row = $rs->fetch(PDO::FETCH_ASSOC);
    $rs->closeCursor();
    if (!$row) return gn_err('member_not_found', 'No such person on this league\'s roster.', 404);
    $linked = !empty($row['user_id']);

    // Game notices (issue 190) are the owner's switch, on its own path.
    if (array_key_exists('game_notices', $body)) {
        if (!is_bool($body['game_notices'])) return gn_err('bad_field', '"game_notices" must be true or false.', 400);
        $g = gn_league_game_notices_set($db, $actor, $league_id, $member_id, $body['game_notices']);
        if (empty($g['ok'])) return $g;
        unset($body['game_notices']);
        if (!$body) {
            $members = gn_league_members($db, $actor, $league_id);
            foreach ($members['members'] ?? [] as $m) {
                if ($m['member_id'] === $member_id) return gn_ok(['league_id' => $league_id, 'member' => $m, 'changed' => true]);
            }
            return gn_ok(['league_id' => $league_id, 'member_id' => $member_id, 'changed' => true]);
        }
    }

    // A pending contact can carry a known-as name too (v1.58.0): a real name
    // for the invitation and the league's name for them, kept when they join.
    $allowed = $linked ? ['known_as'] : ['name', 'email', 'phone', 'known_as'];
    $bad = array_diff(array_keys($body), $allowed);
    if ($bad) {
        return gn_err('unknown_field', $linked
            ? 'For a member with an account only known_as can be changed; their own name, email and phone are theirs to change. Unknown field: ' . implode(', ', $bad) . '.'
            : 'For a pending contact name, email, phone and known_as can be changed. Unknown field: ' . implode(', ', $bad) . '.', 400);
    }
    if (!$body) return gn_err('nothing_to_change', 'Send at least one field to change.', 400);
    foreach ($body as $k => $v) {
        if ($v !== null && !is_string($v)) return gn_err('bad_field', "\"$k\" must be text, or null to clear it.", 400);
    }

    $knownSet = array_key_exists('known_as', $body);
    if ($knownSet) {
        // Seen by every member of the league, so it is a presentable name,
        // not a note: short, plain text, cleared when emptied. Checked here,
        // written after every other field has passed.
        $knownV = preg_replace('/[\x00-\x1F\x7F]/', '', trim((string)($body['known_as'] ?? '')));
        if (mb_strlen($knownV) > 60) return gn_err('bad_field', 'Keep the name to 60 characters.', 400);
        unset($body['known_as']);
    }
    if (!$linked && $body) {
        $set = [];
        if (array_key_exists('name', $body)) {
            $v = preg_replace('/[\x00-\x1F\x7F]/', '', trim((string)$body['name']));
            if ($v === '') return gn_err('bad_field', 'Name is required.', 400);
            if (mb_strlen($v) > 100) return gn_err('bad_field', 'Keep the name to 100 characters.', 400);
            $set['contact_name'] = $v;
        }
        if (array_key_exists('email', $body)) {
            $v = strtolower(trim((string)$body['email']));
            if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) return gn_err('bad_field', 'Invalid email.', 400);
            if ($v !== '') {
                $dup = $db->prepare('SELECT 1 FROM league_members WHERE league_id = ? AND user_id IS NULL AND LOWER(contact_email) = ? AND id <> ? LIMIT 1');
                $dup->execute([$league_id, $v, $member_id]);
                if (db_val($dup)) return gn_err('duplicate_contact', 'Another pending contact in this league already uses that email.', 409);
            }
            $set['contact_email'] = $v;
        }
        if (array_key_exists('phone', $body)) {
            $raw = trim((string)$body['phone']);
            $v = $raw !== '' ? normalize_phone($raw) : '';
            if (mb_strlen($v) > 40) return gn_err('bad_field', 'That is not a phone number.', 400);
            $set['contact_phone'] = $v;
        }
        $email = array_key_exists('contact_email', $set) ? $set['contact_email'] : (string)($row['contact_email'] ?? '');
        $phone = array_key_exists('contact_phone', $set) ? $set['contact_phone'] : (string)($row['contact_phone'] ?? '');
        if ($email === '' && $phone === '') return gn_err('bad_field', 'A pending contact must keep at least an email or a phone.', 400);
        foreach ($set as $col => $v) {   // $col is one of three fixed names above
            $db->prepare("UPDATE league_members SET $col = ? WHERE id = ?")->execute([$v !== '' ? $v : null, $member_id]);
        }
        db_log_activity((int)$actor['id'], 'updated pending contact id=' . $member_id . ' field=' . implode(',', array_keys($set)) . " in league id=$league_id");
    }
    if ($knownSet) {
        $db->prepare('UPDATE league_members SET known_as = ? WHERE id = ?')->execute([$knownV !== '' ? $knownV : null, $member_id]);
        db_log_activity((int)$actor['id'], "set known-as name for member id=$member_id in league id=$league_id");
    }

    $members = gn_league_members($db, $actor, $league_id);
    foreach ($members['members'] ?? [] as $m) {
        if ($m['member_id'] === $member_id) return gn_ok(['league_id' => $league_id, 'member' => $m, 'changed' => true]);
    }
    return gn_ok(['league_id' => $league_id, 'member_id' => $member_id, 'changed' => true]);
}

/**
 * Who a pending row's invitation goes to, and by what preference: the
 * account's own details for an invitation to an account, else what the
 * inviter typed (email if there is one, else a text).
 */
function gn_league_invite_recipient(PDO $db, array $row): array {
    $to = ['name' => (string)$row['contact_name'], 'email' => (string)($row['contact_email'] ?? ''), 'phone' => (string)($row['contact_phone'] ?? ''), 'pref' => !empty($row['contact_email']) ? 'email' : 'sms'];
    if (!empty($row['invited_user_id'])) {
        $au = $db->prepare('SELECT username, email, phone, preferred_contact FROM users WHERE id = ?');
        $au->execute([(int)$row['invited_user_id']]);
        if ($a = db_one($au, PDO::FETCH_ASSOC)) $to = ['name' => (string)$a['username'], 'email' => (string)($a['email'] ?? ''), 'phone' => (string)($a['phone'] ?? ''), 'pref' => (string)($a['preferred_contact'] ?? 'email')];
    }
    return $to;
}

/** Why a resend to this pending row would be skipped by a bulk resend, as [code, words]. */
const GN_LEAGUE_RESEND_SKIPS = [
    'recent'     => 'invited or sent a reminder in the last 24 hours',
    'stopped'    => 'replied STOP to texts and has no email',
    'no_contact' => 'no email or phone to reach them by',
];

/**
 * How a resend to this pending row would travel, by send_notification()'s
 * own rules (a number that replied STOP gets the email instead):
 * ['channel' => 'email'|'text'|'both'|'whatsapp'|null, 'skip' => null|code].
 * 'recent': invited or reminded less than 24 hours ago (invited_at,
 * last_resent_at; both UTC).
 */
function gn_league_invite_route(PDO $db, array $row): array {
    $last = max((string)($row['invited_at'] ?? ''), (string)($row['last_resent_at'] ?? ''));
    $to = gn_league_invite_recipient($db, $row);
    $email = $to['email']; $phone = $to['phone']; $pref = $to['pref'];
    $e = in_array($pref, ['email', 'both'], true) && $email !== '';
    $t = in_array($pref, ['sms', 'both'], true) && $phone !== '';
    $w = $pref === 'whatsapp' && $phone !== '';
    if ($t) {
        require_once __DIR__ . '/../sms.php';
        if (sms_optout_is_stopped($phone)) {
            if ($email === '') return ['to' => $to, 'channel' => null, 'skip' => 'stopped', 'last_sent' => $last !== '' ? $last : null];
            $t = false; $e = true;
        }
    }
    $channel = $w ? 'whatsapp' : ($e && $t ? 'both' : ($e ? 'email' : ($t ? 'text' : null)));
    $skip = $channel === null ? 'no_contact' : null;
    if ($skip === null && $last !== '' && strtotime($last . ' UTC') > time() - 86400) $skip = 'recent';
    return ['to' => $to, 'channel' => $channel, 'skip' => $skip, 'last_sent' => $last !== '' ? $last : null];
}

/**
 * Send a pending contact their invitation to join the league again, with a
 * fresh link (owner or manager). Shared with the Members grid's Resend, the
 * bulk resend and the API. $opts['due_only']: refuse (409 not_due) a row a
 * bulk resend would skip, so two screens resending at once cannot send
 * anyone two reminders. A single resend is not held back: the page asks
 * first when the last one was under a day ago.
 */
function gn_league_invite_resend(PDO $db, array $actor, int $league_id, int $member_id, array $opts = []): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    $rs = $db->prepare('SELECT * FROM league_members WHERE id = ? AND league_id = ?');
    $rs->execute([$member_id, $league_id]);
    $row = $rs->fetch(PDO::FETCH_ASSOC);
    $rs->closeCursor();
    if (!$row) return gn_err('member_not_found', 'No such person on this league\'s roster.', 404);
    if (!empty($row['user_id'])) return gn_err('already_member', 'They have already joined the league; there is no invitation to resend.', 409);

    $route = gn_league_invite_route($db, $row);
    if (!empty($opts['due_only']) && $route['skip'] !== null) {
        return gn_err('not_due', 'Not sent: ' . GN_LEAGUE_RESEND_SKIPS[$route['skip']] . '.', 409) + ['reason' => $route['skip'], 'name' => $route['to']['name']];
    }

    $token = bin2hex(random_bytes(16));
    $db->prepare('UPDATE league_members SET invite_token = ?, last_resent_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$token, (int)$row['id']]);

    $lname = (string)$l['name'];
    $inviteUrl = get_site_url() . '/league_invite.php?token=' . $token;
    if (get_setting('url_shortener_enabled') === '1') { $inviteUrl = shorten_url($inviteUrl); }
    $to = $route['to'];
    send_notification(
        $to['name'], $to['email'], $to['phone'], $to['pref'],
        'Reminder: invitation to join ' . $lname,
        'Reminder: you have been invited to join "' . $lname . '". Sign up: ' . $inviteUrl,
        '<p>Reminder: you have been invited to join the league <strong>' . htmlspecialchars($lname, ENT_QUOTES | ENT_SUBSTITUTE) . '</strong>.</p>'
        . '<p><a href="' . htmlspecialchars($inviteUrl, ENT_QUOTES | ENT_SUBSTITUTE) . '">Accept invite &amp; sign up</a></p>'
    );
    $deliveryErr = $GLOBALS['_last_notification_error'] ?? null;
    $db->prepare('UPDATE league_members SET last_resent_via = ? WHERE id = ?')->execute([$deliveryErr ? 'failed' : $route['channel'], (int)$row['id']]);

    db_log_activity((int)$actor['id'], "resent league invite (member id=$member_id, league id=$league_id)");
    return gn_ok(['league_id' => $league_id, 'member_id' => $member_id, 'name' => $to['name'], 'channel' => $route['channel'], 'sent' => true]
        + ($deliveryErr ? ['delivery_error' => (string)$deliveryErr] : []));
}

/**
 * Who a bulk resend would reach (owner or manager): every pending contact, or
 * only $member_ids. Sends nothing. 'send' lists each person and how it would
 * travel; 'skipped' each person left out and why (GN_LEAGUE_RESEND_SKIPS, or
 * not_pending for an id that is not a pending contact of this league).
 */
function gn_league_invite_resend_plan(PDO $db, array $actor, int $league_id, ?array $member_ids = null): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    $st = $db->prepare('SELECT * FROM league_members WHERE league_id = ? AND user_id IS NULL ORDER BY LOWER(contact_name), id');
    $st->execute([$league_id]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[(int)$r['id']] = $r;
    $want = $member_ids === null ? array_keys($rows) : array_values(array_unique(array_map('intval', $member_ids)));
    $send = []; $skipped = []; $counts = ['text' => 0, 'email' => 0, 'both' => 0, 'whatsapp' => 0];
    foreach ($want as $id) {
        if (!isset($rows[$id])) { $skipped[] = ['member_id' => $id, 'name' => null, 'reason' => 'not_pending', 'why' => 'not someone waiting to join this league']; continue; }
        $route = gn_league_invite_route($db, $rows[$id]);
        $name = $route['to']['name'];
        if ($route['skip'] !== null) {
            $skipped[] = ['member_id' => $id, 'name' => $name, 'reason' => $route['skip'], 'why' => GN_LEAGUE_RESEND_SKIPS[$route['skip']]]
                       + ($route['skip'] === 'recent' ? ['last_sent' => gn_iso($route['last_sent'])] : []);
            continue;
        }
        $send[] = ['member_id' => $id, 'name' => $name, 'channel' => $route['channel']];
        $counts[$route['channel']]++;
    }
    return gn_ok(['league_id' => $league_id, 'league' => (string)$l['name'], 'send' => $send, 'skipped' => $skipped, 'counts' => $counts]);
}

/** "9 by text, 3 by email" from a plan's counts. */
function gn_league_resend_counts_text(array $c): string {
    $parts = [];
    foreach (['text' => 'by text', 'email' => 'by email', 'both' => 'by email and text', 'whatsapp' => 'by WhatsApp'] as $k => $w) if (!empty($c[$k])) $parts[] = $c[$k] . ' ' . $w;
    return implode(', ', $parts);
}

/**
 * Resend the invitation to every pending contact, or to $args['member_ids'],
 * leaving out anyone gn_league_invite_resend_plan() skips (API and connector).
 * Needs a one-time confirm code (gn_confirm()): the first call sends nothing
 * and says who would get it. Each send is gn_league_invite_resend(), so each
 * person gets a fresh link and the activity log a row.
 */
function gn_league_invite_resend_many(PDO $db, array $actor, int $league_id, array $args = []): array {
    $ids = null;
    if (array_key_exists('member_ids', $args) && $args['member_ids'] !== null) {
        if (!is_array($args['member_ids']) || !$args['member_ids']) return gn_err('bad_field', 'member_ids must be a list of member ids, or left out for everyone pending.', 400);
        $ids = array_map('intval', $args['member_ids']);
    }
    $plan = gn_league_invite_resend_plan($db, $actor, $league_id, $ids);
    if (empty($plan['ok'])) return $plan;
    if (!$plan['send']) {
        return gn_ok(['league_id' => $league_id, 'sent' => [], 'skipped' => $plan['skipped'], 'failed' => [],
                      'message' => 'Nobody to send to' . ($plan['skipped'] ? ': everyone was skipped.' : ': nobody is waiting to join.')]);
    }
    $sendIds = array_column($plan['send'], 'member_id');
    sort($sendIds);
    $names = array_column($plan['send'], 'name');
    $preview = 'This sends the invitation to join "' . $plan['league'] . '" again to ' . count($names) . (count($names) === 1 ? ' person' : ' people')
             . ' (' . gn_league_resend_counts_text($plan['counts']) . '): ' . implode(', ', $names) . '.'
             . ($plan['skipped'] ? ' Skipped: ' . implode('; ', array_map(fn($k) => ($k['name'] ?? ('member ' . $k['member_id'])) . ' (' . $k['why'] . ')', $plan['skipped'])) . '.' : '');
    if ($e = gn_confirm($db, $actor, 'resend_league_invites', 'league:' . $league_id . ':' . hash('sha256', implode(',', $sendIds)), $args['confirm'] ?? null, $preview)) {
        return $e + ['would_send' => $plan['send'], 'skipped' => $plan['skipped']];
    }
    @set_time_limit(300);
    $sent = []; $skipped = $plan['skipped']; $failed = [];
    foreach ($plan['send'] as $p) {
        $r = gn_league_invite_resend($db, $actor, $league_id, (int)$p['member_id'], ['due_only' => true]);
        if (!empty($r['ok']) && empty($r['delivery_error'])) $sent[] = ['member_id' => $p['member_id'], 'name' => $r['name'], 'channel' => $r['channel']];
        elseif (!empty($r['ok'])) $failed[] = ['member_id' => $p['member_id'], 'name' => $r['name'], 'error' => $r['delivery_error']];
        elseif (($r['code'] ?? '') === 'not_due') $skipped[] = ['member_id' => $p['member_id'], 'name' => $p['name'], 'reason' => $r['reason'], 'why' => GN_LEAGUE_RESEND_SKIPS[$r['reason']]];
        else $failed[] = ['member_id' => $p['member_id'], 'name' => $p['name'], 'error' => (string)($r['message'] ?? 'failed')];
    }
    return gn_ok(['league_id' => $league_id, 'sent' => $sent, 'skipped' => $skipped, 'failed' => $failed]);
}

/** Add a season: a named date window for standings (owner or manager). */
function gn_season_add(PDO $db, array $actor, int $league_id, array $body): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    $bad = array_diff(array_keys($body), ['name', 'start_date', 'end_date']);
    if ($bad) return gn_err('unknown_field', 'Unknown field: ' . implode(', ', $bad) . '.', 400);
    $name = trim((string)($body['name'] ?? '')); $sd = (string)($body['start_date'] ?? ''); $ed = (string)($body['end_date'] ?? '');
    $isDate = fn(string $v) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && ($d = DateTime::createFromFormat('!Y-m-d', $v)) && $d->format('Y-m-d') === $v;
    if ($name === '' || mb_strlen($name) > 60 || !$isDate($sd) || !$isDate($ed) || $ed < $sd) {
        return gn_err('bad_field', 'Season needs a name and a valid start/end date (end after start).', 400);
    }
    $db->prepare('INSERT INTO league_seasons (league_id, name, start_date, end_date, created_by) VALUES (?, ?, ?, ?, ?)')
       ->execute([$league_id, $name, $sd, $ed, (int)$actor['id']]);
    $sid = (int)$db->lastInsertId();
    db_log_activity((int)$actor['id'], "added season '$name' ($sd to $ed) to league id=$league_id");
    return gn_ok(['league_id' => $league_id, 'season' => ['id' => $sid, 'name' => $name, 'start_date' => $sd, 'end_date' => $ed]]);
}

/** Remove a season. Games and results are untouched; only the named window goes. */
function gn_season_delete(PDO $db, array $actor, int $league_id, int $season_id): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    $st = $db->prepare('SELECT name FROM league_seasons WHERE id = ? AND league_id = ?');
    $st->execute([$season_id, $league_id]);
    $name = $st->fetchColumn();
    $st->closeCursor();
    if ($name === false) return gn_err('season_not_found', 'No such season in this league.', 404);
    $db->prepare('DELETE FROM league_seasons WHERE id = ? AND league_id = ?')->execute([$season_id, $league_id]);
    db_log_activity((int)$actor['id'], "deleted season id=$season_id from league id=$league_id");
    return gn_ok(['league_id' => $league_id, 'season_id' => $season_id, 'name' => (string)$name, 'deleted' => true]);
}

/** People waiting for an answer on a request to join (owner or manager). */
function gn_join_requests_list(PDO $db, array $actor, int $league_id): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    $st = $db->prepare("SELECT r.id, r.user_id, r.message, r.requested_at, r.referred_by, u.username,
                               COALESCE(NULLIF(rm.known_as, ''), ru.username) AS referrer
                        FROM league_join_requests r JOIN users u ON u.id = r.user_id
                        LEFT JOIN users ru ON ru.id = r.referred_by
                        LEFT JOIN league_members rm ON rm.league_id = r.league_id AND rm.user_id = r.referred_by
                        WHERE r.league_id = ? AND r.status = 'pending' ORDER BY r.requested_at, r.id");
    $st->execute([$league_id]);
    $out = array_map(fn($r) => ['request_id' => (int)$r['id'], 'user_id' => (int)$r['user_id'], 'name' => (string)$r['username'],
        'message' => (string)($r['message'] ?? ''), 'requested_at' => gn_iso($r['requested_at']),
        // Who brought them in with their own invite link (issue 150), or null.
        'invited_by' => !empty($r['referred_by']) && $r['referrer'] !== null ? ['user_id' => (int)$r['referred_by'], 'name' => (string)$r['referrer']] : null],
        $st->fetchAll(PDO::FETCH_ASSOC));
    return gn_ok(['league_id' => $league_id, 'count' => count($out), 'requests' => $out]);
}

/** Approve or decline a request to join. The person is told either way. */
function gn_join_request_decide(PDO $db, array $actor, int $request_id, bool $approve, ?int $league_id = null): array {
    $r = $db->prepare('SELECT * FROM league_join_requests WHERE id = ?');
    $r->execute([$request_id]);
    $req = $r->fetch(PDO::FETCH_ASSOC);
    $r->closeCursor();
    // A request in a league the actor cannot see is "not found", as is one
    // addressed through the wrong league.
    if (!$req || ($league_id !== null && (int)$req['league_id'] !== $league_id) || gn_league_standing($actor, (int)$req['league_id']) === null) {
        return gn_err('request_not_found', 'No such request.', 404);
    }
    $lid = (int)$req['league_id']; $target = (int)$req['user_id'];
    $l = gn_league_guard($db, $actor, $lid, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    // Either answer is sent to the person who asked (v1.36.0: needs the messages scope).
    if ($e = gn_needs_messages($actor, 'Deciding a join request')) return $e;
    if ($req['status'] !== 'pending') return gn_err('already_decided', 'That request was already answered.', 409);

    $status = $approve ? 'approved' : 'denied';
    $db->exec('BEGIN IMMEDIATE');
    try {
        // Clear any earlier approved/denied row for this person so the
        // UNIQUE(league_id, user_id, status) constraint lets the pending row flip.
        $db->prepare('DELETE FROM league_join_requests WHERE league_id = ? AND user_id = ? AND status = ? AND id <> ?')
           ->execute([$lid, $target, $status, $request_id]);
        $db->prepare('UPDATE league_join_requests SET status = ?, decided_at = CURRENT_TIMESTAMP, decided_by = ? WHERE id = ?')
           ->execute([$status, (int)$actor['id'], $request_id]);
        if ($approve) {
            $db->prepare("INSERT OR IGNORE INTO league_members (league_id, user_id, role, referred_by) VALUES (?, ?, 'member', ?)")
               ->execute([$lid, $target, (int)($req['referred_by'] ?? 0) ?: null]);
            league_fold_pending($db, $target, $lid);   // a row the host added for them (v1.53.1)
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }

    $lname = (string)$l['name'];
    $u = $db->prepare('SELECT username, email, phone, preferred_contact FROM users WHERE id = ?');
    $u->execute([$target]);
    if ($who = db_one($u, PDO::FETCH_ASSOC)) {
        if ($approve) {
            $lurl = get_site_url() . '/league.php?id=' . $lid;
            if (get_setting('url_shortener_enabled') === '1') $lurl = shorten_url($lurl);
            [$subj, $sms, $html] = ['You joined ' . $lname, 'Your request to join "' . $lname . '" was approved. View: ' . $lurl,
                '<p>Your request to join <strong>' . htmlspecialchars($lname) . '</strong> was approved. <a href="' . htmlspecialchars($lurl) . '">View league</a></p>'];
        } else {
            [$subj, $sms, $html] = ['Request declined — ' . $lname, 'Your request to join "' . $lname . '" was declined.',
                '<p>Your request to join <strong>' . htmlspecialchars($lname) . '</strong> was declined.</p>'];
        }
        send_notification((string)($who['username'] ?? ''), (string)($who['email'] ?? ''), (string)($who['phone'] ?? ''), (string)($who['preferred_contact'] ?? 'email'), $subj, $sms, $html);
    }
    // A request that came through a member's own link: that member hears that
    // their person is in (issue 150), by the league's join-notice switch.
    if ($approve && (int)($req['referred_by'] ?? 0) > 0) league_tell_joined($db, $lid, $target, 'ref_approved', (int)$req['referred_by']);
    db_log_activity((int)$actor['id'], "$status join request id=$request_id (league id=$lid, user #$target)");
    return gn_ok(['league_id' => $lid, 'request_id' => $request_id, 'name' => (string)($who['username'] ?? ''), 'status' => $status]);
}

/** A league's posts, newest first, pinned ones on top (members). $args: limit (default 20, at most 50), offset. */
function gn_league_posts(PDO $db, array $actor, int $league_id, array $args = []): array {
    $l = gn_league_guard($db, $actor, $league_id);
    if (isset($l['ok'])) return $l;
    $limit = max(1, min(50, (int)($args['limit'] ?? 20))); $offset = max(0, (int)($args['offset'] ?? 0));
    $st = $db->prepare("SELECT p.id, p.title, p.content, p.pinned, p.created_at, p.notified_at, p.notified_count, u.username AS author
                        FROM posts p LEFT JOIN users u ON u.id = p.author_id
                        WHERE p.league_id = ? AND p.hidden = 0 AND p.is_rules_post = 0 AND p.created_at <= CURRENT_TIMESTAMP
                        ORDER BY p.pinned DESC, p.created_at DESC, p.id DESC LIMIT $limit OFFSET $offset");
    $st->execute([$league_id]);
    $out = array_map('gn_post_shape', $st->fetchAll(PDO::FETCH_ASSOC));
    return gn_ok(['league_id' => $league_id, 'count' => count($out), 'limit' => $limit, 'offset' => $offset, 'posts' => $out]);
}

function gn_post_shape(array $p): array {
    return ['id' => (int)$p['id'], 'title' => (string)$p['title'],
            'text' => trim(html_entity_decode(strip_tags(preg_replace(['#<br\s*/?>\r?\n?#i', '#</(p|div|li|h[1-6])>\s*#i'], "\n", (string)$p['content'])), ENT_QUOTES | ENT_HTML5)),
            'html' => (string)$p['content'], 'pinned' => (int)($p['pinned'] ?? 0) === 1,
            'author' => $p['author'] ?? null, 'posted_at' => gn_iso($p['created_at'] ?? null),
            'sent_to_members' => empty($p['notified_at']) ? null : ['at' => gn_iso($p['notified_at']), 'count' => (int)($p['notified_count'] ?? 0)]];
}

/**
 * Post to a league (owner or manager). $body: title, body (text or simple
 * HTML), notify (optional, true: also send it to the members by email or text,
 * gn_league_post_notify(); needs the messages scope, and from the API or a
 * connected app a confirm code, asked for before anything is posted). Without
 * notify nobody is told; it appears in the league's feed.
 */
function gn_league_post_create(PDO $db, array $actor, int $league_id, array $body): array {
    $l = gn_league_guard($db, $actor, $league_id);
    if (isset($l['ok'])) return $l;
    if (!user_can_author_league_post($db, $league_id, (int)$actor['id'], (bool)$actor['is_admin'])) {
        return gn_err('not_league_manager', 'Only the league\'s owner or a manager can post.', 403);
    }
    $bad = array_diff(array_keys($body), ['title', 'body', 'notify', 'confirm', 'rules']);
    if ($bad) return gn_err('unknown_field', 'Unknown field: ' . implode(', ', $bad) . '.', 400);
    $title = trim((string)($body['title'] ?? '')); $raw = (string)($body['body'] ?? '');
    if ($title === '' || mb_strlen($title) > 200) return gn_err('bad_field', 'A title of up to 200 characters is required.', 400);
    $clean = sanitize_html($raw);
    if (trim(strip_tags($clean)) === '') return gn_err('bad_field', 'A post needs some text.', 400);
    $notify = !empty($body['notify']) && $body['notify'] !== 'false' && $body['notify'] !== '0';
    $rules  = !empty($body['rules']) && $body['rules'] !== 'false' && $body['rules'] !== '0';
    if ($rules && $notify) return gn_err('rules_post', 'The league rules are not sent out as a post. Leave out notify.', 409);
    if ($notify) {
        // Everything that could stop the send is checked before the post is
        // made, so a refusal leaves nothing half done.
        $aud = gn_league_post_audience($db, $league_id, (int)$actor['id']);
        if ($e = gn_league_post_notify_check($db, $actor, $aud)) return $e;
        if ($e = gn_confirm($db, $actor, 'notify_league_post', 'league:' . $league_id . ':new:' . hash('sha256', $title . "\0" . $clean), $body['confirm'] ?? null,
                gn_league_post_notify_preview($title, (string)$l['name'], $aud))) return $e;
    }
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare('INSERT INTO posts (title, content, league_id, author_id, pinned, hidden, is_rules_post, created_at) VALUES (?, ?, ?, ?, 0, 0, 0, CURRENT_TIMESTAMP)')
           ->execute([$title, $clean, $league_id, (int)$actor['id']]);
        $pid = (int)$db->lastInsertId();
        $was = $rules ? league_post_set_rules($db, $league_id, $pid, true) : null;
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    db_log_activity((int)$actor['id'], "created league post id=$pid league=$league_id" . ($rules ? ' as the league rules' . ($was ? ' (replacing post id=' . (int)$was['id'] . ')' : '') : ''));
    $out = ['league_id' => $league_id, 'post_id' => $pid, 'title' => $title,
            'url' => rtrim(get_site_url(), '/') . '/league.php?id=' . $league_id . '&tab=' . ($rules ? 'rules' : 'posts')];
    if ($rules) {
        $out['rules'] = true;
        if ($was) $out['replaced_rules'] = ['post_id' => (int)$was['id'], 'title' => (string)$was['title']];
    }
    if ($notify) {
        $n = gn_league_post_notify($db, $actor, $league_id, $pid, [], true);
        if (!empty($n['ok'])) $out['notified'] = ['sent_to' => $n['sent_to'], 'accounts' => $n['accounts'], 'pending' => $n['pending'], 'unreachable' => $n['unreachable']];
        else $out['notify_error'] = (string)($n['message'] ?? 'The members were not told.');
    }
    return gn_ok($out);
}

/**
 * Make a post in the league's feed its rules, or with $post_id 0 have no
 * rules post (owner or manager; issue 160). A league has one rules post, so
 * setting one takes the flag off the one before, which goes back to the
 * feed. The rules post is not in list_league_posts; get_league names it.
 */
function gn_league_rules_set(PDO $db, array $actor, int $league_id, int $post_id): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    $cur = $db->prepare('SELECT id, title FROM posts WHERE league_id = ? AND is_rules_post = 1');
    $cur->execute([$league_id]);
    $now = db_one($cur, PDO::FETCH_ASSOC);
    if ($post_id <= 0) {
        if (!$now) return gn_ok(['league_id' => $league_id, 'rules' => null, 'changed' => false]);
        league_post_set_rules($db, $league_id, (int)$now['id'], false);
        db_log_activity((int)$actor['id'], 'cleared rules flag post id=' . (int)$now['id']);
        return gn_ok(['league_id' => $league_id, 'rules' => null, 'changed' => true,
                      'was' => ['post_id' => (int)$now['id'], 'title' => (string)$now['title']]]);
    }
    $ps = $db->prepare('SELECT id, title, hidden FROM posts WHERE id = ? AND league_id = ?');
    $ps->execute([$post_id, $league_id]);
    $post = db_one($ps, PDO::FETCH_ASSOC);
    if (!$post) return gn_err('post_not_found', 'No such post in this league.', 404);
    if ((int)$post['hidden'] === 1) return gn_err('post_hidden', 'This post is hidden. Show it again before making it the rules.', 409);
    $rules = ['post_id' => $post_id, 'title' => (string)$post['title']];
    if ($now && (int)$now['id'] === $post_id) return gn_ok(['league_id' => $league_id, 'rules' => $rules, 'changed' => false]);
    league_post_set_rules($db, $league_id, $post_id, true);
    db_log_activity((int)$actor['id'], "set rules post id=$post_id league=$league_id" . ($now ? ' (replacing post id=' . (int)$now['id'] . ')' : ''));
    $out = ['league_id' => $league_id, 'rules' => $rules, 'changed' => true];
    if ($now) $out['was'] = ['post_id' => (int)$now['id'], 'title' => (string)$now['title']];
    return gn_ok($out);
}

/**
 * Who a post sent to a league's members reaches (issue 174): every member
 * with an account but the person sending it, and every pending contact
 * (added, not joined yet) the site has a way to reach, by
 * gn_league_invite_route()'s rules (a number that replied STOP and no email,
 * or no email or phone, cannot be reached). Rows: member_id, user_id.
 */
function gn_league_post_audience(PDO $db, int $league_id, int $sender_id): array {
    $st = $db->prepare('SELECT * FROM league_members WHERE league_id = ? ORDER BY id');
    $st->execute([$league_id]);
    $rows = []; $accounts = 0; $pending = 0; $unreachable = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['user_id'] !== null) {
            if ((int)$r['user_id'] === $sender_id) continue;
            $rows[] = ['member_id' => (int)$r['id'], 'user_id' => (int)$r['user_id']];
            $accounts++;
            continue;
        }
        $route = gn_league_invite_route($db, $r);
        if ($route['channel'] === null) { $unreachable++; continue; }
        $rows[] = ['member_id' => (int)$r['id'], 'user_id' => null];
        $pending++;
    }
    return ['rows' => $rows, 'accounts' => $accounts, 'pending' => $pending, 'unreachable' => $unreachable];
}

/** What sending a post would do, in words (the confirm code's preview). */
function gn_league_post_notify_preview(string $title, string $league, array $aud): string {
    $n = count($aud['rows']);
    return 'This sends "' . $title . '" to ' . $n . ' member' . ($n === 1 ? '' : 's') . ' of ' . $league . ' by email or text, at once'
        . ($aud['pending'] > 0 ? ', including ' . $aud['pending'] . ' who ' . ($aud['pending'] === 1 ? 'has' : 'have') . ' not joined yet (they get a link that opens the post without signing in, so the post gets a public link)' : '')
        . '. It can be sent only once.';
}

/** A failure when a post cannot be sent to this audience now, else null: the messages scope, the site's switch, nobody to tell, the host's sending limits. */
function gn_league_post_notify_check(PDO $db, array $actor, array $aud): ?array {
    require_once __DIR__ . '/messages.php';
    if ($e = gn_needs_messages($actor, 'Telling the members about a post')) return $e;
    if ($e = gn_notifications_off()) return $e;
    if (!$aud['rows']) return gn_err('nobody_to_tell', 'There is nobody in this league to tell yet.', 409);
    return gn_host_message_limit($db, 0, (int)$actor['id'], count($aud['rows']));
}

/**
 * Send a league post to the members by email or text (owner or manager),
 * once (issue 174). Each person is queued in league_post_sends and sent in
 * the background (league_post_drain()); a member with an account also gets
 * the bell notice, and one who turned League news off gets only that. A
 * pending contact gets the post's public link, made here if it has none.
 * Counts as one send against the host's limits. $confirmed: the caller has
 * already had the confirm code (gn_league_post_create()).
 */
function gn_league_post_notify(PDO $db, array $actor, int $league_id, int $post_id, array $args = [], bool $confirmed = false): array {
    $l = gn_league_guard($db, $actor, $league_id, ['owner', 'manager']);
    if (isset($l['ok'])) return $l;
    $ps = $db->prepare('SELECT id, title, hidden, is_rules_post, notified_at, share_token FROM posts WHERE id = ? AND league_id = ?');
    $ps->execute([$post_id, $league_id]);
    $post = db_one($ps, PDO::FETCH_ASSOC);
    if (!$post) return gn_err('post_not_found', 'No such post in this league.', 404);
    if ((int)$post['is_rules_post'] === 1) return gn_err('rules_post', 'The league rules are not sent out as a post.', 409);
    if ((int)$post['hidden'] === 1) return gn_err('post_hidden', 'This post is hidden. Show it again before sending it to the members.', 409);
    if (!empty($post['notified_at'])) return gn_err('already_sent', 'This post has already been sent to the members.', 409);
    $aud = gn_league_post_audience($db, $league_id, (int)$actor['id']);
    if ($e = gn_league_post_notify_check($db, $actor, $aud)) return $e;
    if (!$confirmed && ($e = gn_confirm($db, $actor, 'notify_league_post', 'post:' . $post_id, $args['confirm'] ?? null,
            gn_league_post_notify_preview((string)$post['title'], (string)$l['name'], $aud)))) return $e;

    $n = count($aud['rows']);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $u = $db->prepare('UPDATE posts SET notified_at = CURRENT_TIMESTAMP, notified_by = ?, notified_count = ? WHERE id = ? AND notified_at IS NULL');
        $u->execute([(int)$actor['id'], $n, $post_id]);
        if ($u->rowCount() !== 1) { $db->rollBack(); return gn_err('already_sent', 'This post has already been sent to the members.', 409); }
        if ($aud['pending'] > 0 && empty($post['share_token'])) {
            $db->prepare('UPDATE posts SET share_token = ? WHERE id = ?')->execute([bin2hex(random_bytes(16)), $post_id]);
        }
        $db->prepare('INSERT INTO host_sends (event_id, user_id, kind, recipients) VALUES (0, ?, ?, ?)')->execute([(int)$actor['id'], 'league_post', $n]);
        $hs = (int)$db->lastInsertId();
        $ins = $db->prepare('INSERT OR IGNORE INTO league_post_sends (post_id, league_member_id, user_id, host_send_id) VALUES (?, ?, ?, ?)');
        foreach ($aud['rows'] as $r) $ins->execute([$post_id, $r['member_id'], $r['user_id'], $hs]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    db_log_activity((int)$actor['id'], "sent league post id=$post_id to $n member(s) (league id=$league_id)");
    drain_queue_async();
    return gn_ok(['league_id' => $league_id, 'post_id' => $post_id, 'sent_to' => $n,
                  'accounts' => $aud['accounts'], 'pending' => $aud['pending'], 'unreachable' => $aud['unreachable']]);
}
