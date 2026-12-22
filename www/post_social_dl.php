<?php
/**
 * Reactions on posts and their replies, and Mute replies (issue 199).
 * POST, JSON, signed in, CSRF. The rules are in _post_social.php.
 *
 *   react  kind=post|comment, id, emoji ('' or the same emoji takes yours off)
 *          -> {ok, what, groups}
 *   mute   post_id, on=1|0 -> {ok, muted}
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_post_social.php';

header('Content-Type: application/json');

$current = current_user();
if (!$current) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => "You've been signed out. Reload the page and sign in again."]);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required']);
    exit;
}
if (!csrf_verify()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'This page is out of date. Reload it and try again.']);
    exit;
}

$db      = get_db();
$uid     = (int)$current['id'];
$isAdmin = ($current['role'] ?? '') === 'admin';
$action  = (string)($_POST['action'] ?? '');
$fail = function (string $msg, int $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
};

if ($action === 'react') {
    $kind  = ($_POST['kind'] ?? '') === 'comment' ? 'comment' : 'post';
    $id    = (int)($_POST['id'] ?? 0);
    $emoji = (string)($_POST['emoji'] ?? '');
    if ($emoji !== '' && !post_react_allowed($emoji)) $fail('That emoji is not one of the choices.');
    $post = post_react_target($db, $kind, $id);
    if (!$post || !post_is_visible_to($db, $post, $uid, $isAdmin)) $fail('That post is not there any more.', 404);
    if ($emoji !== '' && post_reactions_recent($db, $uid) >= POST_REACTIONS_PER_HOUR) {
        $fail('That is a lot of reactions for one hour. Try again in a little while.', 429);
    }
    $what = post_react($db, $kind, $id, $uid, $emoji);
    $groups = post_reactions_for($db, $kind, [$id], $uid)[$id] ?? [];
    foreach ($groups as &$g) $g['label'] = post_react_who($g);
    unset($g);
    echo json_encode(['ok' => true, 'what' => $what, 'groups' => $groups]);
    exit;
}

if ($action === 'mute') {
    $post_id = (int)($_POST['post_id'] ?? 0);
    $post = post_react_target($db, 'post', $post_id);
    if (!$post || !post_is_visible_to($db, $post, $uid, $isAdmin)) $fail('That post is not there any more.', 404);
    $on = ($_POST['on'] ?? '') === '1';
    post_reply_mute_set($db, $post_id, $uid, $on);
    db_log_activity($uid, ($on ? 'muted' : 'unmuted') . " replies to post id $post_id");
    echo json_encode(['ok' => true, 'muted' => $on ? 1 : 0]);
    exit;
}

$fail('Unknown action.');
