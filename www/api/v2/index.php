<?php
/**
 * /api/v2 — the personal API. One front controller and a route table.
 *
 * Where /api/v1 serves one league to one sister site with a league key, v2
 * serves a PERSON: the caller holds a personal token (Settings → API tokens),
 * and every answer is what that person could see or do on the site. No logic
 * lives here. A route checks the token's scope and calls a service function
 * in www/svc/, the same function the web pages and the MCP endpoint call.
 *
 * Envelope:  {"ok": true,  "data": {...}}
 *            {"ok": false, "error": "snake_case_code", "message": "A sentence."}
 * Money is integer cents in fields ending _cents. Timestamps are ISO 8601 UTC.
 * A date with no time of day is "YYYY-MM-DD".
 */

require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/../../svc/common.php';
require_once __DIR__ . '/../../svc/events.php';
require_once __DIR__ . '/../../svc/leagues.php';
require_once __DIR__ . '/../../svc/stats.php';
require_once __DIR__ . '/../../svc/game.php';
require_once __DIR__ . '/../../svc/messages.php';
require_once __DIR__ . '/../../svc/contacts.php';
require_once __DIR__ . '/../../svc/groups.php';
require_once __DIR__ . '/../../svc/waves.php';

const API_V2_BASE = '/api/v2';

function v2_send(int $http, array $body): void {
    api_send_headers(0);          // personal, live data: never stored
    http_response_code($http);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/** Answer with a service result, logging the request against the token. $idem, when set, is where to keep the answer for a replay. */
function v2_finish(array $actor, string $pattern, array $res, ?array $idem = null): void {
    if (!empty($res['ok'])) {
        unset($res['ok']);
        api_token_log($actor['token_id'], 200, API_V2_BASE . $pattern);
        $body = ['ok' => true, 'data' => $res];
        if ($idem) {
            try {
                get_db()->prepare('INSERT OR IGNORE INTO api_idempotency (token_id, idem_key, path, status, body) VALUES (?, ?, ?, 200, ?)')
                        ->execute([$idem['token_id'], $idem['key'], $idem['path'], json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
            } catch (Exception $e) { /* a replay then simply runs again */ }
        }
        v2_send(200, $body);
    }
    $http = (int)($res['http'] ?? 400);
    api_token_log($actor['token_id'], $http, API_V2_BASE . $pattern);
    v2_send($http, ['ok' => false, 'error' => (string)($res['code'] ?? 'error'), 'message' => (string)($res['message'] ?? '')]
        + (isset($res['confirm_code']) ? ['confirm_code' => (string)$res['confirm_code']] : []));
}

/**
 * The routes: [method, pattern, scope, summary, handler(actor, path params, query, body)].
 * {id}-style segments are digits; {key} is any single segment. The summary is
 * what the discovery document prints. $b is the decoded JSON body of a write.
 * $f finishes the request with a service result; only the game actions use it,
 * because they answer from inside the console's own endpoint (gn_game_act()).
 */
function v2_routes(): array {
    $db = get_db();
    return [
        ['GET', '/me', 'read', 'Who the token belongs to, what it may do, and your leagues.',
            fn($a, $p, $q) => v2_me($db, $a)],
        ['GET', '/me/events', 'read', 'Events you can see. Query: from, to (YYYY-MM-DD), role=any|host|guest, league_id, include_cancelled=1.',
            fn($a, $p, $q) => gn_events_list($db, $a, $q)],

        ['GET', '/me/contacts', 'read', 'Your contacts: the address book you invite from. Query: search (matches name, email or phone).',
            fn($a, $p, $q, $b) => gn_contacts_list($db, $a, $q)],
        ['POST', '/me/contacts', 'events', 'Add a contact: name, and email or phone (or both); optionally notes and invite_via (email or sms). Or {"contacts": [...]} for up to 200 at once: ones already there are skipped.',
            fn($a, $p, $q, $b) => gn_contacts_add($db, $a, $b)],
        ['PATCH', '/me/contacts/{cid}', 'events', 'Change a contact. Only what you send changes.',
            fn($a, $p, $q, $b) => gn_contact_update($db, $a, $p['cid'], $b)],
        ['DELETE', '/me/contacts/{cid}', 'events', 'Remove a contact from your address book. Events they are invited to are not touched.',
            fn($a, $p, $q, $b) => gn_contact_delete($db, $a, $p['cid'])],

        ['GET', '/me/groups', 'read', 'Your groups: named sets of your contacts ("Regulars", "Backups") you add to a guest list in one go. Query: people=1 for each group with its people, all=1 to include the groups of leagues you run.',
            fn($a, $p, $q) => gn_groups_list($db, $a, ['people' => !empty($q['people']), 'all' => !empty($q['all'])])],
        ['POST', '/me/groups', 'events', 'Make a group of your contacts. Body: name (up to 40 characters), people (contact ids). Nobody is told; a group is only your own label.',
            fn($a, $p, $q, $b) => array_key_exists('league_id', $b) ? gn_err('bad_field', 'A league\'s group is made at /leagues/{id}/groups.', 400) : gn_group_save($db, $a, null, $b)],
        ['GET', '/leagues/{id}/groups', 'read', 'Owner or manager. A league\'s groups of members. Query: people=1 for each group with its people.',
            fn($a, $p, $q) => gn_groups_list($db, $a, ['league_id' => $p['id'], 'people' => !empty($q['people'])])],
        ['POST', '/leagues/{id}/groups', 'events', 'Owner or manager. Make a group of a league\'s members. Body: name, people (member ids from /leagues/{id}/members).',
            fn($a, $p, $q, $b) => gn_group_save($db, $a, null, ['league_id' => $p['id']] + array_diff_key($b, ['league_id' => 1]))],
        ['GET', '/groups/{gid}', 'read', 'One group with its people.',
            fn($a, $p, $q) => gn_group_get($db, $a, $p['gid'])],
        ['PATCH', '/groups/{gid}', 'events', 'Change a group. Body, any of: name; people (the whole set, replacing what was there); add_people, remove_people. Ids are contact ids for a group of your own, member ids for a league\'s. Events the group was added to are not touched.',
            fn($a, $p, $q, $b) => gn_group_save($db, $a, $p['gid'], $b)],
        ['DELETE', '/groups/{gid}', 'events', 'Delete a group. Its people stay in your contacts or the league, and on any event they were added to.',
            fn($a, $p, $q, $b) => gn_group_delete($db, $a, $p['gid'])],

        ['GET', '/leagues', 'read', 'The leagues you belong to, with your role in each.',
            fn($a, $p, $q) => gn_leagues_list($db, $a)],
        ['GET', '/leagues/{id}', 'read', 'One league, with its seasons and its rules post (rules, null when there is none).',
            fn($a, $p, $q) => gn_league_get($db, $a, $p['id'])],
        ['GET', '/leagues/{id}/members', 'read', 'The roster. Owners and managers also see people added by contact who have not joined.',
            fn($a, $p, $q) => gn_league_members($db, $a, $p['id'])],
        ['GET', '/leagues/{id}/standings', 'read', 'The leaderboard. Query: range=7|30|90|365|ytd|all|custom (with from, to), or season_id; rank=score|net|wins|points.',
            fn($a, $p, $q) => v2_standings($db, $a, $p['id'], $q)],
        ['GET', '/leagues/{id}/players/{key}', 'read', 'One player\'s finished games in the league. {key} is a user id, or g_<name> for a guest without an account. Same range query as standings.',
            fn($a, $p, $q) => gn_player_history($db, $a, $p['id'], $p['key'], $q)],

        ['DELETE', '/leagues/{id}/members/{mid}', 'events', 'Owner or manager. Remove someone from the league: a member, or a person added by contact who has not joined. A member with an account is told, which needs the messages scope too, unless notify=false (query or body) removes them without telling them. The owner cannot be removed.',
            fn($a, $p, $q, $b) => gn_league_member_remove($db, $a, $p['id'], $p['mid'], 0, v2_flag($b['notify'] ?? $q['notify'] ?? true))],
        ['POST', '/leagues/{id}/members/{mid}/merge', 'events', 'Owner or manager. Merge a pending contact {mid} (pending in /leagues/{id}/members; looks_like names the member it resembles) into a member who has joined, for someone the league lists twice. Body: into (member_id of the member). The pending row is removed, its groups move to the member, its typed name becomes their known_as if they have none. Nobody is told.',
            fn($a, $p, $q, $b) => gn_league_member_merge($db, $a, $p['id'], $p['mid'], (int)($b['into'] ?? 0))],
        ['PATCH', '/leagues/{id}/members/{mid}', 'events', 'Owner or manager. Change someone on the roster. A pending contact: name, email, phone (at least an email or a phone stays), known_as (kept when they join). A member with an account: known_as only; and, from the owner, game_notices (true or false) for the owner or a manager: the host\'s notices and the event chat on every league game without a seat. Only what you send changes.',
            fn($a, $p, $q, $b) => gn_league_member_update($db, $a, $p['id'], $p['mid'], $b)],
        ['POST', '/leagues/{id}/members/{mid}/resend', 'messages', 'Owner or manager. Send a pending contact their invitation to join again, with a fresh link.',
            fn($a, $p, $q, $b) => gn_league_invite_resend($db, $a, $p['id'], $p['mid'])],
        ['POST', '/leagues/{id}/members/resend', 'messages', 'Owner or manager. Send the invitation again, each with a fresh link, to every pending contact, or to member_ids (body). Leaves out anyone invited or reminded in the last 24 hours, a number that replied STOP with no email, and anyone with no email or phone. Two steps: the first call sends nothing and answers 409 confirmation_required with would_send, skipped and a confirm code; send the same body again with "confirm" to send. Answers sent, skipped and failed.',
            fn($a, $p, $q, $b) => gn_league_invite_resend_many($db, $a, $p['id'], $b)],
        ['POST', '/leagues/{id}/members', 'messages', 'Owner or manager. Add someone by name and email or phone. They are sent an invitation to join (or to accept, if they have an account). Body: name, email, phone.',
            fn($a, $p, $q, $b) => gn_league_member_add($db, $a, $p['id'], $b)],
        ['GET', '/leagues/{id}/requests', 'read', 'Owner or manager. People waiting for an answer on a request to join.',
            fn($a, $p, $q, $b) => gn_join_requests_list($db, $a, $p['id'])],
        ['POST', '/leagues/{id}/requests/{rid}/approve', 'events', 'Owner or manager. Let them in. They are told, so this needs the messages scope too.',
            fn($a, $p, $q, $b) => gn_join_request_decide($db, $a, $p['rid'], true, $p['id'])],
        ['POST', '/leagues/{id}/requests/{rid}/deny', 'events', 'Owner or manager. Decline the request. They are told, so this needs the messages scope too.',
            fn($a, $p, $q, $b) => gn_join_request_decide($db, $a, $p['rid'], false, $p['id'])],
        ['POST', '/leagues/{id}/seasons', 'events', 'Owner or manager. Add a season: a named date window for standings. Body: name, start_date, end_date (YYYY-MM-DD).',
            fn($a, $p, $q, $b) => gn_season_add($db, $a, $p['id'], $b)],
        ['DELETE', '/leagues/{id}/seasons/{sid}', 'events', 'Owner or manager. Remove a season. Games and results are untouched.',
            fn($a, $p, $q, $b) => gn_season_delete($db, $a, $p['id'], $p['sid'])],
        ['GET', '/leagues/{id}/posts', 'read', 'The league\'s posts, pinned first then newest. Query: limit (default 20, at most 50), offset.',
            fn($a, $p, $q, $b) => gn_league_posts($db, $a, $p['id'], $q)],
        ['POST', '/leagues/{id}/posts', 'events', 'Owner or manager. Post to the league. Body: title, body (text or simple HTML), notify (optional, true: also send it to the members by email or text, once; needs the messages scope and a confirm code, asked for before anything is posted), rules (optional, true: make it the league\'s rules, in place of any rules post before; the rules are not sent out, so not with notify). Without notify nobody is told.',
            fn($a, $p, $q, $b) => v2_league_post($db, $a, $p['id'], $b)],
        ['PUT', '/leagues/{id}/rules', 'events', 'Owner or manager. Make a post in the league\'s feed its rules. Body: post_id. The post that was the rules before goes back to the feed. GET /leagues/{id} shows the rules post.',
            fn($a, $p, $q, $b) => (int)($b['post_id'] ?? 0) > 0 ? gn_league_rules_set($db, $a, $p['id'], (int)$b['post_id'])
                : gn_err('bad_field', 'post_id is required: the post to make the rules. DELETE /leagues/{id}/rules for none.', 400)],
        ['DELETE', '/leagues/{id}/rules', 'events', 'Owner or manager. The league has no rules post any more; the post goes back to the feed.',
            fn($a, $p, $q, $b) => gn_league_rules_set($db, $a, $p['id'], 0)],
        ['POST', '/leagues/{id}/posts/{pid}/send', 'messages', 'Owner or manager. Send a post already in the feed to the league\'s members by email or text (members with an account also get the bell notice; people who have not joined get the post\'s public link). Once per post. Two steps: confirm code. Counts against the sending limits.',
            fn($a, $p, $q, $b) => gn_league_post_notify($db, $a, $p['id'], $p['pid'], $b)],

        ['GET', '/events', 'read', 'Same as /me/events.',
            fn($a, $p, $q) => gn_events_list($db, $a, $q)],
        ['GET', '/events/{id}', 'read', 'One event, with RSVP totals, capacity and open seats, its seating (list or first_yes), how its invitation looks (invite_design) and a summary of its game. The host also gets its later waves of invitations and its co-hosts who are not playing (cohosts).',
            fn($a, $p, $q) => gn_event_get($db, $a, $p['id'])],
        ['GET', '/events/{id}/invites', 'read', 'The guest list. The host sees each guest\'s status (approved, pending, waitlisted, denied, or held for a wave of invitations not sent yet), wave, place on the waiting list, when they answered, and hand-entered contact details.',
            fn($a, $p, $q) => gn_event_invites($db, $a, $p['id'])],

        ['POST', '/events', 'events', 'Create an event. Body: title, start_at (required); description, location, venue_name, color, end_at, league_id, visibility, is_poker, poker{game_type,buyin_cents,tables,seats_per_table}, requires_approval, hide_guest_list, guest_list_public, waitlist_enabled, max_guests, seating (list: the top of the guest list has the seats; first_yes: everyone is invited and the first to say yes are seated), rsvp_deadline_hours, reminders_enabled, reminder_minutes[], cohosts[] (account names of co-hosts who are not playing: they run it and get the host\'s notices and the event chat, but are on no guest list and take no seat), guests[] (each may carry "wave": 2 to hold them for a later wave of invitations). Sends nothing to the guests.',
            fn($a, $p, $q, $b) => gn_event_create($db, $a, $b)],
        ['PATCH', '/events/{id}', 'events', 'Host. Change an event: any of the create fields except guests. Only what you send changes. cohosts (the whole set) only by the person who made the event.',
            fn($a, $p, $q, $b) => gn_event_update($db, $a, $p['id'], $b)],
        ['POST', '/events/{id}/cancel', 'events', 'Host. Call the event off and keep it: every guest is told (so this needs the messages scope too), and it can still be duplicated. Call it once to get a preview and a one-time code, then again with {"confirm": "<code>"}.',
            fn($a, $p, $q, $b) => gn_event_cancel($db, $a, $p['id'], $b)],
        ['DELETE', '/events/{id}', 'events', 'Host. Delete the event for good, with its guest list, messages and game. Body: {"confirm": "<code>"} with the code a first call without it returns, and "notify": false to delete without telling the guests of an upcoming event; without confirm the answer says what would be lost and who would be told. Telling the guests needs the messages scope too.',
            fn($a, $p, $q, $b) => gn_event_delete($db, $a, $p['id'], $b)],
        ['POST', '/events/{id}/duplicate', 'events', 'Host. A new event copied from this one, guest list, seating and invite design included, nobody\'s answer carried over. Each guest keeps their wave, with every later wave unsent again and no timers. Body: start_at (required), title, end_at.',
            fn($a, $p, $q, $b) => gn_event_duplicate($db, $a, $p['id'], $b)],

        ['GET', '/invite-designs', 'read', 'What an invitation can look like: the themes (backgrounds), accents, fonts and effects by key and name, and the ready-made looks with the four parts each one sets.',
            fn($a, $p, $q, $b) => gn_ok(gn_invite_design_options())],
        ['PUT', '/events/{id}/design', 'events', 'Host. Change how the invitation looks; only what you send changes and nobody is told. Body: look (a ready-made look), theme, accent, font, effect (keys from GET /invite-designs; a part wins over look), remove_cover (true), copy_from_event_id (take the whole design, cover picture included, from another event you host). A cover picture is uploaded on the site: the answer\'s design_url is the page.',
            fn($a, $p, $q, $b) => gn_invite_design_set($db, $a, $p['id'], $b)],

        ['POST', '/events/{id}/invites', 'events', 'Host. Add guests. Body: {"guests": [{"contact_id": 7}, {"user_id": 12} or {"name": "Dave", "email": "...", "phone": "..."}, each optionally "role": "manager"]}, and/or "group_id" for everyone in one of your groups as it stands now; "wave" (1 to 9, default 1) puts them in a wave of invitations: in one that has not gone out they are held (not invited, cannot see the event) until it is sent, and the event becomes first to say yes. Someone already on the list is skipped. Sends nothing.',
            fn($a, $p, $q, $b) => gn_invites_add($db, $a, $p['id'], $b)],
        ['PATCH', '/events/{id}/invites/{iid}', 'events', 'Host. Change one guest. Body, any of: rsvp (yes, no, maybe or null); role (invitee or manager); wave (1 to 9: into a wave not sent yet they are held, which only works for a guest nobody has told yet; into wave 1 or a sent wave a held guest becomes an ordinary one); give_seat (true: a seat by hand whatever the count says; a guest who was waiting is told, which needs the messages scope too).',
            fn($a, $p, $q, $b) => gn_invite_update($db, $a, $p['id'], $p['iid'], $b)],
        ['DELETE', '/events/{id}/invites/{iid}', 'events', 'Host. Take a guest off the list. On an upcoming event they are told, which needs the messages scope too, and a one-time code from a first call: {"confirm": "<code>"}.',
            fn($a, $p, $q, $b) => gn_invite_remove($db, $a, $p['id'], $p['iid'], $b)],
        ['POST', '/events/{id}/invites/{iid}/approve', 'events', 'Host. Approve a guest who asked to come or is on the waitlist. They are told (so this needs the messages scope too), and seated if it is a poker game.',
            fn($a, $p, $q, $b) => gn_invite_decide($db, $a, $p['id'], $p['iid'], true)],
        ['POST', '/events/{id}/invites/{iid}/deny', 'events', 'Host. Turn down a guest who asked to come.',
            fn($a, $p, $q, $b) => gn_invite_decide($db, $a, $p['id'], $p['iid'], false)],

        ['POST', '/events/{id}/invitations/send', 'messages', 'Host. Send invitations to every approved guest who has not had one. Safe to repeat. Guests held for a later wave are not included: see /waves.',
            fn($a, $p, $q, $b) => gn_invitations_send($db, $a, $p['id'])],
        ['GET', '/events/{id}/waves', 'read', 'Host. The waves of invitations. first: the first invitations\' timer (send_at), when they went out by it (sent_at), a timer passed over (skipped_at, skip_reason started) and how many guests still wait for one (waiting). waves: each later wave, with how many people, how many still held, when it went out or is timed to, and whether a timer was passed over (skip_reason full, first_not_sent or started). Also seating, capacity, open seats and whether the first invitations are out.',
            fn($a, $p, $q) => gn_waves_get($db, $a, $p['id'])],
        ['POST', '/events/{id}/waves/{n}/send', 'messages', 'Host. Send wave {n} (2 to 9) now: its held guests are invited and can answer, first yes first seated. Works whether or not seats are open.',
            fn($a, $p, $q, $b) => gn_wave_send($db, $a, $p['id'], $p['n'])],
        ['PUT', '/events/{id}/waves/{n}', 'events', 'Host. Set when wave {n} goes out by itself. Body: {"send_at": a time with its UTC offset, before the event starts}, or {"send_at": null} for no timer. Wave 1 is the first invitations: at that time they go to every approved guest without one, as /invitations/send does (which sends them early and ends the timer). A later wave is sent at its time only if a seat is open and the first invitations are out (it waits while they are still on their own timer); otherwise it is not sent and the hosts are told.',
            fn($a, $p, $q, $b) => gn_wave_schedule_body($db, $a, $p['id'], $p['n'], $b)],
        ['POST', '/events/{id}/invites/{iid}/resend', 'messages', 'Host. Send one guest their invitation again.',
            fn($a, $p, $q, $b) => v2_invite_resend($db, $a, $p['id'], $p['iid'])],
        ['POST', '/events/{id}/nudge', 'messages', 'Host. Remind invited guests who have not answered. At most once a day per guest.',
            fn($a, $p, $q, $b) => gn_guests_nudge($db, $a, $p['id'])],
        ['GET', '/events/{id}/messages', 'read', 'Host. The messages sent to this event\'s guests, newest first, and the daily limit.',
            fn($a, $p, $q, $b) => gn_host_messages_list($db, $a, $p['id'])],
        ['POST', '/events/{id}/messages', 'messages', 'Host. Send a message to the guests. Body: subject, body (text or simple HTML), audience (yes, yes_maybe or all; default yes). Limited per event per day.',
            fn($a, $p, $q, $b) => v2_host_message($db, $a, $p['id'], $b)],

        ['PUT', '/events/{id}/game', 'game', 'Host. Change the game\'s setup; only what you send changes. Fields: game_type, buyin_cents, rebuy_cents, addon_cents, starting_chips, addon_chips, tables, seats_per_table, rebuy_allowed, addon_allowed, max_rebuys, rebuys_included, addons_included, addons_share_rebuys, rebuy_cutoff_level, auto_assign_tables, payout_round_cents, bounty_cents, bounty_points, bounty_optional, jackpot_cents, jackpot_optional.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'setup', $b, $f)],
        ['PUT', '/events/{id}/game/blinds', 'game', 'Host. Replace the blind schedule. Body: {"levels": [{"small_blind", "big_blind", "ante", "minutes"} or {"is_break": true, "minutes"}]}.',
            fn($a, $p, $q, $b, $f) => gn_game_blinds_set($db, $a, $p['id'], $b)],
        ['POST', '/events/{id}/game/preset', 'game', 'Host. Load a setup preset into the game, as the Setup editor\'s Load does: its settings, payouts, bounty and jackpot, blinds and timer layout replace the game\'s. Body: {"preset_id": n} from GET /presets.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'load_preset', $b, $f)],
        ['POST', '/events/{id}/game/blinds/load', 'game', 'Host. Replace the blind schedule with a saved one. Body: {"schedule_id": n} from GET /presets. The game gets its own copy.',
            fn($a, $p, $q, $b, $f) => (($bad = array_diff(array_keys($b), ['schedule_id'])) ? gn_err('unknown_field', 'Unknown field: ' . implode(', ', $bad) . '.', 400)
                : (is_int($b['schedule_id'] ?? null) ? gn_game_blind_schedule_load($db, $a, $p['id'], $b['schedule_id']) : gn_err('bad_field', 'schedule_id must be a blind schedule\'s id.', 400)))],
        ['PUT', '/events/{id}/game/timer', 'game', 'Host. What the Timer button shows. Body: layout_id (a saved layout; 0 clears) or layout (a built-in key), and/or classic (true for Tournament Timer Classic). A layout without classic switches to the layout display.',
            fn($a, $p, $q, $b, $f) => gn_game_timer_set($db, $a, $p['id'], $b)],
        ['PUT', '/events/{id}/game/payouts', 'game', 'Host. Replace the payout table. Body: {"places": [{"place", "percentage", "points", "ticket_cents", "label"}]}. Percentages may total at most 100.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'payouts', $b, $f)],
        ['POST', '/events/{id}/game/start', 'game', 'Host. Start the game.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'start', [], $f)],
        ['POST', '/events/{id}/game/finish', 'game', 'Host. Finish the game: results and payouts are recorded, tickets issued, winners told. Call it once without confirm to get a preview and a one-time code, then again with {"confirm": "<code>"}.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'finish', $b, $f)],
        ['POST', '/events/{id}/game/reopen', 'game', 'Host. Reopen a finished game. Refused once a ticket it issued has been used or jackpot money paid out.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'reopen', [], $f)],
        ['POST', '/events/{id}/game/players', 'game', 'Host. Add a walk-in. Body: {"name": "..."}. They join the guest list as coming.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'walk_in', $b, $f)],
        ['POST', '/events/{id}/game/players/{pid}/buy-in', 'game', 'Host. Take the player\'s buy-in. Already bought in: nothing changes.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'buy_in', ['player_id' => $p['pid']], $f)],
        ['DELETE', '/events/{id}/game/players/{pid}/buy-in', 'game', 'Host. Reverse the buy-in.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'undo_buy_in', ['player_id' => $p['pid']], $f)],
        ['POST', '/events/{id}/game/players/{pid}/rebuy', 'game', 'Host. One rebuy. A player who was out comes back in. Past the game\'s rebuy cutoff it is refused unless the body says {"after_cutoff": true}.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'rebuy', ['player_id' => $p['pid']] + $b, $f)],
        ['DELETE', '/events/{id}/game/players/{pid}/rebuy', 'game', 'Host. Take back one rebuy.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'undo_rebuy', ['player_id' => $p['pid']], $f)],
        ['POST', '/events/{id}/game/players/{pid}/add-on', 'game', 'Host. One add-on.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'add_on', ['player_id' => $p['pid']], $f)],
        ['DELETE', '/events/{id}/game/players/{pid}/add-on', 'game', 'Host. Take back one add-on.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'undo_add_on', ['player_id' => $p['pid']], $f)],
        ['POST', '/events/{id}/game/add-ons', 'game', 'Host. An add-on for several players at once. Body: {"player_ids": [..]}.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'bulk_add_on', $b, $f)],
        ['POST', '/events/{id}/game/players/{pid}/eliminate', 'game', 'Host. Knock the player out. Their place is the number still in unless finish_position is given; by_player_id records who did it (and pays a bounty). The last one standing is crowned and the game finishes.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'eliminate', ['player_id' => $p['pid']] + $b, $f)],
        ['POST', '/events/{id}/game/players/{pid}/reinstate', 'game', 'Host. Undo a knockout. A finished game is reopened.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'reinstate', ['player_id' => $p['pid']], $f)],
        ['POST', '/events/{id}/game/players/{pid}/cash-in', 'game', 'Host, cash game. Body: {"amount_cents": 4000}. Adds to what the player has put on the table.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'cash_in', ['player_id' => $p['pid']] + $b, $f)],
        ['POST', '/events/{id}/game/players/{pid}/cash-out', 'game', 'Host, cash game. Body: {"amount_cents": 6500}, or null to clear it. Cannot exceed the money left on the table.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'cash_out', ['player_id' => $p['pid']] + $b, $f)],
        ['PATCH', '/events/{id}/game/players/{pid}', 'game', 'Host. One of: {"table": 2} to seat or move the player (a seat is picked), {"table": null} to unseat, {"notes": "..."}.',
            fn($a, $p, $q, $b, $f) => v2_game_player_patch($db, $a, $p['id'], $p['pid'], $b, $f)],
        ['DELETE', '/events/{id}/game/players/{pid}', 'game', 'Host. Take a player who has not bought in off the roster and the guest list.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'remove', ['player_id' => $p['pid']], $f)],
        ['POST', '/events/{id}/game/tables/rebalance', 'game', 'Host. Even out the tables. The answer lists who moved.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'rebalance', [], $f)],
        ['POST', '/events/{id}/game/tables/{n}/break-up', 'game', 'Host. Break up table {n} and seat its players at the others.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'break_up_table', ['table' => $p['n']], $f)],
        ['POST', '/events/{id}/game/ledger/{eid}/void', 'game', 'Host. Void one money entry (a buy-in, rebuy, add-on, cash in or cash out) from a player\'s ledger. It stays in the log, struck out.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'void_entry', ['entry_id' => $p['eid']], $f)],
        ['PUT', '/events/{id}/game/cash-box', 'game', 'Host. The cash box: {"starting_cash_cents": 20000} (the cash in the box before the game; remembered for your next game), {"tips_cents": n}, {"counted_cents": n} (what you counted; null clears it). Only what you send changes. The answer\'s cash_box has expected_cents (starting cash, plus what came in, less what was cashed out or paid in prizes and bounties, plus tips) and over_short_cents.',
            fn($a, $p, $q, $b, $f) => gn_game_cash_box_set($db, $a, $p['id'], $b)],
        ['POST', '/events/{id}/game/clock', 'game', 'Host. Body: {"command": "play" | "pause" | "next" | "previous" | "add_minute" | "subtract_minute" | "reset_level" | "undo" | "reset"}. reset needs "confirm": "<code>", the one-time code a first call without it returns.',
            fn($a, $p, $q, $b, $f) => gn_game_act($db, $a, $p['id'], 'clock', $b, $f)],

        ['GET', '/presets', 'read', 'What a game can be set up from: game_presets (saved setups), blind_schedules and timer_layouts (built-in and saved), as the check-in console lists them.',
            fn($a, $p, $q) => gn_setup_library($db, $a)],
        ['GET', '/events/{id}/game', 'read', 'Host only. The whole game in one read: setup, players, prize pool, payouts with amounts, blinds, the clock and the cash box.',
            fn($a, $p, $q) => gn_game_state($db, $a, $p['id'])],
        ['GET', '/events/{id}/game/results', 'read', 'How the game came out: finishing order, payouts, points. Open to the host and to members of the event\'s league.',
            fn($a, $p, $q) => gn_game_results($db, $a, $p['id'])],
        ['GET', '/events/{id}/game/log', 'read', 'Host only. The game\'s activity log, newest first. Query: limit (default 200, at most 500).',
            fn($a, $p, $q) => gn_game_log($db, $a, $p['id'], (int)($q['limit'] ?? 200))],
        ['GET', '/events/{id}/game/clock', 'read', 'Host only. The tournament clock and the blind schedule.',
            fn($a, $p, $q) => gn_game_clock($db, $a, $p['id'])],
        ['GET', '/events/{id}/game/players/{pid}/ledger', 'read', 'Host only. One player\'s buy-in, rebuy, add-on and cash entries.',
            fn($a, $p, $q) => gn_player_ledger($db, $a, $p['id'], $p['pid'])],
    ];
}

function v2_me(PDO $db, array $actor): array {
    $u = $db->prepare('SELECT id, username, role, timezone FROM users WHERE id = ?');
    $u->execute([$actor['id']]);
    $user = $u->fetch(PDO::FETCH_ASSOC);
    $u->closeCursor();
    $leagues = gn_leagues_list($db, $actor);
    return gn_ok([
        'user' => [
            'id' => (int)$user['id'], 'name' => (string)$user['username'],
            'site_admin' => $user['role'] === 'admin',
            'timezone' => (string)($user['timezone'] ?: get_setting('timezone', 'UTC')),
        ],
        'token' => ['scopes' => $actor['scopes']],
        'site'  => [
            'name' => (string)get_setting('site_name', 'GameNight'),
            'url'  => rtrim(get_site_url(), '/'),
            'timezone' => (string)get_setting('timezone', 'UTC'),
            'version'  => defined('APP_VERSION') ? APP_VERSION : null,
        ],
        'leagues' => $leagues['leagues'],
    ]);
}

function v2_game_player_patch(PDO $db, array $actor, int $event_id, int $pid, array $b, callable $f): array {
    $keys = array_keys($b);
    if (count($keys) !== 1 || !in_array($keys[0], ['table', 'notes'], true)) {
        return gn_err('bad_field', 'Send exactly one of "table" or "notes".', 400);
    }
    if ($keys[0] === 'notes') return gn_game_act($db, $actor, $event_id, 'notes', ['player_id' => $pid, 'notes' => $b['notes']], $f);
    return $b['table'] === null
        ? gn_game_act($db, $actor, $event_id, 'unseat', ['player_id' => $pid], $f)
        : gn_game_act($db, $actor, $event_id, 'move', ['player_id' => $pid, 'table' => $b['table']], $f);
}

function v2_invite_resend(PDO $db, array $actor, int $event_id, int $invite_id): array {
    // The guard runs first so a guest id on someone else's event says nothing.
    $ev = gn_event_guard($db, $actor, $event_id);
    if (isset($ev['ok'])) return $ev;
    $inv = gn_invite_row($db, $event_id, $invite_id);
    if (!$inv) return gn_err('invite_not_found', 'No such guest on this event.', 404);
    return gn_invite_resend($db, $actor, $event_id, (string)$inv['username']);
}

function v2_host_message(PDO $db, array $actor, int $event_id, array $b): array {
    $bad = array_diff(array_keys($b), ['subject', 'body', 'audience', 'confirm']);
    if ($bad) return gn_err('unknown_field', 'Unknown field: ' . implode(', ', $bad) . '.', 400);
    foreach (['subject', 'body'] as $k) if (!is_string($b[$k] ?? null)) return gn_err('bad_field', "\"$k\" is required and must be text.", 400);
    $body = v2_text_or_html($b['body']);
    return gn_host_message_send($db, $actor, $event_id, ['subject' => $b['subject'], 'body' => $body, 'audience' => $b['audience'] ?? 'yes', 'confirm' => $b['confirm'] ?? null]);
}

/** A yes/no from a body (true/false) or a query string ("0", "false", "no" are no). */
function v2_flag($v): bool {
    if (is_bool($v)) return $v;
    return !in_array(strtolower(trim((string)$v)), ['0', 'false', 'no', 'off'], true);
}

/** A body that uses formatting tags is HTML; anything else is plain text that keeps its line breaks. */
function v2_text_or_html(string $body): string {
    $is_html = (bool)preg_match('#<(p|br|div|ul|ol|li|strong|b|em|i|u|a|h[1-6]|blockquote)(\\s[^>]*)?/?>#i', $body);
    return $is_html ? $body : nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE));
}

function v2_league_post(PDO $db, array $actor, int $league_id, array $b): array {
    if (isset($b['body']) && is_string($b['body'])) $b['body'] = v2_text_or_html($b['body']);
    return gn_league_post_create($db, $actor, $league_id, $b);
}

function v2_standings(PDO $db, array $actor, int $league_id, array $q): array {
    $res = gn_league_standings($db, $actor, $league_id, $q);
    if (empty($res['ok'])) return $res;
    $pos = 0;
    $res['standings'] = array_map(function ($r) use (&$pos) { return gn_standings_shape($r, ++$pos); }, $res['rows']);
    unset($res['rows']);
    return $res;
}

// ─────────────────────────────────────────────────────────────────────────────

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    api_send_headers(0);
    http_response_code(204);
    exit;
}

$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$path = '/' . trim((string)preg_replace('#^' . preg_quote(API_V2_BASE, '#') . '(/index\.php)?#', '', $path), '/');
if ($path === '/') $path = '';

$routes = v2_routes();

// Discovery: what exists, no token needed.
if ($path === '') {
    if ($method !== 'GET') v2_send(405, ['ok' => false, 'error' => 'method_not_allowed', 'message' => 'The discovery document is read with GET.']);
    require_once __DIR__ . '/../../version.php';
    $site = rtrim(get_site_url(), '/');
    v2_send(200, ['ok' => true, 'data' => [
        'name'    => 'GameNight personal API',
        'version' => 'v2',
        'app_version' => defined('APP_VERSION') ? APP_VERSION : null,
        'base'    => $site . API_V2_BASE,
        'auth'    => [
            'type'   => 'Personal token in the Authorization header: "Authorization: Bearer gnp_..."',
            'mint'   => $site . '/settings.php#api-tokens',
            'scopes' => API_TOKEN_SCOPES,
            'note'   => 'A token acts as the person who minted it and can do only what they can do on the site. League keys belong to /api/v1.',
        ],
        'conventions' => [
            'envelope' => '{"ok":true,"data":{...}} or {"ok":false,"error":"code","message":"sentence"}',
            'money'    => 'Integer cents, in fields ending _cents.',
            'time'     => 'ISO 8601 UTC ("2026-12-12T01:00:00Z"); a date with no time of day is "YYYY-MM-DD".',
            'rate_limit' => '120 requests a minute per token; 60 successful changes an hour per token on any one route.',
            'writes'   => 'Send a JSON object. An unknown field is refused by name. A POST may carry an Idempotency-Key header (8 to 128 characters): asked again within a day, it returns the first answer instead of doing the thing twice. Something that cannot be undone needs "confirm": true.',
        ],
        'endpoints' => array_map(fn($r) => ['method' => $r[0], 'path' => API_V2_BASE . $r[1], 'scope' => $r[2], 'summary' => $r[3]], $routes),
        'mcp'  => ['url' => $site . '/mcp', 'note' => 'The same abilities as tools for an assistant, over the Model Context Protocol (Streamable HTTP), with the same personal token.'],
        'docs' => 'https://github.com/Isorgcom/GameNight/blob/main/DOCS.md#personal-api-v2',
    ]]);
}

// Match the path first, so a wrong method on a real path is 405 and not 404.
$match = null; $path_known = false; $known_pattern = ''; $params = [];
foreach ($routes as $r) {
    $re = '#^' . preg_replace(['#\{(id|pid|sid|iid|rid|eid|cid|mid|gid|n)\}#', '#\{(key)\}#'], ['(?P<$1>\d{1,12})', '(?P<$1>[^/]{1,200})'], $r[1]) . '$#';
    if (!preg_match($re, $path, $m)) continue;
    $path_known = true; $known_pattern = $r[1];
    if ($r[0] !== $method) continue;
    $match = $r;
    foreach ($m as $k => $v) {
        if (is_string($k)) $params[$k] = $k === 'key' ? rawurldecode($v) : (int)$v;
    }
    break;
}

$actor = api_token_actor();
if (isset($actor['ok'])) {      // a failure array
    api_token_log($actor['token_id'] ?? null, (int)$actor['http'], API_V2_BASE . ($match[1] ?? ($path_known ? $known_pattern : '/(unknown)')));
    if ((int)$actor['http'] === 401) header('WWW-Authenticate: Bearer realm="GameNight"');
    v2_send((int)$actor['http'], ['ok' => false, 'error' => $actor['code'], 'message' => $actor['message']]);
}

if (!$match) {
    $code = $path_known ? 405 : 404;
    // A real path asked the wrong way is logged as that path; anything else
    // as (unknown), never as the address that was typed.
    api_token_log($actor['token_id'], $code, API_V2_BASE . ($path_known ? $known_pattern : '/(unknown)'));
    v2_send($code, ['ok' => false,
        'error' => $path_known ? 'method_not_allowed' : 'not_found',
        'message' => $path_known ? "That path does not accept $method." : 'No such endpoint. GET ' . API_V2_BASE . ' lists them.']);
}

if (!gn_actor_has_scope($actor, $match[2])) {
    v2_finish($actor, $match[1], gn_err('missing_scope',
        "This token does not have the \"{$match[2]}\" scope. Mint one that does under Settings.", 403));
}

// ── Writes: a JSON body, a per-route hourly limit, and replay protection ────
$body = []; $idem = null;
if ($method !== 'GET') {
    $raw = (string)file_get_contents('php://input');
    if (trim($raw) !== '') {
        $body = json_decode($raw, true);
        if (!is_array($body) || ($body && array_is_list($body))) {
            v2_finish($actor, $match[1], gn_err('bad_json', 'The request body must be a JSON object.', 400));
        }
    }
    // 60 successful writes an hour per token on any one route: enough for a
    // host working through a guest list, not enough for a loop gone wrong.
    try {
        $wl = get_db()->prepare("SELECT COUNT(*) FROM api_request_log WHERE token_id = ? AND status = 200 AND method = ? AND path = ? AND created_at > datetime('now', '-1 hour')");
        $wl->execute([$actor['token_id'], $method, API_V2_BASE . $match[1]]);
        // db_val() finishes the count. Left open, it stayed open for the rest
        // of the request and every save the route made was refused at once
        // whenever another request was saving ("busy", 503).
        if ((int)db_val($wl) >= 60) {
            header('Retry-After: 600');
            v2_finish($actor, $match[1], gn_err('write_limit', 'This token has made 60 of these changes in the last hour. Try again later.', 429));
        }
    } catch (Exception $e) { /* a counter glitch never blocks a real client */ }

    // Idempotency-Key on a POST: the first answer is kept for a day and
    // returned again, so asking twice does the thing once.
    $ik = trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    if ($method === 'POST' && $ik !== '') {
        if (!preg_match('/^[A-Za-z0-9_.:\-]{8,128}$/', $ik)) {
            v2_finish($actor, $match[1], gn_err('bad_idempotency_key', 'Idempotency-Key must be 8 to 128 letters, digits, dots, colons, dashes or underscores.', 400));
        }
        $idem = ['token_id' => $actor['token_id'], 'key' => $ik, 'path' => $path];
        try {
            $idb = get_db();
            $idb->exec("DELETE FROM api_idempotency WHERE created_at < datetime('now', '-1 day')");
            $prev = $idb->prepare('SELECT status, body FROM api_idempotency WHERE token_id = ? AND idem_key = ? AND path = ?');
            $prev->execute([$idem['token_id'], $ik, $path]);
            if ($row = db_one($prev, PDO::FETCH_ASSOC)) {
                api_token_log($actor['token_id'], (int)$row['status'], API_V2_BASE . $match[1]);
                header('Idempotent-Replay: true');
                api_send_headers(0);
                http_response_code((int)$row['status']);
                echo $row['body'];
                exit;
            }
        } catch (Exception $e) { $idem = null; }
    }
}

try {
    $finish = function (array $r) use ($actor, $match, &$idem): void { v2_finish($actor, $match[1], $r, $idem); };
    $res = ($match[4])($actor, $params, $_GET, $body, $finish);
} catch (Throwable $e) {
    if ($e instanceof PDOException && stripos($e->getMessage(), 'database is locked') !== false) {
        // Another writer (usually the notification queue going out) held the
        // database longer than the five seconds a request waits. Nothing was
        // changed; the caller should simply ask again.
        if (get_db()->inTransaction()) get_db()->rollBack();
        header('Retry-After: 3');
        $res = gn_err('busy', 'The site is busy sending notifications. Nothing was changed; try again in a few seconds.', 503);
    } else {
        error_log('api v2 ' . $method . ' ' . $match[1] . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        $res = gn_err('server_error', 'Something went wrong on the server.', 500);
    }
}
v2_finish($actor, $match[1], $res, $idem);
