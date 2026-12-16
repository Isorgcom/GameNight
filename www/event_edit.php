<?php
/**
 * Standalone add/edit event page.
 *
 * Full-page version of the calendar's event editor modal (Phase 1: reachable by
 * direct URL only; the modal remains the calendar's default editor until Phase 2
 * flips the entry points). Uses the same field names/IDs and the same shared
 * save path (_event_save.php) as the modal, so behavior is identical — including
 * the RSVP/token preservation rules on invite re-saves.
 *
 * GET params:
 *   id=N            edit event N (requires can_manage_event)
 *   date=YYYY-MM-DD prefill start date for a new event
 *   occ=YYYY-MM-DD  manage a single occurrence's invites (recurring events)
 *   m=YYYY-MM       calendar month to return to after save/cancel
 *   wk=YYYY-MM-DD   calendar week (Sunday) to return to after save/cancel
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_finaltable.php';   // the games an online table may play, for the poker bar

$current = require_login();
$db      = get_db();
$isAdmin = $current['role'] === 'admin';

if (get_setting('show_calendar', '1') !== '1') {
    http_response_code(403);
    exit('Calendar is disabled.');
}

$allowUserEvents = get_setting('allow_user_events', '0') === '1';
$canCreateEvents = $isAdmin || $allowUserEvents;
$allowMaybe      = get_setting('allow_maybe_rsvp', '1') === '1';

// ── Return-context + prefill params ─────────────────────────────────────────
$backM  = preg_match('/^\d{4}-\d{2}$/', $_GET['m'] ?? '')        ? $_GET['m']    : '';
$backWk = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['wk'] ?? '') ? $_GET['wk']   : '';
$prefillDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'] ?? '') ? $_GET['date'] : '';
$occDate     = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['occ']  ?? '') ? $_GET['occ']  : '';

session_start_safe();
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ── POST: save through the shared path, then return to the calendar ─────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid request token.'];
        header('Location: /calendar.php');
        exit;
    }
    $action = ($_POST['action'] ?? '') === 'edit' ? 'edit' : 'add';
    // Permission gates mirror calendar.php: creation needs the user-events setting
    // (or admin); editing needs can_manage_event for this specific event.
    if ($action === 'add' && !$canCreateEvents) {
        http_response_code(403); exit('Access denied.');
    }
    if ($action === 'edit') {
        $chkId = (int)($_POST['id'] ?? 0);
        if ($chkId <= 0 || !can_manage_event($db, $chkId, (int)$current['id'], $isAdmin)) {
            http_response_code(403); exit('You can only modify events you manage.');
        }
    }

    // "Save & design invite": a quiet save that lands on the invite's design
    // page. It never sends invitations, whatever an earlier click left in
    // send_after_save: the point is to design before anything goes out.
    $afterDesign = ($_POST['after_save'] ?? '') === 'design';
    if ($afterDesign) $_POST['send_after_save'] = '';

    require_once __DIR__ . '/_event_save.php';
    $res = event_save_from_post($db, $current, $isAdmin, $allowMaybe);
    if (!$res['ok']) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => $res['error']];
        // Re-show the editor so nothing typed is lost server-side context-wise.
        $qs = $_POST['id'] ? ('?id=' . (int)$_POST['id']) : '';
        if (!empty($_POST['month_param'])) $qs .= ($qs ? '&' : '?') . 'm=' . urlencode($_POST['month_param']);
        if (!empty($_POST['occurrence_date'])) $qs .= ($qs ? '&' : '?') . 'occ=' . urlencode($_POST['occurrence_date']);
        header('Location: /event_edit.php' . $qs);
        exit;
    }
    if (($res['invites_sent'] ?? 0) > 0) {
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Event saved. ' . (int)$res['invites_sent'] . ' invitation(s) queued — delivery runs in the background (the event page shows progress).'];
    } else {
        $_SESSION['flash'] = ['type' => 'success', 'msg' => $action === 'add' ? 'Event added.' : 'Event updated.'];
    }

    // Land on the canonical event page after save: it has the roster and Send
    // Invitations, and unlike the calendar ?open= deep link it can't miss when
    // the viewer's timezone shifts the event onto a different calendar day.
    if (!empty($res['event_id'])) {
        // A duplicate keeps the look of the event it was copied from (its own
        // copy of the cover). Only from an event this host manages.
        $copyDesignFrom = (int)($_POST['copy_design_from'] ?? 0);
        if ($action === 'add' && $copyDesignFrom > 0
            && can_manage_event($db, $copyDesignFrom, (int)$current['id'], $isAdmin)) {
            require_once __DIR__ . '/_invite_design.php';
            invite_design_copy($db, $copyDesignFrom, (int)$res['event_id']);
        }
        header('Location: ' . ($afterDesign ? '/invite_design.php?id=' : '/event.php?id=') . (int)$res['event_id']);
        exit;
    }
    $back_wk = $_POST['wk_param'] ?? '';
    $back_m  = $_POST['month_param'] ?? '';
    if (!empty($back_wk)) {
        header('Location: /calendar.php?wk=' . urlencode($back_wk));
    } else {
        header('Location: /calendar.php' . ($back_m ? '?m=' . urlencode($back_m) : ''));
    }
    exit;
}

// ── GET: load the event (edit) or defaults (add) ─────────────────────────────
$eid   = (int)($_GET['id'] ?? 0);
$event = null;
$eventInvitesRows = [];
$pokerRow = null;
$isCopy = false;

if ($eid > 0) {
    if (!can_manage_event($db, $eid, (int)$current['id'], $isAdmin)) {
        http_response_code(403); exit('You can only edit events you manage.');
    }
    $row = $db->prepare('SELECT * FROM events WHERE id = ?');
    $row->execute([$eid]);
    $event = $row->fetch();
    $row->closeCursor();
    if (!$event) { http_response_code(404); exit('Event not found.'); }
    if (!empty($event['cancelled_at'])) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => EVENT_CANCELLED_MSG . ' Duplicate it to plan a new one.'];
        header('Location: /event.php?id=' . $eid); exit;
    }

    // Viewer-tz `_input` fields so date/time inputs pre-fill in the host's tz
    // (same enrichment the calendar applies before embedding its events).
    $site_tz   = new DateTimeZone(get_setting('timezone', 'UTC'));
    $viewer_tz = new DateTimeZone(display_timezone((int)$current['id']));
    $event = event_display_times($event, $site_tz, $viewer_tz, $occDate ?: null);

    // Invites: occurrence-specific rows when managing one date, else base rows.
    if ($occDate) {
        $is = $db->prepare("SELECT ei.username, ei.phone, ei.email, ei.rsvp, ei.event_role, ei.approval_status, ei.sort_order,
                                   u.preferred_contact AS pref,
                                   (u.id IS NOT NULL) AS acct, (COALESCE(u.email, '') <> '') AS acct_email, (COALESCE(u.phone, '') <> '') AS acct_phone
                            FROM event_invites ei LEFT JOIN users u ON u.id = ei.user_id
                            WHERE ei.event_id = ? AND ei.occurrence_date = ?
                            ORDER BY COALESCE(ei.sort_order, 999999), ei.username");
        $is->execute([$eid, $occDate]);
    } else {
        $is = $db->prepare("SELECT ei.username, ei.phone, ei.email, ei.rsvp, ei.event_role, ei.approval_status, ei.sort_order,
                                   u.preferred_contact AS pref,
                                   (u.id IS NOT NULL) AS acct, (COALESCE(u.email, '') <> '') AS acct_email, (COALESCE(u.phone, '') <> '') AS acct_phone
                            FROM event_invites ei LEFT JOIN users u ON u.id = ei.user_id
                            WHERE ei.event_id = ? AND ei.occurrence_date IS NULL
                            ORDER BY COALESCE(ei.sort_order, 999999), ei.username");
        $is->execute([$eid]);
    }
    $eventInvitesRows = $is->fetchAll();

    $ps = $db->prepare('SELECT event_id, game_type, buyin_amount, num_tables, seats_per_table FROM poker_sessions WHERE event_id = ?');
    $ps->execute([$eid]);
    $pokerRow = $ps->fetch() ?: null;
    $ps->closeCursor();
} else {
    if (!$canCreateEvents) {
        http_response_code(403); exit('Access denied.');
    }

    // ── Duplicate mode (?copy=ID): prefill the ADD form from an existing event.
    // Copies title/description/location/times/color/poker/reminders/visibility
    // and the invite list — but not the date (host must pick) or any RSVPs.
    $copyId = (int)($_GET['copy'] ?? 0);
    if ($copyId > 0) {
        if (!can_manage_event($db, $copyId, (int)$current['id'], $isAdmin)) {
            http_response_code(403); exit('You can only duplicate events you manage.');
        }
        $row = $db->prepare('SELECT * FROM events WHERE id = ?');
        $row->execute([$copyId]);
        $src = $row->fetch();
        $row->closeCursor();
        if (!$src) { http_response_code(404); exit('Event not found.'); }

        $site_tz   = new DateTimeZone(get_setting('timezone', 'UTC'));
        $viewer_tz = new DateTimeZone(display_timezone((int)$current['id']));
        $src = event_display_times($src, $site_tz, $viewer_tz, null);

        $isCopy = true;
        $event  = $src;
        $event['id'] = 0;
        $event['start_date'] = '';
        $event['start_date_input'] = '';
        $event['end_date'] = null;

        // A guest with an account is copied under the account's own name: the
        // copy is a new event, its guests are resolved from their names when
        // it is saved, and a row tied to an account under a name the host
        // typed (claim_verified_invites(), auth.php) holds no address to fall
        // back on. See gn_event_duplicate() for the same rule in the API.
        $is = $db->prepare("SELECT COALESCE(u.username, ei.username) AS username, ei.phone, ei.email, ei.event_role, ei.approval_status, ei.sort_order,
                                   u.preferred_contact AS pref,
                                   (u.id IS NOT NULL) AS acct, (COALESCE(u.email, '') <> '') AS acct_email, (COALESCE(u.phone, '') <> '') AS acct_phone
                            FROM event_invites ei LEFT JOIN users u ON u.id = ei.user_id
                            WHERE ei.event_id = ? AND ei.occurrence_date IS NULL
                            ORDER BY COALESCE(ei.sort_order, 999999), ei.username");
        $is->execute([$copyId]);
        $_copySeen = [];
        foreach ($is->fetchAll() as $r) {
            $_k = strtolower((string)$r['username']);
            if (isset($_copySeen[$_k])) continue;   // one account, two rows on the original
            $_copySeen[$_k] = true;
            $r['rsvp'] = null; $eventInvitesRows[] = $r;
        }

        $ps = $db->prepare('SELECT event_id, game_type, buyin_amount, num_tables, seats_per_table FROM poker_sessions WHERE event_id = ?');
        $ps->execute([$copyId]);
        $pokerRow = $ps->fetch() ?: null;
        $ps->closeCursor();
    }
}

// Which address each saved guest is notified at: an account's own
// preferred_contact rides on the row from the join above; a typed-in guest
// takes the host's contact "Invite via" (or the linked account's choice), the
// way guest_invite_channel() will at send time. Display only, for the glyphs.
if ($eventInvitesRows) {
    $prefOwner = $eid > 0 ? (int)($event['created_by'] ?? 0) : (int)$current['id'];
    $hostPrefs = host_contact_prefs($db, $prefOwner);
    // Guests whose number replied STOP to the site's texts (_sms_optout.php):
    // the row's phone glyph says so. Worked out here, so no number is sent to
    // the page for a guest with an account.
    require_once __DIR__ . '/_sms_optout.php';
    $stoppedNames = sms_optout_names_on_event($db, $eid > 0 ? $eid : (int)($copyId ?? 0));
    foreach ($eventInvitesRows as &$_ir) {
        $_irName = strtolower(trim((string)$_ir['username']));
        if (($_ir['pref'] ?? '') === '') $_ir['pref'] = $hostPrefs[$_irName] ?? '';
        $_ir['stop'] = isset($stoppedNames[$_irName]) ? 1 : 0;
    }
    unset($_ir);
}

// Editor option sources
$myLeaguesForForm = user_leagues((int)$current['id']);
// The site default reminders (minutes before the start) a new event starts
// with; an empty list is a real default (none). An event's own list is
// applied by the script below, so the panel is built by pk-reminders.js.
$reminder_default_offsets = json_decode(get_setting('default_reminder_offsets', '[2880,720]'), true);
if (!is_array($reminder_default_offsets)) $reminder_default_offsets = [2880, 720];
// Admins preload the full user list; everyone else fetches a scoped list async.
$allUsers = $isAdmin ? $db->query('SELECT username, email, phone, preferred_contact AS pref FROM users ORDER BY username')->fetchAll() : [];
// Where a tournament can be played online: every enabled connected app that
// holds a game key. None means the choice is not offered at all.
$onlineApps = [];
try { $onlineApps = $db->query("SELECT id, name FROM sso_apps WHERE enabled = 1 AND api_key IS NOT NULL AND api_key <> '' ORDER BY name")->fetchAll(); } catch (Throwable $e) {}

$token     = csrf_token();
$site_name = get_setting('site_name', 'Game Night');

// Cancel / return link mirrors the post-save destination (without the auto-open).
$cancelUrl = '/calendar.php' . ($backWk ? '?wk=' . urlencode($backWk) : ($backM ? '?m=' . urlencode($backM) : ''));
if ($event && !$isCopy) {
    $cancelOpen = ($occDate ?: ($event['start_date'] ?? ''));
    if ($cancelOpen !== '') {
        $cancelUrl .= (strpos($cancelUrl, '?') === false ? '?' : '&') . 'open=' . (int)$eid . '&date=' . urlencode($cancelOpen);
    }
}
$pageHeading = $isCopy ? 'Duplicate Event' : ($event ? 'Edit Event' : 'Add Event');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageHeading) ?> &mdash; <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        /* Page frame: the editor fills the viewport below the nav, with the invite
           panes scrolling internally — same layout the 95vh modal provided. */
        .evedit-wrap { max-width: 1280px; margin: 1rem auto; padding: 0 1rem; }
        .evedit-card { background:var(--bg-ffffff, #ffffff); border:1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius:12px; box-shadow:0 4px 18px rgba(15,23,42,.06); display:flex; flex-direction:column; min-height:0; height:calc(100vh - 170px);height:calc(100dvh - 170px); min-height:540px; overflow:hidden; }
        .evedit-head { display:flex; align-items:center; gap:.75rem; padding:.9rem 1.25rem; border-bottom:1px solid var(--bd-e2e8f0, #e2e8f0); flex-shrink:0; }
        .evedit-head h1 { font-size:1.15rem; font-weight:700; margin:0; flex:1; }
        .evedit-card form { display:flex; flex-direction:column; flex:1; min-height:0; overflow-y:auto; }

        /* ── Editor styles (copied from calendar.php's editor modal so the page
              renders identically; Phase 2 retires the modal copy) ── */
        .edit-top-bar { display:flex;align-items:center;gap:.75rem;padding:.6rem 1.25rem;flex-wrap:wrap;flex-shrink:0;border-bottom:1px solid var(--bd-e2e8f0, #e2e8f0);background:var(--bg-f8fafc, #f8fafc); }
        .edit-top-bar select, .edit-top-bar input[type="text"], .edit-top-bar input[type="date"], .edit-top-bar input[type="time"] {
            padding:.32rem .45rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:6px;font-size:.82rem;background:var(--bg-ffffff, #ffffff);color:var(--fg-1e293b, #1e293b);
        }
        .edit-top-bar select:focus, .edit-top-bar input:focus { border-color:#2563eb; }
        .edit-top-bar .edit-title-label { flex:1;min-width:140px; }
        .edit-top-bar .edit-title-input { width:100%;box-sizing:border-box; }
        .edit-top-bar .edit-title-input.is-invalid { border-color:#dc2626;box-shadow:0 0 0 3px rgba(220,38,38,.12); }
        .req { color:var(--fg-dc2626, #dc2626);font-weight:700; }
        .req-note { font-size:.72rem;color:var(--fg-64748b, #64748b);align-self:flex-end;padding-bottom:.4rem;white-space:nowrap; }
        .sr-only { position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0; }
        .edit-top-bar label { font-size:.72rem;font-weight:600;color:var(--fg-64748b, #64748b);display:flex;flex-direction:column;gap:.1rem; }
        #eColorDot { width:38px;height:38px;border-radius:50%;cursor:pointer;border:3px solid transparent;padding:0;flex-shrink:0;transition:border-color .15s,box-shadow .15s;position:relative; }
        #eColorDot:hover { border-color:#1e293b; }
        #eColorDot.open { box-shadow:0 0 0 3px rgba(37,99,235,.3);border-color:#2563eb; }
        #eColorPicker { position:absolute;top:calc(100% + 6px);left:0;background:var(--bg-ffffff, #ffffff);border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:10px;padding:.6rem .75rem;display:none;gap:.5rem;z-index:9999;box-shadow:0 8px 24px rgba(0,0,0,.15); }
        #eColorPicker.open { display:flex; }
        #eColorPicker .color-swatch { width:26px;height:26px; }
        #eColorDotWrap { position:relative;flex-shrink:0; }
        .color-swatch { width:28px;height:28px;border-radius:50%;cursor:pointer;border:3px solid transparent;padding:0; }
        #eColorDot:focus-visible, .color-swatch:focus-visible { outline:2px solid #2563eb;outline-offset:2px; }
        .color-swatch.selected { border-color:#1e293b; }
        .edit-title-input { flex:1;min-width:140px;padding:.45rem .7rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;font-size:.95rem;font-weight:500; }
        .edit-title-input:focus {border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.08); }
        .inv-name-text { flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis; }
        .mgr-toggle { display:inline-flex;align-items:center;gap:.25rem;margin-left:auto;cursor:pointer;flex-shrink:0;user-select:none;min-height:24px;position:relative; }
        .mgr-toggle .mgr-label { font-size:.62rem;font-weight:700;text-transform:uppercase;color:var(--fg-7c3aed, #7c3aed); }
        /* The real checkbox stays focusable and announced; only its pixels go.
           display:none took every toggle out of the tab order. */
        .pk-toggle-input { position:absolute;opacity:0;width:1px;height:1px;margin:-1px;overflow:hidden;pointer-events:none; }
        .pk-toggle-input:focus-visible + .pk-toggle-slider, .pk-toggle-input:focus-visible + .pk-toggle-sm { outline:2px solid #2563eb;outline-offset:2px; }
        .pk-toggle-slider { position:relative;width:36px;height:20px;background:#94a3b8;box-shadow:inset 0 0 0 1px #64748b;border-radius:99px;transition:background .2s;flex-shrink:0; }
        .pk-toggle-slider::after { content:'';position:absolute;top:2px;left:2px;width:16px;height:16px;background:var(--bg-ffffff, #ffffff);border-radius:50%;transition:transform .2s;box-shadow:0 1px 3px rgba(0,0,0,.2); }
        .pk-toggle-input:checked + .pk-toggle-slider { background:#22c55e;box-shadow:none; }
        .pk-toggle-input:checked + .pk-toggle-slider::after { transform:translateX(16px); }
        .pk-toggle-sm { position:relative;width:28px;height:16px;background:#94a3b8;box-shadow:inset 0 0 0 1px #64748b;border-radius:99px;transition:background .2s;flex-shrink:0; }
        .pk-toggle-sm::after { content:'';position:absolute;top:2px;left:2px;width:12px;height:12px;background:var(--bg-ffffff, #ffffff);border-radius:50%;transition:transform .2s;box-shadow:0 1px 2px rgba(0,0,0,.2); }
        .pk-toggle-input:checked + .pk-toggle-sm { background:#7c3aed;box-shadow:none; }
        .pk-toggle-input:checked + .pk-toggle-sm::after { transform:translateX(12px); }
        #eInvitedList li[data-iname].inv-dragging { opacity:.4;background:var(--bg-dbeafe, #dbeafe); }
        #eInvitedList { counter-reset: inv; }
        /* Hand-typed rows count too. They hold a real place in the list — the
           number IS the priority order that decides who makes capacity — so
           leaving them out made the numbering describe a different list than
           the one being saved. */
        #eInvitedList li[data-iname],
        #eInvitedList li.custom-row { counter-increment: inv; }
        #eInvitedList li[data-iname] { display:flex;align-items:center;gap:.4rem; }
        #eInvitedList li[data-iname] .inv-name-text::before { content: counter(inv) ". "; color:var(--fg-64748b, #64748b);font-weight:600; }
        #eInvitedList li.custom-row .custom-row-inner::before { content: counter(inv) ". "; color:var(--fg-64748b, #64748b);font-weight:600;font-size:.8rem;flex:0 0 auto; }
        .inv-rsvp-badge { font-size:.6rem;font-weight:700;padding:.1rem .35rem;border-radius:3px;text-transform:uppercase;letter-spacing:.03em;flex-shrink:0; }
        .inv-rsvp-yes { background:var(--bg-dcfce7, #dcfce7);color:var(--fg-166534, #166534); }
        .inv-rsvp-no { background:var(--bg-fee2e2, #fee2e2);color:var(--fg-991b1b, #991b1b); }
        .inv-rsvp-maybe { background:var(--bg-fef9c3, #fef9c3);color:var(--fg-854d0e, #854d0e); }
        .inv-rsvp-waitlist { background:var(--bg-eff6ff, #eff6ff);color:var(--fg-1e40af, #1e40af);border:1px solid var(--bd-93c5fd, #93c5fd); }
        .inv-contact-ctl { flex-shrink:0;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:.15rem;padding:.05rem .3rem;border-radius:4px;line-height:1;background:none;border:0;font:inherit;color:inherit;min-width:24px;min-height:24px; }
        .inv-contact-ctl:focus-visible { outline:2px solid #2563eb;outline-offset:1px; }
        .inv-contact-ctl:hover { background:var(--bg-e2e8f0, #e2e8f0); }
        /* The glyph for the address a guest is notified at sits white on a filled
           green chip; one on file but not used is a bare grey glyph, a step
           smaller, so the pair differs in shape and not only in hue. */
        .inv-contact-ctl .inv-ci { color:#fff;background:#16a34a;font-size:.88rem;line-height:1;border-radius:4px;padding:.14rem .22rem; }
        .inv-contact-ctl .inv-ci-off { color:var(--fg-64748b, #64748b);background:none;font-size:.8rem;padding:.14rem .12rem; }
        .inv-contact-ctl .inv-ci-stop { color:var(--fg-92400e, #92400e);background:var(--bg-fef3c7, #fef3c7); }
        .inv-contact-ctl .inv-off { font-size:.6rem;font-weight:700;text-transform:uppercase;letter-spacing:.03em;color:var(--fg-92400e, #92400e);background:var(--bg-fef3c7, #fef3c7);border-radius:3px;padding:.05rem .3rem; }
        .inv-contact-ctl .inv-na { font-size:.6rem;font-weight:700;text-transform:uppercase;letter-spacing:.03em;color:var(--fg-991b1b, #991b1b);background:var(--bg-fee2e2, #fee2e2);border-radius:3px;padding:.05rem .3rem; }
        .inv-capacity-divider { padding:.2rem .6rem;font-size:.68rem;font-weight:700;color:var(--fg-b45309, #b45309);background:var(--bg-fef3c7, #fef3c7);border-radius:4px;text-align:center;cursor:default;margin:.15rem 0; }
        .inv-declined-divider { padding:.2rem .6rem;font-size:.68rem;font-weight:700;color:var(--fg-475569, #475569);background:var(--bg-f1f5f9, #f1f5f9);border-radius:4px;text-align:center;cursor:pointer;margin:.15rem 0; }
        .inv-declined-divider:hover { background:var(--bg-e2e8f0, #e2e8f0); }
        .inv-declined-item { opacity:.5;cursor:default !important; }
        .inv-declined-item .inv-rsvp-badge { display:inline-block !important; }
        .edit-invite-panel { display:grid;grid-template-columns:1fr auto 1fr;gap:.5rem;padding:0 1.25rem;flex:1;min-height:0; }
        .invite-arrows { display:flex;flex-direction:column;justify-content:center;gap:.4rem;padding:.25rem 0; }
        .inv-arrow-btn { width:32px;height:32px;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:6px;background:var(--bg-ffffff, #ffffff);color:var(--fg-475569, #475569);font-size:1.1rem;font-weight:700;cursor:pointer;display:flex;align-items:center;justify-content:center;line-height:1; }
        .inv-arrow-btn:hover { background:var(--bg-eff6ff, #eff6ff);border-color:#2563eb;color:var(--fg-2563eb, #2563eb); }
        .arrow-mobile { display:none; }
        .invite-pane { display:flex;flex-direction:column;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:8px;overflow:hidden;min-height:200px; }
        .invite-pane-header { background:var(--bg-f8fafc, #f8fafc);padding:.35rem .65rem;font-size:.7rem;font-weight:700;color:var(--fg-64748b, #64748b);text-transform:uppercase;letter-spacing:.05em;flex-shrink:0;border-bottom:1px solid var(--bd-e2e8f0, #e2e8f0); }
        .inv-col-head { display:flex;align-items:center;gap:.4rem;padding:.25rem .6rem;font-size:.6rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--fg-64748b, #64748b);border-bottom:1px solid var(--bd-eef2f7, #eef2f7);flex-shrink:0; }
        .inv-col-head span:not(:first-child) { text-align:center; }
        .inv-col-contact { width:3.5rem;flex-shrink:0; }
        .inv-col-rsvp    { width:3.4rem;flex-shrink:0; }
        .inv-col-mgr     { width:3.4rem;flex-shrink:0; }
        #eInvitedList li[data-iname] .inv-col-rsvp,
        #eInvitedList li[data-iname] .inv-col-mgr { display:inline-flex;align-items:center;justify-content:center; }
        #eInvitedList li[data-iname] .inv-col-mgr .mgr-toggle { margin-left:0; }
        .invite-pane-search { width:100%;padding:.38rem .65rem;border:none;border-bottom:1.5px solid var(--bd-e2e8f0, #e2e8f0);font-size:.85rem;box-sizing:border-box;flex-shrink:0; }
        .invite-pane-search:focus {border-color:#2563eb; }
        .invite-pane-list { flex:1;overflow-y:auto;list-style:none;margin:0;padding:.2rem; }
        .invite-pane-list li { padding:.35rem .6rem;border-radius:5px;font-size:.875rem;cursor:pointer;user-select:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis; }
        .invite-pane-list li:hover { background:var(--bg-f1f5f9, #f1f5f9); }
        .invite-pane-list li.inv-selected { background:var(--bg-dbeafe, #dbeafe) !important;color:var(--fg-1e40af, #1e40af); }
        .invite-pane-list li[role="option"]:focus-visible { outline:2px solid #2563eb;outline-offset:-2px; }
        .invite-pane-list li.dimmed { color:var(--fg-64748b, #64748b);cursor:default; }
        .invite-pane-list li.dimmed::before { content:'\2713\00a0';color:var(--fg-16a34a, #16a34a);font-weight:700; }
        .invite-pane-list li.dimmed:hover { background:transparent; }
        .invite-pane-list li.custom-row { padding:.2rem .4rem;cursor:default; }
        .invite-pane-list li.custom-row:hover { background:transparent; }
        .inv-mem-tag { display:inline-block;font-size:.7rem;font-weight:700;text-transform:uppercase;padding:.05rem .4rem;border-radius:999px;margin-left:.4rem;vertical-align:middle; }
        .inv-mem-yes { background:var(--bg-dcfce7, #dcfce7);color:var(--fg-166534, #166534); }
        .inv-mem-no  { background:var(--bg-e2e8f0, #e2e8f0);color:var(--fg-475569, #475569); }
        .custom-row-inner { display:flex;gap:.3rem;align-items:center;flex-wrap:wrap; }
        .custom-row-inner input { padding:.28rem .45rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:5px;font-size:.8rem;min-width:0; }
        .custom-row-inner .cr-name    { flex:1.5;min-width:110px; }
        .custom-row-inner .cr-contact { flex:2.5;min-width:160px; }
        .custom-row-inner .cr-remove  { flex-shrink:0;padding:.2rem .4rem;border:1px solid var(--bd-cbd5e1, #cbd5e1);border-radius:5px;background:var(--bg-ffffff, #ffffff);cursor:pointer;color:var(--fg-64748b, #64748b);font-size:.85rem;line-height:1;min-width:24px;min-height:24px; }
        .custom-row-inner .cr-remove:hover { background:var(--bg-fee2e2, #fee2e2);color:var(--fg-dc2626, #dc2626);border-color:var(--bd-fca5a5, #fca5a5); }
        #eInviteData { display:none; }
        .edit-toolbar { display:flex;align-items:center;gap:.6rem;padding:.4rem 1rem;flex-wrap:wrap;flex-shrink:0;border-top:1px solid var(--bd-e2e8f0, #e2e8f0);background:var(--bg-f8fafc, #f8fafc); }
        .edit-toolbar .btn { font-size:.78rem;padding:.42rem .75rem;min-height:30px; }
        .btn-send { background:#15803d;border-color:#15803d;color:#fff; }
        .btn-send:hover { background:#166534;border-color:#166534; }
        #eAddNameBtn { min-height:24px; }
        .edit-desc-wrap { padding:0 1rem .5rem;flex-shrink:0; }
        .edit-desc-wrap textarea { width:100%;resize:vertical;min-height:80px;max-height:150px;padding:.5rem .7rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;font-size:.85rem;box-sizing:border-box;font-family:inherit; }
        .edit-desc-wrap textarea:focus {border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.08); }
        .edit-desc-toggle { font-size:.82rem;color:var(--fg-2563eb, #2563eb);cursor:pointer;padding:.3rem 1rem;flex-shrink:0;background:none;border:0;font-family:inherit; }
        .edit-desc-toggle:hover { text-decoration:underline; }
        .edit-poker-bar { display:flex;align-items:center;gap:.5rem;padding:.3rem 1rem;flex-wrap:wrap;flex-shrink:0;background:var(--bg-f0f9ff, #f0f9ff);border-top:1px solid var(--bd-bfdbfe, #bfdbfe);font-size:.78rem;color:var(--fg-475569, #475569); }
        .edit-poker-bar label { display:flex;align-items:center;gap:.25rem; }
        .edit-poker-bar select, .edit-poker-bar input { padding:.25rem .35rem;border:1px solid var(--bd-cbd5e1, #cbd5e1);border-radius:4px;font-size:.78rem;background:var(--bg-ffffff, #ffffff);width:auto; }
        .edit-poker-bar input[type="number"] { width:60px; }
        .edit-notify-row { display:flex;align-items:center;gap:.4rem;font-size:.8rem;cursor:pointer;user-select:none;white-space:nowrap;color:var(--fg-64748b, #64748b); }
        /* Phone-only pieces, inert above 640px: the Guests band wrapper is see-through
           so the toolbar reads as before, and the sheet's title, count, Done and the
           + Add from users button stay hidden. */
        .edit-guests-head { display:contents; }
        .edit-guests-title, .ee-sheet-title, .ee-sheet-count, .ee-sheet-done, .ee-pick-btn { display:none; }

        /* Contact-edit popup (small modal retained on the page) */
        .modal-overlay { display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:200;align-items:center;justify-content:center;padding:1rem; }
        .modal-overlay.open { display:flex; }
        .modal { background:var(--bg-ffffff, #ffffff);border-radius:12px;box-shadow:0 20px 60px rgba(0,0,0,.25);width:100%;max-width:480px;padding:1.75rem; }
        .modal-header { display:flex;align-items:center;margin-bottom:.5rem; }
        .modal-close { background:none;border:none;font-size:1rem;cursor:pointer;color:var(--fg-64748b, #64748b);padding:.25rem .45rem;border-radius:6px;margin-left:auto;min-width:24px;min-height:24px; }
        .modal-close:hover { background:var(--bg-e2e8f0, #e2e8f0); }

        /* Guest-options dropdown rows: checkbox + bold title + muted explainer */
        /* Two classes on purpose: .rem-dd-panel (min-width 150px) is declared later in
           this page and used to win, which left this menu as narrow as its button. */
        .rem-dd-panel.go-panel { min-width: 250px; max-width: 300px; }
        .go-row { display: flex; align-items: flex-start; gap: .5rem; padding: .32rem 0; cursor: pointer;
            font-size: .85rem; color: var(--fg-334155, #334155); white-space: normal !important; }
        .go-row input[type=checkbox] { margin-top: .2rem; flex-shrink: 0; }
        .go-row span strong { display: block; font-size: .85rem; }
        .go-row span small { display: block; color: var(--fg-64748b, #64748b); font-size: .72rem; line-height: 1.3; }
        /* A row whose control is a picker: title and hint above, the picker full width under them. */
        .go-row-pick { flex-direction: column; gap: .3rem; }
        .go-row-pick select { width: 100%; padding: .28rem .4rem; border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 6px;
            font-size: .82rem; background: var(--bg-ffffff, #ffffff); color: var(--fg-334155, #334155); }
        /* Explicit per-row remove — visible everywhere (double-click was invisible UX) */
        .inv-remove-x { flex-shrink:0;color:var(--fg-64748b, #64748b);font-weight:700;cursor:pointer;padding:0 .3rem;font-size:1.05rem;line-height:1;background:none;border:0;border-radius:4px;min-width:24px;min-height:24px;display:inline-flex;align-items:center;justify-content:center; }
        .inv-remove-x:hover { color:var(--fg-dc2626, #dc2626);background:var(--bg-fee2e2, #fee2e2); }
        .inv-remove-x:focus-visible { outline:2px solid #2563eb;outline-offset:1px; }
        /* Fingers: the row and its two controls at tap size, the switches too. */
        @media (pointer: coarse) {
            .invite-pane-list li { min-height:44px; }
            .inv-remove-x, .inv-contact-ctl, .cr-remove, .modal-close { min-width:36px;min-height:36px; }
            .pk-toggle-slider { width:44px;height:24px; }
            .pk-toggle-slider::after { width:20px;height:20px; }
            .pk-toggle-input:checked + .pk-toggle-slider::after { transform:translateX(20px); }
            .color-swatch, #eColorPicker .color-swatch { width:36px;height:36px; }
            #eAddNameBtn { min-height:36px; }
        }
        .edit-actions-mobile { display:none; }
        @media (max-width: 1024px) {
            /* Phone flow: no arrow strip — tap a name to invite, tap again to remove.
               Action buttons leave the mid-page toolbar for a sticky bottom bar that
               sits AFTER the invite picker, so guests get picked before saving. */
            .invite-arrows { display:none !important; }
            .edit-toolbar .btn { display:none; }
            .invite-pane-list li.dimmed { cursor:pointer; }
            .invite-pane-list li.dimmed:hover { background:var(--bg-f8fafc, #f8fafc); }
            .edit-actions-mobile { display:flex;gap:.5rem;position:sticky;bottom:0;background:var(--bg-ffffff, #ffffff);
                padding:.65rem .25rem calc(.65rem + env(safe-area-inset-bottom));border-top:1.5px solid var(--bd-e2e8f0, #e2e8f0);z-index:40; }
            .edit-actions-mobile .btn { flex:1;text-align:center; }
            .evedit-wrap { margin:.5rem auto;padding:0 .5rem; }
            /* overflow:hidden would make the card the sticky bar's scroll box, so
               the bar scrolled away with the form instead of staying at the
               bottom of the screen. */
            .evedit-card { height:auto;min-height:0;overflow:visible; }
            .evedit-card form { overflow-y:visible; }
            .edit-top-bar { gap:.5rem;padding:.5rem .75rem; }
            .edit-top-bar .edit-title-label { flex:1 1 100%;min-width:0; }
            /* Stack the two panes only on small screens; side-by-side above. */
            .edit-invite-panel { grid-template-columns:1fr;height:auto;padding:0 .75rem; }
            .invite-arrows { flex-direction:row;justify-content:center;padding:.25rem 0; }
            .arrow-desktop { display:none; }
            .arrow-mobile { display:inline; }
            .invite-pane { min-height:180px; }
            .invite-pane-list { max-height:260px; }
            .invite-pane-list li { padding:.5rem .75rem;font-size:.95rem; }
            .invite-pane input[type="text"] { min-height:44px;font-size:1rem; }
            #eAllUsersList li:not(.dimmed):not(.custom-row)::after { content:'+';float:right;color:var(--fg-22c55e, #22c55e);font-weight:700;font-size:1.1rem; }
            /* No decorative × on an Invited row: the real one is the .inv-remove-x
               button, and a second mark that a tap does nothing with only confused. */
            /* The help pill and corner bubbles sit above the sticky save bar, not on
               top of its Cancel button. */
            .help-pill, .help-stack, .help-bubble { bottom:calc(84px + env(safe-area-inset-bottom)); }
            /* Quick taps on a name, a remove button or the bar are taps, never a double-tap zoom. */
            .invite-pane-list li, .inv-remove-x, .inv-contact-ctl, .cr-remove, .ee-pick-btn, .ee-sheet-done, #eAddNameBtn, .edit-actions-mobile .btn, .edit-notify-row { touch-action:manipulation; }
            .edit-toolbar { gap:.4rem;padding:.4rem .75rem; }
            .edit-poker-bar { padding:.3rem .75rem; }
        }

        @media (max-width: 640px) {
            /* Phone: one column that reads top to bottom, built from the same
               markup. The toolbar is display:contents so its children join the
               form's column; the order numbers are the page order. The All Users
               pane becomes a full-screen sheet (body.ee-picker-open), and the
               Invited list is the only list on the page, scrolling with it. */
            .evedit-wrap { padding:0;margin:.35rem 0; }
            .evedit-card { border-left:0;border-right:0;border-radius:0; }
            .evedit-head { padding:.6rem .85rem;gap:.6rem; }
            .evedit-head h1 { font-size:1.05rem; }
            #eColorDot { width:30px;height:30px; }
            .evedit-head .btn { font-size:.74rem !important;padding:.32rem .6rem; }

            /* Event fields: title first, date beside time, league and visibility last. */
            .edit-top-bar { order:1;display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:.55rem .6rem;padding:.7rem .85rem .8rem;border-bottom:0; }
            .edit-top-bar label { min-width:0 !important;flex:none !important; }
            .edit-top-bar select, .edit-top-bar input[type="text"], .edit-top-bar input[type="date"], .edit-top-bar input[type="time"] { width:100%;box-sizing:border-box;min-height:42px;font-size:.98rem;padding:.4rem .6rem; }
            .edit-top-bar .edit-title-label { grid-column:span 6;order:1; }
            .edit-top-bar .edit-title-input { min-height:42px;font-size:1rem; }
            .edit-top-bar .ef-date   { grid-column:span 3;order:2; }
            .edit-top-bar .ef-time   { grid-column:span 3;order:3; }
            .edit-top-bar .ef-dur    { grid-column:span 2;order:4; }
            .edit-top-bar .ef-venue  { grid-column:span 4;order:5; }
            .edit-top-bar .ef-addr   { grid-column:span 6;order:6; }
            .edit-top-bar .ef-league { grid-column:span 3;order:7; }
            .edit-top-bar .ef-vis    { grid-column:span 3;order:8; }
            .edit-top-bar .req-note  { grid-column:span 6;order:9;padding:0;align-self:auto;white-space:normal; }

            .edit-toolbar { display:contents; }
            .edit-toolbar-spacer { display:none; }
            #eDescToggle { order:2;align-self:flex-start;padding:.55rem .85rem;font-size:.9rem; }
            #eDescWrap { order:3;padding:0 .85rem .6rem; }
            .edit-desc-wrap textarea { font-size:.95rem;min-height:96px; }

            /* Poker and Reminders: the switch label is the card's header band, the
               existing bar below it is the body in two columns. */
            .edit-notify-row { margin:.6rem .85rem 0;padding:.6rem .8rem;background:var(--bg-f1f5f9, #f1f5f9);border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:10px 10px 0 0;font-size:.95rem;font-weight:700;color:var(--fg-1e293b, #1e293b); }
            .edit-notify-row.is-off { border-radius:10px; }
            .edit-notify-row .pk-toggle-slider { margin-left:auto; }
            #ePokerRow { order:4; }
            #ePokerFields { order:5; }
            #eRemRow { order:6; }
            #eReminderFields { order:7; }
            .edit-poker-bar { margin:0 .85rem;padding:.6rem .8rem .75rem;background:var(--bg-ffffff, #ffffff);border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-top:0;border-radius:0 0 10px 10px;display:grid;grid-template-columns:1fr 1fr;gap:.55rem .6rem;font-size:.78rem;color:var(--fg-475569, #475569); }
            .edit-poker-bar label { flex-direction:column;align-items:stretch;gap:.15rem;font-weight:600;min-width:0; }
            .edit-poker-bar select, .edit-poker-bar input { width:100%;box-sizing:border-box;min-height:42px;font-size:.98rem;padding:.35rem .55rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:7px;color:var(--fg-1e293b, #1e293b); }
            .edit-poker-bar input[type="number"] { width:100%; }
            /* The online game pair opens as inline-flex from script; on the phone it
               takes the card's full width as its own two columns. */
            #eOnlineGameWrap[style*="inline-flex"] { display:grid !important;grid-column:span 2;grid-template-columns:1fr 1fr;gap:.55rem .6rem; }
            #eCapacityHint { grid-column:span 2;font-size:.92rem; }
            #eReminderFields { grid-template-columns:auto 1fr;align-items:center; }
            #eReminderFields .rem-dd-btn { width:100%;min-height:42px;font-size:.95rem;justify-content:space-between; }
            /* The reminder rows unfold inside the card instead of floating: a
               300px panel would run past a 390px screen. The two ids outrank
               the desktop #eRemPanel rule in the style block further down. */
            #eRemDD { display:contents; }
            #eReminderFields #eRemPanel { position:static;grid-column:1 / -1;width:100%;min-width:0;box-shadow:none;padding:.5rem .6rem .6rem; }

            /* Guests: a header band with the Guest options dropdown, then the
               Invited pane as the only list on the page. */
            .edit-guests-head { order:8;display:flex;align-items:center;gap:.6rem;margin:.6rem .85rem 0;padding:.6rem .8rem;background:var(--bg-f1f5f9, #f1f5f9);border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:10px 10px 0 0;font-size:.95rem;font-weight:700;color:var(--fg-1e293b, #1e293b); }
            .edit-guests-title { display:inline;flex:1; }
            #eGuestOptsDD .rem-dd-panel { left:auto;right:0; }
            .edit-invite-panel { order:9;display:block;padding:0 .85rem;margin-bottom:.75rem; }
            #eInviteData { order:10; }
            .edit-invite-panel .invite-pane:last-child { border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-top:0;border-radius:0 0 10px 10px;min-height:0;overflow:visible; }
            .edit-invite-panel .invite-pane:last-child .invite-pane-header { display:flex;gap:.5rem;padding:.6rem .8rem;background:var(--bg-ffffff, #ffffff);border-bottom:0; }
            .ee-invited-title { display:none; }
            .ee-pick-btn { display:inline-flex;flex:1;justify-content:center;align-items:center;min-height:42px;font-size:.88rem !important;padding:.4rem .5rem !important;text-transform:none;letter-spacing:0; }
            #eAddNameBtn { flex:1;justify-content:center;min-height:42px;font-size:.88rem !important;padding:.4rem .5rem !important;text-transform:none;letter-spacing:0; }
            .inv-col-head { display:none; }
            #eInvitedList { max-height:none;overflow:visible;padding:.1rem .4rem .4rem; }
            #eInvitedList li[data-iname] { display:grid;grid-template-columns:auto auto 1fr auto;grid-template-areas:"name name name x" "contact rsvp mgr x";align-items:center;gap:.1rem .6rem;padding:.55rem .4rem;white-space:normal;border-top:1px solid var(--bd-f1f5f9, #f1f5f9);border-radius:0; }
            #eInvitedList li[data-iname]:first-child { border-top:0; }
            #eInvitedList li[data-iname] .inv-name-text { grid-area:name;font-weight:600;font-size:1rem; }
            #eInvitedList li[data-iname] .inv-contact-ctl { grid-area:contact;justify-self:start;min-width:0;width:auto;justify-content:flex-start;padding:0 .2rem; }
            #eInvitedList li[data-iname] .inv-col-rsvp { grid-area:rsvp;width:auto;justify-content:flex-start; }
            #eInvitedList li[data-iname] .inv-col-mgr { grid-area:mgr;width:auto;justify-content:flex-start; }
            #eInvitedList li[data-iname] .inv-remove-x { grid-area:x;align-self:center;color:var(--fg-dc2626, #dc2626);font-size:1.3rem; }
            #eInvitedList li.custom-row { padding:.55rem .4rem;border-top:1px solid var(--bd-f1f5f9, #f1f5f9); }
            .custom-row-inner { display:grid;grid-template-columns:1fr auto;gap:.35rem .5rem;align-items:center; }
            #eInvitedList li.custom-row .custom-row-inner::before { grid-column:1 / -1; }
            .custom-row-inner .cr-name { grid-column:1;min-width:0;min-height:42px;font-size:.98rem; }
            .custom-row-inner .cr-contact { grid-column:1;min-width:0;min-height:42px;font-size:.98rem; }
            .custom-row-inner .cr-remove { grid-column:2;grid-row:2 / span 2;align-self:center; }

            /* The All Users pane as a sheet. */
            #eAllUsersPane { display:none; }
            body.ee-picker-open { overflow:hidden; }
            body.ee-picker-open #eAllUsersPane { display:flex;position:fixed;inset:0;z-index:150;border:0;border-radius:0;background:var(--bg-ffffff, #ffffff);min-height:0; }
            #eAllUsersPane .invite-pane-header { display:flex;align-items:center;gap:.6rem;padding:.65rem .85rem;font-size:1.05rem;text-transform:none;letter-spacing:0;color:var(--fg-1e293b, #1e293b);background:var(--bg-ffffff, #ffffff); }
            .ee-pane-title { display:none; }
            .ee-sheet-title { display:inline; }
            .ee-sheet-count { display:inline;flex:1;font-weight:500;font-size:.85rem;color:var(--fg-64748b, #64748b); }
            .ee-sheet-done { display:inline-flex;font-size:.9rem;padding:.45rem .9rem;min-height:40px; }
            body.ee-picker-open #eAllUsersPane .invite-pane-list { flex:1;max-height:none;overflow-y:auto;padding-bottom:calc(.5rem + env(safe-area-inset-bottom)); }
            #eAllUsersList li { min-height:48px;display:flex;align-items:center;flex-wrap:wrap;white-space:normal; }
            #eAllUsersList li:not(.dimmed):not(.custom-row)::after { float:none;margin-left:auto;padding-left:.5rem; }
            #eAllUsersList li.dimmed { color:var(--fg-15803d, #15803d);font-weight:600;background:var(--bg-f0fdf4, #f0fdf4); }
            #eAllUsersList li.dimmed:hover { background:var(--bg-f0fdf4, #f0fdf4); }
            /* The help pill and its bubbles stay out of the sheet. */
            body.ee-picker-open .help-pill, body.ee-picker-open .help-stack, body.ee-picker-open .help-bubble { display:none; }

            /* The sticky bar: Cancel narrow and first, the two saves share the rest. */
            .edit-actions-mobile { order:11;padding:.6rem .85rem calc(.6rem + env(safe-area-inset-bottom)); }
            .edit-actions-mobile .btn { min-height:44px;font-size:.92rem;padding:.5rem .6rem; }
            .edit-actions-mobile .btn-outline { flex:0 0 auto;order:-1; }
        }
    </style>
</head>
<body>

<?php $nav_active = 'calendar'; $nav_user = $current; require __DIR__ . '/_nav.php'; ?>

<div role="main" class="evedit-wrap">
    <?php if ($flash && !empty($flash['msg'])): ?>
        <div class="alert alert-<?= ($flash['type'] ?? '') === 'error' ? 'error' : 'success' ?>" style="margin-bottom:.75rem" role="alert">
            <?= htmlspecialchars($flash['msg']) ?>
        </div>
    <?php endif; ?>

    <div class="evedit-card">
        <div class="evedit-head">
            <div id="eColorDotWrap" style="align-self:center">
                <button type="button" id="eColorDot" style="background:#2563eb" data-act="toggleColorPicker" data-a1="@event" title="Pick the event's calendar colour" aria-label="Pick the event's calendar colour" aria-haspopup="true" aria-expanded="false"></button>
                <div id="eColorPicker" role="group" aria-label="Calendar colour">
                    <?php foreach (['#2563eb' => 'Blue', '#16a34a' => 'Green', '#dc2626' => 'Red', '#d97706' => 'Amber', '#7c3aed' => 'Purple', '#0891b2' => 'Teal', '#db2777' => 'Pink'] as $c => $cName): ?>
                        <button type="button" class="color-swatch" style="background:<?= $c ?>" data-color="<?= $c ?>" data-act="selectColor" data-a1="<?= $c ?>" title="<?= $cName ?>" aria-label="<?= $cName ?>" aria-pressed="false"></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <h1><?= htmlspecialchars($pageHeading) ?><?= $occDate ? ' — ' . htmlspecialchars($occDate) . ' only' : '' ?></h1>
            <a href="<?= htmlspecialchars($cancelUrl) ?>" class="btn btn-outline" style="font-size:.8rem;text-decoration:none" data-act="leaveEditor" data-a1="@event">Back to calendar</a>
        </div>
        <form method="post" action="/event_edit.php" id="editForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
            <input type="hidden" name="action" id="eAction" value="<?= ($event && !$isCopy) ? 'edit' : 'add' ?>">
            <input type="hidden" name="id" id="eId" value="<?= ($event && !$isCopy) ? (int)$event['id'] : '' ?>">
            <input type="hidden" name="month_param" value="<?= htmlspecialchars($backM) ?>">
            <input type="hidden" name="wk_param" value="<?= htmlspecialchars($backWk) ?>">
            <input type="hidden" name="occurrence_date" id="eOccDate" value="<?= htmlspecialchars($occDate) ?>">
            <input type="hidden" name="end_date" id="eEndDate" value="">
            <input type="hidden" name="end_time" id="eEndTime" value="">
            <input type="hidden" name="color" id="eColor" value="#2563eb">
            <input type="hidden" name="send_after_save" id="eSendAfterSave" value="">
            <input type="hidden" name="after_save" id="eAfterSave" value="">
            <input type="hidden" name="copy_design_from" value="<?= $isCopy ? (int)($_GET['copy'] ?? 0) : '' ?>">

            <!-- ── Unified top bar: league + vis + color + title + date + time + duration ── -->
            <div class="edit-top-bar">
                <label class="ef-league">League
                    <select name="league_id" id="eLeagueId" data-act-change="onLeagueChange">
                        <option value="0">None</option>
                        <?php foreach ($myLeaguesForForm as $_lg): ?>
                            <option value="<?= (int)$_lg['id'] ?>" data-default-visibility="<?= htmlspecialchars($_lg['default_visibility']) ?>"><?= htmlspecialchars($_lg['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="ef-vis">Visibility
                    <select name="visibility" id="eVisibility">
                        <option value="invitees_only">Invitees only</option>
                        <option value="league" id="eVisLeagueOpt" disabled>League members only</option>
                        <?php if ($isAdmin): ?><option value="public">Public</option><?php endif; ?>
                    </select>
                </label>
                <label class="edit-title-label"><span>Title <span class="req" aria-hidden="true">*</span></span>
                    <input type="text" name="title" id="eTitle" class="edit-title-input" placeholder="Event title" required aria-required="true" autocomplete="off">
                </label>
                <label class="ef-date"><span>Date <span class="req" aria-hidden="true">*</span></span><input type="date" name="start_date" id="eStartDate" required aria-required="true"></label>
                <label class="ef-time">Time <input type="time" id="eTimeNative"><input type="hidden" name="start_time" id="eStartTime"></label>
                <label class="ef-dur">Duration
                    <select id="eDuration">
                        <option value="">—</option>
                        <option value="0.5">30m</option><option value="1">1h</option><option value="1.5">1.5h</option>
                        <option value="2">2h</option><option value="3">3h</option><option value="4">4h</option>
                        <option value="5">5h</option><option value="6">6h</option><option value="8">8h</option>
                    </select>
                </label>
                <label class="ef-venue" style="flex:1;min-width:150px">Venue name
                    <input type="text" name="venue_name" id="eVenue" placeholder="e.g. Mike's Garage (optional)" maxlength="120" autocomplete="off">
                </label>
                <label class="ef-addr" style="flex:1;min-width:170px">Address
                    <input type="text" name="location" id="eLocation" placeholder="Street address (optional)" maxlength="200" autocomplete="off">
                </label>
                <span class="req-note"><span class="req" aria-hidden="true">*</span> required</span>
            </div>

            <!-- ── Toolbar: toggles + actions ── -->
            <!-- On a phone (≤640px) this toolbar is display:contents: its children
                 join the form's column, the two switches head their own cards and
                 the Guest options dropdown sits with the guests. -->
            <div class="edit-toolbar">
                <label class="edit-notify-row" id="ePokerRow"><span>Poker</span><input type="checkbox" name="is_poker" id="eIsPoker" value="1" class="pk-toggle-input" data-act-change="togglePokerFields"><span class="pk-toggle-slider"></span></label>
                <label class="edit-notify-row" id="eRemRow" title="Send reminders before the event"><span>Reminders</span><input type="checkbox" name="reminders_enabled" id="eRemindersEnabled" value="1" class="pk-toggle-input" data-act-change="toggleReminderFields" checked><span class="pk-toggle-slider"></span></label>
                <!-- Occasional settings live in one dropdown; same element IDs, so
                     the show/hide logic (waitlist needs a capacity, max-guests is
                     non-poker-only) keeps working inside the panel. -->
                <div class="edit-guests-head"><span class="edit-guests-title">Guests</span>
                <div class="rem-dd" id="eGuestOptsDD">
                    <button type="button" class="rem-dd-btn" data-act="toggleGuestOptsDD" data-a1="@event" aria-haspopup="true" aria-expanded="false" aria-controls="eGuestOptsPanel">
                        Guest options <span id="eGuestOptsBadge" style="display:none;background:#2563eb;color:#fff;border-radius:999px;font-size:.68rem;font-weight:700;padding:.05rem .38rem"></span> <span style="font-size:.7rem">&#9662;</span>
                    </button>
                    <div class="rem-dd-panel go-panel" id="eGuestOptsPanel">
                        <label class="go-row" id="eWaitlistLabel" style="display:none">
                            <input type="checkbox" name="waitlist_enabled" id="eWaitlistEnabled" value="1" data-act-change="capacityChanged">
                            <span><strong>Waitlist</strong><small>When the event is full, extra guests queue up and get promoted automatically</small></span>
                        </label>
                        <label class="go-row">
                            <input type="checkbox" name="requires_approval" id="eRequiresApproval" value="1" data-act-change="updateGuestOptsBadge">
                            <span><strong>Require approval</strong><small>Walk-in QR and self sign-ups wait for your OK</small></span>
                        </label>
                        <?php /* One three-way choice, saved as hide_guest_list / guest_list_public
                                 by event_save(). Hint texts live in GUEST_LIST_HINTS below. */ ?>
                        <label class="go-row go-row-pick" for="eGuestList">
                            <span><strong>Guest list</strong><small id="eGuestListHint">Guests see who else is coming once they sign in</small></span>
                            <select name="guest_list" id="eGuestList" data-act-change="guestListChanged">
                                <option value="guests">Guests see it</option>
                                <option value="hidden">Hidden</option>
                                <option value="public">Public on the invite link</option>
                            </select>
                        </label>
                        <label class="go-row" id="eMaxGuestsLabel" style="display:none">
                            <span><strong>Max guests</strong><small>Blank = unlimited; with Waitlist on, extras queue up</small></span>
                            <input type="number" name="max_guests" id="eMaxGuests" min="1" max="999" placeholder="&#8734;" style="width:58px;padding:.22rem .35rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:6px;font-size:.82rem" data-act-input="pokerFieldsChanged">
                        </label>
                    </div>
                </div>
                </div><!-- /.edit-guests-head -->
                <button type="button" class="edit-desc-toggle" id="eDescToggle" data-act="toggleDesc" aria-expanded="false" aria-controls="eDescWrap">+ Description</button>
                <button type="submit" class="edit-desc-toggle" id="eDesignBtn" data-save="design" data-act="saveThenDesign" title="Save the event, then choose how its invite looks: cover picture, background, colours and title font. No invitations are sent.">&#127912; Save &amp; design invite</button>
                <div class="edit-toolbar-spacer" style="flex:1"></div>
                <button type="submit" class="btn btn-primary" id="eSubmitBtn" data-save="quiet" data-set-value="eSendAfterSave:"><?= $event ? 'Save Changes' : 'Add Event' ?></button>
                <?php if (get_setting('notifications_enabled', '0') === '1'): ?>
                <button type="submit" class="btn btn-primary btn-send" id="eSubmitSendBtn" data-save="send" data-set-value="eSendAfterSave:1" title="Save the event and send invitations now">Save &amp; Send Invites</button>
                <?php endif; ?>
                <a href="<?= htmlspecialchars($cancelUrl) ?>" class="btn btn-outline" style="text-decoration:none" data-act="leaveEditor" data-a1="@event">Cancel</a>
            </div>

            <!-- ── Poker settings bar (inline, hidden by default) ── -->
            <div class="edit-poker-bar" id="ePokerFields" style="display:none">
                <label>Type <select name="poker_game_type" id="ePokerGameType" data-act-change="pokerFieldsChanged"><option value="tournament">Tournament</option><option value="cash">Cash</option></select></label>
                <label>Buy-in $ <input type="number" name="poker_buyin" id="ePokerBuyin" min="0" step="1" value="20"></label>
                <label>Tables <input type="number" name="poker_tables" id="ePokerTables" min="1" max="50" value="1" data-act-change="updateCapacityLine" data-act-input="updateCapacityLine"></label>
                <label>Seats <input type="number" name="poker_seats" id="ePokerSeats" min="2" max="12" value="8" data-act-change="updateCapacityLine" data-act-input="updateCapacityLine"></label>
                <label>Deadline <select name="rsvp_deadline_hours" id="eRsvpDeadline"><option value="">None</option><option value="24">24h</option><option value="48">48h</option><option value="72">72h</option></select></label>
                <?php if ($onlineApps): ?>
                <label title="A tournament played on a connected FinalTable server; the organiser sets the table up from the event page">Played <select name="online_app_id" id="eOnlineApp" data-act-change="onlineAppChanged">
                    <option value="0">In person</option>
                    <?php foreach ($onlineApps as $oa): ?>
                    <option value="<?= (int)$oa['id'] ?>">Online at <?= htmlspecialchars($oa['name'], ENT_QUOTES | ENT_SUBSTITUTE) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <!-- The game and the betting, with an online table only: shown
                     when Played is an app, hidden in person. Each game comes up
                     at the betting it is usually played at; the pick can change. -->
                <span id="eOnlineGameWrap" style="display:none;gap:.5rem;align-items:center">
                <label title="Which poker game the table plays; HORSE plays five of them in turn, one a level">Game <select name="online_game" id="eOnlineGame" data-act-change="onlineGameChanged">
                    <?php $ftGroup = null; foreach (finaltable_catalog() as $ftKey => $ftDef): ?>
                    <?php if ($ftDef['group'] !== $ftGroup): if ($ftGroup !== null) echo '</optgroup>'; $ftGroup = $ftDef['group']; ?><optgroup label="<?= htmlspecialchars($ftGroup, ENT_QUOTES | ENT_SUBSTITUTE) ?>"><?php endif; ?>
                    <option value="<?= htmlspecialchars($ftKey, ENT_QUOTES | ENT_SUBSTITUTE) ?>" data-limit="<?= htmlspecialchars($ftDef['limit'], ENT_QUOTES | ENT_SUBSTITUTE) ?>"><?= htmlspecialchars($ftDef['name'], ENT_QUOTES | ENT_SUBSTITUTE) ?></option>
                    <?php endforeach; if ($ftGroup !== null) echo '</optgroup>'; ?>
                </select></label>
                <label title="How the table is bet; it follows the game and can be changed">Betting <select name="online_limit" id="eOnlineLimit">
                    <?php foreach (finaltable_limit_names() as $ftKey => $ftName): ?>
                    <option value="<?= htmlspecialchars($ftKey, ENT_QUOTES | ENT_SUBSTITUTE) ?>"><?= htmlspecialchars($ftName, ENT_QUOTES | ENT_SUBSTITUTE) ?></option>
                    <?php endforeach; ?>
                </select></label>
                </span>
                <?php elseif ($isAdmin): ?>
                <span style="font-size:.8rem;color:var(--fg-64748b, #64748b)" title="Paste a FinalTable game key under Site Settings › Connected Apps to offer online play">In person only</span>
                <?php endif; ?>
                <span id="eCapacityHint" style="font-weight:700;color:var(--fg-2563eb, #2563eb)">8 seats</span>
            </div>

            <!-- ── Reminders bar: a dropdown holding one row per reminder (number + unit),
                    built by pk-reminders.js; hidden when reminders are off ── -->
            <div class="edit-poker-bar" id="eReminderFields">
                <span style="font-weight:600;color:var(--fg-475569, #475569)">Send reminders:</span>
                <div class="rem-dd" id="eRemDD">
                    <button type="button" class="rem-dd-btn" data-act="toggleRemDD" data-a1="@event" aria-haspopup="true" aria-expanded="false" aria-controls="eRemPanel">
                        <span class="sr-only">Reminders: </span><span id="eRemSummary">&mdash;</span> <span style="font-size:.7rem" aria-hidden="true">&#9662;</span>
                    </button>
                    <div class="rem-dd-panel" id="eRemPanel">
                        <div class="pk-rem-list" id="eRemList" role="group" aria-label="Reminders before the event"
                             data-name="reminder_offsets[]" data-max="<?= REMINDER_OFFSETS_MAX ?>"
                             data-offsets="<?= implode(',', array_map('intval', $reminder_default_offsets)) ?>"></div>
                    </div>
                </div>
            </div>
            <style>
            .rem-dd { position: relative; display: inline-block; }
            .rem-dd-btn { display: inline-flex; align-items: center; gap: .35rem; padding: .35rem .7rem;
                border: 1.5px solid var(--bd-cbd5e1, #cbd5e1); border-radius: 7px; background: var(--bg-ffffff, #ffffff); font: inherit;
                font-size: .85rem; color: var(--fg-334155, #334155); cursor: pointer; }
            .rem-dd-btn:hover { border-color: var(--bd-93c5fd, #93c5fd); }
            .rem-dd-panel { display: none; position: absolute; top: calc(100% + 4px); left: 0; z-index: 50;
                background: var(--bg-ffffff, #ffffff); border: 1.5px solid var(--bd-cbd5e1, #cbd5e1); border-radius: 9px; padding: .45rem .7rem;
                box-shadow: 0 8px 24px rgba(0,0,0,.12); min-width: 150px; }
            #eRemPanel { min-width: 300px; padding: .55rem .7rem .65rem; }
            .rem-dd.open .rem-dd-panel { display: block; }
            .rem-dd-panel label { display: flex; align-items: center; gap: .4rem; font-size: .85rem;
                font-weight: 500; color: var(--fg-334155, #334155); padding: .18rem 0; white-space: nowrap; cursor: pointer; }
            </style>

            <!-- ── Description (collapsed by default) ── -->
            <div class="edit-desc-wrap" id="eDescWrap" style="display:none">
                <textarea name="description" id="eDesc" rows="3" placeholder="Event description (optional)" aria-label="Description"></textarea>
            </div>

            <!-- ── Dual-pane invite panel with arrow buttons ── -->
            <div class="edit-invite-panel">
                <!-- Left: all users. On a phone this pane is a full-screen sheet
                     opened by + Add from users; the count and Done show only there. -->
                <div class="invite-pane" id="eAllUsersPane">
                    <div class="invite-pane-header"><span class="ee-pane-title">All Users</span><span class="ee-sheet-title">Add guests</span><span class="ee-sheet-count" aria-live="polite"></span><button type="button" class="btn btn-primary ee-sheet-done" data-act="closeGuestPicker">Done</button></div>
                    <input type="text" id="eUserSearch" class="invite-pane-search"
                           aria-label="<?= $isAdmin ? 'Search name, email, phone' : 'Search name' ?>"
                           placeholder="<?= $isAdmin ? 'Search name, email, phone&hellip;' : 'Search name&hellip;' ?>"
                           data-act-input="filterAllUsers" data-input-a1="@value" autocomplete="off">
                    <label id="eHideNonMembersWrap" style="display:none;align-items:center;gap:.4rem;padding:.25rem .65rem .35rem;font-size:.75rem;color:var(--fg-64748b, #64748b);cursor:pointer">
                        <input type="checkbox" id="eHideNonMembers" class="pk-toggle-input" data-act-change="onHideNonMembersChange">
                        <span class="pk-toggle-sm"></span>
                        <span>Hide non-members</span>
                    </label>
                    <ul class="invite-pane-list" id="eAllUsersList" role="listbox" aria-multiselectable="true" aria-label="All users"></ul>
                </div>
                <!-- Center: arrow buttons (desktop: left/right, mobile: up/down) -->
                <div class="invite-arrows">
                    <button type="button" class="inv-arrow-btn" data-act="moveRight" title="Add selected" aria-label="Add selected"><span class="arrow-desktop">&rsaquo;</span><span class="arrow-mobile">&darr;</span></button>
                    <button type="button" class="inv-arrow-btn" data-act="moveAllRight" title="Add all visible" aria-label="Add all visible"><span class="arrow-desktop">&raquo;</span><span class="arrow-mobile">&dArr;</span></button>
                    <button type="button" class="inv-arrow-btn" data-act="moveLeft" title="Remove selected" aria-label="Remove selected"><span class="arrow-desktop">&lsaquo;</span><span class="arrow-mobile">&uarr;</span></button>
                    <button type="button" class="inv-arrow-btn" data-act="moveAllLeft" title="Remove all" aria-label="Remove all"><span class="arrow-desktop">&laquo;</span><span class="arrow-mobile">&uArr;</span></button>
                </div>
                <!-- Right: invited users -->
                <div class="invite-pane">
                    <div class="invite-pane-header" style="display:flex;align-items:center;gap:.5rem">
                        <span class="ee-invited-title" style="flex:1">Invited</span>
                        <button type="button" class="btn btn-outline ee-pick-btn" title="Pick people from the site's user list" data-act="openGuestPicker" aria-controls="eAllUsersPane">+ Add from users</button>
                        <button type="button" class="btn btn-primary" style="font-size:.72rem;padding:.18rem .55rem" title="Invite someone who isn't a user — just a name, with optional email/phone" id="eAddNameBtn" data-act="addBlankInviteRow">+ Add Name</button>
                    </div>
                    <div class="inv-col-head" aria-hidden="true">
                        <span style="flex:1;min-width:0">Name</span>
                        <span class="inv-col-contact" title="Click the icon on a row to add/edit email &amp; phone">Contact</span>
                        <span class="inv-col-rsvp">RSVP</span>
                        <span class="inv-col-mgr"></span>
                    </div>
                    <ul class="invite-pane-list" id="eInvitedList" role="listbox" aria-multiselectable="true" aria-label="Invited"></ul>
                </div>
            </div>
            <!-- Hidden inputs synced from invite lists -->
            <div id="eInviteData"></div>

            <!-- Mobile action bar: sticky at the bottom, after the invite picker
                 (the toolbar buttons above are hidden on small screens) -->
            <div class="edit-actions-mobile">
                <button type="submit" class="btn btn-primary" id="eSubmitBtnMobile" data-save="quiet" data-set-value="eSendAfterSave:"><?= $event ? 'Save Changes' : 'Add Event' ?></button>
                <?php if (get_setting('notifications_enabled', '0') === '1'): ?>
                <button type="submit" class="btn btn-send" data-save="send" data-set-value="eSendAfterSave:1" title="Save the event and send invitations now">Save &amp; Send</button>
                <?php endif; ?>
                <a href="<?= htmlspecialchars($cancelUrl) ?>" class="btn btn-outline" style="text-decoration:none" data-act="leaveEditor" data-a1="@event">Cancel</a>
            </div>
        </form>
        <?php if ($event && !$isCopy): ?>
        <div style="padding:.4rem 1rem .6rem;flex-shrink:0">
            <button type="button" id="eRegenWalkinBtn"
                    style="width:100%;padding:.38rem;border:1.5px solid var(--bd-cbd5e1, #cbd5e1);border-radius:7px;background:var(--bg-ffffff, #ffffff);color:var(--fg-64748b, #64748b);font-size:.78rem;cursor:pointer;font-weight:600"
                    data-act="regenWalkinFromEdit">
                Regenerate walk-up link
            </button>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ── Per-invitee contact editor (email / phone) ── -->
<div class="modal-overlay" id="invContactModal" data-act-self="closeContactEdit">
    <div class="modal" style="max-width:340px" role="dialog" aria-modal="true" aria-labelledby="invContactTitle">
        <div class="modal-header" style="justify-content:space-between">
            <h2 id="invContactTitle" style="font-size:1rem;font-weight:700">Contact for <span id="invContactName"></span></h2>
            <button class="modal-close" type="button" data-act="closeContactEdit" aria-label="Close">&#x2715;</button>
        </div>
        <label for="invContactEmail" style="display:block;font-size:.8rem;color:var(--fg-475569, #475569);margin:.4rem 0 .15rem">Email</label>
        <input type="email" id="invContactEmail" autocomplete="off" placeholder="name@example.com"
               style="width:100%;padding:.5rem .6rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;font-size:.9rem;box-sizing:border-box">
        <label for="invContactPhone" style="display:block;font-size:.8rem;color:var(--fg-475569, #475569);margin:.6rem 0 .15rem">Phone</label>
        <input type="tel" id="invContactPhone" autocomplete="off" placeholder="(555) 123-4567"
               style="width:100%;padding:.5rem .6rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:7px;font-size:.9rem;box-sizing:border-box">
        <div style="display:flex;gap:.5rem;margin-top:1rem">
            <button type="button" class="btn btn-primary" style="flex:1" data-act="saveContactEdit">Save</button>
            <button type="button" class="btn btn-outline" style="flex:1" data-act="closeContactEdit">Cancel</button>
        </div>
    </div>
</div>

<?php require __DIR__ . '/_footer.php'; ?>

<?php /* Not deferred: initEditor() below applies the event's reminders through it at parse time. */ ?>
<script src="/pk-reminders.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/pk-reminders.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>">
// ── Server-provided state ─────────────────────────────────────────────────────
const CSRF              = <?= js_json($token, JSON_HEX_TAG) ?>;
const IS_ADMIN          = <?= $isAdmin ? 'true' : 'false' ?>;
const CAN_CREATE_EVENTS = <?= $canCreateEvents ? 'true' : 'false' ?>;
const CURRENT_USER_ID   = <?= js_json($current['id'] ?? null, JSON_HEX_TAG) ?>;
const EVENT             = <?= js_json($event ?: null) ?>;
const EVENT_INVITES     = <?= js_json($eventInvitesRows, JSON_HEX_TAG) ?>;
<?php
// The event's league's known-as names by lower-cased screen name (v1.13.0),
// for the invited list; the picker's rows carry their own known_as.
$knownByName = [];
if (!empty($event['league_id'])) {
    try {
        $kq = $db->prepare("SELECT LOWER(u.username) AS n, lm.known_as FROM league_members lm JOIN users u ON u.id = lm.user_id WHERE lm.league_id = ? AND lm.known_as IS NOT NULL AND lm.known_as <> ''");
        $kq->execute([(int)$event['league_id']]);
        foreach ($kq->fetchAll() as $r) { if (strcasecmp((string)$r['known_as'], (string)$r['n']) !== 0) $knownByName[$r['n']] = (string)$r['known_as']; }
    } catch (Throwable $e) {}
}
?>
const KNOWN_AS          = <?= js_json($knownByName, JSON_FORCE_OBJECT) ?>;
const EVENT_POKER       = <?= js_json($pokerRow ?: null) ?>;
const PREFILL_DATE      = <?= js_json($prefillDate, JSON_HEX_TAG) ?>;
const LAST_POKER_DEFAULT = <?= ((int)($current['last_poker_default'] ?? 1)) ? 'true' : 'false' ?>;
var ALL_USERS           = <?= js_json(array_values($allUsers), JSON_HEX_TAG) ?>;
var currentEvent        = EVENT; // name kept for parity with calendar.php's editor JS
const EDIT_MODE         = !!EVENT;
const MAX_INVITEES      = <?= (int)MAX_INVITEES_PER_EVENT ?>;

// ── Color picker ──────────────────────────────────────────────────────────────
function toggleColorPicker(e) {
    e.stopPropagation();
    const picker = document.getElementById('eColorPicker');
    const dot    = document.getElementById('eColorDot');
    const open   = picker.classList.toggle('open');
    dot.classList.toggle('open', open);
    dot.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) { const sw = picker.querySelector('.color-swatch.selected') || picker.querySelector('.color-swatch'); if (sw) sw.focus(); }
}
document.getElementById('eColorPicker').addEventListener('keydown', function (e) {
    const swatches = Array.from(this.querySelectorAll('.color-swatch'));
    const i = swatches.indexOf(document.activeElement);
    if (e.key === 'Escape') { e.preventDefault(); closeColorPicker(); document.getElementById('eColorDot').focus(); return; }
    if (['ArrowRight', 'ArrowDown'].includes(e.key)) { e.preventDefault(); swatches[(i + 1) % swatches.length].focus(); }
    else if (['ArrowLeft', 'ArrowUp'].includes(e.key)) { e.preventDefault(); swatches[(i - 1 + swatches.length) % swatches.length].focus(); }
});
function closeColorPicker() {
    const picker = document.getElementById('eColorPicker');
    const dot    = document.getElementById('eColorDot');
    if (picker) picker.classList.remove('open');
    if (dot)    { dot.classList.remove('open'); dot.setAttribute('aria-expanded', 'false'); }
}
document.addEventListener('click', e => {
    const wrap = document.getElementById('eColorDotWrap');
    if (wrap && !wrap.contains(e.target)) closeColorPicker();
});
function selectColor(c) {
    const colorInput = document.getElementById('eColor');
    const dot        = document.getElementById('eColorDot');
    if (colorInput) colorInput.value = c;
    if (dot) dot.style.background = c;
    document.querySelectorAll('#eColorPicker .color-swatch').forEach(s => {
        s.classList.toggle('selected', s.dataset.color === c);
        s.setAttribute('aria-pressed', s.dataset.color === c ? 'true' : 'false');
    });
    closeColorPicker();
    updateDirty();
}

// ── All-users pane ────────────────────────────────────────────────────────────
function buildAllUsersList() {
    const ul = document.getElementById('eAllUsersList');
    // Rebuilt from scratch on every league change; a keyboard user's focus
    // has to land back on the same name or the next arrow key goes nowhere.
    const hadFocus = ul.contains(document.activeElement) ? ((document.activeElement.dataset || {}).uname || '') : null;
    ul.innerHTML = '';
    const lgSel = document.getElementById('eLeagueId');
    const leagueSelected = !!(lgSel && parseInt(lgSel.value, 10) > 0);
    const hideWrap = document.getElementById('eHideNonMembersWrap');
    if (hideWrap) hideWrap.style.display = leagueSelected ? 'flex' : 'none';
    if (!leagueSelected) {
        const hideCb = document.getElementById('eHideNonMembers');
        if (hideCb) hideCb.checked = false;
    }
    ALL_USERS.forEach(u => {
        const display = u.display_name || u.username;
        // For pending invitees the synthetic username is a phone number or "pending:NN".
        // Use the human display_name as the saved invite_username so the invited row
        // shows a real name and the saved invite carries the name (not a phone).
        const savedName = u.is_pending ? (u.display_name || u.username || '') : (u.username || '');
        const li = document.createElement('li');
        li.dataset.username = (u.username || '').toLowerCase();
        li.dataset.email    = (u.email    || '').toLowerCase();
        li.dataset.phone    = (u.phone    || '').replace(/\D/g,'');
        li.dataset.display  = (display    || '').toLowerCase();
        li.dataset.uname    = savedName;
        li.dataset.uemail   = u.email     || '';
        li.dataset.uphone   = u.phone     || '';
        li.dataset.upref    = u.pref      || '';
        li.dataset.uacct    = u.is_account ? ('1' + (u.has_email ? 'e' : '') + (u.has_phone ? 'p' : '')) : '';
        li.dataset.member   = u.is_league_member ? '1' : '0';
        li.setAttribute('role', 'option'); li.setAttribute('aria-selected', 'false'); li.tabIndex = -1;
        li.textContent = display;
        if (u.known_as && String(u.known_as).toLowerCase() !== String(display).toLowerCase()) {
            const kn = document.createElement('span'); kn.className = 'pk-known'; kn.title = 'Known as in the league'; kn.textContent = ' (' + u.known_as + ')'; li.appendChild(kn);
        }
        if (u.is_pending) {
            const tag = document.createElement('span');
            tag.textContent = ' (pending)';
            tag.style.cssText = 'color:var(--fg-92400e, #92400e);font-size:.75rem;margin-left:.25rem';
            li.appendChild(tag);
        }
        if (leagueSelected) {
            const memTag = document.createElement('span');
            memTag.className = 'inv-mem-tag ' + (u.is_league_member ? 'inv-mem-yes' : 'inv-mem-no');
            memTag.textContent = u.is_league_member ? 'Member' : 'Not a member';
            li.appendChild(memTag);
        }
        li.title = 'Click to select, or double-click to invite';
        li.addEventListener('click', function(e) {
            // Touch/small screens: single tap toggles invited state directly
            // (the arrow strip is hidden there).
            if (window.matchMedia('(max-width: 1024px)').matches) {
                if (this.classList.contains('dimmed')) {
                    if (this.dataset.uname) removeInvite(this.dataset.uname);
                } else if (this.dataset.uname) {
                    inviteUser(this.dataset.uname, this.dataset.uphone, this.dataset.uemail, '', '', '', this.dataset.upref, this.dataset.uacct);
                }
                return;
            }
            if (this.classList.contains('dimmed')) return;
            handleListSelect(e, this, 'eAllUsersList');
        });
        // Double-click a name to add them straight to the invited list (same as ›).
        li.addEventListener('dblclick', function(e) {
            if (this.classList.contains('dimmed') || !this.dataset.uname) return;
            e.preventDefault();
            if (window.getSelection) { try { window.getSelection().removeAllRanges(); } catch (err) {} }
            inviteUser(this.dataset.uname, this.dataset.uphone, this.dataset.uemail, '', '', '', this.dataset.upref, this.dataset.uacct);
            this.classList.remove('inv-selected');
        });
        ul.appendChild(li);
    });
    // Re-apply the already-invited dimming/checkmarks every time the list is (re)built.
    syncInviteState();
    if (hadFocus !== null) {
        const back = Array.from(ul.querySelectorAll('li[role="option"]')).find(l => l.dataset.uname === hadFocus) || listRows(ul)[0];
        if (back) { setRoving(ul, back); back.focus(); }
    }
}

// Fetch the scoped contact list for the current league selection and rebuild the pane.
function refreshUserList() {
    var lgSel = document.getElementById('eLeagueId');
    var leagueId = lgSel ? (parseInt(lgSel.value, 10) || 0) : 0;
    fetch('/calendar_contacts_dl.php?league_id=' + leagueId, { credentials: 'same-origin' })
        .then(r => r.json())
        .then(j => {
            if (j && j.ok) {
                ALL_USERS = j.users || [];
                buildAllUsersList();
                var searchEl = document.getElementById('eUserSearch');
                filterAllUsers(searchEl ? searchEl.value : '');
            }
        })
        .catch(() => pkAlert('Request failed — could not load the contact list.'));
}

function filterAllUsers(q) {
    const raw    = (q || '').toLowerCase();
    const digits = raw.replace(/\D/g,'');
    const hideCb = document.getElementById('eHideNonMembers');
    const hideNonMembers = !!(hideCb && hideCb.checked);
    document.querySelectorAll('#eAllUsersList li:not(.custom-row)').forEach(li => {
        const textMatch = !raw ||
            (li.dataset.username && li.dataset.username.includes(raw)) ||
            (li.dataset.display  && li.dataset.display.includes(raw))  ||
            (li.dataset.email    && li.dataset.email.includes(raw))    ||
            (digits && li.dataset.phone && li.dataset.phone.includes(digits));
        const memberMatch = !hideNonMembers || li.dataset.member === '1';
        li.style.display = (textMatch && memberMatch) ? '' : 'none';
    });
}

function onHideNonMembersChange() {
    const searchEl = document.getElementById('eUserSearch');
    filterAllUsers(searchEl ? searchEl.value : '');
}

// ── Invited pane ──────────────────────────────────────────────────────────────
// acct: '' for a typed-in guest, else '1' plus 'e' / 'p' when their account has
// an email / a phone. A guest with an account is reached through it (v1.35.0):
// the page is told only THAT they are reachable, never the address.
// stop: '1' when the guest's number replied STOP to the site's texts (known
// only for guests already saved on this event).
function inviteUser(username, phone, email, rsvp, role, approvalStatus, pref, acct, stop) {
    // Skip if already invited
    const existing = Array.from(document.querySelectorAll('#eInvitedList li[data-iname]'))
        .map(li => li.dataset.iname.toLowerCase());
    if (existing.includes(username.toLowerCase())) return;

    const li = document.createElement('li');
    li.dataset.iname    = username;
    // An account holder's row keeps no address (the save stores none for them).
    li.dataset.iphone   = acct ? '' : (phone || '');
    li.dataset.iemail   = acct ? '' : (email || '');
    li.dataset.irsvp    = rsvp   || '';
    li.dataset.irole    = role   || 'invitee';
    li.dataset.istatus  = approvalStatus || 'approved';
    li.dataset.ipref    = pref   || '';   // how they are notified: email / sms / whatsapp / both / none, or '' for the default rule
    li.dataset.iacct    = acct   || '';
    li.dataset.istop    = stop ? '1' : '';
    li.setAttribute('role', 'option'); li.setAttribute('aria-selected', 'false'); li.tabIndex = -1;

    const nameSpan = document.createElement('span');
    nameSpan.textContent = username;
    nameSpan.className = 'inv-name-text';
    const knownName = (typeof KNOWN_AS === 'object' && KNOWN_AS) ? KNOWN_AS[String(username).toLowerCase()] : '';
    if (knownName) { const kn = document.createElement('span'); kn.className = 'pk-known'; kn.title = 'Known as in the league'; kn.textContent = ' (' + knownName + ')'; nameSpan.appendChild(kn); }
    li.appendChild(nameSpan);

    // Clickable contact indicator: shows an email/phone glyph for whatever is on file (or
    // "NA" when neither). Click opens a small popup to edit this invitee's email + phone.
    const contactCtl = document.createElement('button');
    contactCtl.type = 'button';
    contactCtl.className = 'inv-contact-ctl inv-col-contact';
    contactCtl.title = 'Click to edit email / phone';
    contactCtl.setAttribute('aria-label', contactLabel(username, invEffEmail(li), invEffPhone(li), li.dataset.ipref, li.dataset.istop));
    contactCtl.innerHTML = invContactCtlInner(invEffEmail(li), invEffPhone(li), li.dataset.ipref, li.dataset.istop);
    if (li.dataset.iacct) contactCtl.title = 'Has an account: invitations go to the email and phone on it';
    contactCtl.addEventListener('click', function(e) {
        e.stopPropagation();
        if (li.dataset.iacct) {
            pkAlert(invEsc(li.dataset.iname || 'This guest') + ' has an account, so invitations and reminders go to the email and phone on their account. They can change those in their own settings.');
            return;
        }
        openContactEdit(li);
    });
    contactCtl.addEventListener('dblclick', function(e) { e.stopPropagation(); });
    li.appendChild(contactCtl);

    // RSVP status badge — in a fixed-width column so the header lines up. Empty when no reply.
    const rsvpSlot = document.createElement('span');
    rsvpSlot.className = 'inv-col-rsvp';
    var badge = document.createElement('span');
    badge.className = 'inv-rsvp-badge';
    if (rsvp === 'yes')        { badge.textContent = 'Yes';    badge.classList.add('inv-rsvp-yes');    rsvpSlot.appendChild(badge); }
    else if (rsvp === 'no')    { badge.textContent = 'No';     badge.classList.add('inv-rsvp-no');     rsvpSlot.appendChild(badge); }
    else if (rsvp === 'maybe') { badge.textContent = 'Maybe';  badge.classList.add('inv-rsvp-maybe');  rsvpSlot.appendChild(badge); }
    else if (approvalStatus === 'waitlisted') { badge.textContent = 'Waitlist'; badge.classList.add('inv-rsvp-waitlist'); rsvpSlot.appendChild(badge); }
    li.appendChild(rsvpSlot);

    // Manager toggle column (fixed width; toggle shown to admins, the event creator, and —
    // on a brand-new event — the host creating it). The empty column keeps rows aligned.
    const mgrSlot = document.createElement('span');
    mgrSlot.className = 'inv-col-mgr';
    const editingEvId = parseInt(document.getElementById('eId').value) || 0;
    const editingCreatedBy = currentEvent ? currentEvent.created_by : null;
    const canGrantManager = IS_ADMIN || (!editingEvId && CAN_CREATE_EVENTS)
                            || (CURRENT_USER_ID && editingCreatedBy == CURRENT_USER_ID);
    if (canGrantManager) {
        const tog = document.createElement('label');
        tog.className = 'mgr-toggle';
        tog.title = 'Grant manager access';
        tog.innerHTML = '<input type="checkbox" class="pk-toggle-input mgr-toggle-cb"' + (li.dataset.irole === 'manager' ? ' checked' : '') + '><span class="pk-toggle-slider pk-toggle-sm"></span><span class="mgr-label">Mgr</span>';
        tog.querySelector('.mgr-toggle-cb').addEventListener('change', function(e) {
            e.stopPropagation();
            li.dataset.irole = this.checked ? 'manager' : 'invitee';
        });
        tog.addEventListener('click', function(e) { e.stopPropagation(); });
        tog.addEventListener('dblclick', function(e) { e.stopPropagation(); });
        mgrSlot.appendChild(tog);
    }
    li.appendChild(mgrSlot);

    // Explicit remove control (works on touch, where double-click doesn't exist)
    const xBtn = document.createElement('button');
    xBtn.type = 'button';
    xBtn.className = 'inv-remove-x';
    xBtn.textContent = '×';
    xBtn.title = 'Remove from invite list';
    xBtn.setAttribute('aria-label', 'Remove ' + username);
    xBtn.addEventListener('click', function(e) { e.stopPropagation(); removeInvite(li.dataset.iname); });
    li.appendChild(xBtn);

    li.title = 'Click to select, or double-click to remove';
    li.addEventListener('click', function(e) {
        if (e.target.closest('.mgr-toggle')) return;
        handleListSelect(e, this, 'eInvitedList');
    });
    // Double-click a name to remove them from the invited list (same as ‹).
    li.addEventListener('dblclick', function(e) {
        if (e.target.closest('.mgr-toggle')) return;
        e.preventDefault();
        if (window.getSelection) { try { window.getSelection().removeAllRanges(); } catch (err) {} }
        removeInvite(this.dataset.iname);
    });

    // Drag-and-drop for priority ordering (poker events)
    li.draggable = true;
    li.addEventListener('dragstart', function(e) {
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', '');
        this.classList.add('inv-dragging');
    });
    li.addEventListener('dragend', function() {
        this.classList.remove('inv-dragging');
        updateDividerLine();
        updateDirty();
    });

    document.getElementById('eInvitedList').appendChild(li);
    syncInviteState();
    updateDividerLine();
    updateDirty();
    setRoving(document.getElementById('eInvitedList'));
}

// ── Per-invitee contact icon + inline editor ─────────────────────────────────
// Which of a guest's addresses their notifications go to, mirroring the
// server's rule (guest_invite_channel() / send_notification()): an account's
// own preference, a contact's "Invite via", else email when there is one and
// otherwise text. A preferred address that is missing falls back to the other.
function contactChannels(pref, hasE, hasP) {
    pref = String(pref || '').toLowerCase();
    var r = { email: false, phone: false, whatsapp: false, off: false };
    if (!hasE && !hasP) return r;
    if (pref === 'none') { r.off = true; return r; }
    if (pref === 'both') { r.email = hasE; r.phone = hasP; return r; }
    var wantPhone = pref === 'sms' || pref === 'whatsapp';
    if (wantPhone && hasP)      { r.phone = true; r.whatsapp = pref === 'whatsapp'; }
    else if (hasE)              { r.email = true; }
    else                        { r.phone = true; }
    return r;
}
// The way the lit channel is named in titles and labels.
function contactChannelWord(ch) {
    if (ch.off) return 'opted out of notifications';
    if (ch.email && ch.phone) return 'notified by email and text';
    if (ch.whatsapp) return 'notified by WhatsApp';
    if (ch.phone) return 'notified by text';
    if (ch.email) return 'notified by email';
    return '';
}
// What the glyph shows: the address typed for this guest or, for a guest with
// an account, a stand-in when the account has one (the address itself is not
// sent to the page).
// pkAlert renders HTML: a guest's name goes through this first.
function invEsc(v) { return String(v).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function invEffEmail(li) { return li.dataset.iemail || ((li.dataset.iacct || '').indexOf('e') >= 0 ? 'account' : ''); }
function invEffPhone(li) { return li.dataset.iphone || ((li.dataset.iacct || '').indexOf('p') >= 0 ? 'account' : ''); }
// A number that replied STOP cannot be texted (WhatsApp is a separate channel
// and is not affected): the channel is worked out as if the phone were not
// there, the way send_notification() falls back to email, and the phone glyph
// says why.
function textsStopped(pref, hasP, stop) { return !!stop && hasP && String(pref || '').toLowerCase() !== 'whatsapp'; }
function invContactCtlInner(email, phone, pref, stop) {
    var hasE = !!(email && String(email).trim());
    var hasP = !!(phone && String(phone).trim());
    if (!hasE && !hasP) return '<span class="inv-na">NA</span>';
    var stopped = textsStopped(pref, hasP, stop);
    var ch = contactChannels(pref, hasE, hasP && !stopped);
    var word = contactChannelWord(ch);
    var s = '';
    if (hasE) s += '<span class="inv-ci' + (ch.email ? '' : ' inv-ci-off') + '" title="' + (ch.email ? (ch.phone ? 'Email and text' : 'Notified by email') : 'Has email; ' + word) + '">&#9993;</span>';
    if (hasP && stopped) s += '<span class="inv-ci inv-ci-stop" title="Replied STOP: the site cannot text this number' + (hasE ? '' : ', and there is no email on file') + '">&#9742;</span>';
    else if (hasP) s += '<span class="inv-ci' + (ch.phone ? '' : ' inv-ci-off') + '" title="' + (ch.phone ? (ch.email ? 'Email and text' : ch.whatsapp ? 'Notified by WhatsApp' : 'Notified by text') : 'Has phone; ' + word) + '">&#9742;</span>';
    if (ch.off) s += '<span class="inv-off" title="Opted out of notifications">off</span>';
    return s;
}
// The spoken name of a row's contact button: what is on file, and where the
// notifications go, in words.
function contactLabel(name, email, phone, pref, stop) {
    var hasE = !!(email && String(email).trim());
    var hasP = !!(phone && String(phone).trim());
    var what = hasE && hasP ? 'email and phone' : hasE ? 'email' : hasP ? 'phone' : 'none on file';
    var stopped = textsStopped(pref, hasP, stop);
    var word = contactChannelWord(contactChannels(pref, hasE, hasP && !stopped));
    return 'Contact for ' + name + ': ' + what + (word ? ', ' + word : '') + (stopped ? ', replied STOP so texts are off' : '');
}
function customRowRemoved() { updateDividerLine(); updateDirty(); }
var _contactEditLi = null;
function openContactEdit(li) {
    _contactEditLi = li;
    document.getElementById('invContactName').textContent = li.dataset.iname || 'invitee';
    document.getElementById('invContactEmail').value = li.dataset.iemail || '';
    document.getElementById('invContactPhone').value = li.dataset.iphone || '';
    document.getElementById('invContactModal').classList.add('open');
    setTimeout(function(){ document.getElementById('invContactEmail').focus(); }, 30);
}
function closeContactEdit() {
    document.getElementById('invContactModal').classList.remove('open');
    // Back to the row's contact button, where the popup came from.
    var back = _contactEditLi ? _contactEditLi.querySelector('.inv-contact-ctl') : null;
    _contactEditLi = null;
    if (back && back.isConnected) back.focus();
}
// The popup is a dialog: Escape closes it, Tab stays inside it.
document.getElementById('invContactModal').addEventListener('keydown', function (e) {
    var overlay = this;
    if (!overlay.classList.contains('open')) return;
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeContactEdit(); return; }
    if (e.key !== 'Tab') return;
    var items = Array.from(overlay.querySelectorAll('input, button')).filter(function (el) { return !el.disabled && el.offsetParent !== null; });
    if (!items.length) return;
    var first = items[0], last = items[items.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
});
function saveContactEdit() {
    if (!_contactEditLi) { closeContactEdit(); return; }
    _contactEditLi.dataset.iemail = document.getElementById('invContactEmail').value.trim();
    var newPhone = document.getElementById('invContactPhone').value.trim();
    // "Replied STOP" belongs to the number, not the guest: a different number starts clean.
    if (newPhone.replace(/\D/g, '') !== (_contactEditLi.dataset.iphone || '').replace(/\D/g, '')) _contactEditLi.dataset.istop = '';
    _contactEditLi.dataset.iphone = newPhone;
    var ctl = _contactEditLi.querySelector('.inv-contact-ctl');
    if (ctl) {
        ctl.innerHTML = invContactCtlInner(_contactEditLi.dataset.iemail, _contactEditLi.dataset.iphone, _contactEditLi.dataset.ipref, _contactEditLi.dataset.istop);
        ctl.setAttribute('aria-label', contactLabel(_contactEditLi.dataset.iname, _contactEditLi.dataset.iemail, _contactEditLi.dataset.iphone, _contactEditLi.dataset.ipref, _contactEditLi.dataset.istop));
    }
    closeContactEdit();
    updateDirty();
}

function removeInvite(username) {
    const li = Array.from(document.querySelectorAll('#eInvitedList li[data-iname]'))
        .find(l => l.dataset.iname.toLowerCase() === username.toLowerCase());
    if (li) li.remove();
    syncInviteState();
    updateDividerLine();
    updateDirty();
}

function addBlankInviteRow() {
    const ul = document.getElementById('eInvitedList');
    const li = document.createElement('li');
    li.className = 'custom-row';
    li.setAttribute('role', 'presentation');   // its inputs carry their own semantics
    // The name input re-checks the seat cutoff as you type: a row starts blank
    // (counting for nothing) and becomes a real guest the moment it has a name,
    // which is exactly when it can push someone onto the waitlist. Removing a
    // row has to re-check for the same reason.
    li.innerHTML = '<div class="custom-row-inner">' +
        '<input type="text" class="cr-name"    placeholder="Name *" aria-label="Guest name" data-act-input="updateDividerLine">' +
        '<input type="text" class="cr-contact" placeholder="Email or phone" aria-label="Email or phone" autocomplete="off">' +
        '<button type="button" class="cr-remove" aria-label="Remove this name" data-remove-closest="li\" data-then="customRowRemoved">&times;</button>' +
        '</div>';
    ul.appendChild(li);
    // Divider first, focus last — anything that reshuffles the list would steal
    // the caret straight back out of the field we just opened.
    updateDividerLine();
    li.querySelector('.cr-name').focus();
}

// Enter inside the invite panel used to save the event. A form with submit
// buttons implicitly submits on Enter from any text input, so typing a guest's
// name and pressing Enter — the most natural thing to do — clicked "Save
// Changes" instead of adding the name. Delegated from document so it also
// covers the rows addBlankInviteRow() creates after page load.
document.addEventListener('keydown', function(e) {
    if (e.key !== 'Enter' || e.shiftKey) return;
    var el = e.target;
    if (!el || !el.closest) return;
    if (el.classList.contains('cr-name')) {
        // Name -> contact, the order the row reads in.
        e.preventDefault();
        var contact = el.closest('.custom-row-inner').querySelector('.cr-contact');
        if (contact) contact.focus();
    } else if (el.classList.contains('cr-contact')) {
        // Row finished: open the next one so a list of guests can be typed
        // straight through. Blank rows are ignored on save (see the !uname
        // guard in the submit handler), so an unused one costs nothing.
        e.preventDefault();
        addBlankInviteRow();
    } else if (el.id === 'eUserSearch') {
        // The list filters as you type; Enter has nothing left to do here, and
        // certainly should not save the event.
        e.preventDefault();
    }
});

function syncInviteState() {
    const invited = Array.from(document.querySelectorAll('#eInvitedList li[data-iname]'))
        .map(li => li.dataset.iname.toLowerCase());
    document.querySelectorAll('#eAllUsersList li').forEach(li => {
        const isDimmed = invited.includes((li.dataset.uname || '').toLowerCase());
        li.classList.toggle('dimmed', isDimmed);
        li.title = isDimmed ? 'Already invited' : 'Double-click to invite';
        // Not aria-disabled: on a phone a tap on a dimmed name un-invites it.
    });
    syncSaveButtons();
    setRoving(document.getElementById('eAllUsersList'));
    setRoving(document.getElementById('eInvitedList'));
}

// The two save buttons only make sense together once there is someone to
// send to. With nobody invited the green "Save & Send Invites" is hidden and
// the blue one reads "Add Event"; with guests on the list the blue one reads
// "Save without sending", so the difference is on the button, not in a
// tooltip. A custom row counts once it has a name. Edit mode keeps "Save
// Changes": re-saving an event is not the moment this confused anyone.
function syncSaveButtons() {
    var named = document.querySelectorAll('#eInvitedList li[data-iname]').length
              + Array.from(document.querySelectorAll('#eInvitedList li.custom-row .cr-name')).filter(function(i){ return i.value.trim() !== ''; }).length;
    var has = named > 0;
    document.querySelectorAll('[data-save="send"]').forEach(function(b){ b.style.display = has ? '' : 'none'; });
    document.querySelectorAll('[data-save="quiet"]').forEach(function(b){
        b.textContent = EDIT_MODE ? 'Save Changes' : (has ? 'Save without sending' : 'Add Event');
        if (has) b.title = 'Save the event; invitations stay unsent until you send them from the event page';
        else b.removeAttribute('title');
    });
    // The phone bar holds three buttons in 374px: the quiet one reads Save or
    // Add Event there, and the sheet's header carries the count.
    var mob = document.getElementById('eSubmitBtnMobile');
    if (mob) mob.textContent = EDIT_MODE ? 'Save' : 'Add Event';
    document.querySelectorAll('.ee-sheet-count').forEach(function (c) { c.textContent = named + ' invited'; });
    updateDirty();
}

// ── Phone guest picker: the All Users pane as a full-screen sheet (≤640px).
// A tap on a name there already invites or un-invites it (the click handler
// in buildAllUsersList); this only shows and hides the pane.
function openGuestPicker() {
    document.body.classList.add('ee-picker-open');
    var s = document.getElementById('eUserSearch');
    if (s) setTimeout(function () { s.focus(); }, 30);
}
function closeGuestPicker() {
    document.body.classList.remove('ee-picker-open');
    var b = document.querySelector('.ee-pick-btn');
    if (b) b.focus();
}
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && document.body.classList.contains('ee-picker-open')) { e.preventDefault(); closeGuestPicker(); }
});
document.getElementById('eInvitedList').addEventListener('input', syncSaveButtons);
document.getElementById('eInvitedList').addEventListener('click', function(){ setTimeout(syncSaveButtons, 0); });

// ── Multi-select + arrow button handlers ─────────────────────────────────────
var _lastClickedAll = null;
var _lastClickedInv = null;

function handleListSelect(e, li, listId) {
    var ul = document.getElementById(listId);
    var items = Array.from(ul.querySelectorAll('li:not(.dimmed):not(.custom-row):not(.inv-capacity-divider):not(.inv-declined-divider):not(.inv-declined-item)'));

    if (e.shiftKey && (listId === 'eAllUsersList' ? _lastClickedAll : _lastClickedInv)) {
        // Range select
        var last = listId === 'eAllUsersList' ? _lastClickedAll : _lastClickedInv;
        var startIdx = items.indexOf(last);
        var endIdx = items.indexOf(li);
        if (startIdx > -1 && endIdx > -1) {
            var lo = Math.min(startIdx, endIdx), hi = Math.max(startIdx, endIdx);
            for (var i = lo; i <= hi; i++) items[i].classList.add('inv-selected');
        }
    } else if (e.ctrlKey || e.metaKey) {
        // Toggle single
        li.classList.toggle('inv-selected');
    } else {
        // Clear others, select this one
        items.forEach(function(el) { el.classList.remove('inv-selected'); });
        li.classList.add('inv-selected');
    }
    if (listId === 'eAllUsersList') _lastClickedAll = li;
    else _lastClickedInv = li;
    syncAria(ul);
}

/* ── Keyboard on the guest lists (the WAI-ARIA listbox pattern) ──────────────
 * Each list is a multi-select listbox whose rows are options; one row is the
 * tab stop (the last one focused, else the first that can be picked) and the
 * others are reached with the arrow keys. Up / Down move and select as they
 * go, Shift+Up / Down extend, Space toggles, Home / End jump, Enter adds
 * (All users) or removes (Invited) the selection, Delete removes on Invited,
 * and Alt+Up / Alt+Down move an invited row: the list's order is the
 * priority order that decides who makes capacity, and dragging was the only
 * way to set it. Already-invited names are skipped, as the mouse skips them. */
function listRows(ul) {
    return Array.from(ul.querySelectorAll('li[role="option"]')).filter(function (li) {
        return li.offsetParent !== null && !li.classList.contains('dimmed') && !li.classList.contains('inv-declined-item');
    });
}
function setRoving(ul, preferred) {
    if (!ul) return;
    var rows = listRows(ul);
    var stop = (preferred && rows.indexOf(preferred) >= 0) ? preferred : (rows.find(function (r) { return r.tabIndex === 0; }) || rows[0]);
    Array.from(ul.querySelectorAll('li[role="option"]')).forEach(function (li) { li.tabIndex = li === stop ? 0 : -1; });
}
function syncAria(ul) {
    if (!ul) return;
    ul.querySelectorAll('li[role="option"]').forEach(function (li) { li.setAttribute('aria-selected', li.classList.contains('inv-selected') ? 'true' : 'false'); });
}
function moveRow(li, dir) {
    var ul = li.parentNode;
    var named = Array.from(ul.querySelectorAll('li[data-iname]'));
    var i = named.indexOf(li), j = i + dir;
    if (i < 0 || j < 0 || j >= named.length) return;
    if (dir < 0) ul.insertBefore(li, named[j]); else ul.insertBefore(li, named[j].nextSibling);
    updateDividerLine(); updateDirty();
    setRoving(ul, li); li.focus();
}
function listKeydown(e) {
    var ul = e.currentTarget, listId = ul.id;
    var li = e.target.closest ? e.target.closest('li[role="option"]') : null;
    if (!li) return;                                   // a typed row's inputs keep their keys
    var rows = listRows(ul), i = rows.indexOf(li);
    var fake = function (extend) { return { shiftKey: !!extend, ctrlKey: false, metaKey: false }; };
    var go = function (target, extend) {
        if (!target) return;
        handleListSelect(fake(extend), target, listId);
        setRoving(ul, target); target.focus();
    };
    switch (e.key) {
        case 'ArrowDown':
            e.preventDefault();
            if (e.altKey) { if (listId === 'eInvitedList') moveRow(li, +1); }
            else go(rows[i + 1], e.shiftKey);
            break;
        case 'ArrowUp':
            e.preventDefault();
            if (e.altKey) { if (listId === 'eInvitedList') moveRow(li, -1); }
            else go(rows[i - 1], e.shiftKey);
            break;
        case 'Home': e.preventDefault(); go(rows[0], e.shiftKey); break;
        case 'End':  e.preventDefault(); go(rows[rows.length - 1], e.shiftKey); break;
        case ' ':
            e.preventDefault();
            handleListSelect({ shiftKey: false, ctrlKey: true, metaKey: false }, li, listId);
            break;
        case 'Enter': {
            e.preventDefault();
            var next = rows[i + 1] || rows[i - 1] || null;
            li.classList.add('inv-selected');
            if (listId === 'eAllUsersList') moveRight(); else moveLeft();
            var left = listRows(ul);
            var land = (next && left.indexOf(next) >= 0) ? next : left[Math.min(i, left.length - 1)];
            if (land) { setRoving(ul, land); land.focus(); }
            syncAria(ul);
            break;
        }
        case 'Delete': case 'Backspace': {
            if (listId !== 'eInvitedList') break;
            e.preventDefault();
            removeInvite(li.dataset.iname);
            var rest = listRows(ul);
            var at = rest[Math.min(i, rest.length - 1)];
            if (at) { setRoving(ul, at); at.focus(); }
            break;
        }
    }
}
['eAllUsersList', 'eInvitedList'].forEach(function (id) {
    var ul = document.getElementById(id);
    if (!ul) return;
    ul.addEventListener('keydown', listKeydown);
    // A click lands focus on the row; make it the tab stop so Tab leaves and
    // comes back to the same place.
    ul.addEventListener('focusin', function (e) { var li = e.target.closest ? e.target.closest('li[role="option"]') : null; if (li) setRoving(ul, li); });
});

function moveRight() {
    var selected = document.querySelectorAll('#eAllUsersList li.inv-selected:not(.dimmed)');
    selected.forEach(function(li) {
        inviteUser(li.dataset.uname, li.dataset.uphone, li.dataset.uemail, '', '', '', li.dataset.upref, li.dataset.uacct);
        li.classList.remove('inv-selected');
    });
}
function moveAllRight() {
    var visible = document.querySelectorAll('#eAllUsersList li:not(.dimmed):not([style*="display: none"]):not([style*="display:none"])');
    visible.forEach(function(li) {
        if (li.dataset.uname) inviteUser(li.dataset.uname, li.dataset.uphone, li.dataset.uemail, '', '', '', li.dataset.upref, li.dataset.uacct);
    });
}
function moveLeft() {
    var selected = Array.from(document.querySelectorAll('#eInvitedList li.inv-selected[data-iname]'));
    selected.forEach(function(li) {
        removeInvite(li.dataset.iname);
    });
}
function moveAllLeft() {
    var all = Array.from(document.querySelectorAll('#eInvitedList li[data-iname]'));
    var go = function () { all.forEach(function(li) { removeInvite(li.dataset.iname); }); };
    if (all.length >= 2 && typeof pkConfirm === 'function') {
        pkConfirm('Remove everyone from the invite list?', { danger: true }).then(function (yes) { if (yes) go(); });
    } else go();
}

// ── Drag-and-drop reorder + capacity divider ────────────────────────────────
(function() {
    var ul = document.getElementById('eInvitedList');
    if (!ul) return;
    ul.addEventListener('dragover', function(e) {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        var dragging = ul.querySelector('.inv-dragging');
        if (!dragging) return;
        var afterEl = getDragAfterElement(ul, e.clientY);
        if (afterEl) ul.insertBefore(dragging, afterEl);
        else ul.appendChild(dragging);
    });
    function getDragAfterElement(container, y) {
        var items = Array.from(container.querySelectorAll('li[data-iname]:not(.inv-dragging)'));
        var closest = null, closestOffset = Number.NEGATIVE_INFINITY;
        items.forEach(function(child) {
            var box = child.getBoundingClientRect();
            var offset = y - box.top - box.height / 2;
            if (offset < 0 && offset > closestOffset) { closestOffset = offset; closest = child; }
        });
        return closest;
    }
})();

// Does this row become a saved invite? Registered invitees always do; a
// hand-typed row only once it has a name (matching the !uname guard on save).
function inviteRowCounts(li) {
    if (li.hasAttribute('data-iname')) return true;
    if (!li.classList.contains('custom-row')) return false;
    var n = li.querySelector('.cr-name');
    return !!(n && n.value.trim());
}

function updateDividerLine() {
    var ul = document.getElementById('eInvitedList');
    if (!ul) return;

    // Remove old dividers only (not the LI items themselves)
    ul.querySelectorAll('.inv-capacity-divider, .inv-declined-divider').forEach(function(el) { el.remove(); });
    // Reset declined styling on all items so we can re-sort
    ul.querySelectorAll('.inv-declined-item').forEach(function(li) {
        li.classList.remove('inv-declined-item');
        li.draggable = true;
        li.style.display = '';
    });

    var cap = getPokerCapacity();

    // Separate active (non-declined) from declined. Hand-typed rows are counted
    // alongside registered invitees: they take real seats, so leaving them out
    // meant the cutoff was drawn against a shorter list than the one being
    // saved, and considering only [data-iname] rows silently shuffled every
    // hand-typed guest to the top of the list.
    var allItems = Array.from(ul.querySelectorAll('li[data-iname], li.custom-row'));
    var active = [];
    var declined = [];
    allItems.forEach(function(li) {
        if (li.dataset.irsvp === 'no') declined.push(li);
        else active.push(li);
    });

    // Active rows are deliberately NOT re-appended. They are already in the
    // right relative order, and the declined block below moves declined rows to
    // the end on its own, so touching them changes nothing about the result.
    // It does change one thing that matters: moving a DOM node blurs it, and
    // this function now runs on every keystroke in a name field, so re-appending
    // kicked the caret out after a single letter.

    // Insert capacity divider before the first guest past the cutoff. Counted
    // by the same rule the save uses: every registered invitee, and every
    // hand-typed row that actually has a name (a blank row saves nothing, so it
    // must not push someone onto the waitlist).
    if (cap > 0) {
        var counted = 0, cutoffAt = null;
        for (var i = 0; i < active.length; i++) {
            if (!inviteRowCounts(active[i])) continue;
            counted++;
            if (counted === cap + 1) { cutoffAt = active[i]; break; }
        }
        if (cutoffAt) {
            var divider = document.createElement('li');
            divider.className = 'inv-capacity-divider';
            divider.setAttribute('role', 'presentation');
            divider.textContent = '--- Seat cutoff (' + cap + ' seats) --- waitlist below ---';
            divider.draggable = false;
            ul.insertBefore(divider, cutoffAt);
        }
    }

    // Add declined section at the bottom
    if (declined.length > 0) {
        var decDivider = document.createElement('li');
        decDivider.className = 'inv-declined-divider';
        decDivider.setAttribute('role', 'presentation');
        decDivider.innerHTML = '&blacktriangledown; Declined (' + declined.length + ')';
        decDivider.draggable = false;
        decDivider.onclick = function() { toggleDeclined(); };
        ul.appendChild(decDivider);

        declined.forEach(function(li) {
            li.classList.add('inv-declined-item');
            li.draggable = false;
            ul.appendChild(li);
        });
    }
}

function toggleDeclined() {
    var items = document.querySelectorAll('#eInvitedList .inv-declined-item');
    var allHidden = items.length > 0 && items[0].style.display === 'none';
    items.forEach(function(li) { li.style.display = allHidden ? '' : 'none'; });
    var divider = document.querySelector('.inv-declined-divider');
    if (divider) {
        var count = items.length;
        divider.innerHTML = (allHidden ? '&blacktriangledown;' : '&blacktriangleright;') + ' Declined (' + count + ')';
    }
}

// ── Time picker helpers ──────────────────────────────────────────────────────
function setTimePicker(hhmm) {
    // A new event starts at 7:00 PM, not at the minute the form was opened: a
    // game night is almost never "now", and every new host used to get 2:05 PM.
    if (!hhmm) hhmm = '19:00';
    document.getElementById('eTimeNative').value = hhmm;
}
function getTimePicker() {
    return document.getElementById('eTimeNative').value || '';
}

// Progress overlay shown during the editor's full-page POST (shared pkProgress
// from pk-dialogs.js; the card lives until the navigation completes). Guarded
// so a stale-cached pk-dialogs.js can never block the form submit.
function showSaveSendOverlay(sending) {
    if (typeof pkProgress !== 'function') return;
    pkProgress(sending ? 'Saving & sending invitations…' : 'Saving event…',
               sending ? 'Saving the event and sending invitation emails.' : 'Saving your changes.');
}

// The title is the one thing a save can be missing (the date is prefilled), and
// the browser's own words for it are "Please fill out this field". Say what
// the field is instead; cleared the moment something is typed.
var eTitleEl = document.getElementById('eTitle');
eTitleEl.addEventListener('invalid', function () {
    if (!eTitleEl.value.trim()) eTitleEl.setCustomValidity('Give the event a title first.');
    eTitleEl.setAttribute('aria-invalid', 'true'); eTitleEl.classList.add('is-invalid');
});
eTitleEl.addEventListener('input', function () { eTitleEl.setCustomValidity(''); eTitleEl.removeAttribute('aria-invalid'); eTitleEl.classList.remove('is-invalid'); });

/* ── Unsaved changes ──────────────────────────────────────────────────────
 * A snapshot of the form as it was loaded (or last saved): every field, the
 * invited list in order with each row's role and contact, the typed rows, the
 * colour. Dirty = differs. In edit mode the quiet Save buttons carry a dot;
 * on any event leaving the page, Back and Cancel ask first. Nothing is saved
 * on its own. */
var savedSnap = null, submitting = false;
function snapshot() {
    var form = document.getElementById('editForm');
    if (!form) return '';
    var parts = [];
    new FormData(form).forEach(function (v, k) {
        if (k === 'csrf_token' || k === 'send_after_save' || k === 'after_save' || k.indexOf('invite_') === 0) return;
        parts.push(k + '=' + v);
    });
    var t = document.getElementById('eTimeNative'), d = document.getElementById('eDuration');
    parts.push('time=' + (t ? t.value : '') + ' dur=' + (d ? d.value : ''));
    document.querySelectorAll('#eInvitedList li').forEach(function (li) {
        if (li.hasAttribute('data-iname')) parts.push('inv:' + li.dataset.iname + '|' + li.dataset.irole + '|' + li.dataset.iemail + '|' + li.dataset.iphone);
        else if (li.classList.contains('custom-row')) parts.push('cr:' + ((li.querySelector('.cr-name') || {}).value || '') + '|' + ((li.querySelector('.cr-contact') || {}).value || ''));
    });
    return parts.join('\n');
}
function isDirty() { return savedSnap !== null && snapshot() !== savedSnap; }
function markSaved() { savedSnap = snapshot(); updateDirty(); }
function updateDirty() {
    if (!EDIT_MODE) return;   // a new event is unsaved by nature; the guard still applies
    var dirty = isDirty();
    document.querySelectorAll('[data-save="quiet"]').forEach(function (b) {
        var base = b.textContent.replace(/\s*•\s*$/, '').trim();
        b.textContent = dirty ? base + ' •' : base;
    });
}
document.getElementById('editForm').addEventListener('input', updateDirty);
document.getElementById('editForm').addEventListener('change', updateDirty);
window.addEventListener('beforeunload', function (e) {
    if (submitting || !isDirty()) return;
    e.preventDefault();
    e.returnValue = '';
});
// Back to calendar and Cancel: plain links, held only when there is unsaved work.
function leaveEditor(ev) {
    if (!isDirty()) return;
    ev.preventDefault();
    var a = ev.target.closest('a');
    var href = a ? a.getAttribute('href') : '/calendar.php';
    if (typeof pkConfirm !== 'function') { if (confirm('Leave without saving?')) { submitting = true; location.href = href; } return; }
    pkConfirm('Leave without saving?', { danger: true }).then(function (yes) { if (yes) { submitting = true; location.href = href; } });
}

// Save & design invite: a quiet save that lands on invite_design.php. The
// other save buttons clear the flag, so a design click that validation held
// back does not redirect a later plain save.
function saveThenDesign() {
    document.getElementById('eAfterSave').value = 'design';
    document.getElementById('eSendAfterSave').value = '';
}
document.querySelectorAll('[data-save="quiet"], [data-save="send"]').forEach(function (b) {
    b.addEventListener('click', function () { document.getElementById('eAfterSave').value = ''; });
});

document.getElementById('editForm').addEventListener('submit', function(e) {
    // The one server-side refusal a host can reach from this page, caught
    // here with the field in view instead of after a redirect that forgets
    // what was typed.
    var guests = document.querySelectorAll('#eInvitedList li[data-iname]').length
               + Array.from(document.querySelectorAll('#eInvitedList li.custom-row .cr-name')).filter(function(i){ return i.value.trim() !== ''; }).length;
    if (guests > MAX_INVITEES) {
        e.preventDefault();
        (window.pkAlert || alert)('Too many guests (' + guests + '). The limit is ' + MAX_INVITEES + ' per event.');
        var first = document.querySelector('#eInvitedList li[data-iname] .inv-remove-x, #eInvitedList li.custom-row .cr-name');
        if (first) first.focus();
        return;
    }
    submitting = true;
    // One save at a time: the overlay blocks the mouse but not Enter.
    document.querySelectorAll('[data-save]').forEach(function (b) { b.disabled = true; });
    // Show the saving/sending progress overlay (this fires only after HTML5 validation passes).
    const _sas = document.getElementById('eSendAfterSave');
    showSaveSendOverlay(!!(_sas && _sas.value === '1'));

    // Sync time picker → hidden input
    const st = getTimePicker();
    document.getElementById('eStartTime').value = st;

    // Calculate end_time from start_time + duration
    const dur = parseFloat(document.getElementById('eDuration').value) || 0;
    if (st && dur > 0) {
        const [h, m] = st.split(':').map(Number);
        const total  = h * 60 + m + Math.round(dur * 60);
        const eh = Math.floor(total / 60) % 24;
        const em = total % 60;
        document.getElementById('eEndTime').value = String(eh).padStart(2,'0') + ':' + String(em).padStart(2,'0');
    } else {
        document.getElementById('eEndTime').value = '';
    }

    // Build hidden invite inputs from both panes
    const container = document.getElementById('eInviteData');
    container.innerHTML = '';
    function addHidden(name, val) {
        const inp = document.createElement('input');
        inp.type = 'hidden'; inp.name = name; inp.value = val;
        container.appendChild(inp);
    }
    // Order in the DOM is priority order, which with a capacity cap decides who
    // is in and who is waitlisted. This walks BOTH kinds of row in one pass, in
    // document order. It used to be two passes — registered invitees, then
    // host-typed rows — so a hand-typed guest dropped to the end of the list on
    // save no matter where the host had placed them.
    var sortIdx = 0;
    document.querySelectorAll('#eInvitedList li').forEach(li => {
        if (li.hasAttribute('data-iname')) {
            sortIdx++;
            addHidden('invite_username[]',   li.dataset.iname);
            addHidden('invite_phone[]',      li.dataset.iphone);
            addHidden('invite_email[]',      li.dataset.iemail);
            addHidden('invite_rsvp[]',       li.dataset.irsvp);
            addHidden('invite_role[]',       li.dataset.irole || 'invitee');
            addHidden('invite_sort_order[]', sortIdx);
            return;
        }
        if (!li.classList.contains('custom-row')) return;   // dividers etc.
        // Host-typed invitee (not a registered user). Single contact field:
        // auto-detect email (contains '@') vs phone (everything else).
        const uname   = li.querySelector('.cr-name').value.trim();
        const contact = (li.querySelector('.cr-contact') || {value:''}).value.trim();
        if (!uname) return;
        let email = '', phone = '';
        if (contact) {
            if (contact.indexOf('@') !== -1) email = contact;
            else phone = contact;
        }
        sortIdx++;
        addHidden('invite_username[]',   uname);
        addHidden('invite_phone[]',      phone);
        addHidden('invite_email[]',      email);
        addHidden('invite_rsvp[]',       '');
        addHidden('invite_role[]',       'invitee');
        addHidden('invite_sort_order[]', sortIdx);
    });

    // Hold the actual navigation back a beat so the progress bar is visible.
    // form.submit() does NOT re-fire this 'submit' handler, so there's no loop.
    e.preventDefault();
    const _form = this;
    setTimeout(function() { _form.submit(); }, 1300);
});

function togglePokerFields() {
    var show = document.getElementById('eIsPoker').checked;
    document.getElementById('ePokerFields').style.display = show ? '' : 'none';
    var pr = document.getElementById('ePokerRow'); if (pr) pr.classList.toggle('is-off', !show);   // the phone card's folded corners
    // Max-guests cap applies to non-poker events (poker capacity = seats × tables).
    // The waitlist toggle shows for poker always, or for non-poker once a cap is set.
    var mg = document.getElementById('eMaxGuests');
    var mgVal = mg ? parseInt(mg.value, 10) || 0 : 0;
    if (mg) document.getElementById('eMaxGuestsLabel').style.display = show ? 'none' : '';
    document.getElementById('eWaitlistLabel').style.display = (show || mgVal > 0) ? '' : 'none';
    if (show) updateCapacityLine();
    else updateDividerLine(); // clear divider when poker is off
    // Online play is a tournament thing. A disabled select is not submitted,
    // and the saver clears the column for a cash game whether or not it was.
    var oa = document.getElementById('eOnlineApp');
    if (oa) {
        var gt = document.getElementById('ePokerGameType');
        var dis = !!(gt && gt.value === 'cash');
        if (oa.disabled !== dis) oa.disabled = dis;   // assigned only on a change: a select is touchy about its own properties mid-event
    }
    toggleOnlineGameWrap();
    updateGuestOptsBadge(); // runs post-populate on edits, keeps the count honest
}

// The game and betting go with an online table only: shown when Played is
// an app, hidden in person or for a cash game. The saver reads them only
// with an app id anyway, so hiding is for the eye, not the data.
function toggleOnlineGameWrap() {
    var oa = document.getElementById('eOnlineApp'), gw = document.getElementById('eOnlineGameWrap');
    if (!gw) return;
    var on = !!(oa && !oa.disabled && oa.value !== '0');
    if ((gw.style.display !== 'none') !== on) gw.style.display = on ? 'inline-flex' : 'none';
}

function toggleReminderFields() {
    var el = document.getElementById('eRemindersEnabled');
    var bar = document.getElementById('eReminderFields');
    if (!el || !bar) return;
    bar.style.display = el.checked ? '' : 'none';
    var rr = document.getElementById('eRemRow'); if (rr) rr.classList.toggle('is-off', !el.checked);
}

// Show this event's reminders (a list of minutes) as rows; null keeps the
// site default the panel was rendered with. pk-reminders.js builds the rows
// and may be called here before DOMContentLoaded.
function applyReminderOffsets(offsets) {
    var list = document.getElementById('eRemList');
    if (list && window.pkReminders) { if (offsets !== null) pkReminders.set(list, offsets); else pkReminders.init(list); }
    updateRemSummary();
}

// Reminder dropdown: button shows a summary of the checked presets.
function toggleRemDD(e) {
    if (e) e.stopPropagation();
    setDD('eRemDD', document.getElementById('eRemDD').classList.toggle('open'));
}
// One place that keeps the button's aria-expanded in step with the panel.
function setDD(id, open) {
    var dd = document.getElementById(id); if (!dd) return;
    dd.classList.toggle('open', !!open);
    var btn = dd.querySelector('.rem-dd-btn'); if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
}

// Guest-options dropdown: badge shows how many options are active.
function toggleGuestOptsDD(e) {
    if (e) e.stopPropagation();
    setDD('eGuestOptsDD', document.getElementById('eGuestOptsDD').classList.toggle('open'));
}
// Guest list picker: the hint under the title says what the choice does.
var GUEST_LIST_HINTS = {
    guests: 'Guests see who else is coming once they sign in',
    hidden: "Guests can't see who else is coming",
    'public': 'Anyone with an invite link sees first names and answers, no sign-in needed'
};
function guestListChanged() {
    var sel = document.getElementById('eGuestList');
    var hint = document.getElementById('eGuestListHint');
    if (sel && hint) hint.textContent = GUEST_LIST_HINTS[sel.value] || GUEST_LIST_HINTS.guests;
    updateGuestOptsBadge();
}
function updateGuestOptsBadge() {
    var n = 0;
    ['eWaitlistEnabled', 'eRequiresApproval'].forEach(function(id) {
        var el = document.getElementById(id);
        if (el && el.checked) n++;
    });
    var gl = document.getElementById('eGuestList');
    if (gl && gl.value !== 'guests') n++;
    var mg = document.getElementById('eMaxGuests');
    if (mg && (parseInt(mg.value, 10) || 0) > 0) n++;
    var badge = document.getElementById('eGuestOptsBadge');
    if (badge) {
        badge.textContent = n;
        badge.style.display = n > 0 ? '' : 'none';
    }
}
// The button reads the rows back: "2 days, 12 hr", or "None".
function updateRemSummary() {
    var list = document.getElementById('eRemList');
    var text = (list && window.pkReminders) ? pkReminders.summary(pkReminders.get(list)) : 'None';
    document.getElementById('eRemSummary').textContent = text;
}
// An added or removed row fires no form change, so the summary and the
// unsaved-changes marker follow the list's own event.
(function () {
    var list = document.getElementById('eRemList'); if (!list) return;
    list.addEventListener('pk-rem-change', function () {
        updateRemSummary();
        if (typeof updateDirty === 'function') updateDirty();
    });
})();
document.addEventListener('click', function(e) {
    ['eRemDD', 'eGuestOptsDD'].forEach(function(id) {
        var dd = document.getElementById(id);
        if (dd && dd.classList.contains('open') && !dd.contains(e.target)) setDD(id, false);
    });
});
// Escape closes a dropdown and puts focus back on its button; focus leaving
// the dropdown closes it too, so a Tab past it never leaves a panel hanging.
['eRemDD', 'eGuestOptsDD'].forEach(function (id) {
    var dd = document.getElementById(id); if (!dd) return;
    dd.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || !dd.classList.contains('open')) return;
        e.preventDefault(); e.stopPropagation();
        setDD(id, false);
        var btn = dd.querySelector('.rem-dd-btn'); if (btn) btn.focus();
    });
    dd.addEventListener('focusout', function (e) {
        if (e.relatedTarget && dd.contains(e.relatedTarget)) return;
        if (dd.classList.contains('open')) setDD(id, false);
    });
});
document.addEventListener('DOMContentLoaded', function() { updateRemSummary(); updateGuestOptsBadge(); });
function toggleDesc() {
    var wrap = document.getElementById('eDescWrap');
    var tog  = document.getElementById('eDescToggle');
    if (wrap.style.display === 'none') {
        wrap.style.display = '';
        tog.setAttribute('aria-expanded', 'true');
        tog.textContent = '- Hide description';
        document.getElementById('eDesc').focus();
    } else {
        wrap.style.display = 'none';
        tog.setAttribute('aria-expanded', 'false');
        tog.textContent = '+ Description';
    }
}
function updateCapacityLine() {
    var tables = parseInt(document.getElementById('ePokerTables').value, 10) || 1;
    var seats  = parseInt(document.getElementById('ePokerSeats').value, 10) || 8;
    var cap    = tables * seats;
    document.getElementById('eCapacityHint').textContent = 'Capacity: ' + cap + ' seat' + (cap !== 1 ? 's' : '');
    if (typeof updateDividerLine === 'function') updateDividerLine();
}
function getPokerCapacity() {
    if (!document.getElementById('eIsPoker').checked) return 0;
    if (!document.getElementById('eWaitlistEnabled').checked) return 0;
    var tables = parseInt(document.getElementById('ePokerTables').value, 10) || 1;
    var seats  = parseInt(document.getElementById('ePokerSeats').value, 10) || 8;
    return tables * seats;
}

function onLeagueChange() {
    var lgSel  = document.getElementById('eLeagueId');
    var visSel = document.getElementById('eVisibility');
    var lgOpt  = document.getElementById('eVisLeagueOpt');
    if (!lgSel || !visSel || !lgOpt) return;
    var hasLeague = lgSel.value && lgSel.value !== '0';
    lgOpt.disabled = !hasLeague;
    if (hasLeague) {
        // If a league is picked, default visibility to league members only (matches the league's default)
        var opt = lgSel.options[lgSel.selectedIndex];
        var defVis = opt ? (opt.getAttribute('data-default-visibility') || 'league') : 'league';
        visSel.value = defVis;
    } else {
        // No league selected — fall back to invitees_only if the current selection requires a league
        if (visSel.value === 'league') visSel.value = 'invitees_only';
    }
    // Scope the invite picker to the newly-selected league (or personal network when 0).
    if (typeof refreshUserList === 'function') refreshUserList();
    // Re-fetch remembered poker defaults scoped to the new league (new events only).
    if (_isNewEventOpen) loadPokerDefaultsIntoEditor();
}

var _isNewEventOpen = false;

// Fetch the caller's last-used poker session defaults (scoped to the currently-selected league)
// and populate the editor's poker fields. Only used when creating a NEW event.
function loadPokerDefaultsIntoEditor() {
    var lgSel = document.getElementById('eLeagueId');
    var leagueId = (lgSel && lgSel.value && lgSel.value !== '0') ? parseInt(lgSel.value, 10) : 0;
    var qs = leagueId ? '?league_id=' + leagueId : '';
    fetch('/checkin_dl.php?action=get_session_defaults' + qs)
        .then(function(r) { return r.json(); })
        .then(function(j) {
            if (!j.ok || !j.defaults) return;
            var d = j.defaults;
            var gt = document.getElementById('ePokerGameType'); if (gt) gt.value = d.game_type || 'tournament';
            var by = document.getElementById('ePokerBuyin');    if (by) by.value = Math.round((d.buyin_amount || 2000) / 100);
            var tb = document.getElementById('ePokerTables');   if (tb) tb.value = d.num_tables || 1;
            var st = document.getElementById('ePokerSeats');    if (st) st.value = d.seats_per_table || 8;
            if (typeof updateCapacityLine === 'function') updateCapacityLine();
        });
}

<?php if ($isAdmin && $event && !$isCopy): ?>
function regenWalkinFromEdit() {
    if (typeof pkConfirm === 'function' && !window._regenConfirmed) {
        pkConfirm('Make a new walk-up link? The old one stops working.', { danger: true }).then(function (yes) {
            if (!yes) return;
            window._regenConfirmed = true; regenWalkinFromEdit(); window._regenConfirmed = false;
        });
        return;
    }
    var btn = document.getElementById('eRegenWalkinBtn');
    btn.textContent = 'Regenerating…';
    btn.disabled = true;
    var fd = new FormData();
    fd.append('action', 'regenerate_walkin_token');
    fd.append('csrf_token', CSRF);
    fd.append('event_id', EVENT.id);
    fetch('/calendar.php', { method: 'POST', body: fd,
        headers: { 'X-Requested-With': 'XMLHttpRequest' } })
    .then(function(r) { return r.json(); })
    .then(function(j) {
        if (j.ok && j.walkin_token) {
            btn.textContent = 'Link regenerated!';
        } else {
            btn.textContent = 'Failed — try again';
        }
        setTimeout(function() { btn.textContent = 'Regenerate walk-up link'; btn.disabled = false; }, 2500);
    })
    .catch(function() {
        btn.textContent = 'Failed — try again';
        setTimeout(function() { btn.textContent = 'Regenerate walk-up link'; btn.disabled = false; }, 2500);
    });
}
<?php endif; ?>

// ── Initialize the editor (page equivalent of openEditModal) ─────────────────
(function initEditor() {
    var ev = EVENT;
    document.getElementById('eTitle').value     = ev ? (ev.title || '') : '';
    document.getElementById('eStartDate').value = ev ? (ev.start_date_input || ev.start_date)
                                                     : (PREFILL_DATE || new Date().toLocaleDateString('en-CA'));
    setTimePicker(ev ? (ev.start_time_input || ev.start_time || '') : '');
    document.getElementById('eVenue').value     = ev ? (ev.venue_name || '') : '';
    document.getElementById('eLocation').value  = ev ? (ev.location || '') : '';
    document.getElementById('eDesc').value      = ev ? (ev.description || '') : '';
    var hasDesc = ev && ev.description && ev.description.trim() !== '';
    document.getElementById('eDescWrap').style.display = hasDesc ? '' : 'none';
    document.getElementById('eDescToggle').textContent = hasDesc ? '- Hide description' : '+ Description';
    document.getElementById('eIsPoker').checked = ev ? !!parseInt(ev.is_poker) : LAST_POKER_DEFAULT;
    document.getElementById('eRequiresApproval').checked = ev ? !!parseInt(ev.requires_approval) : false;
    document.getElementById('eGuestList').value = !ev ? 'guests'
        : (parseInt(ev.hide_guest_list) ? 'hidden' : (parseInt(ev.guest_list_public) ? 'public' : 'guests'));
    guestListChanged();
    // Pre-fill poker session fields
    var ps = EVENT_POKER;
    document.getElementById('ePokerGameType').value = ps ? ps.game_type : 'tournament';
    document.getElementById('ePokerBuyin').value    = ps ? Math.round(parseInt(ps.buyin_amount,10)/100) : '20';
    document.getElementById('ePokerTables').value   = ps ? ps.num_tables : '1';
    document.getElementById('ePokerSeats').value    = ps ? ps.seats_per_table : '8';
    var oaSel = document.getElementById('eOnlineApp');
    if (oaSel) oaSel.value = (ev && ev.online_app_id) ? String(ev.online_app_id) : '0';
    // The pick, or Hold'em no-limit: what an event with none plays.
    var ogSel = document.getElementById('eOnlineGame'), olSel = document.getElementById('eOnlineLimit');
    if (ogSel) ogSel.value = (ev && ev.online_game)  ? String(ev.online_game)  : 'holdem';
    if (olSel) olSel.value = (ev && ev.online_limit) ? String(ev.online_limit) : 'no';
    document.getElementById('eRsvpDeadline').value  = (ev && ev.rsvp_deadline_hours) ? String(ev.rsvp_deadline_hours) : '';
    document.getElementById('eWaitlistEnabled').checked = ev ? !!(parseInt(ev.waitlist_enabled) || ev.waitlist_enabled === null) : false;
    document.getElementById('eMaxGuests').value = (ev && ev.max_guests) ? ev.max_guests : '';
    togglePokerFields();

    // Reminder config: on for new events; for edits, respect the stored toggle.
    var remEnabled = ev ? (parseInt(ev.reminders_enabled ?? 1) === 1) : true;
    document.getElementById('eRemindersEnabled').checked = remEnabled;
    // Always applied here, so the rows (and their hidden inputs) exist before
    // markSaved() takes the unsaved-changes baseline below; null = the site
    // default the panel was rendered with.
    var remList = null;
    if (ev && ev.reminder_offsets) {
        try {
            var parsed = JSON.parse(ev.reminder_offsets);
            if (Array.isArray(parsed)) remList = parsed;
        } catch (e) { /* leave defaults */ }
    }
    applyReminderOffsets(remList);
    toggleReminderFields();
    // Flag for onLeagueChange so it knows this is a fresh-event open (not an existing session)
    _isNewEventOpen = !ev;
    // League + visibility
    var lgSel  = document.getElementById('eLeagueId');
    var visSel = document.getElementById('eVisibility');
    if (lgSel && visSel) {
        lgSel.value  = (ev && ev.league_id)  ? String(ev.league_id)  : '0';
        visSel.value = (ev && ev.visibility) ? ev.visibility         : 'invitees_only';
        onLeagueChange();
        if (ev && ev.visibility) visSel.value = ev.visibility;
    }

    // Pre-fill duration from start_time/end_time diff (viewer-tz inputs).
    const dur = document.getElementById('eDuration');
    const _st_in = ev ? (ev.start_time_input || ev.start_time) : '';
    const _et_in = ev ? (ev.end_time_input   || ev.end_time)   : '';
    if (ev && _st_in && _et_in) {
        const [sh, sm] = _st_in.split(':').map(Number);
        const [eh, em] = _et_in.split(':').map(Number);
        const diff = (eh * 60 + em) - (sh * 60 + sm);
        dur.value = diff > 0 ? (diff / 60) : '';
    } else {
        dur.value = '';
    }

    selectColor((ev && ev.color) ? ev.color : 'var(--fg-2563eb, #2563eb)');

    // Build panes: invited list from server rows, all-users list (admin preload or async).
    buildAllUsersList();
    document.getElementById('eInvitedList').innerHTML = '';
    EVENT_INVITES.forEach(function(inv) {
        inviteUser(inv.username, inv.phone || '', inv.email || '', inv.rsvp || '', inv.event_role || 'invitee', inv.approval_status || 'approved', inv.pref || '',
            +inv.acct ? ('1' + (+inv.acct_email ? 'e' : '') + (+inv.acct_phone ? 'p' : '')) : '', +inv.stop ? '1' : '');
    });
    syncInviteState();
    filterAllUsers('');
    updateDividerLine();
    markSaved();   // the baseline the unsaved-changes guard compares against
    // Fetch the scoped contact list for the current league selection.
    refreshUserList();
    document.getElementById('eTitle').focus();
})();
</script>
<script nonce="<?= csp_nonce() ?>">
function capacityChanged()   { updateCapacityLine(); updateGuestOptsBadge(); }
function pokerFieldsChanged(){ togglePokerFields();  updateGuestOptsBadge(); }
// Played changed: only the game pair follows it, and a tick later, so the
// select has finished its own change before anything near it moves.
// Nothing else on the form depends on Played, and running the whole poker
// bar's refresh from a select's own change handler is the kind of thing
// that wedges a native dropdown.
function onlineAppChanged()  { setTimeout(toggleOnlineGameWrap, 0); }
// A game brings its usual betting with it; the host may then pick another.
function onlineGameChanged() {
    var g = document.getElementById('eOnlineGame'), l = document.getElementById('eOnlineLimit');
    if (!g || !l) return;
    var o = g.options[g.selectedIndex];
    if (o && o.dataset && o.dataset.limit) l.value = o.dataset.limit;
}
</script>
</body>
</html>
