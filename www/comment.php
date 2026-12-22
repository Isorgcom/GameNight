<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_posts.php';

session_start_safe();

// Validate redirect — only allow local relative paths. The leading char must be a
// single "/" not followed by "/" or "\", so protocol-relative targets like //evil.com
// (a redirect off-site) are rejected. The previous pattern used "*" and so matched
// "//evil.com" by consuming zero chars after the slash.
$redirect = safe_local_path(is_string($_POST['redirect'] ?? null) ? $_POST['redirect'] : '', '/');

$user = current_user();
if (!$user) {
    // Signed out, usually because the session ran out while the page sat
    // open. A script (the delete and edit buttons) gets an answer it can
    // show; it used to follow a redirect to the sign-in page and report
    // only "Request failed". A posted form goes to sign in carrying the page
    // the form was on, so signing in returns to that post or event and not
    // to the home page. login.php checks the address again before following it.
    if (request_made_by_script()) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => "You've been signed out. Reload the page and sign in again."]);
        exit;
    }
    header('Location: /login.php' . ($redirect !== '/' ? '?redirect=' . urlencode($redirect) : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
    header('Location: ' . $redirect);
    exit;
}

$db     = get_db();
$action = $_POST['action'] ?? '';

if ($action === 'add') {
    $type       = in_array($_POST['type'] ?? '', ['post', 'event']) ? $_POST['type'] : null;
    $content_id = (int)($_POST['content_id'] ?? 0);
    $body       = mb_substr(strip_tags(trim($_POST['body'] ?? '')), 0, 2000);
    // Pictures may ride with a comment, or stand alone (v1.13.0): up to six,
    // checked as upload.php checks them (pictures_check, db.php); nothing is
    // written until every refusal is past.
    $picFail = function (string $msg) use ($redirect) {
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => $msg]); exit; }
        $_SESSION['flash'] = ['type' => 'error', 'msg' => $msg];
        header('Location: ' . $redirect); exit;
    };
    $pics = pictures_check('image', (int)$user['id'], $user['role'] === 'admin');
    if (!$pics['ok']) $picFail($pics['error']);
    $pics = $pics['files'];

    // Visibility check: commenting on a league post requires league membership.
    // Global admin posts (league_id IS NULL) remain open to all logged-in users.
    if ($type === 'post' && $content_id > 0) {
        $pStmt = $db->prepare('SELECT league_id, hidden, is_rules_post, created_at FROM posts WHERE id = ?');
        $pStmt->execute([$content_id]);
        $pRow = $pStmt->fetch();
        $pStmt->closeCursor();
        if (!$pRow || !post_is_visible_to($db, $pRow, (int)$user['id'], $user['role'] === 'admin')) {
            http_response_code(403);
            header('Location: ' . $redirect);
            exit;
        }
    }
    // An event comment needs the event to be visible to the commenter, by the
    // rule event.php applies (public, own, a league they belong to, or invited
    // by account id). Otherwise any signed-in account could comment on any
    // event by number, and the host and guests would be told about it.
    if ($type === 'event' && $content_id > 0) {
        $vis = event_visibility_sql('e', (int)$user['id']);
        $eStmt = $db->prepare("SELECT e.id FROM events e WHERE e.id = ? AND {$vis['sql']}");
        $eStmt->execute(array_merge([$content_id], $vis['params']));
        if (!db_one($eStmt)) {
            http_response_code(403);
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'error' => 'You cannot comment on that event.']);
                exit;
            }
            header('Location: ' . $redirect);
            exit;
        }
    }

    if ($type && $content_id > 0 && ($body !== '' || $pics)) {
        $names = pictures_store($pics, COMMENT_UPLOAD_DIR, (int)$user['id']);
        if ($names === null) $picFail('Could not save the pictures.');
        try {
            $db->prepare('INSERT INTO comments (type, content_id, user_id, body, attachment) VALUES (?, ?, ?, ?, ?)')
               ->execute([$type, $content_id, $user['id'], $body, attachment_store($names)]);
        } catch (Throwable $e) {
            foreach ($names as $n) @unlink(COMMENT_UPLOAD_DIR . $n);
            throw $e;
        }
        $new_id = (int)$db->lastInsertId(); // capture before db_log_activity overwrites it
        foreach ($names as $n) db_log_activity($user['id'], 'uploaded image: comments/' . $n);
        db_log_activity($user['id'], "commented on $type id $content_id");

        // A reply on a post tells its author and the others who replied
        // (issue 199): bell now, email or text from the background drain.
        if ($type === 'post') {
            require_once __DIR__ . '/_post_social.php';
            post_reply_tell($db, $content_id, $new_id, (int)$user['id']);
        }

        // Notify the event circle (owner, managers, yes/maybe attendees) that a
        // comment was posted. Storm
        // control: the hourly cap above bounds the sender; queue_event_notification
        // applies its per-recipient daily cap on top.
        if ($type === 'event' && get_setting('notifications_enabled', '0') === '1') {
            require_once __DIR__ . '/_notifications.php';
            queue_event_comment_notifications($db, $content_id, $user['username'], $new_id);
        }

        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
            $row    = $db->prepare('SELECT c.id, c.user_id, c.body, c.attachment, c.created_at, u.username FROM comments c JOIN users u ON u.id=c.user_id WHERE c.id=?');
            $row->execute([$new_id]);
            $cm = $row->fetch();
            $row->closeCursor();
            if ($cm) { $cm['attachments'] = pictures_urls(attachment_list($cm['attachment'] ?? null), COMMENT_UPLOAD_URL); unset($cm['attachment']); }
            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'comment' => $cm]);
            exit;
        }
    }
} elseif ($action === 'edit') {
    $comment_id = (int)($_POST['comment_id'] ?? 0);
    $body       = mb_substr(strip_tags(trim($_POST['body'] ?? '')), 0, 2000);
    $saved      = false;

    if ($comment_id > 0 && $body !== '') {
        $stmt = $db->prepare('SELECT user_id FROM comments WHERE id = ?');
        $stmt->execute([$comment_id]);
        $row = $stmt->fetch();
        $stmt->closeCursor();
        if ($row && ($row['user_id'] == $user['id'] || $user['role'] === 'admin')) {
            $db->prepare('UPDATE comments SET body = ? WHERE id = ?')->execute([$body, $comment_id]);
            db_log_activity($user['id'], "edited comment $comment_id");
            $saved = true;
        }
    }
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
        header('Content-Type: application/json');
        echo json_encode(['ok' => $saved, 'body' => $saved ? $body : '']);
        exit;
    }
} elseif ($action === 'delete') {
    $comment_id = (int)($_POST['comment_id'] ?? 0);
    $deleted    = false;
    if ($comment_id > 0) {
        $stmt = $db->prepare('SELECT user_id FROM comments WHERE id = ?');
        $stmt->execute([$comment_id]);
        $row = $stmt->fetch();
        $stmt->closeCursor();
        if ($row && ($row['user_id'] == $user['id'] || $user['role'] === 'admin')) {
            comment_unlink_attachments($db, 'id = ?', [$comment_id]);
            $db->prepare('DELETE FROM comments WHERE id = ?')->execute([$comment_id]);
            db_log_activity($user['id'], "deleted comment $comment_id");
            $deleted = true;
        }
    }
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
        header('Content-Type: application/json');
        echo json_encode(['ok' => $deleted]);
        exit;
    }
} elseif ($action === 'bulk_delete') {
    if ($user['role'] === 'admin') {
        $raw = json_decode($_POST['comment_ids'] ?? '[]', true);
        if (is_array($raw) && !empty($raw)) {
            $ids = array_values(array_filter(array_map('intval', $raw), fn($id) => $id > 0));
            if (!empty($ids)) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                comment_unlink_attachments($db, "id IN ($ph)", $ids);
                $db->prepare("DELETE FROM comments WHERE id IN ($ph)")->execute($ids);
                db_log_activity($user['id'], "bulk deleted " . count($ids) . " comment(s)");
            }
        }
    }
}

header('Location: ' . $redirect);
exit;
