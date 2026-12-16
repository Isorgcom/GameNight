<?php
/**
 * Banned addresses: what the admin page (admin_bans.php) and its endpoint
 * (admin_bans_dl.php) share.
 *
 * The list, the range arithmetic and the enforcement live in db.php under
 * "Banned addresses"; this file is the admin-side reading and writing. Every
 * change here ends in ip_bans_export(), which rewrites the file a request is
 * tested against and the file the host's firewall helper copies.
 */

const IP_BAN_MAX_PER_SUBMIT = 50;
const IP_BAN_NOTE_MAX       = 200;
/** The expiry choices, in days. 'never' and (on an edit) 'keep' are the others. */
const IP_BAN_EXPIRY_DAYS    = [1, 7, 30];

/** A UTC "Y-m-d H:i:s" from the table as the admin's local "Dec 11, 2026 3:04 PM", or ''. */
function ip_bans_fmt(?string $utc, DateTimeZone $tz): string {
    if ($utc === null || $utc === '') return '';
    try {
        return (new DateTime($utc, new DateTimeZone('UTC')))->setTimezone($tz)->format('M j, Y g:i A');
    } catch (Throwable $e) {
        return '';
    }
}

/** "a moment", "40 seconds", "12 minutes", "3 hours", "2 days": always a plural or the one phrase, so the sentence it goes in reads right. */
function ip_bans_age(int $seconds): string {
    if ($seconds < 5)      return 'a moment';
    if ($seconds < 90)     return $seconds . ' seconds';
    if ($seconds < 5400)   return (int)round($seconds / 60) . ' minutes';
    if ($seconds < 172800) return (int)round($seconds / 3600) . ' hours';
    return (int)round($seconds / 86400) . ' days';
}

/** Every ban, newest first, shaped for the page's script. $fw is ip_bans_firewall_status(). */
function ip_bans_admin_rows(?array $fw): array {
    $tz      = new DateTimeZone(display_timezone());
    $in_jail = ($fw && !$fw['stale']) ? array_flip($fw['jail']) : null;
    $out     = [];
    $q = get_db()->query("SELECT b.id, b.cidr, b.note, b.created_at, b.expires_at, b.hits, b.last_hit_at, u.username
                          FROM ip_bans b LEFT JOIN users u ON u.id = b.created_by ORDER BY b.id DESC");
    foreach ($q->fetchAll() as $r) {
        $net = ip_cidr_parse((string)$r['cidr']);
        if (!$net) continue;
        $v6 = strlen($net[0]) === 16;
        // Where the ban is in force: 'on' the firewall has it too, 'off' the
        // site only (so far), 'na' the firewall helper does not do IPv6,
        // '' nothing is reporting.
        $where = '';
        if ($in_jail !== null) $where = $v6 ? 'na' : (isset($in_jail[$r['cidr']]) ? 'on' : 'off');
        $out[] = [
            'id'       => (int)$r['id'],
            'cidr'     => (string)$r['cidr'],
            'show'     => ip_ban_display((string)$r['cidr']),
            'note'     => (string)$r['note'],
            'by'       => (string)($r['username'] ?? ''),
            'added'    => ip_bans_fmt($r['created_at'], $tz),
            'expires'  => ip_bans_fmt($r['expires_at'], $tz),
            'hits'     => (int)$r['hits'],
            'last_hit' => ip_bans_fmt($r['last_hit_at'], $tz),
            'fw'       => $where,
        ];
    }
    return $out;
}

/**
 * The firewall helper's report as the page shows it: a tone ('ok', 'info' or
 * 'warn'), one or two plain sentences, and the firewall's entries this list
 * does not hold. Null when nothing has ever reported, which is the normal
 * state of an install with no helper.
 */
function ip_bans_admin_firewall(?array $fw): ?array {
    if (!$fw) return null;
    $mine = [];
    foreach (ip_bans_active() as $r) $mine[$r['cidr']] = true;
    $extra = [];
    foreach ($fw['jail'] as $c) {
        if (!isset($mine[$c])) $extra[] = ip_ban_display($c);
    }
    $ago  = ip_bans_age($fw['age']) . ' ago';
    $tone = 'info';
    if ($fw['stale']) {
        $tone = 'warn';
        $text = "The firewall helper last reported $ago and should report every 10 minutes. Until it does, treat bans as enforced by the site only. On the server: systemctl status gamenight-bans.timer";
        $extra = [];
    } elseif ($fw['result'] === 'invalid') {
        $tone = 'warn';
        $text = 'The firewall helper refused the list' . ($fw['detail'] !== '' ? ' (' . $fw['detail'] . ')' : '') . " and changed nothing ($ago). Bans are still enforced by the site.";
    } elseif ($fw['result'] === 'nofail2ban' || $fw['result'] === 'nojail') {
        $tone = 'warn';
        $text = "The firewall helper could not reach fail2ban or its jail ($ago). Bans are enforced by the site only.";
    } elseif ($fw['result'] === 'held') {
        $tone = 'warn';
        $text = "The firewall helper held back ($ago): the list would lift {$fw['to_remove']} firewall bans at once. If that is what you mean, run gamenight-sync-bans --force on the server.";
    } elseif ($fw['result'] === 'nolist') {
        $text = "The firewall helper is installed and has nothing to copy yet ($ago).";
    } elseif ($fw['mode'] === 'observe') {
        if (!$fw['current']) {
            $text = "The firewall helper is watching only (observe mode) and has not read the latest change yet. It runs within a minute of one.";
        } elseif ($fw['to_add'] === 0 && $fw['to_remove'] === 0) {
            $tone = 'ok';
            $text = "The firewall helper is watching only (observe mode), and the firewall already matches this list ($ago). It is safe to set GN_MODE=enforce in /etc/default/gamenight-bans on the server.";
        } else {
            $text = "The firewall helper is watching only (observe mode, $ago). Switched to enforce it would add {$fw['to_add']} and lift {$fw['to_remove']}. Bring the two lists together below before you switch.";
        }
    } elseif (!$fw['current']) {
        $text = 'The firewall helper has not read the latest change yet. It runs within a minute of one.';
    } elseif ($fw['to_add'] > 0 || $fw['to_remove'] > 0) {
        $tone = 'warn';
        $text = "The firewall helper could not make every change ($ago): {$fw['to_add']} still to add, {$fw['to_remove']} still to lift. It tries again within 10 minutes. On the server: journalctl -u gamenight-bans";
    } elseif ($fw['chain'] === 'missing') {
        $tone = 'warn';
        $text = "fail2ban lists the bans but the firewall is not holding them ($ago). On the server, restart the jail: see \"Starting after Docker\" in fail2ban/README.md.";
    } else {
        $tone = 'ok';
        $text = "Firewall: in step. Every IPv4 ban on this list is also dropped by the server's firewall (checked $ago).";
    }
    return ['tone' => $tone, 'text' => $text, 'extra' => $extra, 'other' => (int)$fw['other'], 'observe' => $fw['mode'] === 'observe'];
}

/** Everything the page's script redraws from: the list, the firewall line, the room left. */
function ip_bans_admin_payload(): array {
    $fw   = ip_bans_firewall_status();
    $rows = ip_bans_admin_rows($fw);
    return ['bans' => $rows, 'firewall' => ip_bans_admin_firewall($fw), 'max' => IP_BAN_MAX_ROWS];
}

/** 'never', '1', '7', '30' → the SQL value for expires_at (NULL or a UTC timestamp). False when it is none of them. */
function ip_bans_expiry_value(string $choice) {
    if ($choice === 'never') return null;
    if (ctype_digit($choice) && in_array((int)$choice, IP_BAN_EXPIRY_DAYS, true)) {
        return gmdate('Y-m-d H:i:s', time() + (int)$choice * 86400);
    }
    return false;
}

/**
 * The addresses people signed in from in the last 30 days, parsed, as
 * [net, username, is_admin]. Only real sign-ins count ('login' rows): a failed
 * sign-in is logged without an account, so a bot guessing at an admin's
 * password does not make its own address unbannable.
 */
function ip_bans_recent_signins(): array {
    $out = [];
    $q = get_db()->query("SELECT DISTINCT a.ip, u.username, u.role FROM activity_log a JOIN users u ON u.id = a.user_id
                          WHERE a.action = 'login' AND a.created_at > datetime('now', '-30 days')
                            AND a.ip IS NOT NULL AND a.ip != ''");
    foreach ($q->fetchAll() as $r) {
        $net = ip_cidr_parse((string)$r['ip']);
        if ($net) $out[] = [$net, (string)$r['username'], $r['role'] === 'admin'];
    }
    return $out;
}

/**
 * Add bans from whatever was typed or pasted: addresses and ranges split on
 * spaces, commas, semicolons and new lines, so the output of
 * `fail2ban-client get npm-blacklist banip` goes straight in. All or nothing:
 * one entry that cannot be banned and nothing is added.
 *
 * $widen turns a single address into its /24 (IPv4) or /64 (IPv6).
 * $confirmed is the second press, after the caller was told which accounts
 * have signed in from inside the new ranges.
 *
 * Returns ['ok' => true, 'msg' => …] or ['ok' => false, 'error' => …] with
 * 'problems' (a list of [entry, reason]) or 'confirm' (the question to ask).
 */
function ip_bans_admin_add(array $admin, string $text, string $note, string $expiry, bool $widen, bool $confirmed): array {
    $db     = get_db();
    $tokens = preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (!$tokens) return ['ok' => false, 'error' => 'Enter at least one address or range.'];
    if (count($tokens) > IP_BAN_MAX_PER_SUBMIT) {
        return ['ok' => false, 'error' => 'That is ' . count($tokens) . ' entries. Add at most ' . IP_BAN_MAX_PER_SUBMIT . ' at a time.'];
    }
    $note = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $note));
    if (mb_strlen($note) > IP_BAN_NOTE_MAX) return ['ok' => false, 'error' => 'Keep the note to ' . IP_BAN_NOTE_MAX . ' characters.'];
    $expires = ip_bans_expiry_value($expiry);
    if ($expires === false) return ['ok' => false, 'error' => 'Pick how long the ban lasts.'];

    $me      = ip_cidr_parse(get_client_ip());
    $signins = ip_bans_recent_signins();
    $problems = []; $new = []; $left_out = 0;
    foreach ($tokens as $tok) {
        $shown = mb_substr($tok, 0, 60);
        $net   = ip_cidr_parse($tok);
        if (!$net) { $problems[] = [$shown, 'That is not an address or a range.']; continue; }
        if ($widen && $net[1] === strlen($net[0]) * 8) {
            $bits = strlen($net[0]) === 4 ? 24 : 64;
            $net  = [ip_mask($net[0], $bits), $bits];
        }
        $cidr = inet_ntop($net[0]) . '/' . $net[1];
        if (($why = ip_ban_protected($cidr)) !== null) { $problems[] = [$shown, $why]; continue; }
        if ($me && ip_cidr_contains($net, $me)) {
            $problems[] = [$shown, 'It holds the address you are signed in from (' . inet_ntop($me[0]) . ').'];
            continue;
        }
        foreach ($signins as [$snet, $name, $is_admin]) {
            if ($is_admin && ip_cidr_contains($net, $snet)) {
                $problems[] = [$shown, "The admin $name signed in from " . inet_ntop($snet[0]) . ', inside it, in the last 30 days.'];
                continue 2;
            }
        }
        if (($row = ip_ban_match($cidr)) !== null) {
            $problems[] = [$shown, 'Already banned by ' . ip_ban_display((string)$row['cidr']) . '.'];
            continue;
        }
        $new[$cidr] = $net;
    }
    if ($problems) {
        return ['ok' => false, 'error' => 'Nothing was added. ' . (count($problems) === 1 ? 'One entry' : count($problems) . ' entries') . ' cannot be banned:', 'problems' => $problems];
    }
    // Inside one paste, a range makes the addresses it covers redundant.
    foreach ($new as $cidr => $net) {
        foreach ($new as $other => $onet) {
            if ($other !== $cidr && ip_cidr_contains($onet, $net)) { unset($new[$cidr]); $left_out++; break; }
        }
    }
    $have = (int)$db->query('SELECT COUNT(*) FROM ip_bans')->fetchColumn();
    if ($have + count($new) > IP_BAN_MAX_ROWS) {
        return ['ok' => false, 'error' => 'The list holds ' . IP_BAN_MAX_ROWS . " at most and has $have. Remove some, or ban a range in place of its addresses."];
    }
    if (!$confirmed) {
        $names = [];
        foreach ($signins as [$snet, $name, $is_admin]) {
            foreach ($new as $net) {
                if (ip_cidr_contains($net, $snet)) { $names[$name] = true; break; }
            }
        }
        if ($names) {
            $names = array_keys($names);
            $shown = implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? ' and ' . (count($names) - 8) . ' more' : '');
            return ['ok' => false, 'confirm' => (count($names) === 1 ? 'One account has' : count($names) . ' accounts have')
                . " signed in from inside what you are about to ban in the last 30 days: $shown. They will be shut out too."];
        }
    }

    $ins = $db->prepare('INSERT INTO ip_bans (cidr, note, created_by, expires_at) VALUES (?, ?, ?, ?)');
    $db->exec('BEGIN IMMEDIATE');
    try {
        foreach ($new as $cidr => $net) $ins->execute([$cidr, $note, (int)$admin['id'], $expires]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'error' => 'The list could not be saved. Nothing was added.'];
    }
    $for = $expires === null ? 'until lifted' : 'for ' . (int)$expiry . ((int)$expiry === 1 ? ' day' : ' days');
    foreach ($new as $cidr => $net) {
        db_log_activity((int)$admin['id'], 'banned address: ' . ip_ban_display($cidr) . " ($for)", 'warning');
    }
    ip_bans_export();
    $msg = count($new) === 1 ? 'Banned ' . ip_ban_display((string)array_key_first($new)) . '.' : 'Banned ' . count($new) . ' entries.';
    if ($left_out) $msg .= ' ' . ($left_out === 1 ? 'One entry was' : "$left_out entries were") . ' left out because a range in the same list covers ' . ($left_out === 1 ? 'it.' : 'them.');
    return ['ok' => true, 'msg' => $msg];
}

/** Change a ban's note, and its expiry unless $expiry is 'keep'. A new expiry counts from now. */
function ip_bans_admin_update(array $admin, int $id, string $note, string $expiry): array {
    $db = get_db();
    $q  = $db->prepare('SELECT cidr FROM ip_bans WHERE id = ?');
    $q->execute([$id]);
    $cidr = $q->fetchColumn();
    $q->closeCursor();
    if ($cidr === false) return ['ok' => false, 'error' => 'That ban is no longer on the list.'];
    $note = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $note));
    if (mb_strlen($note) > IP_BAN_NOTE_MAX) return ['ok' => false, 'error' => 'Keep the note to ' . IP_BAN_NOTE_MAX . ' characters.'];
    if ($expiry === 'keep') {
        $db->prepare('UPDATE ip_bans SET note = ? WHERE id = ?')->execute([$note, $id]);
        db_log_activity((int)$admin['id'], 'edited banned address: ' . ip_ban_display((string)$cidr) . ' (note)', 'warning');
    } else {
        $expires = ip_bans_expiry_value($expiry);
        if ($expires === false) return ['ok' => false, 'error' => 'Pick how long the ban lasts.'];
        $db->prepare('UPDATE ip_bans SET note = ?, expires_at = ? WHERE id = ?')->execute([$note, $expires, $id]);
        $for = $expires === null ? 'until lifted' : 'for ' . (int)$expiry . ((int)$expiry === 1 ? ' day' : ' days') . ' from now';
        db_log_activity((int)$admin['id'], 'edited banned address: ' . ip_ban_display((string)$cidr) . " (now $for)", 'warning');
    }
    ip_bans_export();
    return ['ok' => true, 'msg' => 'Saved.'];
}

/** Lift a ban. */
function ip_bans_admin_delete(array $admin, int $id): array {
    $db = get_db();
    $q  = $db->prepare('SELECT cidr FROM ip_bans WHERE id = ?');
    $q->execute([$id]);
    $cidr = $q->fetchColumn();
    $q->closeCursor();
    if ($cidr === false) return ['ok' => true, 'msg' => 'That ban was already gone.'];
    $db->prepare('DELETE FROM ip_bans WHERE id = ?')->execute([$id]);
    db_log_activity((int)$admin['id'], 'lifted ban on address: ' . ip_ban_display((string)$cidr), 'warning');
    ip_bans_export();
    return ['ok' => true, 'msg' => 'Lifted the ban on ' . ip_ban_display((string)$cidr) . '.'];
}

/** "Is this address banned?": one sentence about one address or range. */
function ip_bans_admin_check(string $input): array {
    $input = trim($input);
    $cidr  = ip_ban_normalize($input);
    if ($cidr === null) return ['ok' => false, 'error' => 'That is not an address or a range.'];
    $shown = ip_ban_display($cidr);
    if (($row = ip_ban_match($cidr)) !== null) {
        $by = ip_ban_display((string)$row['cidr']);
        return ['ok' => true, 'banned' => true,
                'msg' => $by === $shown ? "$shown is banned." : "$shown is banned: it falls inside $by."];
    }
    if (($why = ip_ban_protected($cidr)) !== null) {
        return ['ok' => true, 'banned' => false, 'msg' => "$shown is not banned and cannot be. $why"];
    }
    return ['ok' => true, 'banned' => false, 'msg' => "$shown is not banned."];
}
