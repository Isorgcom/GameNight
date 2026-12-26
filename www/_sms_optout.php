<?php
/**
 * Numbers that asked for texts to stop.
 *
 * A guest who replies STOP is cut off by the text provider itself. Until
 * v1.50.0 the site never learned of it: Surge (like most providers) answers
 * the STOP on its own and keeps it from the webhook, so the site went on
 * sending texts the provider refused, and the host was told nothing.
 *
 * The record is the sms_optouts table (db.php), one row per 10-digit number.
 * It is fed three ways, named in its source column:
 *   keyword   a STOP that did reach sms_webhook.php (a provider that passes
 *             it on)
 *   provider  the provider's own notice: Surge's contact.opted_out and
 *             contact.opted_in events, or a message.failed whose reason is
 *             the opt-out
 *   refused   the provider refused a send because the number had opted out.
 *             This is how a number that stopped before any of this existed
 *             is found: the next text to it is refused, and that is noted.
 *
 * What follows from a row with stopped = 1:
 *   - send_sms() does not text the number. The one exception is an answer to
 *     a text that number has just sent us (see send_sms());
 *   - send_notification() (auth.php) sends the email instead when there is
 *     one, so an invitation or a reminder still arrives;
 *   - the hosts of every upcoming event the number is on are told, once;
 *   - the event page, the event editor and the conversation view say so.
 *
 * WhatsApp is a different channel with its own STOP (wa_webhook.php) and is
 * not touched by any of this.
 */
require_once __DIR__ . '/db.php';

/** What the send log and the caller are given when a text is held back for this reason. */
const SMS_OPTOUT_NOTE = 'Not sent: this number replied STOP.';

/**
 * The words that stop texts and the words that start them again: the
 * carriers' own lists, less CANCEL, which is a host command here
 * (sms_admin.php). A provider that enforces STOP itself acts on all of them,
 * so the site has to agree with it on every one.
 */
const SMS_STOP_WORDS  = ['stop', 'stopall', 'unsubscribe', 'quit', 'end', 'optout', 'revoke'];
const SMS_START_WORDS = ['start', 'subscribe', 'unstop'];

/** The 10-digit key (the one sms_log.phone_digits uses), or '' for anything that is not a US number. */
function sms_optout_digits(string $phone): string {
    $d = preg_replace('/\D/', '', $phone);
    if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);
    return strlen($d) === 10 ? $d : '';
}

function _sms_optout_fmt(string $digits): string {
    return substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6, 4);
}

/** Has this number asked for texts to stop? */
function sms_optout_is_stopped(string $phone): bool {
    $d = sms_optout_digits($phone);
    if ($d === '') return false;
    try {
        $q = get_db()->prepare('SELECT 1 FROM sms_optouts WHERE phone_digits = ? AND stopped = 1');
        $q->execute([$d]);
        return (bool)db_val($q);
    } catch (Throwable $e) {
        return false;
    }
}

/** For a list of numbers: the ones that are stopped, as [digits => true]. */
function sms_optout_among(array $phones): array {
    $want = [];
    foreach ($phones as $p) {
        $d = sms_optout_digits((string)$p);
        if ($d !== '') $want[$d] = true;
    }
    if (!$want) return [];
    $out = [];
    try {
        foreach (array_chunk(array_keys($want), 400) as $chunk) {
            $q = get_db()->prepare('SELECT phone_digits FROM sms_optouts WHERE stopped = 1 AND phone_digits IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $q->execute(array_map('strval', $chunk));
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $d) $out[(string)$d] = true;
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}

/**
 * The names on one event's guest list that cannot be texted, lowercased, as
 * [name => true]. A guest with an account is texted at the account's number,
 * anyone else at the number typed on the invite, the way the sender chooses
 * (dispatch_queued_notification()). Both the name on the invite and the
 * account's own name are returned, since a page may know the guest by either.
 */
function sms_optout_names_on_event(PDO $db, int $event_id): array {
    if ($event_id <= 0) return [];
    try {
        $q = $db->prepare('SELECT ei.username, ei.phone AS inv_phone, ei.user_id, u.username AS acct_name, u.phone AS acct_phone
                           FROM event_invites ei LEFT JOIN users u ON u.id = ei.user_id
                           WHERE ei.event_id = ?');
        $q->execute([$event_id]);
        $rows = $q->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
    $phones = [];
    foreach ($rows as $r) $phones[] = !empty($r['user_id']) ? (string)($r['acct_phone'] ?? '') : (string)($r['inv_phone'] ?? '');
    $stopped = sms_optout_among($phones);
    if (!$stopped) return [];
    $names = [];
    foreach ($rows as $i => $r) {
        if (!isset($stopped[sms_optout_digits($phones[$i])])) continue;
        $names[strtolower(trim((string)$r['username']))] = true;
        if (!empty($r['acct_name'])) $names[strtolower(trim((string)$r['acct_name']))] = true;
    }
    return $names;
}

/**
 * A moment as the table keeps it (UTC). $at is the provider's own timestamp
 * when it sent one. Never later than now: a clock that runs ahead must not be
 * able to outrank what happens next.
 */
function _sms_optout_when(?string $at): string {
    $now = time();
    $t   = ($at !== null && $at !== '') ? strtotime($at) : false;
    if ($t === false || $t > $now) $t = $now;
    return gmdate('Y-m-d H:i:s', $t);
}

function _sms_optout_account_id(string $digits): int {
    try {
        $q = get_db()->prepare('SELECT id FROM users WHERE phone = ? OR phone = ? ORDER BY id LIMIT 1');
        $q->execute([_sms_optout_fmt($digits), $digits]);
        return (int)db_val($q);
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Record that a number asked for texts to stop. True when this is news (the
 * number was not already stopped), and then the hosts are told once the
 * request has finished its own work.
 *
 * The provider sends its notices more than once and not always in order, so
 * a change is taken only when it is not older than the one on file.
 */
function sms_optout_stop(string $phone, string $source, ?string $provider = null, ?string $contact_ref = null, ?string $at = null): bool {
    $d = sms_optout_digits($phone);
    if ($d === '') return false;
    try {
        $st = get_db()->prepare(
            "INSERT INTO sms_optouts (phone_digits, stopped, source, provider, contact_ref, changed_at, hosts_told_at)
             VALUES (?, 1, ?, ?, ?, ?, NULL)
             ON CONFLICT(phone_digits) DO UPDATE SET
                 stopped = 1, source = excluded.source, provider = excluded.provider,
                 contact_ref = COALESCE(excluded.contact_ref, sms_optouts.contact_ref),
                 changed_at = excluded.changed_at, hosts_told_at = NULL
             WHERE sms_optouts.stopped = 0 AND excluded.changed_at >= sms_optouts.changed_at"
        );
        $st->execute([$d, $source, $provider, $contact_ref, _sms_optout_when($at)]);
        $news = $st->rowCount() === 1;
    } catch (Throwable $e) {
        // Not fatal: the provider goes on refusing the number, and the next
        // refusal is noted the same way.
        error_log('GameNight: a STOP could not be recorded: ' . $e->getMessage());
        return false;
    }
    if (!$news) return false;
    db_log_activity(_sms_optout_account_id($d),
        'Texts stopped for ' . _sms_optout_fmt($d) . ' (' . $source . ($provider ? ', ' . $provider : '') . ')');
    _sms_optout_later($d, true);
    return true;
}

/** Record that a stopped number asked for texts again. True when it was stopped. */
function sms_optout_start(string $phone, string $source, ?string $at = null): bool {
    $d = sms_optout_digits($phone);
    if ($d === '') return false;
    $when = _sms_optout_when($at);
    try {
        $db = get_db();
        // Were the hosts told it had stopped? Only then is "back on" worth a word.
        $q = $db->prepare('SELECT hosts_told_at FROM sms_optouts WHERE phone_digits = ? AND stopped = 1');
        $q->execute([$d]);
        $told = db_val($q);
        $st = $db->prepare('UPDATE sms_optouts SET stopped = 0, source = ?, changed_at = ?, hosts_told_at = NULL
                            WHERE phone_digits = ? AND stopped = 1 AND changed_at <= ?');
        $st->execute([$source, $when, $d, $when]);
        if ($st->rowCount() !== 1) return false;
    } catch (Throwable $e) {
        error_log('GameNight: a START could not be recorded: ' . $e->getMessage());
        return false;
    }
    db_log_activity(_sms_optout_account_id($d), 'Texts back on for ' . _sms_optout_fmt($d) . ' (' . $source . ')');
    if ($told) _sms_optout_later($d, false);
    return true;
}

/**
 * Did the provider refuse this send because the number has opted out?
 * $raw is the provider's answer as send_sms() logs it.
 *   Surge   422 {"error":{"type":"opted_out","message":"This contact has opted out of messages."}}
 *   Twilio  400 {"code":21610,"message":"Attempt to send to unsubscribed recipient", ...}
 *   Telnyx  400 {"errors":[{"code":"40300","title":"Blocked due to STOP message", ...}]}
 * Plivo and Vonage accept the text and fail it afterwards, so there is
 * nothing to read here for them; a STOP reaches the webhook with both.
 */
function sms_optout_refusal(string $provider, string $raw): bool {
    $j = json_decode($raw, true);
    if (!is_array($j)) return false;
    switch ($provider) {
        case 'surge':
            return is_array($j['error'] ?? null) && ($j['error']['type'] ?? '') === 'opted_out';
        case 'twilio':
            return (int)($j['code'] ?? 0) === 21610;
        case 'telnyx':
            foreach ((array)($j['errors'] ?? []) as $e) {
                if (is_array($e) && (string)($e['code'] ?? '') === '40300') return true;
            }
            return false;
    }
    return false;
}

/**
 * The number behind a Surge contact id. Surge's opt-out notice carries only
 * the id (ctc_...). Everything this site has sent to or received from that
 * contact has the id in the answer kept in the send log, so the log is asked
 * first; Surge itself only when the log has nothing.
 *
 * Returns the 10 digits, '' when the contact is not one this site knows, or
 * null when Surge could not be asked just now (the caller answers the notice
 * with an error and Surge sends it again later).
 */
function sms_optout_surge_contact_phone(PDO $db, string $contact_id): ?string {
    if (!preg_match('/^ctc_[A-Za-z0-9]{6,64}$/', $contact_id)) return '';
    try {
        $q = $db->prepare("SELECT phone_digits FROM sms_log
                           WHERE provider = 'surge' AND phone_digits IS NOT NULL AND raw_response LIKE ?
                           ORDER BY id DESC LIMIT 1");
        $q->execute(['%"' . $contact_id . '"%']);
        $d = (string)db_val($q);
        if ($d !== '') return $d;
    } catch (Throwable $e) { /* fall through to asking Surge */ }

    $key = (string)get_setting('sms_token');
    if ($key === '') return '';
    $ch = curl_init('https://api.surge.app/contacts/' . rawurlencode($contact_id));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $key],
    ]);
    $response = curl_exec($ch);
    $curlErr  = curl_error($ch);
    $code     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($curlErr || $code === 429 || $code >= 500) return null;
    if ($code < 200 || $code >= 300) return '';
    $j = json_decode((string)$response, true);
    return sms_optout_digits(is_array($j) ? (string)($j['phone_number'] ?? '') : '');
}

/* ── Telling the hosts ────────────────────────────────────────────────────── */

/**
 * Hosts are told after the request has finished what it was doing, never from
 * inside it: a stop is often found in the middle of a send (send_sms() inside
 * send_notification()), and a second notification started there would wipe
 * the first one's log context and its error.
 */
function _sms_optout_later(string $digits, bool $stopped): void {
    static $registered = false;
    $GLOBALS['_sms_optout_later'][] = [$digits, $stopped];
    if (!$registered) {
        $registered = true;
        register_shutdown_function('sms_optout_flush');
    }
}

function sms_optout_flush(): void {
    $todo = $GLOBALS['_sms_optout_later'] ?? [];
    $GLOBALS['_sms_optout_later'] = [];
    foreach ($todo as [$digits, $stopped]) {
        try {
            $db = get_db();
            if ($stopped) sms_optout_tell_hosts($db, $digits);
            else          _sms_optout_notify($db, $digits, false);
        } catch (Throwable $e) {
            error_log('GameNight: hosts could not be told about a text opt-out: ' . $e->getMessage());
        }
    }
}

/**
 * Tell the hosts that a number has stopped texts. The row is claimed first,
 * so two requests that find the same stop tell the hosts once between them.
 * Returns how many hosts were told.
 */
function sms_optout_tell_hosts(PDO $db, string $digits): int {
    $c = $db->prepare("UPDATE sms_optouts SET hosts_told_at = datetime('now')
                       WHERE phone_digits = ? AND stopped = 1 AND hosts_told_at IS NULL");
    $c->execute([$digits]);
    if ($c->rowCount() !== 1) return 0;
    return _sms_optout_notify($db, $digits, true);
}

/**
 * The safety net, run by cron.php: stops whose hosts were never told (the
 * request that found them died first, or its save was refused). Rows under
 * two minutes old are left to the request that made them.
 */
function sms_optout_tell_hosts_pending(PDO $db): int {
    $list = $db->query("SELECT phone_digits FROM sms_optouts
                        WHERE stopped = 1 AND hosts_told_at IS NULL
                          AND changed_at < datetime('now', '-2 minutes')")->fetchAll(PDO::FETCH_COLUMN);
    $told = 0;
    foreach ($list as $d) $told += sms_optout_tell_hosts($db, (string)$d);
    return $told;
}

/**
 * The upcoming events a number is on the guest list of, one entry per event:
 * event_id, title, created_by, name (as the host wrote it), user_id (0 for a
 * guest with no account) and has_email (there is an address to fall back on).
 */
function sms_optout_guest_events(PDO $db, string $digits): array {
    try {
        $today = (new DateTime('now', new DateTimeZone(get_setting('timezone', 'UTC'))))->format('Y-m-d');
    } catch (Throwable $e) {
        $today = gmdate('Y-m-d');
    }
    // Numbers are stored as typed, so they are compared digit for digit in
    // PHP; the last four digits sit together in every way a number is
    // written, which lets SQL leave nearly every row out first.
    $tail = '%' . substr($digits, -4);
    $q = $db->prepare(
        "SELECT e.id AS event_id, e.title, e.created_by, ei.username, ei.user_id,
                ei.phone AS inv_phone, ei.email AS inv_email, u.phone AS acct_phone, u.email AS acct_email
         FROM event_invites ei
         JOIN events e ON e.id = ei.event_id
         LEFT JOIN users u ON u.id = ei.user_id
         WHERE e.start_date >= ? AND e.cancelled_at IS NULL
           AND COALESCE(ei.approval_status, 'approved') <> 'denied'
           AND (ei.phone LIKE ? OR u.phone LIKE ?)
         ORDER BY e.start_date, e.id, (ei.occurrence_date IS NULL) DESC"
    );
    $q->execute([$today, $tail, $tail]);
    $out = [];
    foreach ($q->fetchAll() as $r) {
        $acct  = !empty($r['user_id']);
        $phone = $acct ? (string)($r['acct_phone'] ?? '') : (string)($r['inv_phone'] ?? '');
        if (sms_optout_digits($phone) !== $digits) continue;
        $eid = (int)$r['event_id'];
        if (isset($out[$eid])) continue;
        $email = $acct ? (string)($r['acct_email'] ?? '') : (string)($r['inv_email'] ?? '');
        $out[$eid] = [
            'event_id'   => $eid,
            'title'      => (string)$r['title'],
            'created_by' => (int)$r['created_by'],
            'name'       => (string)$r['username'],
            'user_id'    => $acct ? (int)$r['user_id'] : 0,
            'has_email'  => trim($email) !== '',
        ];
    }
    return array_values($out);
}

/** "Friday Poker", or "A" and "B", or "A", "B" and 2 more. */
function _sms_optout_titles(array $titles): string {
    $t = array_map(fn($x) => '"' . $x . '"', array_values($titles));
    $n = count($t);
    if ($n <= 1) return $t[0] ?? 'your event';
    if ($n === 2) return $t[0] . ' and ' . $t[1];
    return $t[0] . ', ' . $t[1] . ' and ' . ($n - 2) . ' more';
}

/**
 * One notice per host (the event's creator and its managers, the people
 * sms_conv_notify_hosts() tells about a text reply), naming every upcoming
 * event of theirs the guest is on. A stop goes to the bell and to the host's
 * own email or phone; "back on" goes to the bell only.
 */
function _sms_optout_notify(PDO $db, string $digits, bool $stopped): int {
    require_once __DIR__ . '/_notifications.php';
    $byHost = [];
    foreach (sms_optout_guest_events($db, $digits) as $ev) {
        $h = $db->prepare("SELECT u.id, u.phone FROM users u WHERE u.id = ?
                           UNION
                           SELECT u.id, u.phone FROM event_invites ei JOIN users u ON u.id = ei.user_id
                           WHERE ei.event_id = ? AND ei.event_role = 'manager' AND " . event_rights_sql('ei.host_rights'));
        $h->execute([$ev['created_by'], $ev['event_id']]);
        $hostRows = $h->fetchAll();
        // And whoever runs it without a place on the list (issue 190).
        $offIds = array_keys(event_offlist_hosts($db, (int)$ev['event_id']));
        if ($offIds) {
            $oh = $db->prepare('SELECT id, phone FROM users WHERE id IN (' . implode(',', array_fill(0, count($offIds), '?')) . ')');
            $oh->execute($offIds);
            $hostRows = array_merge($hostRows, $oh->fetchAll());
        }
        foreach ($hostRows as $host) {
            $uid = (int)$host['id'];
            // A host who stopped texts on their own phone knows.
            if ($uid === $ev['user_id'] || sms_optout_digits((string)($host['phone'] ?? '')) === $digits) continue;
            if (!isset($byHost[$uid])) $byHost[$uid] = ['name' => $ev['name'], 'has_email' => true, 'events' => []];
            $byHost[$uid]['events'][$ev['event_id']] = $ev['title'];
            if (!$ev['has_email']) $byHost[$uid]['has_email'] = false;
        }
    }
    $site = get_site_url();
    foreach ($byHost as $uid => $n) {
        $name   = $n['name'] !== '' ? $n['name'] : _sms_optout_fmt($digits);
        $events = _sms_optout_titles($n['events']);
        $link   = '/event.php?id=' . (int)array_key_first($n['events']);
        if ($stopped) {
            $subject = "$name has stopped texts";
            $what    = "$name replied STOP, so the site can no longer text them.";
            $then    = $n['has_email']
                ? "Invitations and reminders for $events will go to their email instead."
                : "There is no email on file for them, so they will not hear about $events from the site. Add an email for them, or let them know yourself.";
            $back    = 'They can text START to get texts again.';
            $html    = '<p><strong>' . htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE) . '</strong> replied STOP, so the site can no longer text them.</p>'
                     . '<p>' . htmlspecialchars($then, ENT_QUOTES | ENT_SUBSTITUTE) . '</p>'
                     . '<p>' . $back . '</p>'
                     . '<p><a href="' . htmlspecialchars($site . $link, ENT_QUOTES | ENT_SUBSTITUTE) . '">Open the event</a></p>';
            $sms     = "$name replied STOP, so the site can no longer text them. "
                     . ($n['has_email'] ? 'Their notices will go by email.' : 'There is no email on file for them.')
                     . ' ' . $site . $link;
            notify_user_direct($db, (int)$uid, 'sms_optout', $subject, "$what $then $back", $link, $sms, $html);
        } else {
            notify_user_direct($db, (int)$uid, 'sms_optout', "$name is getting texts again",
                "$name turned texts back on, so invitations and reminders for $events can reach their phone again.",
                $link, null, null, false);
        }
    }
    return count($byHost);
}
