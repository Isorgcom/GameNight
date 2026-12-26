<?php
/**
 * Shared event add/edit save logic.
 *
 * Extracted verbatim from calendar.php's POST handler (the live, authoritative
 * save path) so the calendar editor modal and the standalone event editor page
 * (event_edit.php) run the exact same code. calendar_dl.php contains an older,
 * divergent add/edit path that nothing posts to (dead since the modal began
 * posting to calendar.php); it is slated for removal, not consolidation.
 *
 * event_save_from_post() hands the editor's $_POST to event_save(), which reads
 * the editor's field names (action, id, title, dates, invite_*[],
 * poker fields, reminder fields, send_after_save) and performs: validation, viewer-tz to
 * site-tz conversion, INSERT/UPDATE of the event, poker session upsert,
 * invite replacement via the RSVP/token-preserving snapshot logic, contact +
 * league auto-add, waitlist marking, reminder queueing, audit log, and the
 * optional "Save & Send Invites" queue+drain.
 *
 * Returns:
 *   [
 *     'ok'           => bool,
 *     'error'        => string|null, // validation message when !ok
 *     'event_id'     => int|null,    // saved event id
 *     'open_date'    => string|null, // occurrence date managed, else (converted) start date
 *     'invites_sent' => int,         // queued by send_after_save (0 when not requested)
 *   ]
 *
 * Permission gates stay at the call sites: callers must already have verified
 * the user may add events / manage this event (can_manage_event()).
 */

/**
 * The editor's form as a co-host who may change the guest list but not the
 * event's details (issue 206) can save it: every detail as it is stored, and
 * only the guest list, the waves and their timers from the form. Null when
 * the event is gone.
 */
function event_save_guest_half(PDO $db, array $current, int $event_id, array $posted): ?array {
    require_once __DIR__ . '/svc/common.php';
    require_once __DIR__ . '/svc/events.php';
    $q = $db->prepare('SELECT * FROM events WHERE id = ?');
    $q->execute([$event_id]);
    $ev = $q->fetch(PDO::FETCH_ASSOC);
    $q->closeCursor();
    if (!$ev) return null;
    $in = gn_event_stored_input($db, ['id' => (int)$current['id'], 'is_admin' => false, 'timezone' => (string)($current['timezone'] ?? '')] + $current, $ev);
    foreach (['invite_username', 'invite_phone', 'invite_email', 'invite_rsvp', 'invite_role', 'invite_sort_order', 'invite_wave',
              'wave_send_at', 'occurrence_date', 'send_after_save', 'csrf_token'] as $k) {
        if (array_key_exists($k, $posted)) $in[$k] = $posted[$k];
    }
    // The stored reminder times ride in a key of their own: the caller hands
    // it to event_save() as the reminder_offsets_json option.
    $in['__reminder_offsets_json'] = $ev['reminder_offsets'];
    return $in;
}

/**
 * The editor's save for whoever posted it. A co-host with only some abilities
 * (issue 206) saves the half they may change: without 'guests' the guest list
 * stays as stored, without 'edit' the details do, without 'send' nothing is
 * sent. The caller has already checked they may save at all ('edit' or 'guests').
 */
function event_save_as(PDO $db, array $current, bool $isAdmin, bool $allowMaybe, array $in): array {
    $opts = [];
    if (($in['action'] ?? '') === 'edit' && !$isAdmin) {
        $rt = event_rights($db, (int)($in['id'] ?? 0), (int)$current['id']);
        if (!$rt['edit'] && !$rt['guests']) {
            return ['ok' => false, 'error' => 'You can only modify events you manage.', 'event_id' => null, 'open_date' => null, 'invites_sent' => 0];
        }
        if (!$rt['full']) {
            if (!$rt['guests']) $opts['keep_invites'] = true;
            if (!$rt['send'])   unset($in['send_after_save'], $in['wave_send_at']);
            if (!$rt['edit']) {
                $in = event_save_guest_half($db, $current, (int)$in['id'], $in);
                if ($in === null) return ['ok' => false, 'error' => 'That event could not be read.', 'event_id' => null, 'open_date' => null, 'invites_sent' => 0];
                $opts['reminder_offsets_json'] = $in['__reminder_offsets_json'];
                unset($in['__reminder_offsets_json']);
            }
        }
    }
    return event_save($db, $current, $isAdmin, $allowMaybe, $in, $opts);
}

function event_save_from_post(PDO $db, array $current, bool $isAdmin, bool $allowMaybe): array {
    return event_save_as($db, $current, $isAdmin, $allowMaybe, $_POST);
}

/**
 * The save itself, on an explicit input array (the editor's field names) so a
 * caller other than the editor form can use it: the personal API builds $in
 * from the stored event and overlays what the request changed.
 *
 * $opts are for such callers and can NOT arrive from a form:
 *   keep_invites          => true  leave the guest list exactly as stored. The
 *                                  editor always posts the whole list, which is
 *                                  why the default rewrites it.
 *   reminder_offsets_json => string|null  store this as-is instead of deriving
 *                                  it from $in (NULL means "site default", a
 *                                  state the editor never writes).
 */
function event_save(PDO $db, array $current, bool $isAdmin, bool $allowMaybe, array $in, array $opts = []): array {
    $keep_invites = !empty($opts['keep_invites']);
    $action = ($in['action'] ?? '') === 'edit' ? 'edit' : 'add';
    // A cancelled event is kept only to be duplicated; saving over it would
    // re-open it and re-send invitations.
    if ($action === 'edit' && event_is_cancelled($db, (int)($in['id'] ?? 0))) {
        return ['ok' => false, 'error' => EVENT_CANCELLED_MSG . ' Duplicate it to plan a new one.', 'event_id' => (int)($in['id'] ?? 0), 'open_date' => null, 'invites_sent' => 0];
    }

    $inv_usernames   = array_map('trim', (array)($in['invite_username']   ?? []));
    $inv_phones      = array_map('trim', (array)($in['invite_phone']      ?? []));
    $inv_emails      = array_map('trim', (array)($in['invite_email']      ?? []));
    $inv_rsvps       = array_map('trim', (array)($in['invite_rsvp']       ?? []));
    $inv_roles       = array_map('trim', (array)($in['invite_role']       ?? []));
    $inv_sort_orders = array_map('intval', (array)($in['invite_sort_order'] ?? []));
    $valid_rsvps     = array_merge(['', 'yes', 'no'], $allowMaybe ? ['maybe'] : []);
    // occurrence_date: null = manage base (all occurrences), date = manage this date only
    $invite_occ_date = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $in['occurrence_date'] ?? '')) ? $in['occurrence_date'] : null;

    // Which wave of invitations each posted guest is in (1 = goes out with
    // Send Invitations). The host decides this, so the posted value stands;
    // a caller that posts none leaves every guest in the wave they have.
    $waves_posted = array_key_exists('invite_wave', $in);
    $inv_waves    = array_map('intval', (array)($in['invite_wave'] ?? []));
    // Seating: 'list' (the top of the list holds the seats) or 'first_yes'
    // (a Yes takes a seat). A caller that does not carry the field keeps what
    // the event has. Waves only make sense where a Yes takes the seat, so a
    // guest placed in a later wave switches the event to first_yes.
    $seat_mode = in_array($in['seat_mode'] ?? null, ['list', 'first_yes'], true) ? (string)$in['seat_mode'] : null;
    if ($seat_mode === null) {
        $seat_mode = 'list';
        if ($action === 'edit') {
            $sm = $db->prepare('SELECT seat_mode FROM events WHERE id = ?');
            $sm->execute([(int)($in['id'] ?? 0)]);
            if (db_val($sm) === 'first_yes') $seat_mode = 'first_yes';
        }
    }
    foreach ($inv_waves as $_w) { if ($_w > 1) { $seat_mode = 'first_yes'; break; } }

    $save_invites = function(int $eid, array &$new_usernames = []) use ($db, $inv_usernames, $inv_phones, $inv_emails, $inv_rsvps, $inv_roles, $inv_sort_orders, $valid_rsvps, $invite_occ_date, $inv_waves, $waves_posted, $seat_mode, $in, $current, $isAdmin): void {
        // Capture existing rows (token + flip count) keyed by lowercase username BEFORE the
        // delete/re-insert below so we can preserve each invitee's rsvp_token. Regenerating
        // tokens on every save silently broke every previously-emailed RSVP/event link
        // (they pointed at a token that no longer existed → "link no longer valid").
        $old_tokens = []; // uname => ['rsvp_token' => ..., 'rsvp_token_flips' => int]
        if ($invite_occ_date) {
            // Occurrence-specific: only manage rows for this date; leave base rows untouched
            $old = $db->prepare('SELECT LOWER(username) as uname, user_id, rsvp, rsvp_token, rsvp_token_flips, event_role, host_rights FROM event_invites WHERE event_id=? AND occurrence_date=?');
            $old->execute([$eid, $invite_occ_date]);
            foreach ($old->fetchAll() as $r) $old_tokens[$r['uname']] = $r;
            $old_names = array_keys($old_tokens);
            $db->prepare('DELETE FROM event_invites WHERE event_id=? AND occurrence_date=?')->execute([$eid, $invite_occ_date]);
        } else {
            // Base (all occurrences): only manage rows where occurrence_date IS NULL
            // approval_status, invite_wave, responded_at, join_source and the
            // old sort_order ride along too: they are the server's record of
            // where this guest stands (pending, denied, waiting, held for a
            // later wave), and the editor never posts them back.
            $old = $db->prepare('SELECT LOWER(username) as uname, user_id, rsvp, rsvp_token, rsvp_token_flips,
                                        approval_status, invite_wave, responded_at, join_source, sort_order, event_role, host_rights
                                 FROM event_invites WHERE event_id=? AND occurrence_date IS NULL');
            $old->execute([$eid]);
            foreach ($old->fetchAll() as $r) $old_tokens[$r['uname']] = $r;
            $old_names = array_keys($old_tokens);
            $db->prepare('DELETE FROM event_invites WHERE event_id=? AND occurrence_date IS NULL')->execute([$eid]);
        }

        // Creator/manager-added invites auto-approve regardless of the event's requires_approval flag.
        // user_id links the invite to a real account and is what confers visibility
        // and co-host authority (see can_manage_event()). It is resolved from the
        // username only when that username IS an existing account; a typed-in name
        // for someone with no account stays NULL and grants nothing.
        $ins = $db->prepare("INSERT INTO event_invites (event_id, username, user_id, phone, email, rsvp, rsvp_token, rsvp_token_flips, occurrence_date, event_role, approval_status, sort_order, invite_wave, responded_at, join_source, host_rights) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        // The waves that have gone out. Wave 1 always has: it is the plain
        // Send Invitations. A guest in any other wave is held until it is sent.
        $wavesOut = [1 => true];
        if (!$invite_occ_date) {
            $wo = $db->prepare('SELECT wave FROM event_invite_waves WHERE event_id = ? AND sent_at IS NOT NULL');
            $wo->execute([$eid]);
            foreach ($wo->fetchAll(PDO::FETCH_COLUMN) as $_w) $wavesOut[(int)$_w] = true;
        }
        // Guests who have been told something about this event
        // (event_told_guests()), and the account that made it. Neither can be
        // held back for a later wave.
        $toldNames = []; $toldIds = []; $creatorId = 0;
        if (!$invite_occ_date) {
            $_told = event_told_guests($db, $eid);
            $toldNames = $_told['names']; $toldIds = $_told['ids'];
            $cb = $db->prepare('SELECT created_by FROM events WHERE id = ?');
            $cb->execute([$eid]);
            $creatorId = (int)db_val($cb);
        }
        // Usernames that are accounts, to link the invite by user_id. Only the id:
        // an account's own email and phone are never copied onto the invite row
        // (v1.35.0). Notifications to a linked invite read the account at send
        // time (_notifications.php), so a copy was never needed for delivery, and
        // it let any host read anyone's contact details by typing their username.
        $userLookup = [];
        $userIds = [];
        $uAll = $db->query('SELECT id, username FROM users')->fetchAll();
        $userNames = [];   // lowercase account name by id
        foreach ($uAll as $uRow) { $userLookup[strtolower($uRow['username'])] = $uRow; $userIds[(int)$uRow['id']] = true; $userNames[(int)$uRow['id']] = strtolower($uRow['username']); }

        // Which posted row already holds each account (lowercase name by user id),
        // from the rows as they stood before this save.
        $tiedTo = [];
        foreach ($inv_usernames as $_n) {
            $_k = strtolower((string)$_n);
            $_uid = (int)($old_tokens[$_k]['user_id'] ?? 0);
            if ($_k !== '' && $_uid > 0 && isset($userIds[$_uid]) && !isset($tiedTo[$_uid])) $tiedTo[$_uid] = $_k;
        }

        $mayRoles      = $isAdmin || event_rights($db, $eid, (int)($current['id'] ?? 0))['owner'];
        $rights_posted = array_key_exists('invite_rights', $in);
        $inv_rights    = array_map('trim', (array)($in['invite_rights'] ?? []));
        $written = [];   // lowercase names already given a row by this save
        for ($i = 0; $i < count($inv_usernames); $i++) {
            if ($inv_usernames[$i] === '') continue;
            $role = in_array($inv_roles[$i] ?? '', ['invitee', 'manager'], true) ? $inv_roles[$i] : 'invitee';
            // Only what the host typed is stored (never the account's own details).
            $uKey = strtolower($inv_usernames[$i]);
            // Who is a co-host, and what each may do (issue 206), is the
            // owner's to say: the creator, an admin, or an owner or manager of
            // the event's league. Anyone else's save keeps what each row had,
            // so a co-host cannot hand out, or widen, a co-host's rights.
            $oldRole   = (string)(($old_tokens[$uKey]['event_role'] ?? '') ?: 'invitee');
            $oldRights = $old_tokens[$uKey]['host_rights'] ?? null;
            if (!$mayRoles) { $role = isset($old_tokens[$uKey]) ? $oldRole : 'invitee'; $hostRights = $oldRights; }
            elseif ($role !== 'manager') $hostRights = null;
            elseif ($rights_posted) $hostRights = (($inv_rights[$i] ?? '*') === '*') ? null : event_rights_clean((string)$inv_rights[$i]);
            else $hostRights = $oldRole === 'manager' ? $oldRights : null;
            $phone_raw = $inv_phones[$i] ?? '';
            $email_raw = $inv_emails[$i] ?? '';
            $phone_norm = $phone_raw !== '' ? normalize_phone($phone_raw) : '';
            // Reuse this invitee's existing token + flip count when they were already on the
            // event (keeps their emailed RSVP link alive across edits); mint a fresh token
            // only for genuinely new invitees.
            $prior = $old_tokens[$uKey] ?? null;
            // Preserve the invitee's existing RSVP. The editor's invite_rsvp[] is only a
            // hidden snapshot loaded when the editor opened, with no RSVP control, so it is
            // never authoritative — trusting it would silently clobber an RSVP the invitee
            // submitted (link/SMS) after the editor was opened. Existing invitees keep their
            // stored RSVP; only genuinely new invitees take the (normally blank) form value.
            if ($prior !== null) {
                $rsvp = ($prior['rsvp'] ?? '') !== '' ? $prior['rsvp'] : null;
            } else {
                $rsvp = in_array($inv_rsvps[$i] ?? '', $valid_rsvps, true) ? ($inv_rsvps[$i] ?: null) : null;
            }
            $token = ($prior['rsvp_token'] ?? '') !== '' ? $prior['rsvp_token'] : bin2hex(random_bytes(16));
            $tokenFlips = (int)($prior['rsvp_token_flips'] ?? 0);
            $sortOrd = $inv_sort_orders[$i] ?? ($i + 1);
            // A row that is already tied to an account keeps that account. That
            // covers a row tied by a proven phone or email under the name the
            // host typed (claim_verified_invites(), auth.php), which a lookup by
            // name would untie on every save, and it means a stranger who later
            // registers that typed name cannot take the row over. A row with no
            // account yet is resolved from its name, as before.
            $priorUid = (int)($prior['user_id'] ?? 0);
            $linked = ($priorUid > 0 && isset($userIds[$priorUid]))
                    ? $priorUid
                    : ($userLookup[strtolower(trim($inv_usernames[$i]))]['id'] ?? null);
            // One row per account. The pickers go by name, so a guest tied under
            // a typed name ("Jim") can be picked again under the account's own
            // ("JimB"): the row already on the event is the one that stays.
            if ($linked !== null) {
                $holder = $tiedTo[(int)$linked] ?? null;
                if ($holder !== null && $holder !== $uKey) continue;
                $tiedTo[(int)$linked] = $uKey;
            }
            // A guest with an account is reached through the account, so their row
            // keeps no email or phone at all: not a copy of the account's, and not
            // one the editor posted back (the picker hands managers real addresses).
            if ($linked !== null) { $phone_norm = ''; $email_raw = ''; }
            // Where this guest stands. A row for one date of an old repeating
            // event is always a plain approved guest, as before.
            $status = 'approved'; $wave = 1; $respondedAt = null; $joinSource = null;
            if (!$invite_occ_date) {
                $priorWave = max(1, (int)($prior['invite_wave'] ?? 1));
                $wave = $waves_posted ? max(1, min(9, (int)($inv_waves[$i] ?? 1))) : $priorWave;
                $waveOut = isset($wavesOut[$wave]);
                // Whoever runs the event is never held back from it.
                if ($role === 'manager' || ($linked !== null && (int)$linked === $creatorId)) { $waveOut = true; $wave = isset($wavesOut[$wave]) ? $wave : 1; }
                if ($prior !== null) {
                    $status      = (string)(($prior['approval_status'] ?? '') !== '' ? $prior['approval_status'] : 'approved');
                    $respondedAt = $prior['responded_at'] ?? null;
                    $joinSource  = $prior['join_source'] ?? null;
                    if ($status === 'held') {
                        // Moved into a wave that has already gone out: invited
                        // with the rest of it, by the next Send Invitations.
                        if ($waveOut) $status = 'approved';
                    } elseif (!$waveOut) {
                        // On the list but not told yet (nothing sent or queued,
                        // no answer, did not sign up by themselves): the host is
                        // still arranging the list, so the guest is held for the
                        // later wave. Anyone already told keeps their invitation:
                        // it cannot be taken back by moving the row.
                        $told = isset($toldNames[$uKey])
                             || ($linked !== null && (isset($toldIds[(int)$linked]) || isset($toldNames[$userNames[(int)$linked] ?? ''])));
                        // (Waiting by list position counts as on the list: in
                        // list order nobody below the cutoff has been invited.)
                        if (in_array($status, ['approved', 'waitlisted'], true) && $rsvp === null && empty($joinSource) && !$told) $status = 'held';
                        else $wave = isset($wavesOut[$priorWave]) ? $priorWave : 1;
                    }
                    if ($status === 'waitlisted') {
                        if ($seat_mode === 'first_yes') {
                            // A place on the waiting list was earned by a Yes
                            // and is kept in the order the answers came, never
                            // the order the editor happened to post. Anyone
                            // still waiting by list position from before the
                            // event changed seating is an invited guest now.
                            if ($rsvp === 'yes') $sortOrd = 100000 + (int)($prior['sort_order'] ?? 0);
                            else $status = 'approved';
                        } else {
                            // List order: the position posted decides, below.
                            $status = 'approved';
                        }
                    }
                } elseif (!$waveOut) {
                    $status = 'held';
                }
            }
            // One row per name: the table refuses a second (uq_event_invites_user,
            // case ignored), and that refusal used to end the whole save with
            // an error page after the event itself was stored. A name posted
            // twice (typed in twice, or typed and also picked) keeps its first
            // row, the higher place on the list. The editor stops this before
            // it is posted; this covers every other way in.
            $canon = canonical_username($inv_usernames[$i]);
            if (isset($written[strtolower($canon)])) continue;
            $written[strtolower($canon)] = true;
            $ins->execute([$eid, $canon, $linked, $phone_norm ?: null, $email_raw ?: null, $rsvp, $token, $tokenFlips, $invite_occ_date, $role, $status, $sortOrd, $wave, $respondedAt, $joinSource, $role === 'manager' ? $hostRights : null]);
            // Only track new invitees for base (all-occurrence) saves so notifications go out
            if (!$invite_occ_date && !in_array(strtolower($inv_usernames[$i]), $old_names, true)) {
                $new_usernames[] = strtolower($inv_usernames[$i]);
            }
        }
    };

    // Who has a seat once the guest list is stored. $cap is seats x tables for
    // poker, max_guests for the rest (0 = no limit).
    // Returns the names maybe_promote_waitlisted() seated (and told).
    $apply_seating = function (int $eid, int $cap, bool $waitlist_on) use ($db, &$seat_mode): array {
        // A guest held for a later wave needs first-to-say-yes seating, however
        // they came to be held (the editor, the API, an earlier save).
        if ($seat_mode !== 'first_yes') {
            $h = $db->prepare("SELECT 1 FROM event_invites WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'held' LIMIT 1");
            $h->execute([$eid]);
            if (db_val($h)) $seat_mode = 'first_yes';
        }
        $db->prepare('UPDATE events SET seat_mode = ? WHERE id = ?')->execute([$seat_mode, $eid]);

        if ($seat_mode === 'first_yes') {
            // Everyone on the list is invited and a Yes takes the seat, so
            // nobody waits because of where they sit in the list.
            return event_seating_apply_first_yes($db, $eid, $waitlist_on);
        }
        // List order: guests beyond capacity wait, by their place in the list.
        if ($waitlist_on && $cap > 0) {
            $db->prepare(
                "UPDATE event_invites SET approval_status = 'waitlisted'
                 WHERE event_id = ? AND occurrence_date IS NULL AND sort_order > ? AND approval_status = 'approved'"
            )->execute([$eid, $cap]);
            return maybe_promote_waitlisted($db, $eid);
        } elseif (!$waitlist_on) {
            // Waitlist disabled: approve everyone
            $db->prepare("UPDATE event_invites SET approval_status = 'approved' WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'waitlisted'")
               ->execute([$eid]);
        }
        return [];
    };
    // The timers of the waves, as the editor posted them: wave => a date and
    // time in the host's own timezone, or '' for none. Wave 1 is the first
    // invitations (issue 191). A time that
    // cannot be used is left out and said so in 'notes'; the save stands.
    $wave_notes = [];
    $apply_wave_times = function (int $eid) use ($db, $in, $current, $invite_occ_date, &$wave_notes): void {
        if ($invite_occ_date || !isset($in['wave_send_at']) || !is_array($in['wave_send_at'])) return;
        require_once __DIR__ . '/svc/waves.php';
        $tz = display_timezone((int)$current['id']);
        $have = [];
        $cur = $db->prepare('SELECT wave, send_at, sent_at, skipped_at FROM event_invite_waves WHERE event_id = ?');
        $cur->execute([$eid]);
        foreach ($cur->fetchAll(PDO::FETCH_ASSOC) as $r) $have[(int)$r['wave']] = $r;
        $posted = [];
        foreach ($in['wave_send_at'] as $w => $local) {
            $w = (int)$w;
            if ($w < 1 || $w > GN_WAVE_MAX) continue;
            // Save & Send sends the first invitations now; a time beside it means nothing.
            if ($w === 1 && !empty($in['send_after_save'])) continue;
            $posted[$w] = true;
            if (isset($have[$w]) && $have[$w]['sent_at'] !== null) continue;
            $local = trim((string)$local);
            if ($local === '') {
                // No time: a timer still to come is cleared. One that was
                // passed over stays as the record of why the wave is unsent.
                if (isset($have[$w]) && $have[$w]['send_at'] !== null && $have[$w]['skipped_at'] === null) event_wave_schedule($db, $eid, $w, null);
                continue;
            }
            $utc = wave_local_to_utc($local, $tz);
            if ($utc !== null && isset($have[$w]) && $have[$w]['send_at'] === $utc) continue;   // unchanged
            if ($w === 1) {
                if (get_setting('notifications_enabled', '0') !== '1') continue;
                if (!event_first_waiting($db, $eid)) { $wave_notes[] = 'The invitations have no time set: everyone on the list has already been sent one.'; continue; }
            } else {
                $h = $db->prepare("SELECT 1 FROM event_invites WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'held' AND invite_wave = ? LIMIT 1");
                $h->execute([$eid, $w]);
                if (!db_val($h)) continue;   // nobody is held for it: nothing to time
            }
            $r = $utc === null ? ['ok' => false, 'message' => 'That is not a date and time.'] : event_wave_schedule($db, $eid, $w, $utc);
            if (empty($r['ok'])) $wave_notes[] = ($w === 1 ? 'The invitations have' : "Wave $w has") . ' no time set: ' . lcfirst((string)($r['message'] ?? 'it could not be saved.'));
        }
        // A wave whose line the host removed keeps no timer.
        foreach ($have as $w => $r) {
            if ($w > 1 && !isset($posted[$w]) && $r['sent_at'] === null) {
                $db->prepare('DELETE FROM event_invite_waves WHERE event_id = ? AND wave = ? AND sent_at IS NULL')->execute([$eid, $w]);
            }
        }
    };

    // Guests held for a later wave: not told about the event's league yet.
    $held_names = function (int $eid) use ($db): array {
        $h = $db->prepare("SELECT LOWER(username) FROM event_invites WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'held'");
        $h->execute([$eid]);
        return array_flip($h->fetchAll(PDO::FETCH_COLUMN));
    };

    // Co-hosts who are not playing (issue 190): accounts posted by name as
    // cohost_names[] with cohosts_posted=1. Only the event's creator, an
    // admin, or the host making a new event may change them, as with the
    // Mgr switch; anyone else's save leaves them as they are. A name that
    // is no account, or someone the host does not know, is left out and
    // said so in 'notes'. A new co-host is told on their bell.
    $cohost_notes = [];
    $apply_cohosts = function (int $eid, bool $isNew) use ($db, $in, $current, $isAdmin, $invite_occ_date, &$cohost_notes): void {
        if ($invite_occ_date || empty($in['cohosts_posted'])) return;
        if (!$isNew && !$isAdmin) {
            $cb = $db->prepare('SELECT created_by FROM events WHERE id = ?');
            $cb->execute([$eid]);
            if ((int)db_val($cb) !== (int)$current['id']) return;
        }
        $names = array_values(array_filter(array_map('trim', (array)($in['cohost_names'] ?? [])), 'strlen'));
        // cohost_rights[] rides beside cohost_names[]: '*' or a comma list of
        // abilities. A caller that posts none leaves the stored rights alone.
        $rights = null;
        if (array_key_exists('cohost_rights', $in)) {
            $rights = []; $posted = array_values((array)$in['cohost_rights']);
            foreach (array_values(array_map('trim', (array)($in['cohost_names'] ?? []))) as $ci => $cn) {
                if ($cn === '') continue;
                $v = trim((string)($posted[$ci] ?? '*'));
                $rights[strtolower($cn)] = $v === '*' ? EVENT_ABILITIES : explode(',', $v);
            }
        }
        $res = event_cohosts_set($db, $eid, $names, (int)$current['id'], $isAdmin, $rights);
        foreach ($res['refused'] as $n) $cohost_notes[] = "$n is not a co-host: only someone with an account you know (a contact, someone in one of your leagues or on one of your events) can be one.";
        if ($res['added']) event_tell_new_cohosts($db, $eid, $res['added'], (string)$current['username']);
    };

    $id    = (int)($in['id'] ?? 0);
    $title = trim($in['title'] ?? '');
    $desc  = trim($in['description'] ?? '');
    $sd    = trim($in['start_date'] ?? '');
    $ed    = trim($in['end_date'] ?? '') ?: null;
    $st    = trim($in['start_time'] ?? '') ?: null;
    $et    = trim($in['end_time'] ?? '') ?: null;
    $color = in_array($in['color'] ?? '', ['#2563eb','#16a34a','#dc2626','#d97706','#7c3aed','#0891b2','#db2777'])
             ? $in['color'] : '#2563eb';
    // Count non-empty invitees for the per-event cap.
    $__inv_count = 0;
    foreach ($inv_usernames as $__u) { if (trim((string)$__u) !== '') $__inv_count++; }
    if ($title === '' || $sd === '') {
        return ['ok' => false, 'error' => 'Title and start date are required.', 'event_id' => null, 'open_date' => null, 'invites_sent' => 0];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd) || ($ed && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ed))) {
        return ['ok' => false, 'error' => 'Invalid date format.', 'event_id' => null, 'open_date' => null, 'invites_sent' => 0];
    }
    if ($st !== null && !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $st)) {
        return ['ok' => false, 'error' => 'Invalid time format.', 'event_id' => null, 'open_date' => null, 'invites_sent' => 0];
    }
    if ($et !== null && !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $et)) {
        return ['ok' => false, 'error' => 'Invalid time format.', 'event_id' => null, 'open_date' => null, 'invites_sent' => 0];
    }
    if ($__inv_count > MAX_INVITEES_PER_EVENT) {
        return ['ok' => false, 'error' => 'Too many invitees ('. $__inv_count .'). Limit is ' . MAX_INVITEES_PER_EVENT . ' per event.', 'event_id' => null, 'open_date' => null, 'invites_sent' => 0];
    }

    // Submitted date/time fields are in the host's viewer tz. Convert to site tz
    // for storage so all consumers (notifications, calendar grid, sister sites) see
    // a single canonical wall-clock. Date may roll over a day in extreme offsets.
    $_viewer_tz_for_post = new DateTimeZone(display_timezone((int)$current['id']));
    $_site_tz_for_post   = new DateTimeZone(get_setting('timezone', 'UTC'));
    if ($_viewer_tz_for_post->getName() !== $_site_tz_for_post->getName()) {
        $_sd_viewer = $sd; // capture original viewer-tz date for the end-time calc
        $_st_viewer = $st; // and the start time, to tell a game that runs past midnight
        if ($st !== null) {
            $_conv = form_datetime_to_site_tz($sd, $st, $_viewer_tz_for_post, $_site_tz_for_post);
            $sd = $_conv['date']; $st = $_conv['time'];
        }
        if ($et !== null) {
            $_end_date_in = $ed ?: $_sd_viewer; // user's intended end date in viewer tz
            // The editor posts no end_date. An end at or before the start is the
            // next morning (a game that runs past midnight), so convert it from
            // the next day: from the start's own date it can land a day early.
            if (!$ed && $_st_viewer !== null && substr($et, 0, 5) <= substr($_st_viewer, 0, 5)) {
                $_end_date_in = (new DateTime($_sd_viewer))->modify('+1 day')->format('Y-m-d');
            }
            $_conv = form_datetime_to_site_tz($_end_date_in, $et, $_viewer_tz_for_post, $_site_tz_for_post);
            $et = $_conv['time'];
            // Only persist end_date if it differs from the converted start date.
            // An end on the next morning, before the start's time, is stored the
            // way the editor stores it in the site's own zone: no end_date, and
            // every reader rolls an end at or before the start forward a day.
            $_next = $st !== null ? (new DateTime($sd))->modify('+1 day')->format('Y-m-d') : null;
            if ($_conv['date'] === $sd || ($_conv['date'] === $_next && $et <= substr($st, 0, 5))) $ed = null;
            else $ed = $_conv['date'];
        }
    }

    $location = trim((string)($in['location'] ?? ''));
    if (strlen($location) > 200) $location = substr($location, 0, 200);
    $location = $location !== '' ? $location : null;
    $venue_name = trim((string)($in['venue_name'] ?? ''));
    if (strlen($venue_name) > 120) $venue_name = substr($venue_name, 0, 120);
    $venue_name = $venue_name !== '' ? $venue_name : null;

    $is_poker = !empty($in['is_poker']) ? 1 : 0;
    if ($is_poker) require_once __DIR__ . '/_poker_helpers.php';
    if ($is_poker) require_once __DIR__ . '/_finaltable.php';   // the games an online table may play
    $requires_approval = !empty($in['requires_approval']) ? 1 : 0;
    $hide_guest_list   = !empty($in['hide_guest_list']) ? 1 : 0;
    // Who sees the guest list. The editor posts one three-way choice
    // (guest_list: guests | hidden | public); the API posts the two flags.
    // Hidden wins, so the pair is never 1/1. A write path that carries
    // neither leaves guest_list_public alone (unless it hides the list).
    $guest_list_public = !empty($in['guest_list_public']) ? 1 : 0;
    $guest_list_posted = array_key_exists('guest_list', $in) || array_key_exists('guest_list_public', $in);
    if (array_key_exists('guest_list', $in)) {
        $hide_guest_list   = $in['guest_list'] === 'hidden' ? 1 : 0;
        $guest_list_public = $in['guest_list'] === 'public' ? 1 : 0;
    }
    if ($hide_guest_list) $guest_list_public = 0;
    $poker_game_type   = in_array($in['poker_game_type'] ?? '', ['tournament','cash'], true) ? $in['poker_game_type'] : 'tournament';
    $poker_buyin       = (int)(round(floatval($in['poker_buyin'] ?? 20) * 100));
    $poker_tables      = max(1, (int)($in['poker_tables'] ?? 1));
    $poker_seats       = max(2, (int)($in['poker_seats']  ?? 8));
    // Online play: only a poker TOURNAMENT, only on an enabled connected app
    // that holds a game key. The field is written when the form carried it
    // (or when the event stops being a poker tournament, which clears it);
    // a write path that does not carry it leaves the column alone.
    $online_app_id     = null;
    $online_app_posted = isset($in['online_app_id']);
    if ($online_app_posted && $is_poker && $poker_game_type === 'tournament') {
        $cand = (int)$in['online_app_id'];
        if ($cand > 0) {
            $oa = $db->prepare("SELECT id FROM sso_apps WHERE id = ? AND enabled = 1 AND api_key IS NOT NULL AND api_key <> ''");
            $oa->execute([$cand]);
            if (db_val($oa)) $online_app_id = $cand;
        }
    }
    // The game and the betting the table plays, only with an app to play it
    // on. The two selects are posted whenever the bar shows (a cash game
    // disables Played, not them), so the app id decides, not the post; an
    // in-person event stores NULL, which reads as Hold'em no-limit.
    $online_game = null; $online_limit = null;
    if ($online_app_id !== null) {
        $og = (string)($in['online_game']  ?? '');
        $ol = (string)($in['online_limit'] ?? '');
        if (isset(finaltable_catalog()[$og])) {
            $online_game  = $og;
            $online_limit = isset(finaltable_limit_names()[$ol]) ? $ol : finaltable_catalog()[$og]['limit'];
        }
    }
    $rsvp_deadline_hrs = (int)($in['rsvp_deadline_hours'] ?? 0) ?: null;
    $waitlist_enabled  = !empty($in['waitlist_enabled']) ? 1 : 0;
    $max_guests        = (int)($in['max_guests'] ?? 0);
    $max_guests        = ($max_guests > 0 && $max_guests <= 999 && !$is_poker) ? $max_guests : null;

    // Reminder config. The rows the host set are posted in minutes and stored
    // as sent (deduped, largest first, capped by reminder_offsets_clean());
    // an empty list is stored as [] and means NO reminders. NULL (an API
    // call that left the field out, or an event from before per-event lists)
    // means the site default; the editor never writes it.
    $reminders_enabled = !empty($in['reminders_enabled']) ? 1 : 0;
    $reminder_offsets_json = array_key_exists('reminder_offsets_json', $opts)
        ? $opts['reminder_offsets_json']
        : json_encode(reminder_offsets_clean($in['reminder_offsets'] ?? []));

    // League + visibility
    // Putting an event on a league's calendar is a league-management act, so it
    // takes an owner/manager role — plain membership used to be enough, which
    // also handed the creator can_manage_event() rights over a league event.
    $req_league_id = (int)($in['league_id'] ?? 0);
    $league_id     = null;
    if ($req_league_id > 0) {
        $role = league_role($req_league_id, (int)$current['id']);
        $may  = $isAdmin || in_array($role, ['owner', 'manager'], true);
        // Editing an event that is ALREADY on this league keeps its binding, so
        // a co-host without a league role doesn't silently unlink it on save.
        if (!$may && $action === 'edit' && $id > 0) {
            $curLg = $db->prepare('SELECT league_id FROM events WHERE id = ?');
            $curLg->execute([$id]);
            if ((int)db_val($curLg) === $req_league_id) $may = true;
        }
        if ($may) $league_id = $req_league_id;
    }
    $visibility = in_array($in['visibility'] ?? '', ['public','league','invitees_only'], true)
                  ? $in['visibility'] : 'invitees_only';
    if ($visibility === 'league' && $league_id === null) $visibility = 'invitees_only';
    if ($visibility === 'public' && !$isAdmin) $visibility = 'invitees_only';

    $new_invitee_usernames = [];
    if ($action === 'add') {
        $db->prepare('INSERT INTO events (title, description, location, venue_name, max_guests, start_date, end_date, start_time, end_time, color, created_by, is_poker, requires_approval, hide_guest_list, guest_list_public, league_id, visibility, rsvp_deadline_hours, waitlist_enabled, reminders_enabled, reminder_offsets, online_app_id, online_game, online_limit)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$title, $desc ?: null, $location, $venue_name, $max_guests, $sd, $ed, $st, $et, $color, $current['id'], $is_poker, $requires_approval, $hide_guest_list, $guest_list_public, $league_id, $visibility, $rsvp_deadline_hrs, $waitlist_enabled, $reminders_enabled, $reminder_offsets_json, $online_app_id, $online_game, $online_limit]);
        $notify_eid = (int)$db->lastInsertId();
        // Sticky poker default: remember this create choice for the user's next new event.
        $db->prepare('UPDATE users SET last_poker_default = ? WHERE id = ?')->execute([$is_poker, $current['id']]);
        if ($is_poker) {
            // Pull the creator's last-used session defaults (league-scoped if this event is in a league)
            // so rebuy / addon / chips / addon_chips / rebuy_allowed / addon_allowed / max_rebuys
            // track what the host used last instead of resetting to hardcoded schema defaults.
            $__def = function_exists('load_user_session_defaults')
                ? load_user_session_defaults($db, (int)$current['id'], $league_id)
                : ['rebuy_amount'=>2000,'addon_amount'=>1000,'starting_chips'=>5000,'addon_chips'=>5000,'rebuy_allowed'=>1,'addon_allowed'=>1,'max_rebuys'=>0,'auto_assign_tables'=>1];
            $db->prepare('INSERT OR IGNORE INTO poker_sessions
                (event_id, buyin_amount, rebuy_amount, addon_amount, starting_chips, addon_chips,
                 rebuy_allowed, addon_allowed, max_rebuys, rebuys_included, addons_included, addons_share_rebuys, rebuy_cutoff_level, num_tables, seats_per_table,
                 auto_assign_tables, game_type)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
               ->execute([
                   $notify_eid,
                   $poker_buyin,
                   (int)$__def['rebuy_amount'],
                   (int)$__def['addon_amount'],
                   (int)$__def['starting_chips'],
                   (int)$__def['addon_chips'],
                   (int)$__def['rebuy_allowed'],
                   (int)$__def['addon_allowed'],
                   (int)$__def['max_rebuys'], (int)($__def['rebuys_included'] ?? 0), (int)($__def['addons_included'] ?? 0), (int)($__def['addons_share_rebuys'] ?? 0), (int)($__def['rebuy_cutoff_level'] ?? 0),
                   $poker_tables,
                   $poker_seats,
                   (int)$__def['auto_assign_tables'],
                   $poker_game_type,
               ]);
            $db->prepare('UPDATE poker_sessions SET payout_round = ? WHERE event_id = ? AND setup_saved = 0')
               ->execute([pk_payout_round_clean($__def['payout_round'] ?? 0), $notify_eid]);
            // Also refresh the user's last-used with what they just chose.
            if (function_exists('save_user_session_defaults')) {
                save_user_session_defaults($db, (int)$current['id'], $league_id, [
                    'game_type'       => $poker_game_type,
                    'buyin_amount'    => $poker_buyin,
                    'num_tables'      => $poker_tables,
                    'seats_per_table' => $poker_seats,
                ]);
            }
        }
        $save_invites($notify_eid, $new_invitee_usernames);
        $apply_wave_times($notify_eid);
        $apply_cohosts($notify_eid, true);
        // Auto-add invited people to the creator's personal contacts
        // and, for league events, surface them on the league Members tab.
        $__held = $held_names($notify_eid);
        for ($__i = 0; $__i < count($inv_usernames); $__i++) {
            if (($inv_usernames[$__i] ?? '') === '') continue;
            auto_add_contact($db, (int)$current['id'], (string)$inv_usernames[$__i], (string)($inv_emails[$__i] ?? ''), (string)($inv_phones[$__i] ?? ''));
            // The league invitation is an email; a held guest gets it with
            // their wave (event_wave_send()).
            if (!empty($league_id) && !isset($__held[strtolower((string)$inv_usernames[$__i])])) {
                auto_add_pending_to_league(
                    $db, (int)$league_id,
                    (string)$inv_usernames[$__i],
                    (string)($inv_emails[$__i] ?? ''),
                    (string)($inv_phones[$__i] ?? ''),
                    (int)$current['id']
                );
            }
        }
        // Capacity is seats × tables for poker, max_guests for everything else.
        $apply_seating($notify_eid, $is_poker ? ($poker_tables * $poker_seats) : (int)($max_guests ?? 0), (bool)$waitlist_enabled);
        // Queue reminders right now (marks reminders_queued=1 so cron doesn't re-queue).
        if ($reminders_enabled) {
            require_once __DIR__ . '/_notifications.php';
            queue_reminders_for_event($db, $notify_eid);
            $db->prepare('UPDATE events SET reminders_queued = 1 WHERE id = ?')->execute([$notify_eid]);
        }
        db_log_activity($current['id'], "created event id: $notify_eid ($title)");
    } else {
        // If the toggle is being flipped OFF, auto-approve any pending rows so they don't get orphaned.
        if (!$requires_approval) {
            $prev = $db->prepare('SELECT requires_approval FROM events WHERE id=?');
            $prev->execute([$id]);
            if ((int)db_val($prev) === 1) {
                $db->prepare("UPDATE event_invites SET approval_status='approved' WHERE event_id=? AND approval_status='pending'")
                   ->execute([$id]);
                league_enrol_if_approved($db, (int)$id);
            }
        }
        // Capture old start to decide if we need to re-queue reminders
        $oldRow = $db->prepare('SELECT start_date, start_time, reminder_offsets, reminders_enabled FROM events WHERE id=?');
        $oldRow->execute([$id]);
        $oldEv = $oldRow->fetch();
        $oldRow->closeCursor();

        $db->prepare('UPDATE events SET title=?, description=?, location=?, venue_name=?, max_guests=?, start_date=?, end_date=?, start_time=?, end_time=?, color=?, is_poker=?, requires_approval=?, hide_guest_list=?, league_id=?, visibility=?, rsvp_deadline_hours=?, waitlist_enabled=?, reminders_enabled=?, reminder_offsets=? WHERE id=?')
           ->execute([$title, $desc ?: null, $location, $venue_name, $max_guests, $sd, $ed, $st, $et, $color, $is_poker, $requires_approval, $hide_guest_list, $league_id, $visibility, $rsvp_deadline_hrs, $waitlist_enabled, $reminders_enabled, $reminder_offsets_json, $id]);
        if ($guest_list_posted || $hide_guest_list) {
            $db->prepare('UPDATE events SET guest_list_public = ? WHERE id = ?')->execute([$guest_list_public, $id]);
        }
        if ($online_app_posted || !$is_poker || $poker_game_type !== 'tournament') {
            $db->prepare('UPDATE events SET online_app_id = ?, online_game = ?, online_limit = ? WHERE id = ?')
               ->execute([$online_app_id, $online_game, $online_limit, $id]);
        }

        // If start/time, reminder toggle, or offsets changed — purge old queued reminders and mark event for re-queue.
        $reminder_context_changed = !$oldEv
            || $oldEv['start_date'] !== $sd
            || (($oldEv['start_time'] ?? '') !== ($st ?? ''))
            || (int)($oldEv['reminders_enabled'] ?? 0) !== $reminders_enabled
            || ($oldEv['reminder_offsets'] ?? null) !== $reminder_offsets_json;
        if ($reminder_context_changed) {
            require_once __DIR__ . '/_notifications.php';
            clear_pending_reminders($db, $id);
            $db->prepare('UPDATE events SET reminders_queued = 0 WHERE id = ?')->execute([$id]);
            if ($reminders_enabled) {
                queue_reminders_for_event($db, $id);
                $db->prepare('UPDATE events SET reminders_queued = 1 WHERE id = ?')->execute([$id]);
            }
        }
        if ($is_poker) {
            $chkPs = $db->prepare('SELECT id FROM poker_sessions WHERE event_id = ?');
            $chkPs->execute([$id]);
            if (db_one($chkPs)) {
                $db->prepare('UPDATE poker_sessions SET buyin_amount=?, num_tables=?, seats_per_table=?, game_type=? WHERE event_id=?')
                   ->execute([$poker_buyin, $poker_tables, $poker_seats, $poker_game_type, $id]);
            } else {
                $__def = function_exists('load_user_session_defaults')
                    ? load_user_session_defaults($db, (int)$current['id'], $league_id)
                    : ['rebuy_amount'=>2000,'addon_amount'=>1000,'starting_chips'=>5000,'addon_chips'=>5000,'rebuy_allowed'=>1,'addon_allowed'=>1,'max_rebuys'=>0,'auto_assign_tables'=>1];
                $db->prepare('INSERT INTO poker_sessions
                    (event_id, buyin_amount, rebuy_amount, addon_amount, starting_chips, addon_chips,
                     rebuy_allowed, addon_allowed, max_rebuys, rebuys_included, addons_included, addons_share_rebuys, rebuy_cutoff_level, num_tables, seats_per_table,
                     auto_assign_tables, game_type)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                   ->execute([
                       $id, $poker_buyin,
                       (int)$__def['rebuy_amount'], (int)$__def['addon_amount'],
                       (int)$__def['starting_chips'], (int)$__def['addon_chips'],
                       (int)$__def['rebuy_allowed'], (int)$__def['addon_allowed'], (int)$__def['max_rebuys'], (int)($__def['rebuys_included'] ?? 0), (int)($__def['addons_included'] ?? 0), (int)($__def['addons_share_rebuys'] ?? 0), (int)($__def['rebuy_cutoff_level'] ?? 0),
                       $poker_tables, $poker_seats, (int)$__def['auto_assign_tables'], $poker_game_type,
                   ]);
                $db->prepare('UPDATE poker_sessions SET payout_round = ? WHERE event_id = ?')
                   ->execute([pk_payout_round_clean($__def['payout_round'] ?? 0), $id]);
            }
            if (function_exists('save_user_session_defaults')) {
                save_user_session_defaults($db, (int)$current['id'], $league_id, [
                    'game_type'       => $poker_game_type,
                    'buyin_amount'    => $poker_buyin,
                    'num_tables'      => $poker_tables,
                    'seats_per_table' => $poker_seats,
                ]);
            }
        }
        $notify_eid = $id;
        // Who is waiting for a seat before this save: list order seats by
        // place, so the save can move them up, and they are told below.
        $was_waiting = [];
        if (!$keep_invites && !$invite_occ_date) {
            $ww = $db->prepare("SELECT LOWER(username) FROM event_invites WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'waitlisted'");
            $ww->execute([$id]);
            $was_waiting = array_flip($ww->fetchAll(PDO::FETCH_COLUMN));
        }
        if (!$keep_invites) { $save_invites($id, $new_invitee_usernames); $apply_wave_times($id); }
        $apply_cohosts($id, false);
        // Guests dropped from the list lose their unsent reminders and invitations.
        require_once __DIR__ . '/_notifications.php';
        if (!$keep_invites) purge_queue_for_dropped_guests($db, $id);
        // Auto-add invited people to the creator's personal contacts
        // and, for league events, surface them on the league Members tab.
        $__held = $keep_invites ? [] : $held_names($id);
        for ($__i = 0; !$keep_invites && $__i < count($inv_usernames); $__i++) {
            if (($inv_usernames[$__i] ?? '') === '') continue;
            auto_add_contact($db, (int)$current['id'], (string)$inv_usernames[$__i], (string)($inv_emails[$__i] ?? ''), (string)($inv_phones[$__i] ?? ''));
            if (!empty($league_id) && !isset($__held[strtolower((string)$inv_usernames[$__i])])) {
                auto_add_pending_to_league(
                    $db, (int)$league_id,
                    (string)$inv_usernames[$__i],
                    (string)($inv_emails[$__i] ?? ''),
                    (string)($inv_phones[$__i] ?? ''),
                    (int)$current['id']
                );
            }
        }
        // The same seating rule as a new event. (It used to run for poker
        // only, so a non-poker event with a guest limit lost its waiting list
        // on every save.)
        $seated_now = $apply_seating($id, $is_poker ? ($poker_tables * $poker_seats) : (int)($max_guests ?? 0), (bool)$waitlist_enabled);
        if ($was_waiting) event_tell_seated_by_save($db, $id, $was_waiting, $seated_now);
        db_log_activity($current['id'], "edited event id: $id");
    }

    // "Save & Send Invites": dispatch invites right after the save instead of making the
    // host find the post-save "Send Invitations" prompt. Mirrors the explicit send_invites
    // action (approved base invitees with no existing 'invite' marker).
    $invites_sent = 0;
    if (!empty($in['send_after_save']) && get_setting('notifications_enabled', '0') === '1') {
        // The same send as Send Invitations; a time set for them is done with.
        require_once __DIR__ . '/svc/waves.php';
        $invites_sent = event_first_send($db, (int)$notify_eid, (int)$current['id'], 'save & send');
    }

    return [
        'ok'           => true,
        'error'        => null,
        'event_id'     => (int)$notify_eid,
        'open_date'    => $invite_occ_date ?: $sd,
        'invites_sent' => $invites_sent,
        'notes'        => array_merge($wave_notes, $cohost_notes),
    ];
}
