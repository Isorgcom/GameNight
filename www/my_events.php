<?php
require_once __DIR__ . '/auth.php';

$current   = require_login();
$db        = get_db();

// Handle range changes from inline selects
$allowed_past = [7,14,30,60,90,180,365];
// A POST with the page's token (v1.39.0): as a GET link, any other page could
// change the setting by embedding the address.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['past_days'])) {
    if (csrf_verify() && in_array((int)$_POST['past_days'], $allowed_past)) {
        $db->prepare('UPDATE users SET my_events_past_days = ? WHERE id = ?')->execute([(int)$_POST['past_days'], $current['id']]);
    }
    header('Location: /my_events.php');
    exit;
}

$site_name = get_setting('site_name', 'Game Night');
// Event start/end times are stored as wall-clock in site tz. $local_tz is used for
// upcoming/past splits and sort order (must stay site-anchored so all viewers
// classify the same event identically). $viewer_tz is used for display only.
$local_tz  = new DateTimeZone(get_setting('timezone', 'UTC'));
$viewer_tz = new DateTimeZone(display_timezone());
$now       = new DateTime('now', $local_tz);
$past_days   = (int)($current['my_events_past_days'] ?? 30);
$cutoff_past = (clone $now)->modify("-{$past_days} days")->format('Y-m-d');

// All events the user is invited to, created, co-hosts (playing or not), or
// can see via league membership.
$stmt = $db->prepare("
    SELECT e.id, e.title, e.description, e.start_date, e.end_date,
           e.start_time, e.end_time, e.color, e.created_by, e.is_poker,
           e.league_id, e.visibility, e.cancelled_at,
           l.name AS league_name,
           ei.rsvp, ei.approval_status, ei.id AS invite_id,
           CASE WHEN e.created_by = :uid THEN 1 ELSE 0 END AS is_creator,
           CASE WHEN ei.event_role = 'manager'
                  OR EXISTS (SELECT 1 FROM event_cohosts ec WHERE ec.event_id = e.id AND ec.user_id = :uid5)
                THEN 1 ELSE 0 END AS is_cohost
    FROM events e
    LEFT JOIN leagues l ON l.id = e.league_id
    LEFT JOIN event_invites ei ON ei.event_id = e.id AND ei.user_id = :uid4 AND COALESCE(ei.approval_status, 'approved') <> 'held'
    WHERE e.created_by = :uid2
       OR ei.id IS NOT NULL
       OR EXISTS (SELECT 1 FROM event_cohosts ec2 WHERE ec2.event_id = e.id AND ec2.user_id = :uid6)
       OR (e.visibility = 'league' AND e.league_id IN (SELECT league_id FROM league_members WHERE user_id = :uid3))
    GROUP BY e.id
    ORDER BY e.start_date ASC, e.start_time ASC
");
$stmt->execute([':uid' => $current['id'], ':uid4' => $current['id'], ':uid2' => $current['id'], ':uid3' => $current['id'], ':uid5' => $current['id'], ':uid6' => $current['id']]);
$all_events = $stmt->fetchAll();

// Precompute manage rights so the Manage Game button shows for creators, admins,
// explicit per-event managers, AND league owners/managers (not just creators).
$isAdmin = ($current['role'] ?? '') === 'admin';
$manageable = [];
foreach ($all_events as $__ev) {
    if (can_manage_event($db, (int)$__ev['id'], (int)$current['id'], $isAdmin, 'any')) {
        $manageable[(int)$__ev['id']] = true;
    }
}

// Split into upcoming and past using full datetime (end_time > start_time > end of day)
$upcoming = [];
$past     = [];
foreach ($all_events as $ev) {
    $ev_end_time = $ev['end_time'] ?: $ev['start_time'] ?: '23:59';
    $ev_end_date = $ev['end_date'] ?: $ev['start_date'];
    $ev_end = new DateTime($ev_end_date . ' ' . $ev_end_time, $local_tz);
    // No end time: assume a running game night lasts 4 hours so it stays in
    // Upcoming while it's plausibly still going (mirrors league.php).
    if (empty($ev['end_time']) && !empty($ev['start_time'])) $ev_end->modify('+4 hours');
    if ($ev_end >= $now) {
        $upcoming[] = $ev;
    } else {
        if ($ev['start_date'] >= $cutoff_past) {
            $past[] = $ev;
        }
    }
}
// Past events: most recent event date first
usort($past, function($a, $b) use ($local_tz) {
    $da = new DateTime($a['start_date'] . ' ' . ($a['start_time'] ?? '00:00'), $local_tz);
    $db_dt = new DateTime($b['start_date'] . ' ' . ($b['start_time'] ?? '00:00'), $local_tz);
    return $db_dt <=> $da;
});

$token = csrf_token();

function fmt_date(string $date, ?string $time, DateTimeZone $site_tz, ?DateTimeZone $viewer_tz = null): string {
    $dt = new DateTime($date . ($time ? ' ' . $time : ''), $site_tz);
    if ($viewer_tz) $dt->setTimezone($viewer_tz);
    return $dt->format('D, M j, Y') . ($time ? ' &middot; ' . $dt->format('g:i A') : '');
}

function rsvp_badge(?string $rsvp, ?string $approval_status = 'approved'): string {
    if ($approval_status === 'waitlisted') {
        return '<span class="me-badge" style="background:var(--bg-eff6ff, #eff6ff);color:var(--fg-1e40af, #1e40af);border:1px solid var(--bd-93c5fd, #93c5fd);border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600">Waitlisted</span>';
    }
    if ($approval_status === 'pending') {
        return '<span class="me-badge" style="background:var(--bg-fefce8, #fefce8);color:var(--fg-854d0e, #854d0e);border:1px solid var(--bd-fde68a, #fde68a);border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600">⏳ Awaiting approval</span>';
    }
    if ($rsvp === 'yes')   return '<span class="me-badge" style="background:var(--bg-dcfce7, #dcfce7);color:var(--fg-166534, #166534);border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600">Yes</span>';
    if ($rsvp === 'no')    return '<span class="me-badge" style="background:var(--bg-fee2e2, #fee2e2);color:var(--fg-991b1b, #991b1b);border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600">No</span>';
    if ($rsvp === 'maybe') return '<span class="me-badge" style="background:var(--bg-fef9c3, #fef9c3);color:var(--fg-854d0e, #854d0e);border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600">Maybe</span>';
    return '<span class="me-badge" style="background:var(--bg-f1f5f9, #f1f5f9);color:var(--fg-475569, #475569);border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600">No response</span>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Events — <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        @media (max-width: 1024px) {
            .me-view-btn { min-height:44px !important;font-size:.9rem !important;padding:.5rem .85rem !important;display:inline-flex;align-items:center; }
            .me-badge { padding:.2rem .6rem !important;font-size:.8rem !important; }
        }
        .ev-league-tag {
            display: inline-block;
            font-size: .7rem;
            font-weight: 600;
            padding: .1rem .5rem;
            border-radius: 999px;
            background: var(--bg-dbeafe, #dbeafe);
            color: var(--fg-1e40af, #1e40af);
            border: 1px solid var(--bd-93c5fd, #93c5fd);
            text-decoration: none;
            line-height: 1.3;
        }
        .ev-league-tag:hover { background: var(--bg-bfdbfe, #bfdbfe); color: var(--fg-1e3a8a, #1e3a8a); text-decoration: none; }
    </style>
</head>
<body>

<?php $nav_active = 'my-events'; require __DIR__ . '/_nav.php'; ?>

<div role="main" style="max-width:760px;margin:2rem auto;padding:0 1rem">

    <div style="display:flex;align-items:center;flex-wrap:wrap;gap:.75rem;margin-bottom:1.75rem">
        <h2 style="font-size:1.4rem;font-weight:700;color:var(--fg-1e293b, #1e293b);margin:0">My Events</h2>
        <a href="/event_edit.php" style="margin-left:auto;display:inline-flex;align-items:center;gap:.3rem;padding:.4rem .75rem;background:#2563eb;color:#fff;border-radius:6px;text-decoration:none;font-size:.85rem;font-weight:600">
            <span style="font-size:1.1rem;line-height:1">&#43;</span> Add Event
        </a>
        <div style="display:flex;align-items:center;gap:.5rem;font-size:.8rem;color:var(--fg-64748b, #64748b)">
            <label>Past:
                <select data-act-change="goMyEventsPastDays" data-change-a1="@value" style="padding:.2rem .4rem;border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:5px;font-size:.8rem;background:var(--bg-ffffff, #ffffff)">
                    <?php foreach ([7=>'7d',14=>'14d',30=>'30d',60=>'60d',90=>'90d',180=>'6mo',365=>'1yr'] as $v=>$l): ?>
                    <option value="<?= $v ?>"<?= $past_days === $v ? ' selected' : '' ?>><?= $l ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
    </div>

    <!-- Upcoming -->
    <h3 style="font-size:.8rem;font-weight:600;color:var(--fg-64748b, #64748b);text-transform:uppercase;letter-spacing:.07em;margin-bottom:.75rem">
        Upcoming &mdash; <?= count($upcoming) ?>
    </h3>

    <?php if (empty($upcoming)): ?>
    <div style="background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:10px;padding:1.5rem;text-align:center;color:var(--fg-64748b, #64748b);margin-bottom:2rem">
        No upcoming events.
    </div>
    <?php else: ?>
    <div style="display:flex;flex-direction:column;gap:.75rem;margin-bottom:2rem">
        <?php foreach ($upcoming as $ev): ?>
        <?php
            $month_str = substr($ev['start_date'], 0, 7);
            $cal_url   = '/calendar.php?m=' . urlencode($month_str) . '&open=' . $ev['id'] . '&date=' . urlencode($ev['start_date']);
        ?>
        <div style="background:var(--bg-ffffff, #ffffff);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:10px;padding:1rem 1.25rem;display:flex;align-items:flex-start;gap:1rem;border-left:4px solid <?= htmlspecialchars($ev['color']) ?>">
            <div style="flex:1;min-width:0">
                <div style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;margin-bottom:.25rem">
                    <a href="<?= htmlspecialchars($cal_url) ?>"
                       style="font-weight:600;color:var(--fg-1e293b, #1e293b);text-decoration:none;font-size:1rem;line-height:1.3">
                        <?= htmlspecialchars($ev['title']) ?>
                    </a>
                    <?php /* A co-host who is not playing has no answer to show. */ ?>
                    <?php if (!empty($ev['invite_id']) || empty($ev['is_cohost'])): ?><?= rsvp_badge($ev['rsvp'], $ev['approval_status'] ?? 'approved') ?><?php endif; ?>
                    <?php if (!empty($ev['cancelled_at'])): ?><span class="pk-cancelled-tag">Cancelled</span><?php endif; ?>
                    <?php if (!empty($ev['league_name'])): ?>
                    <a class="ev-league-tag" href="/league.php?id=<?= (int)$ev['league_id'] ?>" title="<?= htmlspecialchars($ev['league_name']) ?>">
                        <?= htmlspecialchars($ev['league_name']) ?>
                    </a>
                    <?php endif; ?>
                    <?php if ($ev['is_creator']): ?>
                    <span class="me-badge" style="background:var(--bg-ede9fe, #ede9fe);color:var(--fg-5b21b6, #5b21b6);border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600">Organizer</span>
                    <?php elseif (!empty($ev['is_cohost'])): ?>
                    <span class="me-badge me-cohost" style="background:var(--bg-ede9fe, #ede9fe);color:var(--fg-5b21b6, #5b21b6);border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600">Co-host</span>
                    <?php endif; ?>
                    <?php if (!empty($ev['is_poker']) && !empty($manageable[(int)$ev['id']]) && empty($ev['cancelled_at'])): ?>
                    <a href="/checkin.php?event_id=<?= $ev['id'] ?>" class="me-badge" style="background:#059669;color:#fff;border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600;text-decoration:none">Manage Game</a>
                    <?php endif; ?>
                    <?php if (!empty($manageable[(int)$ev['id']]) && empty($ev['cancelled_at'])): ?>
                    <a href="/event_edit.php?id=<?= (int)$ev['id'] ?>&m=<?= urlencode($month_str) ?>" class="me-badge" style="background:#2563eb;color:#fff;border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600;text-decoration:none">Edit</a>
                    <?php endif; ?>
                </div>
                <div style="font-size:.85rem;color:var(--fg-64748b, #64748b)">
                    <?= fmt_date($ev['start_date'], $ev['start_time'], $local_tz, $viewer_tz) ?>
                    <?php if ($ev['end_date'] && $ev['end_date'] !== $ev['start_date']): ?>
                    &ndash; <?= fmt_date($ev['end_date'], $ev['end_time'], $local_tz, $viewer_tz) ?>
                    <?php elseif ($ev['end_time']): ?>
                    &ndash; <?= (new DateTime($ev['start_date'] . ' ' . $ev['end_time'], $local_tz))->setTimezone($viewer_tz)->format('g:i A') ?>
                    <?php endif; ?>
                </div>
                <?php if (!empty($ev['description'])): ?>
                <div style="font-size:.825rem;color:var(--fg-64748b, #64748b);margin-top:.3rem;white-space:pre-wrap;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical">
                    <?= htmlspecialchars($ev['description']) ?>
                </div>
                <?php endif; ?>
            </div>
            <a href="<?= htmlspecialchars($cal_url) ?>"
               class="me-view-btn" style="flex-shrink:0;font-size:.8rem;color:var(--fg-2563eb, #2563eb);text-decoration:none;white-space:nowrap;padding:.3rem .7rem;border:1px solid var(--bd-bfdbfe, #bfdbfe);border-radius:6px">
                View
            </a>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Past -->
    <details>
        <summary class="me-past-toggle">
            <span style="display:inline-block;transition:transform .15s" class="me-past-caret">&#9656;</span>
            <span style="font-size:.8rem;font-weight:700;color:var(--fg-475569, #475569);text-transform:uppercase;letter-spacing:.07em">Past &mdash; <?= count($past) ?></span>
            <span class="me-past-hint me-hint-show">Show</span>
            <span class="me-past-hint me-hint-hide">Hide</span>
        </summary>

    <?php if (empty($past)): ?>
    <div style="background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:10px;padding:1.5rem;text-align:center;color:var(--fg-64748b, #64748b)">
        No past events.
    </div>
    <?php else: ?>
    <div style="display:flex;flex-direction:column;gap:.75rem">
        <?php foreach ($past as $ev): ?>
        <?php
            $month_str = substr($ev['start_date'], 0, 7);
            $cal_url   = '/calendar.php?m=' . urlencode($month_str) . '&open=' . $ev['id'] . '&date=' . urlencode($ev['start_date']);
        ?>
        <div style="background:var(--bg-f8fafc, #f8fafc);border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:10px;padding:1rem 1.25rem;display:flex;align-items:flex-start;gap:1rem;border-left:4px solid var(--bd-cbd5e1, #cbd5e1);opacity:.8">
            <div style="flex:1;min-width:0">
                <div style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;margin-bottom:.25rem">
                    <a href="<?= htmlspecialchars($cal_url) ?>"
                       style="font-weight:600;color:var(--fg-475569, #475569);text-decoration:none;font-size:1rem;line-height:1.3">
                        <?= htmlspecialchars($ev['title']) ?>
                    </a>
                    <?php /* A co-host who is not playing has no answer to show. */ ?>
                    <?php if (!empty($ev['invite_id']) || empty($ev['is_cohost'])): ?><?= rsvp_badge($ev['rsvp'], $ev['approval_status'] ?? 'approved') ?><?php endif; ?>
                    <?php if (!empty($ev['cancelled_at'])): ?><span class="pk-cancelled-tag">Cancelled</span><?php endif; ?>
                    <?php if (!empty($ev['league_name'])): ?>
                    <a class="ev-league-tag" href="/league.php?id=<?= (int)$ev['league_id'] ?>" title="<?= htmlspecialchars($ev['league_name']) ?>">
                        <?= htmlspecialchars($ev['league_name']) ?>
                    </a>
                    <?php endif; ?>
                    <?php if ($ev['is_creator']): ?>
                    <span style="background:var(--bg-f3f4f6, #f3f4f6);color:var(--fg-6b7280, #6b7280);border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600">Organizer</span>
                    <?php elseif (!empty($ev['is_cohost'])): ?>
                    <span style="background:var(--bg-f3f4f6, #f3f4f6);color:var(--fg-6b7280, #6b7280);border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600">Co-host</span>
                    <?php endif; ?>
                    <?php if (!empty($ev['is_poker']) && !empty($manageable[(int)$ev['id']]) && empty($ev['cancelled_at'])): ?>
                    <a href="/checkin.php?event_id=<?= $ev['id'] ?>" style="background:#059669;color:#fff;border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600;text-decoration:none">Manage Game</a>
                    <?php endif; ?>
                    <?php if (!empty($manageable[(int)$ev['id']]) && empty($ev['cancelled_at'])): ?>
                    <a href="/event_edit.php?id=<?= (int)$ev['id'] ?>&m=<?= urlencode($month_str) ?>" style="background:#2563eb;color:#fff;border-radius:4px;padding:.1rem .5rem;font-size:.75rem;font-weight:600;text-decoration:none">Edit</a>
                    <?php endif; ?>
                </div>
                <div style="font-size:.85rem;color:var(--fg-64748b, #64748b)">
                    <?= fmt_date($ev['start_date'], $ev['start_time'], $local_tz, $viewer_tz) ?>
                </div>
            </div>
            <a href="<?= htmlspecialchars($cal_url) ?>"
               style="flex-shrink:0;font-size:.8rem;color:var(--fg-64748b, #64748b);text-decoration:none;white-space:nowrap;padding:.3rem .7rem;border:1px solid var(--bd-e2e8f0, #e2e8f0);border-radius:6px">
                View
            </a>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    </details>

</div>

<style>
details[open] .me-past-caret { transform: rotate(90deg); }
details > summary::-webkit-details-marker { display: none; }
/* Obvious click target for the Past section (users missed the bare caret) */
.me-past-toggle { cursor: pointer; list-style: none; display: flex; align-items: center; gap: .5rem;
    background: var(--bg-f8fafc, #f8fafc); border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 10px; padding: .6rem .9rem; margin-bottom: .75rem; }
.me-past-toggle:hover { border-color: var(--bd-93c5fd, #93c5fd); background: var(--bg-eff6ff, #eff6ff); }
.me-past-hint { margin-left: auto; font-size: .75rem; font-weight: 600; color: var(--fg-2563eb, #2563eb);
    border: 1.5px solid var(--bd-bfdbfe, #bfdbfe); background: var(--bg-ffffff, #ffffff); border-radius: 999px; padding: .15rem .6rem; }
details[open] .me-hint-show { display: none; }
details:not([open]) .me-hint-hide { display: none; }
</style>

<?php require __DIR__ . '/_footer.php'; ?>
<script nonce="<?= csp_nonce() ?>">
function goMyEventsPastDays(v) {
    var f = document.createElement('form'); f.method = 'post'; f.action = '/my_events.php';
    [['past_days', v], ['csrf_token', <?= js_json($token) ?>]].forEach(function (p) {
        var i = document.createElement('input'); i.type = 'hidden'; i.name = p[0]; i.value = p[1]; f.appendChild(i);
    });
    document.body.appendChild(f); f.submit();
}
</script>
</body>
</html>
