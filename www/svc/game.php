<?php
/**
 * Service layer: the poker game. Read side (state, log, results, clock,
 * ledger). The write side moves here from checkin_dl.php action by action.
 *
 * Shapes returned here are the PUBLIC ones the API and MCP hand out: integer
 * cents with a _cents suffix, ISO timestamps, booleans as booleans. The
 * check-in console keeps reading the raw rows through checkin_dl.php.
 */

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../_poker_helpers.php';

/** The session row for an event, or null when the game has never been set up. */
function gn_game_session(PDO $db, int $event_id): ?array {
    $st = $db->prepare('SELECT * FROM poker_sessions WHERE event_id = ?');
    $st->execute([$event_id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $row ?: null;
}

function gn_session_shape(array $s): array {
    return [
        'id'         => (int)$s['id'],
        'event_id'   => (int)$s['event_id'],
        'status'     => (string)$s['status'],            // setup | active | finished
        'game_type'  => (string)($s['game_type'] ?? 'tournament'),
        'buyin_cents'  => (int)$s['buyin_amount'],
        'rebuy_cents'  => (int)$s['rebuy_amount'],
        'addon_cents'  => (int)$s['addon_amount'],
        'rebuy_allowed' => (int)$s['rebuy_allowed'] === 1,
        'addon_allowed' => (int)$s['addon_allowed'] === 1,
        'max_rebuys'    => (int)$s['max_rebuys'],
        'rebuys_included'     => (int)($s['rebuys_included'] ?? 0),
        'addons_included'     => (int)($s['addons_included'] ?? 0),
        'addons_share_rebuys' => (int)($s['addons_share_rebuys'] ?? 0) === 1,
        'rebuy_cutoff_level'  => (int)($s['rebuy_cutoff_level'] ?? 0),
        'starting_chips' => (int)$s['starting_chips'],
        'addon_chips'    => (int)($s['addon_chips'] ?? 0),
        'tables'           => (int)$s['num_tables'],
        'seats_per_table'  => (int)($s['seats_per_table'] ?? 0),
        'auto_assign_tables' => (int)($s['auto_assign_tables'] ?? 0) === 1,
        'payout_round_cents' => pk_payout_round_clean($s['payout_round'] ?? 0),
        'bounty_cents'    => (int)($s['bounty_amount'] ?? 0),
        'bounty_points'   => (int)($s['bounty_points'] ?? 0),
        'bounty_optional' => (int)($s['bounty_optional'] ?? 0) === 1,
        'jackpot_cents'    => (int)($s['jackpot_amount'] ?? 0),
        'jackpot_optional' => (int)($s['jackpot_optional'] ?? 0) === 1,
        'setup_saved' => (int)($s['setup_saved'] ?? 0) === 1,
    ];
}

/** One word for where a player stands in the game. */
function gn_player_status(array $p, string $game_type): string {
    if ((int)$p['bought_in'] !== 1) return 'not_bought_in';
    if ($game_type !== 'tournament') return $p['cash_out'] !== null ? 'cashed_out' : 'playing';
    return (int)$p['eliminated'] === 1 ? 'eliminated' : 'playing';
}

function gn_player_shape(array $p, string $game_type): array {
    $name  = (string)$p['display_name'];
    $known = (string)($p['known_as'] ?? '');
    return [
        'id'       => (int)$p['id'],
        'user_id'  => $p['user_id'] !== null ? (int)$p['user_id'] : null,
        'name'     => $name,
        'known_as' => ($known !== '' && strcasecmp($known, $name) !== 0) ? $known : null,
        'status'   => gn_player_status($p, $game_type),
        'rsvp'     => $p['rsvp'] ?? null,
        'approval_status' => (string)($p['approval_status'] ?? 'approved'),
        'bought_in' => (int)$p['bought_in'] === 1,
        'rebuys'    => (int)$p['rebuys'],
        'addons'    => (int)$p['addons'],
        'table'     => $p['table_number'] ? (int)$p['table_number'] : null,
        'seat'      => $p['seat_number'] ? (int)$p['seat_number'] : null,
        'finish_position' => $p['finish_position'] ? (int)$p['finish_position'] : null,
        'eliminated_by_player_id' => !empty($p['eliminated_by']) ? (int)$p['eliminated_by'] : null,
        'payout_cents' => (int)($p['payout'] ?? 0),
        'points'       => (int)($p['points'] ?? 0),
        'bounties_won' => (int)($p['bounties_won'] ?? 0),
        'bounty_cash_cents' => (int)($p['bounty_cash'] ?? 0),
        'in_bounty'    => (int)($p['bounty_in'] ?? 0) === 1,
        'in_jackpot'   => (int)($p['jackpot_in'] ?? 0) === 1,
        'cash_in_cents'  => (int)($p['cash_in'] ?? 0),
        'cash_out_cents' => $p['cash_out'] !== null ? (int)$p['cash_out'] : null,
        'notes'    => (string)($p['notes'] ?? ''),
    ];
}

function gn_pool_shape(array $pool, string $game_type): array {
    $out = [
        'prize_pool_cents' => (int)$pool['pool_total'],
        'gross_cents'      => (int)$pool['pool_gross'],
        'players'       => (int)$pool['total_players'],
        'bought_in'     => (int)$pool['bought_in'],
        'still_playing' => (int)$pool['still_playing'],
    ];
    if ($game_type === 'tournament') {
        $out += [
            'eliminated'   => (int)$pool['eliminated'],
            'rebuys'       => (int)$pool['total_rebuys'],
            'paid_rebuys'  => (int)$pool['paid_rebuys'],
            'addons'       => (int)$pool['total_addons'],
            'paid_addons'  => (int)$pool['paid_addons'],
            'buyin_total_cents' => (int)$pool['buyin_total'],
            'rebuy_total_cents' => (int)$pool['rebuy_total'],
            'addon_total_cents' => (int)$pool['addon_total'],
            'bounty_withheld_cents'  => (int)$pool['bounty_withheld'],
            'jackpot_withheld_cents' => (int)$pool['jackpot_withheld'],
            'ticket_withheld_cents'  => (int)$pool['ticket_withheld'],
            'chips_in_play' => (int)$pool['chips_in_play'],
        ];
    } else {
        $out += [
            'cashed_out' => (int)$pool['cashed_out'],
            'total_cash_in_cents'  => (int)$pool['total_cash_in'],
            'total_cash_out_cents' => (int)$pool['total_cash_out'],
        ];
    }
    return $out;
}

/** The payout table with the dollar amount each place pays from the pool as it stands. */
function gn_payouts_shape(array $rows, array $pool): array {
    $amts = pk_payout_amounts((int)$pool['pool_total'], $rows, (int)$pool['payout_round']);
    $out = [];
    foreach ($rows as $r) {
        $place = (int)$r['place'];
        $out[] = [
            'place'        => $place,
            'percentage'   => (float)$r['percentage'],
            'amount_cents' => (int)($amts[$place] ?? 0),
            'points'       => (int)($r['points'] ?? 0),
            'ticket_cents' => (int)($r['ticket_cents'] ?? 0),
            'label'        => (string)($r['prize_label'] ?? ''),
        ];
    }
    return $out;
}

/** Blind schedule for a session, numbered as the display numbers it (a break takes a number). */
function gn_blinds_shape(PDO $db, int $session_id): array {
    $out = [];
    foreach (pk_session_blind_levels($db, $session_id, true) as $lv) {
        $out[] = [
            'level'       => (int)$lv['level_number'],
            'is_break'    => (int)$lv['is_break'] === 1,
            'small_blind' => $lv['small_blind'] + 0,
            'big_blind'   => $lv['big_blind'] + 0,
            'ante'        => $lv['ante'] + 0,
            'minutes'     => (int)$lv['duration_minutes'],
        ];
    }
    return $out;
}

/**
 * The tournament clock, or null when the game has no timer yet. Reading a
 * running clock that has rolled past the end of its level advances it, the
 * same catch-up a display poll does.
 */
function gn_clock_shape(PDO $db, int $session_id, ?array $levels = null): ?array {
    $t = $db->prepare('SELECT * FROM timer_state WHERE session_id = ?');
    $t->execute([$session_id]);
    $timer = $t->fetch(PDO::FETCH_ASSOC);
    $t->closeCursor();   // compute_live_state() saves when a level rolls over
    if (!$timer) return null;
    $live   = compute_live_state($db, $timer);
    $levels = $levels ?? gn_blinds_shape($db, $session_id);
    $cur = $next = null;
    foreach ($levels as $lv) {
        if ($lv['level'] === (int)$live['current_level']) $cur = $lv;
        elseif ($cur !== null && $next === null) $next = $lv;
    }
    return [
        'running'           => (int)$live['is_running'] === 1,
        'level'             => (int)$live['current_level'],
        'seconds_remaining' => (int)$live['time_remaining_seconds'],
        'current'           => $cur,
        'next'              => $next,
        'levels_total'      => count($levels),
    ];
}

/**
 * Everything about a game in one read, for the host: the session, players,
 * pool, payouts with amounts, blinds and clock. Like opening the check-in
 * console, it first brings the roster level with the guest list (new invitees
 * added, RSVPs refreshed).
 * Returns game: null when the event has no game set up yet.
 */
function gn_game_state(PDO $db, array $actor, int $event_id): array {
    $ev = gn_event_guard($db, $actor, $event_id, true);
    if (isset($ev['ok'])) return $ev;
    if ((int)$ev['is_poker'] !== 1) return gn_err('not_a_poker_event', 'This event is not a poker game.', 409);

    $s = gn_game_session($db, $event_id);
    if (!$s) return gn_ok(['event_id' => $event_id, 'game' => null]);
    $sid  = (int)$s['id'];
    $type = (string)($s['game_type'] ?? 'tournament');

    if (empty($ev['cancelled_at'])) sync_invitees($db, $sid, $event_id);

    $pool    = calc_pool($db, $sid);
    $players = array_map(fn($p) => gn_player_shape($p, $type), get_players($db, $sid));
    $blinds  = $type === 'tournament' ? gn_blinds_shape($db, $sid) : [];
    $league_id = (int)($ev['league_id'] ?? 0) ?: null;

    $game = [
        'session' => gn_session_shape($s),
        'pool'    => gn_pool_shape($pool, $type),
        'players' => $players,
        'payouts' => $type === 'tournament' ? gn_payouts_shape(get_payouts($db, $sid), $pool) : [],
        'blinds'  => $blinds,
        'clock'   => $type === 'tournament' ? gn_clock_shape($db, $sid, $blinds) : null,
        'rebuy_level' => $type === 'tournament' ? pk_timer_blind_level($db, $sid) : 0,
        'timer'   => $type === 'tournament' ? gn_timer_shape($db, $sid) : null,
        'cash_box' => gn_cash_box_shape($pool, $type),
    ];
    if ($league_id && pk_can_manage_league_money($db, $league_id, (int)$actor['id'], (bool)$actor['is_admin'])) {
        $game['jackpot'] = [
            'league_id' => $league_id,
            'fund_balance_cents' => (int)pk_jackpot_balance($db, $league_id),
            'banked_from_this_game_cents' => pk_jackpot_contributed($db, $sid),
            'collected_this_game_cents'   => (int)$pool['jackpot_collected'],
        ];
    }
    return gn_ok(['event_id' => $event_id, 'cancelled' => !empty($ev['cancelled_at']), 'game' => $game]);
}

/** The game's activity log, newest first (host only). */
function gn_game_log(PDO $db, array $actor, int $event_id, int $limit = 200): array {
    $ev = gn_event_guard($db, $actor, $event_id, true);
    if (isset($ev['ok'])) return $ev;
    $s = gn_game_session($db, $event_id);
    if (!$s) return gn_err('game_not_set_up', 'This event has no game set up yet.', 404);
    $rows = get_session_log($db, (int)$s['id'], max(1, min(500, $limit)));
    return gn_ok(['event_id' => $event_id, 'entries' => array_map('gn_log_shape', $rows)]);
}

function gn_log_shape(array $r): array {
    return [
        'id'        => (int)$r['id'],
        'type'      => (string)$r['event_type'],
        'player_id' => $r['player_id'] !== null ? (int)$r['player_id'] : null,
        'player'    => $r['player_name'] ?? null,
        'amount_cents' => $r['amount'] !== null ? (int)$r['amount'] : null,
        'detail'    => (string)($r['detail'] ?? ''),
        'voided'    => (int)($r['voided'] ?? 0) === 1,
        'by'        => $r['actor'] ?? null,
        'at'        => gn_iso($r['created_at'] ?? null),
    ];
}

/** One player's money entries (buy-in, rebuy, add-on, cash in/out), newest first (host only). */
function gn_player_ledger(PDO $db, array $actor, int $event_id, int $player_id): array {
    $ev = gn_event_guard($db, $actor, $event_id, true);
    if (isset($ev['ok'])) return $ev;
    $s = gn_game_session($db, $event_id);
    if (!$s) return gn_err('game_not_set_up', 'This event has no game set up yet.', 404);
    $p = $db->prepare('SELECT id, display_name FROM poker_players WHERE id = ? AND session_id = ?');
    $p->execute([$player_id, (int)$s['id']]);
    $pl = $p->fetch(PDO::FETCH_ASSOC);
    $p->closeCursor();
    if (!$pl) return gn_err('player_not_found', 'No such player in this game.', 404);
    $rows = get_player_ledger($db, (int)$s['id'], $player_id);
    return gn_ok([
        'event_id' => $event_id, 'player_id' => $player_id, 'player' => (string)$pl['display_name'],
        'entries' => array_map(fn($r) => gn_log_shape($r + ['player_id' => $player_id, 'player_name' => $pl['display_name']]), $rows),
    ]);
}

/** The clock and blind schedule (host only). */
function gn_game_clock(PDO $db, array $actor, int $event_id): array {
    $ev = gn_event_guard($db, $actor, $event_id, true);
    if (isset($ev['ok'])) return $ev;
    $s = gn_game_session($db, $event_id);
    if (!$s) return gn_err('game_not_set_up', 'This event has no game set up yet.', 404);
    $blinds = gn_blinds_shape($db, (int)$s['id']);
    return gn_ok(['event_id' => $event_id, 'clock' => gn_clock_shape($db, (int)$s['id'], $blinds), 'blinds' => $blinds]);
}

/**
 * How a game came out: finishing order with what each player put in and took
 * home. Open to the host, and to members of the event's league (who already
 * see the same figures on the league's stats page). While the game is still
 * running it shows the standings so far.
 */
function gn_game_results(PDO $db, array $actor, int $event_id): array {
    $ev = gn_event_visible($db, $actor, $event_id);
    if (!$ev) return gn_err('event_not_found', 'No such event.', 404);
    $league_id = (int)($ev['league_id'] ?? 0);
    $is_host   = gn_can_manage_event($db, $actor, $event_id);
    if (!$is_host && !($league_id && gn_league_standing($actor, $league_id) !== null)) {
        return gn_err('results_not_available', 'Results are open to the host and to members of the event\'s league.', 403);
    }
    $s = gn_game_session($db, $event_id);
    if (!$s) return gn_err('game_not_set_up', 'This event has no game set up yet.', 404);
    $sid  = (int)$s['id'];
    $type = (string)($s['game_type'] ?? 'tournament');
    $pool = calc_pool($db, $sid);

    $rows = [];
    foreach (get_players($db, $sid) as $p) {
        if ((int)$p['bought_in'] !== 1) continue;
        if ($type === 'tournament') {
            $paid_rb = max(0, (int)$p['rebuys'] - (int)($s['rebuys_included'] ?? 0));
            $free_ao = (int)($s['addons_share_rebuys'] ?? 0) === 1
                ? max(0, (int)($s['rebuys_included'] ?? 0) - (int)$p['rebuys'])
                : (int)($s['addons_included'] ?? 0);
            $invested = (int)$s['buyin_amount'] + $paid_rb * (int)$s['rebuy_amount']
                      + max(0, (int)$p['addons'] - $free_ao) * (int)$s['addon_amount'];
            $winnings = (int)($p['payout'] ?? 0) + (int)($p['bounty_cash'] ?? 0);
        } else {
            $invested = (int)($p['cash_in'] ?? 0);
            $winnings = (int)($p['cash_out'] ?? 0);
        }
        $name = (string)$p['display_name']; $known = (string)($p['known_as'] ?? '');
        $rows[] = [
            'player_id' => (int)$p['id'],
            'user_id'   => $p['user_id'] !== null ? (int)$p['user_id'] : null,
            'name'      => $name,
            'known_as'  => ($known !== '' && strcasecmp($known, $name) !== 0) ? $known : null,
            'status'    => gn_player_status($p, $type),
            'finish_position' => $p['finish_position'] ? (int)$p['finish_position'] : null,
            'rebuys'    => (int)$p['rebuys'],
            'addons'    => (int)$p['addons'],
            'payout_cents'      => (int)($p['payout'] ?? 0),
            'bounties_won'      => (int)($p['bounties_won'] ?? 0),
            'bounty_cash_cents' => (int)($p['bounty_cash'] ?? 0),
            'points'    => (int)($p['points'] ?? 0),
            'invested_cents' => $invested,
            'winnings_cents' => $winnings,
            'net_cents'      => $winnings - $invested,
        ];
    }
    // Finishers in order, then those still in; a cash game by net result.
    usort($rows, function ($a, $b) use ($type) {
        if ($type !== 'tournament') return $b['net_cents'] <=> $a['net_cents'];
        $fa = $a['finish_position'] ?? 0; $fb = $b['finish_position'] ?? 0;
        if ($fa && $fb) return $fa <=> $fb;
        if ($fa !== $fb) return $fa ? ($fa === 1 ? -1 : 1) : ($fb === 1 ? 1 : -1);
        return strcasecmp($a['name'], $b['name']);
    });

    return gn_ok([
        'event_id'  => $event_id,
        'title'     => (string)$ev['title'],
        'date'      => (string)$ev['start_date'],
        'league_id' => $league_id ?: null,
        'game_type' => $type,
        'status'    => (string)$s['status'],
        'final'     => (string)$s['status'] === 'finished',
        'prize_pool_cents' => (int)$pool['pool_total'],
        'entries'   => (int)$pool['bought_in'],
        'payouts'   => $type === 'tournament' ? gn_payouts_shape(get_payouts($db, $sid), $pool) : [],
        'players'   => $rows,
    ]);
}

// ═════════════════════════════════════════════════════════════════════════════
// Write side: running a game.
//
// The rules of a game night (what a rebuy does to a knocked-out player, who is
// crowned when the last opponent goes, what finishing a game pays out and
// banks) live in the check-in console's endpoint, checkin_dl.php, and have
// been corrected against real games for a long time. They are NOT copied here.
// gn_game_act() checks who is asking and what they are asking about, then
// runs the console's own action in this process, as that person, and reports
// what the console answered. One copy of the rules; the site and the API
// cannot drift apart.
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Run one action of a console endpoint (checkin_dl.php, timer_dl.php) in this
 * process as $actor, then hand its decoded JSON answer and HTTP status to
 * $done. The endpoint prints its answer and exits, so $done is called from a
 * shutdown function and this function does not return to its caller.
 * $done must send the response itself.
 */
function gn_legacy_bridge(PDO $db, array $actor, string $script, array $post, callable $done): void {
    $u = $db->prepare('SELECT id, username, email, role, last_login, must_change_password, my_events_past_days, my_events_future_days, timezone, last_poker_default, mfa_enabled, mfa_method, mfa_offer_dismissed, avatar_path, beta_timer, push_prompt_dismissed, session_epoch, pending_email FROM users WHERE id = ?');
    $u->execute([(int)$actor['id']]);
    $user = $u->fetch(PDO::FETCH_ASSOC);
    // Finished here because this function is still running while the console
    // script below does its work: a read left open in it made every save the
    // script made fail at once whenever another request was saving, and the
    // caller was told the site was busy.
    $u->closeCursor();
    if (!$user) { $done(['ok' => false, 'error' => 'No such account.'], 401); return; }

    $base  = ob_get_level();
    $fired = false;
    $finish = function () use (&$fired, $base, $done) {
        if ($fired) return;
        $fired = true;
        $raw = '';
        while (ob_get_level() > $base) $raw = (string)ob_get_clean() . $raw;
        gn_act_as(null);
        $code = (int)http_response_code();
        http_response_code(200);
        $answer = json_decode($raw, true);
        if (!is_array($answer)) {
            $err = error_get_last();
            $busy = $err && stripos((string)$err['message'], 'database is locked') !== false;
            if ($err && !$busy) error_log('gn_legacy_bridge: ' . $err['message'] . ' @ ' . $err['file'] . ':' . $err['line']);
            $answer = ['ok' => false, 'error' => $busy ? 'busy' : 'The game console did not answer.', '_bridge' => $busy ? 'busy' : 'failed'];
            $code = $busy ? 503 : 500;
        }
        $done($answer, $code ?: 200);
    };
    register_shutdown_function($finish);

    gn_act_as($user);
    $_POST = $post; $_GET = []; $_REQUEST = $post;
    // The console only takes POST. The request's own method is kept for the
    // request log (v1.38.0): logged as POST, a bridged PUT/PATCH/DELETE never
    // matched the write limit's per-method count.
    $_SERVER['GN_ORIGINAL_METHOD'] = $_SERVER['GN_ORIGINAL_METHOD'] ?? ($_SERVER['REQUEST_METHOD'] ?? 'POST');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    ob_start();
    require __DIR__ . '/../' . $script;     // prints its JSON answer and exits
    $finish();                              // only reached if it did not exit
}

/** A player of this event's game by id, or null. Removed players count only when $with_removed. */
function gn_game_player(PDO $db, int $session_id, int $player_id, bool $with_removed = false): ?array {
    $st = $db->prepare('SELECT * FROM poker_players WHERE id = ? AND session_id = ?' . ($with_removed ? '' : ' AND removed = 0'));
    $st->execute([$player_id, $session_id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** What to tell the caller after an action: the player it touched (if any), the pool and the game's status. */
function gn_game_after(PDO $db, int $event_id, ?int $player_id): array {
    $s = gn_game_session($db, $event_id);
    if (!$s) return ['event_id' => $event_id, 'game_status' => null];
    $type = (string)($s['game_type'] ?? 'tournament');
    $out  = ['event_id' => $event_id, 'game_status' => (string)$s['status']];
    if ($player_id) {
        foreach (get_players($db, (int)$s['id']) as $p) {
            if ((int)$p['id'] === $player_id) { $out['player'] = gn_player_shape($p, $type); break; }
        }
    }
    $out['pool'] = gn_pool_shape(calc_pool($db, (int)$s['id']), $type);
    return $out;
}

/**
 * The cash box as the API shows it: what should be in it (starting cash, plus
 * what came in, less what went out, plus tips) and what the host counted.
 */
function gn_cash_box_shape(array $pool, string $game_type): array {
    $counted = $pool['box_counted'] ?? null;
    $out = [
        'starting_cash_cents' => (int)$pool['box_float'],
        'taken_in_cents'      => (int)$pool['box_in'],
        'paid_out_cents'      => (int)$pool['box_out'],
        'tips_cents'          => (int)$pool['box_tips'],
        'expected_cents'      => (int)$pool['box_expected'],
        'counted_cents'       => $counted === null ? null : (int)$counted,
        'over_short_cents'    => $counted === null ? null : (int)$counted - (int)$pool['box_expected'],
    ];
    if ($game_type === 'tournament') {
        $out += [
            'paid_by_tickets_cents' => (int)$pool['box_tickets_paid'],
            'jackpot_in_box_cents'  => (int)$pool['box_jackpot'],
            'tickets_in_box_cents'  => (int)$pool['box_tickets'],
        ];
    }
    return $out;
}

/**
 * Set the cash box: starting_cash_cents, tips_cents, counted_cents (null
 * clears the count). Only what is sent changes. The starting cash is also
 * remembered as the host's, for their next game.
 */
function gn_game_cash_box_set(PDO $db, array $actor, int $event_id, array $body): array {
    $ev = gn_event_guard($db, $actor, $event_id);
    if (isset($ev['ok'])) return $ev;
    if ((int)$ev['is_poker'] !== 1) return gn_err('not_a_poker_event', 'This event is not a poker game.', 409);
    $s = gn_game_session($db, $event_id);
    if (!$s) return gn_err('game_not_set_up', 'This event has no game set up yet. Set it up first.', 404);
    $keys = ['starting_cash_cents' => 'float', 'tips_cents' => 'tips', 'counted_cents' => 'counted'];
    $bad = array_diff(array_keys($body), array_keys($keys));
    if ($bad) return gn_err('unknown_field', 'Unknown field: ' . implode(', ', $bad) . '.', 400);
    if (!$body) return gn_err('nothing_to_change', 'Send starting_cash_cents, tips_cents or counted_cents.', 400);
    $f = [];
    foreach ($body as $k => $v) {
        if ($v === null && $k === 'counted_cents') { $f['counted'] = null; continue; }
        if (!is_int($v) || $v < 0 || $v > 100000000) {
            return gn_err('bad_field', "\"$k\" must be a whole number of cents" . ($k === 'counted_cents' ? ', or null to clear the count.' : '.'), 400);
        }
        $f[$keys[$k]] = $v;
    }
    pk_cash_box_save($db, (int)$s['id'], (int)$actor['id'], $f);
    $type = (string)($s['game_type'] ?? 'tournament');
    return gn_ok(['event_id' => $event_id, 'cash_box' => gn_cash_box_shape(calc_pool($db, (int)$s['id']), $type), 'changed' => true]);
}

/** The actions gn_game_act() knows. */
const GN_GAME_ACTS = ['setup', 'payouts', 'start', 'finish', 'reopen', 'walk_in', 'buy_in', 'undo_buy_in', 'rebuy', 'undo_rebuy',
    'add_on', 'undo_add_on', 'bulk_add_on', 'eliminate', 'reinstate', 'cash_in', 'cash_out', 'move', 'unseat', 'notes',
    'remove', 'rebalance', 'break_up_table', 'void_entry', 'clock', 'load_preset'];

/**
 * Do one thing in a game, as the host. Returns a failure array when the
 * request is refused before the console is asked. Otherwise the console's
 * action runs and $finish is called with the result (a service result array);
 * in that case this function does not return.
 */
function gn_game_act(PDO $db, array $actor, int $event_id, string $act, array $a, callable $finish): array {
    $ev = gn_event_guard($db, $actor, $event_id);
    if (isset($ev['ok'])) return $ev;
    if ((int)$ev['is_poker'] !== 1) return gn_err('not_a_poker_event', 'This event is not a poker game.', 409);
    if (!in_array($act, GN_GAME_ACTS, true)) return gn_err('bad_action', 'Unknown game action.', 400);

    $s = gn_game_session($db, $event_id);
    if (!$s && $act !== 'setup') return gn_err('game_not_set_up', 'This event has no game set up yet. Set it up first.', 404);
    $sid  = $s ? (int)$s['id'] : 0;
    $type = $s ? (string)($s['game_type'] ?? 'tournament') : 'tournament';

    // The player the action is about, checked to be in THIS game before the
    // console is asked: its own check only knows the player exists somewhere.
    $pid = 0; $player = null;
    $needs_player = ['buy_in', 'undo_buy_in', 'rebuy', 'undo_rebuy', 'add_on', 'undo_add_on', 'eliminate', 'reinstate',
                     'cash_in', 'cash_out', 'move', 'unseat', 'notes', 'remove'];
    if (in_array($act, $needs_player, true)) {
        $pid = (int)($a['player_id'] ?? 0);
        $player = $pid > 0 ? gn_game_player($db, $sid, $pid) : null;
        if (!$player) return gn_err('player_not_found', 'No such player in this game.', 404);
    }
    $only = function (array $allowed) use ($a): ?array {
        $bad = array_diff(array_keys($a), array_merge($allowed, ['player_id']));
        return $bad ? gn_err('unknown_field', 'Unknown field: ' . implode(', ', $bad) . '.', 400) : null;
    };
    $cents = function (string $k, int $max = 100000000) use ($a): ?array {
        return (isset($a[$k]) && (!is_int($a[$k]) || $a[$k] < 0 || $a[$k] > $max)) ? gn_err('bad_field', "\"$k\" must be a whole number of cents.", 400) : null;
    };
    $tournament_only = fn() => $type !== 'tournament' ? gn_err('not_a_tournament', 'That only applies to a tournament.', 409) : null;
    $cash_only       = fn() => $type !== 'cash' ? gn_err('not_a_cash_game', 'That only applies to a cash game.', 409) : null;

    $script = 'checkin_dl.php'; $post = []; $extra = fn(array $l) => [];
    switch ($act) {
        case 'setup': {
            $map = ['game_type' => 'game_type', 'buyin_cents' => 'buyin_amount', 'rebuy_cents' => 'rebuy_amount', 'addon_cents' => 'addon_amount',
                    'starting_chips' => 'starting_chips', 'addon_chips' => 'addon_chips', 'tables' => 'num_tables', 'seats_per_table' => 'seats_per_table',
                    'rebuy_allowed' => 'rebuy_allowed', 'addon_allowed' => 'addon_allowed', 'max_rebuys' => 'max_rebuys',
                    'rebuys_included' => 'rebuys_included', 'addons_included' => 'addons_included', 'addons_share_rebuys' => 'addons_share_rebuys',
                    'rebuy_cutoff_level' => 'rebuy_cutoff_level', 'auto_assign_tables' => 'auto_assign_tables', 'payout_round_cents' => 'payout_round',
                    'bounty_cents' => 'bounty_amount', 'bounty_points' => 'bounty_points', 'bounty_optional' => 'bounty_optional',
                    'jackpot_cents' => 'jackpot_amount', 'jackpot_optional' => 'jackpot_optional'];
            if ($e = $only(array_keys($map))) return $e;
            if (!$a) return gn_err('nothing_to_change', 'Send at least one setting to change.', 400);
            foreach ($a as $k => $v) {
                if ($k === 'game_type') { if (!in_array($v, ['tournament', 'cash'], true)) return gn_err('bad_field', 'game_type must be tournament or cash.', 400); }
                elseif (is_bool($v)) $v = $v ? 1 : 0;
                elseif (!is_int($v) || $v < 0 || $v > 100000000) return gn_err('bad_field', "\"$k\" must be true, false or a whole number that is not negative.", 400);
                $post[$map[$k]] = $v;
            }
            if (isset($a['payout_round_cents']) && !in_array($a['payout_round_cents'], PK_PAYOUT_ROUND_STEPS, true)) return gn_err('bad_field', 'payout_round_cents must be 0, 500, 1000 or 2000.', 400);
            if (isset($a['tables']) && ($a['tables'] < 1 || $a['tables'] > 50)) return gn_err('bad_field', 'tables must be from 1 to 50.', 400);
            if (isset($a['seats_per_table']) && ($a['seats_per_table'] < 2 || $a['seats_per_table'] > 12)) return gn_err('bad_field', 'seats_per_table must be from 2 to 12.', 400);
            if (($a['jackpot_cents'] ?? 0) > 0 && !pk_can_manage_league_money($db, (int)($ev['league_id'] ?? 0) ?: null, (int)$actor['id'], (bool)$actor['is_admin'])) {
                return gn_err('not_league_manager', 'A jackpot is the league\'s money: only its owner or a manager can set one.', 403);
            }
            if (isset($post['jackpot_amount']) && $post['jackpot_amount'] > 0 && !gn_actor_has_scope($actor, 'money')) {
                return gn_err('missing_scope', 'Setting a jackpot needs the "money" permission on the token.', 403);
            }
            if (!$s) {
                // No game yet: create it with what was sent (the console fills the rest from defaults).
                $post += ['action' => 'init_session', 'event_id' => $event_id];
                $created = true;
            } else {
                $post += ['action' => 'update_config', 'session_id' => $sid];
            }
            $extra = fn(array $l) => ['session' => ($ns = gn_game_session($db, $event_id)) ? gn_session_shape($ns) : null];
            break;
        }
        case 'payouts': {
            if ($e = $tournament_only()) return $e;
            if ($e = $only(['places'])) return $e;
            $places = $a['places'] ?? null;
            if (!is_array($places) || !array_is_list($places) || !$places || count($places) > 50) return gn_err('bad_field', '"places" must be a list of 1 to 50 places.', 400);
            $post = ['action' => 'update_payouts', 'session_id' => $sid, 'places' => [], 'percentages' => [], 'points' => [], 'tickets' => [], 'labels' => []];
            $seen = [];
            foreach ($places as $i => $p) {
                if (!is_array($p)) return gn_err('bad_field', "places[$i] must be an object.", 400);
                $bad = array_diff(array_keys($p), ['place', 'percentage', 'points', 'ticket_cents', 'label']);
                if ($bad) return gn_err('unknown_field', "Unknown field in places[$i]: " . implode(', ', $bad) . '.', 400);
                $pl = $p['place'] ?? null; $pct = $p['percentage'] ?? 0;
                if (!is_int($pl) || $pl < 1 || $pl > 100 || isset($seen[$pl])) return gn_err('bad_field', "places[$i].place must be a place number, each used once.", 400);
                if ((!is_int($pct) && !is_float($pct)) || $pct < 0 || $pct > 100) return gn_err('bad_field', "places[$i].percentage must be from 0 to 100.", 400);
                // Upper bounds too (v1.38.0): a league's standings and its ticket
                // money should never take a number no real night produces.
                foreach (['points' => 100000, 'ticket_cents' => 10000000] as $k => $max) {
                    if (isset($p[$k]) && (!is_int($p[$k]) || $p[$k] < 0 || $p[$k] > $max)) return gn_err('bad_field', "places[$i].$k must be a whole number from 0 to $max.", 400);
                }
                $seen[$pl] = true;
                $post['places'][] = $pl; $post['percentages'][] = $pct; $post['points'][] = (int)($p['points'] ?? 0);
                $post['tickets'][] = ((int)($p['ticket_cents'] ?? 0)) / 100;       // the console's field is dollars
                $post['labels'][] = (string)($p['label'] ?? '');
            }
            $extra = function (array $l) use ($db, $sid) { $pool = calc_pool($db, $sid); return ['payouts' => gn_payouts_shape(get_payouts($db, $sid), $pool)]; };
            break;
        }
        case 'start':
            if ($s['status'] === 'active') return gn_ok(gn_game_after($db, $event_id, null) + ['changed' => false]);
            if ($s['status'] === 'finished') return gn_err('game_finished', 'This game is finished. Reopen it to keep playing.', 409);
            $post = ['action' => 'update_status', 'session_id' => $sid, 'status' => 'active'];
            break;
        case 'finish':
            if ($s['status'] === 'finished') return gn_ok(gn_game_after($db, $event_id, null) + ['changed' => false]);
            if ($e = gn_confirm($db, $actor, 'finish_game', 'event:' . $event_id, $a['confirm'] ?? null,
                    'Finishing the game records the final results and payouts, issues any entry tickets, banks jackpot money to the league fund and tells the winners. It can usually be reopened, but not once a ticket has been used or jackpot money paid out.')) return $e;
            $post = ['action' => 'update_status', 'session_id' => $sid, 'status' => 'finished'];
            break;
        case 'reopen':
            if ($s['status'] !== 'finished') return gn_err('game_not_finished', 'Only a finished game can be reopened.', 409);
            $post = ['action' => 'update_status', 'session_id' => $sid, 'status' => 'active'];
            break;
        case 'walk_in': {
            if ($e = $only(['name'])) return $e;
            $name = trim((string)($a['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 60) return gn_err('bad_field', 'A walk-in needs a name of up to 60 characters.', 400);
            $post = ['action' => 'add_walkin', 'session_id' => $sid, 'name' => $name];
            $extra = function (array $l) use ($db, $event_id) { return isset($l['player_id']) ? gn_game_after($db, $event_id, (int)$l['player_id']) : []; };
            break;
        }
        case 'buy_in':
            if ((int)$player['bought_in'] === 1) return gn_ok(gn_game_after($db, $event_id, $pid) + ['changed' => false]);
            $post = ['action' => 'toggle_buyin', 'player_id' => $pid, 'set' => 1];
            break;
        case 'undo_buy_in':
            if ((int)$player['bought_in'] !== 1) return gn_ok(gn_game_after($db, $event_id, $pid) + ['changed' => false]);
            $post = ['action' => 'toggle_buyin', 'player_id' => $pid];
            break;
        case 'rebuy': case 'undo_rebuy': {
            if ($e = $tournament_only()) return $e;
            if ($e = $only(['after_cutoff'])) return $e;
            if ($act === 'undo_rebuy' && (int)$player['rebuys'] < 1) return gn_err('nothing_to_undo', 'This player has no rebuy to undo.', 409);
            if ($act === 'rebuy' && (int)$player['bought_in'] !== 1) return gn_err('not_bought_in', 'This player has not bought in.', 409);
            if ($act === 'rebuy' && (int)$s['max_rebuys'] > 0 && (int)$player['rebuys'] >= (int)$s['max_rebuys']) return gn_err('rebuy_limit', 'This player has had every rebuy the game allows (' . (int)$s['max_rebuys'] . ').', 409);
            // One call is one rebuy: the console writes one ledger entry however large the step.
            $post = ['action' => 'update_rebuys', 'player_id' => $pid, 'delta' => $act === 'rebuy' ? 1 : -1];
            if (($a['after_cutoff'] ?? false) === true) $post['force'] = 1;
            $extra = fn(array $l) => ['reentered' => !empty($l['reentered']), 'reopened' => !empty($l['reopened'])];
            break;
        }
        case 'add_on': case 'undo_add_on':
            if ($e = $tournament_only()) return $e;
            if ($act === 'undo_add_on' && (int)$player['addons'] < 1) return gn_err('nothing_to_undo', 'This player has no add-on to undo.', 409);
            if ($act === 'add_on' && (int)$player['bought_in'] !== 1) return gn_err('not_bought_in', 'This player has not bought in.', 409);
            $post = ['action' => 'update_addons', 'player_id' => $pid, 'delta' => $act === 'add_on' ? 1 : -1];
            break;
        case 'bulk_add_on': {
            if ($e = $tournament_only()) return $e;
            if ($e = $only(['player_ids'])) return $e;
            $ids = $a['player_ids'] ?? null;
            if (!is_array($ids) || !$ids || count($ids) > 200) return gn_err('bad_field', '"player_ids" must be a list of players.', 400);
            foreach ($ids as $i) if (!is_int($i) || !gn_game_player($db, $sid, $i)) return gn_err('player_not_found', 'No such player in this game: ' . (is_scalar($i) ? $i : '?') . '.', 404);
            $post = ['action' => 'bulk_addons', 'session_id' => $sid, 'player_ids' => implode(',', $ids)];
            $extra = fn(array $l) => ['recorded' => (int)($l['recorded'] ?? 0), 'skipped' => array_values((array)($l['skipped'] ?? []))];
            break;
        }
        case 'eliminate': {
            if ($e = $tournament_only()) return $e;
            if ($e = $only(['by_player_id', 'finish_position'])) return $e;
            if ((int)$player['bought_in'] !== 1) return gn_err('not_bought_in', 'This player has not bought in.', 409);
            if ((int)$player['eliminated'] === 1) return gn_err('already_out', 'This player is already out. Reinstate them first to change the order.', 409);
            $post = ['action' => 'eliminate_player', 'player_id' => $pid];
            if (isset($a['by_player_id'])) {
                $by = is_int($a['by_player_id']) ? gn_game_player($db, $sid, $a['by_player_id']) : null;
                if (!$by || (int)$by['id'] === $pid) return gn_err('player_not_found', 'by_player_id must be another player in this game.', 404);
                $post['eliminated_by'] = (int)$by['id'];
            }
            if (isset($a['finish_position'])) {
                if (!is_int($a['finish_position']) || $a['finish_position'] < 1 || $a['finish_position'] > 500) return gn_err('bad_field', 'finish_position must be a place number.', 400);
                $post['finish_position'] = $a['finish_position'];
            }
            // The console hands back its raw row for the winner; the API gives the same shape as any player.
            $extra = fn(array $l) => ['winner' => is_array($l['winner'] ?? null)
                ? gn_player_shape($l['winner'] + ['known_as' => null, 'approval_status' => 'approved'], 'tournament') : null];
            break;
        }
        case 'reinstate':
            if ($e = $tournament_only()) return $e;
            if ((int)$player['eliminated'] !== 1) return gn_err('not_out', 'This player is not out.', 409);
            $post = ['action' => 'uneliminate_player', 'player_id' => $pid];
            $extra = fn(array $l) => ['reopened' => !empty($l['reopened'])];
            break;
        case 'cash_in':
            if ($e = $cash_only()) return $e;
            if ($e = $only(['amount_cents'])) return $e;
            if (!is_int($a['amount_cents'] ?? null) || $a['amount_cents'] <= 0 || $a['amount_cents'] > 100000000) return gn_err('bad_field', 'amount_cents must be a whole number of cents above zero.', 400);
            $post = ['action' => 'add_cashin', 'player_id' => $pid, 'amount' => $a['amount_cents']];
            break;
        case 'cash_out':
            if ($e = $cash_only()) return $e;
            if ($e = $only(['amount_cents'])) return $e;
            if (!array_key_exists('amount_cents', $a)) return gn_err('bad_field', 'Send amount_cents, or null to clear the cash-out.', 400);
            if ($a['amount_cents'] !== null && $e = $cents('amount_cents')) return $e;
            $post = ['action' => 'set_cashout', 'player_id' => $pid, 'cash_out' => $a['amount_cents'] === null ? '' : $a['amount_cents']];
            break;
        case 'move':
            if ($e = $only(['table'])) return $e;
            if (!is_int($a['table'] ?? null) || $a['table'] < 1 || $a['table'] > (int)$s['num_tables']) return gn_err('bad_field', 'table must be a table of this game (1 to ' . (int)$s['num_tables'] . ').', 400);
            $post = (int)$player['table_number'] > 0
                ? ['action' => 'move_player_table', 'player_id' => $pid, 'new_table' => $a['table']]
                : ['action' => 'set_table', 'player_id' => $pid, 'table_number' => $a['table']];
            break;
        case 'unseat':
            $post = ['action' => 'set_table', 'player_id' => $pid, 'table_number' => ''];
            break;
        case 'notes':
            if ($e = $only(['notes'])) return $e;
            if (!is_string($a['notes'] ?? null) || mb_strlen($a['notes']) > 500) return gn_err('bad_field', 'notes must be text of up to 500 characters.', 400);
            $post = ['action' => 'update_notes', 'player_id' => $pid, 'notes' => $a['notes']];
            break;
        case 'remove':
            if ((int)$player['bought_in'] === 1) return gn_err('player_has_money_in', 'This player has bought in. Undo the buy-in (and any rebuys or add-ons) before removing them.', 409);
            $post = ['action' => 'remove_player', 'player_id' => $pid];
            $extra = fn(array $l) => ['removed' => true];
            $pid = 0;
            break;
        case 'rebalance':
            $post = ['action' => 'rebalance_tables', 'session_id' => $sid, 'protected_ids' => '[]'];
            $extra = fn(array $l) => ['moves' => gn_moves_shape((array)($l['moves'] ?? []))];
            break;
        case 'break_up_table':
            if ($e = $only(['table'])) return $e;
            if (!is_int($a['table'] ?? null) || $a['table'] < 1 || $a['table'] > (int)$s['num_tables']) return gn_err('bad_field', 'table must be a table of this game.', 400);
            if ((int)$s['num_tables'] < 2) return gn_err('last_table', 'The last table cannot be broken up.', 409);
            $post = ['action' => 'break_up_table', 'session_id' => $sid, 'table_number' => $a['table']];
            $extra = fn(array $l) => ['tables' => (int)(gn_game_session($db, $event_id)['num_tables'] ?? 0), 'moves' => gn_moves_shape((array)($l['moves'] ?? []))];
            break;
        case 'void_entry': {
            $eid = (int)($a['entry_id'] ?? 0);
            $en = $db->prepare('SELECT id, player_id, voided FROM poker_session_log WHERE id = ? AND session_id = ?');
            $en->execute([$eid, $sid]);
            $row = $en->fetch(PDO::FETCH_ASSOC);
            $en->closeCursor();   // this function is still on the stack while the console script saves
            if (!$row) return gn_err('entry_not_found', 'No such ledger entry in this game.', 404);
            if ((int)$row['voided'] === 1) return gn_err('already_voided', 'That entry is already voided.', 409);
            $post = ['action' => 'void_ledger_entry', 'entry_id' => $eid];
            $pid = (int)($row['player_id'] ?? 0);
            break;
        }
        case 'load_preset': {
            // A setup preset is the whole Setup editor saved under a name: the
            // game's settings, payouts, bounty and jackpot, blinds and timer
            // layout. The console applies it (load_payout_structure).
            if ($e = $only(['preset_id'])) return $e;
            $want = $a['preset_id'] ?? null;
            if (!is_int($want) || $want < 1) return gn_err('bad_field', 'preset_id must be a setup preset\'s id, from the presets list.', 400);
            $struct = null;
            foreach (gn_visible_game_presets($db, $actor) as $r) if ((int)$r['id'] === $want) { $struct = $r; break; }
            if (!$struct) return gn_err('preset_not_found', 'No such setup preset that you can use.', 404);
            if ($s['status'] === 'finished') return gn_err('game_finished', 'This game is finished. Reopen it to change its setup.', 409);
            $league_id = (int)($ev['league_id'] ?? 0) ?: null;
            if ($league_id && (int)($struct['jackpot_amount'] ?? 0) > 0) {
                if (!pk_can_manage_league_money($db, $league_id, (int)$actor['id'], (bool)$actor['is_admin'])) {
                    return gn_err('not_league_manager', 'This preset sets a jackpot, which is the league\'s money: only its owner or a manager can load it.', 403);
                }
                if (!gn_actor_has_scope($actor, 'money')) return gn_err('missing_scope', 'This preset sets a jackpot, which needs the "money" permission on the token.', 403);
            }
            $post = ['action' => 'load_payout_structure', 'session_id' => $sid, 'structure_id' => $want];
            $extra = function (array $l) use ($db, $event_id, $sid, $struct) {
                $ns = gn_game_session($db, $event_id);
                $pool = calc_pool($db, $sid);
                $blinds = ($ns['game_type'] ?? '') === 'tournament' ? gn_blinds_shape($db, $sid) : [];
                $out = ['preset' => ['id' => (int)$struct['id'], 'name' => (string)$struct['name']],
                        'session' => $ns ? gn_session_shape($ns) : null,
                        'payouts' => gn_payouts_shape(get_payouts($db, $sid), $pool), 'blinds' => $blinds,
                        'timer' => gn_timer_shape($db, $sid)];
                if (!empty($l['no_blinds'])) $out['warning'] = 'This preset carries no blind schedule and the game has none yet. Set the blinds before the game starts.';
                return $out;
            };
            break;
        }
        case 'clock': {
            if ($e = $tournament_only()) return $e;
            if ($e = $only(['command', 'confirm'])) return $e;
            $cmds = ['play' => 'toggle_play', 'pause' => 'toggle_play', 'next' => 'skip_next', 'previous' => 'skip_prev', 'add_minute' => 'add_time',
                     'subtract_minute' => 'sub_time', 'reset_level' => 'reset_level', 'reset' => 'reset_timer', 'undo' => 'undo'];
            $c = (string)($a['command'] ?? '');
            if (!isset($cmds[$c])) return gn_err('bad_field', 'command must be one of: ' . implode(', ', array_keys($cmds)) . '.', 400);
            if ($c === 'reset' && ($e = gn_confirm($db, $actor, 'clock_reset', 'event:' . $event_id, $a['confirm'] ?? null,
                    'Resetting the clock puts it back to level 1, paused, for every screen showing it.'))) return $e;
            // The first command makes the clock, as opening the timer does.
            $timer = pk_ensure_timer_row($db, $sid, pk_user_beta_pref($db, (int)$actor['id']));
            $running = (int)compute_live_state($db, $timer)['is_running'] === 1;
            // play and pause say what they mean; the console only has a toggle.
            if (($c === 'play' && $running) || ($c === 'pause' && !$running)) {
                $blinds = gn_blinds_shape($db, $sid);
                return gn_ok(['event_id' => $event_id, 'changed' => false, 'clock' => gn_clock_shape($db, $sid, $blinds)]);
            }
            $script = 'timer_dl.php';
            $post = ['action' => 'command', 'cmd' => $cmds[$c], 'session_id' => $sid];
            $extra = function (array $l) use ($db, $sid) { return ['clock' => gn_clock_shape($db, $sid, gn_blinds_shape($db, $sid))]; };
            $pid = -1;      // a clock answer carries the clock, not the pool
            break;
        }
    }

    $done = function (array $legacy, int $code) use ($db, $event_id, $pid, $extra, $finish, $act) {
        if (empty($legacy['ok'])) {
            if (($legacy['_bridge'] ?? '') === 'busy') { header('Retry-After: 3'); $finish(gn_err('busy', 'The site is busy sending notifications. Nothing was changed; try again in a few seconds.', 503)); return; }
            if (($legacy['_bridge'] ?? '') === 'failed') { $finish(gn_err('server_error', 'Something went wrong on the server.', 500)); return; }
            $err = gn_err(!empty($legacy['closed']) ? 'rebuys_closed' : 'game_refused', (string)($legacy['error'] ?? 'The game refused that.'), $code >= 400 && $code < 500 ? $code : 409);
            if (!empty($legacy['closed'])) $err['message'] .= ' Send {"after_cutoff": true} to record it anyway.';
            $finish($err); return;
        }
        $res = $pid === -1 ? ['event_id' => $event_id] : gn_game_after($db, $event_id, $pid > 0 ? $pid : null);
        $finish(gn_ok($extra($legacy) + $res + ['action' => $act, 'changed' => true]));
    };
    gn_legacy_bridge($db, $actor, $script, $post, $done);
    return gn_err('server_error', 'Something went wrong on the server.', 500);   // not reached
}

function gn_moves_shape(array $moves): array {
    return array_values(array_map(fn($m) => ['player_id' => (int)($m['player_id'] ?? 0), 'name' => (string)($m['display_name'] ?? ''),
        'from_table' => (int)($m['old_table'] ?? 0) ?: null, 'to_table' => (int)($m['new_table'] ?? 0) ?: null], $moves));
}

/**
 * Replace the blind schedule. $levels: a list of {small_blind, big_blind,
 * ante, minutes} or {is_break: true, minutes}. Written as this game's own
 * schedule (a library schedule it was using is left untouched), and a clock
 * that has not started picks up the new first level.
 */
function gn_game_blinds_set(PDO $db, array $actor, int $event_id, array $body): array {
    $ev = gn_event_guard($db, $actor, $event_id);
    if (isset($ev['ok'])) return $ev;
    $s = gn_game_session($db, $event_id);
    if (!$s) return gn_err('game_not_set_up', 'This event has no game set up yet.', 404);
    if (($s['game_type'] ?? 'tournament') !== 'tournament') return gn_err('not_a_tournament', 'Only a tournament has a blind schedule.', 409);
    $bad = array_diff(array_keys($body), ['levels']);
    if ($bad) return gn_err('unknown_field', 'Unknown field: ' . implode(', ', $bad) . '.', 400);
    $levels = $body['levels'] ?? null;
    if (!is_array($levels) || !array_is_list($levels) || !$levels || count($levels) > 200) return gn_err('bad_field', '"levels" must be a list of 1 to 200 levels.', 400);
    $in = [];
    foreach ($levels as $i => $lv) {
        if (!is_array($lv)) return gn_err('bad_field', "levels[$i] must be an object.", 400);
        $badk = array_diff(array_keys($lv), ['small_blind', 'big_blind', 'ante', 'minutes', 'is_break']);
        if ($badk) return gn_err('unknown_field', "Unknown field in levels[$i]: " . implode(', ', $badk) . '.', 400);
        $min = $lv['minutes'] ?? null;
        if (!is_int($min) || $min < 1 || $min > 999) return gn_err('bad_field', "levels[$i].minutes must be from 1 to 999.", 400);
        $break = ($lv['is_break'] ?? false) === true;
        foreach (['small_blind', 'big_blind', 'ante'] as $k) {
            if (isset($lv[$k]) && ((!is_int($lv[$k]) && !is_float($lv[$k])) || $lv[$k] < 0)) return gn_err('bad_field', "levels[$i].$k must be a number that is not negative.", 400);
        }
        if (!$break && (($lv['big_blind'] ?? 0) <= 0)) return gn_err('bad_field', "levels[$i] needs a big_blind, or is_break: true.", 400);
        $in[] = ['small_blind' => $break ? 0 : ($lv['small_blind'] ?? 0), 'big_blind' => $break ? 0 : $lv['big_blind'], 'ante' => $break ? 0 : ($lv['ante'] ?? 0),
                 'duration_minutes' => $min, 'is_break' => $break ? 1 : 0];
    }
    $clean = pk_clean_blind_levels($in);
    $res = pk_apply_event_blinds($db, (int)$s['id'], $event_id, $clean, (int)$actor['id']);
    db_log_activity((int)$actor['id'], "saved event blind schedule: event #$event_id (" . count($clean) . ' levels)');
    $blinds = gn_blinds_shape($db, (int)$s['id']);
    return gn_ok(['event_id' => $event_id, 'blinds' => $blinds, 'clock' => gn_clock_shape($db, (int)$s['id'], $blinds), 'made_own_copy' => !empty($res['created_copy'])]);
}

// ═════════════════════════════════════════════════════════════════════════════
// Game setup from the library: setup presets (payout_structures, the whole
// Setup editor saved under a name), blind schedules (blind_presets) and timer
// layouts (timer_layouts, plus the built-ins). Each list uses the same
// visibility rule as the page that offers it, so a token sees what its owner
// sees in the console and no more.
// ═════════════════════════════════════════════════════════════════════════════

const GN_TIMER_BUILTINS = [
    'classic'     => ['Classic', 'Royal blue with the clock in the middle, the game\'s numbers down both sides and the payouts along the bottom.'],
    'black_green' => ['Black & Green', 'Black with green bars: a huge clock, the blinds in green, and the counts in the strips at the top and bottom.'],
    'minimalist'  => ['Minimalist', 'Just the clock and the blinds, white on black, readable from across any room.'],
    'two_column'  => ['Two Column', 'A column of game numbers and payouts on the left, the clock and blinds on green on the right.'],
    'showcase'    => ['Showcase', 'Navy and gold: a big clock, the blinds in a gold box, next level and break, players, average stack, prize pool and a QR code.'],
    'pcf'         => ['PCF', 'Glossy plates on dark felt: an orange blinds plate, the stats panel, a payout bar and a seat map at the final table.'],
    'cardroom'    => ['Cardroom', 'A casino tournament clock in green: payouts down both sides, level and clock in the middle, a ticker along the bottom.'],
];

/** Where a library row came from, in words a host uses. */
function gn_library_scope(array $r): string {
    if ((int)($r['is_default'] ?? 0) === 1) return 'site default';
    if ((int)($r['is_global'] ?? 0) === 1) return 'site';
    if (!empty($r['league_id'])) return 'league';
    return 'mine';
}

/** Setup presets the actor may load (the console's list_payout_structures rule). */
function gn_visible_game_presets(PDO $db, array $actor): array {
    $st = $db->prepare(
        'SELECT ps.*, l.name AS league_name FROM payout_structures ps LEFT JOIN leagues l ON l.id = ps.league_id
          WHERE ps.is_default = 1 OR ps.is_global = 1 OR ps.created_by = ?
             OR ps.league_id IN (SELECT league_id FROM league_members WHERE user_id = ?)
          ORDER BY ps.is_default DESC, ps.is_global DESC, LOWER(ps.name)');
    $st->execute([(int)$actor['id'], (int)$actor['id']]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Library blind schedules the actor may load (timer_dl.php get_presets rule; never a game's own copy). */
function gn_visible_blind_schedules(PDO $db, array $actor): array {
    $st = $db->prepare(
        'SELECT bp.*, l.name AS league_name,
                (SELECT COUNT(*) FROM blind_preset_levels v WHERE v.preset_id = bp.id AND v.is_break = 0) AS level_count,
                (SELECT COUNT(*) FROM blind_preset_levels v WHERE v.preset_id = bp.id AND v.is_break = 1) AS break_count,
                (SELECT duration_minutes FROM blind_preset_levels v WHERE v.preset_id = bp.id AND v.is_break = 0 ORDER BY level_number LIMIT 1) AS first_minutes
           FROM blind_presets bp LEFT JOIN leagues l ON l.id = bp.league_id
          WHERE bp.session_id IS NULL
            AND (bp.is_default = 1 OR bp.is_global = 1 OR bp.created_by = ?
                 OR bp.league_id IN (SELECT league_id FROM league_members WHERE user_id = ?))
          ORDER BY bp.is_default DESC, bp.is_global DESC, LOWER(bp.name)');
    $st->execute([(int)$actor['id'], (int)$actor['id']]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Saved timer layouts the actor may put on a display (event_setup_dl.php set_layout rule). */
function gn_visible_timer_layouts(PDO $db, array $actor): array {
    $st = $db->prepare(
        'SELECT t.id, t.name, t.created_by, t.is_global, t.league_id, l.name AS league_name, t.updated_at
           FROM timer_layouts t LEFT JOIN leagues l ON l.id = t.league_id
          WHERE t.is_global = 1 OR t.created_by = ?
             OR t.league_id IN (SELECT league_id FROM league_members WHERE user_id = ?)
          ORDER BY t.is_global DESC, LOWER(t.name)');
    $st->execute([(int)$actor['id'], (int)$actor['id']]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Everything a game can be set up from: setup presets, blind schedules, timer layouts. */
function gn_setup_library(PDO $db, array $actor): array {
    $presets = [];
    foreach (gn_visible_game_presets($db, $actor) as $r) {
        $gc = json_decode((string)($r['game_config'] ?? ''), true) ?: [];
        $tc = json_decode((string)($r['timer_config'] ?? ''), true) ?: [];
        $places = $db->prepare('SELECT COUNT(*) FROM payout_structure_places WHERE structure_id = ?');
        $places->execute([(int)$r['id']]);
        $presets[] = [
            'id' => (int)$r['id'], 'name' => (string)$r['name'], 'scope' => gn_library_scope($r),
            'league' => $r['league_id'] ? ['id' => (int)$r['league_id'], 'name' => (string)$r['league_name']] : null,
            'buyin_cents' => isset($gc['buyin_amount']) ? (int)$gc['buyin_amount'] : null,
            'starting_chips' => isset($gc['starting_chips']) ? (int)$gc['starting_chips'] : null,
            'paid_places' => (int)db_val($places),
            'has_blinds' => !empty($r['blind_levels']),
            'has_timer_layout' => !empty($tc['layout_id']) || !empty($tc['layout_builtin']),
            'bounty_cents' => $r['bounty_amount'] !== null ? (int)$r['bounty_amount'] : null,
            'jackpot_cents' => $r['jackpot_amount'] !== null ? (int)$r['jackpot_amount'] : null,
        ];
    }
    $schedules = array_map(fn($r) => [
        'id' => (int)$r['id'], 'name' => (string)$r['name'], 'scope' => gn_library_scope($r),
        'league' => $r['league_id'] ? ['id' => (int)$r['league_id'], 'name' => (string)$r['league_name']] : null,
        'levels' => (int)$r['level_count'], 'breaks' => (int)$r['break_count'],
        'first_level_minutes' => $r['first_minutes'] !== null ? (int)$r['first_minutes'] : null,
    ], gn_visible_blind_schedules($db, $actor));
    $layouts = [];
    foreach (GN_TIMER_BUILTINS as $k => [$name, $desc]) $layouts[] = ['id' => null, 'key' => $k, 'name' => $name, 'scope' => 'built-in', 'description' => $desc];
    foreach (gn_visible_timer_layouts($db, $actor) as $r) {
        $layouts[] = ['id' => (int)$r['id'], 'key' => null, 'name' => (string)$r['name'],
            'scope' => (int)$r['is_global'] === 1 ? 'site' : ($r['league_id'] ? 'league' : 'mine'),
            'league' => $r['league_id'] ? ['id' => (int)$r['league_id'], 'name' => (string)$r['league_name']] : null];
    }
    return gn_ok(['game_presets' => $presets, 'blind_schedules' => $schedules, 'timer_layouts' => $layouts]);
}

/** What the game's Timer button shows: the layout display (and which layout) or Tournament Timer Classic. */
function gn_timer_shape(PDO $db, int $session_id): array {
    $t = $db->prepare('SELECT use_beta, layout_id, layout_builtin FROM timer_state WHERE session_id = ?');
    $t->execute([$session_id]);
    $row = $t->fetch(PDO::FETCH_ASSOC) ?: [];
    $t->closeCursor();
    $layout = null;
    if (!empty($row['layout_builtin']) && isset(GN_TIMER_BUILTINS[$row['layout_builtin']])) {
        $layout = ['id' => null, 'key' => (string)$row['layout_builtin'], 'name' => GN_TIMER_BUILTINS[$row['layout_builtin']][0]];
    } elseif (!empty($row['layout_id'])) {
        $n = $db->prepare('SELECT name FROM timer_layouts WHERE id = ?');
        $n->execute([(int)$row['layout_id']]);
        $name = $n->fetchColumn();
        $n->closeCursor();
        if ($name !== false) $layout = ['id' => (int)$row['layout_id'], 'key' => null, 'name' => (string)$name];
    }
    return ['display' => (int)($row['use_beta'] ?? 0) === 1 ? 'layout' : 'classic', 'layout' => $layout];
}

/**
 * Load a library blind schedule into a tournament (host). Written as the
 * game's own copy, exactly as the blind editor's Load then Save does: the
 * library schedule is never changed by what the game does to it later.
 */
function gn_game_blind_schedule_load(PDO $db, array $actor, int $event_id, int $schedule_id): array {
    $ev = gn_event_guard($db, $actor, $event_id);
    if (isset($ev['ok'])) return $ev;
    $s = gn_game_session($db, $event_id);
    if (!$s) return gn_err('game_not_set_up', 'This event has no game set up yet.', 404);
    if (($s['game_type'] ?? 'tournament') !== 'tournament') return gn_err('not_a_tournament', 'Only a tournament has a blind schedule.', 409);
    $row = null;
    foreach (gn_visible_blind_schedules($db, $actor) as $r) if ((int)$r['id'] === $schedule_id) { $row = $r; break; }
    if (!$row) return gn_err('schedule_not_found', 'No such blind schedule that you can use.', 404);
    $lq = $db->prepare('SELECT level_number, small_blind, big_blind, ante, duration_minutes, is_break FROM blind_preset_levels WHERE preset_id = ? ORDER BY level_number');
    $lq->execute([$schedule_id]);
    $clean = pk_clean_blind_levels($lq->fetchAll(PDO::FETCH_ASSOC));
    if (!$clean) return gn_err('schedule_empty', 'That blind schedule has no levels.', 409);
    $res = pk_apply_event_blinds($db, (int)$s['id'], $event_id, $clean, (int)$actor['id']);
    db_log_activity((int)$actor['id'], "loaded blind schedule id=$schedule_id into event #$event_id (" . count($clean) . ' levels)');
    $blinds = gn_blinds_shape($db, (int)$s['id']);
    return gn_ok(['event_id' => $event_id, 'schedule' => ['id' => $schedule_id, 'name' => (string)$row['name']], 'blinds' => $blinds,
                  'clock' => gn_clock_shape($db, (int)$s['id'], $blinds), 'made_own_copy' => !empty($res['created_copy'])]);
}

/**
 * Choose what a tournament's Timer button shows (host). Body: layout_id (a
 * saved layout) or layout (a built-in key), and/or classic (true for
 * Tournament Timer Classic, false for the layout display). Choosing a layout
 * without saying classic switches the game to the layout display, because a
 * layout on a game left on Classic would not be seen. layout_id 0 clears the
 * choice, so the display uses its default layout.
 */
function gn_game_timer_set(PDO $db, array $actor, int $event_id, array $body): array {
    $ev = gn_event_guard($db, $actor, $event_id);
    if (isset($ev['ok'])) return $ev;
    $s = gn_game_session($db, $event_id);
    if (!$s) return gn_err('game_not_set_up', 'This event has no game set up yet.', 404);
    if (($s['game_type'] ?? 'tournament') !== 'tournament') return gn_err('not_a_tournament', 'Only a tournament has a timer display.', 409);
    $bad = array_diff(array_keys($body), ['layout_id', 'layout', 'classic']);
    if ($bad) return gn_err('unknown_field', 'Unknown field: ' . implode(', ', $bad) . '.', 400);
    if (!$body) return gn_err('nothing_to_change', 'Send layout_id, layout or classic.', 400);
    if (array_key_exists('layout_id', $body) && array_key_exists('layout', $body)) return gn_err('bad_field', 'Send layout_id for a saved layout or layout for a built-in one, not both.', 400);
    if (array_key_exists('classic', $body) && !is_bool($body['classic'])) return gn_err('bad_field', 'classic must be true or false.', 400);

    $sets = []; $args = []; $what = [];
    if (array_key_exists('layout', $body)) {
        $k = $body['layout'];
        if (!is_string($k) || !isset(GN_TIMER_BUILTINS[$k])) return gn_err('bad_field', 'layout must be a built-in key: ' . implode(', ', array_keys(GN_TIMER_BUILTINS)) . '.', 400);
        $sets[] = 'layout_id = NULL'; $sets[] = 'layout_builtin = ?'; $args[] = $k; $what[] = $k;
    }
    if (array_key_exists('layout_id', $body)) {
        $lid = $body['layout_id'];
        if (!is_int($lid) || $lid < 0) return gn_err('bad_field', 'layout_id must be a layout\'s id, or 0 to clear.', 400);
        if ($lid > 0) {
            $ok = false;
            foreach (gn_visible_timer_layouts($db, $actor) as $r) if ((int)$r['id'] === $lid) { $ok = true; break; }
            if (!$ok) return gn_err('layout_not_found', 'No such timer layout that you can use.', 404);
        }
        $sets[] = 'layout_id = ?'; $args[] = $lid ?: null; $sets[] = 'layout_builtin = NULL'; $what[] = $lid ?: 'none';
    }
    $classic = $body['classic'] ?? null;
    $chose_layout = array_key_exists('layout', $body) || (array_key_exists('layout_id', $body) && $body['layout_id'] > 0);
    if ($classic === null && $chose_layout) $classic = false;
    if ($classic !== null) { $sets[] = 'use_beta = ?'; $args[] = $classic ? 0 : 1; $what[] = $classic ? 'classic' : 'layout display'; }

    $timer = pk_ensure_timer_row($db, (int)$s['id'], pk_user_beta_pref($db, (int)$actor['id']));
    $args[] = (int)$timer['id'];
    $db->prepare('UPDATE timer_state SET ' . implode(', ', $sets) . ", updated_at = datetime('now') WHERE id = ?")->execute($args);
    db_log_activity((int)$actor['id'], "set event timer display: event #$event_id → " . implode(', ', $what));
    return gn_ok(['event_id' => $event_id, 'timer' => gn_timer_shape($db, (int)$s['id']), 'changed' => true,
                  'timer_url' => rtrim(get_site_url(), '/') . '/timer.php?event_id=' . $event_id]);
}
