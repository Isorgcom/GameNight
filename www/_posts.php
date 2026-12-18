<?php
/**
 * Shared helpers for the posts feed (global admin posts + league-scoped posts).
 *
 * Visibility rules (kept in one place so every feed query stays in sync):
 *   - league_id IS NULL  → global admin post, visible to everyone
 *   - league_id set      → only visible to members of that league (and site admins)
 *   - is_rules_post = 1  → excluded from feeds (only reachable via the league rules button)
 *   - hidden = 1         → excluded
 *   - created_at > NOW   → excluded (scheduled in the future)
 */

require_once __DIR__ . '/db.php';

/**
 * Build the WHERE fragment and params list for "posts this user is allowed to see in the feed."
 *
 * Callers typically prefix with their own extra filters, eg:
 *   $vis = posts_feed_sql_for_user($uid, $isAdmin);
 *   $db->prepare("SELECT … FROM posts p WHERE {$vis['sql']} ORDER BY …");
 *   $db->execute($vis['params']);
 *
 * @return array{sql:string, params:array}
 */
function posts_feed_sql_for_user(?int $user_id, bool $is_admin, string $hidden_mode = 'exclude'): array {
    $now = (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    $params = [$now];

    // Always: not globally hidden, not a rules post, not future-scheduled.
    $common = "p.hidden = 0 AND p.is_rules_post = 0 AND p.created_at <= ?";

    // Scope filter (global vs league membership).
    if ($is_admin) {
        $sql = $common;                       // Admins see every post that passes the common filter.
    } elseif ($user_id === null) {
        $sql = "$common AND p.league_id IS NULL";   // Signed-out: global posts only.
    } else {
        $leagues = user_leagues($user_id);
        $ids = array_map(fn($l) => (int)$l['id'], $leagues);
        if (empty($ids)) {
            $sql = "$common AND p.league_id IS NULL";
        } else {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql = "$common AND (p.league_id IS NULL OR p.league_id IN ($placeholders))";
            $params = array_merge($params, $ids);
        }
    }

    // Per-user personal hide. 'exclude' (default) drops posts this user hid; 'only' keeps
    // just those (the "Show hidden" feed). Signed-out users have nothing hidden, so skip.
    if ($user_id !== null && $hidden_mode !== 'all') {
        $op = ($hidden_mode === 'only') ? 'IN' : 'NOT IN';
        $sql .= " AND p.id $op (SELECT post_id FROM user_post_hidden WHERE user_id = ?)";
        $params[] = $user_id;
    }

    return ['sql' => $sql, 'params' => $params];
}

/**
 * Single-row visibility check (used by comment.php and detail-view guards).
 * Expects a $post row with at least league_id, hidden, is_rules_post, created_at.
 * The is_rules_post row is still VIEWABLE by members — it's just hidden from feeds.
 */
function post_is_visible_to(PDO $db, array $post, ?int $user_id, bool $is_admin): bool {
    if ((int)($post['hidden'] ?? 0) === 1 && !$is_admin) return false;
    // Future-scheduled: not visible to readers (admins see it in admin_posts.php separately).
    if (!empty($post['created_at'])) {
        $nowUtc = new DateTime('now', new DateTimeZone('UTC'));
        $created = new DateTime($post['created_at'], new DateTimeZone('UTC'));
        if ($created > $nowUtc && !$is_admin) return false;
    }
    $league_id = isset($post['league_id']) ? (int)$post['league_id'] : 0;
    if ($league_id === 0) return true;                 // global
    if ($is_admin) return true;
    if ($user_id === null) return false;
    return league_role($league_id, $user_id) !== null;
}

/**
 * True if this user may author / edit / delete posts on behalf of a league.
 * Admins always yes; league owners and managers may author.
 */
function user_can_author_league_post(PDO $db, int $league_id, int $user_id, bool $is_admin): bool {
    if ($is_admin) return true;
    return in_array(league_role($league_id, $user_id), ['owner', 'manager'], true);
}

/**
 * Make a league post the league's rules, or stop it being them (issue 160).
 * A league has one rules post (idx_posts_one_rules_per_league), so turning
 * one on first takes the flag off any other. Returns the post that was the
 * rules before and is not any more, or null. Runs inside the caller's
 * transaction when there is one, else in its own BEGIN IMMEDIATE, so there
 * is never a moment with two rules posts or a half-made change.
 */
function league_post_set_rules(PDO $db, int $league_id, int $post_id, bool $on): ?array {
    $own = !$db->inTransaction();
    if ($own) $db->exec('BEGIN IMMEDIATE');
    try {
        $was = null;
        if ($on) {
            $o = $db->prepare('SELECT id, title FROM posts WHERE league_id = ? AND is_rules_post = 1 AND id <> ?');
            $o->execute([$league_id, $post_id]);
            $was = $o->fetch(PDO::FETCH_ASSOC) ?: null;
            $o->closeCursor();
            $db->prepare('UPDATE posts SET is_rules_post = 0 WHERE league_id = ? AND is_rules_post = 1 AND id <> ?')
               ->execute([$league_id, $post_id]);
        }
        $db->prepare('UPDATE posts SET is_rules_post = ? WHERE id = ? AND league_id = ?')
           ->execute([$on ? 1 : 0, $post_id, $league_id]);
        if ($own) $db->commit();
        return $was;
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * True if this user may edit/delete a specific post. Rules:
 *   - Site admins: always yes.
 *   - League posts: original author, OR current owner/manager of that league.
 *   - Global (admin) posts: admins only (handled above).
 */
function user_can_edit_post(PDO $db, array $post, int $user_id, bool $is_admin): bool {
    if ($is_admin) return true;
    $league_id = isset($post['league_id']) ? (int)$post['league_id'] : 0;
    if ($league_id === 0) return false;                // global admin post
    $role = league_role($league_id, $user_id);
    $author_id = isset($post['author_id']) ? (int)$post['author_id'] : 0;
    // Author can edit/delete their own post, but only while still a member of the
    // league — otherwise a demoted or removed manager could keep altering/wiping
    // a league's content (including its rules post) using just the post id.
    if ($author_id === $user_id && $author_id > 0 && $role !== null) return true;
    return in_array($role, ['owner', 'manager'], true);
}
