<?php
/**
 * Service layer: groups of people.
 *
 * A group is a named set of people a host adds to a guest list in one go
 * ("Regulars", "Backups"). It belongs to one host, and then its people are
 * that host's contacts; or to one league, and then its people are that
 * league's members, with or without an account. A league's groups are for
 * its owner and managers only.
 *
 * A group's name is the host's own label. It is never shown to a guest or to
 * a plain league member, and adding a group to an event copies its people at
 * that moment: later changes to the group do not touch the event.
 *
 * The contacts page, the league page, the event editor, the personal API and
 * the MCP tools all read and write groups through the functions here.
 */

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/contacts.php';

const GN_GROUP_NAME_MAX   = 40;
const GN_GROUPS_PER_OWNER = 50;     // groups one host, or one league, can keep
const GN_GROUP_PEOPLE_MAX = 500;    // people in one group

/** May the actor keep groups for this league: its owner, a manager, or a site admin. */
function gn_group_league_ok(array $actor, int $league_id): bool {
    // The same people league.php lets manage the roster: the owner, a manager,
    // or a site admin whatever their own role in the league (an admin who is
    // also an ordinary member has the standing 'member').
    return !empty($actor['is_admin']) || in_array(gn_league_standing($actor, $league_id), ['owner', 'manager'], true);
}

/**
 * A group the actor may use and change, as stored (with league_name), or a
 * failure (test with isset($g['ok'])). Somebody else's group is "no such
 * group": an id is not a way to learn that a group exists.
 */
function gn_group_guard(PDO $db, array $actor, int $gid): array {
    $st = $db->prepare('SELECT g.*, l.name AS league_name FROM people_groups g LEFT JOIN leagues l ON l.id = g.league_id WHERE g.id = ?');
    $st->execute([$gid]);
    $g = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $st->closeCursor();
    if ($g) {
        $mine = $g['league_id'] !== null ? gn_group_league_ok($actor, (int)$g['league_id'])
                                         : (int)$g['owner_user_id'] === (int)$actor['id'];
        if ($mine) return $g;
    }
    return gn_err('group_not_found', 'No such group.', 404);
}

/**
 * The people in a group, by name. A host's own group gives contacts in the
 * shape gn_contact_shape() returns (plus contact_id); a league's group gives
 * members: member_id, name, known_as, has_account, user_id, and the typed-in
 * email and phone of a member who has not signed up yet.
 */
function gn_group_people(PDO $db, array $actor, array $g): array {
    $gid = (int)$g['id'];
    if ($g['league_id'] !== null) {
        $q = $db->prepare("SELECT lm.id, lm.user_id, u.username, lm.known_as, lm.contact_name, lm.contact_email, lm.contact_phone
                           FROM people_group_members pm
                           JOIN league_members lm ON lm.id = pm.league_member_id
                           LEFT JOIN users u ON u.id = lm.user_id
                           WHERE pm.group_id = ? AND lm.league_id = ?
                           ORDER BY LOWER(COALESCE(u.username, lm.contact_name, ''))");
        $q->execute([$gid, (int)$g['league_id']]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $acct = $r['user_id'] !== null && $r['username'] !== null;
            $out[] = [
                'member_id'   => (int)$r['id'],
                'name'        => (string)($acct ? $r['username'] : $r['contact_name']),
                'known_as'    => $acct && (string)$r['known_as'] !== '' ? (string)$r['known_as'] : null,
                'has_account' => $acct,
                'user_id'     => $acct ? (int)$r['user_id'] : null,
                'email'       => $acct ? null : ($r['contact_email'] ?: null),
                'phone'       => $acct ? null : ($r['contact_phone'] ?: null),
            ];
        }
        return $out;
    }
    $q = $db->prepare('SELECT c.*, u.username AS linked_username
                       FROM people_group_members pm
                       JOIN user_contacts c ON c.id = pm.contact_id
                       LEFT JOIN users u ON u.id = c.linked_user_id
                       WHERE pm.group_id = ? AND c.owner_user_id = ?
                       ORDER BY LOWER(c.contact_name)');
    $q->execute([$gid, (int)$g['owner_user_id']]);
    $known = gn_known_user_ids($db, (int)$actor['id']);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $s = gn_contact_shape($c, $known);
        $out[] = ['contact_id' => $s['id']] + array_diff_key($s, ['id' => 1, 'notes' => 1, 'invite_via' => 1]);
    }
    return $out;
}

/**
 * The group's people as guests for an event: [[name, email, phone, role], ...],
 * the form gn_guests_resolve() returns. Someone with an account goes by the
 * account (no address is copied onto the invite); anyone else by the name,
 * email and phone the host typed.
 */
function gn_group_guest_rows(PDO $db, array $g): array {
    $gid = (int)$g['id'];
    if ($g['league_id'] !== null) {
        $q = $db->prepare("SELECT u.username, lm.contact_name AS name, lm.contact_email AS email, lm.contact_phone AS phone
                           FROM people_group_members pm
                           JOIN league_members lm ON lm.id = pm.league_member_id
                           LEFT JOIN users u ON u.id = lm.user_id
                           WHERE pm.group_id = ? AND lm.league_id = ?
                           ORDER BY LOWER(COALESCE(u.username, lm.contact_name, ''))");
        $q->execute([$gid, (int)$g['league_id']]);
    } else {
        $q = $db->prepare("SELECT u.username, c.contact_name AS name, c.contact_email AS email, c.contact_phone AS phone
                           FROM people_group_members pm
                           JOIN user_contacts c ON c.id = pm.contact_id
                           LEFT JOIN users u ON u.id = c.linked_user_id
                           WHERE pm.group_id = ? AND c.owner_user_id = ?
                           ORDER BY LOWER(c.contact_name)");
        $q->execute([$gid, (int)$g['owner_user_id']]);
    }
    $rows = []; $seen = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $acct = (string)($r['username'] ?? '') !== '';
        $name = trim((string)($acct ? $r['username'] : $r['name']));
        if ($name === '' || isset($seen[strtolower($name)])) continue;
        $seen[strtolower($name)] = true;
        $rows[] = [$name, $acct ? '' : (string)($r['email'] ?? ''), $acct ? '' : (string)($r['phone'] ?? ''), 'invitee'];
    }
    return $rows;
}

/** How a group is told: id, name, whose it is, how many people, and the people when $people is given. */
function gn_group_shape(array $g, int $count, ?array $people = null): array {
    $league = $g['league_id'] !== null;
    $out = [
        'id'          => (int)$g['id'],
        'name'        => (string)$g['name'],
        'scope'       => $league ? 'league' : 'contacts',
        'league_id'   => $league ? (int)$g['league_id'] : null,
        'league_name' => $league ? (string)($g['league_name'] ?? '') : null,
        'count'       => $count,
    ];
    if ($people !== null) $out['people'] = $people;
    return $out;
}

/**
 * Groups the actor can use. $args:
 *   league_id  that league's groups (its owner and managers only);
 *   all        true: the actor's own groups and those of every league they run;
 *   people     true: each group comes with its people.
 * With neither league_id nor all: the actor's own groups.
 */
function gn_groups_list(PDO $db, array $actor, array $args = []): array {
    $uid = (int)$actor['id'];
    $where = []; $params = [];
    if (isset($args['league_id'])) {
        $lid = (int)$args['league_id'];
        $lg = $db->prepare('SELECT 1 FROM leagues WHERE id = ?');
        $lg->execute([$lid]);
        if (!db_val($lg) || gn_league_standing($actor, $lid) === null) return gn_err('league_not_found', 'No such league.', 404);
        if (!gn_group_league_ok($actor, $lid)) return gn_err('forbidden', "Only a league's owner and managers keep its groups.", 403);
        $where[] = 'g.league_id = ?'; $params[] = $lid;
    } else {
        $where[] = 'g.owner_user_id = ?'; $params[] = $uid;
        if (!empty($args['all'])) {
            $where[] = "g.league_id IN (SELECT league_id FROM league_members WHERE user_id = ? AND role IN ('owner', 'manager'))";
            $params[] = $uid;
        }
    }
    // A count of the people who are still there: a contact or a member that was
    // deleted is gone from the group by the cascade, so the join only guards
    // against a row of another owner or league.
    $st = $db->prepare("SELECT g.*, l.name AS league_name,
                               (SELECT COUNT(*) FROM people_group_members pm
                                 LEFT JOIN user_contacts c   ON c.id  = pm.contact_id
                                 LEFT JOIN league_members lm ON lm.id = pm.league_member_id
                                WHERE pm.group_id = g.id
                                  AND ((g.league_id IS NULL AND c.owner_user_id = g.owner_user_id)
                                    OR (g.league_id IS NOT NULL AND lm.league_id = g.league_id))) AS n
                        FROM people_groups g LEFT JOIN leagues l ON l.id = g.league_id
                        WHERE " . implode(' OR ', $where) . "
                        ORDER BY (g.league_id IS NOT NULL), LOWER(COALESCE(l.name, '')), g.sort_order, LOWER(g.name), g.id");
    $st->execute($params);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $out[] = gn_group_shape($g, (int)$g['n'], !empty($args['people']) ? gn_group_people($db, $actor, $g) : null);
    }
    return gn_ok(['count' => count($out), 'groups' => $out]);
}

/** One group with its people. */
function gn_group_get(PDO $db, array $actor, int $gid): array {
    $g = gn_group_guard($db, $actor, $gid);
    if (isset($g['ok'])) return $g;
    $people = gn_group_people($db, $actor, $g);
    return gn_ok(['group' => gn_group_shape($g, count($people), $people)]);
}

/** A list of whole-number ids from a request field, or null when it is not one. */
function gn_group_id_list($v): ?array {
    if (!is_array($v) || !array_is_list($v)) return null;
    $out = [];
    foreach ($v as $x) {
        if (is_int($x)) $n = $x;
        elseif (is_string($x) && ctype_digit($x)) $n = (int)$x;
        else return null;
        if ($n <= 0) return null;
        $out[$n] = true;
    }
    return array_keys($out);
}

/** Which of $ids are people this group can hold: the owner's contacts, or members of its league. */
function gn_group_valid_ids(PDO $db, array $g, array $ids): array {
    if (!$ids) return [];
    $ok = [];
    foreach (array_chunk($ids, 400) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        if ($g['league_id'] !== null) {
            $q = $db->prepare("SELECT id FROM league_members WHERE league_id = ? AND id IN ($ph)");
            $q->execute(array_merge([(int)$g['league_id']], $chunk));
        } else {
            $q = $db->prepare("SELECT id FROM user_contacts WHERE owner_user_id = ? AND id IN ($ph)");
            $q->execute(array_merge([(int)$g['owner_user_id']], $chunk));
        }
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) $ok[(int)$id] = true;
    }
    return array_keys($ok);
}

const GN_GROUP_FIELDS = ['name', 'league_id', 'people', 'add_people', 'remove_people'];

/**
 * Create ($gid null) or change a group. $body:
 *   name           up to 40 characters, one group per name for the same host or league;
 *   league_id      only when creating: make it that league's group (owner and
 *                  managers). Without it the group is the actor's own;
 *   people         the whole set, replacing what was there: contact ids for a
 *                  group of your own, member ids for a league's group;
 *   add_people, remove_people   the same ids, changing the set instead.
 * Returns the group with its people.
 */
function gn_group_save(PDO $db, array $actor, ?int $gid, array $body): array {
    $bad = array_diff(array_keys($body), GN_GROUP_FIELDS);
    if ($bad) return gn_err('unknown_field', 'Unknown field: ' . implode(', ', $bad) . '.', 400);
    $uid = (int)$actor['id'];

    if ($gid !== null) {
        $g = gn_group_guard($db, $actor, $gid);
        if (isset($g['ok'])) return $g;
        if (array_key_exists('league_id', $body)) return gn_err('bad_field', 'A group stays with the host or league it was made for.', 400);
        if (!$body) return gn_err('nothing_to_change', 'Send at least one field to change.', 400);
    } else {
        $lid = $body['league_id'] ?? null;
        if ($lid !== null) {
            if (!is_int($lid) && !(is_string($lid) && ctype_digit($lid))) return gn_err('bad_field', 'league_id must be a league id.', 400);
            $lid = (int)$lid;
            $lg = $db->prepare('SELECT name FROM leagues WHERE id = ?');
            $lg->execute([$lid]);
            $lname = db_val($lg);
            if ($lname === false || $lname === null || gn_league_standing($actor, $lid) === null) return gn_err('league_not_found', 'No such league.', 404);
            if (!gn_group_league_ok($actor, $lid)) return gn_err('forbidden', "Only a league's owner and managers keep its groups.", 403);
        }
        if (!array_key_exists('name', $body)) return gn_err('bad_field', 'A group needs a name.', 400);
        $g = ['id' => 0, 'owner_user_id' => $lid === null ? $uid : null, 'league_id' => $lid, 'name' => '', 'league_name' => $lid === null ? null : (string)$lname];
    }

    $name = null;
    if (array_key_exists('name', $body)) {
        if (!is_string($body['name'])) return gn_err('bad_field', 'name must be text.', 400);
        $name = trim(preg_replace('/\s+/u', ' ', $body['name']) ?? '');
        if ($name === '') return gn_err('bad_field', 'A group needs a name.', 400);
        if (mb_strlen($name) > GN_GROUP_NAME_MAX) return gn_err('bad_field', 'That name is longer than ' . GN_GROUP_NAME_MAX . ' characters.', 400);
        $dup = $db->prepare('SELECT 1 FROM people_groups WHERE ' . ($g['league_id'] !== null ? 'league_id = ?' : 'owner_user_id = ?') . ' AND LOWER(name) = LOWER(?) AND id <> ? LIMIT 1');
        $dup->execute([$g['league_id'] !== null ? (int)$g['league_id'] : (int)$g['owner_user_id'], $name, (int)$g['id']]);
        if (db_val($dup)) return gn_err('duplicate_group', 'There is already a group with that name.', 409);
    }

    $lists = [];
    foreach (['people', 'add_people', 'remove_people'] as $f) {
        if (!array_key_exists($f, $body)) continue;
        $ids = gn_group_id_list($body[$f]);
        if ($ids === null) return gn_err('bad_field', "$f must be a list of ids.", 400);
        $lists[$f] = $ids;
    }
    if (isset($lists['people']) && (isset($lists['add_people']) || isset($lists['remove_people']))) {
        return gn_err('bad_field', 'Send "people" for the whole set, or "add_people" and "remove_people" to change it, not both.', 400);
    }
    foreach (['people', 'add_people'] as $f) {
        if (!isset($lists[$f])) continue;
        $valid = gn_group_valid_ids($db, $g, $lists[$f]);
        $missing = array_values(array_diff($lists[$f], $valid));
        if ($missing) {
            return gn_err('person_not_found', ($g['league_id'] !== null ? 'Not a member of that league: id ' : 'Not one of your contacts: id ') . implode(', ', array_slice($missing, 0, 10)) . '.', 404);
        }
    }

    if ($gid === null) {
        $cnt = $db->prepare('SELECT COUNT(*) FROM people_groups WHERE ' . ($g['league_id'] !== null ? 'league_id = ?' : 'owner_user_id = ?'));
        $cnt->execute([$g['league_id'] !== null ? (int)$g['league_id'] : $uid]);
        if ((int)db_val($cnt) >= GN_GROUPS_PER_OWNER) return gn_err('too_many_groups', 'That is the most groups one ' . ($g['league_id'] !== null ? 'league' : 'host') . ' can keep (' . GN_GROUPS_PER_OWNER . ').', 400);
    }

    $col = $g['league_id'] !== null ? 'league_member_id' : 'contact_id';
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($gid === null) {
            $so = $db->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM people_groups WHERE ' . ($g['league_id'] !== null ? 'league_id = ?' : 'owner_user_id = ?'));
            $so->execute([$g['league_id'] !== null ? (int)$g['league_id'] : $uid]);
            $next = (int)db_val($so);
            $db->prepare('INSERT INTO people_groups (owner_user_id, league_id, name, sort_order) VALUES (?, ?, ?, ?)')
               ->execute([$g['owner_user_id'], $g['league_id'], $name, $next]);
            $gid = (int)$db->lastInsertId();
            $g['id'] = $gid; $g['name'] = $name;
            $verb = 'created';
        } else {
            if ($name !== null && $name !== (string)$g['name']) {
                $db->prepare('UPDATE people_groups SET name = ? WHERE id = ?')->execute([$name, $gid]);
                $g['name'] = $name;
            }
            $verb = 'saved';
        }
        if (isset($lists['people'])) {
            $cur = $db->prepare("SELECT $col FROM people_group_members WHERE group_id = ? AND $col IS NOT NULL");
            $cur->execute([$gid]);
            $have = array_map('intval', $cur->fetchAll(PDO::FETCH_COLUMN));
            $lists['add_people']    = array_values(array_diff($lists['people'], $have));
            $lists['remove_people'] = array_values(array_diff($have, $lists['people']));
        }
        if (!empty($lists['remove_people'])) {
            $del = $db->prepare("DELETE FROM people_group_members WHERE group_id = ? AND $col = ?");
            foreach ($lists['remove_people'] as $id) $del->execute([$gid, $id]);
        }
        if (!empty($lists['add_people'])) {
            $ins = $db->prepare("INSERT OR IGNORE INTO people_group_members (group_id, $col) VALUES (?, ?)");
            foreach ($lists['add_people'] as $id) $ins->execute([$gid, $id]);
        }
        $n = $db->prepare('SELECT COUNT(*) FROM people_group_members WHERE group_id = ?');
        $n->execute([$gid]);
        if ((int)db_val($n) > GN_GROUP_PEOPLE_MAX) {
            $db->rollBack();
            return gn_err('too_many_people', 'A group holds at most ' . GN_GROUP_PEOPLE_MAX . ' people.', 400);
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }

    db_log_activity($uid, "$verb group id=$gid" . ($g['league_id'] !== null ? ' in league id=' . (int)$g['league_id'] : ''));
    $people = gn_group_people($db, $actor, $g);
    return gn_ok(['group' => gn_group_shape($g, count($people), $people)]);
}

/** Delete a group. The people in it stay where they were, and events it was added to are not touched. */
function gn_group_delete(PDO $db, array $actor, int $gid): array {
    $g = gn_group_guard($db, $actor, $gid);
    if (isset($g['ok'])) return $g;
    $db->prepare('DELETE FROM people_groups WHERE id = ?')->execute([$gid]);
    db_log_activity((int)$actor['id'], "deleted group id=$gid" . ($g['league_id'] !== null ? ' in league id=' . (int)$g['league_id'] : ''));
    return gn_ok(['id' => $gid, 'name' => (string)$g['name'], 'deleted' => true]);
}

/**
 * The ids of the groups one person is in, among those the actor can use.
 * $kind 'contact' (one of the actor's contacts) or 'member' (a league_members
 * row of a league the actor runs).
 */
function gn_person_group_ids(PDO $db, array $actor, string $kind, int $id): array {
    if ($kind === 'contact') {
        $q = $db->prepare('SELECT pm.group_id FROM people_group_members pm JOIN people_groups g ON g.id = pm.group_id
                           WHERE pm.contact_id = ? AND g.owner_user_id = ?');
        $q->execute([$id, (int)$actor['id']]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }
    $q = $db->prepare('SELECT pm.group_id, g.league_id FROM people_group_members pm JOIN people_groups g ON g.id = pm.group_id
                       WHERE pm.league_member_id = ? AND g.league_id IS NOT NULL');
    $q->execute([$id]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) if (gn_group_league_ok($actor, (int)$r['league_id'])) $out[] = (int)$r['group_id'];
    return $out;
}

/**
 * Put one of the actor's contacts in exactly these of the actor's own groups
 * (the tick list on the contact's page). Ids of groups that are not the
 * actor's own are refused.
 */
function gn_contact_groups_set(PDO $db, array $actor, int $contact_id, $group_ids): array {
    $uid = (int)$actor['id'];
    $ids = gn_group_id_list($group_ids);
    if ($ids === null) return gn_err('bad_field', 'groups must be a list of group ids.', 400);
    $own = $db->prepare('SELECT 1 FROM user_contacts WHERE id = ? AND owner_user_id = ?');
    $own->execute([$contact_id, $uid]);
    if (!db_val($own)) return gn_err('contact_not_found', 'Contact not found.', 404);
    $mine = $db->prepare('SELECT id FROM people_groups WHERE owner_user_id = ?');
    $mine->execute([$uid]);
    $mine = array_map('intval', $mine->fetchAll(PDO::FETCH_COLUMN));
    if (array_diff($ids, $mine)) return gn_err('group_not_found', 'No such group.', 404);
    $have = gn_person_group_ids($db, $actor, 'contact', $contact_id);
    $add = array_diff($ids, $have); $drop = array_diff($have, $ids);
    if (!$add && !$drop) return gn_ok(['contact_id' => $contact_id, 'groups' => $ids, 'changed' => false]);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $ins = $db->prepare('INSERT OR IGNORE INTO people_group_members (group_id, contact_id) VALUES (?, ?)');
        foreach ($add as $gid) $ins->execute([$gid, $contact_id]);
        $del = $db->prepare('DELETE FROM people_group_members WHERE group_id = ? AND contact_id = ?');
        foreach ($drop as $gid) $del->execute([$gid, $contact_id]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return gn_ok(['contact_id' => $contact_id, 'groups' => $ids, 'changed' => true]);
}

/**
 * For the event editor's picker: the groups the actor can pick from, and for
 * each person in one, the key their picker row goes by (the account's name,
 * else the typed email, else the phone, else 'contact:ID' / 'pending:ID', all
 * lower case: the same rule calendar_contacts_dl.php builds its rows with).
 * $league_id: the league the picker is showing; its groups are included when
 * the actor runs it. Returns ['groups' => [...], 'by_key' => [key => [ids]]].
 */
function gn_groups_for_picker(PDO $db, array $actor, int $league_id): array {
    $uid = (int)$actor['id'];
    $groups = []; $by = [];
    $mine = gn_groups_list($db, $actor);
    foreach ($mine['groups'] as $g) $groups[] = $g;
    $q = $db->prepare("SELECT pm.group_id,
                              LOWER(COALESCE(u.username, NULLIF(c.contact_email, ''), NULLIF(c.contact_phone, ''), 'contact:' || c.id)) AS k
                       FROM people_groups g
                       JOIN people_group_members pm ON pm.group_id = g.id
                       JOIN user_contacts c ON c.id = pm.contact_id AND c.owner_user_id = g.owner_user_id
                       LEFT JOIN users u ON u.id = c.linked_user_id
                       WHERE g.owner_user_id = ?");
    $q->execute([$uid]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $by[(string)$r['k']][] = (int)$r['group_id'];
    if ($league_id > 0 && gn_group_league_ok($actor, $league_id)) {
        $lg = gn_groups_list($db, $actor, ['league_id' => $league_id]);
        foreach (($lg['groups'] ?? []) as $g) $groups[] = $g;
        $q = $db->prepare("SELECT pm.group_id,
                                  LOWER(COALESCE(u.username, NULLIF(lm.contact_email, ''), NULLIF(lm.contact_phone, ''), 'pending:' || lm.id)) AS k
                           FROM people_groups g
                           JOIN people_group_members pm ON pm.group_id = g.id
                           JOIN league_members lm ON lm.id = pm.league_member_id AND lm.league_id = g.league_id
                           LEFT JOIN users u ON u.id = lm.user_id
                           WHERE g.league_id = ?");
        $q->execute([$league_id]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $by[(string)$r['k']][] = (int)$r['group_id'];
    }
    return ['groups' => $groups, 'by_key' => $by];
}
