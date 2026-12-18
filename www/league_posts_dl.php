<?php
/**
 * League-scoped posts write endpoint. Mirrors leagues_dl.php's conventions:
 *   POST-only, CSRF-verified, JSON responses, role-checked per action.
 *
 * Actions:
 *   create        — owner/manager/admin: insert a post with league_id + author_id
 *   update        — author / owner / manager / admin: update title + content
 *                   (create and update take rules=1 / rules_field=1 from the
 *                   editor's "League rules" switch, owner/manager/admin only)
 *   delete        — author / owner / manager / admin: hard delete + cascade comments
 *   set_rules     — owner/manager/admin: mark one post as the league's rules post
 *   clear_rules   — owner/manager/admin: unset the rules flag
 *   toggle_pin    — owner/manager/admin: pin/unpin a league post
 *   toggle_hide   — owner/manager/admin: hide/unhide
 *   share_enable  — owner/manager/admin: mint share_token if absent (idempotent)
 *   share_disable — owner/manager/admin: clear share_token (kills public link)
 *   share_regen   — owner/manager/admin: rotate share_token (invalidates old link)
 *   notify        : owner/manager/admin: send a post to the members by email or text, once
 *                   (create takes notify=1 to do the same as it posts)
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/_posts.php';
require_once __DIR__ . '/sms.php'; // shorten_url()
require_once __DIR__ . '/svc/leagues.php'; // gn_league_post_notify()

$current = require_login();
$db      = get_db();
$uid     = (int)$current['id'];
$isAdmin = ($current['role'] ?? '') === 'admin';

// Two response modes: redirect-based HTML forms (send &redirect=/foo),
// or JSON for fetch() callers. Everything below decides via $__redirect.
$__redirect = trim((string)($_POST['redirect'] ?? ''));
// Only accept local relative paths as redirect targets; reject protocol-relative
// (//evil.com) and absolute URLs so this endpoint can't bounce an authenticated user
// off-site. Empty stays empty so JSON response mode is preserved.
if ($__redirect !== '') $__redirect = safe_local_path($__redirect, '/');
$__is_json  = ($__redirect === '');
if ($__is_json) header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    if ($__is_json) echo json_encode(['ok' => false, 'error' => 'POST required']);
    else { header('Location: ' . $__redirect); }
    exit;
}
if (!csrf_verify()) {
    http_response_code(403);
    if ($__is_json) echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
    else { header('Location: ' . $__redirect); }
    exit;
}

$action = $_POST['action'] ?? '';

function pfail(string $msg, int $code = 400): void {
    global $__is_json, $__redirect;
    http_response_code($code);
    if ($__is_json) echo json_encode(['ok' => false, 'error' => $msg]);
    else {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => $msg];
        header('Location: ' . $__redirect);
    }
    exit;
}
function pok(array $extra = []): void {
    global $__is_json, $__redirect;
    if ($__is_json) echo json_encode(array_merge(['ok' => true], $extra));
    else { header('Location: ' . $__redirect); }
    exit;
}

/** The flash after sending a post to the members (redirect mode only). */
function lp_notify_flash(array $n, bool $posted): void {
    global $__is_json;
    if ($__is_json) return;
    if (empty($n['ok'])) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => ($posted ? 'Posted, but the members were not told: ' : '') . (string)$n['message']];
        return;
    }
    $c = (int)$n['sent_to'];
    $_SESSION['flash'] = ['type' => 'success', 'msg' => ($posted ? 'Posted. ' : '') . 'Sending it to ' . $c . ' member' . ($c === 1 ? '' : 's') . ' by email or text.'
        . ((int)$n['unreachable'] > 0 ? ' ' . (int)$n['unreachable'] . ' not joined yet ' . ((int)$n['unreachable'] === 1 ? 'has' : 'have') . ' no way to be reached.' : '')];
}

/**
 * Send a form save back to the league tab the post now belongs on: the Rules
 * tab when it is the rules, the Posts tab when it is not (issue 160). Only a
 * redirect to league.php is changed.
 */
function lp_redirect_tab(string $tab): void {
    global $__redirect;
    if ($__redirect === '' || !str_starts_with($__redirect, '/league.php?')) return;
    $__redirect = preg_match('/[?&]tab=/', $__redirect)
        ? preg_replace('/([?&]tab=)[a-z]+/', '${1}' . $tab, $__redirect)
        : $__redirect . '&tab=' . $tab;
}

/** Load a post row or fail. */
function load_post(PDO $db, int $post_id): array {
    $stmt = $db->prepare('SELECT * FROM posts WHERE id = ?');
    $stmt->execute([$post_id]);
    $p = $stmt->fetch();
    $stmt->closeCursor();
    if (!$p) pfail('Post not found', 404);
    return $p;
}

switch ($action) {

    case 'create': {
        $league_id = (int)($_POST['league_id'] ?? 0);
        $title     = trim($_POST['title'] ?? '');
        $content   = $_POST['content'] ?? '';
        if ($league_id <= 0) pfail('league_id required');
        if ($title === '')    pfail('Title required');
        if (!user_can_author_league_post($db, $league_id, $uid, $isAdmin)) pfail('Not allowed', 403);

        $clean = sanitize_html($content);
        // The editor's "League rules" switch (issue 160): the post is made and
        // becomes the rules in one transaction.
        $rules = !empty($_POST['rules']);
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->prepare('INSERT INTO posts (title, content, league_id, author_id, pinned, hidden, is_rules_post, created_at)
                          VALUES (?, ?, ?, ?, 0, 0, 0, CURRENT_TIMESTAMP)')
               ->execute([$title, $clean, $league_id, $uid]);
            $pid = (int)$db->lastInsertId();
            $was = $rules ? league_post_set_rules($db, $league_id, $pid, true) : null;
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        db_log_activity($uid, "created league post id=$pid league=$league_id" . ($rules ? ' as the league rules' . ($was ? ' (replacing post id=' . (int)$was['id'] . ')' : '') : ''));
        if ($rules) {
            lp_redirect_tab('rules');
            pok(['post_id' => $pid, 'rules' => true]);
        }
        // "Tell members by email or text" ticked (issue 174): the post is
        // made either way; a refusal (a sending limit, nobody to tell) says
        // so, and the post keeps its Send to members button.
        if (!empty($_POST['notify'])) {
            $n = gn_league_post_notify($db, gn_web_actor($current), $league_id, $pid);
            lp_notify_flash($n, true);
            pok(['post_id' => $pid, 'notify' => $n]);
        }
        pok(['post_id' => $pid]);
    }

    case 'notify': {
        $post_id = (int)($_POST['post_id'] ?? 0);
        if ($post_id <= 0) pfail('post_id required');
        $p = load_post($db, $post_id);
        $league_id = (int)($p['league_id'] ?? 0);
        if ($league_id === 0) pfail('Not a league post', 400);
        $n = gn_league_post_notify($db, gn_web_actor($current), $league_id, $post_id);
        if (empty($n['ok'])) pfail((string)$n['message'], (int)($n['http'] ?? 400));
        lp_notify_flash($n, false);
        pok($n);
    }

    case 'update': {
        $post_id = (int)($_POST['post_id'] ?? 0);
        $title   = trim($_POST['title'] ?? '');
        $content = $_POST['content'] ?? '';
        if ($post_id <= 0) pfail('post_id required');
        if ($title === '')  pfail('Title required');
        $p = load_post($db, $post_id);
        if ((int)($p['league_id'] ?? 0) === 0) pfail('Not a league post', 400);
        if (!user_can_edit_post($db, $p, $uid, $isAdmin)) pfail('Not allowed', 403);

        $clean = sanitize_html($content);
        // The "League rules" switch (issue 160) is in the form only for the
        // owner, a manager or an admin; rules_field says it was there, so an
        // unticked box means "not the rules" and a missing one means "leave it".
        $league_id = (int)$p['league_id'];
        $wasRules  = (int)($p['is_rules_post'] ?? 0) === 1;
        $rules     = $wasRules;
        if (!empty($_POST['rules_field'])) {
            if (!user_can_author_league_post($db, $league_id, $uid, $isAdmin)) pfail('Not allowed', 403);
            $rules = !empty($_POST['rules']);
        }
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->prepare('UPDATE posts SET title = ?, content = ? WHERE id = ?')
               ->execute([$title, $clean, $post_id]);
            $was = $rules !== $wasRules ? league_post_set_rules($db, $league_id, $post_id, $rules) : null;
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        db_log_activity($uid, "edited league post id=$post_id" . ($rules === $wasRules ? '' : ($rules
            ? ' and set it as the league rules' . ($was ? ' (replacing post id=' . (int)$was['id'] . ')' : '')
            : ' and unset it as the league rules')));
        lp_redirect_tab($rules ? 'rules' : 'posts');
        pok(['rules' => $rules]);
    }

    case 'delete': {
        $post_id = (int)($_POST['post_id'] ?? 0);
        if ($post_id <= 0) pfail('post_id required');
        $p = load_post($db, $post_id);
        if ((int)($p['league_id'] ?? 0) === 0) pfail('Not a league post', 400);
        if (!user_can_edit_post($db, $p, $uid, $isAdmin)) pfail('Not allowed', 403);

        $db->prepare("DELETE FROM comments WHERE type = 'post' AND content_id = ?")->execute([$post_id]);
        $db->prepare('DELETE FROM posts WHERE id = ?')->execute([$post_id]);
        db_log_activity($uid, "deleted league post id=$post_id");
        pok();
    }

    case 'set_rules': {
        $post_id = (int)($_POST['post_id'] ?? 0);
        if ($post_id <= 0) pfail('post_id required');
        $p = load_post($db, $post_id);
        $league_id = (int)($p['league_id'] ?? 0);
        if ($league_id === 0) pfail('Not a league post', 400);
        if (!user_can_author_league_post($db, $league_id, $uid, $isAdmin)) pfail('Not allowed', 403);

        league_post_set_rules($db, $league_id, $post_id, true);
        db_log_activity($uid, "set rules post id=$post_id league=$league_id");
        pok();
    }

    case 'clear_rules': {
        $post_id = (int)($_POST['post_id'] ?? 0);
        if ($post_id <= 0) pfail('post_id required');
        $p = load_post($db, $post_id);
        $league_id = (int)($p['league_id'] ?? 0);
        if ($league_id === 0) pfail('Not a league post', 400);
        if (!user_can_author_league_post($db, $league_id, $uid, $isAdmin)) pfail('Not allowed', 403);

        league_post_set_rules($db, $league_id, $post_id, false);
        db_log_activity($uid, "cleared rules flag post id=$post_id");
        pok();
    }

    case 'toggle_pin': {
        $post_id = (int)($_POST['post_id'] ?? 0);
        if ($post_id <= 0) pfail('post_id required');
        $p = load_post($db, $post_id);
        $league_id = (int)($p['league_id'] ?? 0);
        if ($league_id === 0) pfail('Not a league post', 400);
        if (!user_can_author_league_post($db, $league_id, $uid, $isAdmin)) pfail('Not allowed', 403);

        $new = (int)($p['pinned'] ?? 0) === 1 ? 0 : 1;
        $db->prepare('UPDATE posts SET pinned = ? WHERE id = ?')->execute([$new, $post_id]);
        pok(['pinned' => $new]);
    }

    case 'toggle_hide': {
        $post_id = (int)($_POST['post_id'] ?? 0);
        if ($post_id <= 0) pfail('post_id required');
        $p = load_post($db, $post_id);
        $league_id = (int)($p['league_id'] ?? 0);
        if ($league_id === 0) pfail('Not a league post', 400);
        if (!user_can_author_league_post($db, $league_id, $uid, $isAdmin)) pfail('Not allowed', 403);

        $new = (int)($p['hidden'] ?? 0) === 1 ? 0 : 1;
        $db->prepare('UPDATE posts SET hidden = ? WHERE id = ?')->execute([$new, $post_id]);
        pok(['hidden' => $new]);
    }

    case 'share_enable':
    case 'share_regen': {
        $post_id = (int)($_POST['post_id'] ?? 0);
        if ($post_id <= 0) pfail('post_id required');
        $p = load_post($db, $post_id);
        $league_id = (int)($p['league_id'] ?? 0);
        if ($league_id === 0) pfail('Not a league post', 400);
        if (!user_can_author_league_post($db, $league_id, $uid, $isAdmin)) pfail('Not allowed', 403);

        $existing = (string)($p['share_token'] ?? '');
        // share_enable is idempotent (keep token if present); share_regen always rotates.
        if ($action === 'share_enable' && $existing !== '') {
            $token = $existing;
        } else {
            $token = bin2hex(random_bytes(16));
            $db->prepare('UPDATE posts SET share_token = ? WHERE id = ?')->execute([$token, $post_id]);
            db_log_activity($uid, ($action === 'share_regen' ? 'regenerated' : 'enabled')
                . " share link post id=$post_id league=$league_id");
        }
        $share_url = get_site_url() . '/post_public.php?token=' . $token;
        if (get_setting('url_shortener_enabled') === '1') {
            $share_url = shorten_url($share_url);
        }
        pok(['share_token' => $token, 'share_url' => $share_url]);
    }

    case 'share_disable': {
        $post_id = (int)($_POST['post_id'] ?? 0);
        if ($post_id <= 0) pfail('post_id required');
        $p = load_post($db, $post_id);
        $league_id = (int)($p['league_id'] ?? 0);
        if ($league_id === 0) pfail('Not a league post', 400);
        if (!user_can_author_league_post($db, $league_id, $uid, $isAdmin)) pfail('Not allowed', 403);

        $db->prepare('UPDATE posts SET share_token = NULL WHERE id = ?')->execute([$post_id]);
        db_log_activity($uid, "disabled share link post id=$post_id league=$league_id");
        pok();
    }

    default:
        pfail('Unknown action', 400);
}
