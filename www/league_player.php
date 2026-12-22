<?php
/**
 * Per-player game history within a league.
 * URL: /league_player.php?id=<league_id>&pk=<player_key>[&range=…&from=…&to=…]
 *
 * player_key matches the leaderboard's convention: a numeric user id for
 * registered players, or "g_<lowercase display name>" for guests/walk-ins.
 * Access mirrors the league stats tab: members (or admins) only for hidden
 * leagues; money figures are cents, formatted like the leaderboard.
 */
require_once __DIR__ . '/auth.php';

$current = require_login();
$db      = get_db();
$uid     = (int)$current['id'];
$isAdmin = $current['role'] === 'admin';

$league_id = (int)($_GET['id'] ?? 0);
$pk        = trim($_GET['pk'] ?? '');

$L = $db->prepare('SELECT * FROM leagues WHERE id = ?');
$L->execute([$league_id]);
$league = $L->fetch();
$L->closeCursor();
if (!$league || $pk === '') { http_response_code(404); exit('Not found'); }

$myRole = league_role($league_id, $uid);
// Members and admins only, hidden league or not: the league page shows a
// non-member a preview with no stats, and this page shows money in and out
// per game for a named person.
if (!$isAdmin && $myRole === null) {
    http_response_code(403);
    exit('This league is for members only.');
}

// ── Date range (same options as the stats tab) ────────────────────────────────
$allowed_ranges = ['7', '30', '90', '365', 'ytd', 'all', 'custom'];
$range   = in_array($_GET['range'] ?? 'all', $allowed_ranges, true) ? ($_GET['range'] ?? 'all') : 'all';
$from_in = trim($_GET['from'] ?? '');
$to_in   = trim($_GET['to']   ?? '');
$tz      = new DateTimeZone(get_setting('timezone', 'UTC'));
$today   = new DateTime('now', $tz);
$from_date = null; $to_date = null;
if ($range === 'custom') {
    $from_date = DateTime::createFromFormat('Y-m-d', $from_in, $tz) ?: null;
    $to_date   = DateTime::createFromFormat('Y-m-d', $to_in,   $tz) ?: null;
} elseif ($range === 'ytd') {
    $from_date = new DateTime($today->format('Y-01-01'), $tz);
    $to_date   = $today;
} elseif ($range !== 'all') {
    $from_date = (clone $today)->modify('-' . (int)$range . ' days');
    $to_date   = $today;
}

// ── The player's games: the shared query in svc/stats.php ─────────────────────
// A numeric key is a user id, g_<name> a guest's display name.
require_once __DIR__ . '/svc/stats.php';
$games = gn_player_game_rows($db, $league_id, $pk,
    $from_date ? $from_date->format('Y-m-d') : null,
    $to_date   ? $to_date->format('Y-m-d')   : null);
if ($games === null) { http_response_code(400); exit('Bad player key'); }
$who_params = [str_starts_with($pk, 'g_') ? substr($pk, 2) : (int)$pk];

$player_name = $games ? $games[0]['display_name'] : ($who_params[0] ?? 'Player');
$player_known = $games && !empty($games[0]['known_as']) && (string)$games[0]['known_as'] !== (string)$player_name ? (string)$games[0]['known_as'] : '';
// A known-as name that only differs in capitals is their name as they spell it (v1.59.2).
if ($player_known !== '' && strcasecmp($player_known, (string)$player_name) === 0) { $player_name = $player_known; $player_known = ''; }
if (!$games && str_starts_with($pk, 'g_')) $player_name = substr($pk, 2);
$knownFirst = max(0, min(2, (int)($league['known_as_first'] ?? 0)));   // v1.58.0: 0 screen name first, 1 known-as first, 2 known-as only
$is_guest = str_starts_with($pk, 'g_');

// Aggregates
$tot = ['games' => 0, 't' => 0, 'wins' => 0, 'itm' => 0, 'invested' => 0, 'winnings' => 0, 'scoreSum' => 0.0, 'points' => 0];
foreach ($games as $g) {
    $tot['games']++;
    $tot['invested'] += (int)$g['invested'];
    $tot['winnings'] += (int)$g['winnings'];
    $tot['points']   += (int)$g['points'];
    if ($g['game_type'] === 'tournament') {
        $tot['t']++;
        if ((int)$g['finish_position'] === 1) $tot['wins']++;
        if ((int)$g['winnings'] > 0) $tot['itm']++;
        $tot['scoreSum'] += (float)$g['score'];
    }
}
$net = $tot['winnings'] - $tot['invested'];
$roi = $tot['invested'] > 0 ? round($net / $tot['invested'] * 100) : 0;

function lp_money(int $cents): string {
    $v = abs($cents) / 100;
    $s = '$' . ($v == (int)$v ? number_format($v, 0) : number_format($v, 2));
    return ($cents < 0 ? '-' : ($cents > 0 ? '+' : '')) . $s;
}
function lp_ordinal($n): string {
    $n = (int)$n;
    if ($n <= 0) return '—';
    $abs = $n % 100;
    if ($abs >= 11 && $abs <= 13) return $n . 'th';
    return $n . (['th','st','nd','rd'][$n % 10] ?? 'th');
}
$backUrl = '/league.php?id=' . $league_id . '&tab=stats&range=' . urlencode($range)
         . ($from_in !== '' ? '&from=' . urlencode($from_in) : '')
         . ($to_in   !== '' ? '&to='   . urlencode($to_in)   : '');
$site_name = get_setting('site_name', 'Game Night');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($player_known !== '' && $knownFirst === 2 ? $player_known : ($player_known !== '' && $knownFirst ? $player_known . ' (' . $player_name . ')' : $player_name . ($player_known !== '' ? ' (' . $player_known . ')' : ''))) ?> &ndash; <?= htmlspecialchars($league['name']) ?> stats &ndash; <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .lp-wrap { max-width: 760px; margin: 1.25rem auto 2rem; padding: 0 1rem; }
        .lp-card { background:var(--bg-ffffff, #ffffff); border:1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius:12px; padding:1.5rem; }
        .lp-tiles { display:grid; grid-template-columns:repeat(auto-fit, minmax(92px, 1fr)); gap:.6rem; margin:1rem 0 1.25rem; }
        .lp-tile { background:var(--bg-f8fafc, #f8fafc); border:1px solid var(--bd-e2e8f0, #e2e8f0); border-radius:8px; padding:.6rem .4rem; text-align:center; }
        .lp-tile .v { font-size:1.15rem; font-weight:800; color:var(--fg-1e293b, #1e293b); }
        .lp-tile .l { font-size:.68rem; font-weight:600; color:var(--fg-64748b, #64748b); text-transform:uppercase; letter-spacing:.04em; margin-top:.1rem; }
        .lp-table { width:100%; border-collapse:collapse; font-size:.85rem; }
        .lp-table th { text-align:left; font-size:.7rem; text-transform:uppercase; letter-spacing:.05em; color:var(--fg-64748b, #64748b); padding:.4rem .5rem; border-bottom:2px solid var(--bd-e2e8f0, #e2e8f0); }
        .lp-table td { padding:.45rem .5rem; border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9); color:var(--fg-334155, #334155); }
        .lp-pos { font-weight:700; }
        @media (max-width: 640px) { .lp-hide-m { display:none; } }
    </style>
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<div role="main" class="lp-wrap">
    <a href="<?= htmlspecialchars($backUrl) ?>" style="font-size:.85rem;color:var(--fg-2563eb, #2563eb);text-decoration:none">&larr; <?= htmlspecialchars($league['name']) ?> leaderboard</a>
    <div class="lp-card" style="margin-top:.6rem">
        <h1 style="font-size:1.35rem;font-weight:800;color:var(--fg-1e293b, #1e293b);margin:0">
            <?= str_replace('<span class="pk-known"', '<span class="pk-known" style="font-size:.7em"', league_name_html((string)$player_name, $player_known, $knownFirst, 'Known as')) ?>
            <?php if ($is_guest): ?><span style="font-size:.7rem;color:var(--fg-64748b, #64748b);font-weight:600">guest</span><?php endif; ?>
        </h1>
        <div style="font-size:.82rem;color:var(--fg-64748b, #64748b);margin-top:.2rem">
            <?= htmlspecialchars($league['name']) ?> ·
            <?= $range === 'all' ? 'All time' : ($range === 'ytd' ? 'This year' : ($range === 'custom' ? 'Custom range' : "Last $range days")) ?>
        </div>

        <?php if (!$games): ?>
        <p style="color:var(--fg-64748b, #64748b);margin-top:1.25rem">No finished games for this player in this range.</p>
        <?php else: ?>
        <div class="lp-tiles">
            <div class="lp-tile"><div class="v"><?= $tot['games'] ?></div><div class="l">Games</div></div>
            <div class="lp-tile"><div class="v" style="color:#d4a017"><?= $tot['wins'] ?></div><div class="l">Wins</div></div>
            <div class="lp-tile"><div class="v"><?= $tot['t'] > 0 ? round($tot['itm'] / $tot['t'] * 100) . '%' : '—' ?></div><div class="l">In the $</div></div>
            <div class="lp-tile"><div class="v" style="color:<?= $net >= 0 ? 'var(--fg-16a34a, #16a34a)' : 'var(--fg-dc2626, #dc2626)' ?>"><?= lp_money($net) ?></div><div class="l">Net</div></div>
            <div class="lp-tile"><div class="v" style="color:<?= $roi >= 0 ? 'var(--fg-16a34a, #16a34a)' : 'var(--fg-dc2626, #dc2626)' ?>"><?= $roi ?>%</div><div class="l">ROI</div></div>
            <?php if ($tot['points'] > 0): ?>
            <div class="lp-tile"><div class="v" style="color:var(--fg-7c3aed, #7c3aed)"><?= $tot['points'] ?></div><div class="l">Points</div></div>
            <?php endif; ?>
            <div class="lp-tile"><div class="v"><?= $tot['t'] > 0 ? round($tot['scoreSum'] / $tot['t'], 1) : '—' ?></div><div class="l">Avg Score</div></div>
        </div>

        <table class="lp-table">
            <thead><tr>
                <th>Date</th><th>Event</th><th class="lp-hide-m">Type</th><th>Finish</th>
                <th class="lp-hide-m">In</th><th class="lp-hide-m">Out</th><th>Net</th><th title="League points (placement + bounties)">Pts</th><th class="lp-hide-m">Score</th>
            </tr></thead>
            <tbody>
            <?php foreach ($games as $g):
                $gnet = (int)$g['winnings'] - (int)$g['invested'];
                $isT  = $g['game_type'] === 'tournament';
            ?>
                <tr>
                    <td style="white-space:nowrap"><?= htmlspecialchars($g['start_date']) ?></td>
                    <td><a href="/event.php?id=<?= (int)$g['event_id'] ?>" style="color:var(--fg-2563eb, #2563eb);text-decoration:none"><?= htmlspecialchars($g['title']) ?></a></td>
                    <td class="lp-hide-m"><?= $isT ? 'Tourney' : 'Cash' ?></td>
                    <td class="lp-pos" style="<?= $isT && (int)$g['finish_position'] === 1 ? 'color:#d4a017' : '' ?>">
                        <?= $isT ? lp_ordinal($g['finish_position']) . ' <span style="color:var(--fg-64748b, #64748b);font-weight:400">/ ' . (int)$g['field_size'] . '</span>' : '—' ?>
                    </td>
                    <td class="lp-hide-m">$<?= number_format((int)$g['invested'] / 100, ((int)$g['invested'] % 100) ? 2 : 0) ?></td>
                    <td class="lp-hide-m">$<?= number_format((int)$g['winnings'] / 100, ((int)$g['winnings'] % 100) ? 2 : 0) ?></td>
                    <td style="font-weight:700;color:<?= $gnet > 0 ? 'var(--fg-16a34a, #16a34a)' : ($gnet < 0 ? 'var(--fg-dc2626, #dc2626)' : 'var(--fg-64748b, #64748b)') ?>"><?= lp_money($gnet) ?></td>
                    <td style="color:var(--fg-7c3aed, #7c3aed);font-weight:700"><?= (int)$g['points'] > 0 ? (int)$g['points'] . ((int)$g['bounties_won'] > 0 ? ' <span style="color:var(--fg-0e7490, #0e7490);font-weight:600;font-size:.72rem" title="Includes bounty knockouts">🎯' . (int)$g['bounties_won'] . '</span>' : '') : '—' ?></td>
                    <td class="lp-hide-m"><?= $isT ? $g['score'] : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p style="font-size:.72rem;color:var(--fg-64748b, #64748b);margin-top:.6rem">Finished games only. Tournament winnings use recorded payouts; older games may predate payout tracking.</p>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
