<?php
/**
 * Public, token-based event page — lets an invitee view event details, see who's coming,
 * and set/change their RSVP WITHOUT logging in. URL: /event.php?token=<rsvp_token>
 *
 * The token is the per-invitee event_invites.rsvp_token (same one used by rsvp.php). It only
 * exposes display names + RSVP state — never emails or phone numbers. RSVP buttons link to
 * rsvp.php (confirm-on-POST) which redirects back here with &just=<value> after applying.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';

session_start_safe();

$db         = get_db();
$token      = trim($_GET['token'] ?? '');
$just       = strtolower(trim($_GET['just'] ?? ''));
$site_name  = get_setting('site_name', 'Game Night');
$allowMaybe = get_setting('allow_maybe_rsvp', '1') === '1';
$validRsvp  = array_merge(['yes', 'no'], $allowMaybe ? ['maybe'] : []);

// ── Render a simple branded page (shared by error + main views) ──────────────
function ev_show_simple(string $heading, string $body, string $type = 'error'): void {
    global $site_name;
    $color = $type === 'success' ? 'var(--fg-16a34a, #16a34a)' : 'var(--fg-dc2626, #dc2626)';
    $bg    = $type === 'success' ? 'var(--bg-f0fdf4, #f0fdf4)' : 'var(--bg-fef2f2, #fef2f2)';
    ?><!DOCTYPE html>
<html lang="en"><head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($heading) ?> &ndash; <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
</head>
<body style="display:flex;align-items:center;justify-content:center;min-height:100vh;min-height:100dvh;padding:1rem">
    <div style="max-width:480px;width:100%;text-align:center">
        <div style="background:<?= $bg ?>;border:2px solid <?= $color ?>;border-radius:12px;padding:2rem 1.5rem;margin-bottom:1.5rem">
            <h1 style="font-size:1.5rem;color:<?= $color ?>;margin:0 0 .75rem"><?= htmlspecialchars($heading) ?></h1>
            <div style="font-size:1rem;color:var(--fg-334155, #334155);line-height:1.6"><?= $body ?></div>
        </div>
        <a href="/" style="color:var(--fg-2563eb, #2563eb);text-decoration:none;font-size:.9rem">Go to <?= htmlspecialchars($site_name) ?></a>
    </div>
</body></html><?php
}

// ── Canonical logged-in event page: /event.php?id=<event_id> ─────────────────
// The shareable, bookmarkable home for an event. Notification links and the
// modal's copy-link land here. Managers get shortcut buttons; invite management
// stays in the calendar modal / editor.
$page_eid = (int)($_GET['id'] ?? 0);
if ($token === '' && $page_eid > 0) {
    $current = current_user();
    if (!$current) {
        header('Location: /login.php?redirect=' . urlencode('/event.php?id=' . $page_eid));
        exit;
    }
    $isAdmin = $current['role'] === 'admin';

    $vis = event_visibility_sql('e', (int)$current['id']);
    $evq = $db->prepare("SELECT e.*, l.name AS league_name FROM events e
                         LEFT JOIN leagues l ON l.id = e.league_id
                         WHERE e.id = ? AND {$vis['sql']}");
    $evq->execute(array_merge([$page_eid], $vis['params']));
    $ev = $evq->fetch();
    $evq->closeCursor();
    if (!$ev) {
        // A game its league lists on the league's public page (v1.54.2): the
        // join view for it there, which shows only what that list shows.
        // Anything else stays "not found", so this is no oracle for other events.
        $siteToday = (new DateTime('now', new DateTimeZone(get_setting('timezone', 'UTC'))))->format('Y-m-d');
        $pl = $db->prepare("SELECT l.slug FROM events e JOIN leagues l ON l.id = e.league_id
                             WHERE e.id = ? AND l.public_page = 1 AND l.is_hidden = 0 AND l.slug IS NOT NULL AND l.slug <> ''
                               AND e.visibility IN ('league', 'public') AND e.cancelled_at IS NULL
                               AND COALESCE(NULLIF(e.end_date, ''), e.start_date) >= ?");
        $pl->execute([$page_eid, $siteToday]);
        $plSlug = (string)(db_val($pl) ?: '');
        if ($plSlug !== '' && preg_match('/^[a-z0-9-]{1,60}$/', $plSlug)) {
            header('Location: /league/' . $plSlug . '?event=' . $page_eid);
            exit;
        }
        http_response_code(404);
        ev_show_simple('Event not found', 'This event does not exist or you do not have access to it.');
        exit;
    }

    // What the viewer may do here (issue 206). $canManage is "has the host's
    // view": at least one ability. Each control asks for its own.
    $evRights  = event_rights($db, $page_eid, (int)$current['id'], $isAdmin);
    $canManage = $evRights['any'];
    $canGuests = $evRights['guests']; $canSend = $evRights['send']; $canEdit = $evRights['edit']; $canGame = $evRights['game']; $canFull = $evRights['full'];
    // The host's invite design, for the QR poster (and the link to its editor).
    require_once __DIR__ . '/_invite_design.php';
    $design = invite_design_decode($ev['invite_design'] ?? null, $page_eid);
    // Cancelled (cancel_event_keep): the page stays as a record the host can
    // duplicate, with RSVPs, edits, the game and invitations switched off.
    $evCancelled = !empty($ev['cancelled_at']);
    $evUpcoming  = (string)$ev['start_date'] >= (new DateTime('now', new DateTimeZone(get_setting('timezone', 'UTC'))))->format('Y-m-d');

    // "Run a poker game" (v1.40.0): an event that is not a poker game gave its
    // host no way to the game console short of finding the switch in the
    // editor. This turns poker on through the editor's own save (the same path
    // the API uses, so the game is created with the host's usual settings) and
    // opens Manage Game.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'start_poker') {
        if (!csrf_verify() || !($canEdit && $canGame) || $evCancelled) {
            http_response_code(403);
            ev_show_simple('Not allowed', 'Only the event\'s host can turn on a poker game, and not on a cancelled event.');
            exit;
        }
        if ((int)$ev['is_poker'] !== 1) {
            require_once __DIR__ . '/svc/events.php';
            $res = gn_event_update($db, gn_web_actor($current), $page_eid, ['is_poker' => true]);
            if (empty($res['ok'])) {
                http_response_code(400);
                ev_show_simple('Could not start a poker game', (string)($res['message'] ?? 'Open Edit and turn on Poker game there.'));
                exit;
            }
            db_log_activity((int)$current['id'], "turned on a poker game for event id: $page_eid");
        }
        header('Location: /checkin.php?event_id=' . $page_eid);
        exit;
    }

    // Played online: the connected app, the game as this side knows it, and
    // (for managers) everything "Set up the table" would send, so the page
    // and the endpoint agree before the button is pressed. $ftApp is the row
    // whether or not it holds a key; the preview says when it does not.
    $ftApp = null; $ftGame = null; $ftPre = null; $ftLinks = ['join' => '', 'rail' => ''];
    $ftGameKey = 'holdem'; $ftLimit = 'no'; $ftGameLabel = '';
    if (!empty($ev['online_app_id']) && (int)$ev['is_poker'] === 1) {
        require_once __DIR__ . '/_poker_helpers.php';
        require_once __DIR__ . '/_finaltable.php';
        $fa = $db->prepare("SELECT id, slug, name, base_url, enabled, (api_key IS NOT NULL AND api_key <> '') AS has_key FROM sso_apps WHERE id = ?");
        $fa->execute([(int)$ev['online_app_id']]);
        $ftApp = $fa->fetch() ?: null;
        $fa->closeCursor();
        if ($ftApp) {
            $ftGame  = finaltable_game_for_event($db, $page_eid);
            if ($ftGame) $ftLinks = finaltable_links($ftApp, $ftGame);
            $ftLive  = $ftGame && in_array($ftGame['status'], ['registering', 'running'], true);
            if ($canGame && !$ftLive) $ftPre = finaltable_setup_preview($db, $ev, (int)$current['id']);
            // The game and betting: what the table plays once it exists, else
            // what the organiser picked, else Hold'em no-limit.
            [$ftGameKey, $ftLimit] = finaltable_game_of($ev, $ftLive ? $ftGame : null);
            $ftGameLabel = finaltable_game_label($ftGameKey, $ftLimit);
        }
    }

    // Viewer-tz labels (same helper the token page uses further down)
    $_evt2    = event_public_time_labels($ev['start_date'], $ev['start_time'] ?? null, $ev['end_time'] ?? null, (int)$current['id']);
    $date_lbl2 = $_evt2['date_lbl'];
    $time_lbl2 = $_evt2['time_lbl'];

    // Roster + my own invite row
    $att = $db->prepare("SELECT id, username, user_id, rsvp, rsvp_note, approval_status FROM event_invites
                         WHERE event_id = ? AND occurrence_date IS NULL
                         ORDER BY COALESCE(sort_order, 999999), username");
    $att->execute([$page_eid]);
    $going = []; $maybe = []; $pendingR = []; $declined = []; $myInv = null;
    $capUsed = 0;
    foreach ($att->fetchAll() as $a) {
        // My row is the one with my account id (v1.45.2), never one that
        // only shares my name: a typed-in guest's row is that guest's.
        if ((int)($a['user_id'] ?? 0) === (int)$current['id']) $myInv = $a;
        if (($a['approval_status'] ?? 'approved') !== 'approved') continue;
        switch (strtolower((string)($a['rsvp'] ?? ''))) {
            case 'yes':   $going[]    = $a['username']; break;
            case 'maybe': $maybe[]    = $a['username']; break;
            case 'no':    $declined[] = $a['username']; break;
            default:      $pendingR[] = $a['username']; break;
        }
    }

    // Poker capacity for the meta line
    $psq = $db->prepare('SELECT seats_per_table, num_tables, game_type FROM poker_sessions WHERE event_id = ?');
    $psq->execute([$page_eid]);
    $psRow = $psq->fetch();
    $psq->closeCursor();
    $isTournament = $psRow && (($psRow['game_type'] ?? '') === 'tournament');

    // Entry ticket the viewer holds for THIS event (won at a satellite game).
    $myTicket = null;
    try {
        $tq = $db->prepare("SELECT t.value_cents, e2.title AS source_title
                            FROM poker_entry_tickets t
                            JOIN poker_sessions sps ON sps.id = t.source_session_id
                            LEFT JOIN events e2 ON e2.id = sps.event_id
                            WHERE t.target_event_id = ? AND t.status = 'issued' AND t.user_id = ?
                            LIMIT 1");
        $tq->execute([$page_eid, (int)$current['id']]);
        $myTicket = $tq->fetch() ?: null;
        $tq->closeCursor();
    } catch (Exception $e) { /* pre-migration DB */ }

    // Comments (registered users only, newest last — same order as the modal)
    $cq = $db->prepare("SELECT c.id, c.user_id, c.body, c.attachment, c.created_at, u.username, u.avatar_path
                        FROM comments c JOIN users u ON u.id = c.user_id
                        WHERE c.type = 'event' AND c.content_id = ?
                        ORDER BY c.created_at ASC, c.id ASC");
    $cq->execute([$page_eid]);
    $comments = $cq->fetchAll();

    $csrf     = csrf_token();
    $occDateQ = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'] ?? '') ? $_GET['date'] : $ev['start_date'];
    $selfUrl  = '/event.php?id=' . $page_eid;
    $calUrl   = '/calendar.php?m=' . urlencode(substr($occDateQ, 0, 7)) . '&date=' . urlencode($occDateQ);
    $myRsvp   = $myInv ? strtolower((string)($myInv['rsvp'] ?? '')) : '';
    // Held for a later wave of invitations: not invited yet, so this page
    // treats them as anyone else who can see the event.
    if ($myInv && ($myInv['approval_status'] ?? '') === 'held') { $myInv = null; $myRsvp = ''; }
    $isInvited   = $myInv !== null;
    $isPendingMe = $myInv && ($myInv['approval_status'] ?? 'approved') === 'pending';
    $isWaitMe    = $myInv && ($myInv['approval_status'] ?? 'approved') === 'waitlisted';
    // First to say yes: a waiting guest said Yes after the last seat and can
    // still change that answer; an invited guest is told how seats are given.
    $evSeatCap   = event_capacity($db, $page_eid);
    $evFirstYes  = $evSeatCap['mode'] === 'first_yes';
    $evSeatsMe   = $evFirstYes ? event_seats_label($evSeatCap, (int)($ev['is_poker'] ?? 0) === 1) : null;
    $isCreator   = (int)$ev['created_by'] === (int)$current['id'];
    $notifsEnabled = get_setting('notifications_enabled', '0') === '1';
    // On the FinalTable guest list: managers, and approved invitees by account id.
    $ftIsRoster = false;
    if ($ftApp) {
        $ftIsRoster = $canGame;
        if (!$ftIsRoster) {
            $rq2 = $db->prepare("SELECT 1 FROM event_invites WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'approved' AND user_id = ?");
            $rq2->execute([$page_eid, (int)$current['id']]);
            $ftIsRoster = (bool)$rq2->fetchColumn();
            $rq2->closeCursor();
        }
    }

    // Place on the waiting list, in the order the list moves up.
    $waitPos = $isWaitMe ? (int)(event_seat_place($db, (int)$myInv['id']) ?? 0) : 0;

    // My scheduled reminder offsets, split by state: pending rows can still be
    // cancelled (dropdown toggles them off); sent ones are locked history.
    $remPending = [];
    $remSent    = [];
    if ($isInvited) {
        try {
            $rq = $db->prepare("SELECT payload FROM pending_notifications
                                WHERE event_id = ? AND user_id = ? AND notify_type = 'reminder' AND attempted_at IS NULL");
            $rq->execute([$page_eid, (int)$current['id']]);
            foreach ($rq->fetchAll(PDO::FETCH_COLUMN) as $pl) {
                $o = (int)((json_decode((string)$pl, true) ?: [])['offset_minutes'] ?? 0);
                if ($o > 0) $remPending[$o] = true;
            }
            $sq = $db->prepare("SELECT notification_type FROM event_notifications_sent
                                WHERE event_id = ? AND user_identifier = ? AND notification_type LIKE 'reminder_%'");
            $sq->execute([$page_eid, strtolower($current['username'])]);
            foreach ($sq->fetchAll(PDO::FETCH_COLUMN) as $tag) {
                $o = (int)substr($tag, strlen('reminder_'));
                if ($o > 0) $remSent[$o] = true;
            }
        } catch (Throwable $e) {}
    }

    // Who runs it, for the line under the date: the host, then the co-hosts,
    // those on the guest list and those who are not playing alike (TheYeti,
    // PCF post 3004862). Names as the league shows them.
    $evHostName = ''; $evCoNames = []; $evIAmCohost = false;
    try {
        $hq = $db->prepare('SELECT username FROM users WHERE id = ?');
        $hq->execute([(int)$ev['created_by']]);
        $evHostName = (string)(db_val($hq) ?: '');
        $hostNames = event_league_names($db, $page_eid);
        $coSeen = [];
        $cq = $db->prepare("SELECT username, user_id FROM event_invites
                             WHERE event_id = ? AND occurrence_date IS NULL AND event_role = 'manager'
                               AND COALESCE(approval_status, 'approved') IN ('approved', 'waitlisted')
                             ORDER BY sort_order, id");
        $cq->execute([$page_eid]);
        $coRows = $cq->fetchAll();
        foreach (event_cohosts_list($db, $page_eid) as $c) $coRows[] = ['username' => $c['username'], 'user_id' => $c['user_id']];
        foreach ($coRows as $c) {
            $uid = (int)($c['user_id'] ?? 0);
            $key = $uid > 0 ? 'u' . $uid : 'n' . strtolower(trim((string)$c['username']));
            if (isset($coSeen[$key]) || ($uid > 0 && $uid === (int)$ev['created_by'])) continue;
            $coSeen[$key] = true;
            if ($uid > 0 && $uid === (int)$current['id']) $evIAmCohost = true;
            $evCoNames[] = event_guest_name_text((string)$c['username'], $hostNames);
        }
        if ($evHostName !== '') $evHostName = event_guest_name_text($evHostName, $hostNames);
    } catch (Throwable $e) { error_log('event.php hosts line: ' . $e->getMessage()); }

    // Host messages ("final details"): history for everyone, compose/delete for managers.
    $evMsgs = [];
    try {
        $mq = $db->prepare("SELECT m.id, m.subject, m.body_html, m.audience, m.created_at, m.attachment_name, m.attachment_file, u.username AS author
                            FROM event_messages m LEFT JOIN users u ON u.id = m.created_by
                            WHERE m.event_id = ? ORDER BY m.created_at DESC, m.id DESC");
        $mq->execute([$page_eid]);
        $evMsgs = $mq->fetchAll();
    } catch (Throwable $e) {}
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($ev['title']) ?> &ndash; <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <?= invite_design_head($design) ?>
    <style>
        .evp-wrap { max-width: 640px; margin: 1.25rem auto 2rem; padding: 0 1rem; }
        .evp-card { background:var(--bg-ffffff, #ffffff); border:1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius:12px; padding:1.5rem; }
        .evp-meta { color:var(--fg-475569, #475569); font-size:.95rem; margin-bottom:.15rem; }
        .evp-hosts { color:var(--fg-475569, #475569); font-size:.88rem; margin-top:.25rem; }
        .evp-hosts strong { color:var(--fg-334155, #334155); font-weight:600; }
        .evp-you-cohost { display:inline-block; margin-left:.4rem; background:var(--bg-ede9fe, #ede9fe); color:var(--fg-5b21b6, #5b21b6); border-radius:4px; padding:.05rem .45rem; font-size:.72rem; font-weight:600; white-space:nowrap; }
        .evp-comment { border-top:1px solid var(--bd-f1f5f9, #f1f5f9); padding:.55rem 0; }
        .evp-comment .who { font-weight:600; font-size:.85rem; color:var(--fg-334155, #334155); }
        .evp-comment .when { color:var(--fg-64748b, #64748b); font-size:.75rem; margin-left:.4rem; }
        .evp-comment .body { font-size:.9rem; color:var(--fg-334155, #334155); margin-top:.15rem; white-space:pre-wrap; }
        /* The "not set up yet" call-to-action, checkin.php's warning palette. */
        .pk-setup-cta{display:flex;align-items:center;gap:.75rem;flex-wrap:wrap;margin:0;padding:.7rem .9rem;
            background:var(--bg-fffbeb, #fffbeb);border:1.5px solid #f59e0b;border-left-width:5px;border-radius:8px}
        .pk-setup-cta-txt{flex:1 1 240px;min-width:0;font-size:.82rem;color:var(--fg-92400e, #92400e);line-height:1.4}
        .pk-setup-cta-txt b{display:block;font-size:.9rem;color:var(--fg-b45309, #b45309)}
        .pk-setup-cta button{flex:0 0 auto;border:none;background:#d97706;color:#fff;border-radius:6px;
            padding:.45rem 1rem;font-size:.82rem;font-weight:700;cursor:pointer}
        .pk-setup-cta button:hover{background:#b45309}
        .pk-setup-cta button[disabled]{opacity:.5;cursor:default}
        .ft-head{font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-64748b, #64748b);margin-bottom:.45rem}
        .ft-status{font-size:.9rem;color:var(--fg-334155, #334155);line-height:1.5}
        .ft-row{display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.6rem;align-items:center}
        .ft-ent{display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;font-size:.85rem;color:var(--fg-475569, #475569);padding:.2rem 0;border-top:1px solid var(--bd-f1f5f9, #f1f5f9)}
        .ft-ent:first-child{border-top:0}
        .ft-ent .n{flex:1;min-width:0;font-weight:600;color:var(--fg-334155, #334155)}
        .ft-ent .c{font-variant-numeric:tabular-nums}
        .ft-ent .out{color:var(--fg-64748b, #64748b);text-decoration:line-through}
        .ft-mini{border:1px solid var(--bd-cbd5e1, #cbd5e1);background:var(--bg-ffffff, #ffffff);color:var(--fg-334155, #334155);border-radius:6px;padding:.2rem .55rem;font-size:.75rem;font-weight:600;cursor:pointer}
        .ft-mini:hover{background:var(--bg-f1f5f9, #f1f5f9)}
        .ft-note{font-size:.8rem;color:var(--fg-64748b, #64748b);margin-top:.4rem}
    </style>
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<div role="main" class="evp-wrap">
    <?php
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    if ($flash && !empty($flash['msg'])):
        $ok = ($flash['type'] ?? '') === 'success'; ?>
    <div role="alert" style="margin-bottom:.9rem;padding:.6rem .8rem;border-radius:8px;font-size:.9rem;font-weight:600;<?= $ok ? 'background:var(--bg-f0fdf4, #f0fdf4);border:1px solid var(--bd-bbf7d0, #bbf7d0);color:var(--fg-166534, #166534)' : 'background:var(--bg-fef2f2, #fef2f2);border:1px solid var(--bd-fca5a5, #fca5a5);color:var(--fg-dc2626, #dc2626)' ?>">
        <?= htmlspecialchars($flash['msg']) ?>
    </div>
    <?php endif; ?>
    <div class="evp-card">
        <div style="display:flex;align-items:flex-start;gap:.6rem;flex-wrap:wrap">
            <h1 style="font-size:1.4rem;font-weight:800;color:<?= $evCancelled ? 'var(--fg-64748b, #64748b)' : 'var(--fg-1e293b, #1e293b)' ?>;margin:0 0 .5rem;flex:1;min-width:0"><?= htmlspecialchars($ev['title']) ?></h1>
            <?php if ($evCancelled): ?>
            <span class="evp-cancelled-tag">Cancelled</span>
            <?php endif; ?>
            <?php if (!empty($ev['league_name'])): ?>
            <span style="background:var(--bg-eef2ff, #eef2ff);color:var(--fg-4338ca, #4338ca);font-size:.72rem;font-weight:700;padding:.2rem .55rem;border-radius:999px"><?= htmlspecialchars($ev['league_name']) ?></span>
            <?php endif; ?>
        </div>
        <div class="evp-meta"><?= htmlspecialchars($date_lbl2) ?><?= $time_lbl2 !== '' ? ' &middot; ' . $time_lbl2 : '' ?>
            <?php if ($psRow): ?>
                &middot; <?= count($going) ?>/<?= max(1, (int)$psRow['seats_per_table'] * (int)$psRow['num_tables']) ?> seats filled
            <?php else: ?>
                &middot; <?= count($going) ?><?= !empty($ev['max_guests']) ? '/' . (int)$ev['max_guests'] : '' ?> going
            <?php endif; ?>
        </div>
        <?php if ($evHostName !== ''): ?>
        <div class="evp-hosts" id="evpHosts">Hosted by <strong><?= htmlspecialchars($evHostName) ?></strong><?php if ($evCoNames): ?>
            &middot; <?= count($evCoNames) === 1 ? 'Co-host' : 'Co-hosts' ?>: <span id="evpCohosts"><?= htmlspecialchars(implode(', ', $evCoNames)) ?></span><?php endif; ?>
            <?php if ($evIAmCohost): ?><span class="evp-you-cohost">You are a co-host</span><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if (!empty($ev['venue_name']) || !empty($ev['location'])): ?>
        <div style="font-size:.9rem;color:var(--fg-475569, #475569);margin-top:.3rem">
            &#128205;
            <?php if (!empty($ev['venue_name'])): ?><?= htmlspecialchars($ev['venue_name']) ?><?php endif; ?>
            <?php if (!empty($ev['venue_name']) && !empty($ev['location'])): ?>&middot;<?php endif; ?>
            <?php if (!empty($ev['location'])): ?><?= htmlspecialchars($ev['location']) ?><?php endif; ?>
            &middot; <a href="https://www.google.com/maps/search/?api=1&amp;query=<?= urlencode($ev['location'] ?: $ev['venue_name']) ?>" target="_blank" rel="noopener">Open in Maps</a>
        </div>
        <?php endif; ?>
        <div style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin-top:.35rem">
            &#128197; <a href="/ics.php?id=<?= $page_eid ?>">Add to calendar</a>
            &middot; <a href="/ics.php?id=<?= $page_eid ?>&amp;google=1" target="_blank" rel="noopener">Google</a>
            &middot; <a href="<?= htmlspecialchars($calUrl) ?>">Open in calendar</a>
        </div>

        <?php if (!empty($ev['description'])): ?>
        <div style="margin-top:1rem;font-size:.95rem;color:var(--fg-334155, #334155);line-height:1.55"><?= nl2br(htmlspecialchars($ev['description'])) ?></div>
        <?php endif; ?>

        <?php if ($evCancelled): ?>
        <div class="evp-cancelled" role="status">
            <strong>This event was cancelled</strong> on <?= htmlspecialchars((new DateTime((string)$ev['cancelled_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(display_timezone((int)$current['id'])))->format('M j, Y')) ?>.
            Everyone on the guest list was told. It no longer takes RSVPs or walk-ins<?= (int)$ev['is_poker'] === 1 ? ', and the game cannot be run' : '' ?>.
            <?php if ($canManage): ?>Use <strong>Duplicate event</strong> to plan a new one from it.<?php endif; ?>
        </div>
        <?php endif; ?>
        <style>
        .evp-cancelled-tag { background:var(--bg-fef2f2, #fef2f2);color:var(--fg-991b1b, #991b1b);border:1px solid var(--bd-fecaca, #fecaca);font-size:.72rem;font-weight:700;padding:.2rem .55rem;border-radius:999px;text-transform:uppercase;letter-spacing:.04em }
        .evp-cancelled { margin-top:1rem;background:var(--bg-fffbeb, #fffbeb);border:1px solid #f59e0b;color:var(--fg-92400e, #92400e);border-radius:8px;padding:.6rem .8rem;font-size:.9rem;line-height:1.5 }
        </style>

        <?php if ($canFull && $evCancelled): ?>
        <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:1.1rem;align-items:center">
            <a class="btn btn-primary" style="text-decoration:none" href="/event_edit.php?copy=<?= $page_eid ?>">Duplicate event</a>
            <form method="post" action="/calendar.php" style="margin:0"
                  data-confirm="Delete this cancelled event for good? Its guest list and comments go with it. Nobody is notified again." data-confirm-ok="Delete" data-confirm-danger="1">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $page_eid ?>">
                <button type="submit" class="btn btn-outline" style="color:var(--fg-dc2626, #dc2626);border-color:var(--bd-fecaca, #fecaca)">Delete event</button>
            </form>
        </div>
        <?php elseif ($canManage): ?>
        <!-- Primary host actions stay visible; the rest fold into "More" so the
             event info isn't buried under a wall of buttons on phones. Delete
             lives isolated at the bottom of the menu, away from casual taps. -->
        <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:1.1rem;align-items:center">
            <?php if ($canEdit || $canGuests): ?>
            <a class="btn btn-primary" style="text-decoration:none" href="/event_edit.php?id=<?= $page_eid ?>"><?= $canEdit ? 'Edit' : 'Edit guest list' ?></a>
            <?php endif; ?>
            <?php if ((int)$ev['is_poker'] === 1 && !$canGame): ?>
            <?php elseif ((int)$ev['is_poker'] === 1): ?>
            <a class="btn" style="background:#059669;color:#fff;text-decoration:none" href="/checkin.php?event_id=<?= $page_eid ?>">Manage Game</a>
            <a class="btn" style="background:#334155;color:#fff;border:1px solid #475569;text-decoration:none" href="/table_manager.php?event_id=<?= $page_eid ?>" title="Phone-first table console">&#128242; Table Manager</a>
            <?php elseif (!$evCancelled && $canEdit && $canGame): ?>
            <?php /* Not a poker game yet: the way to one, where Manage Game would be (v1.40.0). */ ?>
            <form method="post" action="/event.php?id=<?= $page_eid ?>" style="margin:0"
                  data-confirm="Run a poker game at this event? It becomes a poker event, with seats set by tables instead of a guest limit. Set the buy-in, tables and payouts next." data-confirm-ok="Run a poker game">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="start_poker">
                <button type="submit" class="btn" style="background:#059669;color:#fff">&#9824; Run a poker game</button>
            </form>
            <?php endif; ?>
            <?php if ($evUpcoming && $canGuests): ?>
            <button type="button" class="btn btn-outline" id="evShareBtn" data-act="toggleSharePanel" aria-expanded="false" aria-controls="evSharePanel">&#128228; Share invite</button>
            <?php endif; ?>
            <div class="ev-more-dd" id="evMoreDD">
                <button type="button" class="btn btn-outline" data-act="toggleEvMore" data-a1="@event">More <span style="font-size:.7rem">&#9662;</span></button>
                <div class="ev-more-panel" id="evMorePanel">
                    <?php if ($canFull): ?><a href="/event_edit.php?copy=<?= $page_eid ?>">Duplicate event</a><?php endif; ?>
                    <?php if ($evUpcoming && $canEdit): ?>
                    <a href="/invite_design.php?id=<?= $page_eid ?>">&#127912; Invite design</a>
                    <?php endif; ?>
                    <?php if ($canSend): ?><a href="/event_polls.php?event_id=<?= $page_eid ?>">Polls</a><?php endif; ?>
                    <a href="/event_history.php?id=<?= $page_eid ?>">Message history</a>
                    <?php if (!empty($isTournament) && $canGame): ?>
                    <a href="/event_blinds.php?event_id=<?= $page_eid ?>">&#9202; Blinds &amp; timer display</a>
                    <?php endif; ?>
                    <button type="button" data-act="copyEventLinkAndClose" data-a1="@self">&#128279; Copy link</button>
                    <?php if ($canGame): ?><a href="/walkin_display.php?event_id=<?= $page_eid ?>" target="_blank" rel="noopener">&#x1F4F1; Walk-up QR</a><?php endif; ?>
                    <?php if ($evUpcoming && $canFull): ?>
                    <?php /* An upcoming event is cancelled, not deleted: guests are
                             told, the event stays (marked) so it can be duplicated. */ ?>
                    <form method="post" action="/calendar.php" style="margin:0;border-top:1px solid var(--bd-f1f5f9, #f1f5f9)"
                          data-confirm="Cancel this event? Everyone on the guest list is told it is off. The event stays here, marked cancelled, so you can duplicate it later." data-confirm-ok="Cancel event" data-confirm-danger="1">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="cancel">
                        <input type="hidden" name="id" value="<?= $page_eid ?>">
                        <button type="submit">Cancel event</button>
                    </form>
                    <?php /* Silent delete: for an event that should simply vanish
                             (a duplicate, a test, a plan that never went out). */ ?>
                    <form method="post" action="/calendar.php" style="margin:0"
                          data-confirm="Delete this event for good WITHOUT telling anyone? Guests get no cancellation notice, and any invitations or reminders not yet sent are dropped. Its guest list and comments go with it. This cannot be undone." data-confirm-ok="Delete silently" data-confirm-danger="1">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="silent" value="1">
                        <input type="hidden" name="id" value="<?= $page_eid ?>">
                        <input type="hidden" name="month_param" value="<?= htmlspecialchars(substr($occDateQ, 0, 7)) ?>">
                        <button type="submit" style="color:var(--fg-dc2626, #dc2626)">Delete without notifying</button>
                    </form>
                    <?php elseif ($canFull): ?>
                    <form method="post" action="/calendar.php" style="margin:0;border-top:1px solid var(--bd-f1f5f9, #f1f5f9)"
                          data-confirm="Delete this past event for good? Its guest list, results and comments go with it. Nobody is notified." data-confirm-ok="Delete" data-confirm-danger="1">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= $page_eid ?>">
                        <input type="hidden" name="month_param" value="<?= htmlspecialchars(substr($occDateQ, 0, 7)) ?>">
                        <button type="submit">Delete event</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php if ($evUpcoming): ?>
        <?php /* Share invite (v1.19.0): a link anyone can use to put themselves on
                 the list, for a host who has no contact details to invite from.
                 Filled by share_link_dl.php when opened; the token is minted then. */ ?>
        <section class="ev-share" id="evSharePanel" hidden aria-labelledby="evShareTitle">
            <h2 class="ev-share-title" id="evShareTitle">Share an invite link</h2>
            <p class="ev-share-hint">Post it in a group chat, AirDrop it to the phones around you, or let people scan the QR off your screen. Whoever opens it puts themselves on the list with a name and an email or phone. The link shows the venue's name, not the address.</p>
            <p class="ev-share-design"><a href="/invite_design.php?id=<?= $page_eid ?>">&#127912; <?= invite_design_is_default($design) ? 'Design the invite' : 'Change the invite design' ?></a> <span>Cover picture, background, colours and title font.</span></p>
            <div class="ev-share-off" id="evShareOff" hidden>
                <p>The link is turned off. Anyone who opens the old one is told it is no longer active.</p>
                <button type="button" class="btn btn-primary" data-act="shareLinkAction" data-a1="rotate">Turn on with a new link</button>
            </div>
            <div id="evShareOn" hidden>
                <div class="ev-share-url" id="evShareUrl"></div>
                <div class="ev-share-row">
                    <button type="button" class="btn btn-primary" id="evShareGo" data-act="shareInvite">Share&hellip;</button>
                    <button type="button" class="btn btn-outline" data-act="showShareQr">Show QR</button>
                    <button type="button" class="btn btn-outline" id="evShareCopy" data-act="copyShareLink">Copy link</button>
                </div>
                <label class="ev-share-switch">
                    <input type="checkbox" id="evShareApproval" data-act-change="shareApprovalChanged" data-change-a1="@self">
                    <span>People who join need my OK</span>
                </label>
                <p class="ev-share-count" id="evShareCount" role="status"></p>
                <div class="ev-share-row ev-share-quiet">
                    <button type="button" class="btn btn-outline" data-act="shareLinkAction" data-a1="rotate">Make a new link</button>
                    <button type="button" class="btn btn-outline" data-act="shareLinkAction" data-a1="off">Turn link off</button>
                </div>
            </div>
            <p class="ev-share-err" id="evShareErr" role="alert" hidden></p>
        </section>
        <?php
            // Poster for the full-screen QR: the event's own details, so the code
            // reads as an invitation rather than a bare square.
            $qrCap   = event_capacity($db, $page_eid);
            $qrSeats = event_seats_label($qrCap, (int)($ev['is_poker'] ?? 0) === 1);
            $qrLogo = get_setting('logo_path', '');
            $qrDate = ($t = strtotime($date_lbl2)) ? date('D, M j', $t) : $date_lbl2; // the viewer's own date, shortened
            $qrWhen = trim($qrDate . ($time_lbl2 !== '' ? ' · ' . $time_lbl2 : ''));
        ?>
        <div class="pk-modal-overlay ev-share-qr" id="evShareQr" role="dialog" aria-modal="true" aria-labelledby="evShareQrTitle" data-act-self="closeShareQr"<?= invite_design_body_attr($design) ?>>
            <span class="ev-qr-suit s1" aria-hidden="true">&spades;</span>
            <span class="ev-qr-suit s2" aria-hidden="true">&hearts;</span>
            <span class="ev-qr-suit s3" aria-hidden="true">&clubs;</span>
            <span class="ev-qr-suit s4" aria-hidden="true">&diams;</span>
            <div class="ev-share-qr-card">
                <div class="ev-qr-band">
                    <?php if ($qrLogo): ?><img class="ev-qr-logo" src="<?= htmlspecialchars($qrLogo, ENT_QUOTES | ENT_SUBSTITUTE) ?>" alt=""><?php endif; ?>
                    <div class="ev-qr-kicker">You're invited</div>
                    <div class="ev-share-qr-title ivd-title" id="evShareQrTitle"><?= htmlspecialchars($ev['title'], ENT_QUOTES | ENT_SUBSTITUTE) ?></div>
                </div>
                <div class="ev-qr-body">
                    <ul class="ev-qr-meta">
                        <?php if ($qrWhen !== ''): ?><li><span aria-hidden="true">&#128197;</span> <?= htmlspecialchars($qrWhen, ENT_QUOTES | ENT_SUBSTITUTE) ?></li><?php endif; ?>
                        <?php if (!empty($ev['venue_name'])): ?><li><span aria-hidden="true">&#128205;</span> <?= htmlspecialchars($ev['venue_name'], ENT_QUOTES | ENT_SUBSTITUTE) ?></li><?php endif; ?>
                    </ul>
                    <div class="ev-qr-frame"><div id="evShareQrImg"></div></div>
                    <div class="ev-share-qr-sub"><span aria-hidden="true">&#128247;</span> Point your phone's camera at the code to join</div>
                    <?php if ($qrSeats): ?>
                    <div class="ev-qr-seats<?= $qrSeats['full'] ? ' full' : '' ?>"><?= htmlspecialchars($qrSeats['text']) ?><?= $qrSeats['full'] && $qrCap['waitlist'] ? ' &middot; you\'ll go on the waiting list' : '' ?></div>
                    <?php endif; ?>
                    <button type="button" class="btn btn-primary ev-qr-done" data-act="closeShareQr">Done</button>
                </div>
            </div>
        </div>
        <script src="/vendor/qr-code-styling.min.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/qr-code-styling.min.js') ?: 0)) ?>" defer></script>
        <script src="/vendor/qrcode.min.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/qrcode.min.js') ?: 0)) ?>" defer></script>
        <script src="/pk-qr.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/pk-qr.js') ?: 0)) ?>" defer></script>
        <style>
        .ev-share { margin-top:1rem; border:1.5px solid var(--bd-cbd5e1, #cbd5e1); border-radius:10px; padding:1rem; background:var(--bg-ffffff, #ffffff); }
        .ev-share-title { font-size:1rem; margin:0 0 .35rem; color:var(--fg-0f172a, #0f172a); }
        .ev-share-hint { font-size:.85rem; color:var(--fg-475569, #475569); margin:0 0 .8rem; line-height:1.5; }
        .ev-share-url { font-family:ui-monospace,monospace; font-size:.78rem; color:var(--fg-334155, #334155); background:var(--bg-f1f5f9, #f1f5f9); border-radius:6px; padding:.45rem .6rem; overflow-wrap:anywhere; margin-bottom:.7rem; }
        .ev-share-row { display:flex; gap:.5rem; flex-wrap:wrap; }
        .ev-share-row .btn { min-height:36px; }
        .ev-share-quiet { margin-top:.6rem; }
        .ev-share-quiet .btn { font-size:.8rem; }
        .ev-share-switch { display:flex; align-items:center; gap:.5rem; margin:.85rem 0 0; font-size:.88rem; color:var(--fg-334155, #334155); cursor:pointer; min-height:28px; }
        .ev-share-switch input { width:18px; height:18px; }
        .ev-share-count { font-size:.82rem; color:var(--fg-475569, #475569); margin:.5rem 0 0; }
        .ev-share-count:empty { display:none; }
        .ev-share-off p { font-size:.88rem; color:var(--fg-92400e, #92400e); background:var(--bg-fffbeb, #fffbeb); border:1px solid #f59e0b; border-radius:8px; padding:.55rem .7rem; margin:0 0 .6rem; }
        .ev-share-err { font-size:.85rem; color:var(--fg-991b1b, #991b1b); margin:.6rem 0 0; }
        /* .pk-modal-overlay gives display none/.open flex, and tells help-bubble.js to hold its tips. */
        /* .pk-modal-overlay gives display none/.open flex, and tells help-bubble.js to hold its tips.
           style.css whitens every overlay on a phone with !important; this one keeps its poster
           background (the code sits on its own white frame, so it still scans). */
        .pk-modal-overlay.ev-share-qr { z-index:1300; padding:1rem; overflow:hidden; align-items:center !important;
            background: radial-gradient(120% 70% at 50% 0%, #1d4ed8 0%, #1e1b4b 55%, #020617 100%) !important; }
        .ev-share [hidden] { display:none !important; }
        .ev-share-design { font-size:.88rem; margin:0 0 .9rem; }
        .ev-share-design a { font-weight:700; }
        .ev-share-design span { color:var(--fg-64748b, #64748b); }
        /* The poster wears the host's invite design: its background, its accent on the band and the frame, its title font. */
        .pk-modal-overlay.ev-share-qr[data-ivd-theme]:not([data-ivd-theme="classic"]) { background: var(--ivd-bg) !important; }
        .ev-share-qr[data-ivd-accent]:not([data-ivd-accent="blue"]) .ev-qr-band { background:linear-gradient(135deg, var(--accent) 0%, var(--accent-h) 100%); }
        .ev-share-qr[data-ivd-accent]:not([data-ivd-accent="blue"]) .ev-qr-frame::before,
        .ev-share-qr[data-ivd-accent]:not([data-ivd-accent="blue"]) .ev-qr-frame::after { border-color:var(--accent); }
        .ev-share-qr:not([data-ivd-font="default"]) .ev-share-qr-title.ivd-title { font-size:1.6rem; }
        .ev-qr-suit { position:absolute; font-size:9rem; line-height:1; color:rgba(255,255,255,.06); pointer-events:none; user-select:none; }
        .ev-qr-suit.s1 { top:-1.5rem; left:-1rem; transform:rotate(-14deg); }
        .ev-qr-suit.s2 { top:12%; right:-1.5rem; transform:rotate(18deg); color:rgba(248,113,113,.09); }
        .ev-qr-suit.s3 { bottom:6%; left:-1.25rem; transform:rotate(12deg); }
        .ev-qr-suit.s4 { bottom:-2rem; right:8%; transform:rotate(-10deg); color:rgba(248,113,113,.09); }
        .ev-share-qr-card { position:relative; background:var(--bg-ffffff, #ffffff); border-radius:22px; overflow:hidden; text-align:center;
            width:min(92vw, 420px); max-height:calc(100vh - 2rem);max-height:calc(100dvh - 2rem); overflow-y:auto; box-sizing:border-box;
            box-shadow:0 24px 60px rgba(0,0,0,.45), 0 0 0 1px rgba(255,255,255,.08); }
        .ev-qr-band { background:linear-gradient(135deg, #2563eb 0%, #7c3aed 100%); color:#fff; padding:1.1rem 1.25rem 1rem; }
        .ev-qr-logo { max-height:34px; max-width:60%; margin:0 auto .45rem; display:block; filter:drop-shadow(0 1px 2px rgba(0,0,0,.25)); }
        .ev-qr-kicker { font-size:.72rem; font-weight:800; letter-spacing:.14em; text-transform:uppercase; opacity:.85; }
        .ev-share-qr-title { font-weight:800; font-size:1.45rem; line-height:1.2; margin:.25rem 0 0; overflow-wrap:anywhere; }
        .ev-qr-body { padding:1rem 1.25rem 1.2rem; }
        .ev-qr-meta { list-style:none; margin:0 0 .9rem; padding:0; display:flex; flex-direction:column; gap:.25rem; font-size:.92rem; font-weight:600; color:var(--fg-334155, #334155); }
        .ev-qr-frame { position:relative; margin:0 auto; width:min(68vw, 280px, 46vh); padding:12px; background:var(--bg-ffffff, #ffffff); border-radius:16px;
            box-shadow:0 0 0 2px #e2e8f0, 0 6px 18px rgba(15,23,42,.12); }
        .ev-qr-frame::before, .ev-qr-frame::after { content:''; position:absolute; width:34px; height:34px; border:4px solid #2563eb; pointer-events:none; }
        .ev-qr-frame::before { top:-6px; left:-6px; border-right:0; border-bottom:0; border-top-left-radius:18px; }
        .ev-qr-frame::after { bottom:-6px; right:-6px; border-left:0; border-top:0; border-bottom-right-radius:18px; border-color:#7c3aed; }
        .ev-qr-frame img { width:100%; height:auto; image-rendering:pixelated; display:block; }
        .ev-share-qr-sub { font-size:.9rem; color:var(--fg-475569, #475569); margin:1rem 0 .6rem; }
        .ev-qr-seats { display:inline-block; font-size:.82rem; font-weight:700; color:var(--fg-166534, #166534); background:var(--bg-f0fdf4, #f0fdf4); border:1px solid var(--bd-bbf7d0, #bbf7d0); border-radius:999px; padding:.25rem .75rem; margin-bottom:.9rem; }
        .ev-qr-seats.full { color:var(--fg-92400e, #92400e); background:var(--bg-fffbeb, #fffbeb); border-color:#f59e0b; }
        .ev-qr-done { display:block; width:100%; min-height:44px; font-size:1rem; }
        @media (max-width: 640px), (max-height: 720px) {
            .ev-qr-band { padding:.85rem 1rem .8rem; }
            .ev-share-qr-title { font-size:1.2rem; }
            .ev-qr-body { padding:.8rem 1rem 1rem; }
            .ev-qr-meta { margin-bottom:.75rem; font-size:.88rem; }
            .ev-qr-frame { width:min(64vw, 280px, 40vh); padding:10px; }
            .ev-share-qr-sub { margin:.8rem 0 .5rem; font-size:.85rem; }
            .ev-qr-seats { margin-bottom:.7rem; }
        }
        .inv-via-tag { font-size:.65rem; font-weight:700; color:var(--fg-1e40af, #1e40af); background:var(--bg-eff6ff, #eff6ff); border:1px solid var(--bd-bfdbfe, #bfdbfe); border-radius:4px; padding:.05rem .3rem; }
        </style>
        <?php endif; ?>
        <style>
        .ev-more-dd { position:relative; }
        .ev-more-panel { display:none;position:absolute;top:calc(100% + 4px);left:0;z-index:60;background:var(--bg-ffffff, #ffffff);
            border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,.14);min-width:180px;overflow:hidden; }
        .ev-more-dd.open .ev-more-panel { display:block; }
        .ev-more-panel a, .ev-more-panel button { display:block;width:100%;text-align:left;padding:.55rem .85rem;
            font-size:.88rem;color:var(--fg-334155, #334155);text-decoration:none;background:none;border:0;cursor:pointer;font-family:inherit; }
        .ev-more-panel a:hover, .ev-more-panel button:hover { background:var(--bg-f1f5f9, #f1f5f9); }
        .ev-more-panel form button { color:var(--fg-dc2626, #dc2626);font-weight:600; }
        </style>
        <?php endif; ?>

        <!-- RSVP (none on a cancelled event: the banner above says why) -->
        <?php if (!$evCancelled): ?>
        <div style="margin-top:1.4rem;padding-top:1.1rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">
            <?php if ($isPendingMe): ?>
                <div style="font-size:.9rem;color:var(--fg-92400e, #92400e);background:var(--bg-fffbeb, #fffbeb);border:1px solid var(--bd-fde68a, #fde68a);border-radius:8px;padding:.55rem .7rem">Your sign-up is waiting for host approval.</div>
            <?php elseif ($isWaitMe && !$evFirstYes): ?>
                <div style="font-size:.9rem;color:var(--fg-92400e, #92400e);background:var(--bg-fffbeb, #fffbeb);border:1px solid var(--bd-fde68a, #fde68a);border-radius:8px;padding:.55rem .7rem">You are on the waiting list for this event<?= $waitPos > 0 ? ' (number ' . $waitPos . ')' : '' ?>. We'll tell you if a seat opens up.</div>
            <?php elseif ($isInvited): ?>
                <?php if ($isWaitMe): ?>
                <div style="font-size:.9rem;color:var(--fg-92400e, #92400e);background:var(--bg-fffbeb, #fffbeb);border:1px solid var(--bd-fde68a, #fde68a);border-radius:8px;padding:.55rem .7rem;margin-bottom:.8rem">You said yes after the last seat was taken, so you are on the waiting list<?= $waitPos > 0 ? ' (number ' . $waitPos . ')' : '' ?>. We'll tell you if a seat opens up. If you can no longer make it, change your answer below.</div>
                <?php endif; ?>
                <div style="display:flex;align-items:baseline;gap:.6rem;margin-bottom:.55rem">
                    <span style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--fg-2563eb, #2563eb)">Are you coming?</span>
                    <span id="evpSaved" style="visibility:hidden;color:var(--fg-166534, #166534);background:var(--bg-dcfce7, #dcfce7);border-radius:6px;padding:.1rem .55rem;font-size:.75rem;font-weight:600">Saved</span>
                </div>
                <?php if ($evSeatsMe && !$isWaitMe): ?>
                <div id="evpSeats" style="font-size:.82rem;color:var(--fg-475569, #475569);margin:-.2rem 0 .55rem"><strong<?= $evSeatsMe['full'] ? ' style="color:var(--fg-92400e, #92400e)"' : '' ?>><?= htmlspecialchars($evSeatsMe['text']) ?></strong><?= $evSeatsMe['hint'] !== '' ? '. ' . htmlspecialchars($evSeatsMe['hint']) : '' ?></div>
                <?php endif; ?>
                <div style="display:flex;gap:.5rem;max-width:380px" id="evpRsvpBtns">
                    <button type="button" class="evp-rb" data-rsvp="yes">&#10003; Yes</button>
                    <?php if ($allowMaybe): ?><button type="button" class="evp-rb" data-rsvp="maybe">? Maybe</button><?php endif; ?>
                    <button type="button" class="evp-rb" data-rsvp="no">&#10007; No</button>
                </div>
                <?php if (!$isCreator): // a word for the host with the answer (issue 211) ?>
                <div id="evpNoteRow" style="margin-top:.6rem;max-width:380px<?= $myRsvp === '' ? ';display:none' : '' ?>">
                    <label for="evpNote" id="evpNoteLbl" style="display:block;font-size:.8rem;font-weight:600;color:var(--fg-475569, #475569);margin-bottom:.25rem"><?= $myRsvp === 'no' ? "Let the host know why you can't make it" : 'Add a note for the host' ?> <span style="font-weight:400">(optional)</span></label>
                    <div style="display:flex;gap:.4rem">
                        <input type="text" id="evpNote" maxlength="200" value="<?= htmlspecialchars((string)($myInv['rsvp_note'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE) ?>" style="flex:1;min-width:0;padding:.4rem .55rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;font:inherit;font-size:.88rem;background:var(--bg-ffffff, #ffffff);color:var(--fg-1e293b, #1e293b)">
                        <button type="button" id="evpNoteSave" class="btn btn-outline" style="font-size:.82rem;padding:.35rem .8rem">Save</button>
                    </div>
                    <div style="font-size:.75rem;color:var(--fg-64748b, #64748b);margin-top:.2rem">Only the host sees this.</div>
                </div>
                <?php endif; ?>
                <div style="margin-top:.8rem;display:flex;align-items:center;gap:.45rem;flex-wrap:wrap;font-size:.85rem;color:var(--fg-475569, #475569)">
                    <label style="font-weight:600;display:inline-flex;align-items:center;gap:.4rem">&#9200; Remind me
                        <select id="evpRemind" title="An extra reminder just for you, on top of the host's, via your usual channel" style="padding:.3rem .5rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:6px;font-size:.83rem">
                            <option value="" id="evpRemindNone">None</option>
                            <?php foreach ([60 => '1 hour before', 180 => '3 hours before', 720 => '12 hours before', 1440 => '1 day before'] as $__o => $__l):
                                $__sent = isset($remSent[$__o]) && !isset($remPending[$__o]);
                                $__set  = isset($remPending[$__o]);
                            ?>
                            <option value="<?= $__o ?>" data-set="<?= $__set ? '1' : '0' ?>" <?= $__sent ? 'disabled' : '' ?>><?= $__l ?><?= $__set ? ' ✓ set' : ($__sent ? ' — sent' : '') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php if (!$isCreator): ?>
                    <button type="button" id="evpLeaveBtn" style="margin-left:auto;font:inherit;font-size:.78rem;color:var(--fg-dc2626, #dc2626);background:none;border:0;padding:0;cursor:pointer">Leave this event</button>
                    <?php endif; ?>
                </div>
                <style>
                .evp-rb { flex:1;padding:.6rem .5rem;border-radius:9px;font-size:.95rem;font-weight:700;cursor:pointer;
                    background:var(--bg-ffffff, #ffffff);border:2px solid var(--bd-cbd5e1, #cbd5e1);color:var(--fg-64748b, #64748b);font-family:inherit; }
                .evp-rb[data-rsvp=yes].on   { background:var(--bg-dcfce7, #dcfce7);border-color:#16a34a;color:var(--fg-166534, #166534); }
                .evp-rb[data-rsvp=maybe].on { background:var(--bg-fef3c7, #fef3c7);border-color:#d97706;color:var(--fg-92400e, #92400e); }
                .evp-rb[data-rsvp=no].on    { background:var(--bg-fee2e2, #fee2e2);border-color:#dc2626;color:var(--fg-991b1b, #991b1b); }
                .evp-rb:hover { border-color:var(--bd-93c5fd, #93c5fd); }
                </style>
            <?php else: ?>
                <?php /* The host is not on their own guest list until they add
                         themselves; "Sign up to attend" is a guest's phrase for
                         that, so the creator gets a host's. Same action. */ ?>
                <button type="button" class="btn btn-primary" id="evpSignupBtn"<?= $isCreator ? ' title="Put yourself on the guest list for your own event"' : '' ?>><?= $isCreator ? 'Add yourself to the guest list' : 'Sign up to attend' ?></button>
            <?php endif; ?>
        </div>
        <?php endif; /* !$evCancelled */ ?>

        <?php if ($myTicket): ?>
        <div style="margin-top:1rem;background:var(--bg-fffbeb, #fffbeb);border:1px solid var(--bd-fde68a, #fde68a);border-radius:10px;padding:.6rem .9rem;font-size:.88rem;color:var(--fg-92400e, #92400e)">
            🎟 <strong>You hold a $<?= number_format((int)$myTicket['value_cents'] / 100, ((int)$myTicket['value_cents'] % 100) ? 2 : 0) ?> entry ticket for this event</strong><?= $myTicket['source_title'] ? ' (won at "' . htmlspecialchars($myTicket['source_title']) . '")' : '' ?>.
            Show the host at buy-in — it covers your seat.
        </div>
        <?php endif; ?>

        <?php
        // Event chat: host/managers always; guests once they're an approved yes.
        $chatEligible = $canManage
            || ($isInvited && $myRsvp === 'yes' && ($myInv['approval_status'] ?? 'approved') === 'approved');
        if ($chatEligible): ?>
        <div style="margin-top:1.1rem;display:flex;align-items:center;gap:.6rem;flex-wrap:wrap">
            <a class="btn btn-outline" style="text-decoration:none" href="/message_thread.php?event=<?= $page_eid ?>">&#128172; Event chat</a>
            <span style="font-size:.78rem;color:var(--fg-64748b, #64748b)">group chat for the host and everyone going</span>
            <?php if ($canSend): ?>
            <a class="btn btn-outline" style="text-decoration:none" href="/sms_conversations.php?event=<?= $page_eid ?>">&#128241; Text conversations</a>
            <span style="font-size:.78rem;color:var(--fg-64748b, #64748b)">SMS/WhatsApp replies from your guests</span>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($ftApp): $ftE = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE); ?>
        <!-- Played online: the table on FinalTable. Before setup, managers see
             what will be sent and the button; after, everyone sees the status
             and the links, managers the controls. finaltable.js keeps it fresh. -->
        <div id="ftPanel" style="margin-top:1.4rem;padding-top:1.1rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">
            <div class="ft-head">Played online at <?= $ftE($ftApp['name']) ?></div>
            <div class="ft-status"><?= $ftE($ftGameLabel) ?></div>
            <?php if (!$ftGame || !in_array($ftGame['status'], ['registering', 'running'], true)): ?>
                <?php if ($ftGame):
                    $ls = $ftGame['last_status'] ? (json_decode((string)$ftGame['last_status'], true) ?: []) : [];
                    if ($ftGame['status'] === 'finished'):
                        $w = (string)($ls['winner']['name'] ?? ''); ?>
                <div class="ft-status" id="ftStatus">Finished<?= $w !== '' ? ' &mdash; <b>' . $ftE($w) . '</b> won' : '' ?><?= !empty($ls['entrants']) ? ', ' . (int)$ls['entrants'] . ' played' : '' ?>. The places are in Manage Game.</div>
                    <?php else: ?>
                <div class="ft-status" id="ftStatus">Called off<?= !empty($ftGame['reason']) ? ': ' . $ftE($ftGame['reason']) : '' ?>.</div>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($canManage && $ftPre): ?>
                <div class="pk-setup-cta" style="margin-top:<?= $ftGame ? '.6rem' : '0' ?>">
                    <div class="pk-setup-cta-txt">
                        <?php if ($ftPre['ok']): $ro = $ftPre['roster']; ?>
                        <b><?= $ftGame ? 'Set the table up again' : 'The table is not set up yet' ?></b>
                        Sends <?= count($ro['invitees']) ?> people (you as host), <?= $ftPre['blinds']['levels'] ? count($ftPre['blinds']['levels']) . ' blind levels' : 'FinalTable&rsquo;s Standard blinds' ?>,
                        <?= (int)$ftPre['chips'] ?> chips, <?= (int)$ftPre['seats'] ?> to a table, <?= $ftE($ftPre['label']) ?><?= $ftPre['buyin'] > 0 ? ', $' . (int)$ftPre['buyin'] . ' buy-in' : '' ?><?= $ftPre['reentry_levels'] ? ', re-entry for ' . (int)$ftPre['reentry_levels'] . ' levels' : ', freezeout' ?>.
                        <?php if ($ro['skipped']): ?><br>No account here, so not sent: <?= $ftE(implode(', ', $ro['skipped'])) ?>.<?php endif; ?>
                        <?php foreach ($ftPre['notes'] as $n): ?><br><?= $ftE($n) ?><?php endforeach; ?>
                        <?php else: ?>
                        <b>The table cannot be set up yet</b>
                        <?= $ftE($ftPre['error']) ?>
                        <?php endif; ?>
                    </div>
                    <button type="button" data-act="ftSetup" data-a1="@self" <?= $ftPre['ok'] ? '' : 'disabled' ?>>Set up the table on <?= $ftE($ftApp['name']) ?></button>
                </div>
                <?php elseif (!$canManage && !$ftGame): ?>
                <div class="ft-status">The host has not set the table up yet; you will be told where to play.</div>
                <?php endif; ?>
            <?php else: ?>
                <div class="ft-status" id="ftStatus"><?= $ftGame['status'] === 'running' ? 'Running.' : 'Registering &mdash; the table is waiting.' ?></div>
                <div class="ft-row">
                    <?php if ($ftIsRoster && $ftLinks['join'] !== ''): ?>
                    <a class="btn btn-primary" style="text-decoration:none" href="<?= $ftE($ftLinks['join']) ?>" target="_blank" rel="noopener">Play at <?= $ftE($ftApp['name']) ?></a>
                    <button type="button" class="btn btn-outline" data-act="ftCopy" data-a1="<?= $ftE($ftLinks['join']) ?>">Copy join link</button>
                    <?php endif; ?>
                    <?php if ($ftLinks['rail'] !== ''): ?>
                    <a class="btn btn-outline" style="text-decoration:none" href="<?= $ftE($ftLinks['rail']) ?>" target="_blank" rel="noopener">Watch</a>
                    <button type="button" class="btn btn-outline" data-act="ftCopy" data-a1="<?= $ftE($ftLinks['rail']) ?>">Copy watch link</button>
                    <?php endif; ?>
                </div>
                <?php if ($canGame): ?>
                <div class="ft-row" id="ftControls">
                    <button type="button" class="btn btn-outline" id="ftBtnStart" data-act="ftControl" data-a1="start" data-a2="@self" style="display:none">Start now</button>
                    <button type="button" class="btn btn-outline" id="ftBtnPause" data-act="ftControl" data-a1="pause" data-a2="@self" style="display:none">Pause</button>
                    <button type="button" class="btn btn-outline" id="ftBtnResume" data-act="ftControl" data-a1="resume" data-a2="@self" style="display:none">Resume</button>
                    <button type="button" class="btn" style="background:#dc2626;color:#fff" data-act="ftCancel" data-a1="@self">Cancel the game</button>
                </div>
                <div id="ftEntrants" style="margin-top:.6rem"></div>
                <?php endif; ?>
                <div class="ft-note" id="ftNote"></div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php
        // The league's known-as names (v1.13.0), keyed by the lower-cased roster
        // name, for the guest lists and the host's panel; empty off a league event.
        $rosterKnown = [];
        if (!empty($ev['league_id'])) {
            try {
                $rk = $db->prepare("SELECT LOWER(i.username) AS n, lm.known_as FROM event_invites i
                                    JOIN league_members lm ON lm.user_id = i.user_id AND lm.league_id = ?
                                    WHERE i.event_id = ? AND i.occurrence_date IS NULL AND lm.known_as IS NOT NULL AND lm.known_as <> ''");
                $rk->execute([(int)$ev['league_id'], $page_eid]);
                foreach ($rk->fetchAll() as $r) { if ((string)$r['known_as'] !== (string)$r['n']) $rosterKnown[$r['n']] = (string)$r['known_as']; }
                // A pending contact is a typed-in guest under the name the league typed (v1.58.0).
                $rosterKnown += league_pending_known($db, (int)$ev['league_id']);
            } catch (Throwable $e) {}
        }
        $knownFirst = !empty($ev['league_id']) && $rosterKnown ? league_known_first($db, (int)$ev['league_id']) : 0;
        ?>
        <!-- Who's coming: managers get the live panel (delivery status, approvals,
             on-behalf RSVPs — ported from the old calendar popup); guests keep the
             simple name list, honoring hide_guest_list. -->
        <?php if ($canManage): ?>
        <div id="evInvPanel" style="margin-top:1.25rem;padding-top:1.1rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)"></div>
        <?php elseif (empty($ev['hide_guest_list'])): ?>
        <div style="margin-top:1.25rem;padding-top:1.1rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">
            <?php
            // Avatar map for registered attendees (lower(roster name) => path),
            // through the invite row's own account link.
            $rosterAvatars = [];
            try {
                $ra = $db->prepare("SELECT LOWER(i.username) AS n, u.avatar_path FROM event_invites i
                                    JOIN users u ON u.id = i.user_id
                                    WHERE i.event_id = ? AND i.occurrence_date IS NULL");
                $ra->execute([$page_eid]);
                foreach ($ra->fetchAll() as $r) $rosterAvatars[$r['n']] = $r['avatar_path'];
            } catch (Throwable $e) {}
            ?>
            <?= ev_names_block('Going', $going, '#16a34a', $rosterAvatars, $rosterKnown, $knownFirst)
              . ev_names_block('Maybe', $maybe, '#d97706', $rosterAvatars, $rosterKnown, $knownFirst)
              . ev_names_block('Invited', $pendingR, '#64748b', $rosterAvatars, $rosterKnown, $knownFirst)
              . ev_names_block("Can't make it", $declined, '#94a3b8', $rosterAvatars, $rosterKnown, $knownFirst) ?>
        </div>
        <?php elseif (count($going) > 0): ?>
        <div style="margin-top:1.25rem;padding-top:1.1rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0);font-size:.9rem;color:var(--fg-475569, #475569)">
            <strong style="color:var(--fg-16a34a, #16a34a)"><?= count($going) ?></strong> going<?= count($maybe) > 0 ? ' · ' . count($maybe) . ' maybe' : '' ?>
        </div>
        <?php endif; ?>

        <!-- Messages from the host: history for everyone; compose + delete for managers -->
        <?php if ($evMsgs || ($canSend && $notifsEnabled)): ?>
        <div style="margin-top:1.25rem;padding-top:1.1rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">
            <div style="display:flex;align-items:center;gap:.5rem;margin-bottom:.45rem">
                <span style="flex:1;font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-64748b, #64748b)">Messages from the host</span>
                <?php if ($canManage): ?>
                <a href="/event_history.php?id=<?= $page_eid ?>" style="font-size:.75rem;color:var(--fg-2563eb, #2563eb);text-decoration:none;white-space:nowrap">Full history</a>
                <?php endif; ?>
                <?php if ($canSend && $notifsEnabled): ?>
                <button type="button" class="btn" style="background:#16a34a;color:#fff;font-size:.78rem;padding:.3rem .8rem" data-act="openEventMsgModal">Message guests</button>
                <?php endif; ?>
            </div>
            <?php if ($evMsgs): ?>
            <div style="display:flex;flex-direction:column;gap:.45rem">
                <?php foreach ($evMsgs as $m):
                    $aud = $m['audience'] === 'all' ? 'All guests' : ($m['audience'] === 'yes_maybe' ? 'Yes & Maybe' : 'Going (Yes)');
                ?>
                <div style="border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;padding:.5rem .6rem;background:var(--bg-ffffff, #ffffff)">
                    <div style="display:flex;align-items:flex-start;gap:.5rem">
                        <div style="flex:1;min-width:0;font-weight:600;font-size:.85rem;color:var(--fg-1e293b, #1e293b)"><?= htmlspecialchars($m['subject']) ?></div>
                        <?php if ($canSend): ?>
                        <button aria-label="Delete this message" type="button" title="Delete this message" data-act="deleteEventMsg" data-a1="<?= (int)$m['id'] ?>" data-a2="@self" style="background:none;border:0;color:#cbd5e1;cursor:pointer;font-size:1.15rem;line-height:1;padding:0 .15rem">&times;</button>
                        <?php endif; ?>
                    </div>
                    <div style="font-size:.7rem;color:var(--fg-64748b, #64748b);margin:.1rem 0 .4rem"><?= htmlspecialchars($m['created_at']) ?><?= $canManage ? ' &middot; ' . htmlspecialchars($aud) : '' ?></div>
                    <div style="font-size:.85rem;color:var(--fg-334155, #334155);line-height:1.5"><?= $m['body_html'] /* sanitized at store time */ ?></div>
                    <?php if (!empty($m['attachment_file'])): ?>
                    <div style="margin-top:.4rem;font-size:.8rem"><a href="/uploads/event_messages/<?= rawurlencode(basename((string)$m['attachment_file'])) ?>" target="_blank" rel="noopener">&#128206; <?= htmlspecialchars((string)$m['attachment_name'], ENT_QUOTES | ENT_SUBSTITUTE) ?></a></div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php elseif ($canSend): ?>
            <div style="font-size:.78rem;color:var(--fg-64748b, #64748b)">No messages sent yet. Use &ldquo;Message guests&rdquo; to send the address and final details.</div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Comments -->
        <div style="margin-top:1.25rem;padding-top:1.1rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">
            <div style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-64748b, #64748b);margin-bottom:.3rem">
                <?= count($comments) ?> <?= count($comments) === 1 ? 'Comment' : 'Comments' ?>
            </div>
            <?php foreach ($comments as $c):
                $canModC = (int)$c['user_id'] === (int)$current['id'] || $isAdmin;
            ?>
            <div class="evp-comment" id="evc-<?= (int)$c['id'] ?>" style="display:flex;gap:.5rem;align-items:flex-start">
                <?= avatar_html($c['username'], $c['avatar_path'] ?? null, 28) ?>
                <div style="flex:1;min-width:0">
                    <span class="who"><?= league_name_html((string)$c['username'], $rosterKnown[strtolower((string)$c['username'])] ?? null, (int)($knownFirst ?? 0)) ?></span><span class="when"><?= htmlspecialchars($c['created_at']) ?></span>
                    <?php if ($canModC): ?>
                    <span style="float:right;display:inline-flex;gap:.3rem">
                        <button aria-label="Edit" type="button" title="Edit" data-act="editComment" data-a1="<?= (int)$c['id'] ?>" style="background:none;border:0;color:var(--fg-64748b, #64748b);cursor:pointer;font-size:.85rem;padding:0">&#9998;</button>
                        <button aria-label="Delete" type="button" title="Delete" data-act="deleteComment" data-a1="<?= (int)$c['id'] ?>" style="background:none;border:0;color:var(--fg-64748b, #64748b);cursor:pointer;font-size:.85rem;padding:0">&#x2715;</button>
                    </span>
                    <?php endif; ?>
                    <div class="body" id="evcb-<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['body']) ?></div>
                    <?= pictures_html(attachment_list($c['attachment'] ?? null), COMMENT_UPLOAD_URL) ?>
                </div>
            </div>
            <?php endforeach; ?>
            <form method="post" action="/comment.php" enctype="multipart/form-data" id="evCommentForm" class="cm-form" style="margin-top:.75rem;display:flex;gap:.5rem;align-items:flex-start;flex-wrap:wrap">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="type" value="event">
                <input type="hidden" name="content_id" value="<?= $page_eid ?>">
                <input type="hidden" name="redirect" value="<?= htmlspecialchars($selfUrl) ?>">
                <div class="cm-compose" style="flex:1;min-width:200px">
                    <textarea name="body" id="evCommentBody" class="cm-body" aria-label="Comment" maxlength="2000" placeholder="Write a comment… (paste a screenshot to attach it)" rows="2"></textarea>
                    <div class="cm-thumbs" hidden></div>
                </div>
                <input type="file" name="image[]" class="cm-file" accept="image/jpeg,image/png,image/gif,image/webp" multiple hidden>
                <button type="button" class="btn btn-secondary cm-pick" title="Attach pictures" aria-label="Attach pictures" style="min-width:44px;font-size:1.1rem">&#128247;</button>
                <button type="submit" class="btn btn-primary">Post</button>
            </form>
        </div>
    </div>
</div>
<script nonce="<?= csp_nonce() ?>">
(function () {
    var CSRF = <?= js_json($csrf) ?>;
    var EID  = <?= (int)$page_eid ?>;
    function post(action, extra) {
        var fd = new FormData();
        fd.append('csrf_token', CSRF);
        fd.append('action', action);
        fd.append('event_id', EID);
        for (var k in (extra || {})) fd.append(k, extra[k]);
        return fetch('/calendar.php', { method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'} })
            .then(function (r) { return r.json(); });
    }
    // Big RSVP buttons: tap to choose, tap the active one again to clear.
    var MY_RSVP = <?= js_json($myRsvp) ?>;
    var EVP_WAITING = <?= ($isWaitMe && $evFirstYes) ? 'true' : 'false' ?>;
    function paintRsvpBtns() {
        document.querySelectorAll('.evp-rb').forEach(function (b) {
            b.classList.toggle('on', b.dataset.rsvp === MY_RSVP);
        });
    }
    paintRsvpBtns();
    document.querySelectorAll('.evp-rb').forEach(function (b) {
        b.addEventListener('click', function () {
            var val = this.dataset.rsvp === MY_RSVP ? '' : this.dataset.rsvp;
            var btn = this;
            pkBusy(btn, post('update_rsvp', { rsvp: val, occurrence_date: '' }).then(function (res) {
                if (!res.ok) { pkAlert(res.error || 'Request failed — your RSVP was not saved.'); return; }
                // First to say yes: a Yes after the last seat goes on the
                // waiting list, and leaving the waiting list changes the page
                // too. Either way the page is drawn again from what was saved.
                if (res.seat === 'waitlisted' || EVP_WAITING) { location.reload(); return; }
                MY_RSVP = val;
                paintRsvpBtns();
                // A new answer starts with no note: the old one was about the old answer.
                var nr = document.getElementById('evpNoteRow');
                if (nr) {
                    nr.style.display = val ? '' : 'none';
                    document.getElementById('evpNote').value = '';
                    document.getElementById('evpNoteLbl').firstChild.nodeValue = (val === 'no' ? "Let the host know why you can't make it" : 'Add a note for the host') + ' ';
                }
                var s = document.getElementById('evpSaved');
                s.textContent = res.seat_msg ? 'Saved. ' + res.seat_msg : 'Saved';
                if (typeof pkAnnounce === 'function') pkAnnounce(s.textContent);
                s.style.visibility = 'visible';
                setTimeout(function () { s.style.visibility = 'hidden'; }, 3000);
            }).catch(function () { pkAlert('Request failed — your RSVP was not saved.'); }));
        });
    });
    var ns = document.getElementById('evpNoteSave');
    if (ns) {
        var saveNote = function () {
            if (!MY_RSVP) return;
            pkBusy(ns, post('update_rsvp', { rsvp: MY_RSVP, occurrence_date: '', note: document.getElementById('evpNote').value }).then(function (res) {
                if (!res.ok) { pkAlert(res.error || 'Your note was not saved.'); return; }
                document.getElementById('evpNote').value = res.note || '';
                var s = document.getElementById('evpSaved');
                s.textContent = res.note ? 'Note sent to the host' : 'Note removed';
                if (typeof pkAnnounce === 'function') pkAnnounce(s.textContent);
                s.style.visibility = 'visible';
                setTimeout(function () { s.style.visibility = 'hidden'; }, 3000);
            }).catch(function () { pkAlert('Your note was not saved.'); }));
        };
        ns.addEventListener('click', saveNote);
        document.getElementById('evpNote').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); saveNote(); } });
    }
    var su = document.getElementById('evpSignupBtn');
    if (su) su.addEventListener('click', function () {
        pkBusy(su, post('self_signup').then(function (res) {
            if (!res.ok) { pkAlert(res.error || 'Sign-up did not go through.'); return; }
            location.reload();
        }).catch(function () { pkAlert('Request failed — sign-up did not go through.'); }));
    });
    var lv = document.getElementById('evpLeaveBtn');
    if (lv) lv.addEventListener('click', async function () {
        if (!(await pkConfirm('Remove yourself from this event?'))) return;
        pkBusy(lv, post('self_remove').then(function (res) {
            if (!res.ok) { pkAlert(res.error || 'Could not remove you.'); return; }
            location.reload();
        }).catch(function () { pkAlert('Request failed.'); }));
    });
    // The resting (blank) line of the dropdown summarizes what's scheduled,
    // e.g. "1 hr, 1 day" — so the closed control always tells the truth.
    function updateRemindLabel() {
        var none = document.getElementById('evpRemindNone');
        if (!none) return;
        var shorts = { '60': '1 hr', '180': '3 hr', '720': '12 hr', '1440': '1 day' };
        var set = [];
        document.querySelectorAll('#evpRemind option[data-set="1"]').forEach(function (o) {
            set.push(shorts[o.value] || o.value);
        });
        none.text = set.length ? set.join(', ') : 'None';
    }
    updateRemindLabel();

    // "Remind me" is a toggle: pick a time to schedule it; pick a "✓ set" time
    // again to cancel it (sent reminders are locked).
    var rm = document.getElementById('evpRemind');
    if (rm) rm.addEventListener('change', async function () {
        if (!rm.value) return;
        var opt = rm.options[rm.selectedIndex];
        var offset = rm.value;
        rm.value = '';
        if (opt.dataset.set === '1') {
            if (!(await pkConfirm('Remove this reminder?'))) return;
            post('self_reminder_remove', { offset: offset }).then(function (res) {
                if (!res.ok) { pkAlert(res.error || 'Could not remove the reminder.'); return; }
                opt.dataset.set = '0';
                opt.text = opt.text.replace(/ ✓ set$/, '');
                updateRemindLabel();
                pkAlert('Reminder removed.', { title: 'Reminder' });
            }).catch(function () { pkAlert('Request failed.'); });
            return;
        }
        var chosen = opt.text;
        post('self_reminder', { offset: offset }).then(function (res) {
            if (!res.ok) { pkAlert(res.error || 'Could not set the reminder.'); return; }
            opt.dataset.set = '1';
            if (opt.text.indexOf('✓') === -1) opt.text = opt.text + ' ✓ set';
            updateRemindLabel();
            if (!res.already) {
                pkAlert('Reminder set — you\'ll hear from us ' + chosen.toLowerCase() + ' the event. Pick it again to remove it.', { title: 'Reminder' });
            }
        }).catch(function () { pkAlert('Request failed.'); });
    });
})();

// ── Shared helpers (copy link, comment moderation) ──────────────────────────
var EV_CSRF = <?= js_json($csrf) ?>;
var EV_EID  = <?= (int)$page_eid ?>;
function evPost(action, extra) {
    var fd = new FormData();
    fd.append('csrf_token', EV_CSRF);
    fd.append('action', action);
    fd.append('event_id', EV_EID);
    for (var k in (extra || {})) fd.append(k, extra[k]);
    return fetch('/calendar.php', { method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'} })
        .then(function (r) { return r.json(); });
}
function evToast(msg) {
    var t = document.createElement('div');
    t.textContent = msg || 'Saved';
    if (typeof pkAnnounce === 'function') pkAnnounce(t.textContent);
    t.style.cssText = 'position:fixed;bottom:1.2rem;left:50%;transform:translateX(-50%);background:var(--bg-dcfce7, #dcfce7);color:var(--fg-166534, #166534);border:1px solid var(--bd-86efac, #86efac);border-radius:8px;padding:.45rem 1rem;font-size:.85rem;font-weight:600;z-index:1200';
    document.body.appendChild(t);
    setTimeout(function () { t.remove(); }, 2500);
}
function toggleEvMore(e) {
    if (e) e.stopPropagation();
    var dd = document.getElementById('evMoreDD');
    if (dd) dd.classList.toggle('open');
}
document.addEventListener('click', function (e) {
    var dd = document.getElementById('evMoreDD');
    if (dd && dd.classList.contains('open') && !dd.contains(e.target)) dd.classList.remove('open');
});
function evpCopyLink(btn) {
    // pkCopy falls back to execCommand outside a secure context and tells us
    // whether it actually worked, so a failure shows the link to copy by hand
    // instead of silently leaving the old clipboard contents in place.
    var url = location.origin + '/event.php?id=' + EV_EID;
    pkCopy(url).then(function (ok) {
        if (ok) evToast('Link copied');
        else pkAlert(url, { title: 'Event link — copy it from here' });
    });
}

// Was onclick="evpCopyLink(this);toggleEvMore()". Defined here, beside the
// function it calls, rather than in a trailing <script>: event.php has several
// </body> blocks and the trailing one belongs to a render branch that a normal
// event view never reaches, so the helper was undefined and the control dead.
function copyEventLinkAndClose(el) { evpCopyLink(el); toggleEvMore(); }

// ── Share invite (share_link_dl.php, invite.php) ──────────────────────────────
var EV_TITLE = <?= js_json((string)$ev['title']) ?>;
var EV_SHARE = null;            // the endpoint's last answer
var SITE_ICON = <?= js_json(get_setting('banner_path', '')) ?>;  // the icon pk-qr.js sets in the middle of the code
var shareWake = null;           // Wake Lock while the QR is up
function shareCall(action, extra) {
    var fd = new FormData();
    fd.append('csrf_token', EV_CSRF);
    fd.append('action', action);
    fd.append('event_id', EV_EID);
    for (var k in (extra || {})) fd.append(k, extra[k]);
    return fetch('/share_link_dl.php', { method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'} })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            var err = document.getElementById('evShareErr');
            if (!j || !j.ok) {
                if (err) { err.textContent = (j && j.error) || 'Could not reach the server.'; err.hidden = false; }
                return null;
            }
            if (err) err.hidden = true;
            EV_SHARE = j;
            renderSharePanel();
            return j;
        });
}
function renderSharePanel() {
    var j = EV_SHARE; if (!j) return;
    document.getElementById('evShareOn').hidden  = !j.on;
    document.getElementById('evShareOff').hidden = !!j.on;
    document.getElementById('evShareUrl').textContent = j.url || '';
    document.getElementById('evShareApproval').checked = !!j.approval;
    // On a phone the share sheet carries AirDrop and every app; elsewhere
    // the main button copies and the separate Copy button would repeat it.
    var canShare = !!navigator.share;
    document.getElementById('evShareGo').textContent = canShare ? 'Share\u2026' : 'Copy link';
    document.getElementById('evShareCopy').hidden = !canShare;
    var c = '';
    if (j.joined > 0) {
        c = j.joined + (j.joined === 1 ? ' person has' : ' people have') + ' joined from this link';
        if (j.waiting > 0) c += ', ' + j.waiting + ' waiting for your OK (see Pending Approval below)';
        c += '.';
    }
    document.getElementById('evShareCount').textContent = c;
}
function toggleSharePanel() {
    var p = document.getElementById('evSharePanel'), b = document.getElementById('evShareBtn');
    if (!p) return;
    var open = p.hidden;
    p.hidden = !open;
    if (b) b.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) {
        shareCall('get').then(function () { var t = document.getElementById('evShareTitle'); if (t) { t.tabIndex = -1; t.focus(); } });
    }
}
function shareText() { return 'Join me for ' + EV_TITLE + '. Save your seat here:'; }
function copyShareLink() {
    if (!EV_SHARE || !EV_SHARE.url) return;
    var url = EV_SHARE.url;
    pkCopy(url).then(function (ok) {
        if (ok) evToast('Invite link copied');
        else pkAlert(url, { title: 'Invite link: copy it from here' });
    });
}
function shareInvite() {
    if (!EV_SHARE || !EV_SHARE.url) return;
    if (!navigator.share) { copyShareLink(); return; }
    // AbortError = the host closed the sheet; nothing to say.
    navigator.share({ title: EV_TITLE, text: shareText(), url: EV_SHARE.url }).catch(function (e) {
        if (e && e.name !== 'AbortError') copyShareLink();
    });
}
function showShareQr() {
    if (!EV_SHARE || !EV_SHARE.url || !window.pkQr) return;
    var holder = document.getElementById('evShareQrImg');
    var img = pkQr.image(EV_SHARE.url, { logo: SITE_ICON, alt: 'QR code for the invite link' });
    if (!img) return;
    holder.replaceChildren(img);
    var ov = document.getElementById('evShareQr');
    ov.classList.add('open');
    var done = ov.querySelector('button'); if (done) done.focus();
    if (navigator.wakeLock && navigator.wakeLock.request) {
        navigator.wakeLock.request('screen').then(function (l) { shareWake = l; }).catch(function () {});
    }
}
function closeShareQr() {
    var ov = document.getElementById('evShareQr');
    if (!ov || !ov.classList.contains('open')) return;
    ov.classList.remove('open');
    if (shareWake) { shareWake.release().catch(function () {}); shareWake = null; }
    var b = document.querySelector('[data-act="showShareQr"]'); if (b) b.focus();
}
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeShareQr();
});
function shareApprovalChanged(el) {
    shareCall('set_approval', { on: el.checked ? '1' : '0' }).then(function (j) {
        if (j) evToast(j.approval ? 'Link joiners will wait for your OK' : 'Link joiners go straight on the list');
    });
}
async function shareLinkAction(what) {
    if (what === 'off') {
        if (!(await pkConfirm('Turn off this invite link? Anyone who opens it is told it is no longer active. People who already joined stay on the list.', { okLabel: 'Turn off', danger: true }))) return;
    } else if (EV_SHARE && EV_SHARE.on) {
        if (!(await pkConfirm('Make a new link? The old one stops working, so anyone you already sent it to will need the new one.', { okLabel: 'Make a new link' }))) return;
    }
    shareCall(what).then(function (j) { if (j) evToast(what === 'off' ? 'Invite link turned off' : 'New invite link ready'); });
}
// Comment pictures: the form is a .cm-form served by pk-comment-pic.js (footer).
async function deleteComment(id) {
    if (!(await pkConfirm('Delete this comment?'))) return;
    var fd = new FormData();
    fd.append('csrf_token', EV_CSRF);
    fd.append('action', 'delete');
    fd.append('comment_id', id);
    fetch('/comment.php', { method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'} })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (!j.ok) { pkAlert(j.error || 'Could not delete the comment.'); return; }
            var el = document.getElementById('evc-' + id);
            if (el) el.remove();
        }).catch(function () { pkAlert('Request failed.'); });
}
async function editComment(id) {
    var bodyEl = document.getElementById('evcb-' + id);
    var newBody = await pkPrompt('Edit comment', { 'default': bodyEl ? bodyEl.textContent : '' });
    if (newBody === null || newBody === undefined) return;
    newBody = String(newBody).trim();
    if (newBody === '') return;
    var fd = new FormData();
    fd.append('csrf_token', EV_CSRF);
    fd.append('action', 'edit');
    fd.append('comment_id', id);
    fd.append('body', newBody);
    fetch('/comment.php', { method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'} })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (!j.ok) { pkAlert(j.error || 'Could not save the comment.'); return; }
            if (bodyEl) bodyEl.textContent = j.body;
            evToast('Comment updated');
        }).catch(function () { pkAlert('Request failed.'); });
}
</script>

<?php if ($canManage): ?>
<!-- Compose "final details" message (ported from the calendar popup) -->
<style>
.ev-tip-wrap{position:relative;display:inline-flex;align-items:center}
.ev-tip{display:inline-flex;align-items:center;justify-content:center;width:18px;height:18px;padding:0;border:0;border-radius:50%;background:#64748b;color:#fff;font-size:.7rem;font-weight:700;line-height:1;cursor:help;flex:0 0 auto}
.ev-tip.open{background:#2563eb}
.ev-tip-text{position:absolute;top:calc(100% + 6px);right:-.4rem;z-index:250;width:max-content;max-width:260px;padding:.5rem .65rem;border-radius:6px;border:1px solid #475569;background:#1e293b;color:#fff;font-size:.74rem;font-weight:400;line-height:1.4;text-align:left;white-space:normal;box-shadow:0 4px 14px rgba(0,0,0,.2);opacity:0;visibility:hidden;transition:opacity .12s;pointer-events:none}
.ev-tip:focus-visible + .ev-tip-text,.ev-tip.open + .ev-tip-text{opacity:1;visibility:visible}
.ev-tip.shut:focus-visible:not(.open) + .ev-tip-text{opacity:0;visibility:hidden}
@media (hover:hover){.ev-tip:hover{background:#2563eb}.ev-tip:hover + .ev-tip-text{opacity:1;visibility:visible}}
@media (pointer:coarse){.ev-tip{width:24px;height:24px;font-size:.8rem}}
/* On a phone the hint spans the row it belongs to, so it cannot run off either edge. */
@media (max-width:600px){.ev-nudge-row{position:relative}.ev-nudge-row .ev-tip-wrap{position:static}.ev-nudge-row .ev-tip-text{left:.4rem;right:.4rem;width:auto;max-width:none}}
.modal-overlay{display:none;position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:1100;align-items:center;justify-content:center;padding:1rem}
.modal-overlay.open{display:flex}
.modal{background:var(--bg-ffffff, #ffffff);border-radius:14px;padding:1.1rem 1.25rem;max-width:640px;width:100%;box-shadow:0 20px 50px rgba(0,0,0,.25)}
#evInvPanel.no-send .btn-send-invites,#evInvPanel.no-send .btn-resend-inv,#evInvPanel.no-send .btn-nudge,#evInvPanel.no-send .btn-wave-send,#evInvPanel.no-send .btn-wave-time,#evInvPanel.no-send .btn-wave-clear,
#evInvPanel.no-guests .btn-approve-inv,#evInvPanel.no-guests .btn-deny-inv,#evInvPanel.no-guests .btn-give-seat{display:none !important}
.inv-rsvp-sel{padding:.2rem .35rem;border:1px solid var(--bd-cbd5e1, #cbd5e1);border-radius:5px;font-size:.78rem;background:var(--bg-ffffff, #ffffff)}
.inv-nocontact-tag{font-size:.65rem;font-weight:700;color:var(--fg-991b1b, #991b1b);background:var(--bg-fef2f2, #fef2f2);border:1px solid var(--bd-fecaca, #fecaca);border-radius:4px;padding:.05rem .3rem}
.inv-stopped-tag{font-size:.65rem;font-weight:700;color:var(--fg-92400e, #92400e);background:var(--bg-fffbeb, #fffbeb);border:1px solid var(--bd-fde68a, #fde68a);border-radius:4px;padding:.05rem .3rem;cursor:help;white-space:nowrap}
.rsvp-yes{color:var(--fg-16a34a, #16a34a);font-weight:700;font-size:.78rem}.rsvp-no{color:var(--fg-dc2626, #dc2626);font-weight:700;font-size:.78rem}.rsvp-maybe{color:var(--fg-d97706, #d97706);font-weight:700;font-size:.78rem}
</style>
<div class="modal-overlay" id="eventMsgModal" data-act-self="closeEventMsgModal">
    <div class="modal" style="display:flex;flex-direction:column;max-height:92vh;overflow-y:auto">
        <div style="display:flex;align-items:center;gap:.6rem;border-bottom:1px solid var(--bd-e2e8f0, #e2e8f0);padding-bottom:.6rem;margin-bottom:.75rem">
            <h2 style="margin:0;flex:1;font-size:1.15rem">Message going guests</h2>
            <button type="button" class="modal-close" data-act="closeEventMsgModal" aria-label="Close" style="font-size:1.5rem;line-height:1;color:var(--fg-64748b, #64748b);background:none;border:0;padding:0 .2rem;cursor:pointer">&times;</button>
        </div>
        <p style="margin-top:0;color:var(--fg-64748b, #64748b);font-size:.85rem">Send a message to your guests. They'll get it by their preferred channel; text recipients get a link to read it.</p>
        <div class="form-group">
            <label for="emSubject">Subject</label>
            <input type="text" id="emSubject" maxlength="150" placeholder="Enter a subject" style="width:100%;padding:.5rem .75rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;box-sizing:border-box">
        </div>
        <div class="form-group">
            <label for="emAudience">Send to</label>
            <select id="emAudience" style="width:100%;padding:.5rem .75rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;background:var(--bg-ffffff, #ffffff)">
                <option value="yes">Going (Yes) only</option>
                <option value="yes_maybe">Going &amp; Maybe</option>
                <option value="all">All invited (any response)</option>
            </select>
        </div>
        <?php /* flex:none, not flex:1 + min-height:0: the editor is a fixed 280px
                 plus its toolbar and status bar, so a group allowed to shrink
                 below that let the status bar overlap "Attach a PDF". The
                 modal scrolls instead when the window is short. */ ?>
        <div class="form-group" style="flex:none">
            <label for="emBody">Message</label>
            <textarea id="emBody" name="body"></textarea>
        </div>
        <div class="form-group">
            <label for="emFile">Attach a PDF <span style="font-weight:400;color:var(--fg-64748b, #64748b)">(optional, up to 5 MB; emailed as an attachment, a link for everyone else)</span></label>
            <input type="file" id="emFile" accept="application/pdf,.pdf">
        </div>
        <div style="display:flex;gap:.6rem;justify-content:flex-end;margin-top:.5rem">
            <button type="button" class="btn btn-outline" data-act="closeEventMsgModal">Cancel</button>
            <button type="button" class="btn btn-primary" id="emSendBtn" data-act="sendEventMessage">Send message</button>
        </div>
    </div>
</div>
<!-- Jodit needs BOTH files. Shipping the script without the stylesheet leaves the
     editor unstyled: the typing area collapses to a single line and the toolbar's
     SVG icons render at natural size, one of which covers the modal as a giant
     black X. Lost in the v0.2038 port of this composer from the calendar popup,
     which loads the stylesheet (calendar.php) as do league.php and admin_posts.php. -->
<?php /* Both are fetched on first use by pkLoadJodit() (pk-dialogs.js). */ ?>
<script nonce="<?= csp_nonce() ?>">
// ── Manager panel: live roster, approvals, delivery status, invites ─────────
// Ported from the calendar popup (renderInvitesPanel/pollRsvps) — one view now.
// A cancelled event's panel is a read-only record: no Send / Resend / nudge,
// no approvals, no on-behalf RSVPs (the server refuses them too).
var EV_CANCELLED = <?= $evCancelled ? 'true' : 'false' ?>;
// What this viewer may do (issue 206). The server checks each action again.
var EV_RIGHTS = <?= js_json(['guests' => !empty($canGuests), 'send' => !empty($canSend)]) ?>;
(function () {
    var p = document.getElementById('evInvPanel');
    if (p) { p.classList.toggle('no-guests', !EV_RIGHTS.guests); p.classList.toggle('no-send', !EV_RIGHTS.send); }
})();
var NOTIFS_ON   = <?= ($notifsEnabled && !$evCancelled) ? 'true' : 'false' ?>;
var ALLOW_MAYBE = <?= $allowMaybe ? 'true' : 'false' ?>;
var invBase = [], invQueue = {}, sawPending = false, invSeating = null;
var EV_KNOWN = <?= js_json($rosterKnown ?? [], JSON_FORCE_OBJECT) ?>;   // lower(roster name) -> the league's known-as name
function knownTag(name) { var k = EV_KNOWN[String(name || '').toLowerCase()]; return k && k.toLowerCase() !== String(name || '').toLowerCase() ? ' <span class="pk-known" title="Known as in the league">(' + escH(k) + ')</span>' : ''; }
var EV_KNOWN_FIRST = <?= (int)($knownFirst ?? 0) ?>;   // 0 screen name first, 1 known-as first, 2 known-as only (v1.58.0)
function evName(name) {
    var k = EV_KNOWN[String(name || '').toLowerCase()];
    if (k && k.toLowerCase() === String(name || '').toLowerCase()) return escH(k);   // only the capitals differ (v1.59.2)
    if (k && EV_KNOWN_FIRST === 2) return escH(k);
    if (k && EV_KNOWN_FIRST) return escH(k) + ' <span class="pk-known" title="Their name on the site">(' + escH(name) + ')</span>';
    return escH(name) + knownTag(name);
}
// The same name as plain text, for a toast (issue 210).
function evNameText(name) {
    var k = EV_KNOWN[String(name || '').toLowerCase()];
    if (!k || k === name) return name;
    if (k.toLowerCase() === String(name || '').toLowerCase() || EV_KNOWN_FIRST === 2) return k;
    return EV_KNOWN_FIRST ? k + ' (' + name + ')' : name;
}
// How a guest put themselves on the list (event_invites.join_source).
function viaTag(inv) {
    if (inv.via === 'share')  return ' <span class="inv-via-tag" title="Joined through your shared invite link">via link</span>';
    if (inv.via === 'walkin') return ' <span class="inv-via-tag" title="Signed up at the door with the walk-up QR">walk-in</span>';
    return '';
}
function escH(s) { return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }

// The ? beside Send reminder. The panel is redrawn on every poll, so whether
// the hint is open is kept here and drawn back in.
var nudgeTipOpen = false;
function setNudgeTip(open) {
    nudgeTipOpen = !!open;
    var b = document.getElementById('evNudgeTipBtn');
    if (!b) return;
    b.classList.toggle('open', nudgeTipOpen);
    if (nudgeTipOpen) b.classList.remove('shut');
    b.setAttribute('aria-expanded', nudgeTipOpen ? 'true' : 'false');
}
document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('#evNudgeTipBtn') : null;
    if (b) setNudgeTip(!nudgeTipOpen); else if (nudgeTipOpen) setNudgeTip(false);
});
document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    setNudgeTip(false);
    var f = document.activeElement;
    if (f && f.id === 'evNudgeTipBtn') f.classList.add('shut');
});
document.addEventListener('focusout', function (e) { if (e.target && e.target.id === 'evNudgeTipBtn') e.target.classList.remove('shut'); });
function renderInvPanel() {
    var panel = document.getElementById('evInvPanel');
    if (!panel) return;
    var rsvpClass = {yes:'rsvp-yes', no:'rsvp-no', maybe:'rsvp-maybe'};
    var approved   = invBase.filter(function(i){ return (i.approval_status||'approved')==='approved' && i.rsvp!=='no'; });
    var declined   = invBase.filter(function(i){ return (i.approval_status||'approved')==='approved' && i.rsvp==='no'; });
    var pending    = invBase.filter(function(i){ return (i.approval_status||'approved')==='pending'; });
    var waitlisted = invBase.filter(function(i){ return i.approval_status==='waitlisted'; });
    // Held for a later wave of invitations: on the list, not invited yet.
    var heldL      = invBase.filter(function(i){ return i.approval_status==='held'; });
    var firstYes   = !!(invSeating && invSeating.seating === 'first_yes');
    // The panel's own heading, with the way to everything this event sent
    // and received (event_history.php, v1.15.0).
    var ih = '<div style="display:flex;align-items:center;gap:.5rem;margin-bottom:.5rem">'
        + '<span style="flex:1;font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-64748b, #64748b)">Invites</span>'
        + '<a href="/event_history.php?id=' + EV_EID + '" style="font-size:.75rem;color:var(--fg-2563eb, #2563eb);text-decoration:none;white-space:nowrap">History</a></div>';

    if (NOTIFS_ON) {
        var q = invQueue;
        // In flight = still queued, or dispatched moments ago with no answer
        // yet (the endpoint reports those as 'sending'). Neither is "not sent".
        var inFlight = approved.filter(function(i){ return !i.sent && i.delivery === 'sending'; }).length;
        var sendingN = Math.max(q.pending || 0, inFlight);
        if (sendingN > 0) {
            ih += '<div style="background:var(--bg-eff6ff, #eff6ff);border:1px solid var(--bd-bfdbfe, #bfdbfe);border-radius:8px;padding:.5rem .7rem;margin-bottom:.7rem;font-size:.8rem;color:var(--fg-1e40af, #1e40af);font-weight:600">&#9203; ' + sendingN + ' invitation' + (sendingN===1?'':'s') + ' queued &mdash; sending now&hellip; <span style="font-weight:400;color:var(--fg-3b82f6, #3b82f6)">(updates automatically)</span></div>';
        } else if (sawPending) {
            ih += '<div style="background:var(--bg-f0fdf4, #f0fdf4);border:1px solid var(--bd-bbf7d0, #bbf7d0);border-radius:8px;padding:.5rem .7rem;margin-bottom:.7rem;font-size:.8rem;color:var(--fg-166534, #166534);font-weight:600">&#10003; All queued invitations were sent.</div>';
        }
        if (q.failed > 0) {
            ih += '<div style="background:var(--bg-fef2f2, #fef2f2);border:1px solid var(--bd-fecaca, #fecaca);border-radius:8px;padding:.5rem .7rem;margin-bottom:.7rem;font-size:.8rem;color:var(--fg-991b1b, #991b1b);font-weight:600">&#9888; ' + q.failed + ' invitation' + (q.failed===1?'':'s') + ' could not be sent after several retries. <a href="/event_history.php?id=' + EV_EID + '&status=failed" style="color:var(--fg-991b1b, #991b1b)">See what failed</a></div>';
        }
        var unsent    = approved.filter(function(i){ return !i.sent && !i.no_contact && i.delivery !== 'sending'; });
        var noContact = approved.filter(function(i){ return i.no_contact; });
        // The first invitations can be on a timer (issue 191): then this says
        // when they go out, with the same buttons a later wave has.
        var first = (invSeating && invSeating.first) || {};
        var fBtn = 'font-size:.78rem;padding:.3rem .8rem;border-radius:6px;font-weight:600;cursor:pointer;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);background:var(--bg-ffffff, #ffffff);color:var(--fg-334155, #334155)';
        var sendBtn = '<button type="button" class="btn-send-invites"' + (first.send_at_label ? ' data-early="' + escH(first.send_at_label) + '"' : '') + ' style="font-size:.78rem;padding:.3rem .8rem;border-radius:6px;border:0;background:#2563eb;color:#fff;font-weight:600;cursor:pointer">' + (first.send_at_label ? 'Send now' : 'Send Invitations') + '</button>';
        if (unsent.length && first.send_at_label) {
            ih += '<div class="ev-first-timer" style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;background:var(--bg-eff6ff, #eff6ff);border:1px solid var(--bd-bfdbfe, #bfdbfe);border-radius:8px;padding:.55rem .7rem;margin-bottom:.7rem">'
                + '<span style="flex:1;min-width:10rem;font-size:.8rem;color:var(--fg-1e40af, #1e40af);font-weight:600">&#9200; Invitations go out ' + escH(first.send_at_label) + ' to ' + unsent.length + ' ' + (unsent.length===1?'person':'people')
                + '<br><span style="font-weight:400;color:var(--fg-475569, #475569)">Nobody is sent anything before then.</span></span>'
                + (EV_CANCELLED ? '' : '<span style="display:inline-flex;gap:.35rem;flex-wrap:wrap">'
                    + '<button type="button" class="btn-wave-time" data-wave="1" data-cur="' + escH(first.send_at_input || '') + '" style="' + fBtn + '">Change time</button>'
                    + '<button type="button" class="btn-wave-clear" data-wave="1" style="' + fBtn + '">Clear time</button>' + sendBtn + '</span>')
                + '</div>';
        } else if (unsent.length) {
            var passed = first.skipped_label ? '<br><span style="font-weight:400">They were due to go out ' + escH(first.skipped_label) + ', but the event had started.</span>' : '';
            ih += '<div style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;background:var(--bg-fffbeb, #fffbeb);border:1px solid var(--bd-fde68a, #fde68a);border-radius:8px;padding:.55rem .7rem;margin-bottom:.7rem">'
                + '<span style="flex:1;min-width:0;font-size:.8rem;color:var(--fg-92400e, #92400e);font-weight:600">&#9888; Invitations not sent to ' + unsent.length + ' ' + (unsent.length===1?'person':'people') + passed + '</span>'
                + '<span style="display:inline-flex;gap:.35rem;flex-wrap:wrap">'
                + (EV_CANCELLED ? '' : '<button type="button" class="btn-wave-time" data-wave="1" data-cur="" style="' + fBtn + '" title="Send the invitations by themselves at a date and time you pick">Set a time</button>')
                + sendBtn + '</span></div>';
        }
        if (noContact.length) {
            ih += '<div style="background:var(--bg-fef2f2, #fef2f2);border:1px solid var(--bd-fecaca, #fecaca);border-radius:8px;padding:.5rem .7rem;margin-bottom:.7rem;font-size:.78rem;color:var(--fg-991b1b, #991b1b);line-height:1.45">&#9888; ' + noContact.length + ' ' + (noContact.length===1?'invitee has':'invitees have') + ' no email or phone and can’t be notified. Edit the event to add a contact for them.</div>';
        }
        // Guests who replied STOP to the site's texts and have no email to
        // fall back on: nothing the site sends reaches them (v1.50.0).
        var stoppedNoMail = approved.filter(function(i){ return i.texts_stopped && !i.can_email; });
        if (stoppedNoMail.length) {
            ih += '<div style="background:var(--bg-fffbeb, #fffbeb);border:1px solid var(--bd-fde68a, #fde68a);border-radius:8px;padding:.5rem .7rem;margin-bottom:.7rem;font-size:.78rem;color:var(--fg-92400e, #92400e);line-height:1.45">&#9888; ' + stoppedNoMail.length + ' ' + (stoppedNoMail.length===1?'guest has':'guests have') + ' replied STOP to texts and ' + (stoppedNoMail.length===1?'has':'have') + ' no email on file, so the site cannot reach them. Edit the event to add an email, or let them know yourself.</div>';
        }
        var nonresp = approved.filter(function(i){ return i.sent && !i.rsvp && !i.no_contact; });
        if (nonresp.length) {
            ih += '<div class="ev-nudge-row" style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;padding:.55rem .7rem;margin-bottom:.7rem">'
                + '<span style="flex:1;min-width:0;font-size:.8rem;color:var(--fg-475569, #475569);font-weight:600">&#9200; ' + nonresp.length + ' of ' + (approved.length + declined.length) + ' haven&rsquo;t answered yet</span>'
                + '<span class="ev-tip-wrap"><button type="button" class="ev-tip' + (nudgeTipOpen ? ' open' : '') + '" id="evNudgeTipBtn" aria-label="About Send reminder" aria-describedby="evNudgeTip" aria-expanded="' + (nudgeTipOpen ? 'true' : 'false') + '">?</button>'
                + '<span class="ev-tip-text" id="evNudgeTip" role="tooltip">This asks for an answer. It goes only to guests who were sent the invitation and have not answered. Anyone who said Yes, Maybe or No gets nothing. Each guest gets it once a day at most. The reminders before the game are set in Edit Event.</span></span>'
                + '<button type="button" class="btn-nudge" style="font-size:.78rem;padding:.3rem .8rem;border-radius:6px;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);background:var(--bg-ffffff, #ffffff);color:var(--fg-334155, #334155);font-weight:600;cursor:pointer">Send reminder</button></div>';
        }
    }

    // Later waves of invitations: who is in each, whether it has gone out,
    // its timer, and the buttons to send it or set a time.
    var waves = (invSeating && invSeating.waves) || [];
    if (waves.length) {
        var wBtn = 'font-size:.76rem;padding:.28rem .7rem;border-radius:6px;font-weight:600;cursor:pointer;';
        var seatsLine = invSeating.capacity == null ? ''
            : (invSeating.open > 0 ? invSeating.open + ' seat' + (invSeating.open === 1 ? '' : 's') + ' open' : 'Every seat is taken');
        ih += '<div class="ev-waves" style="background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;padding:.55rem .7rem;margin-bottom:.7rem">'
            + '<div style="display:flex;align-items:baseline;gap:.5rem;flex-wrap:wrap;margin-bottom:.15rem">'
            + '<span style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-64748b, #64748b)">Waves of invitations</span>'
            + (seatsLine ? '<span style="font-size:.76rem;color:var(--fg-475569, #475569)">' + seatsLine + '</span>' : '') + '</div>';
        if (!invSeating.first_invitations_out && waves.some(function(w){ return w.held > 0; })) {
            ih += (invSeating.first && invSeating.first.send_at_label)
                ? '<div class="ev-wave-first" style="font-size:.76rem;color:var(--fg-1e40af, #1e40af);background:var(--bg-eff6ff, #eff6ff);border:1px solid var(--bd-bfdbfe, #bfdbfe);border-radius:6px;padding:.3rem .5rem;margin:.3rem 0">The first invitations go out ' + escH(invSeating.first.send_at_label) + '. A wave timed before that waits for them.</div>'
                : '<div class="ev-wave-first" style="font-size:.76rem;color:var(--fg-92400e, #92400e);background:var(--bg-fffbeb, #fffbeb);border:1px solid var(--bd-fde68a, #fde68a);border-radius:6px;padding:.3rem .5rem;margin:.3rem 0">The first invitations have not been sent yet. A wave with a time set waits for them.</div>';
        }
        waves.forEach(function (w) {
            var ppl = function (n) { return n + (n === 1 ? ' person' : ' people'); };
            ih += '<div class="ev-wave" data-wave="' + w.wave + '" style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;padding:.35rem 0;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">';
            if (w.held <= 0) {
                ih += '<span style="flex:1;min-width:0;font-size:.8rem;color:var(--fg-475569, #475569)"><strong>Wave ' + w.wave + '</strong>: ' + (w.sent_at ? 'sent to ' + ppl(w.people) : ppl(w.people) + ', all invited') + '</span></div>';
                return;
            }
            var state = '';
            if (w.send_at_label) {
                state = 'Goes out ' + escH(w.send_at_label) + (invSeating.capacity != null ? ' if a seat is open' : '');
            } else if (w.skipped_label) {
                var why = w.skip_reason === 'full' ? 'every seat was taken'
                        : w.skip_reason === 'first_not_sent' ? 'the first invitations had not been sent'
                        : w.skip_reason === 'started' ? 'the event had started' : 'it could not go out';
                state = '<span class="ev-wave-skipped" style="color:var(--fg-92400e, #92400e)">&#9888; Not sent ' + escH(w.skipped_label) + ': ' + why + '</span>';
            }
            ih += '<span style="flex:1;min-width:9rem;font-size:.8rem;color:var(--fg-334155, #334155)"><strong>Wave ' + w.wave + '</strong>: ' + ppl(w.held) + ' not invited yet'
                + (state ? '<br><span class="ev-wave-state" style="font-size:.76rem;color:var(--fg-475569, #475569)">' + state + '</span>' : '') + '</span>';
            if (!EV_CANCELLED) {
                ih += '<span style="display:inline-flex;gap:.35rem;flex-wrap:wrap">'
                    + '<button type="button" class="btn-wave-time" data-wave="' + w.wave + '" data-cur="' + escH(w.send_at_input || '') + '" style="' + wBtn + 'border:1.5px solid var(--bd-cbd5e1, #cbd5e1);background:var(--bg-ffffff, #ffffff);color:var(--fg-334155, #334155)">' + (w.send_at_label ? 'Change time' : 'Set a time') + '</button>'
                    + (w.send_at_label ? '<button type="button" class="btn-wave-clear" data-wave="' + w.wave + '" style="' + wBtn + 'border:1.5px solid var(--bd-cbd5e1, #cbd5e1);background:var(--bg-ffffff, #ffffff);color:var(--fg-334155, #334155)">Clear time</button>' : '')
                    + '<button type="button" class="btn-wave-send" data-wave="' + w.wave + '" data-n="' + w.held + '" style="' + wBtn + 'border:0;background:#2563eb;color:#fff">Send now</button></span>';
            }
            ih += '</div>';
        });
        ih += '</div>';
    }

    function rsvpSel(inv) {
        var r = inv.rsvp || '';
        if (EV_CANCELLED || !EV_RIGHTS.guests) {
            return '<span class="' + (rsvpClass[r] || '') + '" style="min-width:2.6rem;display:inline-block">' + (r ? r.charAt(0).toUpperCase() + r.slice(1) : '&ndash;') + '</span>';
        }
        return '<select class="inv-rsvp-sel" data-username="' + escH(inv.username) + '">'
            + '<option value=""' + (r===''?' selected':'') + '>--</option>'
            + '<option value="yes"' + (r==='yes'?' selected':'') + '>Yes</option>'
            + '<option value="no"' + (r==='no'?' selected':'') + '>No</option>'
            + (ALLOW_MAYBE ? '<option value="maybe"' + (r==='maybe'?' selected':'') + '>Maybe</option>' : '')
            + '</select>';
    }

    // Guests on the list, grouped by answer (Bernard, 2026-10-28): who is
    // coming, who might, who has not said, each with its count, the same
    // way the declined list below reads.
    // What the guest wrote with their answer (issue 211): hosts only.
    function noteLine(inv) {
        return inv.rsvp_note ? '<span class="inv-rsvp-note" style="display:block;flex-basis:100%;font-size:.8rem;font-style:italic;color:var(--fg-64748b, #64748b);text-decoration:none">&ldquo;' + escH(inv.rsvp_note) + '&rdquo;</span>' : '';
    }
    // "was Yes": the guest changed their answer. And a link to that guest's
    // part of the History page, when there is anything there.
    function wasTag(inv) {
        var w = { yes: 'Yes', no: 'No', maybe: 'Maybe' }[inv.rsvp_was];
        return (w ? ' <span class="inv-rsvp-was" title="Changed their answer" style="font-size:.72rem;color:var(--fg-64748b, #64748b);white-space:nowrap;border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:999px;padding:0 .4rem;text-decoration:none">was ' + w + '</span>' : '')
             + (inv.has_history ? ' <a class="inv-hist-link" href="/event_history.php?id=' + EV_EID + '&amp;guest=' + encodeURIComponent(inv.username) + '" style="font-size:.72rem;color:var(--fg-2563eb, #2563eb);text-decoration:none;white-space:nowrap">History</a>' : '');
    }
    function invRow(inv) {
        ih += '<div style="font-size:.875rem;color:var(--fg-334155, #334155);display:flex;align-items:center;gap:.5rem;flex-wrap:wrap">' + rsvpSel(inv)
            + '<span style="flex:1;min-width:0">' + evName(inv.username) + viaTag(inv) + wasTag(inv) + noteLine(inv)
            + (inv.no_contact ? ' <span class="inv-nocontact-tag" title="No email or phone on file">no contact</span>' : '')
            + (inv.texts_stopped ? ' <span class="inv-stopped-tag" title="' + (inv.can_email
                ? 'Replied STOP, so the site cannot text them. Their invitations and reminders go by email instead.'
                : 'Replied STOP, so the site cannot text them, and there is no email on file. They can text START to get texts again.') + '">texts stopped</span>' : '') + '</span>';
        if (inv.delivery === 'failed') {
            ih += '<span title="' + escH(inv.delivery_error || 'Delivery failed') + '" style="font-size:.68rem;font-weight:700;color:var(--fg-dc2626, #dc2626);background:var(--bg-fef2f2, #fef2f2);border:1px solid var(--bd-fecaca, #fecaca);border-radius:5px;padding:.1rem .4rem;cursor:help">&#10007; failed</span>';
        } else if (inv.delivery === 'sending') {
            ih += '<span title="Queued — delivery in progress" style="font-size:.68rem;font-weight:700;color:var(--fg-1e40af, #1e40af);background:var(--bg-eff6ff, #eff6ff);border:1px solid var(--bd-bfdbfe, #bfdbfe);border-radius:5px;padding:.1rem .4rem">&#9203; sending</span>';
        } else if (inv.delivery === 'delivered') {
            ih += '<span title="Handed to the provider successfully" style="font-size:.68rem;font-weight:700;color:var(--fg-166534, #166534);background:var(--bg-f0fdf4, #f0fdf4);border:1px solid var(--bd-bbf7d0, #bbf7d0);border-radius:5px;padding:.1rem .4rem">&#10003;</span>';
        }
        if (NOTIFS_ON && (!inv.rsvp || inv.delivery === 'failed') && !(inv.texts_stopped && !inv.can_email)) {
            var lbl = inv.delivery === 'failed' ? 'Retry' : (inv.sent ? 'Resend' : 'Send');
            ih += '<button type="button" class="btn-resend-inv" data-username="' + escH(inv.username) + '" title="' + lbl + ' invite SMS/email" style="font-size:.7rem;padding:.15rem .5rem;border-radius:5px;border:1px solid var(--bd-cbd5e1, #cbd5e1);background:var(--bg-ffffff, #ffffff);color:var(--fg-475569, #475569);font-weight:600;cursor:pointer">' + lbl + '</button>';
        }
        ih += '</div>';
    }
    function invGroup(label, list, color, first) {
        if (!list.length) return;
        ih += '<div class="inv-group-head" style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:' + color + ';margin-top:' + (first ? '0' : '.7rem') + ';margin-bottom:.4rem">' + label + ' (' + list.length + ')</div>';
        ih += '<div style="display:flex;flex-direction:column;gap:.2rem;max-height:14rem;overflow-y:auto;padding-right:.25rem">';
        list.forEach(invRow);
        ih += '</div>';
    }
    var goingL = approved.filter(function(i){ return i.rsvp === 'yes'; });
    var maybeL = approved.filter(function(i){ return i.rsvp === 'maybe'; });
    var waitL  = approved.filter(function(i){ return !i.rsvp; });
    invGroup('Going', goingL, '#15803d', true);
    invGroup('Maybe', maybeL, '#b45309', !goingL.length);
    invGroup('No answer yet', waitL, '#64748b', !goingL.length && !maybeL.length);

    if (pending.length) {
        ih += '<div style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-d97706, #d97706);margin-top:.7rem;margin-bottom:.4rem">&#9203; Pending Approval (' + pending.length + ')</div>';
        pending.forEach(function(inv) {
            ih += '<div style="font-size:.875rem;color:var(--fg-334155, #334155);display:flex;align-items:center;gap:.4rem;flex-wrap:wrap;background:var(--bg-fefce8, #fefce8);border:1px solid var(--bd-fde68a, #fde68a);border-radius:6px;padding:.35rem .5rem;margin-bottom:.3rem">'
                + '<span style="flex:1;min-width:0">' + evName(inv.username) + viaTag(inv) + '</span>'
                + (EV_CANCELLED ? '' : '<button type="button" class="btn-approve-inv" data-username="' + escH(inv.username) + '" style="font-size:.75rem;padding:.2rem .55rem;border-radius:5px;border:0;background:#16a34a;color:#fff;font-weight:600;cursor:pointer">Approve</button>'
                + '<button type="button" class="btn-deny-inv" data-username="' + escH(inv.username) + '" style="font-size:.75rem;padding:.2rem .55rem;border-radius:5px;border:0;background:#dc2626;color:#fff;font-weight:600;cursor:pointer">Deny</button>') + '</div>';
        });
    }

    if (waitlisted.length) {
        ih += '<div style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-1e40af, #1e40af);margin-top:.7rem;margin-bottom:.4rem">' + (firstYes ? 'Waiting list' : 'Waitlisted') + ' (' + waitlisted.length + ')</div>';
        ih += '<div class="ev-waitlist">';
        waitlisted.forEach(function(inv) {
            ih += '<div style="font-size:.82rem;color:var(--fg-475569, #475569);padding:.15rem 0;display:flex;align-items:center;gap:.5rem">'
                + (firstYes && inv.place ? '<span class="ev-wait-place" style="min-width:1.4rem;font-weight:700;color:var(--fg-1e40af, #1e40af)">' + inv.place + '.</span>' : '')
                + '<span style="flex:1;min-width:0">' + evName(inv.username) + '</span>'
                + (firstYes && !EV_CANCELLED ? '<button type="button" class="btn-give-seat" data-username="' + escH(inv.username) + '" title="Seat this guest now, whatever the seat count says" style="font-size:.7rem;padding:.15rem .5rem;border-radius:5px;border:1px solid var(--bd-bfdbfe, #bfdbfe);background:var(--bg-ffffff, #ffffff);color:var(--fg-1e40af, #1e40af);font-weight:600;cursor:pointer">Give seat</button>' : '')
                + '</div>';
        });
        ih += '</div>';
    }

    // On the list for a later wave: not invited, cannot see the event yet.
    if (heldL.length) {
        var byWave = {};
        heldL.forEach(function (inv) { (byWave[inv.wave] = byWave[inv.wave] || []).push(inv); });
        Object.keys(byWave).sort(function (a, b) { return a - b; }).forEach(function (wv) {
            ih += '<div class="ev-held-head" style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-64748b, #64748b);margin-top:.7rem;margin-bottom:.4rem">Wave ' + wv + ': not invited yet (' + byWave[wv].length + ')</div>';
            ih += '<div class="ev-held" style="opacity:.75;max-height:10rem;overflow-y:auto">';
            byWave[wv].forEach(function (inv) {
                ih += '<div style="font-size:.82rem;color:var(--fg-475569, #475569);padding:.15rem 0">' + evName(inv.username)
                    + (inv.no_contact ? ' <span class="inv-nocontact-tag" title="No email or phone on file">no contact</span>' : '') + '</div>';
            });
            ih += '</div>';
        });
    }

    if (declined.length) {
        ih += '<div style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--fg-dc2626, #dc2626);margin-top:.7rem;margin-bottom:.4rem">Declined (' + declined.length + ')</div>';
        ih += '<div style="opacity:.75">';
        declined.forEach(function(inv) {
            ih += '<div style="font-size:.82rem;color:var(--fg-475569, #475569);display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;padding:.15rem 0">' + rsvpSel(inv)
                + '<span style="flex:1;min-width:0"><span style="text-decoration:line-through;text-decoration-color:#cbd5e1">' + evName(inv.username) + '</span>' + wasTag(inv) + noteLine(inv) + '</span></div>';
        });
        ih += '</div>';
    }

    panel.innerHTML = ih;
}

function pollInv() {
    if (document.hidden) return;
    fetch('/event_invites_dl.php?eid=' + EV_EID, { headers: {'X-Requested-With': 'XMLHttpRequest'} })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) {
            if (!data || !data.ok) return;
            var changed = false;
            if (JSON.stringify(invBase) !== JSON.stringify(data.base)) { invBase = data.base; changed = true; }
            if (data.invite_queue) {
                if (data.invite_queue.pending > 0) sawPending = true;
                if (data.base && data.base.some(function(i){ return i.delivery === 'sending'; })) sawPending = true;
                if (JSON.stringify(invQueue) !== JSON.stringify(data.invite_queue)) { invQueue = data.invite_queue; changed = true; }
            }
            if (data.seating && JSON.stringify(invSeating) !== JSON.stringify(data.seating)) { invSeating = data.seating; changed = true; }
            if (changed) renderInvPanel();
        }).catch(function () {});
}
pollInv();
setInterval(pollInv, 4000);

// Delegated manager actions on the panel
var evPanel = document.getElementById('evInvPanel');
if (evPanel) {
    evPanel.addEventListener('change', function (e) {
        var sel = e.target.closest('.inv-rsvp-sel');
        if (!sel) return;
        evPost('update_rsvp', { rsvp: sel.value, occurrence_date: '', target_username: sel.dataset.username })
            .then(function (res) {
                if (!res.ok) { pkAlert(res.error || 'The RSVP was not saved.'); return; }
                evToast('Saved');
                pollInv();
            }).catch(function () { pkAlert('Request failed.'); });
    });
    evPanel.addEventListener('click', async function (e) {
        var b;
        if ((b = e.target.closest('.btn-send-invites'))) {
            // Before the time the host set: say so, and the timer is done with.
            if (b.dataset.early && !(await pkConfirm('Send the invitations now instead of ' + escH(b.dataset.early) + '?', { title: 'Send now', okLabel: 'Send now' }))) return;
            var origSend = b.textContent;
            b.disabled = true; b.textContent = 'Sending…';
            evPost('send_invites').then(function (res) {
                if (!res.ok) { b.disabled = false; b.textContent = origSend; pkAlert(res.error || 'Could not send invitations.'); return; }
                if (res.sent > 0) { sawPending = true; invQueue = { pending: res.sent, dispatched: 0, failed: invQueue.failed || 0 }; evToast(res.sent + ' invitation' + (res.sent===1?'':'s') + ' queued — sending now'); renderInvPanel(); }
                else evToast('Already sent');
                pollInv();
            }).catch(function () { b.disabled = false; b.textContent = origSend; pkAlert('Network error.'); });
        } else if ((b = e.target.closest('.btn-nudge'))) {
            pkBusy(b, evPost('nudge_nonresponders').then(function (res) {
                if (!res.ok) { pkAlert(res.error || 'Could not send reminders.'); return; }
                if (res.sent > 0) { sawPending = true; evToast(res.sent + ' reminder' + (res.sent===1?'':'s') + ' queued — sending now'); }
                else { evToast('Everyone was already reminded today'); b.textContent = 'Reminded today'; }
                pollInv();
            }).catch(function () { pkAlert('Network error.'); }));
        } else if ((b = e.target.closest('.btn-resend-inv'))) {
            b.disabled = true; var orig = b.textContent; b.textContent = 'Sending…';
            evPost('resend_invite', { target_username: b.dataset.username }).then(function (res) {
                if (!res.ok) { b.disabled = false; b.textContent = orig; pkAlert(res.error || 'Could not resend invite.'); return; }
                b.textContent = 'Sent ✓';
                evToast('Invite queued');
                pollInv();
            }).catch(function () { b.disabled = false; b.textContent = orig; pkAlert('Network error.'); });
        } else if ((b = e.target.closest('.btn-wave-send'))) {
            var wv = b.dataset.wave, wn = parseInt(b.dataset.n, 10) || 0;
            var full = invSeating && invSeating.capacity != null && invSeating.open <= 0;
            var okd = await pkConfirm('Invite the ' + wn + (wn === 1 ? ' person' : ' people') + ' in wave ' + wv + ' now?'
                + (full ? '<br><br>Every seat is taken, so anyone who says yes joins the waiting list.' : ''),
                { title: 'Send wave ' + wv, okLabel: 'Send now' });
            if (!okd) return;
            pkBusy(b, evPost('send_wave', { wave: wv }).then(function (res) {
                if (!res.ok) { pkAlert(res.error || 'The wave was not sent.'); return; }
                if (res.queued > 0) sawPending = true;
                evToast(res.notifications_off ? res.invited + ' added to the guest list (the site is not sending notifications)'
                                              : res.invited + ' invitation' + (res.invited === 1 ? '' : 's') + ' queued — sending now');
                pollInv();
            }).catch(function () { pkAlert('Network error.'); }));
        } else if ((b = e.target.closest('.btn-wave-time'))) {
            var tw = b.dataset.wave;
            var when = tw === '1'
                ? await pkPrompt('When should the invitations go out? They are sent by themselves at that time, and you are told when they have gone. Until then nobody is sent anything.',
                    { title: 'Send the invitations later', inputType: 'datetime-local', default: b.dataset.cur || '', okLabel: 'Set time' })
                : await pkPrompt('When should wave ' + tw + ' go out? It is sent at that time if a seat is open. If the event is full, it is not sent and you are told.',
                    { title: 'Wave ' + tw, inputType: 'datetime-local', default: b.dataset.cur || '', okLabel: 'Set time' });
            if (when === null || when === undefined || String(when).trim() === '') return;
            pkBusy(b, evPost('set_wave_time', { wave: tw, send_at: when }).then(function (res) {
                if (!res.ok) { pkAlert(res.error || 'The time was not saved.'); return; }
                evToast('Time set'); pollInv();
            }).catch(function () { pkAlert('Network error.'); }));
        } else if ((b = e.target.closest('.btn-wave-clear'))) {
            pkBusy(b, evPost('set_wave_time', { wave: b.dataset.wave, send_at: '' }).then(function (res) {
                if (!res.ok) { pkAlert(res.error || 'The time was not cleared.'); return; }
                evToast('Time cleared'); pollInv();
            }).catch(function () { pkAlert('Network error.'); }));
        } else if ((b = e.target.closest('.btn-give-seat'))) {
            var gname = b.dataset.username;
            pkBusy(b, evPost('give_seat', { target_username: gname }).then(function (res) {
                if (!res.ok) { pkAlert(res.error || 'The seat was not given.'); return; }
                evToast(evNameText(gname) + ' has a seat'); pollInv();
            }).catch(function () { pkAlert('Network error.'); }));
        } else if ((b = e.target.closest('.btn-approve-inv')) || (b = e.target.closest('.btn-deny-inv'))) {
            var isApprove = b.classList.contains('btn-approve-inv');
            b.disabled = true;
            evPost(isApprove ? 'approve_invite' : 'deny_invite', { target_username: b.dataset.username })
                .then(function (res) {
                    if (!res.ok) { b.disabled = false; pkAlert(res.error || 'Failed.'); return; }
                    evToast(isApprove ? 'Approved' : 'Denied');
                    pollInv();
                }).catch(function () { b.disabled = false; pkAlert('Network error.'); });
        }
    });
}

// Message-guests compose (Jodit), reloading after send so history refreshes
var _emEditor = null;
var EM_JODIT_JS = <?= js_json('/vendor/jodit/jodit.min.js?v=' . APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/jodit/jodit.min.js') ?: 0), JSON_HEX_TAG) ?>;
var EM_JODIT_CSS = <?= js_json('/vendor/jodit/jodit.min.css?v=' . APP_VERSION . '.' . (@filemtime(__DIR__ . '/vendor/jodit/jodit.min.css') ?: 0), JSON_HEX_TAG) ?>;
// Resolves once the editor exists, or without one (load failed): the send path
// then reads the plain textarea.
function _emEnsureEditor() {
    if (_emEditor) return Promise.resolve();
    if (typeof pkLoadJodit !== 'function') return Promise.resolve();
    return pkLoadJodit(EM_JODIT_JS, EM_JODIT_CSS).then(_emMakeEditor, function () {});
}
function _emMakeEditor() {
    if (_emEditor) return;
    _emEditor = Jodit.make('#emBody', {
        theme: (typeof pkIsDark === 'function' && pkIsDark()) ? 'dark' : 'default',   // dark mode (v1.34.0)
        // Jodit pulls js-beautify and ACE from cdnjs on load. script-src is 'self',
        // so both are refused and the features never worked here — this just stops
        // two dead cross-origin requests and the console noise on every page with an
        // editor. Source view still opens, as a plain textarea without highlighting.
        beautifyHTML: false,
        sourceEditor: 'area',
        height: 280, toolbarAdaptive: false,
        buttons: ['bold','italic','underline','|','ul','ol','|','link','|','paragraph','align','|','undo','redo'],
        uploader: { insertImageAsBase64URI: true },
        placeholder: 'Address, parking, what to bring, etc.'
    });
}
function openEventMsgModal() {
    document.getElementById('emAudience').value = 'yes';
    document.getElementById('emSubject').value = '';
    var emf = document.getElementById('emFile'); if (emf) emf.value = '';
    document.getElementById('emBody').value = '';
    if (_emEditor) _emEditor.value = '';
    document.getElementById('eventMsgModal').classList.add('open');
    _emEnsureEditor();
}
function closeEventMsgModal() {
    document.getElementById('eventMsgModal').classList.remove('open');
}
function sendEventMessage() {
    var subject  = document.getElementById('emSubject').value.trim();
    var audience = document.getElementById('emAudience').value;
    var body     = _emEditor ? _emEditor.value : document.getElementById('emBody').value;
    var files    = (document.getElementById('emFile') || {}).files;
    var pdf      = files && files[0] ? files[0] : null;
    if (!subject) { pkAlert('Please enter a subject.'); return; }
    if (!body || !body.replace(/<[^>]*>/g, '').trim()) { pkAlert('Please write a message.'); return; }
    if (pdf && !/\.pdf$/i.test(pdf.name)) { pkAlert('Only a PDF can be attached.'); return; }
    if (pdf && pdf.size > 5 * 1024 * 1024) { pkAlert('The PDF is too large (5 MB at most).'); return; }
    var btn = document.getElementById('emSendBtn');
    btn.disabled = true; var orig = btn.textContent; btn.textContent = 'Sending…';
    var extra = { subject: subject, audience: audience, body: body };
    if (pdf) extra.attachment = pdf;   // FormData carries the File as-is
    evPost('send_event_message', extra)
        .then(function (res) {
            btn.disabled = false; btn.textContent = orig;
            if (!res.ok) { pkAlert(res.error || 'Could not send the message.'); return; }
            location.reload();
        }).catch(function () { btn.disabled = false; btn.textContent = orig; pkAlert('Could not reach the server.'); });
}
async function deleteEventMsg(mid, btn) {
    if (!(await pkConfirm('Delete this message? Guests will no longer be able to open its link.'))) return;
    btn.disabled = true;
    evPost('delete_event_message', { message_id: mid }).then(function (res) {
        if (!res.ok) { btn.disabled = false; pkAlert(res.error || 'Could not delete the message.'); return; }
        location.reload();
    }).catch(function () { btn.disabled = false; pkAlert('Network error.'); });
}
</script>
<?php endif; ?>
<?php if ($ftApp): ?>
<script nonce="<?= csp_nonce() ?>">
// Server-known facts for finaltable.js; everything live arrives with the polls.
window.FT = {
    eventId:   <?= (int)$page_eid ?>,
    csrf:      <?= js_json($csrf) ?>,
    canManage: <?= !empty($canGame) ? 'true' : 'false' ?>,
    appName:   <?= js_json((string)$ftApp['name']) ?>,
    status:    <?= js_json($ftGame ? (string)$ftGame['status'] : 'none') ?>,
    pollMs:    15000,
    // The game and betting the table plays, and every game's name, so the
    // status line can read a level the way that game posts it.
    game:      <?= js_json($ftGameKey, JSON_HEX_TAG) ?>,
    limit:     <?= js_json($ftLimit, JSON_HEX_TAG) ?>,
    games:     <?= js_json(array_map(fn($d) => $d['name'], finaltable_catalog()), JSON_HEX_TAG) ?>
};
</script>
<?php endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
<?php if ($ftApp): ?>
<script src="/finaltable.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/finaltable.js') ?: 0)) ?>" defer></script>
<?php endif; ?>
</body>
</html>
    <?php
    exit;
}

if ($token === '') {
    http_response_code(400);
    ev_show_simple('Invalid Link', 'This event link is invalid or incomplete.');
    exit;
}

// ── Look up the invite + event by token ──────────────────────────────────────
$stmt = $db->prepare('SELECT ei.id, ei.event_id, ei.username, ei.user_id, ei.rsvp, ei.approval_status,
                             e.title, e.description, e.location, e.venue_name, e.start_date, e.start_time, e.end_time, e.hide_guest_list, e.guest_list_public, e.created_by, e.cancelled_at, e.is_poker, e.invite_design, e.league_id
                      FROM event_invites ei
                      JOIN events e ON e.id = ei.event_id
                      WHERE ei.rsvp_token = ?');
$stmt->execute([$token]);
$invite = $stmt->fetch();
$stmt->closeCursor();

// Held for a later wave: not invited yet, so the link answers as a dead one
// and says nothing about the event, cancelled or not. (A guest can hold a
// working link to a held row: one invited long ago who never answered, then
// moved to a later wave.)
if (!$invite || (string)($invite['approval_status'] ?? '') === 'held') {
    ev_show_simple('Link Expired', 'This event link is no longer valid. The event may have been updated or removed.');
    exit;
}

// A cancelled event takes no RSVPs; its link says so instead.
if (!empty($invite['cancelled_at'])) {
    ev_show_simple('Event cancelled',
        '<strong>' . htmlspecialchars($invite['title']) . '</strong> on '
        . htmlspecialchars(date('l, F j', strtotime((string)$invite['start_date'])))
        . ' was cancelled by the host.');
    exit;
}

// Where this guest stands. Waiting for a seat: the page opens and says so
// (it used to say "waiting for the host to approve", which was not true).
$tokStatus = (string)(($invite['approval_status'] ?? '') ?: 'approved');
if ($tokStatus !== 'approved' && $tokStatus !== 'waitlisted') {
    ev_show_simple('Awaiting Approval',
        'Your spot for <strong>' . htmlspecialchars($invite['title']) . '</strong> is waiting for the host to approve. '
        . 'You will receive another notification once you have been approved.');
    exit;
}

// ── Build display values ─────────────────────────────────────────────────────
$eid      = (int)$invite['event_id'];
$my_rsvp  = strtolower((string)($invite['rsvp'] ?? ''));
$tokCap      = event_capacity($db, $eid);
$tokFirstYes = $tokCap['mode'] === 'first_yes';
$tokWaiting  = $tokStatus === 'waitlisted';
$tokPlace    = $tokWaiting ? (int)(event_seat_place($db, (int)$invite['id']) ?? 0) : 0;
// A waiting guest can change their answer only where a Yes is what put them
// on the list (first to say yes). In list order they have no seat to answer for.
$tokCanAnswer = !$tokWaiting || $tokFirstYes;
// Logged-in viewers see the event in THEIR timezone; logged-out invite-link viewers
// (no account tz) see it in the event creator's timezone. Labeled either way so the
// zone is unambiguous.
$_cu      = current_user();
$_tz_uid  = !empty($_cu['id']) ? (int)$_cu['id'] : ((int)($invite['created_by'] ?? 0) ?: null);
$_evt     = event_public_time_labels($invite['start_date'], $invite['start_time'] ?? null, $invite['end_time'] ?? null, $_tz_uid);
$date_lbl = $_evt['date_lbl'];
$time_lbl = $_evt['time_lbl'];

// Who's coming: approved base invitees only, names + RSVP state (no contact info).
// This link opens without signing in and can be forwarded, so what it shows of
// the list is guest_list_view_for_link()'s call: full names to a signed-in
// guest, short names when the host made the list public, else a headcount.
$listView = guest_list_view_for_link($db, $invite, $eid, $_cu);
$attStmt = $db->prepare("SELECT username, rsvp FROM event_invites
                         WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'approved'
                         ORDER BY COALESCE(sort_order, 999999), username");
$attStmt->execute([$eid]);
$going = []; $maybe = []; $declined = []; $pending = [];
$lgNames = event_league_names($db, $eid);   // the league's names (issue 210)
foreach ($attStmt->fetchAll() as $a) {
    $nm = $listView === 'short' ? public_short_name(event_guest_name_text((string)$a['username'], $lgNames, true))
                                : event_guest_name_text((string)$a['username'], $lgNames);
    switch (strtolower((string)($a['rsvp'] ?? ''))) {
        case 'yes':   $going[]    = $nm; break;
        case 'maybe': $maybe[]    = $nm; break;
        case 'no':    $declined[] = $nm; break;
        default:      $pending[]  = $nm; break; // invited, no response yet
    }
}

$rsvp_base = '/rsvp.php?token=' . urlencode($token);
$btn_meta  = [
    'yes'   => ['Yes',   '#16a34a'],
    'maybe' => ['Maybe', '#d97706'],
    'no'    => ['No',    '#dc2626'],
];

// Seats still open, the line the invite link shows (null when there is no limit).
$seatsLbl = event_seats_label($tokCap, (int)($invite['is_poker'] ?? 0) === 1);

// The host's invite design: the same look the share link wears.
require_once __DIR__ . '/_invite_design.php';
$design = invite_design_decode($invite['invite_design'] ?? null, $eid);

// Preview card. This link is what an invitation text carries, and a phone
// turns it into a card (title, a line of detail, a picture) when it can read
// these tags. The picture is the host's cover, else the league's banner, else
// the site's own share image. The detail line is the date, time and the
// venue's name: what the page already shows its holder, never the address.
$ogImg = invite_design_cover_abs($design);
if ($ogImg === null && !empty($invite['league_id'])) {
    $lb = $db->prepare('SELECT banner_path FROM leagues WHERE id = ?');
    $lb->execute([(int)$invite['league_id']]);
    $lbp = (string)($lb->fetchColumn() ?: '');
    $lb->closeCursor();
    if ($lbp !== '') $ogImg = get_site_url() . $lbp;
}
if ($ogImg === null) {
    foreach (['seo_og_image_path', 'header_banner_path', 'banner_path'] as $_k) {
        $_v = (string)get_setting($_k, '');
        if ($_v !== '') { $ogImg = get_site_url() . $_v; break; }
    }
}
$ogDesc = trim($date_lbl . ($time_lbl !== '' ? ' · ' . html_entity_decode($time_lbl, ENT_QUOTES | ENT_HTML5, 'UTF-8') : '')
        . (!empty($invite['venue_name']) ? ' · ' . $invite['venue_name'] : ''));
?><!DOCTYPE html>
<html lang="en"<?= invite_design_html_attr($design) ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($invite['title']) ?> &ndash; <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <?= invite_design_head($design) ?>
    <?php $_og = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE); ?>
    <meta name="robots" content="noindex, nofollow">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="<?= $_og($site_name) ?>">
    <meta property="og:title" content="<?= $_og($invite['title']) ?>">
    <meta property="og:description" content="<?= $_og($ogDesc) ?>">
    <?php if ($ogImg !== null): ?>
    <meta property="og:image" content="<?= $_og($ogImg) ?>">
    <?php if ($design['cover'] !== '' && $design['cover_w'] > 0 && $design['cover_h'] > 0): ?>
    <meta property="og:image:width" content="<?= (int)$design['cover_w'] ?>">
    <meta property="og:image:height" content="<?= (int)$design['cover_h'] ?>">
    <?php endif; ?>
    <?php endif; ?>
    <meta name="twitter:card" content="<?= $ogImg !== null ? 'summary_large_image' : 'summary' ?>">
    <style>
        body { background: var(--bg, var(--bg-f8fafc, #f8fafc)); }
        .ev-wrap { min-height:100vh;min-height:100dvh; display:flex; align-items:flex-start; justify-content:center; padding:1.5rem; }
        .ev-card { --ivd-pad-top:1.75rem; --ivd-pad-x:1.75rem; background:var(--bg-ffffff, #ffffff); border-radius:14px; box-shadow:0 8px 32px rgba(0,0,0,.12); padding:1.75rem 1.75rem 1.5rem; width:100%; max-width:480px; margin-top:1rem; }
        .ev-title { font-size:1.45rem; font-weight:800; color:var(--fg-1e293b, #1e293b); margin:0 0 .5rem; overflow-wrap:anywhere; }
        .ev-rsvp-btn { display:inline-block; flex:1; text-align:center; padding:.6rem .5rem; border-radius:8px; text-decoration:none; font-weight:700; font-size:.95rem; border:2px solid; }
        /* Seats left: the invite link's line (.iv-seats in invite.php), green while there is room, amber when full. */
        .ev-seats { display:inline-block; font-size:.85rem; font-weight:600; border-radius:8px; padding:.35rem .7rem; margin-top:.6rem; background:var(--bg-f0fdf4, #f0fdf4); color:var(--fg-166534, #166534); }
        .ev-seats.full { background:var(--bg-fffbeb, #fffbeb); color:var(--fg-92400e, #92400e); border:1px solid #f59e0b; }
    </style>
</head>
<body<?= invite_design_body_attr($design) ?>>
<div class="ev-wrap">
    <div class="ev-card ivd-card">
        <?= invite_design_cover($design) ?>
        <?php
        $logo = get_setting('logo_path', '');
        if ($logo): ?>
        <div style="text-align:center;margin-bottom:1rem"><img src="<?= htmlspecialchars($logo) ?>" alt="<?= htmlspecialchars($site_name) ?>" style="max-height:44px"></div>
        <?php else: ?>
        <div style="text-align:center;font-size:.82rem;color:var(--fg-64748b, #64748b);margin-bottom:1rem"><?= htmlspecialchars($site_name) ?></div>
        <?php endif; ?>

        <?php if ($tokWaiting): ?>
        <div id="evWaitNote" style="background:var(--bg-fffbeb, #fffbeb);border:1.5px solid var(--bd-f59e0b, #f59e0b);border-radius:8px;padding:.7rem 1rem;color:var(--fg-92400e, #92400e);font-size:.9rem;margin-bottom:1.1rem">
            <?php if ($tokFirstYes): ?>
            It's full, so you're on the waiting list<?= $tokPlace > 0 ? ' (number ' . $tokPlace . ')' : '' ?>. We'll tell you if a seat opens up.
            <?php else: ?>
            You're on the waiting list<?= $tokPlace > 0 ? ' (number ' . $tokPlace . ')' : '' ?>. We'll tell you if a seat opens up.
            <?php endif; ?>
        </div>
        <?php elseif (in_array($just, $validRsvp, true)): ?>
        <div style="background:var(--bg-f0fdf4, #f0fdf4);border:1.5px solid var(--bd-86efac, #86efac);border-radius:8px;padding:.7rem 1rem;color:var(--fg-166534, #166534);font-size:.9rem;margin-bottom:1.1rem">
            &#10003; Your RSVP is set to <strong><?= htmlspecialchars(ucfirst($just)) ?></strong>.<?= ($just === 'yes' && $tokFirstYes && (int)$tokCap['capacity'] > 0) ? ' You have a seat.' : '' ?>
        </div>
        <?php endif; ?>

        <h1 class="ev-title ivd-title"><?= htmlspecialchars($invite['title']) ?></h1>
        <div style="font-size:.95rem;color:var(--fg-475569, #475569);margin-bottom:.15rem"><?= htmlspecialchars($date_lbl) ?></div>
        <?php if ($time_lbl !== ''): ?>
        <div style="font-size:.95rem;color:var(--fg-475569, #475569)"><?= $time_lbl ?></div>
        <?php endif; ?>
        <?php if (!empty($invite['venue_name']) || !empty($invite['location'])): ?>
        <div style="font-size:.9rem;color:var(--fg-475569, #475569);margin-top:.35rem">
            &#128205;
            <?php if (!empty($invite['venue_name'])): ?><?= htmlspecialchars($invite['venue_name']) ?><?php endif; ?>
            <?php if (!empty($invite['venue_name']) && !empty($invite['location'])): ?>&middot;<?php endif; ?>
            <?php if (!empty($invite['location'])): ?><?= htmlspecialchars($invite['location']) ?><?php endif; ?>
            &middot; <a href="https://www.google.com/maps/search/?api=1&amp;query=<?= urlencode($invite['location'] ?: $invite['venue_name']) ?>" target="_blank" rel="noopener">Open in Maps</a>
        </div>
        <?php endif; ?>
        <?php if ($seatsLbl): ?>
        <div class="ev-seats<?= $seatsLbl['full'] ? ' full' : '' ?>"><?= htmlspecialchars($seatsLbl['text']) ?></div>
        <?php if ($seatsLbl['hint'] !== '' && !$tokWaiting && $my_rsvp !== 'yes'): ?>
        <div style="font-size:.82rem;color:var(--fg-64748b, #64748b);margin-top:.2rem"><?= htmlspecialchars($seatsLbl['hint']) ?></div>
        <?php endif; ?>
        <?php endif; ?>
        <div style="font-size:.85rem;color:var(--fg-64748b, #64748b);margin-top:.45rem">
            &#128197; Add to calendar:
            <a href="/ics.php?token=<?= urlencode($token) ?>">Apple / Outlook</a>
            &middot; <a href="/ics.php?token=<?= urlencode($token) ?>&amp;google=1" target="_blank" rel="noopener">Google</a>
        </div>

        <?php if (!empty($invite['description'])): ?>
        <div style="margin-top:1rem;font-size:.95rem;color:var(--fg-334155, #334155);line-height:1.55"><?= nl2br(htmlspecialchars($invite['description'])) ?></div>
        <?php endif; ?>

        <!-- RSVP buttons (none for a guest waiting by list position: there is
             no seat to answer for until one opens) -->
        <?php if ($tokCanAnswer): ?>
        <div style="margin-top:1.5rem">
            <div style="font-size:.8rem;font-weight:600;color:var(--fg-64748b, #64748b);margin-bottom:.5rem">
                <?php if ($tokWaiting): ?>
                    You said <strong style="color:<?= $btn_meta['yes'][1] ?>">Yes</strong> and are waiting for a seat &middot; tap to change:
                <?php elseif ($my_rsvp !== '' && isset($btn_meta[$my_rsvp])): ?>
                    You're going as <strong style="color:<?= $btn_meta[$my_rsvp][1] ?>"><?= htmlspecialchars($btn_meta[$my_rsvp][0]) ?></strong> &middot; tap to change:
                <?php else: ?>
                    Will you make it?
                <?php endif; ?>
            </div>
            <div style="display:flex;gap:.5rem">
                <?php foreach ($validRsvp as $opt):
                    [$lbl, $col] = $btn_meta[$opt];
                    $active = ($opt === $my_rsvp);
                    $style  = $active
                        ? 'background:' . $col . ';color:#fff;border-color:' . $col
                        : 'background:var(--bg-ffffff, #ffffff);color:' . $col . ';border-color:' . $col;
                ?>
                <a class="ev-rsvp-btn" style="<?= $style ?>" href="<?= htmlspecialchars($rsvp_base . '&r=' . $opt) ?>"><?= htmlspecialchars($lbl) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; /* $tokCanAnswer */ ?>

        <!-- Who's coming. When the names are withheld (a hidden list, or a
             signed-out visitor to a list that is not public) the headcount
             still shows, so guests know the party is happening. -->
        <?php
        $whos = $listView !== 'count'
              ? ev_names_block('Going', $going, '#16a34a')
              . ev_names_block('Maybe', $maybe, '#d97706')
              . ev_names_block('Invited', $pending, '#64748b')
              . ev_names_block("Can't make it", $declined, '#94a3b8')
              : '';
        if ($whos !== ''): ?>
        <div style="margin-top:1.5rem;padding-top:1.25rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)"><?= $whos ?></div>
        <?php elseif (count($going) > 0): ?>
        <div style="margin-top:1.5rem;padding-top:1.25rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0);font-size:.9rem;color:var(--fg-475569, #475569)">
            <strong style="color:var(--fg-16a34a, #16a34a)"><?= count($going) ?></strong> going<?= count($maybe) > 0 ? ' · ' . count($maybe) . ' maybe' : '' ?>
        </div>
        <?php endif; ?>

        <!-- Optional: full account features -->
        <div style="margin-top:1.5rem;padding-top:1.25rem;border-top:1px solid var(--bd-e2e8f0, #e2e8f0)">
            <?php
            $month_str = substr($invite['start_date'], 0, 7);
            $event_redirect = '/calendar.php?m=' . urlencode($month_str) . '&open=' . $eid . '&date=' . urlencode($invite['start_date']);
            // The invite row's own link says whether there is an account; a
            // stranger owning the name is not this invitee.
            $has_account = !empty($invite['user_id']);
            // Names withheld only because the visitor is signed out: signing in
            // shows them, for a guest whose invite is tied to an account.
            $namesNeedSignIn = $listView === 'count' && empty($invite['hide_guest_list']) && !$_cu && $has_account;
            ?>
            <p style="color:var(--fg-64748b, #64748b);font-size:.84rem;margin:0 0 .6rem"><?= $namesNeedSignIn ? "Log in to see who's coming, with comments and the full calendar." : 'Want comments and the full calendar?' ?></p>
            <?php
            $allow_reg = get_setting('allow_registration', '1') === '1';
            ?>
            <a href="/login.php?redirect=<?= urlencode($event_redirect) ?>" style="display:inline-block;margin:.2rem .3rem .2rem 0;padding:.45rem 1.2rem;border-radius:6px;text-decoration:none;font-weight:600;background:var(--accent);color:#fff;font-size:.88rem">Log in</a>
            <?php if (!$has_account && $allow_reg): ?>
            <a href="/register.php?redirect=<?= urlencode($event_redirect) ?>" style="display:inline-block;margin:.2rem .3rem;padding:.45rem 1.2rem;border-radius:6px;text-decoration:none;font-weight:600;border:2px solid var(--accent);color:var(--link);background:var(--bg-ffffff, #ffffff);font-size:.88rem">Create Account</a>
            <?php endif; ?>
        </div>

        <!-- Exit / close the public event page -->
        <div style="text-align:center;margin-top:1.5rem">
            <a href="/" style="color:var(--fg-64748b, #64748b);text-decoration:none;font-size:.84rem">Done &middot; Go to <?= htmlspecialchars($site_name) ?></a>
        </div>
    </div>
</div>
<?= invite_design_fx($design) ?>
</body>
</html>
