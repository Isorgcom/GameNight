<?php
/**
 * Sending a league post to the league's members (v1.53.0, issue 174).
 *
 * gn_league_post_notify() (svc/leagues.php) queues one league_post_sends row
 * per person and starts the background drain; league_post_drain() here sends
 * them, from cron_drain.php straight away and from cron.php's sweep as the
 * fallback. Each row is claimed before it is sent, so two runs never send it
 * twice, and it is sent once only: a failure is recorded, not retried.
 *
 * A member with an account goes through notify_user_direct(): the bell
 * notice always, the email or text by their own preference unless they have
 * turned League news off. A pending contact (added, not joined) is reached by
 * the details the host typed, the way their invitation was
 * (gn_league_invite_route()), with the post's public link, since they cannot
 * sign in to the league page.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_notifications.php';
require_once __DIR__ . '/svc/leagues.php';

/** The post's text, plain, cut to $max characters at a word. */
function league_post_excerpt(string $html, int $max): string {
    $t = preg_replace('/\s+/u', ' ', trim(html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', ' ', $html)), ENT_QUOTES | ENT_HTML5)));
    if (mb_strlen($t) <= $max) return $t;
    $cut = mb_substr($t, 0, $max);
    $sp = mb_strrpos($cut, ' ');
    return rtrim($sp !== false && $sp > $max * 0.6 ? mb_substr($cut, 0, $sp) : $cut, " ,.;:-") . '...';
}

/** The post's HTML with site-relative links and pictures made absolute, for an email. */
function league_post_email_html(string $html): string {
    $base = rtrim(get_site_url(), '/');
    return preg_replace('#\b(src|href)=(["\'])/(?!/)#i', '$1=$2' . $base . '/', $html);
}

/**
 * The email subject, text and email body for one post, and the link in them.
 * $public: the person cannot sign in to the league page (a pending contact).
 */
function league_post_message(array $post, string $league, bool $public, string $join_url = ''): array {
    $base = rtrim(get_site_url(), '/');
    $url = $public ? $base . '/post_public.php?token=' . $post['share_token']
                   : $base . '/league.php?id=' . (int)$post['league_id'] . '&tab=posts#post-' . (int)$post['id'];
    $short = $url;
    if (get_setting('url_shortener_enabled') === '1') { require_once __DIR__ . '/sms.php'; $short = shorten_url($url); }
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE);
    $title = (string)$post['title'];
    $subject = $league . ': ' . $title;
    $sms = $league . ': ' . $title . '. ' . league_post_excerpt((string)$post['content'], 120) . ' Read it: ' . $short;
    $html = '<p style="color:#64748b;margin:0 0 .5rem">A post from <strong>' . $h($league) . '</strong></p>'
          . '<h2 style="margin:0 0 .75rem">' . $h($title) . '</h2>'
          . '<div>' . league_post_email_html((string)$post['content']) . '</div>'
          . '<p style="margin-top:1.25rem"><a href="' . $h($url) . '">Read it on ' . $h(get_setting('site_name', 'Game Night')) . '</a></p>'
          . ($join_url !== '' ? '<p style="color:#64748b">You have been invited to join ' . $h($league) . '. <a href="' . $h($join_url) . '">Join the league</a></p>' : '');
    return ['subject' => $subject, 'sms' => $sms, 'html' => $html, 'url' => $url,
            'inbox' => league_post_excerpt((string)$post['content'], 300)];
}

/**
 * Send what is waiting, at most $limit people. Returns how many were handled.
 * Nothing is sent while the site's notifications are switched off: the rows
 * wait for the switch.
 */
function league_post_drain(PDO $db, int $limit = 100): int {
    if (get_setting('notifications_enabled', '0') !== '1') return 0;
    $rows = $db->query('SELECT id, post_id, league_member_id, user_id, host_send_id FROM league_post_sends
                        WHERE attempted_at IS NULL ORDER BY id LIMIT ' . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC);
    $done = 0; $posts = [];
    $claim = $db->prepare('UPDATE league_post_sends SET attempted_at = CURRENT_TIMESTAMP WHERE id = ? AND attempted_at IS NULL');
    $mark  = $db->prepare('UPDATE league_post_sends SET result = ? WHERE id = ?');
    foreach ($rows as $r) {
        $claim->execute([(int)$r['id']]);
        if ($claim->rowCount() !== 1) continue;
        $done++;
        $pid = (int)$r['post_id'];
        if (!array_key_exists($pid, $posts)) {
            $ps = $db->prepare('SELECT p.id, p.title, p.content, p.league_id, p.hidden, p.share_token, l.name AS league_name
                                FROM posts p JOIN leagues l ON l.id = p.league_id WHERE p.id = ?');
            $ps->execute([$pid]);
            $posts[$pid] = db_one($ps, PDO::FETCH_ASSOC) ?: null;
        }
        $post = $posts[$pid];
        $ms = $db->prepare('SELECT * FROM league_members WHERE id = ?');
        $ms->execute([(int)$r['league_member_id']]);
        $m = db_one($ms, PDO::FETCH_ASSOC);
        // Hidden or deleted since, or the person has left the league (or
        // joined, or been removed): nothing goes out.
        if (!$post || (int)$post['hidden'] === 1 || !$m || (int)$m['league_id'] !== (int)$post['league_id']
            || ($r['user_id'] !== null ? (int)$m['user_id'] !== (int)$r['user_id'] : $m['user_id'] !== null)) {
            $mark->execute(['dropped', (int)$r['id']]);
            continue;
        }
        try {
            $result = $r['user_id'] !== null ? league_post_send_account($db, $post, (int)$r['user_id'])
                                             : league_post_send_pending($db, $post, $m, (int)$r['host_send_id']);
        } catch (Throwable $e) {
            error_log('[GameNight] League post send failed (post ' . $pid . ', member ' . (int)$r['league_member_id'] . '): ' . $e->getMessage());
            $result = 'failed';
        }
        $mark->execute([$result, (int)$r['id']]);
    }
    return $done;
}

/** One member with an account: the bell, and the email or text unless League news is off. */
function league_post_send_account(PDO $db, array $post, int $user_id): string {
    $us = $db->prepare('SELECT id, username, notify_prefs FROM users WHERE id = ?');
    $us->execute([$user_id]);
    $u = db_one($us, PDO::FETCH_ASSOC);
    if (!$u) return 'dropped';
    $msg = league_post_message($post, (string)$post['league_name'], false);
    $muted = !user_notify_pref_enabled($u, 'league_post');
    $from = league_post_log_mark($db);
    $GLOBALS['_last_notification_error'] = null;
    notify_user_direct($db, $user_id, 'league_post', $msg['subject'], $msg['inbox'],
        '/league.php?id=' . (int)$post['league_id'] . '&tab=posts#post-' . (int)$post['id'], $msg['sms'], $msg['html']);
    if ($muted) return 'muted';
    return league_post_outcome($db, $from, (string)$u['username'], get_last_notification_error());
}

/** Where the send log stands before a send. */
function league_post_log_mark(PDO $db): int {
    try { return (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM sms_log')->fetchColumn(); } catch (Throwable $e) { return 0; }
}

/**
 * How one send went, read from the send log rows it wrote: sent; bell (an
 * account with no email or text to send to, so only the bell notice);
 * queued (the mail server could not be reached and the email waits in the
 * retry queue, which sends it later); failed.
 */
function league_post_outcome(PDO $db, int $from, string $name, ?string $err): string {
    $st = $db->prepare("SELECT status FROM sms_log WHERE id > ? AND direction = 'outbound' AND LOWER(username) = LOWER(?)");
    $st->execute([$from, $name]);
    $statuses = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$statuses) return $err !== null ? 'failed' : 'bell';
    if ($err === null) return 'sent';
    return (in_array('queued', $statuses, true) && !in_array('failed', $statuses, true)) ? 'queued' : 'failed';
}

/** One pending contact: by the details the host typed, with the public link. */
function league_post_send_pending(PDO $db, array $post, array $m, int $host_send_id): string {
    $route = gn_league_invite_route($db, $m);
    if ($route['channel'] === null || empty($post['share_token'])) return 'skipped';
    $to = $route['to'];
    $join = '';
    if (!empty($m['invite_token'])) $join = rtrim(get_site_url(), '/') . '/league_invite.php?token=' . $m['invite_token'];
    $msg = league_post_message($post, (string)$post['league_name'], true, $join);
    $from = league_post_log_mark($db);
    $GLOBALS['_last_notification_error'] = null;
    notif_log_context(null, $to['name'], 'league_post');
    send_notification($to['name'], $to['email'], $to['phone'], $to['pref'], $msg['subject'], $msg['sms'], $msg['html']);
    notif_log_context(null, null);
    $err = get_last_notification_error();
    // Texts count toward the host's usage, as a message to event guests does.
    if ($host_send_id > 0) {
        try {
            $tq = $db->prepare("SELECT COUNT(*) FROM sms_log WHERE id > ? AND direction = 'outbound' AND provider <> 'email' AND LOWER(username) = LOWER(?)");
            $tq->execute([$from, $to['name']]);
            $tn = (int)db_val($tq);
            if ($tn > 0) $db->prepare('UPDATE host_sends SET texts = texts + ? WHERE id = ?')->execute([$tn, $host_send_id]);
        } catch (Throwable $e) { /* usage counting never blocks delivery */ }
    }
    $out = league_post_outcome($db, $from, (string)$to['name'], $err);
    return $out === 'bell' ? 'skipped' : $out;
}
