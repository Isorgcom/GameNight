<?php
/**
 * Shared poker helper functions used by checkin_dl.php and timer_dl.php.
 */

// Columns that make up a user's remembered poker session defaults.
const USER_SESSION_DEFAULT_COLS = [
    'game_type', 'buyin_amount', 'rebuy_amount', 'addon_amount',
    'starting_chips', 'addon_chips', 'rebuy_allowed', 'addon_allowed',
    'max_rebuys', 'rebuys_included', 'addons_included', 'addons_share_rebuys', 'rebuy_cutoff_level', 'num_tables', 'seats_per_table', 'auto_assign_tables',
    'payout_round',
    'bounty_amount', 'bounty_points', 'jackpot_amount',
    'bounty_optional', 'jackpot_optional',
];

// Hardcoded fallback for first-time users.
function default_session_defaults(): array {
    return [
        'game_type'          => 'tournament',
        'buyin_amount'       => 2000,
        'rebuy_amount'       => 2000,
        'addon_amount'       => 1000,
        'starting_chips'     => 5000,
        'addon_chips'        => 5000,
        'rebuy_allowed'      => 1,
        'addon_allowed'      => 1,
        'max_rebuys'         => 0,
        'rebuys_included'    => 0,
        'addons_included'    => 0,
        'addons_share_rebuys'=> 0,
        'rebuy_cutoff_level' => 0,
        'payout_round'       => 0,
        'num_tables'         => 1,
        'seats_per_table'    => 8,
        'auto_assign_tables' => 1,
        'bounty_amount'      => 0,
        'bounty_points'      => 0,
        'jackpot_amount'     => 0,
        'bounty_optional'    => 0,
        'jackpot_optional'   => 1,
    ];
}

// ─── League progressive jackpot (single fund; hit type is a label) ──
const PK_JACKPOT_HIT_TYPES = ['badbeat' => 'Bad Beat', 'royal' => 'Royal Flush', 'other' => 'Jackpot'];

// Authority to move a LEAGUE's jackpot money. Deliberately narrower than
// can_manage_event(): that grants on events.created_by and per-event manager
// invites, so event-level authority would reach a league-wide fund — anyone
// who put an event on the league's calendar could adjust, pay out or void
// its ledger. League money takes a league role.
function pk_can_manage_league_money($db, ?int $league_id, int $user_id, bool $is_admin = false): bool {
    if ($is_admin) return true;
    if (!$league_id || $user_id <= 0) return false;
    $q = $db->prepare('SELECT role FROM league_members WHERE league_id = ? AND user_id = ?');
    $q->execute([$league_id, $user_id]);
    return in_array((string)$q->fetchColumn(), ['owner', 'manager'], true);
}

// Fetch-or-create the league's jackpot fund row.
function pk_jackpot_fund($db, int $league_id): array {
    $q = $db->prepare("SELECT * FROM league_jackpots WHERE league_id = ? AND jackpot_type = 'main'");
    $q->execute([$league_id]);
    if ($row = db_one($q)) return $row;
    $db->prepare("INSERT INTO league_jackpots (league_id, jackpot_type) VALUES (?, 'main')")->execute([$league_id]);
    $q->execute([$league_id]);
    return $q->fetch();
}

// Fund balance for a league (0 when never funded — no row created).
function pk_jackpot_balance($db, ?int $league_id): int {
    if (!$league_id) return 0;
    try {
        $q = $db->prepare("SELECT balance FROM league_jackpots WHERE league_id = ? AND jackpot_type = 'main'");
        $q->execute([$league_id]);
        $v = $q->fetchColumn();
        $q->closeCursor();
        return $v === false ? 0 : (int)$v;
    } catch (Exception $e) { return 0; /* pre-migration DB */ }
}

// How much of a session's jackpot money is already banked in the fund. The
// client subtracts this from what the game has collected to show what is still
// pending, so an early bank at hit time does not get counted twice.
function pk_jackpot_contributed($db, int $session_id): int {
    try {
        $q = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM league_jackpot_log
                           WHERE session_id = ? AND event_type = 'contribution' AND voided = 0");
        $q->execute([$session_id]);
        return (int)$q->fetchColumn();
    } catch (Exception $e) { return 0; /* pre-migration DB */ }
}

// Bring the league fund up to date with what this session has collected in
// jackpot entries. Returns the amount added (0 if nothing was owed).
//
// Contributions used to land only when a game was finished, which made a
// mid-game jackpot hit unpayable: the money was in the box but not in the fund,
// so record_jackpot_hit refused it. A bad beat is inherently a mid-game event,
// so this is callable at hit time as well as at finish.
//
// It works on the DELTA between what the session has collected and what it has
// already contributed, so calling it repeatedly never double-banks, and a finish
// after an early bank tops up only the entries that arrived in between. It only
// ever syncs UPWARD — if entries are withdrawn after a hit has already drawn on
// them, the money really did leave the box, so it stays contributed.
function pk_jackpot_sync_contribution($db, int $session_id, ?int $actor_id): int {
    $sess = $db->prepare('SELECT ps.game_type, ps.jackpot_amount, ps.jackpot_optional,
                                 e.title AS src_title, e.league_id
                          FROM poker_sessions ps JOIN events e ON e.id = ps.event_id WHERE ps.id = ?');
    $sess->execute([$session_id]);
    $s = $sess->fetch();
    $sess->closeCursor();
    if (!$s || $s['game_type'] !== 'tournament') return 0;

    $per = (int)($s['jackpot_amount'] ?? 0);
    if (empty($s['league_id']) || $per <= 0) return 0;

    // Optional mode = opted-in entries; baked mode = every buy-in (calc_pool
    // withholds those from the prize pool). Same rule the pool math uses.
    if ((int)($s['jackpot_optional'] ?? 1)) {
        $bq = $db->prepare('SELECT COALESCE(SUM(jackpot_in), 0) FROM poker_players WHERE session_id = ? AND removed = 0');
        $unit = 'entries';
    } else {
        $bq = $db->prepare('SELECT COUNT(*) FROM poker_players WHERE session_id = ? AND removed = 0 AND bought_in = 1');
        $unit = 'buy-ins';
    }
    $bq->execute([$session_id]);
    $units = (int)$bq->fetchColumn();
    $bq->closeCursor();
    if ($units <= 0) return 0;

    try {
        $fund = pk_jackpot_fund($db, (int)$s['league_id']);
        $prev = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM league_jackpot_log
                              WHERE jackpot_id = ? AND session_id = ? AND event_type = 'contribution' AND voided = 0");
        $prev->execute([(int)$fund['id'], $session_id]);
        $already = (int)$prev->fetchColumn();
        $prev->closeCursor();
        $owed = $units * $per - $already;
        if ($owed <= 0) return 0;

        $detail = ($already > 0 ? 'Top-up to ' : '')
                . "$units $unit × " . pk_money($per) . ' from "' . $s['src_title'] . '"';
        $db->prepare('INSERT INTO league_jackpot_log (jackpot_id, session_id, event_type, amount, detail, created_by)
                      VALUES (?, ?, ?, ?, ?, ?)')
           ->execute([(int)$fund['id'], $session_id, 'contribution', $owed, $detail, $actor_id]);
        $db->prepare('UPDATE league_jackpots SET balance = balance + ? WHERE id = ?')->execute([$owed, (int)$fund['id']]);
        pk_log($db, $session_id, $actor_id, 'jackpot', null, null, $owed,
               'Jackpot contribution — ' . pk_money($owed) . " ($units $unit × " . pk_money($per) . ')');
        return $owed;
    } catch (Exception $e) { return 0; /* pre-migration DB */ }
}

// Upsert a user's last-used session defaults. league_id null = personal scope.
// Security: every column name interpolated into SQL is intersected with the
// USER_SESSION_DEFAULT_COLS whitelist so unknown keys in $data can never reach SQL.
function save_user_session_defaults($db, int $user_id, ?int $league_id, array $data): void {
    $row = [];
    foreach (USER_SESSION_DEFAULT_COLS as $c) {
        if (array_key_exists($c, $data)) $row[$c] = $data[$c];
    }
    if (!$row) return;

    // Defense in depth: only allow whitelisted column names to reach the SQL string.
    $safeCols = array_values(array_intersect(array_keys($row), USER_SESSION_DEFAULT_COLS));
    if (!$safeCols) return;
    $safeRow = [];
    foreach ($safeCols as $c) { $safeRow[$c] = $row[$c]; }

    if ($league_id === null) {
        $sel = $db->prepare('SELECT id FROM user_session_defaults WHERE user_id = ? AND league_id IS NULL');
        $sel->execute([$user_id]);
    } else {
        $sel = $db->prepare('SELECT id FROM user_session_defaults WHERE user_id = ? AND league_id = ?');
        $sel->execute([$user_id, $league_id]);
    }
    $existing = $sel->fetchColumn();
    $sel->closeCursor();

    if ($existing) {
        $set  = implode(',', array_map(fn($c) => "$c = ?", $safeCols));
        $vals = array_values($safeRow);
        $vals[] = (int)$existing;
        $db->prepare("UPDATE user_session_defaults SET $set, updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute($vals);
    } else {
        $cols = array_merge(['user_id', 'league_id'], $safeCols);
        $placeholders = implode(',', array_fill(0, count($cols), '?'));
        $colList = implode(',', $cols);
        $vals = array_merge([$user_id, $league_id], array_values($safeRow));
        $db->prepare("INSERT INTO user_session_defaults ($colList) VALUES ($placeholders)")->execute($vals);
    }
}

// Load a user's last-used defaults. League-scoped first, then personal, then hardcoded.
// $colList is built from the USER_SESSION_DEFAULT_COLS constant, never user input.
function load_user_session_defaults($db, int $user_id, ?int $league_id): array {
    $colList = implode(',', USER_SESSION_DEFAULT_COLS);
    if ($league_id !== null) {
        $q = $db->prepare("SELECT $colList FROM user_session_defaults WHERE user_id = ? AND league_id = ? LIMIT 1");
        $q->execute([$user_id, $league_id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if ($row) return array_map('intval_or_string', $row);
    }
    $q = $db->prepare("SELECT $colList FROM user_session_defaults WHERE user_id = ? AND league_id IS NULL LIMIT 1");
    $q->execute([$user_id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    $q->closeCursor();
    if ($row) return array_map('intval_or_string', $row);
    return default_session_defaults();
}

// Cast numeric strings to int, leave text (game_type) alone.
function intval_or_string($v) {
    if (is_numeric($v)) return (int)$v;
    return $v;
}

/* ── Event blind schedules (copy-on-write) ──────────────────────────────
 * Shared by event_setup_dl.php (the blind editor) and checkin_dl.php (game
 * presets carrying a schedule). A session edits only its OWN copy of a
 * schedule (blind_presets.session_id = session), never a library preset. */

// Sanitize a posted blind-levels array: whole numbers, sane ranges, level
// numbers re-issued from row order. Returns [] when nothing valid remains.
function pk_clean_blind_levels($levels): array {
    if (!is_array($levels)) return [];
    $clean = [];
    $n = 0;
    foreach (array_slice($levels, 0, 200) as $lv) {
        if (!is_array($lv)) continue;
        $n++;
        $clean[] = [
            'level_number'     => $n,
            // Money, not chips: home games run .25/.50 blinds, and the classic
            // timer has always stored these as floats (timer_dl casts (float),
            // timer.js reads parseFloat). An (int) cast here silently turned
            // 0.25 into 0 on every copy-on-write save. Two decimals, rounded,
            // so float dust never reaches the database.
            'small_blind'      => round(max(0, min(100000000, (float)($lv['small_blind'] ?? 0))), 2),
            'big_blind'        => round(max(0, min(100000000, (float)($lv['big_blind'] ?? 0))), 2),
            'ante'             => round(max(0, min(100000000, (float)($lv['ante'] ?? 0))), 2),
            'duration_minutes' => max(1, min(999, (int)($lv['duration_minutes'] ?? 15))),
            'is_break'         => !empty($lv['is_break']) ? 1 : 0,
        ];
    }
    return $clean;
}

// The acting user's timer preference, as a creation DEFAULT. The Tournament
// Timer is the default (since v1.24.0): 0 only when they chose Classic
// (Settings, or "no" to the check-in console's one-time ask). NULL (never
// answered) and 1 both mean the Tournament Timer. No user at all (a guest, an
// unknown id) still means Classic: a default belongs to somebody. Only
// consulted when a timer row is born — a game's own Setup switch owns the
// value after.
function pk_user_beta_pref(PDO $db, $user_id): int {
    if (!$user_id) return 0;
    $q = $db->prepare('SELECT beta_timer FROM users WHERE id = ?');
    $q->execute([(int)$user_id]);
    $row = $q->fetch(PDO::FETCH_NUM);
    $q->closeCursor();
    if (!$row) return 0;
    return ($row[0] !== null && (int)$row[0] === 0) ? 0 : 1;
}

// The timer row is created lazily; callers that need one get it here.
// $use_beta seeds the display choice for a brand-new row only (pass the
// creator's pk_user_beta_pref); an existing row is returned untouched.
function pk_ensure_timer_row(PDO $db, int $session_id, int $use_beta = 0): array {
    $q = $db->prepare('SELECT * FROM timer_state WHERE session_id = ?');
    $q->execute([$session_id]);
    $timer = $q->fetch();
    $q->closeCursor();
    if ($timer) return $timer;
    $remote_key = bin2hex(random_bytes(8));
    $db->prepare("INSERT INTO timer_state (session_id, preset_id, current_level, time_remaining_seconds, is_running, remote_key, use_beta, updated_at)
                  VALUES (?, NULL, 1, 900, 0, ?, ?, datetime('now'))")->execute([$session_id, $remote_key, $use_beta ? 1 : 0]);
    $q->execute([$session_id]);
    return $q->fetch();
}

// Write $clean (pk_clean_blind_levels output) as THIS session's own schedule.
// Reuses the session-local copy when the timer already points at one, else
// creates one and repoints. Keeps the running clock coherent: current_level
// clamped to the new count, and a game that hasn't started picks up the new
// first-level duration. Returns ['preset_id' => int, 'created_copy' => bool].
function pk_apply_event_blinds(PDO $db, int $session_id, int $event_id, array $clean, int $user_id): array {
    $timer = pk_ensure_timer_row($db, $session_id, pk_user_beta_pref($db, $user_id));

    $preset_id = (int)($timer['preset_id'] ?? 0);
    $is_local = false;
    if ($preset_id) {
        $pq = $db->prepare('SELECT session_id FROM blind_presets WHERE id = ?');
        $pq->execute([$preset_id]);
        $prow = $pq->fetch();
        $pq->closeCursor();
        $is_local = $prow && (int)($prow['session_id'] ?? 0) === $session_id;
    }
    if (!$is_local) {
        $eq = $db->prepare('SELECT title FROM events WHERE id = ?');
        $eq->execute([$event_id]);
        $name = mb_substr('Schedule — ' . (string)$eq->fetchColumn(), 0, 80);
        $eq->closeCursor();
        $db->prepare('INSERT INTO blind_presets (name, created_by, session_id) VALUES (?, ?, ?)')
           ->execute([$name, $user_id, $session_id]);
        $preset_id = (int)$db->lastInsertId();
    }

    $db->prepare('DELETE FROM blind_preset_levels WHERE preset_id = ?')->execute([$preset_id]);
    $ins = $db->prepare('INSERT INTO blind_preset_levels (preset_id, level_number, small_blind, big_blind, ante, duration_minutes, is_break) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($clean as $lv) {
        $ins->execute([$preset_id, $lv['level_number'], $lv['small_blind'], $lv['big_blind'], $lv['ante'], $lv['duration_minutes'], $lv['is_break']]);
    }

    $cur = max(1, min((int)$timer['current_level'], count($clean)));
    $sets = "preset_id = ?, current_level = ?, updated_at = datetime('now')";
    $args = [$preset_id, $cur];
    if (!(int)$timer['is_running'] && (int)$timer['current_level'] === 1) {
        $sets .= ', time_remaining_seconds = ?';
        $args[] = $clean[0]['duration_minutes'] * 60;
    }
    $args[] = (int)$timer['id'];
    $db->prepare("UPDATE timer_state SET $sets WHERE id = ?")->execute($args);

    return ['preset_id' => $preset_id, 'created_copy' => !$is_local];
}

// Verify event ownership (owner, manager, admin, or league owner/manager).
// Exits with 404/403 on failure. Thin wrapper around can_manage_event().
function verify_event_access($db, $event_id, $current, $isAdmin) {
    // 404 for missing event keeps the old contract.
    $stmt = $db->prepare('SELECT 1 FROM events WHERE id = ?');
    $stmt->execute([$event_id]);
    if (!db_one($stmt)) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Event not found']);
        exit;
    }
    if (!can_manage_event($db, (int)$event_id, (int)$current['id'], (bool)$isAdmin, 'game')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Access denied']);
        exit;
    }
    // Every console, timer-control and setup action stops on a cancelled event.
    if (event_is_cancelled($db, (int)$event_id)) {
        http_response_code(409);
        echo json_encode(['ok' => false, 'error' => EVENT_CANCELLED_MSG]);
        exit;
    }
}

// Check if user has event access without exiting (returns true/false).
function check_event_access($db, $event_id, $current, $isAdmin) {
    return can_manage_event($db, (int)$event_id, (int)$current['id'], (bool)$isAdmin, 'game');
}

// Poker events the user can manage (active games first, then most recent).
// Used to let a standalone timer be linked to an event so its data syncs.
function user_poker_events($db, $user_id, $is_admin = false) {
    $order = "ORDER BY CASE ps.status WHEN 'active' THEN 0 WHEN 'setup' THEN 1 ELSE 2 END, e.start_date DESC, e.id DESC LIMIT 50";
    if ($is_admin) {
        $stmt = $db->prepare("SELECT e.id, e.title, e.start_date, ps.status AS session_status, ps.game_type
                              FROM events e JOIN poker_sessions ps ON ps.event_id = e.id WHERE e.cancelled_at IS NULL $order");
        $stmt->execute();
    } else {
        if ((int)$user_id <= 0) return [];
        $stmt = $db->prepare("SELECT e.id, e.title, e.start_date, ps.status AS session_status, ps.game_type
            FROM events e JOIN poker_sessions ps ON ps.event_id = e.id
            WHERE e.cancelled_at IS NULL AND (e.created_by = ?
               OR EXISTS (SELECT 1 FROM event_invites ei
                          WHERE ei.event_id = e.id AND ei.user_id = ? AND ei.event_role = 'manager'
                             AND (ei.host_rights IS NULL OR (',' || ei.host_rights || ',') LIKE '%,game,%'))
               OR EXISTS (SELECT 1 FROM event_cohosts ec WHERE ec.event_id = e.id AND ec.user_id = ?
                             AND (ec.rights IS NULL OR (',' || ec.rights || ',') LIKE '%,game,%'))
               OR EXISTS (SELECT 1 FROM league_members lm
                          WHERE lm.league_id = e.league_id AND lm.user_id = ? AND lm.role IN ('owner','manager')))
            $order");
        $stmt->execute([$user_id, $user_id, $user_id, $user_id]);
    }
    return $stmt->fetchAll();
}

// Verify session access via player_id
// How many add-ons a player can still take free, before this one: the add-on
// count the buy-in includes, or with "rebuy or add-on" whatever their rebuys
// left of the shared allowance. Rebuys use it first because they come first.
function pk_addon_allowance(array $session, int $rebuys): int {
    if ((int)($session['addons_share_rebuys'] ?? 0) === 1) return max(0, (int)($session['rebuys_included'] ?? 0) - $rebuys);
    return (int)($session['addons_included'] ?? 0);
}

function get_session_from_player($db, $player_id) {
    $stmt = $db->prepare('SELECT ps.* FROM poker_players pp JOIN poker_sessions ps ON pp.session_id = ps.id WHERE pp.id = ?');
    $stmt->execute([$player_id]);
    return $stmt->fetch();
}

// Calculate pool stats for a session
/**
 * Save the cash box: any of float (starting cash), tips and counted (null
 * clears the count), all in cents. Only the keys given change. A starting
 * cash is also remembered as the user's, for their next game.
 */
function pk_cash_box_save(PDO $db, int $session_id, int $user_id, array $f): void {
    $set = []; $vals = [];
    foreach (['float' => 'cash_float', 'tips' => 'tips', 'counted' => 'cash_counted'] as $k => $col) {
        if (!array_key_exists($k, $f)) continue;
        $v = $f[$k];
        if ($v === null && $k !== 'counted') $v = 0;
        $set[] = "$col = ?"; $vals[] = $v === null ? null : max(0, min(100000000, (int)$v));
    }
    if (!$set) return;
    $vals[] = $session_id;
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare('UPDATE poker_sessions SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
        if (array_key_exists('float', $f)) {
            $db->prepare('UPDATE users SET last_cash_float = ? WHERE id = ?')->execute([max(0, min(100000000, (int)$f['float'])), $user_id]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * The pool as a timer screen may have it: without the cash box. A timer is
 * opened by its key with no sign-in (the TV, a guest's phone), and what the
 * host started with, kept in tips and counted is the host's alone. Neither
 * timer script reads a box_* key.
 */
function pool_for_timer(?array $pool): ?array {
    if (!$pool) return $pool;
    foreach (array_keys($pool) as $k) if (strncmp((string)$k, 'box_', 4) === 0) unset($pool[$k]);
    return $pool;
}

function calc_pool($db, $session_id) {
    $sess = $db->prepare('SELECT buyin_amount, rebuy_amount, addon_amount, rebuys_included, addons_included, addons_share_rebuys, starting_chips, addon_chips, game_type, bounty_amount, jackpot_amount, bounty_optional, jackpot_optional, payout_round, cash_float, tips, cash_counted FROM poker_sessions WHERE id = ?');
    $sess->execute([$session_id]);
    $s = $sess->fetch();
    $sess->closeCursor();
    // Rebuys and add-ons that came with the buy-in: a player's first N of each
    // are part of the entry fee, so the pool charges only what they took beyond.
    $included    = (int)($s['rebuys_included'] ?? 0);
    $ao_included = (int)($s['addons_included'] ?? 0);
    // Rebuy OR add-on: the add-on draws on what the rebuys left of the shared
    // allowance, so its base is the rebuy count and each rebuy takes one off.
    $ao_shared   = (int)($s['addons_share_rebuys'] ?? 0) === 1;
    $ao_base     = $ao_shared ? $included : $ao_included;

    // A guest who has not said yes (No, Maybe, no answer, or not invited yet)
    // and has not bought in or checked in is on the roster (so a change of
    // heart needs no re-adding) but is not a player: counting them made the
    // console, the Table Manager and the timer read 21 for a 15-player game.
    // One who turns up and buys in counts like anyone.
    $stats = $db->prepare('SELECT
        SUM(CASE WHEN rsvp = \'yes\' OR bought_in = 1 OR checked_in = 1 THEN 1 ELSE 0 END) as total_players,
        SUM(bought_in) as bought_in,
        SUM(CASE WHEN eliminated = 0 AND bought_in = 1 THEN 1 ELSE 0 END) as still_playing,
        SUM(eliminated) as eliminated,
        SUM(bought_in) as total_buyins,
        SUM(rebuys) as total_rebuys,
        SUM(MIN(rebuys, ?)) as free_rebuys,
        SUM(addons) as total_addons,
        SUM(MIN(addons, MAX(0, ? - ? * rebuys))) as free_addons,
        SUM(CASE WHEN cash_out IS NOT NULL THEN 1 ELSE 0 END) as cashed_out,
        SUM(COALESCE(cash_out, 0)) as total_cash_out,
        SUM(COALESCE(cash_in, 0)) as total_cash_in,
        SUM(COALESCE(jackpot_in, 0)) as jackpot_entries,
        SUM(COALESCE(bounty_in, 0)) as bounty_entries,
        SUM(COALESCE(bounty_cash_banked, 0)) as bounty_consumed,
        SUM(COALESCE(payout, 0)) as prizes_out,
        SUM(COALESCE(bounty_cash, 0)) as bounties_out
    FROM poker_players WHERE session_id = ? AND removed = 0');
    // Bound as integers: PDO's default is text, and SQLite ranks any integer
    // below any text, so MIN(rebuys, '2') would return the rebuys every time.
    $stats->bindValue(1, $included, PDO::PARAM_INT);
    $stats->bindValue(2, $ao_base, PDO::PARAM_INT);
    $stats->bindValue(3, $ao_shared ? 1 : 0, PDO::PARAM_INT);
    $stats->bindValue(4, (int)$session_id, PDO::PARAM_INT);
    $stats->execute();
    $r = $stats->fetch();
    $stats->closeCursor();

    $bounty_withheld        = 0;
    $jackpot_baked_withheld = 0;
    $ticket_withheld        = 0;
    $ticket_in              = 0;
    $ticket_cover           = 0;
    $free_rebuys            = 0;
    $paid_rebuys            = 0;
    $free_addons            = 0;
    $paid_addons            = 0;
    if ($s['game_type'] === 'cash') {
        $pool_total = (int)$r['total_cash_in'];
        $buyin_total = $pool_total;
        $rebuy_total = 0;
        $addon_total = 0;
        $pool_gross  = $pool_total;
    } else {
        $buyin_total  = (int)$r['total_buyins'] * (int)$s['buyin_amount'];
        $free_rebuys  = $included > 0 ? (int)$r['free_rebuys'] : 0;
        $paid_rebuys  = (int)$r['total_rebuys'] - $free_rebuys;
        $rebuy_total  = $paid_rebuys * (int)$s['rebuy_amount'];
        $free_addons  = $ao_base > 0 ? (int)$r['free_addons'] : 0;
        $paid_addons  = (int)$r['total_addons'] - $free_addons;
        $addon_total  = $paid_addons * (int)$s['addon_amount'];
        $pool_gross   = $buyin_total + $rebuy_total + $addon_total;

        // Net pool: BAKED bounty/jackpot ride on initial buy-ins only (not
        // rebuys) and are withheld from the pool; OPTIONAL mode collects them
        // on top of the buy-in per opted-in player — never pool money. Ticket
        // prize values are withheld for the target event, and tickets redeemed
        // INTO this session add any surplus over this game's buy-in.
        $bounty_withheld = (int)($s['bounty_optional'] ?? 0)
            ? 0
            : (int)$r['total_buyins'] * (int)($s['bounty_amount'] ?? 0);
        $jackpot_baked_withheld = (int)($s['jackpot_optional'] ?? 1)
            ? 0
            : (int)$r['total_buyins'] * (int)($s['jackpot_amount'] ?? 0);
        try {
            $tw = $db->prepare('SELECT COALESCE(SUM(ticket_cents), 0) FROM poker_payouts WHERE session_id = ?');
            $tw->execute([$session_id]);
            $ticket_withheld = (int)$tw->fetchColumn();
            $tw->closeCursor();
            // ticket_cover: the part of those buy-ins a ticket paid, so no cash
            // came into the box for it (the money is in the box of the game
            // that won the ticket).
            $ti = $db->prepare("SELECT COALESCE(SUM(CASE WHEN value_cents > ? THEN value_cents - ? ELSE 0 END), 0),
                                       COALESCE(SUM(MIN(value_cents, ?)), 0)
                                FROM poker_entry_tickets WHERE redeemed_session_id = ? AND status = 'redeemed'");
            $bi = (int)$s['buyin_amount'];
            foreach ([1 => $bi, 2 => $bi, 3 => $bi, 4 => (int)$session_id] as $k => $v) $ti->bindValue($k, $v, PDO::PARAM_INT);
            $ti->execute();
            $trow = $ti->fetch(PDO::FETCH_NUM);
            $ti->closeCursor();
            $ticket_in    = (int)($trow[0] ?? 0);
            $ticket_cover = (int)($trow[1] ?? 0);
        } catch (Exception $e) { /* pre-migration DB */ }

        $pool_total = $pool_gross - $bounty_withheld - $jackpot_baked_withheld - $ticket_withheld + $ticket_in;
    }

    $jackpot_entries = (int)($r['jackpot_entries'] ?? 0);
    // Optional mode: a re-entry consumes the victim's chip (bounty_in resets,
    // the eliminator banks it) — those chips were still bought and paid out,
    // so they stay in the side-pot totals.
    $bounty_entries  = (int)($r['bounty_entries'] ?? 0)
        + ((int)($s['bounty_optional'] ?? 0) ? (int)($r['bounty_consumed'] ?? 0) : 0);

    // The cash box: what should be in it right now. Starting cash, plus the
    // cash that came in, less the cash that went out, plus the host's tips.
    // A cash game: chips bought and cashed out. A tournament: buy-ins, paid
    // rebuys and add-ons, and optional bounty and jackpot money, less what a
    // ticket paid; out go the prizes and bounty cash of places decided so far.
    // Jackpot and ticket money stay in the box (box_jackpot, box_tickets).
    $is_cash = $s['game_type'] === 'cash';
    if ($is_cash) {
        $box_in  = (int)$r['total_cash_in'];
        $box_out = (int)$r['total_cash_out'];
        $box_jackpot = 0;
    } else {
        $box_in  = $buyin_total - $ticket_cover + $rebuy_total + $addon_total
                 + ((int)($s['bounty_optional'] ?? 0) ? $bounty_entries * (int)($s['bounty_amount'] ?? 0) : 0)
                 + ((int)($s['jackpot_optional'] ?? 1) ? $jackpot_entries * (int)($s['jackpot_amount'] ?? 0) : 0);
        $box_out = (int)($r['prizes_out'] ?? 0) + (int)($r['bounties_out'] ?? 0);
        $box_jackpot = $jackpot_baked_withheld
                 + ((int)($s['jackpot_optional'] ?? 1) ? $jackpot_entries * (int)($s['jackpot_amount'] ?? 0) : 0);
    }
    $box_float = (int)($s['cash_float'] ?? 0);
    $box_tips  = (int)($s['tips'] ?? 0);
    return [
        'pool_gross'        => $pool_gross,
        'bounty_withheld'   => $bounty_withheld,
        'bounty_entries'    => $bounty_entries,
        'bounty_collected'  => $bounty_entries * (int)($s['bounty_amount'] ?? 0),
        'jackpot_withheld'  => $jackpot_baked_withheld,
        'jackpot_entries'   => $jackpot_entries,
        'jackpot_collected' => $jackpot_entries * (int)($s['jackpot_amount'] ?? 0),
        'ticket_withheld'   => $ticket_withheld,
        'ticket_in'         => $ticket_in,
        'total_players'  => (int)$r['total_players'],
        'bought_in'      => (int)$r['bought_in'],
        'still_playing'  => (int)$r['still_playing'],
        'eliminated'     => (int)$r['eliminated'],
        'total_buyins'   => (int)$r['total_buyins'],
        'total_rebuys'   => (int)$r['total_rebuys'],
        'free_rebuys'    => $free_rebuys,
        'paid_rebuys'    => $paid_rebuys,
        'rebuys_included'=> $included,
        'total_addons'   => (int)$r['total_addons'],
        'free_addons'    => $free_addons,
        'paid_addons'    => $paid_addons,
        'addons_included'=> $ao_included,
        'addons_share_rebuys' => $ao_shared ? 1 : 0,
        'buyin_total'    => $buyin_total,
        'rebuy_total'    => $rebuy_total,
        'addon_total'    => $addon_total,
        'pool_total'     => $pool_total,
        // Rides with the pool so every screen that turns a percentage into
        // dollars has the rounding step beside the number it applies to.
        'payout_round'   => pk_payout_round_clean($s['payout_round'] ?? 0),
        'box_float'      => $box_float,
        'box_in'         => $box_in,
        'box_out'        => $box_out,
        'box_tickets_paid' => $ticket_cover,
        'box_jackpot'    => $box_jackpot,
        'box_tickets'    => $ticket_withheld,
        'box_tips'       => $box_tips,
        'box_expected'   => $box_float + $box_in - $box_out + $box_tips,
        'box_counted'    => ($s['cash_counted'] ?? null) === null ? null : (int)$s['cash_counted'],
        'cashed_out'     => (int)$r['cashed_out'],
        'total_cash_out' => (int)$r['total_cash_out'],
        'total_cash_in'  => (int)$r['total_cash_in'],
        'starting_chips' => (int)($s['starting_chips'] ?? 0),
        'addon_chips'    => (int)($s['addon_chips'] ?? 0),
        'chips_in_play'  => ($s['game_type'] === 'tournament')
            ? ((int)$r['total_buyins'] + (int)$r['total_rebuys']) * (int)($s['starting_chips'] ?? 0)
              + (int)$r['total_addons'] * (int)($s['addon_chips'] ?? 0)
            : 0,
    ];
}

// Sync invitees from event_invites into poker_players.
//
// Runs on every refresh of the check-in console and of Game Day (get_session,
// every 10 seconds from every open screen), so it must cost nothing when
// nothing changed. It used to run one UPDATE per guest on every call whether
// or not anything differed: a 16-player game with two screens open was about
// 200 commits a minute, and those commits are what made other requests fail
// with "database is locked" (see db_append() in db.php for how). Now it works
// out what differs first and returns without writing when nothing does.
//
// Returns the number of rows changed; -1 when there was something to save and
// it could not be saved this time (the database was locked). That heals
// itself: the next call works it out again.
function sync_invitees($db, $session_id, $event_id): int {
    $ops = sync_invitees_plan($db, $session_id, $event_id);
    if (!$ops) return 0;

    // Inside a caller's transaction the changes ride in it. Otherwise they
    // get one of their own, taken for writing up front (BEGIN IMMEDIATE waits
    // its turn; a plain BEGIN that reads first would be refused instead), and
    // the plan is made AGAIN inside it: poker_players has no unique index on
    // the name, so two screens that both saw a new guest would otherwise both
    // insert them.
    $own = !$db->inTransaction();
    try {
        if ($own) {
            $db->exec('BEGIN IMMEDIATE');
            $ops = sync_invitees_plan($db, $session_id, $event_id);
        }
        $changed = sync_invitees_apply($db, $session_id, $ops);
        if ($own) $db->exec('COMMIT');
        return $changed;
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) { try { $db->exec('ROLLBACK'); } catch (Throwable $e2) {} }
        if ($own && db_is_lock_error($e)) {
            error_log('GameNight: sync_invitees could not save for session id=' . (int)$session_id . ' (database is locked); the next refresh works it out again');
            return -1;
        }
        throw $e;
    }
}

// What sync_invitees() has to change, as a list of operations, reading only.
// Both reads are taken to the end (fetchAll), so nothing is left open.
function sync_invitees_plan($db, $session_id, $event_id): array {
    // Every row of the session, removed ones too, so a removed player is not re-added.
    $st = $db->prepare('SELECT id, LOWER(display_name) AS dn, rsvp, removed, held_out FROM poker_players WHERE session_id = ?');
    $st->execute([$session_id]);
    $rows = $st->fetchAll();
    $existingNames = array_column($rows, 'dn');

    // Approved AND pending invitees, so the host can see pending players in
    // checkin.php and approve or deny them. Denied rows stay hidden.
    // The account, if any, is the invite's own user_id (set by the host at
    // write time), never a name match: the roster row's user_id is what a
    // player's results and tickets attach to.
    // A guest held for a later wave of invitations is not on the roster. One
    // who was on it before being held is taken off and marked (held_out), and
    // comes back, answered or not, once invited; a player the host removed
    // comes back only by saying yes.
    $st = $db->prepare("SELECT ei.username, LOWER(ei.username) AS ln, ei.rsvp, ei.user_id, ei.approval_status FROM event_invites ei WHERE ei.event_id = ? AND ei.approval_status IN ('approved', 'pending', 'held') GROUP BY LOWER(ei.username)");
    $st->execute([$event_id]);
    $invites = []; $heldNames = [];
    foreach ($st->fetchAll() as $inv) {
        if ($inv['approval_status'] === 'held') $heldNames[$inv['ln']] = true;
        else $invites[] = $inv;
    }

    $ops = [];
    $invitedNames = [];
    foreach ($invites as $inv) {
        $invitedNames[] = strtolower($inv['username']);
        if (!in_array(strtolower($inv['username']), $existingNames)) {
            $ops[] = ['insert', $inv['user_id'], $inv['username'], $inv['rsvp']];
            continue;
        }
        foreach ($rows as $r) {
            if ($r['dn'] !== $inv['ln']) continue;
            // A removed player who RSVPs yes again comes back; so does one
            // who was only off the roster while held for a later wave.
            if ((string)$r['removed'] === '1' && ($inv['rsvp'] === 'yes' || (string)$r['held_out'] === '1')) $ops[] = ['unremove', (int)$r['id'], $inv['rsvp']];
            elseif ($r['rsvp'] !== $inv['rsvp'])                         $ops[] = ['rsvp', (int)$r['id'], $inv['rsvp']];
        }
    }
    // Soft-remove an active player whose invite was deleted or denied. Only
    // rows that are plainly active (removed = 0), as the query this replaces
    // selected them, so an already-removed row is never touched.
    foreach ($rows as $r) {
        if ((string)$r['removed'] === '0' && !in_array($r['dn'], $invitedNames)) $ops[] = [isset($heldNames[$r['dn']]) ? 'hold' : 'remove', (int)$r['id']];
    }
    return $ops;
}

function sync_invitees_apply($db, $session_id, array $ops): int {
    $ins   = $db->prepare('INSERT INTO poker_players (session_id, user_id, display_name, rsvp) VALUES (?, ?, ?, ?)');
    $rsvp  = $db->prepare('UPDATE poker_players SET rsvp = ? WHERE id = ?');
    $back  = $db->prepare('UPDATE poker_players SET removed = 0, held_out = 0, rsvp = ? WHERE id = ?');
    $gone  = $db->prepare('UPDATE poker_players SET removed = 1 WHERE id = ?');
    $hold  = $db->prepare('UPDATE poker_players SET removed = 1, held_out = 1 WHERE id = ?');
    foreach ($ops as $op) {
        switch ($op[0]) {
            case 'insert':   $ins->execute([$session_id, $op[1], $op[2], $op[3]]); break;
            case 'rsvp':     $rsvp->execute([$op[2], $op[1]]); break;
            case 'unremove': $back->execute([$op[2], $op[1]]); break;
            case 'remove':   $gone->execute([$op[1]]); break;
            case 'hold':     $hold->execute([$op[1]]); break;
        }
    }
    return count($ops);
}

// Get all players for a session (excludes removed players), with approval_status from event_invites
function get_players($db, $session_id) {
    // known_as: the name the event's league knows the player by (v1.13.0),
    // shown beside the roster name on the console; NULL off a league event.
    // known_first: the league shows it first, screen name in the tag (v1.58.0).
    // A typed-in guest who is one of the league's pending contacts gets that
    // contact's known-as name, matched on the name the league typed (v1.58.0).
    $stmt = $db->prepare("SELECT pp.*, COALESCE(ei.approval_status, 'approved') as approval_status,
               COALESCE(NULLIF(TRIM(lm.known_as), ''), (SELECT TRIM(lp.known_as) FROM league_members lp
                    WHERE pp.user_id IS NULL AND lp.league_id = e.league_id AND lp.user_id IS NULL
                      AND LOWER(TRIM(lp.contact_name)) = LOWER(TRIM(pp.display_name)) AND TRIM(COALESCE(lp.known_as, '')) <> '' LIMIT 1)) AS known_as,
               COALESCE(lg.known_as_first, 0) AS known_first
        FROM poker_players pp
        LEFT JOIN poker_sessions ps ON ps.id = pp.session_id
        LEFT JOIN events e ON e.id = ps.event_id
        LEFT JOIN leagues lg ON lg.id = e.league_id
        LEFT JOIN event_invites ei ON ei.event_id = ps.event_id AND LOWER(ei.username) = LOWER(pp.display_name) AND ei.occurrence_date IS NULL
        LEFT JOIN league_members lm ON lm.league_id = e.league_id AND lm.user_id = pp.user_id AND pp.user_id IS NOT NULL
        WHERE pp.session_id = ? AND pp.removed = 0
        ORDER BY pp.eliminated ASC, LOWER(pp.display_name) ASC");
    $stmt->execute([$session_id]);
    return $stmt->fetchAll();
}

// Pick a random open seat at a table. If the table is over-capacity, add one more seat.
function pick_random_seat(PDO $db, int $session_id, int $table_number): int {
    $sess = $db->prepare('SELECT seats_per_table FROM poker_sessions WHERE id = ?');
    $sess->execute([$session_id]);
    $seats_per_table = (int)($sess->fetchColumn() ?: 8);
    $sess->closeCursor();

    $occupied = $db->prepare('SELECT seat_number FROM poker_players WHERE session_id = ? AND table_number = ? AND removed = 0 AND seat_number IS NOT NULL');
    $occupied->execute([$session_id, $table_number]);
    $taken = array_map('intval', $occupied->fetchAll(PDO::FETCH_COLUMN));

    $all_seats = range(1, $seats_per_table);
    $open = array_values(array_diff($all_seats, $taken));

    if (empty($open)) {
        // Over-sitting: add one more seat beyond current max
        return max($seats_per_table, empty($taken) ? 0 : max($taken)) + 1;
    }
    return $open[array_rand($open)];
}

// Auto-assign a player to the table with fewest active players
function auto_assign_table($db, $session_id, $player_id): ?int {
    $sess = $db->prepare('SELECT num_tables, auto_assign_tables, seats_per_table FROM poker_sessions WHERE id = ?');
    $sess->execute([$session_id]);
    $s = $sess->fetch();
    // Each lookup here is finished before the seat is saved: a read left open
    // makes that save fail at once when another screen is saving (see
    // db_append() in db.php), which left a player bought in with no seat.
    $sess->closeCursor();
    if (!$s || !(int)$s['auto_assign_tables']) return null;

    // Single table: just assign to table 1
    if ((int)$s['num_tables'] <= 1) {
        $cur = $db->prepare('SELECT table_number FROM poker_players WHERE id = ?');
        $cur->execute([$player_id]);
        $row = $cur->fetch();
        $cur->closeCursor();
        if ($row && $row['table_number'] !== null) return (int)$row['table_number'];
        $seat = pick_random_seat($db, $session_id, 1);
        $db->prepare('UPDATE poker_players SET table_number = 1, seat_number = ? WHERE id = ?')->execute([$seat, $player_id]);
        return 1;
    }

    // Check if player already has a table
    $cur = $db->prepare('SELECT table_number FROM poker_players WHERE id = ?');
    $cur->execute([$player_id]);
    $row = $cur->fetch();
    $cur->closeCursor();
    if ($row && $row['table_number'] !== null) return (int)$row['table_number'];

    $num = (int)$s['num_tables'];
    $maxSeats = (int)($s['seats_per_table'] ?: 8);

    // Count active players per table
    $counts = $db->prepare('SELECT table_number, COUNT(*) as cnt FROM poker_players WHERE session_id = ? AND removed = 0 AND eliminated = 0 AND table_number IS NOT NULL GROUP BY table_number');
    $counts->execute([$session_id]);
    $map = [];
    for ($t = 1; $t <= $num; $t++) $map[$t] = 0;
    foreach ($counts->fetchAll() as $r) {
        $tn = (int)$r['table_number'];
        if ($tn >= 1 && $tn <= $num) $map[$tn] = (int)$r['cnt'];
    }

    // Find table with fewest players that isn't full
    $minTable = null;
    $minCount = PHP_INT_MAX;
    for ($t = 1; $t <= $num; $t++) {
        if ($map[$t] < $maxSeats && $map[$t] < $minCount) {
            $minCount = $map[$t];
            $minTable = $t;
        }
    }

    // All tables full — no assignment
    if ($minTable === null) return null;

    // Random open seat at that table
    $seat = pick_random_seat($db, $session_id, $minTable);
    $db->prepare('UPDATE poker_players SET table_number = ?, seat_number = ? WHERE id = ?')->execute([$minTable, $seat, $player_id]);
    return $minTable;
}

// Rebalance active players across tables — only move when difference > 1
// Protected players (Button, SB, BB) are never moved from their table
function rebalance_tables($db, $session_id, array $protected_ids = []): array {
    $sess = $db->prepare('SELECT num_tables, seats_per_table FROM poker_sessions WHERE id = ?');
    $sess->execute([$session_id]);
    $s = $sess->fetch();
    $sess->closeCursor();
    if (!$s) return [];

    // Single table: assign all unassigned players to table 1 with random seats
    if ((int)$s['num_tables'] <= 1) {
        $moves = [];
        // cash_out IS NOT NULL means they left the table (set_cashout nulls their
        // seat), and a cash game never sets `eliminated` — without this the
        // balancer walks cashed-out players straight back into a seat. Only the
        // cash flows ever write cash_out, so the clause is a no-op for tournaments.
        $unassigned = $db->prepare('SELECT id, display_name FROM poker_players WHERE session_id = ? AND removed = 0 AND eliminated = 0 AND bought_in = 1 AND cash_out IS NULL AND table_number IS NULL');
        $unassigned->execute([$session_id]);
        foreach ($unassigned->fetchAll() as $p) {
            $seat = pick_random_seat($db, $session_id, 1);
            $db->prepare('UPDATE poker_players SET table_number = 1, seat_number = ? WHERE id = ?')->execute([$seat, $p['id']]);
            $moves[] = ['player_id' => (int)$p['id'], 'display_name' => $p['display_name'], 'old_table' => null, 'new_table' => 1];
        }
        return $moves;
    }

    $num = (int)$s['num_tables'];

    $players = $db->prepare('SELECT id, display_name, table_number, seat_number FROM poker_players WHERE session_id = ? AND removed = 0 AND eliminated = 0 AND bought_in = 1 AND cash_out IS NULL ORDER BY table_number, seat_number, id');
    $players->execute([$session_id]);
    $all = $players->fetchAll();

    $totalPlayers = count($all);
    if ($totalPlayers === 0) return [];

    // Group players by table, separating protected and movable
    $byTable = [];
    $unassigned = [];
    for ($t = 1; $t <= $num; $t++) $byTable[$t] = [];
    foreach ($all as $p) {
        $tn = ($p['table_number'] !== null && $p['table_number'] !== '') ? (int)$p['table_number'] : null;
        if ($tn !== null && $tn >= 1 && $tn <= $num) {
            $byTable[$tn][] = $p;
        } else {
            $unassigned[] = $p;
        }
    }

    // Assign unassigned players to the smallest table
    foreach ($unassigned as $p) {
        $minT = 1; $minC = count($byTable[1]);
        for ($t = 2; $t <= $num; $t++) {
            if (count($byTable[$t]) < $minC) { $minC = count($byTable[$t]); $minT = $t; }
        }
        $byTable[$minT][] = $p;
    }

    // Balance: move from biggest to smallest while difference > 1
    // Only move non-protected players, starting from behind the button (end of array)
    $maxIter = $totalPlayers * 2; // safety limit
    $iter = 0;
    $changed = true;
    while ($changed && $iter < $maxIter) {
        $changed = false;
        $iter++;
        // Find biggest and smallest tables
        $maxT = 1; $minT = 1;
        for ($t = 1; $t <= $num; $t++) {
            if (count($byTable[$t]) > count($byTable[$maxT])) $maxT = $t;
            if (count($byTable[$t]) < count($byTable[$minT])) $minT = $t;
        }
        if (count($byTable[$maxT]) - count($byTable[$minT]) <= 1) break;

        // Find a movable (non-protected) player from the biggest table
        // Search from end of array (behind the button)
        $movedOne = false;
        for ($i = count($byTable[$maxT]) - 1; $i >= 0; $i--) {
            if (!in_array((int)$byTable[$maxT][$i]['id'], $protected_ids, true)) {
                $p = $byTable[$maxT][$i];
                array_splice($byTable[$maxT], $i, 1);
                $byTable[$minT][] = $p;
                $movedOne = true;
                $changed = true;
                break;
            }
        }
        // If all players at this table are protected, stop
        if (!$movedOne) break;
    }

    // Write back with random seat assignment and track moves
    $moves = [];
    $update = $db->prepare('UPDATE poker_players SET table_number = ?, seat_number = ? WHERE id = ?');
    foreach ($byTable as $t => $tPlayers) {
        foreach ($tPlayers as $p) {
            $oldTable = ($p['table_number'] !== null && $p['table_number'] !== '') ? (int)$p['table_number'] : null;
            $seat = pick_random_seat($db, $session_id, $t);
            $update->execute([$t, $seat, $p['id']]);
            if ($oldTable === null || $oldTable !== $t) {
                $moves[] = ['player_id' => (int)$p['id'], 'display_name' => $p['display_name'], 'old_table' => $oldTable, 'new_table' => $t];
            }
        }
    }

    return $moves;
}

/* ── Rounded payouts ─────────────────────────────────────────────────────
 * A host pays out in bills, not in $298 and $186. With a rounding step set,
 * every place but the first is rounded to the nearest step and first place
 * takes whatever is left of the money the percentages assigned, so the prizes
 * always add up to exactly what they did unrounded: nothing is created and
 * nothing goes missing. When the assigned money is itself a multiple of the
 * step (the usual case: $5 buy-ins, 100% paid out) first place lands on the
 * step as well.
 *
 * pkPayoutAmounts() in pk-payouts.js is this function's twin and must stay
 * identical: the screens show what this one records.
 *
 * $rows: payout rows with 'place' and 'percentage'. Returns [place => cents]. */
const PK_PAYOUT_ROUND_STEPS = [0, 500, 1000, 2000];
function pk_payout_round_clean($v): int {
    $v = (int)$v;
    return in_array($v, PK_PAYOUT_ROUND_STEPS, true) ? $v : 0;
}
function pk_payout_amounts(int $poolTotal, array $rows, int $step): array {
    $raw = [];
    foreach ($rows as $r) {
        $place = (int)($r['place'] ?? 0);
        $pct   = (float)($r['percentage'] ?? 0);
        if ($place > 0) $raw[$place] = $pct > 0 ? (int)round($poolTotal * $pct / 100) : 0;
    }
    $step = pk_payout_round_clean($step);
    if ($step <= 0 || $poolTotal <= 0) return $raw;
    ksort($raw);
    $first = null;
    foreach ($raw as $place => $amt) { if ($amt > 0) { $first = $place; break; } }
    if ($first === null) return $raw;
    $out = $raw; $others = 0;
    foreach ($raw as $place => $amt) {
        if ($place === $first || $amt <= 0) continue;
        $out[$place] = intdiv($amt + intdiv($step, 2), $step) * $step;
        $others += $out[$place];
    }
    $out[$first] = array_sum($raw) - $others;
    // A pool too small to round (first place would fall below second, or
    // below nothing at all) is paid exactly instead.
    foreach ($out as $place => $amt) {
        if ($place !== $first && $amt > $out[$first]) return $raw;
    }
    return $out[$first] > 0 ? $out : $raw;
}

// Get payouts for a session
function get_payouts($db, $session_id) {
    $stmt = $db->prepare('SELECT * FROM poker_payouts WHERE session_id = ? ORDER BY place ASC');
    $stmt->execute([$session_id]);
    return $stmt->fetchAll();
}

// Persist tournament winnings: recompute every player's payout (cents), points,
// and bounty tallies from the session's reward structure and current standings.
// Called whenever standings or the structure change so the poker_players columns
// always match what the screen shows — they're the durable record stats read.
// Idempotent; safe to re-run. No-op for cash games (cash_out is their record).
// NOT covered here: ticket issuance (not recompute-safe) — see pk_finish_session().
function pk_apply_tournament_payouts($db, $session_id) {
    $sess = $db->prepare('SELECT game_type, bounty_amount, bounty_points, bounty_optional, payout_round FROM poker_sessions WHERE id = ?');
    $sess->execute([$session_id]);
    $s = $sess->fetch();
    $sess->closeCursor();
    if (($s['game_type'] ?? '') !== 'tournament') return;
    $bountyAmt = (int)($s['bounty_amount'] ?? 0);
    $bountyPts = (int)($s['bounty_points'] ?? 0);
    $bountyOpt = (int)($s['bounty_optional'] ?? 0) === 1;

    $poolTotal = (int)(calc_pool($db, $session_id)['pool_total'] ?? 0);
    $pctByPlace = [];
    $ptsByPlace = [];
    $payoutRows = get_payouts($db, $session_id);
    foreach ($payoutRows as $po) {
        $pctByPlace[(int)$po['place']] = (float)$po['percentage'];
        $ptsByPlace[(int)$po['place']] = (int)($po['points'] ?? 0);
    }
    $amtByPlace = pk_payout_amounts($poolTotal, $payoutRows, (int)($s['payout_round'] ?? 0));

    // Tickets converted back to cash land in the holder's payout so the value
    // isn't lost when a target evaporates; survives every recompute.
    $converted = [];
    try {
        $cv = $db->prepare("SELECT player_id, COALESCE(SUM(value_cents), 0) AS v FROM poker_entry_tickets
                            WHERE source_session_id = ? AND status = 'converted' GROUP BY player_id");
        $cv->execute([$session_id]);
        foreach ($cv->fetchAll() as $row) $converted[(int)$row['player_id']] = (int)$row['v'];
    } catch (Exception $e) { /* pre-migration DB */ }

    // Knockout counts per eliminator — LIVE KOs (current eliminated_by links)
    // plus BANKED KOs (victims who rebought back in; the collected bounty is
    // permanent). Cash-eligible live KOs additionally require the victim's
    // head to still be payable: unclaimed in baked mode, opted-in in optional.
    $koCount = [];
    $ko = $db->prepare('SELECT eliminated_by, COUNT(*) AS n FROM poker_players
                        WHERE session_id = ? AND removed = 0 AND eliminated = 1 AND eliminated_by IS NOT NULL
                        GROUP BY eliminated_by');
    $ko->execute([$session_id]);
    foreach ($ko->fetchAll() as $row) $koCount[(int)$row['eliminated_by']] = (int)$row['n'];
    $koCash = [];
    $cashCond = $bountyOpt ? 'bounty_in = 1' : 'bounty_claimed = 0';
    $ko2 = $db->prepare("SELECT eliminated_by, COUNT(*) AS n FROM poker_players
                         WHERE session_id = ? AND removed = 0 AND eliminated = 1 AND eliminated_by IS NOT NULL AND $cashCond
                         GROUP BY eliminated_by");
    $ko2->execute([$session_id]);
    foreach ($ko2->fetchAll() as $row) $koCash[(int)$row['eliminated_by']] = (int)$row['n'];

    $players = $db->prepare('SELECT id, finish_position, payout, points, bounties_won, bounty_cash, bought_in, bounty_in,
                                    bounties_banked, bounty_cash_banked, bounty_claimed
                             FROM poker_players WHERE session_id = ? AND removed = 0');
    $players->execute([$session_id]);
    $upd = $db->prepare('UPDATE poker_players SET payout = ?, points = ?, bounties_won = ?, bounty_cash = ? WHERE id = ?');
    foreach ($players->fetchAll() as $p) {
        $pid = (int)$p['id'];
        $pos = (int)($p['finish_position'] ?? 0);
        $amt = ($pos > 0 && isset($pctByPlace[$pos])) ? (int)($amtByPlace[$pos] ?? 0) : 0;
        $amt += $converted[$pid] ?? 0;
        $kos = ($koCount[$pid] ?? 0) + (int)($p['bounties_banked'] ?? 0);
        // Cash: baked mode — winner keeps their own head-bounty unless it was
        // already claimed by a knockout they rebought through. Optional mode —
        // only bounty-pool members carry/collect (a re-entry resets bounty_in).
        $inPool  = !$bountyOpt || (int)($p['bounty_in'] ?? 0) === 1;
        $cashKos = ($inPool ? ($koCash[$pid] ?? 0) : 0) + (int)($p['bounty_cash_banked'] ?? 0);
        $keepOwn = $pos === 1 && (int)$p['bought_in'] === 1 && $inPool
                   && (!$bountyOpt ? (int)($p['bounty_claimed'] ?? 0) === 0 : true);
        $bcash = $cashKos * $bountyAmt + ($keepOwn ? $bountyAmt : 0);
        // Points per KO stay universal — they're not money.
        $pts = (($pos > 0) ? ($ptsByPlace[$pos] ?? 0) : 0) + $kos * $bountyPts;
        if ((int)$p['payout'] !== $amt || (int)$p['points'] !== $pts
            || (int)$p['bounties_won'] !== $kos || (int)$p['bounty_cash'] !== $bcash) {
            $upd->execute([$amt, $pts, $kos, $bcash, $pid]);
        }
    }
}

// A ticket holder is automatically invited to the target event (RSVP yes,
// approved — the awarded seat IS the invitation). No-op if an invite for that
// name already exists. Contact info comes from users (registered) or the
// source event's invite row (guests) so reminders can reach them.
function pk_ticket_ensure_invite($db, int $target_event_id, ?int $user_id, string $display_name, ?int $source_event_id): void {
    if ($target_event_id <= 0 || $display_name === '') return;
    try {
        $chk = $db->prepare('SELECT id, approval_status FROM event_invites WHERE event_id = ? AND LOWER(username) = LOWER(?) AND occurrence_date IS NULL');
        $chk->execute([$target_event_id, $display_name]);
        if ($have = db_one($chk)) {
            // On that event's list for a later wave, not invited yet: the seat
            // they won is the invitation, so they are in, with a Yes. (They
            // are about to be told "You won a seat", with a link that must open.)
            if (($have['approval_status'] ?? '') === 'held') {
                event_rsvp_record($db, (int)$have['id'], 'yes', ['host' => true, 'approve' => true]);
            }
            return;
        }

        $phone = null; $email = null; $username = $display_name;
        if ($user_id) {
            // The account is linked by id; its own email and phone stay on the
            // account (delivery reads them there), never copied onto the invite.
            $u = $db->prepare('SELECT username FROM users WHERE id = ?');
            $u->execute([$user_id]);
            if ($ur = db_one($u)) { $username = $ur['username']; }
        } elseif ($source_event_id) {
            $s = $db->prepare('SELECT phone, email FROM event_invites WHERE event_id = ? AND LOWER(username) = LOWER(?) LIMIT 1');
            $s->execute([$source_event_id, $display_name]);
            if ($sr = db_one($s)) { $phone = $sr['phone'] ?: null; $email = $sr['email'] ?: null; }
        }
        $db->prepare("INSERT INTO event_invites (event_id, username, user_id, phone, email, rsvp, event_role, approval_status)
                      VALUES (?, ?, ?, ?, ?, 'yes', 'invitee', 'approved')")
           ->execute([$target_event_id, $username, resolve_invite_user_id($db, $username), $phone, $email]);
    } catch (Exception $e) { /* invite is best-effort; the ticket itself is the record */ }
}

// Finish hook shared by the manual Finish button and the last-elimination
// auto-finish: locks in the recompute, then issues entry tickets exactly once
// (guarded per (source_session, place) so a re-finish never double-issues).
function pk_finish_session($db, int $session_id, int $actor_id): void {
    pk_apply_tournament_payouts($db, $session_id);

    $sess = $db->prepare('SELECT ps.game_type, ps.ticket_target_event_id, ps.jackpot_amount, ps.jackpot_optional,
                                 e.title AS src_title, e.league_id
                          FROM poker_sessions ps JOIN events e ON e.id = ps.event_id WHERE ps.id = ?');
    $sess->execute([$session_id]);
    $s = $sess->fetch();
    $sess->closeCursor();
    if (!$s || $s['game_type'] !== 'tournament') return;

    // Jackpot contribution. Delegated to pk_jackpot_sync_contribution(), which
    // banks the difference between what this game collected and what it has
    // already contributed — so a re-finish adds nothing, and a finish after a
    // mid-game hit banked part of it tops up only the rest.
    pk_jackpot_sync_contribution($db, $session_id, $actor_id);
    $target = (int)($s['ticket_target_event_id'] ?? 0);
    if ($target <= 0) return;
    $tq = $db->prepare('SELECT id, title, start_date FROM events WHERE id = ?');
    $tq->execute([$target]);
    $tev = $tq->fetch();
    $tq->closeCursor();
    if (!$tev) return;  // target vanished before finish: nothing to issue against

    $places = $db->prepare('SELECT place, ticket_cents FROM poker_payouts WHERE session_id = ? AND ticket_cents > 0');
    $places->execute([$session_id]);
    foreach ($places->fetchAll() as $pl) {
        $place = (int)$pl['place'];
        $value = (int)$pl['ticket_cents'];
        $winner = $db->prepare('SELECT id, user_id, display_name FROM poker_players
                                WHERE session_id = ? AND removed = 0 AND finish_position = ? LIMIT 1');
        $winner->execute([$session_id, $place]);
        $w = $winner->fetch();
        $winner->closeCursor();
        if (!$w) continue;
        // A place issues its ticket ONCE, whatever became of it. Excluding
        // 'converted' here meant convert-to-cash → reopen → finish minted a
        // second ticket while the converted value stayed folded into the
        // player's payout (pk_apply_tournament_payouts), creating money on
        // every cycle. Reopening deletes the still-'issued' rows, so a
        // legitimate re-finish still re-issues.
        $dupe = $db->prepare("SELECT COUNT(*) FROM poker_entry_tickets
                              WHERE source_session_id = ? AND source_place = ?");
        $dupe->execute([$session_id, $place]);
        if ((int)db_val($dupe) > 0) continue;

        $db->prepare('INSERT INTO poker_entry_tickets
                        (source_session_id, source_place, player_id, user_id, display_name, target_event_id, value_cents)
                      VALUES (?, ?, ?, ?, ?, ?, ?)')
           ->execute([$session_id, $place, (int)$w['id'], $w['user_id'] ?: null, (string)$w['display_name'], $target, $value]);
        pk_log($db, $session_id, $actor_id, 'ticket_issue', (int)$w['id'], (string)$w['display_name'], $value,
               'Entry ticket to "' . $tev['title'] . '" (' . $tev['start_date'] . ') — ' . pk_money($value) . ' for ' . pk_ordinal($place));

        // The seat comes with the guest list spot: auto-invite at the target.
        $srcEv = $db->prepare('SELECT event_id FROM poker_sessions WHERE id = ?');
        $srcEv->execute([$session_id]);
        pk_ticket_ensure_invite($db, $target, $w['user_id'] ? (int)$w['user_id'] : null,
                                (string)$w['display_name'], (int)db_val($srcEv));

        if (!empty($w['user_id'])) {
            require_once __DIR__ . '/_notifications.php';
            notify_user_direct($db, (int)$w['user_id'], 'reward_ticket',
                'You won a seat: ' . $tev['title'],
                'Your ' . pk_ordinal($place) . ' place finish in "' . $s['src_title'] . '" won a ' . pk_money($value)
                    . ' entry ticket to "' . $tev['title'] . '" on ' . $tev['start_date'] . '. Show the host at buy-in.',
                '/event.php?id=' . $target,
                'You won a ' . pk_money($value) . ' entry to "' . $tev['title'] . '" (' . $tev['start_date'] . ')! ' . get_site_url() . '/event.php?id=' . $target);
        }
    }
}

// Reopen hook: a finished game can only reopen if none of its tickets were
// redeemed at the target yet. Issued tickets are deleted (and re-issued on the
// next finish); converted ones survive so their cash stays in the recompute.
// Returns ['ok' => true] or ['ok' => false, 'error' => ...].
function pk_unfinish_session($db, int $session_id, int $actor_id): array {
    try {
        // Blocks on a ticket that is redeemed, and also on one that is merely
        // RELEASED mid-correction at its target (status back to 'issued' but
        // still carrying its redeemed_session_id breadcrumb). Otherwise a host
        // un-buying a player at the target would silently unlock this reopen,
        // which deletes the ticket out from under a seat that is about to be
        // restored.
        $q = $db->prepare("SELECT COUNT(*) FROM poker_entry_tickets
                           WHERE source_session_id = ?
                             AND (status = 'redeemed'
                                  OR (status = 'issued' AND redeemed_session_id IS NOT NULL))");
        $q->execute([$session_id]);
        if ((int)db_val($q) > 0) {
            return ['ok' => false, 'error' => 'A ticket from this game is in use at its target event. Resolve it there before reopening.'];
        }
        // Reverse this session's jackpot contributions so a re-finish re-adds
        // them from the (possibly changed) final buy-in count. Guard first: if
        // a hit already paid those contributions out, the money is physically
        // gone and reversing would overdraw the fund — block the reopen.
        $jc = $db->prepare("SELECT l.id, l.jackpot_id, l.amount FROM league_jackpot_log l
                            WHERE l.session_id = ? AND l.event_type = 'contribution' AND l.voided = 0");
        $jc->execute([$session_id]);
        $jrows = $jc->fetchAll();
        foreach ($jrows as $row) {
            $bal = $db->prepare('SELECT balance FROM league_jackpots WHERE id = ?');
            $bal->execute([(int)$row['jackpot_id']]);
            if ((int)db_val($bal) < (int)$row['amount']) {
                return ['ok' => false, 'error' => 'A jackpot hit already paid out this game\'s contributions — the fund would go negative. Resolve the jackpot before reopening.'];
            }
        }
        foreach ($jrows as $row) {
            $db->prepare('UPDATE league_jackpots SET balance = balance - ? WHERE id = ?')
               ->execute([(int)$row['amount'], (int)$row['jackpot_id']]);
            $db->prepare('DELETE FROM league_jackpot_log WHERE id = ?')->execute([(int)$row['id']]);
            pk_log($db, $session_id, $actor_id, 'jackpot', null, null, -(int)$row['amount'],
                   'Jackpot contribution reversed (game reopened) — ' . pk_money((int)$row['amount']));
        }
        $q = $db->prepare("SELECT id, player_id, display_name, value_cents FROM poker_entry_tickets
                           WHERE source_session_id = ? AND status = 'issued'");
        $q->execute([$session_id]);
        foreach ($q->fetchAll() as $t) {
            $db->prepare('DELETE FROM poker_entry_tickets WHERE id = ?')->execute([(int)$t['id']]);
            pk_log($db, $session_id, $actor_id, 'ticket_void', (int)$t['player_id'], (string)$t['display_name'],
                   -(int)$t['value_cents'], 'Entry ticket voided (game reopened) — ' . pk_money((int)$t['value_cents']));
        }
    } catch (Exception $e) { /* pre-migration DB */ }
    return ['ok' => true];
}

// ─── Per-session activity log ──────────────────────────────
// Format cents as a short dollar string, dropping ".00" on whole amounts
// (matches the front-end formatMoney() in checkin.php).
function pk_money($cents): string {
    $v = (int)$cents / 100;
    return '$' . ($v == (int)$v ? number_format($v, 0) : number_format($v, 2));
}

// Format an integer place as an ordinal (1 -> 1st, 2 -> 2nd, 3 -> 3rd …).
function pk_ordinal(int $n): string {
    $abs = abs($n) % 100;
    if ($abs >= 11 && $abs <= 13) return $n . 'th';
    switch (abs($n) % 10) {
        case 1: return $n . 'st';
        case 2: return $n . 'nd';
        case 3: return $n . 'rd';
        default: return $n . 'th';
    }
}

// Append one entry to a session's activity log. Append-only — never updated
// or deleted. $amount is in cents where relevant (else null); $detail is a
// pre-formatted human-readable sentence.
function pk_log($db, int $session_id, ?int $user_id, string $event_type, ?int $player_id, ?string $player_name, ?int $amount, string $detail): void {
    // Strip control chars to prevent log injection (same as db_log_activity).
    $detail = preg_replace('/[\x00-\x1F\x7F]/', '', $detail);
    // Through db_append(): the game log is append-only and a line of it must
    // not be lost, nor answer an error for an action already saved, because
    // the caller still had a read open (an elimination lost its line that way).
    db_append(
        'INSERT INTO poker_session_log (session_id, user_id, event_type, player_id, player_name, amount, detail)
         VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$session_id, $user_id, $event_type, $player_id, $player_name, $amount, $detail]
    );
}

// Read a session's log newest-first, with created_at converted from UTC to the
// site timezone and formatted for display (mirrors admin_activity_snapshot).
function get_session_log($db, int $session_id, int $limit = 200): array {
    $stmt = $db->prepare(
        'SELECT psl.id, psl.event_type, psl.player_id, psl.player_name, psl.amount,
                psl.detail, psl.created_at, psl.voided, u.username AS actor
         FROM poker_session_log psl
         LEFT JOIN users u ON u.id = psl.user_id AND psl.user_id > 0
         WHERE psl.session_id = ? ORDER BY psl.id DESC LIMIT ?'
    );
    $stmt->execute([$session_id, $limit]);
    return _pk_log_decorate($stmt->fetchAll(PDO::FETCH_ASSOC));
}

// Money/buy-in entries for ONE player, for the per-player ledger modal. Newest-first,
// includes voided rows (shown struck-through). Only the entry types a manager can clear.
const PK_LEDGER_TYPES = ['buyin', 'cashin', 'rebuy', 'addon', 'cashout'];
function get_player_ledger($db, int $session_id, int $player_id): array {
    $ph = implode(',', array_fill(0, count(PK_LEDGER_TYPES), '?'));
    $stmt = $db->prepare(
        "SELECT psl.id, psl.event_type, psl.amount, psl.detail, psl.created_at, psl.voided,
                u.username AS actor
         FROM poker_session_log psl
         LEFT JOIN users u ON u.id = psl.user_id AND psl.user_id > 0
         WHERE psl.session_id = ? AND psl.player_id = ? AND psl.event_type IN ($ph)
         ORDER BY psl.id DESC"
    );
    $stmt->execute(array_merge([$session_id, $player_id], PK_LEDGER_TYPES));
    return _pk_log_decorate($stmt->fetchAll(PDO::FETCH_ASSOC));
}

// Shared: add a display `time` (UTC -> site tz) and a non-empty `actor` to log rows.
function _pk_log_decorate(array $rows): array {
    $utc = new DateTimeZone('UTC');
    try { $tz = new DateTimeZone(get_setting('timezone', 'UTC')); } catch (Throwable $e) { $tz = $utc; }
    $out = [];
    foreach ($rows as $r) {
        try {
            $dt = new DateTime((string)$r['created_at'], $utc);
            $time = (clone $dt)->setTimezone($tz)->format('g:i A'); // server-tz fallback
            $r['time_ts'] = $dt->format('c');                       // UTC ISO8601 for client-local rendering
        } catch (Throwable $e) {
            $time = (string)$r['created_at'];
            $r['time_ts'] = null;
        }
        $r['time'] = $time;
        $r['actor'] = $r['actor'] ?: 'system';
        $out[] = $r;
    }
    return $out;
}

/* ── Preset drift ────────────────────────────────────────────────────────────
 * "This game came from preset X, and I have since changed it" is the question
 * the check-in Setup bar answers. It is computed, never stored: a stored
 * fingerprint taken at load time would go stale the moment the preset itself
 * was edited, and would then report drift the host never caused.
 *
 * Only the sections the preset ACTUALLY STORES are compared. Presets predate
 * several of these fields, so a legacy row carries no game_config, no blind
 * schedule and no timer config — comparing those would mark every old preset
 * permanently modified. Absent section in the preset means "not its business".
 */

function pk_preset_places(PDO $db, string $table, string $col, int $id): array {
    $q = $db->prepare("SELECT place, percentage, points, ticket_cents, prize_label
                       FROM $table WHERE $col = ? ORDER BY place");
    $q->execute([$id]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = [
            (int)$r['place'],
            round((float)$r['percentage'], 2),
            (int)($r['points'] ?? 0),
            (int)($r['ticket_cents'] ?? 0),
            (string)($r['prize_label'] ?? ''),
        ];
    }
    return $out;
}

/* The session's live blind schedule in the same shape a preset stores. */
/* The session's own blind schedule, or [] when it has not saved one. With
 * $effective, a session without one falls back to the site default preset,
 * which is what the timer (timer_dl.php, timer_classic.php) and the Blinds
 * pane (event_setup_dl.php get_blinds) run and show for it: the schedule the
 * game actually plays. finaltable_blind_levels() keeps the plain form, since
 * it does its own fallback and wants the default's name with it. */
function pk_session_blind_levels(PDO $db, int $session_id, bool $effective = false): array {
    $t = $db->prepare('SELECT preset_id FROM timer_state WHERE session_id = ?');
    $t->execute([$session_id]);
    $pid = (int)($t->fetchColumn() ?: 0);
    $t->closeCursor();
    if (!$pid && $effective) {
        $d = $db->prepare('SELECT id FROM blind_presets WHERE is_default = 1 AND session_id IS NULL ORDER BY id LIMIT 1');
        $d->execute();
        $pid = (int)($d->fetchColumn() ?: 0);
        $d->closeCursor();
    }
    if (!$pid) return [];
    $l = $db->prepare('SELECT small_blind, big_blind, ante, duration_minutes, is_break
                       FROM blind_preset_levels WHERE preset_id = ? ORDER BY level_number');
    $l->execute([$pid]);
    return pk_clean_blind_levels($l->fetchAll(PDO::FETCH_ASSOC));
}

/* True when the session no longer matches the preset it was set up from. */
function pk_preset_is_modified(PDO $db, array $struct, array $sess): bool {
    $session_id = (int)$sess['id'];

    // 1. Payout / reward rows.
    if (pk_preset_places($db, 'payout_structure_places', 'structure_id', (int)$struct['id'])
        !== pk_preset_places($db, 'poker_payouts', 'session_id', $session_id)) return true;

    // 2. Session-level reward recipe (bounty / jackpot).
    $hasRecipe = $struct['bounty_amount'] !== null || $struct['bounty_points'] !== null
              || $struct['jackpot_amount'] !== null;
    if ($hasRecipe) {
        if ((int)$struct['bounty_amount'] !== (int)$sess['bounty_amount']) return true;
        if ((int)$struct['bounty_points'] !== (int)$sess['bounty_points']) return true;
        // A jackpot is a league fund: load_payout_structure zeroes it for a
        // non-league event, so a mismatch there is the loader's doing, not the
        // host's. Compare only what could actually have been applied.
        $ev = $db->prepare('SELECT league_id FROM events WHERE id = ?');
        $ev->execute([(int)$sess['event_id']]);
        $wantJp = (int)$ev->fetchColumn() ? (int)$struct['jackpot_amount'] : 0;
        $ev->closeCursor();
        if ($wantJp !== (int)$sess['jackpot_amount']) return true;
    }

    // 3. Game tab, key by key — only the keys the preset captured.
    if (!empty($struct['game_config'])) {
        $gc = json_decode((string)$struct['game_config'], true) ?: [];
        foreach ($gc as $k => $v) {
            if (!array_key_exists($k, $sess)) continue;
            if ((int)$v !== (int)$sess[$k]) return true;
        }
    }

    // 4. Blind schedule, against what the game actually runs. A game that has
    // never saved its own schedule plays the site default, and the Blinds pane
    // shows that default as its grid, so Save as… captures it; comparing with
    // the session's SAVED schedule (none) read every such preset as MODIFIED
    // the moment it was made.
    if (!empty($struct['blind_levels'])) {
        $want = pk_clean_blind_levels(json_decode((string)$struct['blind_levels'], true));
        if ($want !== pk_session_blind_levels($db, $session_id, true)) return true;
    }

    // 5. Timer settings.
    if (!empty($struct['timer_config'])) {
        $tc = json_decode((string)$struct['timer_config'], true) ?: [];
        $t  = $db->prepare('SELECT use_beta, layout_id, layout_builtin FROM timer_state WHERE session_id = ?');
        $t->execute([$session_id]);
        $row = $t->fetch(PDO::FETCH_ASSOC) ?: ['use_beta' => 0, 'layout_id' => null, 'layout_builtin' => null];
        $t->closeCursor();
        if ((int)!empty($tc['use_beta']) !== (int)($row['use_beta'] ?? 0)) return true;
        if ((int)($tc['layout_id'] ?? 0) !== (int)($row['layout_id'] ?? 0)) return true;
        if ((string)($tc['layout_builtin'] ?? '') !== (string)($row['layout_builtin'] ?? '')) return true;
    }

    // 6. Chip set. It rides on its OWN column rather than inside game_config, so
    // the key-by-key pass above cannot see it: leaving it out meant changing
    // only the chips left the bar reading "unchanged" and the Save preset
    // button disabled, with nowhere for the edit to go.
    //
    // Compared UNCONDITIONALLY, unlike the sections above. They skip a field the
    // preset never captured, because a null there means "written before this
    // existed" and should not force a permanent diff. Chips are the opposite
    // case: every preset that predates the feature has a null, and adding chips
    // to one is precisely what a host wants to do — guarding on it left the
    // button disabled for every preset anyone actually owns. Two empty sets
    // still clean to the same thing, so this cannot invent a difference.
    if (pk_clean_chip_set($struct['chip_set'] ?? null) !== pk_clean_chip_set($sess['chip_set'] ?? null)) return true;

    return false;
}

/* A payout structure the user may see: the site default, a global one, their
 * own, or one shared with a league they belong to (the list's filter), or any
 * for an admin. Null otherwise. Applied where a structure is loaded by id, so
 * a number alone never reaches another host's private preset. */
function pk_payout_structure_for(PDO $db, int $structure_id, int $uid, bool $isAdmin): ?array {
    if ($structure_id <= 0) return null;
    $sql  = 'SELECT * FROM payout_structures WHERE id = ?';
    $args = [$structure_id];
    if (!$isAdmin) {
        $sql .= ' AND (is_default = 1 OR is_global = 1 OR created_by = ? OR league_id IN (SELECT league_id FROM league_members WHERE user_id = ?))';
        $args[] = $uid; $args[] = $uid;
    }
    $q = $db->prepare($sql);
    $q->execute($args);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    $q->closeCursor();
    return $row ?: null;
}

/* Who may overwrite or delete a preset. Mirrors delete_payout_structure: the
 * site default is admin-only, a global belongs to admins, a league's preset
 * to that league's CURRENT owner and managers (v1.39.0: its creator kept
 * write access after losing the role), everything else to whoever created it. */
function pk_preset_can_write(array $struct, array $user, bool $isAdmin): bool {
    if ((int)$struct['is_default']) return $isAdmin;
    if ((int)$struct['is_global'])  return $isAdmin;
    if ($isAdmin) return true;
    $lid = (int)($struct['league_id'] ?? 0);
    if ($lid > 0) return in_array(league_role($lid, (int)$user['id']), ['owner', 'manager'], true);
    return (int)$struct['created_by'] === (int)$user['id'];
}

/* ── Tournament Timer built-in layouts ───────────────────────────────────────
 * The keys of LAYOUTS in www/timer_display.js. A game can bind one of these by
 * KEY (no library copy is made), so the server has to know which keys are real.
 *
 * MIRROR OF THE JS, and the reason this is a function rather than two inline
 * arrays: the list lived inline in event_setup_dl.php and checkin_dl.php, both
 * were missed when `showcase` was added, and binding the new layout to a game
 * answered "unknown builtin layout". Adding a built-in means editing LAYOUTS in
 * timer_display.js AND this list; there is no way to derive one from the other
 * across the language boundary, so keep them adjacent in the same commit.
 */
function pk_timer_builtin_keys(): array {
    return ['classic', 'black_green', 'minimalist', 'two_column', 'showcase', 'pcf', 'cardroom'];
}
function pk_is_timer_builtin(string $key): bool {
    return in_array($key, pk_timer_builtin_keys(), true);
}

/* ── Chip set ────────────────────────────────────────────────────────────────
 * Denominations paired with a colour, shown on the timer as a legend so players
 * can see what each colour is worth — the thing everyone asks at colour-up.
 * Stored as JSON on the session (and on a preset, so it travels).
 */
function pk_clean_chip_set($chips): array {
    if (is_string($chips)) $chips = json_decode($chips, true);
    if (!is_array($chips)) return [];
    $out = [];
    foreach (array_slice($chips, 0, 12) as $c) {
        if (!is_array($c)) continue;
        // Values are money OR chips depending on the game, so the same
        // two-decimal rule the blind schedule uses applies here.
        $v = round(max(0, min(100000000, (float)($c['v'] ?? 0))), 2);
        $col = strtolower(trim((string)($c['c'] ?? '')));
        if (!preg_match('/^#[0-9a-f]{6}$/', $col)) $col = '#ffffff';
        if ($v <= 0) continue;
        $chip = ['v' => $v, 'c' => $col];
        // A photo of the real chip, for a legend that matches what is on the
        // table. Restricted to our own upload folder — never an external URL, a
        // data URI or anything with a scheme, so a chip set can never point a
        // display at another host. The colour is kept either way: it is what
        // shows if the file is later deleted.
        $img = (string)($c['img'] ?? '');
        if (preg_match('#^/uploads/timer_layouts/[A-Za-z0-9._-]{1,120}$#', $img)) $chip['img'] = $img;
        $out[] = $chip;
    }
    // Ascending by value: a legend that jumps around is harder to read than no
    // legend at all, and every physical chip tray is ordered this way.
    usort($out, function ($a, $b) { return $a['v'] <=> $b['v']; });
    return $out;
}

function pk_chip_set_json($chips): ?string {
    $clean = pk_clean_chip_set($chips);
    return $clean ? json_encode($clean) : null;
}

// ─── Helper: compute live timer state (handles countdown + auto-advance) ──
function compute_live_state($db, $timer) {
    $remaining = (int)$timer['time_remaining_seconds'];
    $level = (int)$timer['current_level'];
    $running = (int)$timer['is_running'];
    $session_id = (int)$timer['session_id'];

    // ONE reading of the clock for the whole request. Two calls to time() can
    // straddle a second boundary, and the anchor below is derived from it: two
    // screens polling either side of that boundary latched deadlines a full
    // second apart and then held them, so they disagreed forever.
    $now = time();

    if ($running && $timer['updated_at']) {
        // updated_at is stored as UTC via SQLite datetime('now') — force UTC parsing
        $elapsed = $now - strtotime($timer['updated_at'] . ' UTC');
        $remaining -= $elapsed;

        // Auto-advance levels if time ran out
        if ($remaining <= 0 && $timer['preset_id']) {
            $levels = $db->prepare('SELECT * FROM blind_preset_levels WHERE preset_id = ? ORDER BY level_number');
            $levels->execute([$timer['preset_id']]);
            $allLevels = [];
            foreach ($levels->fetchAll(PDO::FETCH_ASSOC) as $lv) {
                $allLevels[(int)$lv['level_number']] = $lv;
            }

            // Advance through levels until we consume all elapsed time
            while ($remaining <= 0) {
                $nextLevel = $level + 1;
                if (!isset($allLevels[$nextLevel])) {
                    // No more levels — stop timer
                    $running = 0;
                    $remaining = 0;
                    break;
                }
                $level = $nextLevel;
                $remaining += (int)$allLevels[$level]['duration_minutes'] * 60;
            }

            // Persist the auto-advanced state (clamp to 24h max)
            $db->prepare("UPDATE timer_state SET current_level = ?, time_remaining_seconds = ?, is_running = ?, updated_at = datetime('now') WHERE id = ?")
                ->execute([$level, max(0, min(86400, $remaining)), $running, (int)$timer['id']]);
        }
    }

    // ── Anchor ────────────────────────────────────────────────────────────
    // The countdown expressed as a CONSTANT, so a display can derive the time
    // itself instead of being told it again every poll. Being told is what made
    // the clock stutter: this function answers in whole seconds computed at
    // request time, so consecutive polls disagree by up to a second and the
    // display jumped backwards and forwards.
    //
    // ends_at is invariant between commands, which is the whole point:
    //   ends_at = time() + remaining
    //           = time() + (stored_remaining - (time() - updated_at))
    //           = updated_at + stored_remaining
    // The request time cancels out, so every poll — and every SCREEN — derives
    // the same instant. Auto-advance above rewrites the row and is therefore
    // picked up here automatically, since $remaining is already re-based.
    $ends_at_ms = ($running && $remaining > 0) ? ($now + $remaining) * 1000 : null;

    return [
        'current_level' => $level,
        'time_remaining_seconds' => max(0, $remaining),
        'is_running' => $running,
        // Running: count down to ends_at_ms. Paused: remaining_ms is the truth
        // and nothing moves. Exactly one of the two is ever non-null.
        'ends_at_ms'   => $ends_at_ms,
        'remaining_ms' => $running ? null : max(0, $remaining) * 1000,
    ];
}

// The blind level the clock is on, numbered as the display numbers it (a break
// takes a number too), for the rebuy cutoff. During a break it is the last
// blind level before the break, so "no rebuys after level 5" stays open
// through the break that follows level 5 and closes when the next level
// starts. 0 when the game has no timer yet. Reads the live clock, so a
// running timer that has rolled over is advanced here like on a display poll.
function pk_timer_blind_level($db, int $session_id): int {
    $t = $db->prepare('SELECT * FROM timer_state WHERE session_id = ?');
    $t->execute([$session_id]);
    $timer = $t->fetch(PDO::FETCH_ASSOC);
    $t->closeCursor();   // compute_live_state() saves when a level rolls over
    if (!$timer) return 0;
    $level = (int)compute_live_state($db, $timer)['current_level'];
    if (!empty($timer['preset_id'])) {
        $q = $db->prepare('SELECT level_number FROM blind_preset_levels
                           WHERE preset_id = ? AND COALESCE(is_break, 0) = 0 AND level_number <= ?
                           ORDER BY level_number DESC LIMIT 1');
        $q->execute([(int)$timer['preset_id'], $level]);
        $last = (int)$q->fetchColumn();
        $q->closeCursor();
        if ($last > 0) $level = $last;
    }
    return $level;
}
