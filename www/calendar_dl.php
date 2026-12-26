<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_notifications.php';

$db      = get_db();
$current = current_user();
$isAdmin = $current && $current['role'] === 'admin';

if (get_setting('show_calendar', '1') !== '1') {
    http_response_code(403);
    exit('Calendar is disabled.');
}

$site_name = get_setting('site_name', 'Game Night');
$local_tz  = new DateTimeZone(get_setting('timezone', 'UTC'));

session_start_safe();
$flash = ['type' => '', 'msg' => ''];
if (!empty($_SESSION['flash'])) {
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
}

// ── POST ──────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid request token.'];
        header('Location: /calendar.php');
        exit;
    }

    $action        = $_POST['action'] ?? '';

    // Permission check: admins can do anything; non-admins are restricted by role and ownership
    $allowUserEvents = get_setting('allow_user_events', '0') === '1';
    $canCreateEvents = $isAdmin || ($current && $allowUserEvents);

    // Helper: check if current user is a manager of the given event
    if (!$isAdmin) {
        $ownerActions = ['edit', 'delete', 'remove_invitee'];
        if (in_array($action, $ownerActions, true)) {
            // Single authoritative check (creator, per-event manager, league owner/manager, or admin).
            $chkId = (int)($_POST['id'] ?? 0);
            if ($chkId <= 0 || !can_manage_event($db, $chkId, (int)$current['id'], $isAdmin)) {
                http_response_code(403); exit('Access denied.');
            }
        } elseif (!in_array($action, ['update_rsvp', 'self_signup', 'remove_self', 'regenerate_walkin_token'], true)) {
            // regenerate_walkin_token checks can_manage_event() itself (v1.39.0).
            http_response_code(403); exit('Access denied.');
        }
    }
    // A cancelled event takes no RSVPs, sign-ups, guest removals or new walk-in codes.
    $__cxEid = (int)($_POST['event_id'] ?? 0) ?: (int)($_POST['id'] ?? 0);
    if ($__cxEid > 0 && in_array($action, ['update_rsvp', 'self_signup', 'remove_invitee', 'regenerate_walkin_token'], true)
        && event_is_cancelled($db, $__cxEid)) {
        http_response_code(409);
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => EVENT_CANCELLED_MSG]); exit;
        }
        $_SESSION['flash'] = ['type' => 'error', 'msg' => EVENT_CANCELLED_MSG];
        header('Location: /event.php?id=' . $__cxEid); exit;
    }

    // The add/edit save path that used to live here was dead code: nothing in the
    // app posts action=add/edit to this endpoint (the editor modal always posted to
    // calendar.php, now via the shared _event_save.php; the standalone editor page
    // posts to event_edit.php). It had drifted from the live path (no token
    // preservation on edit) and was removed in v0.1970 rather than consolidated.

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            // Shared notify-then-delete sequence (see _notifications.php).
            if (cancel_event_with_notifications($db, $id, (int)$current['id']) !== null) {
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Event deleted.'];
            }
        }
    }

    // (delete_occurrence / cancel_series / uncancel_series handlers removed —
    // recurrence is gone, nothing in the UI posted them, and cancel_series wrote
    // to the long-removed events.cancelled_from column.)

    // ── Feature 5: Remove an invitee from all future occurrences ──
    if ($action === 'remove_invitee') {
        $id          = (int)($_POST['id'] ?? 0);
        $target_user = strtolower(trim($_POST['target_username'] ?? ''));
        $today_date  = date('Y-m-d');
        if ($id > 0 && $target_user !== '') {
            // The row's account link, read before the delete so the notice below
            // is still addressed to that account.
            $lk = $db->prepare('SELECT user_id, approval_status FROM event_invites WHERE event_id=? AND LOWER(username)=? AND occurrence_date IS NULL');
            $lk->execute([$id, $target_user]);
            $lkRow = $lk->fetch();
            $lk->closeCursor();
            $target_uid = ($lkRow && $lkRow['user_id'] !== null) ? (int)$lkRow['user_id'] : null;
            // A guest held for a later wave was never told about the event,
            // so is not told they are off it.
            $target_held = $lkRow && ($lkRow['approval_status'] ?? '') === 'held';
            // Delete base row and future per-occurrence rows
            $db->prepare("DELETE FROM event_invites WHERE event_id=? AND LOWER(username)=? AND (occurrence_date IS NULL OR occurrence_date >= ?)")
               ->execute([$id, $target_user, $today_date]);
            purge_queue_for_dropped_guests($db, $id);
            // First to say yes: the seat they held goes to the next in line.
            event_seat_freed($db, $id);
            // Queue removal notification — use event_updated template; user is already removed
            // from the invite list so they just need a heads-up.
            if (!$target_held) queue_event_notification($db, $id, $target_user, 'cancel_event', null, null, null, $target_uid);
            db_log_activity($current['id'], "removed $target_user from all occurrences of event id: $id");
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => true]);
                exit;
            }
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Invitee removed from all future occurrences.'];
        }
    }

    if ($action === 'update_rsvp' && $current) {
        $eid      = (int)($_POST['event_id'] ?? 0);
        $occ_date = trim($_POST['occurrence_date'] ?? '');
        if ($occ_date && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $occ_date)) $occ_date = '';
        $rsvp     = in_array($_POST['rsvp'] ?? '', ['', 'yes', 'no', 'maybe'], true) ? ($_POST['rsvp'] ?: null) : null;

        // ── Feature 6: RSVP cutoff — non-admins locked within 1 hour of start ──
        $rsvp_locked = false;
        if (!$isAdmin && $eid > 0) {
            $ev_chk = $db->prepare('SELECT start_date, start_time FROM events WHERE id=?');
            $ev_chk->execute([$eid]);
            $ev_chk = $ev_chk->fetch();
            if ($ev_chk && $ev_chk['start_time']) {
                $use_date = $occ_date ?: $ev_chk['start_date'];
                $startDt  = new DateTime($use_date . ' ' . $ev_chk['start_time'], $local_tz);
                $nowDt    = new DateTime('now', $local_tz);
                if ($startDt->getTimestamp() - $nowDt->getTimestamp() < 3600) {
                    $rsvp_locked = true;
                }
            }
        }

        // Authorization: the user must be able to see/join this event (same
        // visibility rule as self_signup). Without it, a user could POST any
        // event_id — including a private/league event they can't see — and
        // self-insert an approved invite via the occurrence-RSVP path (IDOR).
        $rsvp_event_visible = false;
        if ($eid > 0) {
            $vis  = event_visibility_sql('e', (int)$current['id']);
            $gate = $db->prepare("SELECT e.id FROM events e WHERE e.id = ? AND {$vis['sql']}");
            $gate->execute(array_merge([$eid], $vis['params']));
            $rsvp_event_visible = (bool)$gate->fetch();
            $gate->closeCursor();
        }

        if ($rsvp_locked) {
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'locked' => true, 'msg' => 'RSVP is locked — this event starts in less than an hour.']);
                exit;
            }
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'RSVP is locked — this event starts in less than an hour.'];
        } elseif ($eid > 0 && !$rsvp_event_visible) {
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                http_response_code(403);
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'error' => 'You are not allowed to RSVP to that event.']);
                exit;
            }
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'You are not allowed to RSVP to that event.'];
        } elseif ($eid > 0) {
            // Approval gate: a user can't RSVP for themselves while their invite is pending or denied.
            // My own invite row, by account id: a typed-in row that merely shares
            // the name is someone else's.
            // (A row held for a later wave is not an invitation yet: no row.)
            $statusStmt = $db->prepare("SELECT id, approval_status FROM event_invites WHERE event_id=? AND user_id=? AND occurrence_date IS NULL AND COALESCE(approval_status, 'approved') <> 'held'");
            $statusStmt->execute([$eid, (int)$current['id']]);
            $myBaseInv = $statusStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $statusStmt->closeCursor();
            $currentApproval = ($myBaseInv['approval_status'] ?? '') ?: 'approved';
            // First to say yes: a waiting guest already said Yes and may change it.
            $waitMayAnswer = $currentApproval === 'waitlisted' && event_capacity($db, $eid)['mode'] === 'first_yes';
            if ($currentApproval === 'waitlisted' && !$waitMayAnswer) {
                $wlMsg = 'You are on the waitlist for this event. You\'ll be notified if a seat opens up.';
                if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                    header('Content-Type: application/json');
                    echo json_encode(['ok' => false, 'msg' => $wlMsg]);
                    exit;
                }
                $_SESSION['flash'] = ['type' => 'error', 'msg' => $wlMsg];
                header('Location: /calendar.php');
                exit;
            }
            if ($currentApproval !== 'approved' && !$waitMayAnswer) {
                if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                    header('Content-Type: application/json');
                    echo json_encode(['ok' => false, 'msg' => 'Your spot for this event is waiting for the host to approve.']);
                    exit;
                }
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Your spot for this event is waiting for the host to approve.'];
                header('Location: /calendar.php');
                exit;
            }
            if ($occ_date) {
                // Per-occurrence RSVP: update or insert occurrence-specific row
                $chk = $db->prepare('SELECT id FROM event_invites WHERE event_id=? AND user_id=? AND occurrence_date=?');
                $chk->execute([$eid, (int)$current['id'], $occ_date]);
                if ($occRow = db_one($chk)) {
                    event_rsvp_record($db, (int)$occRow['id'], $rsvp, ['host' => true]);
                } else {
                    // Copy contact info + approval_status from base row so per-occurrence rows inherit gating.
                    $base_stmt2 = $db->prepare('SELECT phone, email, approval_status FROM event_invites WHERE event_id=? AND user_id=? AND occurrence_date IS NULL');
                    $base_stmt2->execute([$eid, (int)$current['id']]);
                    $base_row2 = $base_stmt2->fetch() ?: [];
                    $base_stmt2->closeCursor();
                    $base_approval2 = $base_row2['approval_status'] ?? 'approved';
                    $db->prepare('INSERT INTO event_invites (event_id, username, user_id, phone, email, rsvp, occurrence_date, approval_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                       ->execute([$eid, $current['username'], (int)$current['id'], $base_row2['phone'] ?? null, $base_row2['email'] ?? null, $rsvp, $occ_date, $base_approval2]);
                }
                // A No on one date of an old repeating event moved the waiting
                // list up, as it always has.
                if ($rsvp === 'no') maybe_promote_waitlisted($db, $eid);
            } elseif ($myBaseInv) {
                // Base row: event_rsvp_record() stores the answer, decides the
                // seat and moves the waiting list up when a seat is given back.
                $rsvpRes = event_rsvp_record($db, (int)$myBaseInv['id'], $rsvp);
                $seatMsg = event_seat_sentence($rsvpRes);
                if ($rsvpRes['ok'] && $rsvpRes['seat'] === 'full') {
                    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                        header('Content-Type: application/json');
                        echo json_encode(['ok' => false, 'msg' => $seatMsg, 'seat' => 'full']);
                        exit;
                    }
                    $_SESSION['flash'] = ['type' => 'error', 'msg' => $seatMsg];
                    header('Location: /calendar.php');
                    exit;
                }
            }
            db_log_activity($current['id'], "updated RSVP for event id: $eid" . ($occ_date ? " ($occ_date)" : ''));
            $seatMsg = $seatMsg ?? '';
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => true] + ($seatMsg !== '' ? ['seat' => $rsvpRes['seat'], 'place' => $rsvpRes['place'], 'seat_msg' => $seatMsg] : []));
                exit;
            }
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'RSVP updated.' . ($seatMsg !== '' ? ' ' . $seatMsg : '')];
        }
    }

    if ($action === 'self_signup' && $current) {
        $eid  = (int)($_POST['event_id'] ?? 0);
        $urow = $db->prepare('SELECT phone, email FROM users WHERE id=?');
        $urow->execute([$current['id']]);
        $udata = $urow->fetch();
        $urow->closeCursor();
        $signup_pending = false;
        // Authorization: only allow self-signup to events this user is permitted to
        // see/join (public, a league they belong to, created by them, already invited,
        // or admin). Without this, a user could POST any event_id and self-insert an
        // event_invites row, which both joins and reveals private events (IDOR).
        $signup_allowed = false;
        if ($eid > 0) {
            $vis  = event_visibility_sql('e', (int)$current['id']);
            $gate = $db->prepare("SELECT e.id FROM events e WHERE e.id = ? AND {$vis['sql']}");
            $gate->execute(array_merge([$eid], $vis['params']));
            $signup_allowed = (bool)$gate->fetch();
            $gate->closeCursor();
        }
        if (!$signup_allowed) {
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
                http_response_code(403);
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'error' => 'You are not allowed to sign up for that event.']);
                exit;
            }
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'You are not allowed to sign up for that event.'];
        } else {
            $chk = $db->prepare('SELECT id, approval_status FROM event_invites WHERE event_id=? AND user_id=?');
            $chk->execute([$eid, (int)$current['id']]);
            $existing_signup = $chk->fetch();
            $chk->closeCursor();
            if (!$existing_signup) {
                // Self-signup: approval gate fires if the event has requires_approval=1.
                $approval = invite_approval_status($eid, 'self');
                // join_source 'self': see calendar.php. No address kept (v1.35.0).
                $db->prepare("INSERT INTO event_invites (event_id, username, user_id, phone, email, rsvp, approval_status, join_source) VALUES (?, ?, ?, NULL, NULL, NULL, ?, 'self')")
                   ->execute([$eid, $current['username'], (int)$current['id'], $approval]);
                db_log_activity($current['id'], "signed up for event id: $eid" . ($approval === 'pending' ? ' (pending approval)' : ''));
                if ($approval === 'pending') {
                    $signup_pending = true;
                    notify_creator_of_pending($eid, $current['username']);
                }
            } elseif (($existing_signup['approval_status'] ?? 'approved') === 'held') {
                // On the host's list for a later wave, and now signing up by
                // themselves: the row becomes their own sign-up, as in calendar.php.
                $approval = invite_approval_status($eid, 'self');
                $db->prepare("UPDATE event_invites SET approval_status = ?, join_source = 'self' WHERE id = ? AND approval_status = 'held'")
                   ->execute([$approval, (int)$existing_signup['id']]);
                recompact_sort_order($db, $eid);
                db_log_activity($current['id'], "signed up for event id: $eid" . ($approval === 'pending' ? ' (pending approval)' : ''));
                if ($approval === 'pending') {
                    $signup_pending = true;
                    notify_creator_of_pending($eid, $current['username']);
                }
            } elseif (($existing_signup['approval_status'] ?? 'approved') === 'pending') {
                $signup_pending = true;
            }
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
                $inv = ['username' => $current['username'], 'rsvp' => null, 'approval_status' => $signup_pending ? 'pending' : 'approved'];
                if ($isAdmin) { $inv['phone'] = $udata['phone'] ?? null; $inv['email'] = $udata['email'] ?? null; }
                header('Content-Type: application/json');
                echo json_encode(['ok' => true, 'invite' => $inv, 'pending' => $signup_pending]);
                exit;
            }
            $_SESSION['flash'] = ['type' => 'success', 'msg' => $signup_pending
                ? 'Request sent — waiting for host approval.'
                : 'You have been added to the event.'];
        }
    }

    if ($action === 'remove_self' && $current) {
        $eid = (int)($_POST['event_id'] ?? 0);
        if ($eid > 0) {
            // (Not a row held for a later wave: that is the host's list, and
            // the guest has not been told they are on it.)
            $db->prepare("DELETE FROM event_invites WHERE event_id=? AND user_id=? AND COALESCE(approval_status, 'approved') <> 'held'")
               ->execute([$eid, (int)$current['id']]);
            purge_queue_for_dropped_guests($db, $eid);
            // First to say yes: the seat they held goes to the next in line.
            event_seat_freed($db, $eid);
            db_log_activity($current['id'], "removed self from event id: $eid");
        }
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
            header('Content-Type: application/json');
            echo json_encode(['ok' => true]);
            exit;
        }
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'You have been removed from the event.'];
    }

    // Anyone who runs the event can make a new walk-up link (v1.39.0; it was
    // admins only, so a host whose QR leaked had no way to retire it).
    if ($action === 'regenerate_walkin_token') {
        $eid = (int)($_POST['event_id'] ?? 0);
        if ($eid > 0 && can_manage_event($db, $eid, (int)$current['id'], $isAdmin, 'game')) {
            $new_token = bin2hex(random_bytes(32));
            $db->prepare('UPDATE events SET walkin_token = ? WHERE id = ?')->execute([$new_token, $eid]);
            db_log_activity($current['id'], "regenerated walkin_token for event id: $eid");
            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'walkin_token' => $new_token,
                'url' => get_site_url() . '/walkin.php?event_id=' . $eid . '&token=' . $new_token]);
            exit;
        }
        header('Content-Type: application/json');
        echo json_encode(['ok' => false]);
        exit;
    }

    $back = $_POST['month_param'] ?? '';
    header('Location: /calendar.php' . ($back ? '?m=' . urlencode($back) : ''));
    exit;
}

// calendar_dl.php is a POST-only action endpoint. The GET calendar view below is
// legacy (superseded by calendar.php) and references the long-removed `recurrence`
// column, so it would fatal. Send any direct GET to the real calendar page.
$gm = (preg_match('/^\d{4}-\d{2}$/', $_GET['m'] ?? '')) ? $_GET['m'] : '';
header('Location: /calendar.php' . ($gm ? '?m=' . urlencode($gm) : ''));
exit;
