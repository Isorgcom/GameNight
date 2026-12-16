<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_posts.php';

$user      = current_user();
$db        = get_db();
$site_name = get_setting('site_name', 'Game Night');

// Dismiss the "enable two-factor" dashboard nudge (one-time, per user).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dismiss_mfa_offer') {
    if (csrf_verify() && $user) {
        $db->prepare('UPDATE users SET mfa_offer_dismissed = 1 WHERE id = ?')->execute([(int)$user['id']]);
    }
    header('Location: /');
    exit;
}
// Dismiss the "Your first game night" card (_first_night.php). Recorded in the
// help-dismissal table under its own key, so a help reset in My Settings
// brings the card back along with the bubbles.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dismiss_first_night') {
    if (csrf_verify() && $user) {
        $db->prepare("INSERT OR IGNORE INTO user_help_dismissed (user_id, screen_key) VALUES (?, 'first_night')")->execute([(int)$user['id']]);
    }
    header('Location: /');
    exit;
}

$chunk = 5;
$monthFilter = preg_match('/^\d{4}-\d{2}$/', $_GET['month'] ?? '') ? $_GET['month'] : null;

// Dates stored in UTC — compare against UTC now, display in viewer's timezone
$local_tz = new DateTimeZone(display_timezone());
$now      = (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

// Feed visibility: global posts + posts from leagues the user belongs to; never rules or globally hidden.
// "Show hidden" mode (logged-in only) flips the feed to show just the user's personally-hidden posts.
$isAdmin    = $user && ($user['role'] ?? '') === 'admin';
// Who may create events (mirrors calendar.php): admins always, others only when
// the site setting allows user-created events. Gates the "+ Add Event" button below.
$canCreateEvents = $isAdmin || ($user && get_setting('allow_user_events', '0') === '1');
$showHidden = $user && ($_GET['show'] ?? '') === 'hidden';
$_vp        = posts_feed_sql_for_user($user ? (int)$user['id'] : null, $isAdmin, $showHidden ? 'only' : 'exclude');

// This week's events (today through today+6)
$weekStart = (new DateTime('now', $local_tz))->setTime(0, 0, 0);
$weekEnd   = (clone $weekStart)->modify('+6 days');
$weekStartStr = $weekStart->format('Y-m-d');
$weekEndStr   = $weekEnd->format('Y-m-d');

$_vis = event_visibility_sql('events', $user ? (int)$user['id'] : null);
$wkStmt = $db->prepare(
    "SELECT * FROM events WHERE
       start_date <= ? AND (end_date >= ? OR (end_date IS NULL AND start_date >= ?))
       AND {$_vis['sql']}
     ORDER BY start_date, start_time"
);
$wkStmt->execute(array_merge([$weekEndStr, $weekStartStr, $weekStartStr], $_vis['params']));
$wkEvents = $wkStmt->fetchAll();

$wkByDate = build_event_by_date($wkEvents, $weekStartStr, $weekEndStr, $local_tz);

if ($monthFilter) {
    $cnt = $db->prepare("SELECT COUNT(*) FROM posts p WHERE {$_vp['sql']} AND strftime('%Y-%m', datetime(p.created_at)) = ?");
    $cnt->execute(array_merge($_vp['params'], [$monthFilter]));
    $total = (int)$cnt->fetchColumn();
    $cnt->closeCursor();
    $stmt = $db->prepare("SELECT p.id, p.title, p.content, p.created_at, p.pinned, p.league_id, p.author_id, l.name AS league_name
                          FROM posts p
                          LEFT JOIN leagues l ON l.id = p.league_id
                          WHERE {$_vp['sql']} AND strftime('%Y-%m', datetime(p.created_at)) = ?
                          ORDER BY p.pinned DESC, p.created_at DESC LIMIT ?");
    $stmt->execute(array_merge($_vp['params'], [$monthFilter, $chunk]));
} else {
    $cnt = $db->prepare("SELECT COUNT(*) FROM posts p WHERE {$_vp['sql']}");
    $cnt->execute($_vp['params']);
    $total = (int)$cnt->fetchColumn();
    $cnt->closeCursor();
    $stmt = $db->prepare("SELECT p.id, p.title, p.content, p.created_at, p.pinned, p.league_id, p.author_id, l.name AS league_name
                          FROM posts p
                          LEFT JOIN leagues l ON l.id = p.league_id
                          WHERE {$_vp['sql']}
                          ORDER BY p.pinned DESC, p.created_at DESC LIMIT ?");
    $stmt->execute(array_merge($_vp['params'], [$chunk]));
}
$posts = $stmt->fetchAll();

// Batch-load comments for all visible posts
$post_comments = [];
if (!empty($posts)) {
    $pids = array_column($posts, 'id');
    $ph   = implode(',', array_fill(0, count($pids), '?'));
    $cs   = $db->prepare("SELECT c.*, u.username, u.avatar_path FROM comments c JOIN users u ON u.id=c.user_id WHERE c.type='post' AND c.content_id IN ($ph) ORDER BY c.created_at ASC");
    $cs->execute($pids);
    foreach ($cs->fetchAll() as $c) $post_comments[$c['content_id']][] = $c;
}
$csrf = csrf_token();

// Timeline: all post months with counts (for the sidebar). Uses the same visibility filter
// as the feed so the sidebar counts reflect what this user can actually see.
$tlStmt = $db->prepare(
    "SELECT strftime('%Y-%m', datetime(p.created_at)) AS ym, COUNT(*) AS cnt
     FROM posts p
     WHERE {$_vp['sql']}
     GROUP BY ym ORDER BY ym DESC"
);
$tlStmt->execute($_vp['params']);
$tlMonths = $tlStmt->fetchAll();
// Landing mode: a visitor who is not logged in sees the marketing page. Decided
// once here because the head, the body and the footer all branch on it.
$isLanding = !$user && get_setting('show_landing_page', '0') === '1';
// The search-facing copy is a setting (Admin → Settings → Search & Sharing) so
// it can be tuned without a release. Only the landing carries it: the logged-in
// home is an app screen nobody finds through a search engine.
$seoDesc  = trim(get_setting('seo_description', ''));
if ($seoDesc === '') $seoDesc = 'Free poker tournament timer with blind schedules, game-night invites and RSVP tracking, walk-in QR check-in, payouts, and league leaderboards.';
$seoTitle = $site_name;
if ($isLanding) {
    $seoTitle = trim(get_setting('seo_title', ''));
    if ($seoTitle === '') $seoTitle = 'Free Poker Tournament Timer & League Manager | ' . $site_name;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($seoTitle, ENT_QUOTES | ENT_SUBSTITUTE) ?></title>
    <?php render_seo_meta($seoTitle, $seoDesc, ''); ?>
    <?php if ($isLanding):
        render_seo_verification();
        // Crawler-visible icon and manifest links. The footer injects the same
        // two by JavaScript for the app pages; a crawler reads the HTML.
        ?>
    <link rel="icon" href="/favicon.php">
    <link rel="apple-touch-icon" href="/img/app-icon-192.png">
    <link rel="manifest" href="/manifest.php">
    <meta name="theme-color" content="#0f172a">
    <?php
        $ldSite = get_site_url();
        render_jsonld([
            '@context' => 'https://schema.org',
            '@graph'   => [
                ['@type' => 'Organization', '@id' => $ldSite . '/#org', 'name' => $site_name,
                 'url' => $ldSite . '/', 'logo' => $ldSite . '/img/app-icon-512.png'],
                ['@type' => 'WebSite', '@id' => $ldSite . '/#website', 'name' => $site_name,
                 'url' => $ldSite . '/', 'publisher' => ['@id' => $ldSite . '/#org']],
                ['@type' => 'SoftwareApplication', 'name' => $site_name, 'url' => $ldSite . '/',
                 'applicationCategory' => 'EntertainmentApplication', 'operatingSystem' => 'Web',
                 'description' => $seoDesc,
                 'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD'],
                 'screenshot' => $ldSite . '/img/landing/action-event-form.jpg',
                 'featureList' => ['Leagues', 'Roster Management', 'Event Scheduling', 'RSVP Management',
                                   'Tournament Tools', 'Player Stats & Leaderboard', 'Walk-in QR Registration',
                                   'Privacy & Approval Controls', 'Multi-Table & Payouts', 'Smart Notifications',
                                   'Posts & Comments', 'WordPress & API'],
                 'publisher' => ['@id' => $ldSite . '/#org']],
                ['@type' => 'VideoObject', 'name' => 'GameNight intro',
                 'description' => 'How GameNight runs a home poker game: invites by text, email or WhatsApp, one-tap RSVPs, game-day check-in with buy-ins and payouts, the blind timer on every screen and on your phone, and season standings.',
                 'thumbnailUrl' => $ldSite . '/img/landing/intro-video.jpg',
                 'uploadDate' => '2026-10-31', 'duration' => 'PT1M48S',
                 'embedUrl' => 'https://www.youtube-nocookie.com/embed/vEugRW5RcFg',
                 'contentUrl' => 'https://youtu.be/vEugRW5RcFg',
                 'publisher' => ['@id' => $ldSite . '/#org']],
            ],
        ]);
    endif; ?>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <?php /* The app home's own styles (timeline sidebar, week grid): ~15 KB the
             landing page never uses but used to download and parse before it
             could paint. Emitted only when the app home actually renders. */ ?>
    <?php if (!$isLanding): ?>
    <style>
        /* ── Main layout: centered content, sidebar pinned to viewport left ── */
        .page-layout {
            max-width: 740px;
            margin: 2rem auto 0;
            padding: 0 1.5rem;
        }
        .posts-wrap { min-width: 0; }

        /* ── Timeline sidebar: fixed to far-left edge ── */
        .timeline-sidebar {
            position: fixed;
            left: 1rem;
            top: calc(92px + 1rem);
            width: 190px;
            z-index: 10;
        }
        .tl-box {
            background: var(--bg-ffffff, #ffffff);
            border: 1px solid var(--bd-e2e8f0, #e2e8f0);
            border-radius: 12px;
            padding: 1rem 1.1rem 1.25rem;
            max-height: 260px;
            overflow-y: auto;
            scroll-behavior: smooth;
        }
        .tl-heading {
            font-size: .7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .08em;
            color: var(--fg-64748b, #64748b);
            margin-bottom: .8rem;
            padding-bottom: .5rem;
            border-bottom: 1px solid var(--bd-f1f5f9, #f1f5f9);
        }
        .tl-year-label {
            font-size: .68rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .06em;
            color: var(--fg-64748b, #64748b);
            margin: .7rem 0 .2rem 1.35rem;
        }
        .tl-year-label:first-of-type { margin-top: 0; }
        /* Vertical line */
        .tl-list {
            position: relative;
            padding-left: 1.35rem;
        }
        .tl-list::before {
            content: '';
            position: absolute;
            left: 5px;
            top: 6px;
            bottom: 6px;
            width: 2px;
            background: var(--bg-e2e8f0, #e2e8f0);
            border-radius: 2px;
        }
        .tl-entry {
            position: relative;
            display: flex;
            align-items: center;
            gap: .4rem;
            padding: .22rem 0;
            text-decoration: none;
            color: var(--fg-475569, #475569);
            font-size: .82rem;
            line-height: 1.4;
            transition: color .12s;
        }
        /* Timeline dot */
        .tl-entry::before {
            content: '';
            position: absolute;
            left: -1.35rem;
            top: 50%;
            transform: translateY(-50%);
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--bg-ffffff, #ffffff);
            border: 2px solid var(--bd-cbd5e1, #cbd5e1);
            transition: border-color .12s, background .12s;
            z-index: 1;
        }
        .tl-entry:hover { color: var(--fg-2563eb, #2563eb); text-decoration: none; }
        .tl-entry:hover::before { border-color: #2563eb; background: var(--bg-dbeafe, #dbeafe); }
        .tl-entry.tl-active { color: var(--fg-2563eb, #2563eb); font-weight: 600; }
        .tl-entry.tl-active::before { background: #2563eb; border-color: #2563eb; }
        .tl-count {
            margin-left: auto;
            font-size: .68rem;
            color: var(--fg-475569, #475569);
            background: var(--bg-f1f5f9, #f1f5f9);
            border-radius: 99px;
            padding: .05rem .42rem;
            font-weight: 500;
            flex-shrink: 0;
        }
        /* Month anchor (invisible scroll target) */
        .month-anchor {
            display: block;
            visibility: hidden;
            height: 0;
            margin: 0;
            padding: 0;
        }

        /* Hide sidebar when viewport is too narrow (sidebar would overlap centered content) */
        @media (max-width: 1140px) { .timeline-sidebar { display: none; } }
        @media (max-width: 640px)  { .page-layout { padding: 0; margin-top: .5rem; } }

        .donate-banner {
            display: flex;
            align-items: center;
            gap: .65rem;
            padding: .6rem 1rem;
            margin-bottom: 1rem;
            background: linear-gradient(135deg, var(--bg-eff6ff, #eff6ff) 0%, var(--bg-dbeafe, #dbeafe) 100%);
            border: 1.5px solid var(--bd-93c5fd, #93c5fd);
            border-radius: 10px;
            font-size: .88rem;
            color: var(--fg-1e40af, #1e40af);
        }
        .donate-heart { font-size: 1.2rem; flex-shrink: 0; color: var(--fg-3b82f6, #3b82f6); }
        .donate-msg { flex: 1; }
        .donate-btn {
            flex-shrink: 0;
            padding: .35rem .9rem;
            background: #3b82f6;
            color: #fff;
            font-weight: 700;
            font-size: .82rem;
            border-radius: 6px;
            text-decoration: none;
            white-space: nowrap;
        }
        .donate-btn:hover { background: #2563eb; }

        .post-card {
            background: var(--bg-ffffff, #ffffff);
            border: 1px solid var(--bd-e2e8f0, #e2e8f0);
            border-radius: 12px;
            padding: 2rem 2.5rem;
            margin-bottom: 1.5rem;
        }
        .post-meta {
            font-size: .78rem;
            color: var(--fg-64748b, #64748b);
            margin-bottom: .6rem;
            display: flex;
            align-items: center;
            gap: .75rem;
        }
        .post-title {
            font-size: 1.4rem;
            font-weight: 700;
            color: var(--fg-0f172a, #0f172a);
            margin-bottom: .85rem;
        }
        .post-body { line-height: 1.75; color: var(--fg-334155, #334155); font-size: .97rem; overflow: hidden; }
        .post-body p  { margin-bottom: .85rem; }
        .post-body h2 { font-size: 1.2rem; margin: 1.2rem 0 .5rem; }
        .post-body h3 { font-size: 1rem; margin: 1rem 0 .4rem; }
        .post-body ul, .post-body ol { margin: .4rem 0 .85rem 1.5rem; }
        .post-body li { margin-bottom: .25rem; }
        .post-body a  { color: var(--fg-2563eb, #2563eb); }
        .post-body hr { border: none; border-top: 1px solid var(--bd-e2e8f0, #e2e8f0); margin: 1.2rem 0; }

        /* ── Constrain rich content so it never overflows the card ── */
        /* Images: scale down to container width, never overflow */
        .post-body img {
            max-width: 100%;
            height: auto;
            display: block;
            border-radius: 6px;
            margin: .5rem 0;
        }
        /* Wide tables: horizontal scroll inside the card */
        .post-body table {
            display: block;
            max-width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            border-collapse: collapse;
        }
        .post-body th,
        .post-body td {
            padding: .4rem .65rem;
            border: 1px solid var(--bd-e2e8f0, #e2e8f0);
            white-space: nowrap;
            font-size: .87rem;
        }
        /* Code / pre blocks: horizontal scroll, no text wrap */
        .post-body pre {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            background: var(--bg-f1f5f9, #f1f5f9);
            border-radius: 6px;
            padding: .75rem 1rem;
            font-size: .84rem;
            line-height: 1.5;
            margin-bottom: .85rem;
        }
        .post-body code {
            background: var(--bg-f1f5f9, #f1f5f9);
            border-radius: 3px;
            padding: .1em .35em;
            font-size: .88em;
        }
        .post-body pre code {
            background: none;
            padding: 0;
            font-size: inherit;
        }
        /* Embedded iframes (YouTube etc): responsive 16:9 */
        .post-body iframe {
            max-width: 100%;
            border-radius: 6px;
        }
        .post-card.pinned { border-color: var(--bd-fde68a, #fde68a); background: var(--bg-fffbeb, #fffbeb); }
        .pin-badge { font-size: .72rem; font-weight: 600; color: var(--fg-b45309, #b45309); background: var(--bg-fef3c7, #fef3c7); border: 1px solid var(--bd-fde68a, #fde68a); border-radius: 4px; padding: .15rem .45rem; letter-spacing: .02em; }
        .league-badge {
            font-size: .72rem; font-weight: 600; color: var(--fg-1e40af, #1e40af);
            background: var(--bg-dbeafe, #dbeafe); border: 1px solid var(--bd-93c5fd, #93c5fd); border-radius: 999px;
            padding: .15rem .6rem; text-decoration: none; letter-spacing: .01em;
        }
        .league-badge:hover { background: var(--bg-bfdbfe, #bfdbfe); color: var(--fg-1e3a8a, #1e3a8a); text-decoration: none; }

        .post-actions {
            display: flex; gap: .5rem; align-items: center;
            margin-left: auto;
        }
        .post-actions a, .post-actions button {
            font-size: .75rem; padding: .25rem .7rem;
            border-radius: 5px; border: 1px solid var(--bd-e2e8f0, #e2e8f0);
            background: var(--bg-f8fafc, #f8fafc); color: var(--fg-64748b, #64748b);
            min-width: 72px; text-align: center; line-height: 1.2;
            box-sizing: border-box;
            display: inline-flex; align-items: center; justify-content: center;
            font-family: inherit; cursor: pointer; text-decoration: none;
        }
        .post-actions a:hover, .post-actions button:hover {
            background: var(--bg-f1f5f9, #f1f5f9); color: var(--fg-1e293b, #1e293b);
        }
        .post-actions button.danger { border-color: var(--bd-fca5a5, #fca5a5); color: var(--fg-ef4444, #ef4444); }
        .post-actions button.danger:hover { background: var(--bg-fee2e2, #fee2e2); }

        /* ── Per-post kebab menu (Hide / Edit / Delete) ── */
        .post-menu-wrap { position: relative; margin-left: auto; }
        /* Reads as a button at rest, not only on hover: it was a ghost grey ···
           on a white card, which is nowhere anyone looks for an action. */
        .post-menu {
            background: var(--bg-f8fafc, #f8fafc); border: 1px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 6px;
            color: var(--fg-475569, #475569); cursor: pointer; font-size: 1.15rem; line-height: 1;
            padding: .1rem .5rem; font-family: inherit;
        }
        .post-menu:hover { background: var(--bg-e2e8f0, #e2e8f0); color: var(--fg-0f172a, #0f172a); border-color: var(--bd-cbd5e1, #cbd5e1); }
        .post-menu:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
        .post-menu-dropdown {
            display: none; position: absolute; right: 0; top: 100%; margin-top: .25rem;
            background: var(--bg-ffffff, #ffffff); border: 1px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 8px;
            box-shadow: 0 6px 18px rgba(15,23,42,.12); min-width: 132px; z-index: 30; padding: .3rem;
        }
        .post-menu-wrap.open .post-menu-dropdown { display: block; }
        .post-menu-dropdown form { margin: 0; }
        .post-menu-item {
            display: block; width: 100%; box-sizing: border-box; text-align: left;
            background: transparent; border: none; border-radius: 5px;
            padding: .4rem .6rem; font-size: .8rem; font-weight: 500; color: var(--fg-334155, #334155);
            cursor: pointer; font-family: inherit; text-decoration: none; line-height: 1.3;
        }
        .post-menu-item:hover { background: var(--bg-f1f5f9, #f1f5f9); color: var(--fg-0f172a, #0f172a); }
        .post-menu-item.danger { color: var(--fg-dc2626, #dc2626); }
        .post-menu-item.danger:hover { background: var(--bg-fee2e2, #fee2e2); }

        /* ── Hidden-post stub + show-hidden chrome ── */
        .post-hidden-stub {
            background: var(--bg-f8fafc, #f8fafc); border: 1px dashed var(--bd-cbd5e1, #cbd5e1); border-radius: 10px;
            padding: .7rem 1.1rem; margin-bottom: 1.5rem; color: var(--fg-64748b, #64748b); font-size: .85rem;
            display: flex; align-items: center; gap: .6rem;
        }
        .post-hidden-stub .post-unhide-inline {
            background: transparent; border: none; color: var(--fg-2563eb, #2563eb); cursor: pointer;
            font-weight: 600; font-size: .85rem; font-family: inherit; padding: 0; text-decoration: underline;
        }
        .hidden-badge {
            font-size: .72rem; font-weight: 600; color: var(--fg-475569, #475569);
            background: var(--bg-e2e8f0, #e2e8f0); border: 1px solid var(--bd-cbd5e1, #cbd5e1); border-radius: 4px; padding: .15rem .45rem;
        }
        .feed-toolbar { display: flex; align-items: center; gap: .75rem; margin: 0 0 1rem; }
        .feed-toolbar-label { font-weight: 700; color: var(--fg-0f172a, #0f172a); font-size: 1rem; }
        .feed-toolbar-link {
            font-size: .82rem; color: var(--fg-64748b, #64748b); text-decoration: none; font-weight: 600;
            border: 1px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 6px; padding: .3rem .7rem; background: var(--bg-f8fafc, #f8fafc);
        }
        .feed-toolbar-link:hover { background: var(--bg-f1f5f9, #f1f5f9); color: var(--fg-1e293b, #1e293b); }

        .no-posts {
            text-align: center;
            padding: 4rem 2rem;
            color: var(--fg-64748b, #64748b);
        }
        .no-posts p { font-size: 1rem; margin-top: .5rem; }

        /* ── Comments toggle ── */
        .comments-heading {
            cursor: pointer;
            user-select: none;
            display: flex; align-items: center; gap: .75rem; flex-wrap: wrap;
        }
        /* Pushed to the right end of the card's action row. */
        .post-card-actions { margin-left: auto; display: inline-flex; gap: .4rem; }
        .post-inline-act {
            background: var(--bg-f8fafc, #f8fafc); border: 1px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 6px;
            color: var(--fg-475569, #475569); cursor: pointer; font-size: .78rem; font-weight: 600;
            padding: .22rem .6rem; font-family: inherit; line-height: 1.3;
        }
        .post-inline-act:hover { background: var(--bg-e2e8f0, #e2e8f0); color: var(--fg-0f172a, #0f172a); border-color: var(--bd-cbd5e1, #cbd5e1); }
        .post-inline-act:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
        .comments-heading:hover .cmts-toggle-label { color: var(--fg-2563eb, #2563eb); }
        .cmts-toggle-label {
            display: flex;
            align-items: center;
            gap: .4rem;
            color: var(--fg-475569, #475569);
            font-size: .85rem;
            font-weight: 600;
            transition: color .12s;
        }
        .cmts-chevron {
            font-size: .65rem;
            color: var(--fg-64748b, #64748b);
            transition: transform .18s;
            display: inline-block;
            line-height: 1;
        }
        .comments-heading.open .cmts-chevron { transform: rotate(90deg); }

        /* This week's events */
        .week-preview {
            background: var(--bg-ffffff, #ffffff); border: 1px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 12px;
            padding: 1.25rem 1.5rem; margin-bottom: 1.75rem;
        }
        .week-preview-header {
            display: flex; align-items: center; justify-content: space-between;
            margin-bottom: 1rem;
        }
        .week-preview-header h2 { font-size: 1rem; font-weight: 700; color: var(--fg-0f172a, #0f172a); }
        /* :not(.btn) so this text-link styling doesn't override the +Add Event button
           (its .btn-primary white text would otherwise be recolored blue = invisible). */
        .week-preview-header a:not(.btn)  { font-size: .8rem; color: var(--fg-2563eb, #2563eb); text-decoration: none; }
        .week-preview-header a:not(.btn):hover { text-decoration: underline; }
        .week-grid {
            display: grid; grid-template-columns: repeat(7, 1fr); gap: 4px;
        }
        .wk-cell {
            border: 1px solid var(--bd-f1f5f9, #f1f5f9); border-radius: 8px;
            padding: .4rem .35rem; min-height: 68px; background: var(--bg-fafafa, #fafafa);
            min-width: 0;
        }
        .wk-cell.wk-today { background: var(--bg-eff6ff, #eff6ff); border-color: var(--bd-bfdbfe, #bfdbfe); }
        .wk-day {
            font-size: .72rem; font-weight: 700; color: var(--fg-475569, #475569);
            margin-bottom: 4px; white-space: nowrap;
        }
        .wk-cell.wk-today .wk-day { color: var(--fg-2563eb, #2563eb); }
        .wk-event {
            font-size: .65rem; padding: 1px 5px; border-radius: 3px;
            color: #fff; margin-bottom: 2px; display: block;
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
            line-height: 1.6; text-decoration: none;
        }
        .wk-event:hover { filter: brightness(1.1); }
        .wk-more { font-size: .62rem; color: var(--fg-64748b, #64748b); }
        @media (max-width: 600px) {
            .week-preview { padding: 1rem; }
            /* Switch from a 7-col grid to a horizontal scroll strip */
            .week-grid {
                display: flex;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
                gap: 5px;
                padding-bottom: 4px;
            }
            .wk-cell {
                flex: 0 0 82px;
                min-height: 60px;
                padding: .35rem .3rem;
            }
            .wk-day { font-size: .68rem; }
        }

    </style>
    <?php endif; ?>
</head>
<body>

<?php $nav_active = 'home'; $nav_user = $user; require __DIR__ . '/_nav.php'; ?>

<?php if ($isLanding):
    require __DIR__ . '/_landing.php';
    require __DIR__ . '/_footer.php';
    echo '</body></html>';
    exit;
endif; ?>

<div class="page-layout" role="main">

<!-- ── Timeline sidebar ── -->
<?php if (!empty($tlMonths)): ?>
<aside class="timeline-sidebar">
    <div class="tl-box">
        <div class="tl-heading">Post Archive</div>
        <?php
        $tlCurYear = '';
        // Group months by year and output
        $tlByYear = [];
        foreach ($tlMonths as $row) {
            [$y, $m] = explode('-', $row['ym']);
            $tlByYear[$y][] = $row;
        }
        foreach ($tlByYear as $year => $months):
        ?>
        <div class="tl-year-label"><?= htmlspecialchars($year) ?></div>
        <div class="tl-list">
            <?php foreach ($months as $row):
                $label = date('F', mktime(0, 0, 0, (int)explode('-', $row['ym'])[1], 1));
            ?>
            <a href="/?month=<?= htmlspecialchars($row['ym']) ?>"
               class="tl-entry<?= $monthFilter === $row['ym'] ? ' tl-active' : '' ?>"
               data-month="<?= htmlspecialchars($row['ym']) ?>">
                <?= htmlspecialchars($label) ?>
                <span class="tl-count"><?= (int)$row['cnt'] ?></span>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </div>
</aside>
<?php endif; ?>

<div class="posts-wrap">

    <?php /* The first-night card goes above the two-factor nudge on purpose:
             a new host came here to run a game, and that is the first thing
             they should see. */ ?>
    <?php require __DIR__ . '/_first_night.php'; ?>

    <?php if ($user && (int)($user['mfa_enabled'] ?? 0) === 0 && (int)($user['mfa_offer_dismissed'] ?? 0) === 0): ?>
    <div class="alert" style="display:flex;align-items:center;gap:.75rem;background:var(--bg-eff6ff, #eff6ff);border:1px solid var(--bd-bfdbfe, #bfdbfe);color:var(--fg-1e40af, #1e40af);margin-bottom:1.25rem">
        <span style="font-size:1.3rem" aria-hidden="true">&#128274;</span>
        <span style="flex:1">Add an extra layer of security: turn on two-factor authentication for your account.</span>
        <a href="/mfa_setup.php" class="btn btn-primary" style="white-space:nowrap;text-decoration:none">Set up</a>
        <form method="post" action="/" style="margin:0">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
            <input type="hidden" name="action" value="dismiss_mfa_offer">
            <button type="submit" aria-label="Dismiss" title="Dismiss"
                    style="background:none;border:none;color:var(--fg-1e40af, #1e40af);cursor:pointer;font-size:1.3rem;line-height:1;padding:.1rem .3rem">&times;</button>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($monthFilter): ?>
    <div style="display:flex;align-items:center;gap:.75rem;margin-bottom:1.25rem;padding:.6rem 1rem;background:var(--bg-eff6ff, #eff6ff);border:1px solid var(--bd-bfdbfe, #bfdbfe);border-radius:10px;font-size:.88rem;color:var(--fg-1e40af, #1e40af)">
        <span>&#128197; Showing posts from <strong><?= htmlspecialchars(date('F Y', mktime(0,0,0,(int)explode('-',$monthFilter)[1],1,(int)explode('-',$monthFilter)[0]))) ?></strong></span>
        <a href="/" style="margin-left:auto;color:var(--fg-2563eb, #2563eb);text-decoration:none;font-size:.82rem;white-space:nowrap">&larr; All posts</a>
    </div>
    <?php endif; ?>

    <?php if (get_setting('show_upcoming_events', '1') === '1' && get_setting('show_calendar', '1') === '1' && !$monthFilter): ?>
    <!-- This week's events -->
    <div class="week-preview">
        <div class="week-preview-header">
            <h2>&#128197; Upcoming Events</h2>
            <div style="display:flex;align-items:center;gap:.75rem">
                <?php if ($canCreateEvents): ?>
                <a class="btn btn-primary btn-sm" href="/event_edit.php" style="text-decoration:none">&#43; Add Event</a>
                <?php endif; ?>
                <?php if (get_setting('show_calendar', '1') === '1'): ?>
                <a href="/calendar.php">Full Calendar &rarr;</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="week-grid">
        <?php
        $wkCursor = clone $weekStart;
        for ($i = 0; $i < 7; $i++):
            $wds    = $wkCursor->format('Y-m-d');
            $wkEvs  = $wkByDate[$wds] ?? [];
        ?>
            <div class="wk-cell<?= $i === 0 ? ' wk-today' : '' ?>">
                <div class="wk-day"><?= $wkCursor->format('D M j') ?></div>
                <?php foreach (array_slice($wkEvs, 0, 3) as $ev): ?>
                    <?php
                    $occDate = $ev['occurrence_start'] ?? $ev['start_date'];
                    $evLink  = '/calendar.php?m=' . $wkCursor->format('Y-m')
                             . '&open=' . (int)$ev['id']
                             . '&date=' . urlencode($occDate);
                    ?>
                    <a href="<?= htmlspecialchars($evLink) ?>"
                       class="wk-event<?= !empty($ev['cancelled_at']) ? ' pk-ev-cancelled' : '' ?>"
                       style="background:<?= htmlspecialchars($ev['color']) ?>"
                       title="<?= !empty($ev['cancelled_at']) ? 'Cancelled: ' : '' ?><?= htmlspecialchars($ev['title']) ?>">
                        <?= htmlspecialchars($ev['title']) ?>
                    </a>
                <?php endforeach; ?>
                <?php if (count($wkEvs) > 3): ?>
                    <div class="wk-more">+<?= count($wkEvs) - 3 ?> more</div>
                <?php endif; ?>
            </div>
        <?php $wkCursor->modify('+1 day'); endfor; ?>
        </div>
    </div>
    <?php endif; /* show_upcoming_events && !monthFilter */ ?>

    <?php
    $_don_url = get_setting('donation_url', '');
    $_don_msg = get_setting('donation_message', '') ?: 'Enjoying Game Night? Help keep the lights on.';
    if ($_don_url !== ''):
    ?>
    <div class="donate-banner">
        <span class="donate-heart">&#10084;</span>
        <span class="donate-msg"><?= htmlspecialchars($_don_msg) ?></span>
        <a href="<?= htmlspecialchars($_don_url) ?>" target="_blank" rel="noopener" class="donate-btn">Donate</a>
    </div>
    <?php endif; ?>

    <?php if ($user): ?>
    <div class="feed-toolbar">
        <?php if ($showHidden): ?>
            <span class="feed-toolbar-label">&#128065; Hidden posts</span>
            <a class="feed-toolbar-link" href="/<?= $monthFilter ? '?month=' . urlencode($monthFilter) : '' ?>">&larr; Back to feed</a>
        <?php else: ?>
            <a class="feed-toolbar-link" href="/?show=hidden">Show hidden posts</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (empty($posts)): ?>
        <div class="no-posts">
            <div style="font-size:2.5rem">&#128196;</div>
            <p><?= $showHidden ? 'No hidden posts.' : 'No posts yet.' ?></p>
            <?php if (!$showHidden && $user && $user['role'] === 'admin'): ?>
                <a href="/admin_posts.php" class="btn btn-primary" style="margin-top:1rem">Create the first post</a>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <?php $tlPrevMonth = ''; foreach ($posts as $post):
            if (!$post['pinned']) {
                $tlPostMonth = (new DateTime($post['created_at'], new DateTimeZone('UTC')))->setTimezone($local_tz)->format('Y-m');
                if ($tlPostMonth !== $tlPrevMonth) {
                    $tlPrevMonth = $tlPostMonth;
                    echo '<div id="month-' . htmlspecialchars($tlPostMonth) . '" class="month-anchor"></div>';
                }
            }
        ?>
        <?php
            $comments = $post_comments[$post['id']] ?? [];
            include __DIR__ . '/_post_card.php';
        ?>
        <?php endforeach; ?>

        <div id="posts-sentinel" style="height:1px"></div>
        <div id="posts-loading" style="display:none;text-align:center;padding:1.5rem 0;color:var(--fg-64748b, #64748b);font-size:.88rem">
            Loading&hellip;
        </div>
    <?php endif; ?>

</div><!-- /.posts-wrap -->
</div><!-- /.page-layout -->

<script nonce="<?= csp_nonce() ?>">
// ── Timeline active-month highlight (scroll-tracked) ─────────────────────────
<?php if (!$monthFilter): ?>
(function () {
    const tlLinks = document.querySelectorAll('.tl-entry[data-month]');
    if (!tlLinks.length) return;

    function updateActive() {
        const anchors = document.querySelectorAll('.month-anchor[id]');
        if (!anchors.length) return;

        // Detection line: 30% from the top of the viewport
        const line = window.innerHeight * 0.3;
        let activeYm = anchors[0].id.replace('month-', '');

        for (const anchor of anchors) {
            if (anchor.getBoundingClientRect().top <= line) {
                activeYm = anchor.id.replace('month-', '');
            }
        }

        let changed = false;
        tlLinks.forEach(a => {
            const isActive = a.dataset.month === activeYm;
            if (isActive && !a.classList.contains('tl-active')) changed = true;
            a.classList.toggle('tl-active', isActive);
        });

        // Scroll the sidebar box so the active entry stays visible
        if (changed) {
            const box        = document.querySelector('.tl-box');
            const activeLink = box && box.querySelector('.tl-entry.tl-active');
            if (activeLink && box) {
                // getBoundingClientRect gives viewport-relative positions;
                // subtracting box's top and adding scrollTop gives offset inside the scroll container
                const boxRect  = box.getBoundingClientRect();
                const linkRect = activeLink.getBoundingClientRect();
                const linkTop  = linkRect.top - boxRect.top + box.scrollTop;
                const pad      = 36;
                if (linkTop < box.scrollTop + pad) {
                    box.scrollTop = linkTop - pad;
                } else if (linkTop + activeLink.offsetHeight > box.scrollTop + box.clientHeight - pad) {
                    box.scrollTop = linkTop + activeLink.offsetHeight - box.clientHeight + pad;
                }
            }
        }
    }

    // Throttle to one update per animation frame
    let ticking = false;
    window.addEventListener('scroll', () => {
        if (!ticking) {
            requestAnimationFrame(() => { updateActive(); ticking = false; });
            ticking = true;
        }
    }, { passive: true });

    updateActive(); // set on initial load
})();
<?php endif; ?>

// ── Infinite scroll ───────────────────────────────────────────────────────────
(function () {
    const sentinel  = document.getElementById('posts-sentinel');
    const loading   = document.getElementById('posts-loading');
    if (!sentinel) return;

    const CHUNK      = <?= (int)$chunk ?>;
    const MONTH_PARAM = <?= js_json($monthFilter ? '&month=' . $monthFilter : '') ?>;
    const SHOW_PARAM  = <?= js_json($showHidden ? '&show=hidden' : '') ?>;
    let offset      = <?= count($posts) ?>;
    let hasMore     = <?= js_json($total > count($posts)) ?>;
    let busy        = false;
    let lastMonth   = <?= js_json($tlPrevMonth ?? '') ?>;

    if (!hasMore) { sentinel.remove(); return; }

    async function loadMore() {
        if (busy || !hasMore) return;
        busy = true;
        loading.style.display = '';

        const url = '/posts_chunk.php?offset=' + offset +
                    '&limit=' + CHUNK + MONTH_PARAM + SHOW_PARAM +
                    '&prev_month=' + encodeURIComponent(lastMonth);
        try {
            const res  = await fetch(url);
            const html = await res.text();

            if (!html.trim()) {
                hasMore = false;
                sentinel.remove();
                return;
            }

            const tpl  = document.createElement('template');
            tpl.innerHTML = html;
            const frag = tpl.content;

            // Read the marker before inserting (it gets consumed with the fragment)
            const marker = frag.querySelector('[data-chunk-count]');
            const count  = marker ? parseInt(marker.dataset.chunkCount, 10) : 0;
            if (marker) {
                lastMonth = marker.dataset.lastMonth || lastMonth;
                marker.remove();
            }

            sentinel.parentNode.insertBefore(frag, sentinel);
            offset += count;

            if (count < CHUNK) {
                hasMore = false;
                sentinel.remove();
            }
        } catch (e) {
            console.error('posts_chunk fetch failed', e);
        } finally {
            busy = false;
            loading.style.display = 'none';
        }
    }

    const obs = new IntersectionObserver(entries => {
        if (entries[0].isIntersecting) loadMore();
    }, { rootMargin: '400px' });

    obs.observe(sentinel);
})();
</script>

<script nonce="<?= csp_nonce() ?>">
// ── Post-card event delegation ────────────────────────────────────────────
// _post_card.php carries no inline on* handlers; it tags elements with data-pc
// and data-confirm instead, and they are dispatched here. Delegation on
// document is what makes this work for cards injected later by posts_chunk.php
// as well as the ones rendered with the page. Step 2 of the CSP work in
// SECURITY.md: inline handlers cannot be authorised by a nonce, so they have to
// go before script-src-attr 'unsafe-inline' can be dropped.
document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-pc]');
    if (!t) return;
    var post = parseInt(t.dataset.post, 10);
    switch (t.dataset.pc) {
        case 'toggle-comments': toggleComments(post); break;
        case 'stop':            e.stopPropagation(); break;
        case 'clear-sel':       clearSel(post); break;
        case 'edit-comment':    editComment(parseInt(t.dataset.comment, 10), t); break;
    }
});

document.addEventListener('change', function (e) {
    var t = e.target.closest('[data-pc]');
    if (!t) return;
    var post = parseInt(t.dataset.post, 10);
    if (t.dataset.pc === 'sel-all')    toggleSelAll(post, t);
    if (t.dataset.pc === 'sel-change') onSelChange(post);
});

document.addEventListener('submit', function (e) {
    var f = e.target;
    if (f.dataset && f.dataset.pc === 'bulk-delete') {
        if (prepareBulkDelete(parseInt(f.dataset.post, 10), f) === false) e.preventDefault();
        return;
    }
    // data-confirm is handled by the shared pk-dispatch.js, which every page
    // gets from _footer.php. Handling it here as well fired two stacked confirm
    // dialogs on delete-post and delete-comment — the same double-dispatch class
    // that v0.2078 fixed for checkin.php.
});

function toggleComments(postId) {
    const body = document.getElementById('cmts-body-' + postId);
    const hdr  = body.previousElementSibling;
    const opening = body.style.display === 'none';
    body.style.display = opening ? '' : 'none';
    hdr.classList.toggle('open', opening);
}
</script>

<?php if ($user): ?>
<script nonce="<?= csp_nonce() ?>">
const _csrf = <?= js_json($csrf) ?>;

function editComment(id, btn) {
    const bodyEl  = document.getElementById('cbody-' + id);
    const origTxt = bodyEl.textContent;
    // Replace body with edit form
    bodyEl.innerHTML = '';
    const form = document.createElement('form');
    form.method = 'post';
    form.action = '/comment.php';
    form.style.cssText = 'margin:0';
    form.innerHTML = `
        <input type="hidden" name="csrf_token" value="${_csrf}">
        <input type="hidden" name="action" value="edit">
        <input type="hidden" name="comment_id" value="${id}">
        <input type="hidden" name="redirect" value="${location.pathname}${location.search}#post-${location.hash.replace('#','').split('post-')[1]||''}">
        <textarea name="body" required maxlength="2000"
            style="width:100%;min-height:60px;resize:vertical;font-size:.875rem;padding:.4rem .65rem;border:1px solid #2563eb;border-radius:6px;font-family:inherit;line-height:1.6">${origTxt.replace(/&/g,'&amp;').replace(/</g,'&lt;')}</textarea>
        <div style="display:flex;gap:.5rem;margin-top:.35rem">
            <button type="submit" class="btn btn-primary" style="font-size:.78rem;padding:.3rem .8rem">Save</button>
            <button type="button" class="btn btn-outline" style="font-size:.78rem;padding:.3rem .8rem"
                    data-act="cancelEdit" data-a1="${id}" data-a2="@self">Cancel</button>
        </div>`;
    bodyEl.appendChild(form);
    form.querySelector('textarea').focus();
    // Store original so cancel can restore it
    bodyEl.dataset.orig = origTxt;
    btn.style.display = 'none';
    btn._editBtn = btn;
}

function cancelEdit(id, cancelBtn) {
    const bodyEl = document.getElementById('cbody-' + id);
    bodyEl.textContent = bodyEl.dataset.orig;
    const actions = bodyEl.closest('.comment-content').querySelector('.comment-actions');
    actions.querySelectorAll('button[title="Edit"]').forEach(b => b.style.display = '');
}

function onSelChange(postId) {
    const sec     = document.getElementById('csec-' + postId);
    const all     = sec.querySelectorAll('.comment-sel');
    const checked = sec.querySelectorAll('.comment-sel:checked');
    const bar     = document.getElementById('bulk-' + postId);
    const countEl = document.getElementById('bulkcount-' + postId);
    bar.style.display = checked.length > 0 ? '' : 'none';
    countEl.textContent = checked.length + ' selected';
    const selAll = sec.querySelector('.sel-all');
    if (selAll) {
        selAll.indeterminate = checked.length > 0 && checked.length < all.length;
        selAll.checked = all.length > 0 && checked.length === all.length;
    }
}

function toggleSelAll(postId, cb) {
    document.getElementById('csec-' + postId)
        .querySelectorAll('.comment-sel').forEach(c => c.checked = cb.checked);
    onSelChange(postId);
}

function clearSel(postId) {
    document.getElementById('csec-' + postId)
        .querySelectorAll('.comment-sel').forEach(c => c.checked = false);
    onSelChange(postId);
}

function prepareBulkDelete(postId, form) {
    const ids = Array.from(
        document.getElementById('csec-' + postId).querySelectorAll('.comment-sel:checked')
    ).map(c => parseInt(c.value));
    if (!ids.length) return false;
    pkConfirm('Delete ' + ids.length + ' comment' + (ids.length !== 1 ? 's' : '') + '?', {okLabel:'Delete', danger:true}).then(function(ok){
        if (!ok) return;
        form.querySelector('[name="comment_ids"]').value = JSON.stringify(ids);
        form.submit();
    });
    return false;
}
</script>
<?php endif; ?>

<?php if ($user): ?>
<script nonce="<?= csp_nonce() ?>">
// Per-post kebab menu + personal hide/unhide. Delegated on document so cards
// loaded later by infinite scroll work without re-binding.
(function () {
    const POST_CSRF = <?= js_json($csrf) ?>;

    function closeMenus(except) {
        document.querySelectorAll('.post-menu-wrap.open').forEach(function (w) {
            if (w !== except) w.classList.remove('open');
        });
    }
    function postHide(action, postId) {
        const fd = new FormData();
        fd.append('csrf_token', POST_CSRF);
        fd.append('action', action);
        fd.append('post_id', postId);
        return fetch('/post_hide_dl.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); });
    }

    document.addEventListener('click', function (e) {
        const menuBtn = e.target.closest('.post-menu');
        if (menuBtn) {
            e.preventDefault();
            const wrap = menuBtn.closest('.post-menu-wrap');
            const willOpen = !wrap.classList.contains('open');
            closeMenus(wrap);
            wrap.classList.toggle('open', willOpen);
            return;
        }

        const hideBtn = e.target.closest('.post-hide-btn');
        if (hideBtn) {
            e.preventDefault();
            closeMenus(null);
            const card = hideBtn.closest('.post-card');
            const pid  = hideBtn.getAttribute('data-post-id');
            postHide('hide', pid).then(function (j) {
                if (!j.ok) { pkAlert(j.error || 'Could not hide post'); return; }
                const stub = document.createElement('div');
                stub.className = 'post-hidden-stub';
                stub.innerHTML = '&#128065; Post hidden &middot; <button type="button" class="post-unhide-inline" data-post-id="' + pid + '">Undo</button>';
                card.style.display = 'none';
                card.parentNode.insertBefore(stub, card);
            });
            return;
        }

        const undoBtn = e.target.closest('.post-unhide-inline');
        if (undoBtn) {
            e.preventDefault();
            const pid  = undoBtn.getAttribute('data-post-id');
            const stub = undoBtn.closest('.post-hidden-stub');
            postHide('unhide', pid).then(function (j) {
                if (!j.ok) { pkAlert(j.error || 'Could not undo'); return; }
                const card = document.getElementById('post-' + pid);
                if (card) card.style.display = '';
                if (stub) stub.remove();
            });
            return;
        }

        const unhideBtn = e.target.closest('.post-unhide-btn');
        if (unhideBtn) {
            e.preventDefault();
            closeMenus(null);
            const pid  = unhideBtn.getAttribute('data-post-id');
            const card = unhideBtn.closest('.post-card');
            postHide('unhide', pid).then(function (j) {
                if (!j.ok) { pkAlert(j.error || 'Could not unhide'); return; }
                if (card) card.remove();
            });
            return;
        }

        // A click anywhere outside an open dropdown closes the menus.
        if (!e.target.closest('.post-menu-dropdown')) closeMenus(null);
    });
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/_footer.php'; ?>

</body>
</html>
