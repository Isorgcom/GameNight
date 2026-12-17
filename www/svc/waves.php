<?php
/**
 * Service layer: invitations in waves.
 *
 * Every guest on an event's list is in a wave (event_invites.invite_wave, 1
 * unless the host says otherwise). Wave 1 is invited by Send Invitations, as
 * always. A guest in a later wave is HELD (approval_status = 'held') until
 * that wave is sent: not invited, not able to see the event, sent nothing,
 * on no guest list and holding no seat. Sending a wave turns its held guests
 * into invited ones and queues their invitations; from then on a Yes takes a
 * seat whichever wave the guest came in with.
 *
 * A wave goes out by hand (event_wave_send()), or at a time the host set
 * (event_wave_schedule(), run by cron.php through event_waves_run_due()). A
 * timer that comes up while the event is full, or before the first
 * invitations went out, is not sent: the host is told and can send by hand.
 *
 * event_invite_waves holds one row per later wave the host has touched: its
 * timer, when it went out, when a timer was passed over. A wave with no row
 * is simply unsent with no timer.
 */

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../_notifications.php';

const GN_WAVE_MAX = 9;

/**
 * Have the first invitations gone out? Yes when any invitation for the event
 * was sent or is queued; also when nobody in the first wave is waiting for
 * one (it is empty, or everyone in it has answered), and on a site that sends
 * no notifications at all.
 */
function event_first_invites_out(PDO $db, int $event_id): bool {
    if (get_setting('notifications_enabled', '0') !== '1') return true;
    $q = $db->prepare("SELECT 1 FROM event_notifications_sent WHERE event_id = ? AND notification_type = 'invite' LIMIT 1");
    $q->execute([$event_id]);
    if (db_val($q)) return true;
    $q = $db->prepare("SELECT 1 FROM pending_notifications WHERE event_id = ? AND notify_type = 'invite' LIMIT 1");
    $q->execute([$event_id]);
    if (db_val($q)) return true;
    $q = $db->prepare("SELECT 1 FROM event_invites ei JOIN events e ON e.id = ei.event_id
                       WHERE ei.event_id = ? AND ei.occurrence_date IS NULL AND ei.approval_status = 'approved'
                         AND ei.rsvp IS NULL AND (ei.user_id IS NULL OR ei.user_id <> e.created_by) LIMIT 1");
    $q->execute([$event_id]);
    return !db_val($q);
}

/**
 * The waves after the first, in order: each one that has people or that the
 * host has given a timer. For each: wave, people (everyone in it), held (not
 * invited yet), sent_at, send_at (the timer, UTC), skipped_at, skip_reason
 * ('full' | 'first_not_sent' | 'started').
 */
function event_waves(PDO $db, int $event_id): array {
    $out = [];
    $q = $db->prepare("SELECT invite_wave AS wave, COUNT(*) AS people, SUM(approval_status = 'held') AS held
                       FROM event_invites WHERE event_id = ? AND occurrence_date IS NULL AND invite_wave > 1
                       GROUP BY invite_wave");
    $q->execute([$event_id]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['wave']] = ['wave' => (int)$r['wave'], 'people' => (int)$r['people'], 'held' => (int)$r['held'],
                                 'sent_at' => null, 'send_at' => null, 'skipped_at' => null, 'skip_reason' => null];
    }
    $w = $db->prepare('SELECT wave, send_at, sent_at, skipped_at, skip_reason FROM event_invite_waves WHERE event_id = ? AND wave > 1');
    $w->execute([$event_id]);
    foreach ($w->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $n = (int)$r['wave'];
        // A row for a wave nobody is in any more matters only while its timer is still to come.
        if (!isset($out[$n])) {
            if ($r['sent_at'] !== null || $r['send_at'] === null) continue;
            $out[$n] = ['wave' => $n, 'people' => 0, 'held' => 0];
        }
        $out[$n]['sent_at']     = $r['sent_at'];
        // A timer that was passed over is history, not a time still to come.
        $out[$n]['send_at']     = ($r['sent_at'] === null && $r['skipped_at'] === null) ? $r['send_at'] : null;
        $out[$n]['skipped_at']  = $r['sent_at'] === null ? $r['skipped_at'] : null;
        $out[$n]['skip_reason'] = $r['sent_at'] === null ? $r['skip_reason'] : null;
    }
    ksort($out);
    return array_values($out);
}

/**
 * Send one wave: its held guests become invited, their invitations are
 * queued, and the wave is marked sent. Safe to repeat (a wave with nobody
 * held any more sends nothing). $by is the account pressing the button, null
 * for the timer. Returns ['ok', 'wave', 'invited' => n, 'queued' => n,
 * 'names' => [...], 'open' => seats open afterwards or null for no limit].
 * The caller has checked that the event exists, is not cancelled and is
 * theirs to run.
 */
function event_wave_send(PDO $db, int $event_id, int $wave, ?int $by): array {
    if ($wave < 2 || $wave > GN_WAVE_MAX) return gn_err('bad_field', 'There is no such wave.', 400);
    $ev = $db->prepare('SELECT id, league_id, created_by FROM events WHERE id = ?');
    $ev->execute([$event_id]);
    $e = db_one($ev, PDO::FETCH_ASSOC);
    if (!$e) return gn_err('event_not_found', 'No such event.', 404);

    $own = !$db->inTransaction();
    if ($own) $db->exec('BEGIN IMMEDIATE');
    try {
        $h = $db->prepare("SELECT id, username, user_id, email, phone FROM event_invites
                           WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'held' AND invite_wave = ?
                           ORDER BY COALESCE(sort_order, 999999), id");
        $h->execute([$event_id, $wave]);
        $rows = $h->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            if ($own) $db->rollBack();
            return gn_err('wave_empty', 'Nobody in that wave is waiting to be invited.', 409);
        }
        $db->prepare("UPDATE event_invites SET approval_status = 'approved'
                      WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'held' AND invite_wave = ?")
           ->execute([$event_id, $wave]);
        $db->prepare("INSERT INTO event_invite_waves (event_id, wave, sent_at, sent_by) VALUES (?, ?, CURRENT_TIMESTAMP, ?)
                      ON CONFLICT(event_id, wave) DO UPDATE SET sent_at = CURRENT_TIMESTAMP, sent_by = excluded.sent_by,
                                                                skipped_at = NULL, skip_reason = NULL")
           ->execute([$event_id, $wave, $by]);
        recompact_sort_order($db, $event_id);
        if ($own) $db->commit();
    } catch (Throwable $t) { if ($own && $db->inTransaction()) $db->rollBack(); throw $t; }

    // The event's league: what a save does for every other guest, done now
    // for these (a held guest is not told about the league before their wave).
    $league_id = (int)($e['league_id'] ?? 0);
    $inviter   = $by ?? (int)$e['created_by'];
    if ($league_id > 0) {
        foreach ($rows as $r) {
            try { auto_add_pending_to_league($db, $league_id, (string)$r['username'], (string)($r['email'] ?? ''), (string)($r['phone'] ?? ''), $inviter); }
            catch (Throwable $t) { error_log('[GameNight] wave ' . $wave . ' of event ' . $event_id . ': league step failed for one guest: ' . $t->getMessage()); }
        }
    }

    // Their invitations, the way Send Invitations queues them.
    $queued = 0;
    if (get_setting('notifications_enabled', '0') === '1') {
        $told = $db->prepare("SELECT 1 FROM event_notifications_sent WHERE event_id = ? AND notification_type = 'invite' AND occurrence_date = '' AND user_identifier = ?");
        $q = $db->prepare("INSERT INTO pending_notifications (event_id, username, user_id, notify_type) VALUES (?, ?, ?, 'invite')");
        foreach ($rows as $r) {
            $told->execute([$event_id, strtolower((string)$r['username'])]);
            if (db_val($told)) continue;
            $q->execute([$event_id, $r['username'], $r['user_id'] !== null ? (int)$r['user_id'] : null]);
            $queued++;
        }
    }
    // And their reminders, which were never queued while they were held.
    try { queue_reminders_for_event($db, $event_id); }
    catch (Throwable $t) { error_log('[GameNight] wave ' . $wave . ' of event ' . $event_id . ': reminders could not be queued: ' . $t->getMessage()); }
    db_log_activity($by ?? 0, ($by === null ? 'timer sent' : 'sent') . " wave $wave to " . count($rows) . " guest(s) on event id: $event_id");
    if ($queued > 0 && function_exists('drain_queue_async')) drain_queue_async();

    $cap = event_capacity($db, $event_id);
    return gn_ok(['event_id' => $event_id, 'wave' => $wave, 'invited' => count($rows), 'queued' => $queued,
                  'names' => array_map(fn($r) => (string)$r['username'], $rows),
                  'open' => (int)$cap['capacity'] > 0 ? (int)$cap['open'] : null]);
}

/**
 * Set, change or clear ($send_at_utc null) the time a wave goes out by
 * itself. 'Y-m-d H:i:s' in UTC, in the future. A wave that has been sent has
 * no timer.
 */
function event_wave_schedule(PDO $db, int $event_id, int $wave, ?string $send_at_utc): array {
    if ($wave < 2 || $wave > GN_WAVE_MAX) return gn_err('bad_field', 'There is no such wave.', 400);
    $s = $db->prepare('SELECT sent_at FROM event_invite_waves WHERE event_id = ? AND wave = ?');
    $s->execute([$event_id, $wave]);
    $row = db_one($s, PDO::FETCH_ASSOC);
    if ($row && $row['sent_at'] !== null) return gn_err('wave_sent', 'That wave has already been sent.', 409);
    if ($send_at_utc !== null) {
        $ts = strtotime($send_at_utc . ' UTC');
        if ($ts === false || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $send_at_utc)) return gn_err('bad_field', 'That is not a date and time.', 400);
        if ($ts <= time()) return gn_err('bad_field', 'That time has already passed.', 400);
        $st = $db->prepare('SELECT start_date, start_time FROM events WHERE id = ?');
        $st->execute([$event_id]);
        $e = db_one($st, PDO::FETCH_ASSOC);
        if ($e && event_start_ts($e) !== null && $ts >= event_start_ts($e)) return gn_err('bad_field', 'That is after the event starts.', 400);
    }
    $db->prepare("INSERT INTO event_invite_waves (event_id, wave, send_at) VALUES (?, ?, ?)
                  ON CONFLICT(event_id, wave) DO UPDATE SET send_at = excluded.send_at, skipped_at = NULL, skip_reason = NULL")
       ->execute([$event_id, $wave, $send_at_utc]);
    return gn_ok(['event_id' => $event_id, 'wave' => $wave, 'send_at' => $send_at_utc]);
}

/**
 * When an event starts, as a Unix time, or null when its row has no usable
 * date. An event's date and time are wall-clock in the site's timezone.
 */
function event_start_ts(array $e): ?int {
    $d = (string)($e['start_date'] ?? '');
    if ($d === '') return null;
    $t = (string)($e['start_time'] ?? '');
    try {
        return (new DateTime($d . ' ' . ($t !== '' ? $t : '00:00'), new DateTimeZone(get_setting('timezone', 'UTC'))))->getTimestamp();
    } catch (Throwable $x) { return null; }
}

/** '2026-12-20T18:30' as typed in $tz, to 'Y-m-d H:i:s' UTC; null when it is not a date and time. */
function wave_local_to_utc(string $local, string $tz): ?string {
    if (!preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::\d{2})?$/', trim($local), $m)) return null;
    try {
        $dt = new DateTime($m[1] . ' ' . $m[2] . ':00', new DateTimeZone($tz));
        // A date that does not exist ("2026-02-31") rolls over instead of failing.
        if ($dt->format('Y-m-d H:i') !== $m[1] . ' ' . $m[2]) return null;
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    } catch (Throwable $x) { return null; }
}

/**
 * The waves whose people are invited as soon as they are on the list:
 * [wave => true]. Wave 1 always (Send Invitations is its send), and each later
 * wave that has gone out. A guest put in any other wave is held.
 */
function event_waves_out(PDO $db, int $event_id): array {
    $out = [1 => true];
    $q = $db->prepare('SELECT wave FROM event_invite_waves WHERE event_id = ? AND sent_at IS NOT NULL');
    $q->execute([$event_id]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $w) $out[(int)$w] = true;
    return $out;
}

// ── For a host, by whichever door (the site, the API, the connector) ────────

/** How an event's waves stand: seating, seats, whether the first invitations are out, and each later wave. */
function gn_waves_get(PDO $db, array $actor, int $event_id): array {
    $ev = gn_event_guard($db, $actor, $event_id, true);
    if (isset($ev['ok'])) return $ev;
    return gn_ok(event_waves_state($db, $event_id));
}

/** The same, with no permission check: for a caller that has made its own. */
function event_waves_state(PDO $db, int $event_id): array {
    $cap = event_capacity($db, $event_id);
    $waves = [];
    foreach (event_waves($db, $event_id) as $w) {
        $waves[] = ['wave' => $w['wave'], 'people' => $w['people'], 'held' => $w['held'],
                    'sent_at' => gn_iso($w['sent_at']), 'send_at' => gn_iso($w['send_at']),
                    'skipped_at' => gn_iso($w['skipped_at']), 'skip_reason' => $w['skip_reason']];
    }
    return ['event_id' => $event_id, 'seating' => (string)($cap['mode'] ?? 'list'),
            'capacity' => (int)$cap['capacity'] > 0 ? (int)$cap['capacity'] : null,
            'open' => (int)$cap['capacity'] > 0 ? (int)$cap['open'] : null,
            'first_invitations_out' => event_first_invites_out($db, $event_id), 'waves' => $waves];
}

/** Send a wave now. */
function gn_wave_send(PDO $db, array $actor, int $event_id, int $wave): array {
    $ev = gn_event_guard($db, $actor, $event_id);
    if (isset($ev['ok'])) return $ev;
    $res = event_wave_send($db, $event_id, $wave, (int)$actor['id']);
    if (empty($res['ok'])) return $res;
    unset($res['names']);
    return $res + ['notifications_off' => get_setting('notifications_enabled', '0') !== '1'];
}

/** Set ($send_at_utc 'Y-m-d H:i:s') or clear (null) a wave's timer. */
function gn_wave_schedule(PDO $db, array $actor, int $event_id, int $wave, ?string $send_at_utc): array {
    $ev = gn_event_guard($db, $actor, $event_id);
    if (isset($ev['ok'])) return $ev;
    if ($send_at_utc !== null) {
        // A timer sends invitations later, so setting one needs what sending needs.
        if ($e = gn_needs_messages($actor, 'A wave that goes out by itself')) return $e;
        $h = $db->prepare("SELECT 1 FROM event_invites WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'held' AND invite_wave = ? LIMIT 1");
        $h->execute([$event_id, $wave]);
        if (!db_val($h)) return gn_err('wave_empty', 'Nobody in that wave is waiting to be invited.', 409);
    }
    $res = event_wave_schedule($db, $event_id, $wave, $send_at_utc);
    if (empty($res['ok'])) return $res;
    db_log_activity((int)$actor['id'], ($send_at_utc === null ? "cleared the timer of wave $wave" : "set wave $wave to go out at $send_at_utc UTC") . " on event id: $event_id");
    $res['send_at'] = gn_iso($send_at_utc);
    return $res;
}

/**
 * The same from a request body: {"send_at": a moment with its UTC offset, or
 * null to clear the timer}.
 */
function gn_wave_schedule_body(PDO $db, array $actor, int $event_id, int $wave, array $body): array {
    if ($bad = array_diff(array_keys($body), ['send_at'])) return gn_err('unknown_field', 'Unknown field: ' . implode(', ', $bad) . '.', 400);
    if (!array_key_exists('send_at', $body)) return gn_err('bad_field', 'Give send_at: a time with its UTC offset, or null for no timer.', 400);
    $at = $body['send_at'];
    if ($at === null || $at === '') return gn_wave_schedule($db, $actor, $event_id, $wave, null);
    require_once __DIR__ . '/../api/_time.php';
    $p = is_string($at) ? api_parse_inbound_at($at, new DateTimeZone('UTC')) : null;
    if (!$p || $p[1] === null) return gn_err('bad_date', 'send_at must be a time with its UTC offset, such as 2026-12-12T19:00:00-06:00.', 400);
    return gn_wave_schedule($db, $actor, $event_id, $wave, $p[0] . ' ' . $p[1] . ':00');
}

/**
 * Cron: every wave whose time has come. Sent when a seat is open and the
 * first invitations have gone out; otherwise passed over, once, and the host
 * is told why and can send it by hand. Returns what happened, for the log.
 */
function event_waves_run_due(PDO $db): array {
    $q = $db->prepare("SELECT w.event_id, w.wave, e.start_date, e.start_time, e.cancelled_at
                       FROM event_invite_waves w JOIN events e ON e.id = w.event_id
                       WHERE w.sent_at IS NULL AND w.skipped_at IS NULL AND w.send_at IS NOT NULL AND w.send_at <= datetime('now')
                       ORDER BY w.send_at, w.event_id, w.wave");
    $q->execute();
    $due = $q->fetchAll(PDO::FETCH_ASSOC);
    $done = [];
    foreach ($due as $d) {
        $eid = (int)$d['event_id']; $wave = (int)$d['wave'];
        try {
            $held = $db->prepare("SELECT COUNT(*) FROM event_invites WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'held' AND invite_wave = ?");
            $held->execute([$eid, $wave]);
            $n = (int)db_val($held);
            $start = event_start_ts($d);
            $cap = event_capacity($db, $eid);
            $reason = null;
            if (!empty($d['cancelled_at']) || $n === 0) {
                // Nothing to send and nobody to tell: the timer is dropped.
                $db->prepare('UPDATE event_invite_waves SET send_at = NULL WHERE event_id = ? AND wave = ? AND sent_at IS NULL')->execute([$eid, $wave]);
                $done[] = "event $eid wave $wave: timer dropped (nobody to invite)";
                continue;
            }
            if ($start !== null && $start <= time())                    $reason = 'started';
            elseif (!event_first_invites_out($db, $eid))                $reason = 'first_not_sent';
            elseif ((int)$cap['capacity'] > 0 && (int)$cap['open'] <= 0) $reason = 'full';

            if ($reason !== null) {
                // Claimed by the update: two runs at once tell the host once.
                $c = $db->prepare('UPDATE event_invite_waves SET skipped_at = CURRENT_TIMESTAMP, skip_reason = ?
                                   WHERE event_id = ? AND wave = ? AND sent_at IS NULL AND skipped_at IS NULL');
                $c->execute([$reason, $eid, $wave]);
                if ($c->rowCount() === 1) {
                    queue_wave_notice($db, $eid, ['kind' => 'skipped', 'wave' => $wave, 'count' => $n, 'reason' => $reason]);
                }
                $done[] = "event $eid wave $wave: not sent ($reason)";
                continue;
            }
            $res = event_wave_send($db, $eid, $wave, null);
            if (!empty($res['ok'])) {
                queue_wave_notice($db, $eid, ['kind' => 'sent', 'wave' => $wave, 'count' => (int)$res['invited'], 'open' => $res['open']]);
                $done[] = "event $eid wave $wave: sent to " . (int)$res['invited'];
            } else {
                $done[] = "event $eid wave $wave: " . (string)($res['code'] ?? 'failed');
            }
        } catch (Throwable $t) {
            error_log("[GameNight] wave $wave of event $eid could not be run: " . $t->getMessage());
            $done[] = "event $eid wave $wave: error";
        }
    }
    if ($done && function_exists('drain_queue_async')) drain_queue_async();
    return $done;
}
