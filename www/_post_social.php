<?php
/**
 * Posts and their replies (issue 199): emoji reactions on both, and telling
 * people when a post gets a reply.
 *
 * Reactions: one per person on a post (post_reactions) or a reply
 * (comment_reactions, replies on posts only), from the chat allow-list
 * (DM_REACTIONS_* in _dm.php). Anyone signed in who can see the post may
 * react; nobody is told. Drawn on the server by post_react_bar_html(), and
 * redrawn after a press by pk-post-react.js from the same shape.
 *
 * Replies: the post's author and everyone who has replied on it are told
 * about a new reply, unless it is their own, they muted the post (Mute
 * replies, post_reply_watch.muted), they hid it from their feed, or they can
 * no longer see it. Every reply goes to the bell and push at once. An email
 * or text goes out at most once an hour per post and person: each reply is
 * counted (post_reply_watch.unsent) and post_reply_sweep(), run by the
 * background drain the reply starts and by cron, sends it when the person's
 * last one about the post is over an hour old; replies inside the hour go
 * out together as "N new replies" once it is up. Category
 * 'post_replies' in Settings > What to send mutes the email and text.
 */

require_once __DIR__ . '/_dm.php';     // DM_REACTIONS_QUICK / _MORE, dm_reaction_allowed()
require_once __DIR__ . '/_posts.php';

const POST_REACTIONS_PER_HOUR = 300;
const POST_REPLY_GAP_SECONDS  = 3600;

function post_react_allowed(string $emoji): bool {
    return dm_reaction_allowed($emoji);
}

function _post_react_table(string $kind): array {
    return $kind === 'comment'
        ? ['comment_reactions', 'comment_id']
        : ['post_reactions', 'post_id'];
}

/**
 * The post a reaction on ($kind, $id) belongs to, with what
 * post_is_visible_to() needs; null when there is none. A reply must be on a
 * post (comments.type 'post'), not on an event.
 */
function post_react_target(PDO $db, string $kind, int $id): ?array {
    if ($id <= 0) return null;
    if ($kind === 'comment') {
        $q = $db->prepare("SELECT p.id, p.league_id, p.hidden, p.is_rules_post, p.created_at
                             FROM comments c JOIN posts p ON p.id = c.content_id
                            WHERE c.id = ? AND c.type = 'post'");
    } else {
        $q = $db->prepare('SELECT id, league_id, hidden, is_rules_post, created_at FROM posts WHERE id = ?');
    }
    $q->execute([$id]);
    $row = db_one($q);
    return $row ?: null;
}

/**
 * Reactions grouped for display: id => list of ['e' => emoji, 'n' => count,
 * 'who' => [names], 'mine' => bool], in the order each emoji first appeared.
 * The viewer is "You", first. $kind 'post' or 'comment'. $known (user id =>
 * known-as name) and $known_mode: a league page's names (league_known_first()).
 */
function post_reactions_for(PDO $db, string $kind, array $ids, int $viewer, array $known = [], int $known_mode = 0): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
    if (!$ids) return [];
    [$table, $col] = _post_react_table($kind);
    // A caller with no names in hand (the home feed, the shared post page, a
    // redraw after a press) gets the names of the league the post belongs to
    // (issue 210). Every id in one call is under one post.
    if (!$known) {
        $lq = $db->prepare($kind === 'comment'
            ? "SELECT p.league_id FROM comments c JOIN posts p ON p.id = c.content_id WHERE c.id = ? AND c.type = 'post'"
            : 'SELECT league_id FROM posts WHERE id = ?');
        $lq->execute([$ids[0]]);
        $lid = (int)db_val($lq);
        if ($lid > 0) { $known = league_known_by_id($db, $lid); $known_mode = league_known_first($db, $lid); }
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $q = $db->prepare("SELECT r.$col AS tid, r.emoji, r.user_id, u.username
                         FROM $table r JOIN users u ON u.id = r.user_id
                        WHERE r.$col IN ($ph) ORDER BY r.$col, r.id");
    $q->execute($ids);
    $out = [];
    foreach ($q->fetchAll() as $r) {
        $tid = (int)$r['tid'];
        $e = (string)$r['emoji'];
        if (!isset($out[$tid][$e])) $out[$tid][$e] = ['e' => $e, 'n' => 0, 'who' => [], 'mine' => false];
        $out[$tid][$e]['n']++;
        if ($viewer > 0 && (int)$r['user_id'] === $viewer) { $out[$tid][$e]['mine'] = true; array_unshift($out[$tid][$e]['who'], 'You'); }
        else {
            // On a league's own pages, its known-as names when it shows them first (v1.58.0).
            // A name that only differs in capitals is used in every mode (v1.59.2).
            $k = trim((string)($known[(int)$r['user_id']] ?? ''));
            if ($known_mode < 1 && strcasecmp($k, (string)$r['username']) !== 0) $k = '';
            $out[$tid][$e]['who'][] = $k !== '' ? $k : (string)$r['username'];
        }
    }
    foreach ($out as $tid => $byEmoji) $out[$tid] = array_values($byEmoji);
    return $out;
}

/** How many reactions $uid has left in the last hour, posts and replies together. */
function post_reactions_recent(PDO $db, int $uid): int {
    $since = gmdate('Y-m-d H:i:s', time() - 3600);
    $q = $db->prepare('SELECT (SELECT COUNT(*) FROM post_reactions WHERE user_id = ? AND created_at > ?)
                            + (SELECT COUNT(*) FROM comment_reactions WHERE user_id = ? AND created_at > ?)');
    $q->execute([$uid, $since, $uid, $since]);
    return (int)db_val($q);
}

/**
 * Set, swap or take off $uid's reaction (one per person). The same emoji as
 * the one there, or '', takes it off. Returns 'added', 'changed', 'removed'
 * or 'none'. The caller has checked the post is the person's to see and the
 * emoji is allowed.
 */
function post_react(PDO $db, string $kind, int $id, int $uid, string $emoji): string {
    [$table, $col] = _post_react_table($kind);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $cur = $db->prepare("SELECT emoji FROM $table WHERE $col = ? AND user_id = ?");
        $cur->execute([$id, $uid]);
        $was = db_val($cur);
        $was = ($was === false || $was === null) ? null : (string)$was;
        if ($emoji === '' || $emoji === $was) {
            if ($was === null) { $db->exec('ROLLBACK'); return 'none'; }
            $db->prepare("DELETE FROM $table WHERE $col = ? AND user_id = ?")->execute([$id, $uid]);
            $what = 'removed';
        } else {
            $db->prepare("INSERT INTO $table ($col, user_id, emoji) VALUES (?, ?, ?)
                          ON CONFLICT ($col, user_id) DO UPDATE SET emoji = excluded.emoji, created_at = CURRENT_TIMESTAMP")
               ->execute([$id, $uid, $emoji]);
            $what = $was === null ? 'added' : 'changed';
        }
        $db->commit();
        return $what;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** The names behind one chip, for its tooltip and screen readers. */
/** The same groups with the names taken out, for a viewer who may not see who is in the league. */
function post_reactions_nameless(array $groups): array {
    foreach ($groups as &$g) { $g['who'] = []; $g['mine'] = false; }
    unset($g);
    return $groups;
}

function post_react_who(array $g): string {
    $who = $g['who'];
    $more = count($who) > 10 ? count($who) - 10 : 0;
    $txt = implode(', ', array_slice($who, 0, 10));
    return $more ? $txt . ' and ' . $more . ' more' : $txt;
}

/**
 * The reaction line under a post or a reply: a chip per emoji (press one to
 * react with it, or to take yours off) and a button that opens the picker.
 * Signed out ($canReact false): the chips only, as plain text. Nothing at
 * all when there is nothing to show and nobody may react.
 */
function post_react_bar_html(string $kind, int $id, array $groups, bool $canReact): string {
    if (!$groups && !$canReact) return '';
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE);
    $GLOBALS['pk_post_react_used'] = $GLOBALS['pk_post_react_used'] || $canReact;
    $out = '<div class="pr-bar' . ($kind === 'comment' ? ' pr-small' : '') . '" data-pr-kind="' . $h($kind) . '" data-pr-id="' . $id . '">';
    foreach ($groups as $g) {
        $who = post_react_who($g);
        $label = $g['e'] . ' ' . (int)$g['n'] . ($who !== '' ? ': ' . $who : '');
        $inner = $h($g['e']) . '<span class="pr-n">' . (int)$g['n'] . '</span>';
        if ($canReact) {
            $out .= '<button type="button" class="pr-chip' . ($g['mine'] ? ' mine' : '') . '" data-pr="chip" data-e="' . $h($g['e']) . '"'
                  . ' aria-pressed="' . ($g['mine'] ? 'true' : 'false') . '" aria-label="' . $h($label) . '" title="' . $h($who) . '">' . $inner . '</button>';
        } else {
            $out .= '<span class="pr-chip" role="img" aria-label="' . $h($label) . '"' . ($who !== '' ? ' title="' . $h($who) . '"' : '') . '>' . $inner . '</span>';
        }
    }
    if ($canReact) {
        $out .= '<button type="button" class="pr-add" data-pr="add" aria-haspopup="true" aria-expanded="false"'
              . ' aria-label="' . ($kind === 'comment' ? 'React to this reply' : 'React to this post') . '" title="React">'
              . '&#128578;<span aria-hidden="true">+</span></button>';
    }
    return $out . '</div>';
}
$GLOBALS['pk_post_react_used'] = $GLOBALS['pk_post_react_used'] ?? false;

/**
 * The one picker the page's reaction buttons share, printed by _footer.php
 * when a bar on the page can react. pk-post-react.js moves it under the
 * button that opened it.
 */
function post_react_picker_html(): string {
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE);
    $btn = fn($e, $name) => '<button type="button" class="pr-pick-e" data-e="' . $h($e) . '" aria-label="' . $h($name) . '" title="' . $h($name) . '">' . $h($e) . '</button>';
    $out = '<div class="pr-pick" id="prPick" role="dialog" aria-label="Pick a reaction" data-csrf="' . $h(csrf_token()) . '" hidden>'
         . '<div class="pr-quick">';
    foreach (DM_REACTIONS_QUICK as $e => $name) $out .= $btn($e, $name);
    $out .= '<button type="button" class="pr-more-btn" aria-expanded="false" aria-controls="prMore" aria-label="More emoji" title="More emoji">+</button></div>'
          . '<div class="pr-more" id="prMore" hidden>';
    foreach (DM_REACTIONS_MORE as $e => $name) $out .= $btn($e, $name);
    return $out . '</div></div>';
}

// ── Replies ──────────────────────────────────────────────────────────────────

/** Has $uid a stake in the post's replies (wrote it or replied), and have they muted it? */
function post_reply_state(PDO $db, int $post_id, int $uid): array {
    if ($uid <= 0 || $post_id <= 0) return ['involved' => false, 'muted' => false];
    $q = $db->prepare("SELECT (SELECT COUNT(*) FROM posts WHERE id = ? AND author_id = ?)
                            + (SELECT COUNT(*) FROM comments WHERE type = 'post' AND content_id = ? AND user_id = ?)");
    $q->execute([$post_id, $uid, $post_id, $uid]);
    $involved = (int)db_val($q) > 0;
    $m = $db->prepare('SELECT muted FROM post_reply_watch WHERE post_id = ? AND user_id = ?');
    $m->execute([$post_id, $uid]);
    $muted = (int)db_val($m) === 1;
    return ['involved' => $involved, 'muted' => $muted];
}

/** Mute or unmute replies to a post for one person. Muting drops any count waiting to be sent. */
function post_reply_mute_set(PDO $db, int $post_id, int $uid, bool $on): void {
    $db->prepare('INSERT INTO post_reply_watch (post_id, user_id, muted) VALUES (?, ?, ?)
                  ON CONFLICT (post_id, user_id) DO UPDATE SET muted = excluded.muted,
                      unsent = CASE WHEN excluded.muted = 1 THEN 0 ELSE unsent END')
       ->execute([$post_id, $uid, $on ? 1 : 0]);
}

/** The line under a post's replies with Mute replies / Unmute; empty for someone with no stake. */
function post_reply_mute_html(int $post_id, array $state): string {
    if (!$state['involved'] && !$state['muted']) return '';
    $muted = $state['muted'];
    return '<div class="pr-mute" data-pr-post="' . $post_id . '">'
         . '<span class="pr-mute-txt">' . ($muted ? 'You are not told about new replies to this post.' : 'You are told about new replies to this post.') . '</span> '
         . '<button type="button" class="pr-mute-btn" data-pr="mute" data-on="' . ($muted ? '0' : '1') . '" aria-pressed="' . ($muted ? 'true' : 'false') . '">'
         . ($muted ? '&#128276; Unmute replies' : '&#128277; Mute replies') . '</button></div>';
}

/** Where a reply is read: the league's Posts tab, or the home feed's month for a site post. */
function post_reply_link(array $post, int $comment_id): string {
    $anchor = '#cmt-' . $comment_id;
    if (!empty($post['league_id'])) return '/league.php?id=' . (int)$post['league_id'] . '&tab=posts' . $anchor;
    $month = substr((string)($post['created_at'] ?? ''), 0, 7);
    return '/' . (preg_match('/^\d{4}-\d{2}$/', $month) ? '?month=' . $month : '') . $anchor;
}

/** A reply's words for a notice: its text cut short, or what it carries. */
function post_reply_excerpt(array $c, int $max): string {
    $t = trim(preg_replace('/\s+/u', ' ', (string)($c['body'] ?? '')));
    if ($t === '') {
        $n = count(attachment_list($c['attachment'] ?? null));
        return $n > 1 ? '(' . $n . ' pictures)' : '(a picture)';
    }
    if (mb_strlen($t) <= $max) return $t;
    $cut = mb_substr($t, 0, $max);
    $sp = mb_strrpos($cut, ' ');
    return rtrim($sp !== false && $sp > $max * 0.6 ? mb_substr($cut, 0, $sp) : $cut, " ,.;:-") . '...';
}

/**
 * Tell people about a reply: comment.php calls it after saving a reply on a
 * post. The bell rows are written here; the emails and texts are sent by the
 * background drain it starts (cron_drain.php, post_reply_sweep()), so the
 * reply is not held up by a mail server.
 */
function post_reply_tell(PDO $db, int $post_id, int $comment_id, int $replier_id): void {
    if ($post_id <= 0 || $comment_id <= 0) return;
    try {
        $told = post_reply_tell_now($db, $post_id, $comment_id, $replier_id);
        if (in_array('counted', $told, true)) drain_queue_async();
    } catch (Throwable $e) {
        error_log('post_reply_tell: post ' . $post_id . ', reply ' . $comment_id . ': ' . $e->getMessage());
    }
}

/** The post with its league's name, or null. */
function _post_reply_post(PDO $db, int $post_id): ?array {
    $q = $db->prepare('SELECT p.id, p.title, p.league_id, p.author_id, p.hidden, p.is_rules_post, p.created_at, l.name AS league_name
                         FROM posts p LEFT JOIN leagues l ON l.id = p.league_id WHERE p.id = ?');
    $q->execute([$post_id]);
    $row = db_one($q);
    return $row ?: null;
}

/** May this account still be told about the post: an account that can see it and has not hidden it. */
function _post_reply_may_tell(PDO $db, array $post, int $uid): ?array {
    $u = $db->prepare('SELECT id, role, preferred_contact, notify_prefs FROM users WHERE id = ?');
    $u->execute([$uid]);
    $user = db_one($u);
    if (!$user) return null;
    if (!post_is_visible_to($db, $post, $uid, ($user['role'] ?? '') === 'admin')) return null;
    $hid = $db->prepare('SELECT 1 FROM user_post_hidden WHERE user_id = ? AND post_id = ?');
    $hid->execute([$uid, (int)$post['id']]);
    if (db_val($hid)) return null;
    return $user;
}

/**
 * The subject, bell text, text message and email for a reply notice. $n > 1:
 * a summary of $n replies, $c the latest.
 */
function post_reply_message(array $post, array $c, string $who, int $n, bool $outbound = true): array {
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE);
    $link = post_reply_link($post, (int)$c['id']);
    $url = rtrim(get_site_url(), '/') . $link;
    $short = $url;
    if ($outbound && get_setting('url_shortener_enabled') === '1') { require_once __DIR__ . '/sms.php'; $short = shorten_url($url); }
    $title = (string)$post['title'];
    $where = !empty($post['league_name']) ? ' in ' . $post['league_name'] : '';
    $words = post_reply_excerpt($c, 140);
    if ($n > 1) {
        $subject = $n . ' new replies on "' . $title . '"';
        $line = $n . ' new replies on "' . $title . '"' . $where . ', the latest from ' . $who . ': "' . $words . '"';
        $sms = $line . ' Read them: ' . $short;
        $lead = '<p><strong>' . $n . ' new replies</strong> on <strong>' . $h($title) . '</strong>' . $h($where) . '. The latest, from <strong>' . $h($who) . '</strong>:</p>';
        $cta = 'Read the replies';
    } else {
        $subject = $who . ' replied on "' . $title . '"';
        $line = $who . ' replied on "' . $title . '"' . $where . ': "' . $words . '"';
        $sms = $line . ' Read it: ' . $short;
        $lead = '<p><strong>' . $h($who) . '</strong> replied on <strong>' . $h($title) . '</strong>' . $h($where) . ':</p>';
        $cta = 'Read the reply';
    }
    $html = $lead
          . '<blockquote style="margin:.5rem 0 1rem;padding:.5rem .9rem;border-left:3px solid #cbd5e1;color:#334155">' . nl2br($h(post_reply_excerpt($c, 600))) . '</blockquote>'
          . '<p><a href="' . $h($url) . '">' . $cta . '</a></p>'
          . '<p style="color:#64748b;font-size:.85em">You get these because you wrote or replied to this post, at most one email or text an hour for it. To stop them, press Mute replies under the post, or turn off Replies to posts in your Settings.</p>';
    return ['subject' => $subject, 'inbox' => $who . ': "' . post_reply_excerpt($c, 300) . '"',
            'sms' => $sms, 'html' => $html, 'link' => $link, 'line' => $line];
}

/** Would an email or text about this reach the person at all? Site switch, their category, their channel. */
function _post_reply_outbound_on(array $user): bool {
    if (get_setting('notifications_enabled', '0') !== '1') return false;
    if (($user['preferred_contact'] ?? '') === 'none') return false;
    require_once __DIR__ . '/_notifications.php';
    return user_notify_pref_enabled($user, 'post_reply');
}

/**
 * Tell everyone with a stake in the post about one reply: a bell row each,
 * and for those who get emails or texts, the reply is counted
 * (post_reply_watch.unsent) for post_reply_sweep() to send, now if their
 * last one about this post was over an hour ago, else when the hour is up.
 * Returns user id => 'counted' or 'bell' (no email or text for them).
 */
function post_reply_tell_now(PDO $db, int $post_id, int $comment_id, int $replier_id): array {
    require_once __DIR__ . '/_notifications.php';
    $post = _post_reply_post($db, $post_id);
    if (!$post) return [];
    $cq = $db->prepare("SELECT c.id, c.body, c.attachment, c.user_id, u.username FROM comments c JOIN users u ON u.id = c.user_id
                         WHERE c.id = ? AND c.type = 'post' AND c.content_id = ?");
    $cq->execute([$comment_id, $post_id]);
    $c = db_one($cq);
    if (!$c) return [];
    // The name the post's league shows for the replier (issue 210).
    $who = event_guest_name_text((string)$c['username'], league_names($db, (int)($post['league_id'] ?? 0)));

    $to = [];
    if (!empty($post['author_id'])) $to[(int)$post['author_id']] = true;
    $rq = $db->prepare("SELECT DISTINCT user_id FROM comments WHERE type = 'post' AND content_id = ?");
    $rq->execute([$post_id]);
    foreach ($rq->fetchAll(PDO::FETCH_COLUMN) as $rid) $to[(int)$rid] = true;
    unset($to[$replier_id], $to[(int)$c['user_id']]);
    if (!$to) return [];

    $mq = $db->prepare('SELECT user_id FROM post_reply_watch WHERE post_id = ? AND muted = 1');
    $mq->execute([$post_id]);
    foreach ($mq->fetchAll(PDO::FETCH_COLUMN) as $mid) unset($to[(int)$mid]);

    $one = post_reply_message($post, $c, $who, 1, false);
    $told = [];
    foreach (array_keys($to) as $uid) {
        $user = _post_reply_may_tell($db, $post, $uid);
        if (!$user) continue;
        notify_user_direct($db, $uid, 'post_reply', $one['subject'], $one['inbox'], $one['link'], null, null, false);
        if (!_post_reply_outbound_on($user)) { $told[$uid] = 'bell'; continue; }
        $db->prepare('INSERT INTO post_reply_watch (post_id, user_id, unsent, last_comment_id) VALUES (?, ?, 1, ?)
                      ON CONFLICT (post_id, user_id) DO UPDATE SET unsent = unsent + 1, last_comment_id = excluded.last_comment_id')
           ->execute([$post_id, $uid, $comment_id]);
        $told[$uid] = 'counted';
    }
    return $told;
}

/**
 * Send one email or text per person for the replies counted for them, when
 * their last one about that post was over an hour ago (or never). Run by the
 * background drain after a reply and by cron. Returns how many were sent.
 */
function post_reply_sweep(PDO $db, int $limit = 200): int {
    require_once __DIR__ . '/_notifications.php';
    $cut = gmdate('Y-m-d H:i:s', time() - POST_REPLY_GAP_SECONDS);
    $q = $db->prepare('SELECT post_id, user_id, unsent, last_comment_id FROM post_reply_watch
                        WHERE unsent > 0 AND muted = 0 AND (last_sent_at IS NULL OR last_sent_at <= ?) LIMIT ?');
    $q->bindValue(1, $cut);
    $q->bindValue(2, $limit, PDO::PARAM_INT);
    $q->execute();
    $rows = $q->fetchAll();
    $sent = 0;
    foreach ($rows as $r) {
        $pid = (int)$r['post_id']; $uid = (int)$r['user_id']; $n = (int)$r['unsent'];
        // Claim it: only the run that clears this count sends. A reply saved
        // in between changes the count, and the next run takes it.
        $cl = $db->prepare('UPDATE post_reply_watch SET unsent = 0, last_sent_at = ? WHERE post_id = ? AND user_id = ? AND unsent = ? AND muted = 0');
        $cl->execute([gmdate('Y-m-d H:i:s'), $pid, $uid, $n]);
        if ($cl->rowCount() !== 1) continue;
        $post = _post_reply_post($db, $pid);
        if (!$post) continue;
        $user = _post_reply_may_tell($db, $post, $uid);
        if (!$user || !_post_reply_outbound_on($user)) continue;
        $cq = $db->prepare("SELECT c.id, c.body, c.attachment, u.username FROM comments c JOIN users u ON u.id = c.user_id
                             WHERE c.type = 'post' AND c.content_id = ? AND c.user_id <> ? AND c.id <= ? ORDER BY c.id DESC LIMIT 1");
        $cq->execute([$pid, $uid, (int)$r['last_comment_id']]);
        $c = db_one($cq);
        if (!$c) continue;   // the replies were deleted
        $m = post_reply_message($post, $c, event_guest_name_text((string)$c['username'], league_names($db, (int)($post['league_id'] ?? 0))), $n, true);
        notify_user_direct($db, $uid, 'post_reply', $m['subject'], $m['inbox'], $m['link'], $m['sms'], $m['html'], true, false);
        $sent++;
    }
    return $sent;
}
