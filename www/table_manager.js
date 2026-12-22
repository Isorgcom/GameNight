/**
 * Table Manager — behaviour for table_manager.php (phone-first table console).
 *
 * Serves both game types. `isCash()` reads GD.gameType, which the server bakes
 * into the page, NOT SESSION.game_type — SESSION is null until the first roster
 * poll lands, and a header or a roster row rendered "as a tournament" for those
 * first ~200ms is a host tapping KO on a cash player.
 *
 * Architecture (see TABLE_MANAGER.md):
 *  - Two pollers: clock  = timer_dl.php get_state   every 3s  (anchors, levels,
 *    pool, payouts, can_control, and a FRESH CSRF TOKEN every response);
 *    roster = checkin_dl.php get_session&slim=1     every 10s (players, config).
 *    Both stop while the tab is hidden and re-fire on visibilitychange.
 *  - The clock is DERIVED from ends_at_ms/server_now_ms anchors (timer_display.js
 *    engine), never assigned from a poll — stutter is impossible, not smoothed.
 *  - GD.csrf is never trusted, only refreshed; gdPost retries exactly once on a
 *    403 after forcing a re-poll. This page must not decay overnight the way
 *    the console does.
 *  - Rendering is DOM building + textContent ONLY — no HTML string
 *    concatenation anywhere. The single escaping site is gdEsc(), used only
 *    for pk* dialog messages (pk-dialogs assigns innerHTML).
 *  - Rows are PATCHED via a Map(playerId -> els), never wholesale re-created:
 *    scroll position and the row under the host's thumb survive every poll.
 *
 * Every global handler is gd-prefixed so a double-dispatch sweep failure names
 * its page. All handlers are defined unconditionally: a control that renders
 * only sometimes still needs its function to always exist.
 */
(function () {
'use strict';

/* ── State ─────────────────────────────────────────────────────────────── */

var GD = window.GD;                    // server-injected config (table_manager.php)
var SESSION = null;                    // session config row (roster poll)
var PLAYERS = [];                      // roster (roster poll / action merges)
var PAYOUTS = [];                      // payout ladder rows
var POOL    = null;                    // calc_pool output (both polls carry it)
var TICKETS = { incoming: [], outgoing: [] };
var LEVELS  = [];                      // blind schedule (clock poll)
var VIEW    = (GD.status === 'setup') ? 'all' : 'playing';
var SHOW_DECLINED = false;   // the All view's "N said no · Show" toggle
var SHOW_WAITING = false;    // and its "N haven't said yes · Show" toggle
var SEARCH  = '';
var SHEET_PID = null;                  // player the bottom sheet is showing
var SHEET_MODE = 'player';             // 'player' | 'cashbox' — one sheet, two renders
var CAN_CONTROL = true;                // page is manager-gated; refined per poll

// Clock state (anchor protocol — see liveRemaining()).
var T = { level: 0, running: false, remaining: 0, fetchedAt: 0, synced: false,
          anchorEndsAt: null, anchorRemainingMs: null };

// Liveness bookkeeping.
var lastClockOkAt = 0;
var lastRosterOkAt = 0;
var netDead = false;                   // double-403 → "session expired"
var clockTimer = null, rosterTimer = null;
var clockInFlight = false, rosterInFlight = false;
var WALKIN_SEEN = null;                // Set of pending ids; null until first data

var el = function (id) { return document.getElementById(id); };

// CSS cannot downgrade an explicit behavior:'smooth' — honour the OS setting.
function gdScrollBehavior() {
    return (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches)
        ? 'auto' : 'smooth';
}

/* ── Formatting helpers ────────────────────────────────────────────────── */

// The page's ONE escaping helper, used ONLY for pk* dialog message strings
// (pk-dialogs assigns innerHTML). Text-node round-trip plus explicit quote
// escaping, same contract as checkin.php's escHtml. Never used in the render
// path — everything there is textContent.
// The league's own name for a player, after the roster name (textContent, so no escaping).
// Name + known-as as text, and escaped for markup.
// Screen name first, or the league's known-as name first (known_first, v1.58.0).
function gdNameParts(p) {
    var n = p && p.display_name ? String(p.display_name) : '';
    var k = p && p.known_as ? String(p.known_as).trim() : '';
    if (!k || k === n) return { main: n, tag: '' };
    if (k.toLowerCase() === n.toLowerCase()) return { main: k, tag: '' };   // only the capitals differ (v1.59.2)
    var mode = parseInt(p.known_first, 10) || 0;   // 0 screen name first, 1 known-as first, 2 known-as only
    return mode === 2 ? { main: k, tag: '' } : (mode === 1 ? { main: k, tag: n } : { main: n, tag: k });
}
function gdNameT(p) { var x = gdNameParts(p); return x.main + (x.tag ? ' (' + x.tag + ')' : ''); }
function gdNameMain(p) { return gdNameParts(p).main; }
// A search finds a player by either name.
function gdNameMatch(p, q) { return String((p && p.display_name) || '').toLowerCase().indexOf(q) !== -1 || String((p && p.known_as) || '').toLowerCase().indexOf(q) !== -1; }
function gdNameK(p) { return gdEsc(gdNameT(p)); }
function knownAsSuffix(p) {
    var k = p && p.known_as ? String(p.known_as).trim() : '';
    return (k && k.toLowerCase() !== String(p.display_name || '').toLowerCase()) ? ' (' + k + ')' : '';
}
function gdEsc(s) {
    if (!s) return '';
    var div = document.createElement('div');
    div.appendChild(document.createTextNode(s));
    return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

function gdMoney(cents) {
    var d = (parseInt(cents) || 0) / 100;
    return '$' + (d % 1 === 0 ? d.toLocaleString() : d.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
}

function gdOrdinal(n) {
    var s = ['th', 'st', 'nd', 'rd'], v = n % 100;
    return n + (s[(v - 20) % 10] || s[v] || s[0]);
}

function fmtClock(sec) {
    sec = Math.max(0, Math.ceil(sec));
    var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
    var mm = (h ? String(m).padStart(2, '0') : String(m));
    return (h ? h + ':' + mm : mm) + ':' + String(s).padStart(2, '0');
}

function fmtChips(n) { return (parseInt(n) || 0).toLocaleString(); }

function blindsText(lv) {
    if (!lv) return '—';
    if (parseInt(lv.is_break)) return 'BREAK';
    var t = fmtChips(lv.small_blind) + ' / ' + fmtChips(lv.big_blind);
    if (parseInt(lv.ante) > 0) t += ' (a' + fmtChips(lv.ante) + ')';
    return t;
}

function findLevel(n) {
    for (var i = 0; i < LEVELS.length; i++) if ((LEVELS[i].level_number | 0) === n) return LEVELS[i];
    return null;
}

function payoutForPlace(place) {
    if (!POOL) return 0;
    // Rounded when the game asks for it; pk-payouts.js holds the arithmetic.
    return pkPayoutAmounts(parseInt(POOL.pool_total) || 0, PAYOUTS || [], POOL.payout_round)[parseInt(place)] || 0;
}

function playerById(pid) {
    pid = parseInt(pid);
    return PLAYERS.find(function (p) { return parseInt(p.id) === pid; }) || null;
}

/* ── Game-type predicates ──────────────────────────────────────────────────
 * A cash game has no eliminations and no finish positions: leaving the table
 * is a non-NULL cash_out (0 = busted). Every "is this player still in?" test
 * on the page goes through playerIn()/playerDone() so the two models never
 * get read with the wrong column — `eliminated` is 0 for a cashed-out player,
 * so a stray `!p.eliminated` would leave them seated forever.
 */
function isCash() { return GD.gameType === 'cash'; }

function cashedOut(p) {
    return !!p && p.cash_out !== null && p.cash_out !== undefined && p.cash_out !== '';
}
function playerIn(p) {
    if (!p || !parseInt(p.bought_in)) return false;
    return isCash() ? !cashedOut(p) : !parseInt(p.eliminated);
}
function playerDone(p) {
    return isCash() ? cashedOut(p) : !!parseInt(p && p.eliminated);
}
// Said no and never bought in: noise on the roster, same rule as checkin.php.
function isDeclined(p) { return !!p && p.rsvp === 'no' && !parseInt(p.bought_in); }
// No answer, Maybe or not invited yet: folded like a No, not counted as a player.
function isWaiting(p) {
    return !!p && p.rsvp !== 'yes' && p.rsvp !== 'no' && !parseInt(p.bought_in) && !parseInt(p.checked_in)
        && (p.approval_status || 'approved') !== 'pending';
}
// Cash: what a player has put in is the money, not a buy-in count.
function cashIn(p) { return parseInt(p && p.cash_in) || 0; }
function cashProfit(p) { return cashedOut(p) ? (parseInt(p.cash_out) || 0) - cashIn(p) : null; }
function signedMoney(cents) { return (cents >= 0 ? '+' : '−') + gdMoney(Math.abs(cents)); }
// The roster line and the sheet's sub-line are a list of bits joined by " · ".
// A money bit is {text, cls} so the figure can be drawn darker than its label
// and the net green or red; a plain string is drawn as it is. The container's
// textContent reads the same either way ("in $40 · out $95 · +$55").
function moneyBit(label, cents) { return { text: label + ' ' + gdMoney(cents), cls: 'gd-amt' }; }
function netBit(cents) { return { text: signedMoney(cents), cls: 'gd-net' + (cents > 0 ? ' pos' : cents < 0 ? ' neg' : '') }; }
function fillBits(node, bits) {
    node.textContent = '';
    bits.forEach(function (b, i) {
        if (i) node.appendChild(document.createTextNode(' · '));
        if (typeof b === 'string') { node.appendChild(document.createTextNode(b)); return; }
        var s = document.createElement('span');
        s.className = b.cls; s.textContent = b.text;
        node.appendChild(s);
    });
}
// Money on the table right now — the cash game's headline number.
function onTable() {
    if (!POOL) return 0;
    return (parseInt(POOL.total_cash_in) || 0) - (parseInt(POOL.total_cash_out) || 0);
}
// calc_pool's still_playing counts `eliminated = 0 AND bought_in = 1`, which a
// cashed-out player satisfies. Cash has to subtract them itself.
function stillPlaying() {
    if (!POOL) return 0;
    return isCash()
        ? Math.max(0, (parseInt(POOL.bought_in) || 0) - (parseInt(POOL.cashed_out) || 0))
        : (parseInt(POOL.still_playing) || 0);
}
// "$40" / "$12.50" back to cents, or null when the field is blank or junk.
function moneyToCents(v) {
    var s = String(v === null || v === undefined ? '' : v).replace(/[$,\s]/g, '');
    if (s === '') return null;
    var n = parseFloat(s);
    if (isNaN(n) || n < 0) return null;
    return Math.round(n * 100);
}

/* ── Clock engine (ported from timer_display.js — Cristian offset + anchor) ── */

var clockSamples = [];
function noteClockSample(serverNowMs, requestedAt, receivedAt) {
    if (!serverNowMs) return;
    var rtt = receivedAt - requestedAt;
    var offset = (serverNowMs + rtt / 2) - receivedAt;
    clockSamples.push({ rtt: rtt, offset: offset });
    if (clockSamples.length > 8) clockSamples.shift();
}
function clockOffset() {
    if (!clockSamples.length) return 0;
    var byRtt = clockSamples.slice().sort(function (a, b) { return a.rtt - b.rtt; });
    var take = byRtt.slice(0, Math.min(3, byRtt.length))
                    .map(function (x) { return x.offset; })
                    .sort(function (a, b) { return a - b; });
    return take[(take.length - 1) >> 1];
}
function serverNow() { return Date.now() + clockOffset(); }

function liveRemaining() {
    if (T.anchorEndsAt !== null) return (T.anchorEndsAt - serverNow()) / 1000;
    if (T.anchorRemainingMs !== null) return T.anchorRemainingMs / 1000;
    // Legacy fallback for a server without anchors.
    return T.running ? T.remaining - (Date.now() - T.fetchedAt) / 1000 : T.remaining;
}

var RESYNC_TOLERANCE = 2.5;
function applyTimerSync(t, requestedAt) {
    var lvl = t.current_level | 0;
    var rem = t.time_remaining_seconds | 0;
    var run = !!(t.is_running | 0);
    if (t.ends_at_ms || (t.remaining_ms !== null && t.remaining_ms !== undefined)) {
        T.level = lvl; T.running = run; T.remaining = rem;
        T.fetchedAt = Date.now(); T.synced = true;
        T.anchorEndsAt = t.ends_at_ms ? +t.ends_at_ms : null;
        T.anchorRemainingMs = (t.remaining_ms === null || t.remaining_ms === undefined) ? null : +t.remaining_ms;
        return;
    }
    T.anchorEndsAt = null; T.anchorRemainingMs = null;
    var drift = Math.abs(rem - liveRemaining());
    var structural = !T.synced || lvl !== T.level || run !== T.running || !run;
    if (!structural && drift <= RESYNC_TOLERANCE) return;
    T.level = lvl; T.remaining = rem; T.running = run;
    T.fetchedAt = requestedAt + (Date.now() - requestedAt) / 2;
    T.synced = true;
}

/* ── Networking: pollers, CSRF refresh, failure banner ─────────────────── */

function gdNoteFail() { renderNet(); }

function pollClock() {
    if (clockInFlight) return;
    clockInFlight = true;
    var requestedAt = Date.now();
    // Polls even when GD.hasTimer is false: the host may set the timer up from
    // another device mid-game, and a frozen flag would leave this page blind
    // to it forever. The error response on a timer-less session is ~60 bytes.
    var ac = ('AbortController' in window) ? new AbortController() : null;
    var kill = ac ? setTimeout(function () { ac.abort(); }, 10000) : null;
    fetch('/timer_dl.php?action=get_state&session_id=' + GD.sessionId,
          ac ? { credentials: 'same-origin', signal: ac.signal } : { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            clockInFlight = false;
            if (kill) clearTimeout(kill);
            if (!j || !j.ok) {
                // No timer row yet (or it vanished): the roster half still
                // works; note the miss only when a timer was expected.
                if (GD.hasTimer) gdNoteFail(); else renderHeader();
                return;
            }
            if (!GD.hasTimer) { GD.hasTimer = true; renderHeader(); scheduleClock(); }
            noteClockSample(j.server_now_ms, requestedAt, Date.now());
            applyTimerSync(j.timer || {}, requestedAt);
            LEVELS = j.levels || [];
            if (j.pool) POOL = j.pool;
            if (j.payouts) PAYOUTS = j.payouts;
            if (typeof j.can_control !== 'undefined') CAN_CONTROL = !!j.can_control;
            // The whole reason this page exists: the token never goes stale.
            if (j.csrf_token) { GD.csrf = j.csrf_token; netDead = false; }
            if (j.session_status && j.session_status !== GD.status) {
                GD.status = j.session_status;
                renderLifecycle(); renderRoster();
            }
            lastClockOkAt = Date.now();
            renderHeader(); renderLifecycle(); renderNet();
        })
        .catch(function () { clockInFlight = false; if (kill) clearTimeout(kill); gdNoteFail(); });
}

// A forced resync while a poll is in flight must not be dropped — the
// in-flight response may predate the mutation that asked for the resync.
var rosterAgain = false;
function pollRoster() {
    if (rosterInFlight) { rosterAgain = true; return; }
    rosterInFlight = true;
    var ac = ('AbortController' in window) ? new AbortController() : null;
    var kill = ac ? setTimeout(function () { ac.abort(); }, 10000) : null;
    // slim=1 drops the 200-row log from the payload (79% of it); a server
    // without the flag simply ignores it.
    fetch('/checkin_dl.php?action=get_session&event_id=' + GD.eventId + '&slim=1',
          ac ? { credentials: 'same-origin', signal: ac.signal } : { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            rosterInFlight = false;
            if (kill) clearTimeout(kill);
            if (rosterAgain) { rosterAgain = false; pollRoster(); return; }
            if (!j || !j.ok || !j.session) { gdNoteFail(); return; }
            SESSION = j.session;
            GD.timerLevel = parseInt(j.timer_level) || 0;   // the clock's blind level, for the rebuy cutoff
            PAYOUTS = j.payouts || PAYOUTS;
            if (j.pool) POOL = j.pool;
            TICKETS = j.tickets || TICKETS;
            if (j.csrf_token) { GD.csrf = j.csrf_token; netDead = false; }   // with the slim delta
            if (j.asset_v && GD.assetV && j.asset_v !== GD.assetV && !window._gdReloading) {
                window._gdReloading = true;
                setTimeout(function () { location.reload(); }, 500);
            }
            if (j.session.status && j.session.status !== GD.status) {
                GD.status = j.session.status;
                renderLifecycle();
            }
            checkWalkinArrivals(j.players || []);
            PLAYERS = j.players || [];
            lastRosterOkAt = Date.now();
            renderPending(); renderRoster(); renderHeader(); renderLifecycle(); renderNet();
            refreshSheet();                          // an open sheet tracks the world
        })
        .catch(function () { rosterInFlight = false; if (kill) clearTimeout(kill);
                             if (rosterAgain) { rosterAgain = false; pollRoster(); return; }
                             gdNoteFail(); });
}

// A cash game is never offered a timer by the console, so its clock poll is
// almost always a 60-byte error every 3s for the whole night. Back it off to
// 30s until a timer actually appears (pollClock re-schedules the moment one
// does), instead of switching it off — a host can still create one elsewhere.
function clockInterval() { return (!GD.hasTimer && isCash()) ? 30000 : 3000; }

// setTimeout self-rescheduling: a slow response can never stack requests.
function scheduleClock()  { clearTimeout(clockTimer);  clockTimer  = setTimeout(function () { pollClock();  scheduleClock();  }, clockInterval()); }
function scheduleRoster() { clearTimeout(rosterTimer); rosterTimer = setTimeout(function () { pollRoster(); scheduleRoster(); }, 10000); }

document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') {
        wakeLockAcquired = false; requestWakeLock();
        pollClock(); pollRoster();               // resync NOW, not next tick
        scheduleClock(); scheduleRoster();
    } else {
        clearTimeout(clockTimer); clearTimeout(rosterTimer);
    }
});

/**
 * All mutations go through here. Retries exactly once on a 403 (stale CSRF)
 * after forcing a clock poll to fetch a fresh token — closing the window
 * between polls. A second 403 flips the red banner instead of looping.
 */
function gdPost(url, fields, retried) {
    var fd = new FormData();
    fd.append('csrf_token', GD.csrf);
    Object.keys(fields).forEach(function (k) {
        if (Array.isArray(fields[k])) fields[k].forEach(function (v) { fd.append(k + '[]', v); });
        else fd.append(k, fields[k]);
    });
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
        if (r.status === 403 && !retried) {
            return new Promise(function (resolve) {
                var requestedAt = Date.now();
                // Refresh from whichever channel can actually answer: a
                // timer-less session gets {ok:false} from get_state before the
                // token line, which would make this retry a guaranteed replay
                // of the same stale token.
                var refreshUrl = GD.hasTimer
                    ? '/timer_dl.php?action=get_state&session_id=' + GD.sessionId
                    : '/checkin_dl.php?action=get_session&event_id=' + GD.eventId + '&slim=1';
                fetch(refreshUrl, { credentials: 'same-origin' })
                    .then(function (rr) { return rr.json(); })
                    .then(function (j) {
                        if (j && j.csrf_token) GD.csrf = j.csrf_token;
                        if (j && j.server_now_ms) noteClockSample(j.server_now_ms, requestedAt, Date.now());
                        resolve(gdPost(url, fields, true));
                    })
                    .catch(function () { resolve(gdPost(url, fields, true)); });
            });
        }
        if (r.status === 403 && retried) { netDead = true; renderNet(); }
        return r.json();
    });
}

// Convenience: checkin_dl action post + standard error surfacing.
function gdAction(action, fields) {
    fields = fields || {};
    fields.action = action;
    return gdPost('/checkin_dl.php', fields).then(function (j) {
        if (!j || !j.ok) {
            var e = new Error((j && j.error) || 'Request failed');
            e.handled = false;
            throw e;
        }
        return j;
    });
}

function gdErr(e) {
    gdNoteFail();
    pkAlert(gdEsc(e && e.message || 'Request failed'));
}

/* ── Merge rules (design doc §6.8) ─────────────────────────────────────── */

function mergePlayer(p) {
    if (!p) return;
    var pid = parseInt(p.id);
    var i = PLAYERS.findIndex(function (x) { return parseInt(x.id) === pid; });
    if (i >= 0) PLAYERS[i] = p; else PLAYERS.push(p);
    renderPending(); renderRoster(); renderHeader();
}
function takePlayers(list) {
    if (!list) return;
    checkWalkinArrivals(list);
    PLAYERS = list;
    renderPending(); renderRoster(); renderHeader();
}
function takePool(pool) { if (pool) { POOL = pool; renderHeader(); renderLifecycle(); } }

/* ── Net / stale banner ────────────────────────────────────────────────── */

function renderNet() {
    var n = el('gdNet');
    if (!n) return;
    var base = GD.hasTimer ? lastClockOkAt : lastRosterOkAt;
    if (netDead) {
        n.className = 'gd-strip gd-net-dead';
        n.textContent = 'Session expired — tap to reload';
        n.dataset.act = 'gdReload';
        n.style.display = '';
        return;
    }
    var age = base ? (Date.now() - base) : 0;
    var limit = GD.hasTimer ? 12000 : 25000;    // roster-only pages poll slower
    if (base && age > limit) {
        n.className = 'gd-strip gd-net-stale';
        n.textContent = 'Reconnecting… last update ' + Math.round(age / 1000) + 's ago';
        delete n.dataset.act;
        n.style.display = '';
    } else {
        n.style.display = 'none';
    }
}
window.gdReload = function () { location.reload(); };

/* ── Wake lock (ported from timer.js §7.7) ─────────────────────────────── */

var wakeBanner = null;
var wakeLock = null;
var wakeLockAcquired = false;
var noSleep = null, noSleepEnabled = false;
try { if (typeof NoSleep !== 'undefined') noSleep = new NoSleep(); } catch (e) {}

function hideWakeBanner() {
    if (!wakeBanner) return;
    wakeBanner.remove(); wakeBanner = null;
}
// On an iPhone or iPad the wake lock being granted has not kept the screen on
// (see pk-keepawake.js), so there it is not proof of anything: the banner stays
// until the silent clip is playing, which needs a tap. A page that does not
// load pk-keepawake.js is unaffected.
function wakeNeedsVideo() { return !!(window.pkKeepAwakeNeedsVideo && window.pkKeepAwakeNeedsVideo()); }
function startWakeVideo() {
    if (!wakeNeedsVideo()) return;
    try { window.pkKeepAwakeVideo().then(function () { hideWakeBanner(); }).catch(function () {}); } catch (e) {}
}
function requestWakeLock() {
    if (!('wakeLock' in navigator) || wakeLockAcquired) return;
    navigator.wakeLock.request('screen').then(function (wl) {
        wakeLock = wl; wakeLockAcquired = true; if (!wakeNeedsVideo()) hideWakeBanner();
        wl.addEventListener('release', function () { wakeLock = null; wakeLockAcquired = false; if (document.visibilityState === 'visible') setTimeout(requestWakeLock, 1000); });
    }).catch(function () {});
}
function acquireWakeFromGesture() {
    requestWakeLock();
    startWakeVideo();
    // Prime the walk-in chirp's AudioContext inside the same gesture window.
    try {
        var ctx = window._pkAC || (window._pkAC = new (window.AudioContext || window.webkitAudioContext)());
        if (ctx.state === 'suspended') ctx.resume().catch(function () {});
    } catch (e) {}
    if (noSleep && !noSleepEnabled) {
        var p;
        try { p = noSleep.enable(); } catch (e) { return; }
        if (p && typeof p.then === 'function') {
            p.then(function () { noSleepEnabled = true; if (!wakeNeedsVideo()) hideWakeBanner(); }).catch(function () {});
        } else { noSleepEnabled = true; if (!wakeNeedsVideo()) hideWakeBanner(); }
    }
}
function initWakeLock() {
    if (('ontouchstart' in window) || navigator.maxTouchPoints > 0) {
        wakeBanner = document.createElement('div');
        wakeBanner.className = 'gd-wake';
        wakeBanner.textContent = 'Tap anywhere to keep this screen on';
        document.body.appendChild(wakeBanner);
        setTimeout(hideWakeBanner, 6000);
    }
    requestWakeLock();
    document.addEventListener('click', acquireWakeFromGesture, true);
    document.addEventListener('touchend', acquireWakeFromGesture, true);
}

/* ── Sticky header ─────────────────────────────────────────────────────── */

window.gdToggleControls = function () {
    if (!CAN_CONTROL || !GD.hasTimer) return;
    el('gdControls').classList.toggle('open');
};

window.gdCmd = function (cmd) {
    if (!GD.hasTimer) { pkAlert('The timer is not set up yet — open the timer page once to create it.'); return; }
    gdPost('/timer_dl.php', { action: 'command', cmd: cmd, session_id: GD.sessionId }).then(function (j) {
        if (!j || !j.ok) pkAlert(gdEsc((j && j.error) || 'Timer command failed'));
        pollClock();                                // command returns {ok} only
    }).catch(function () { gdNoteFail(); });
};

function renderHeader() {
    // A cash game with no timer has no clock and no blinds: the anchor number
    // becomes the money on the table, and the blinds line is removed rather
    // than left showing an em dash all night.
    var moneyHead = isCash() && !GD.hasTimer;
    var blindRow = document.querySelector('.gd-head-blinds');
    if (blindRow) blindRow.style.display = moneyHead ? 'none' : '';

    var lvl = findLevel(T.level);
    if (moneyHead) {
        el('gdLevel').textContent = 'ON TABLE';
        el('gdClock').textContent = gdMoney(onTable());
        el('gdClock').classList.remove('paused');
    } else {
        el('gdLevel').textContent = GD.hasTimer
            ? (lvl && parseInt(lvl.is_break) ? 'ON BREAK' : 'Level ' + (T.level || '—'))
            : 'No timer';
        el('gdBlinds').textContent = blindsText(lvl);
        var nxt = null;
        for (var i = 0; i < LEVELS.length; i++) {
            if ((LEVELS[i].level_number | 0) > T.level) { nxt = LEVELS[i]; break; }
        }
        el('gdNext').textContent = nxt ? '→ ' + blindsText(nxt) : '';
    }

    // Stats line — all sourced from the clock poll's pool/payouts so it stays
    // live even when the roster poll is wedged.
    var stats = el('gdStats');
    stats.textContent = '';
    function stat(label, value) {
        var s = document.createElement('span');
        var b = document.createElement('b');
        b.textContent = value;
        s.appendChild(b);
        s.appendChild(document.createTextNode(' ' + label));
        stats.appendChild(s);
    }
    if (POOL && isCash()) {
        // timer_dl.php ships `pool` only for tournaments, so these numbers ride
        // the 10s roster poll and every mutation's own merge, not the clock.
        stat('playing', stillPlaying() + '/' + (POOL.total_players || 0));
        stat('in', gdMoney(POOL.total_cash_in));
        if (parseInt(POOL.total_cash_out) > 0) stat('out', gdMoney(POOL.total_cash_out));
        // With a timer the big number is the clock, so on-table moves down here.
        if (GD.hasTimer) stat('on table', gdMoney(onTable()));
        if (SESSION && parseInt(SESSION.tips) > 0) stat('tips', gdMoney(SESSION.tips));
    } else if (POOL) {
        stat('left', (POOL.still_playing || 0) + '/' + (POOL.total_players || 0));
        if (parseInt(POOL.chips_in_play) > 0 && parseInt(POOL.still_playing) > 0) {
            stat('avg', fmtChips(Math.round(POOL.chips_in_play / POOL.still_playing)));
        }
        if (parseInt(POOL.pool_total) > 0) {
            stat('pool', gdMoney(POOL.pool_total));
            for (var pl = 1; pl <= 3; pl++) {
                var row = PAYOUTS.find(function (p) { return parseInt(p.place) === pl; });
                if (!row) continue;
                var amt = payoutForPlace(pl);
                if (amt > 0) stat(gdOrdinal(pl), gdMoney(amt));
                else if (row.prize_label) stat(gdOrdinal(pl), String(row.prize_label));
            }
        }
    }
    var play = el('gdPlayBtn');
    if (play) play.innerHTML = T.running ? '&#9208;' : '&#9654;';
}

// Local tick: derived display only — one textContent write, four times a
// second, so the flip lands within 250ms of the true second boundary.
setInterval(function () {
    var c = el('gdClock');
    if (!c) return;
    // Timer-less cash game: renderHeader owns this element (money on the
    // table). Writing '--:--' four times a second would erase it.
    if (isCash() && !GD.hasTimer) { renderNet(); return; }
    if (!GD.hasTimer || !T.synced) { c.textContent = '--:--'; return; }
    c.textContent = fmtClock(liveRemaining());
    c.classList.toggle('paused', !T.running);
    renderNet();
}, 250);

/* ── Lifecycle strips ──────────────────────────────────────────────────── */

window.gdStartGame = function () {
    gdAction('update_status', { session_id: GD.sessionId, status: 'active' }).then(function (j) {
        GD.status = j.status || 'active';           // update_status returns {status} only
        renderLifecycle(); renderRoster(); pollClock();
    }).catch(gdErr);
};

/**
 * The strip is cheap to build but it is not status-only: the cash line quotes
 * the money on the table and the tournament line names the champion, and both
 * of those arrive AFTER the first render. Re-rendering on every poll would
 * swap the "Start game" button out from under a thumb mid-tap, so the render
 * is keyed on what it actually displays and skipped when nothing moved.
 */
var lifecycleSig = null;

function lifecycleSignature() {
    if (GD.status === 'setup') return 'setup';
    if (GD.status !== 'finished') return 'none';
    if (isCash()) return 'finished-cash|' + onTable();
    var champ = PLAYERS.find(function (p) { return parseInt(p.finish_position) === 1; });
    return 'finished|' + (champ ? champ.display_name : '') + '|' + payoutForPlace(1);
}

function renderLifecycle(force) {
    var sig = lifecycleSignature();
    if (!force && sig === lifecycleSig) return;
    lifecycleSig = sig;

    var box = el('gdLifecycle');
    box.textContent = '';
    if (GD.status === 'setup') {
        var s = document.createElement('div');
        s.className = 'gd-strip gd-setup';
        var t = document.createElement('span');
        t.textContent = 'Game not started';
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'gd-strip-btn'; b.textContent = 'Start game';
        b.dataset.act = 'gdStartGame';
        s.appendChild(t); s.appendChild(b);
        box.appendChild(s);
    } else if (GD.status === 'finished' && isCash()) {
        // No champion to name: what is left is squaring the box, so the strip
        // opens it instead of sending the host to the console.
        var d = document.createElement('div');
        d.className = 'gd-strip gd-done';
        d.textContent = '🧾 Game finished · ' + gdMoney(onTable()) + ' still on the table · tap to square the cash box';
        d.dataset.act = 'gdCashBox';
        box.appendChild(d);
    } else if (GD.status === 'finished') {
        var w = document.createElement('div');
        w.className = 'gd-strip gd-winner';
        var champ = PLAYERS.find(function (p) { return parseInt(p.finish_position) === 1; });
        var amt = payoutForPlace(1);
        w.textContent = '🏆 ' + (champ ? gdNameT(champ) : 'Winner') + ' wins'
                      + (amt > 0 ? ' — ' + gdMoney(amt) : '')
                      + ' · finish & payouts on the console';
        w.style.cursor = 'pointer';
        w.dataset.act = 'gdOpenConsole';
        box.appendChild(w);
    }
}
window.gdOpenConsole = function () { location.href = '/checkin.php?event_id=' + GD.eventId; };

/* ── Pending walk-ins strip + arrival detection ────────────────────────── */

function pendingPlayers() {
    return PLAYERS.filter(function (p) {
        return (p.approval_status || 'approved') === 'pending' && !parseInt(p.removed);
    });
}
function pendingIds(list) {
    return (list || [])
        .filter(function (p) { return (p.approval_status || 'approved') === 'pending' && !parseInt(p.removed); })
        .map(function (p) { return parseInt(p.id); });
}

function walkinToast(msg) {
    var t = document.createElement('div');
    t.textContent = msg;
    if (typeof pkAnnounce === 'function') pkAnnounce(msg);
    t.style.cssText = 'position:fixed;bottom:calc(70px + env(safe-area-inset-bottom));left:50%;transform:translateX(-50%);z-index:99999;'
        + 'background:#1e293b;color:#fff;padding:.6rem 1.1rem;border-radius:999px;font-size:.9rem;font-weight:600;'
        + 'box-shadow:0 6px 24px rgba(0,0,0,.3);cursor:pointer;max-width:90vw';
    t.onclick = function () {
        t.remove();
        window.scrollTo({ top: 0, behavior: gdScrollBehavior() });   // the strip lives at the top
    };
    document.body.appendChild(t);
    setTimeout(function () { t.remove(); }, 8000);
}
function walkinChirp() {
    try {
        var ctx = window._pkAC || (window._pkAC = new (window.AudioContext || window.webkitAudioContext)());
        if (ctx.state === 'suspended') { ctx.resume().catch(function () {}); }
        var o = ctx.createOscillator(), g = ctx.createGain();
        o.connect(g); g.connect(ctx.destination);
        o.frequency.setValueAtTime(880, ctx.currentTime);
        o.frequency.setValueAtTime(1175, ctx.currentTime + 0.12);
        g.gain.setValueAtTime(0.001, ctx.currentTime);
        g.gain.exponentialRampToValueAtTime(0.18, ctx.currentTime + 0.02);
        g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.35);
        o.start(); o.stop(ctx.currentTime + 0.4);
    } catch (e) { /* audio blocked until first gesture — the toast still shows */ }
}
function checkWalkinArrivals(list) {
    var ids = pendingIds(list);
    if (WALKIN_SEEN === null) { WALKIN_SEEN = new Set(ids); return; }
    var fresh = ids.filter(function (id) { return !WALKIN_SEEN.has(id); });
    ids.forEach(function (id) { WALKIN_SEEN.add(id); });
    if (!fresh.length) return;
    var names = fresh.map(function (id) {
        var p = (list || []).find(function (x) { return parseInt(x.id) === id; });
        return p ? gdNameT(p) : 'Someone';
    });
    walkinToast(names.join(', ') + ' signed up — waiting for approval');
    walkinChirp();
}

window.gdApprove = function (pid) {
    gdAction('approve_player', { player_id: pid }).then(function (j) {
        takePlayers(j.players); takePool(j.pool);
    }).catch(gdErr);
};
window.gdDeny = function (pid) {
    var p = playerById(pid);
    pkConfirm('Deny ' + (p ? gdNameK(p) : 'this player') + '?', { okLabel: 'Deny' }).then(function (ok) {
        if (!ok) return;
        gdAction('deny_player', { player_id: pid }).then(function (j) {
            takePlayers(j.players); takePool(j.pool);
        }).catch(gdErr);
    });
};

function renderPending() {
    var box = el('gdPending');
    var pend = pendingPlayers();
    box.textContent = '';
    if (!pend.length) { positionSegSoon(); return; }
    var wrap = document.createElement('div');
    wrap.className = 'gd-pending';
    var h = document.createElement('div');
    h.className = 'gd-pending-title';
    h.textContent = pend.length + ' waiting for approval';
    wrap.appendChild(h);
    pend.forEach(function (p) {
        var row = document.createElement('div');
        row.className = 'gd-pending-row';
        var name = document.createElement('span');
        name.className = 'gd-pname'; name.textContent = gdNameT(p);
        var ok = document.createElement('button');
        ok.type = 'button'; ok.className = 'gd-ok'; ok.textContent = 'Approve';
        ok.dataset.act = 'gdApprove'; ok.dataset.a1 = String(parseInt(p.id));
        var no = document.createElement('button');
        no.type = 'button'; no.className = 'gd-no'; no.textContent = 'Deny';
        no.dataset.act = 'gdDeny'; no.dataset.a1 = String(parseInt(p.id));
        row.appendChild(name); row.appendChild(ok); row.appendChild(no);
        wrap.appendChild(row);
    });
    box.appendChild(wrap);
    positionSegSoon();
}

// Strips appearing/disappearing move the seg buttons — re-measure the thumb.
function positionSegSoon() {
    if (typeof positionAllSegThumbs === 'function') {
        requestAnimationFrame(function () { positionAllSegThumbs(false); });
    }
}

/* ── Roster rendering: build + patch, never wholesale ──────────────────── */

var rowEls = new Map();     // playerId -> {root, name, meta, badge, primary}

function playerState(p) {
    if (isCash()) {
        // A $0 cash-out is a bust and keeps the red badge; anything else is an
        // ordinary exit and should not read like a knockout.
        if (cashedOut(p)) return parseInt(p.cash_out) === 0 ? 'out' : 'cashed';
        return parseInt(p.bought_in) ? 'playing' : 'idle';
    }
    if (parseInt(p.finish_position) === 1 && !parseInt(p.eliminated)) return 'champ';
    if (parseInt(p.eliminated)) return 'out';
    if (parseInt(p.bought_in)) return 'playing';
    return 'idle';
}

function seatLabel(p) {
    if (p.table_number === null || p.table_number === undefined || p.table_number === '') return '';
    var t = 'T' + p.table_number;
    if (p.seat_number !== null && p.seat_number !== undefined && p.seat_number !== '') t += ' #' + p.seat_number;
    return t;
}

function primaryFor(p) {
    var st = playerState(p);
    if (isCash()) {
        // Money in re-activates a cashed-out player server-side (add_cashin
        // clears cash_out and re-seats them), so "Back In" is the same POST as
        // a first buy-in — one button, one prompt, no separate un-cash step.
        if (cashedOut(p)) return { label: 'Back In', cls: 'reenter', act: 'gdCashAdd' };
        if (!parseInt(p.bought_in)) return { label: 'Buy In', cls: 'buyin', act: 'gdCashAdd' };
        return { label: 'Cash Out', cls: 'cashout', act: 'gdCashOut' };
    }
    if (st === 'champ') return null;
    if (st === 'idle') return { label: 'Buy In', cls: 'buyin', act: 'gdBuyIn' };
    if (st === 'playing') return { label: 'KO', cls: 'ko', act: 'gdKO' };
    // Eliminated: re-entry when the game allows it and isn't finished; the
    // 10s undo snackbar handles the "that was a mistake" case for the LAST KO.
    if (SESSION && parseInt(SESSION.rebuy_allowed) && GD.status !== 'finished') {
        return { label: 'Re-enter', cls: 'reenter', act: 'gdReenter' };
    }
    return { label: 'Undo', cls: 'undo', act: 'gdUndoElim' };
}

function buildRow(p) {
    var pid = parseInt(p.id);
    var root = document.createElement('div');
    root.className = 'gd-row';
    root.dataset.act = 'gdOpenSheet';
    root.dataset.a1 = String(pid);

    var main = document.createElement('div');
    main.className = 'gd-row-main';
    var name = document.createElement('div');
    name.className = 'gd-row-name';
    var meta = document.createElement('div');
    meta.className = 'gd-row-meta';
    var badge = document.createElement('span');
    badge.className = 'gd-badge';
    var seat = document.createElement('span');
    var extras = document.createElement('span');
    meta.appendChild(badge); meta.appendChild(seat); meta.appendChild(extras);
    main.appendChild(name); main.appendChild(meta);

    var primary = document.createElement('button');
    primary.type = 'button';
    primary.className = 'gd-primary';

    // Rebuys and add-ons live in the player's sheet, and the sheet opens on a
    // tap anywhere on the row; nothing on the row said so. This button names
    // them and opens the same sheet.
    var more = document.createElement('button');
    more.type = 'button';
    more.className = 'gd-more';
    more.dataset.act = 'gdOpenSheet';
    more.dataset.a1 = String(pid);

    root.appendChild(main); root.appendChild(more); root.appendChild(primary);
    var els = { root: root, name: name, badge: badge, seat: seat, extras: extras, primary: primary, more: more };
    rowEls.set(pid, els);
    return els;
}

function patchRow(els, p) {
    var pid = parseInt(p.id);
    var st = playerState(p);
    els.name.textContent = gdNameT(p);
    els.root.classList.toggle('gd-out', playerDone(p));
    els.badge.className = 'gd-badge ' + st;
    var bits = [];
    if (isCash()) {
        els.badge.textContent = st === 'playing' ? 'Playing'
                              : st === 'out' ? 'Busted'
                              : st === 'cashed' ? 'Cashed out' : 'Not in';
        if (cashIn(p) > 0) bits.push(moneyBit('in', cashIn(p)));
        if (cashedOut(p)) {
            bits.push(moneyBit('out', parseInt(p.cash_out) || 0));
            bits.push(netBit(cashProfit(p)));
        }
    } else {
        els.badge.textContent = st === 'playing' ? 'Playing'
                              : st === 'out' ? (parseInt(p.finish_position) ? gdOrdinal(parseInt(p.finish_position)) : 'Out')
                              : st === 'champ' ? '🏆 1st' : 'Not in';
        if (parseInt(p.rebuys) > 0) bits.push(parseInt(p.rebuys) + '× rebuy');
        if (parseInt(p.addons) > 0) bits.push(parseInt(p.addons) + '× add-on');
        if (parseInt(p.bounties_won) > 0) bits.push('🎯 ' + parseInt(p.bounties_won));
    }
    els.seat.textContent = seatLabel(p);
    fillBits(els.extras, bits);

    var rb = !isCash() && st === 'playing' && SESSION && GD.status !== 'finished' && parseInt(SESSION.rebuy_allowed);
    var ao = !isCash() && st === 'playing' && SESSION && GD.status !== 'finished' && parseInt(SESSION.addon_allowed);
    els.more.style.display = (rb || ao) ? '' : 'none';
    els.more.textContent = rb && ao ? 'Rebuy / Add-on' : (rb ? 'Rebuy' : 'Add-on');
    els.more.setAttribute('aria-label', els.more.textContent + ' for ' + gdNameMain(p));

    var prim = primaryFor(p);
    if (prim) {
        els.primary.style.display = '';
        els.primary.className = 'gd-primary ' + prim.cls;
        els.primary.textContent = prim.label;
        els.primary.dataset.act = prim.act;
        els.primary.dataset.a1 = String(pid);
    } else {
        els.primary.style.display = 'none';
    }
}

function visiblePlayers() {
    var q = SEARCH.toLowerCase();
    var base = PLAYERS.filter(function (p) {
        if (parseInt(p.removed)) return false;
        if ((p.approval_status || 'approved') === 'pending') return false;   // strip owns them
        if (q && !gdNameMatch(p, q)) return false;
        // Hidden on All unless asked for; a search still finds them, for the
        // No who turns up anyway.
        if (VIEW === 'all' && !q && !SHOW_DECLINED && isDeclined(p)) return false;
        if (VIEW === 'all' && !q && !SHOW_WAITING && isWaiting(p)) return false;
        if (VIEW === 'playing') return playerIn(p);
        if (VIEW === 'out') return playerDone(p);
        return true;
    });
    base.sort(function (a, b) {
        var ain = playerIn(a) ? 0 : 1;
        var bin = playerIn(b) ? 0 : 1;
        if (ain !== bin) return ain - bin;
        var at = parseInt(a.table_number) || 99, bt = parseInt(b.table_number) || 99;
        if (at !== bt) return at - bt;
        var as = parseInt(a.seat_number) || 99, bs = parseInt(b.seat_number) || 99;
        if (as !== bs) return as - bs;
        return gdNameMain(a).localeCompare(gdNameMain(b));
    });
    return base;
}

function renderRoster() {
    var view = el('gdView');
    renderBreakAddon();
    if (VIEW === 'seats') { renderSeats(view); return; }
    // Leaving the seats view: its DOM is disposable, rows are not.
    if (view.dataset.mode !== 'list') { view.textContent = ''; view.dataset.mode = 'list'; }

    var list = visiblePlayers();
    var seen = new Set();
    list.forEach(function (p, i) {
        var pid = parseInt(p.id);
        seen.add(pid);
        var els = rowEls.get(pid) || buildRow(p);
        patchRow(els, p);
        // Single-pass reorder; a no-op when the row is already in place.
        if (view.children[i] !== els.root) view.insertBefore(els.root, view.children[i] || null);
    });
    // Remove rows that left the view (still cached in rowEls for their return).
    Array.from(view.children).forEach(function (child) {
        var keep = list.some(function (p) { return rowEls.get(parseInt(p.id)) && rowEls.get(parseInt(p.id)).root === child; });
        if (!keep) child.remove();
    });
    // Truly departed players (removed) drop out of the cache too.
    rowEls.forEach(function (els, pid) {
        if (!playerById(pid)) { els.root.remove(); rowEls.delete(pid); }
    });
    if (!list.length) {
        var empty = document.createElement('div');
        empty.className = 'gd-empty';
        empty.textContent = SEARCH ? 'No players match.' : 'Nobody here yet.';
        view.appendChild(empty);
    } else {
        var stray = view.querySelector('.gd-empty');
        if (stray) stray.remove();
    }
    renderDeclinedLine(view);
}

// "6 said no · Show" at the foot of the All view. Rebuilt on every render
// (the loop above drops any child that is not a player row).
function renderDeclinedLine(view) {
    var old = view.querySelector('.gd-declined-line');
    if (old) old.remove();
    if (VIEW !== 'all' || SEARCH) return;
    var live = PLAYERS.filter(function (p) { return !parseInt(p.removed); });
    var w = live.filter(isWaiting).length, n = live.filter(isDeclined).length;
    if (!w && !n) return;
    var line = document.createElement('div');
    line.className = 'gd-declined-line';
    var part = function (count, text, act, shown) {
        line.appendChild(document.createTextNode(count + ' ' + text + ' '));
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'gd-declined-btn';
        b.dataset.act = act;
        b.setAttribute('aria-expanded', shown ? 'true' : 'false');
        b.textContent = shown ? 'Hide' : 'Show';
        line.appendChild(b);
    };
    if (w) part(w, (w === 1 ? "hasn't" : "haven't") + ' said yes', 'gdToggleWaiting', SHOW_WAITING);
    if (w && n) line.appendChild(document.createTextNode(' · '));
    if (n) part(n, 'said no', 'gdToggleDeclined', SHOW_DECLINED);
    view.appendChild(line);
}
window.gdToggleWaiting = function () {
    SHOW_WAITING = !SHOW_WAITING;
    renderRoster();
};
window.gdToggleDeclined = function () {
    SHOW_DECLINED = !SHOW_DECLINED;
    renderRoster();
};

/* ── Seats view ────────────────────────────────────────────────────────── */

function renderSeats(view) {
    view.textContent = '';
    view.dataset.mode = 'seats';

    var q = SEARCH.toLowerCase();
    var live = PLAYERS.filter(function (p) {
        return playerIn(p) && !parseInt(p.removed)
            && (p.approval_status || 'approved') !== 'pending'
            && (!q || gdNameMatch(p, q));
    });

    if ((parseInt(SESSION && SESSION.num_tables) || 1) > 1 || live.some(function (p) { return !p.table_number; })) {
        var reb = document.createElement('button');
        reb.type = 'button'; reb.className = 'gd-rebalance';
        reb.textContent = '⚖ Rebalance tables';
        reb.dataset.act = 'gdRebalance';
        view.appendChild(reb);
    }

    var byTable = new Map();
    live.forEach(function (p) {
        var key = p.table_number ? parseInt(p.table_number) : 0;
        if (!byTable.has(key)) byTable.set(key, []);
        byTable.get(key).push(p);
    });
    var keys = Array.from(byTable.keys()).sort(function (a, b) { return (a || 99) - (b || 99); });

    keys.forEach(function (key) {
        var group = byTable.get(key);
        group.sort(function (a, b) { return (parseInt(a.seat_number) || 99) - (parseInt(b.seat_number) || 99); });
        var card = document.createElement('div');
        card.className = 'gd-table-card';
        var head = document.createElement('div');
        head.className = 'gd-table-head';
        head.textContent = key ? 'Table ' + key : 'Unassigned';
        var count = document.createElement('span');
        count.className = 'gd-count';
        count.textContent = group.length + (key ? '/' + (parseInt(SESSION && SESSION.seats_per_table) || 9) : '');
        head.appendChild(count);
        card.appendChild(head);
        group.forEach(function (p) {
            var row = document.createElement('div');
            row.className = 'gd-seat-row';
            var num = document.createElement('span');
            num.className = 'gd-seat-num';
            num.textContent = p.seat_number ? String(p.seat_number) : '—';
            var nm = document.createElement('span');
            nm.className = 'gd-seat-name'; nm.textContent = gdNameT(p);
            row.appendChild(num); row.appendChild(nm);
            // A single-table game has nowhere to move anyone: the picker would
            // be an empty select whose OK silently does nothing.
            if ((parseInt(SESSION && SESSION.num_tables) || 1) > 1) {
                var mv = document.createElement('button');
                mv.type = 'button'; mv.className = 'gd-move-chip'; mv.textContent = 'Move';
                mv.dataset.act = 'gdMoveTable'; mv.dataset.a1 = String(parseInt(p.id));
                row.appendChild(mv);
            }
            card.appendChild(row);
        });
        view.appendChild(card);
    });
    if (!keys.length) {
        var empty = document.createElement('div');
        empty.className = 'gd-empty';
        empty.textContent = 'Nobody is seated yet.';
        view.appendChild(empty);
    }
}

window.gdRebalance = function () {
    var tables = parseInt(SESSION && SESSION.num_tables) || 1;
    var n = PLAYERS.filter(function (p) { return playerIn(p) && !parseInt(p.removed); }).length;
    pkConfirm('Rebalance ' + n + ' players across ' + tables + ' table' + (tables === 1 ? '' : 's')
              + '? Everyone gets a new random seat, including players who stay at their table.',
              { okLabel: 'Rebalance' }).then(function (ok) {
        if (!ok) return;
        gdAction('rebalance_tables', { session_id: GD.sessionId, protected_ids: '[]' }).then(function (j) {
            takePlayers(j.players);
            var moves = j.moves || [];
            if (!moves.length) { pkAlert('No moves needed — tables are already balanced.'); return; }
            var lines = moves.map(function (m) {
                return gdNameK(m) + '  ' + (m.old_table ? 'T' + m.old_table : 'unseated') + ' → T' + m.new_table;
            });
            pkAlert(lines.join('<br>'), { title: 'Players moved' });
        }).catch(gdErr);
    });
};

window.gdMoveTable = function (pid) {
    var p = playerById(pid);
    if (!p) return;
    var tables = parseInt(SESSION && SESSION.num_tables) || 1;
    var opts = '';
    for (var t = 1; t <= tables; t++) {
        if (parseInt(p.table_number) === t) continue;
        opts += '<option value="' + t + '">Table ' + t + '</option>';
    }
    pkConfirm('Move <b>' + gdNameK(p) + '</b> to:<br>'
              + '<select id="gdMoveSel" style="margin-top:.4rem;padding:.45rem .5rem;border:1.5px solid #e2e8f0;border-radius:8px;width:100%;font-size:1rem">'
              + opts + '</select>',
              { title: 'Move player', okLabel: 'Move' }).then(function (ok) {
        var sel = document.getElementById('gdMoveSel');
        var target = sel ? parseInt(sel.value) : 0;
        if (!ok || !target) return;
        gdAction('move_player_table', { player_id: pid, new_table: target }).then(function (j) {
            if (j.players) takePlayers(j.players); else mergePlayer(j.player);
            refreshSheet();
        }).catch(gdErr);
    });
};

window.gdUnassign = function (pid) {
    // set_table is used ONLY here, and always with an explicit '' — a missing
    // key would coerce to table 0 (checkin_dl.php has no default on it).
    gdCloseSheet();
    gdAction('set_table', { player_id: pid, table_number: '' }).then(function (j) {
        mergePlayer(j.player);                       // {player} only, no pool
    }).catch(gdErr);
};

/* ── View switcher + search ────────────────────────────────────────────── */

window.gdSetView = function (v) {
    if (v === VIEW) return;                          // no replayed animation
    var dir = (typeof segTravelDirection === 'function')
        ? segTravelDirection('gdViewSeg', 'data-view', VIEW, v) : 1;
    VIEW = v;
    document.querySelectorAll('#gdViewSeg button').forEach(function (b) {
        b.classList.toggle('active', b.dataset.view === v);
    });
    if (typeof positionSegThumb === 'function') positionSegThumb('gdViewSeg', true);
    renderRoster();
    if (typeof slideViewIn === 'function') slideViewIn(el('gdView'), dir);
};

var searchDeb = null;
window.gdSearch = function (val) {
    clearTimeout(searchDeb);
    searchDeb = setTimeout(function () {
        SEARCH = String(val || '').trim();
        renderRoster();
    }, 120);
};

/* ── Primary actions ───────────────────────────────────────────────────── */

window.gdBuyIn = function (pid) {
    var p = playerById(pid);
    if (!p) return;
    // Entry-ticket redemption: skipping this records a cash buy-in nobody paid
    // while the winner keeps a live ticket — the money bug the console fixed.
    var ticket = null;
    if (!parseInt(p.bought_in) && TICKETS.incoming && TICKETS.incoming.length) {
        ticket = TICKETS.incoming.find(function (t) {
            // Mirror checkin_dl's rule exactly: an owned ticket matches by
            // user id ONLY. Offering it to a same-named account-less walk-in
            // would confirm a redemption the server then ignores — recording a
            // cash buy-in nobody paid while the ticket stays live.
            if (t.user_id) return p.user_id && parseInt(t.user_id) === parseInt(p.user_id);
            return String(t.display_name || '').toLowerCase() === String(p.display_name || '').toLowerCase();
        }) || null;
    }
    var doPost = function (ticketId) {
        // set=1 = the server's idempotent "ensure bought in" mode: a double-tap
        // must never land as buy-in + un-buy. gdUndoBuyin is the deliberate
        // toggle-off path and stays a bare toggle.
        var fields = { player_id: pid, set: 1 };
        if (ticketId) fields.ticket_id = ticketId;
        gdAction('toggle_buyin', fields).then(function (j) {
            mergePlayer(j.player); takePool(j.pool);
            if (ticketId) pollRoster();              // tickets + log changed too
        }).catch(gdErr);
    };
    if (ticket) {
        var val = parseInt(ticket.value_cents), buyin = parseInt(SESSION ? SESSION.buyin_amount : 0);
        var msg = '<b>' + gdNameK(p) + '</b> holds a <b>' + gdMoney(val) + ' entry ticket</b> for this event. Apply it?';
        if (buyin > val) msg += '<br><br>Collect the remaining <b>' + gdMoney(buyin - val) + '</b> in cash.';
        else if (val > buyin) msg += '<br><br>The extra <b>' + gdMoney(val - buyin) + '</b> joins this game’s prize pool.';
        pkConfirm(msg, { title: 'Entry Ticket', okLabel: 'Apply Ticket' }).then(function (ok) {
            doPost(ok ? ticket.id : 0);
        });
        return;
    }
    doPost(0);
};

window.gdUndoBuyin = function (pid) {
    var p = playerById(pid);
    gdCloseSheet();
    pkConfirm('Undo <b>' + (p ? gdNameK(p) : '') + '</b>’s buy-in? Their seat is released'
              + ' and any applied entry ticket is returned.', { okLabel: 'Undo buy-in' }).then(function (ok) {
        if (!ok) return;
        gdAction('toggle_buyin', { player_id: pid }).then(function (j) {
            mergePlayer(j.player); takePool(j.pool);
        }).catch(gdErr);
    });
};

window.gdKO = function (pid) {
    var p = playerById(pid);
    if (!p) return;
    if (!parseInt(p.bought_in)) {
        pkAlert('This player has not bought in yet. Buy them in before eliminating.');
        return;
    }
    // Display only — the POST sends finish_position 0 and the server derives
    // the authoritative place (two racing devices must not both claim 4th).
    var place = PLAYERS.filter(function (x) { return !parseInt(x.eliminated) && parseInt(x.bought_in) && !parseInt(x.removed); }).length;
    var amt = payoutForPlace(place);
    var msg = 'Eliminate <b>' + gdNameK(p) + '</b> in <b>' + gdOrdinal(place) + ' place</b>?';
    if (amt > 0) msg += '<br><br>They finish in the money and are owed <b>' + gdMoney(amt) + '</b>.';
    var hasBounty = SESSION && (parseInt(SESSION.bounty_amount) > 0 || parseInt(SESSION.bounty_points) > 0);
    if (hasBounty) {
        var others = PLAYERS.filter(function (x) {
            return !parseInt(x.eliminated) && parseInt(x.bought_in) && !parseInt(x.removed) && parseInt(x.id) !== parseInt(pid);
        });
        if (others.length) {
            msg += '<br><br><label style="font-size:.8rem;font-weight:600;color:#0e7490">🎯 Knocked out by</label><br>'
                 + '<select id="gdElimBy" style="margin-top:.3rem;padding:.45rem .5rem;border:1.5px solid #e2e8f0;border-radius:8px;width:100%;font-size:1rem">'
                 + '<option value="0">— not recorded —</option>'
                 + others.map(function (x) { return '<option value="' + parseInt(x.id) + '">' + gdNameK(x) + '</option>'; }).join('')
                 + '</select>';
        }
    }
    pkConfirm(msg, { title: 'Eliminate', okLabel: 'Eliminate', danger: true }).then(function (ok) {
        // pk-dialogs resolves after closing but the nodes survive — read now.
        var sel = document.getElementById('gdElimBy');
        var by = sel ? parseInt(sel.value) || 0 : 0;
        if (!ok) return;
        gdAction('eliminate_player', { player_id: pid, finish_position: 0, eliminated_by: by }).then(function (j) {
            mergePlayer(j.player);
            takePool(j.pool);
            if (j.winner) {
                mergePlayer(j.winner);
                GD.status = j.status || 'finished';
                renderLifecycle();
                pollClock();
            }
            showSnack(gdNameT(p) + ' knocked out'
                      + (j.player && parseInt(j.player.finish_position) ? ' — ' + gdOrdinal(parseInt(j.player.finish_position)) : ''),
                      'Undo', function () { gdUndoElim(pid); });
        }).catch(gdErr);
    });
};

window.gdUndoElim = function (pid) {
    hideSnack();
    gdAction('uneliminate_player', { player_id: pid }).then(function (j) {
        if (j.reopened) {
            // The winner was un-crowned and issued tickets voided — resync all.
            GD.status = 'active';
            renderLifecycle();
            pollRoster(); pollClock();
        } else {
            mergePlayer(j.player); takePool(j.pool);
        }
    }).catch(gdErr);
};

/* ── Rebuy cutoff ────────────────────────────────────────────────────────
 * The game may close rebuys after a blind level (Setup → Rebuys → Cutoff
 * after level). The page's view of the clock rides on the roster poll
 * (timer_level: the blind level, a break counting as the level before it).
 * The + still works when closed: the host confirms, the server records with
 * force=1, and the ledger row says the rebuy came after the cutoff. */
function rebuysClosed() {
    var c = parseInt(SESSION && SESSION.rebuy_cutoff_level) || 0;
    return c > 0 && (parseInt(GD.timerLevel) || 0) > c;
}
function askPastCutoff(p, level) {
    return pkConfirm('Rebuys closed after level ' + (parseInt(SESSION && SESSION.rebuy_cutoff_level) || 0)
                     + '; the clock is on level ' + level + '. Record one for <b>' + (p ? gdNameK(p) : 'this player') + '</b> anyway?',
                     { okLabel: 'Record anyway', danger: true });
}
// update_rebuys with the cutoff handled both ways: this page's view of the
// clock first, and the server answering `closed` when that view was stale.
// Resolves null when the host declines.
function postRebuy(pid, delta, force) {
    var fields = { action: 'update_rebuys', player_id: pid, delta: delta };
    if (force) fields.force = 1;
    return gdPost('/checkin_dl.php', fields).then(function (j) {
        if (j && j.ok) return j;
        if (j && j.closed && !force) {
            GD.timerLevel = parseInt(j.level) || GD.timerLevel;
            return askPastCutoff(playerById(pid), j.level).then(function (ok) { return ok ? postRebuy(pid, delta, true) : null; });
        }
        var e = new Error((j && j.error) || 'Request failed'); e.handled = false; throw e;
    });
}
function rebuyWithCutoff(pid, delta) {
    if (delta > 0 && rebuysClosed()) {
        return askPastCutoff(playerById(pid), GD.timerLevel).then(function (ok) { return ok ? postRebuy(pid, delta, true) : null; });
    }
    return postRebuy(pid, delta, false);
}

window.gdReenter = function (pid) {
    var p = playerById(pid);
    if (!p) return;
    var bountyNote = '';
    if (SESSION && parseInt(SESSION.bounty_amount) > 0) {
        bountyNote = parseInt(SESSION.bounty_optional)
            ? ' Their old bounty chip stays with whoever collected it — they can buy a new one.'
            : ' Any bounty already collected on them stays collected.';
    }
    pkConfirm('Rebuy and re-enter ' + gdNameK(p) + '? They come back into the game with a fresh stack.'
              + bountyNote, { okLabel: 'Re-enter' }).then(function (ok) {
        if (!ok) return;
        rebuyWithCutoff(pid, 1).then(function (j) {
            if (!j) return;                       // declined at the cutoff
            if (j.reentered || j.reopened) {
                // Bounties banked, payouts and finish positions all moved.
                if (j.status) { GD.status = j.status; renderLifecycle(); }
                pollRoster(); pollClock();
            } else {
                mergePlayer(j.player); takePool(j.pool);
            }
        }).catch(gdErr);
    });
};

/* ── Cash-game money actions ───────────────────────────────────────────────
 * Amounts are entered on pkMoney's keypad (pk-dialogs.js) and arrive in
 * cents, or null when the host cancels: bills ADD to the amount as they are
 * handed over, multiples of the buy-in SET it, digits type it. The cash box's
 * two typed fields still go through moneyToCents(), which returns null for
 * blank/negative/junk — a silent NaN posted as 0 would zero someone's buy-in.
 */

// The game's buy-in in cents, for the keypad's default and its multiples row.
function gdBuyinCents() {
    var b = parseInt(SESSION && SESSION.buyin_amount);
    return b > 0 ? b : 2000;
}

// One prompt for the three "money in" cases: first buy-in, a top-up, and
// bringing a cashed-out player back (add_cashin clears cash_out server-side).
window.gdCashAdd = function (pid) {
    var p = playerById(pid);
    if (!p) return;
    var back = cashedOut(p);
    var already = cashIn(p);
    var buyin = gdBuyinCents();
    var msg = back
        ? '<b>' + gdNameK(p) + '</b> cashed out for ' + gdMoney(parseInt(p.cash_out) || 0)
          + '. Buying back in clears that cash-out and puts them in a seat again.'
        : (already > 0
            ? '<b>' + gdNameK(p) + '</b> is in for ' + gdMoney(already) + '. Add how much more?'
            : 'How much is <b>' + gdNameK(p) + '</b> buying in for?');
    pkMoney(msg, {
        title: back ? 'Back in' : (already > 0 ? 'Add money' : 'Buy in'),
        'default': buyin, buyin: buyin, okLabel: back ? 'Back in' : 'Add'
    }).then(function (cents) {
        if (cents === null || cents <= 0) return;
        gdAction('add_cashin', { player_id: pid, amount: cents }).then(function (j) {
            mergePlayer(j.player); takePool(j.pool);
            refreshSheet();
        }).catch(gdErr);
    });
};

// Correct a wrong total rather than stacking another add on top of it.
window.gdCashSet = function (pid) {
    var p = playerById(pid);
    if (!p) return;
    gdCloseSheet();
    pkMoney('Set <b>' + gdNameK(p) + '</b>’s <b>total</b> money in. This replaces the running'
            + ' total (' + gdMoney(cashIn(p)) + '), it does not add to it.',
            { title: 'Correct total in', 'default': cashIn(p), buyin: gdBuyinCents(), allowZero: true, okLabel: 'Save' })
    .then(function (cents) {
        if (cents === null) return;
        gdAction('set_cashin', { player_id: pid, amount: cents }).then(function (j) {
            mergePlayer(j.player); takePool(j.pool);
        }).catch(gdErr);
    });
};

window.gdCashOut = function (pid) {
    var p = playerById(pid);
    if (!p) return;
    var inAmt = cashIn(p);
    // No multiples here (chips are counted, not bought); $0 is a bust, allowed.
    pkMoney('What is <b>' + gdNameK(p) + '</b> leaving the table with?'
            + '<br><br>They are in for <b>' + gdMoney(inAmt) + '</b>. Cashing out frees their seat.',
            { title: 'Cash out', 'default': null, buyin: 0, allowZero: true, okLabel: 'Cash out' })
    .then(function (cents) {
        if (cents === null) return;
        gdAction('set_cashout', { player_id: pid, cash_out: cents }).then(function (j) {
            mergePlayer(j.player); takePool(j.pool);
            refreshSheet();
            var diff = cents - inAmt;
            showSnack(gdNameT(p) + ' out for ' + gdMoney(cents) + ' (' + signedMoney(diff) + ')',
                      'Undo', function () { gdUndoCashout(pid); });
        }).catch(gdErr);
    });
};

window.gdBust = function (pid) {
    var p = playerById(pid);
    gdCloseSheet();
    pkConfirm('Bust <b>' + (p ? gdNameK(p) : '') + '</b> out? Records a <b>' + gdMoney(0)
              + '</b> cash-out and frees their seat. Adding money later brings them back in.',
              { okLabel: 'Bust out', danger: true }).then(function (ok) {
        if (!ok) return;
        gdAction('set_cashout', { player_id: pid, cash_out: 0 }).then(function (j) {
            mergePlayer(j.player); takePool(j.pool);
            showSnack((p ? gdNameT(p) : 'Player') + ' busted out', 'Undo',
                      function () { gdUndoCashout(pid); });
        }).catch(gdErr);
    });
};

// set_cashout treats '' as "clear it" — the player is back in play and
// auto_assign_table re-seats them. An empty FormData value posts as ''.
window.gdUndoCashout = function (pid) {
    hideSnack();
    gdAction('set_cashout', { player_id: pid, cash_out: '' }).then(function (j) {
        mergePlayer(j.player); takePool(j.pool);
        refreshSheet();
    }).catch(gdErr);
};

/* ── Cash box ──────────────────────────────────────────────────────────────
 * Reuses the one bottom sheet in 'cashbox' mode. The two typed fields must
 * survive a roster poll, so a poll calls cashBoxRecompute() (derived spans
 * only) rather than re-rendering the sheet out from under the host's thumb.
 */

window.gdCashBox = function () {
    SHEET_PID = null;
    SHEET_MODE = 'cashbox';
    renderSheet();
    el('gdSheetBack').classList.add('open');
    el('gdSheet').classList.add('open');
};

function cbField(id) {
    var e = document.getElementById(id);
    return e ? moneyToCents(e.value) : null;
}

function cbRow(label, sub, valueId) {
    var v = document.createElement('span');
    v.className = 'gd-cb-val';
    v.id = valueId;
    return sheetRow(label, sub, v);
}

function cbInputRow(label, sub, id, value) {
    var i = document.createElement('input');
    i.type = 'number'; i.step = '0.01'; i.min = '0';
    i.className = 'gd-cb-input';
    i.id = id;
    i.placeholder = '0.00';
    i.value = (value === null || value === undefined) ? '' : value;
    i.dataset.actInput = 'gdCashBoxRecompute';
    return sheetRow(label, sub, i);
}

function cbNote(id) {
    var d = document.createElement('div');
    d.className = 'gd-cb-note'; d.id = id; d.style.display = 'none';
    return d;
}

function renderCashBox() {
    var cash = isCash();
    el('gdSheetName').textContent = '🧾 Cash box';
    el('gdSheetSub').textContent = 'What the box should hold, against what you count in it.';

    var grid = el('gdSheetGrid');
    grid.textContent = '';
    var flt = parseInt(SESSION && SESSION.cash_float) || 0;
    grid.appendChild(cbInputRow('Starting cash', 'in the box before the game', 'gdCbFloat', flt ? flt / 100 : ''));
    grid.appendChild(cbRow(cash ? 'Total cash in' : 'Taken in', cash ? null : 'buy-ins, rebuys, add-ons', 'gdCbIn'));
    grid.appendChild(cbNote('gdCbTicketNote'));
    grid.appendChild(cbRow(cash ? 'Total cashed out' : 'Prizes and bounties paid', null, 'gdCbOut'));
    if (cash) grid.appendChild(cbRow('Still on the table', null, 'gdCbOnTable'));

    var rule = document.createElement('div');
    rule.className = 'gd-cb-rule';
    grid.appendChild(rule);

    var tips = parseInt(SESSION && SESSION.tips) || 0;
    grid.appendChild(cbInputRow('Tips (host)', 'what you kept, in the box', 'gdCbTips', tips ? tips / 100 : ''));
    grid.appendChild(cbRow('Expected in box', 'starting cash + in − out + tips', 'gdCbExpected'));
    grid.appendChild(cbNote('gdCbStaysNote'));

    var counted = (SESSION && SESSION.cash_counted !== null && SESSION.cash_counted !== undefined && SESSION.cash_counted !== '')
        ? parseInt(SESSION.cash_counted) / 100 : '';
    grid.appendChild(cbInputRow('Counted in box', 'count it, then type it', 'gdCbCounted', counted));
    grid.appendChild(cbRow('Over / short', null, 'gdCbOs'));

    var tipBtn = document.createElement('button');
    tipBtn.type = 'button';
    tipBtn.className = 'gd-sheet-btn wide';
    tipBtn.id = 'gdCbTipBtn';
    tipBtn.textContent = 'Record the surplus as tips';
    tipBtn.dataset.act = 'gdCashBoxTipSurplus';
    tipBtn.style.display = 'none';
    grid.appendChild(tipBtn);

    var save = document.createElement('button');
    save.type = 'button';
    save.className = 'gd-sheet-btn wide go';
    save.textContent = 'Save cash box';
    save.dataset.act = 'gdCashBoxSave';
    grid.appendChild(save);

    cashBoxRecompute();
}

// The box before tips: starting cash, plus what came in, less what went out.
function cbBeforeTips() {
    return (cbField('gdCbFloat') || 0) + (POOL ? (parseInt(POOL.box_in) || 0) - (parseInt(POOL.box_out) || 0) : 0);
}

function cashBoxRecompute() {
    if (SHEET_MODE !== 'cashbox') return;
    var inC  = POOL ? (parseInt(POOL.box_in) || 0) : 0;
    var outC = POOL ? (parseInt(POOL.box_out) || 0) : 0;
    var tips = cbField('gdCbTips') || 0;
    var expected = cbBeforeTips() + tips;
    var set = function (id, txt) { var e = document.getElementById(id); if (e) e.textContent = txt; };
    var note = function (id, txt) { var e = document.getElementById(id); if (e) { e.textContent = txt; e.style.display = txt ? '' : 'none'; } };
    set('gdCbIn', gdMoney(inC));
    set('gdCbOut', gdMoney(outC));
    set('gdCbOnTable', gdMoney(POOL ? (parseInt(POOL.total_cash_in) || 0) - (parseInt(POOL.total_cash_out) || 0) : 0));
    set('gdCbExpected', gdMoney(expected));
    var tk = POOL ? (parseInt(POOL.box_tickets_paid) || 0) : 0;
    note('gdCbTicketNote', tk ? 'Not counted: ' + gdMoney(tk) + ' of buy-ins paid with tickets won in an earlier game.' : '');
    var jp = POOL ? (parseInt(POOL.box_jackpot) || 0) : 0, tw = POOL ? (parseInt(POOL.box_tickets) || 0) : 0, stays = [];
    if (jp) stays.push(gdMoney(jp) + ' is jackpot money');
    if (tw) stays.push(gdMoney(tw) + ' is held for the tickets this game gives out');
    note('gdCbStaysNote', stays.length ? 'Of that, ' + stays.join(' and ') + '.' : '');

    var counted = cbField('gdCbCounted');
    var os = document.getElementById('gdCbOs');
    var tipBtn = document.getElementById('gdCbTipBtn');
    if (!os) return;
    if (counted === null) {
        os.textContent = '—';
        os.className = 'gd-cb-val';
        if (tipBtn) tipBtn.style.display = 'none';
        return;
    }
    var diff = counted - expected;
    if (diff === 0)      { os.textContent = 'Even ✓';                        os.className = 'gd-cb-val even'; }
    else if (diff > 0)   { os.textContent = 'Over ' + gdMoney(diff);         os.className = 'gd-cb-val over'; }
    else                 { os.textContent = 'Short ' + gdMoney(-diff);       os.className = 'gd-cb-val short'; }
    // A surplus is almost always uncollected tips — offer to absorb it.
    if (tipBtn) tipBtn.style.display = diff > 0 ? '' : 'none';
}
window.gdCashBoxRecompute = cashBoxRecompute;

window.gdCashBoxTipSurplus = function () {
    var counted = cbField('gdCbCounted');
    if (counted === null) return;
    var f = document.getElementById('gdCbTips');
    if (f) f.value = Math.max(0, counted - cbBeforeTips()) / 100;
    cashBoxRecompute();
};

window.gdCashBoxSave = function () {
    var counted = cbField('gdCbCounted');
    gdAction('set_cash_reconcile', {
        session_id: GD.sessionId, float: cbField('gdCbFloat') || 0, tips: cbField('gdCbTips') || 0,
        counted: counted === null ? '' : counted
    }).then(function (j) {
        if (j.session) SESSION = j.session;
        if (j.pool) POOL = j.pool;
        gdCloseSheet();
        renderHeader();
    }).catch(gdErr);
};

/* ── Post-KO undo snackbar ─────────────────────────────────────────────── */

var snackCb = null, snackTimer = null;
function showSnack(text, btnLabel, cb) {
    el('gdSnackTxt').textContent = text;
    el('gdSnackBtn').textContent = btnLabel;
    snackCb = cb;
    el('gdSnack').classList.add('open');
    clearTimeout(snackTimer);
    snackTimer = setTimeout(hideSnack, 10000);
}
function hideSnack() {
    el('gdSnack').classList.remove('open');
    snackCb = null;
    clearTimeout(snackTimer);
}
window.gdSnackAction = function () {
    var cb = snackCb;
    hideSnack();
    if (cb) cb();
};

/* ── Bottom action sheet ───────────────────────────────────────────────── */

window.gdOpenSheet = function (pid) {
    var p = playerById(pid);
    if (!p) return;
    if ((p.approval_status || 'approved') === 'pending') return;   // strip owns them
    SHEET_PID = parseInt(pid);
    SHEET_MODE = 'player';
    renderSheet();
    el('gdSheetBack').classList.add('open');
    el('gdSheet').classList.add('open');
};
window.gdCloseSheet = function () {
    SHEET_PID = null;
    SHEET_MODE = 'player';
    el('gdSheetBack').classList.remove('open');
    el('gdSheet').classList.remove('open');
};

// A poll must keep an open sheet honest without wiping half-typed input, so
// the cash box only re-derives its computed rows.
function refreshSheet() {
    if (SHEET_MODE === 'cashbox') { cashBoxRecompute(); return; }
    if (SHEET_PID !== null) renderSheet();
}

function sheetRow(labelText, subText, control) {
    var row = document.createElement('div');
    row.className = 'gd-sheet-row';
    var lbl = document.createElement('span');
    lbl.className = 'gd-lbl';
    lbl.appendChild(document.createTextNode(labelText));
    if (subText) {
        var sub = document.createElement('span');
        sub.className = 'gd-sub'; sub.textContent = subText;
        lbl.appendChild(sub);
    }
    row.appendChild(lbl);
    row.appendChild(control);
    return row;
}
function counter(count, minusAct, plusAct, pid) {
    var box = document.createElement('div');
    box.className = 'gd-counter';
    var minus = document.createElement('button');
    minus.type = 'button'; minus.textContent = '−';
    minus.dataset.act = minusAct; minus.dataset.a1 = String(pid); minus.dataset.a2 = '-1';
    var cnt = document.createElement('span');
    cnt.className = 'gd-cnt'; cnt.textContent = String(count);
    var plus = document.createElement('button');
    plus.type = 'button'; plus.textContent = '+';
    plus.dataset.act = plusAct; plus.dataset.a1 = String(pid); plus.dataset.a2 = '1';
    box.appendChild(minus); box.appendChild(cnt); box.appendChild(plus);
    return box;
}
function sheetBtn(label, act, pid, danger) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'gd-sheet-btn wide' + (danger ? ' danger' : '');
    b.textContent = label;
    b.dataset.act = act; b.dataset.a1 = String(pid);
    return b;
}

function renderSheet() {
    if (SHEET_MODE === 'cashbox') { renderCashBox(); return; }
    var p = SHEET_PID !== null ? playerById(SHEET_PID) : null;
    if (!p) { gdCloseSheet(); return; }
    var pid = parseInt(p.id);
    el('gdSheetName').textContent = gdNameT(p);
    var subBits = [seatLabel(p) || 'No seat'];
    if (isCash()) {
        if (cashIn(p) > 0) subBits.push(moneyBit('in', cashIn(p)));
        if (cashedOut(p)) {
            subBits.push(moneyBit('out', parseInt(p.cash_out) || 0));
            subBits.push(netBit(cashProfit(p)));
        }
    } else {
        if (parseInt(p.bought_in)) subBits.push('bought in');
        if (parseInt(p.eliminated)) subBits.push('out' + (parseInt(p.finish_position) ? ' · ' + gdOrdinal(parseInt(p.finish_position)) : ''));
    }
    fillBits(el('gdSheetSub'), subBits);

    var grid = el('gdSheetGrid');
    grid.textContent = '';
    var live = playerIn(p);

    if (isCash()) {
        renderCashSheet(grid, p, pid, live);
        return;
    }

    if (SESSION && parseInt(SESSION.rebuy_allowed) && parseInt(p.bought_in)) {
        // "first 2 with the buy-in, then $20 each" when the buy-in includes
        // some; a closed cutoff shows in words (a title never shows on touch).
        var rInc = parseInt(SESSION.rebuys_included) || 0;
        var rCtl = counter(parseInt(p.rebuys) || 0, 'gdRebuy', 'gdRebuy', pid);
        var rRow = sheetRow('Rebuys', (rInc ? 'first ' + rInc + ' free, then ' : '') + gdMoney(SESSION.rebuy_amount) + ' each', rCtl);
        if (rebuysClosed()) {
            rCtl.lastChild.classList.add('gd-closed');
            var tag = document.createElement('span');
            tag.className = 'gd-closed-tag';
            tag.textContent = 'closed after level ' + parseInt(SESSION.rebuy_cutoff_level);
            rRow.firstChild.insertBefore(tag, rRow.firstChild.querySelector('.gd-sub'));
        }
        grid.appendChild(rRow);
    }
    if (SESSION && parseInt(SESSION.addon_allowed) && parseInt(p.bought_in)) {
        var aInc = parseInt(SESSION.addons_included) || 0;
        var aShared = parseInt(SESSION.addons_share_rebuys) === 1 && parseInt(SESSION.rebuys_included);
        grid.appendChild(sheetRow('Add-ons', aShared ? 'free unless they used the free rebuy, then ' + gdMoney(SESSION.addon_amount)
                                             : (aInc ? 'first ' + aInc + ' free, then ' : '') + gdMoney(SESSION.addon_amount) + ' each',
            counter(parseInt(p.addons) || 0, 'gdAddon', 'gdAddon', pid)));
    }
    if (SESSION && parseInt(SESSION.bounty_amount) > 0 && parseInt(SESSION.bounty_optional) && parseInt(p.bought_in)) {
        var bBtn = document.createElement('button');
        bBtn.type = 'button'; bBtn.className = 'gd-sheet-btn';
        bBtn.textContent = parseInt(p.bounty_in) ? 'In ✓' : 'Not in';
        bBtn.dataset.act = 'gdBountyToggle'; bBtn.dataset.a1 = String(pid);
        grid.appendChild(sheetRow('🎯 Bounty side pot', gdMoney(SESSION.bounty_amount), bBtn));
    }
    if (SESSION && parseInt(SESSION.jackpot_amount) > 0 && parseInt(SESSION.jackpot_optional) && parseInt(p.bought_in)) {
        var jBtn = document.createElement('button');
        jBtn.type = 'button'; jBtn.className = 'gd-sheet-btn';
        jBtn.textContent = parseInt(p.jackpot_in) ? 'In ✓' : 'Not in';
        jBtn.dataset.act = 'gdJackpotToggle'; jBtn.dataset.a1 = String(pid);
        grid.appendChild(sheetRow('💎 Jackpot entry', gdMoney(SESSION.jackpot_amount), jBtn));
    }
    if (live && (parseInt(SESSION && SESSION.num_tables) || 1) > 1) {
        grid.appendChild(sheetBtn('Move to another table…', 'gdMoveTable', pid));
    }
    if (live && p.table_number) {
        grid.appendChild(sheetBtn('Unassign seat', 'gdUnassign', pid));
    }
    if (parseInt(p.eliminated)) {
        grid.appendChild(sheetBtn('Undo elimination', 'gdUndoElim', pid));
    }
    grid.appendChild(sheetBtn('Notes…', 'gdNotes', pid));
    grid.appendChild(sheetBtn('Money ledger', 'gdLedger', pid));
    if (parseInt(p.bought_in)) {
        grid.appendChild(sheetBtn('Undo buy-in', 'gdUndoBuyin', pid, true));
    }
    grid.appendChild(sheetBtn('Remove from game', 'gdRemove', pid, true));
}

/**
 * Cash-game sheet. No rebuy/add-on counters (a cash game counts dollars, not
 * entries), no bounty or jackpot side pots (the console gates both on
 * isTourney() for the same reason), and no "undo buy-in" — toggle_buyin would
 * clear the flag and leave cash_in standing, which is money the pool still
 * believes in. Correcting a wrong amount is what "Correct total in" is for.
 */
function renderCashSheet(grid, p, pid, live) {
    grid.appendChild(sheetBtn(cashIn(p) > 0 ? 'Add money…' : 'Buy in…', 'gdCashAdd', pid));
    grid.appendChild(sheetBtn('Correct total in…', 'gdCashSet', pid));
    if (cashedOut(p)) {
        grid.appendChild(sheetBtn('Undo cash-out', 'gdUndoCashout', pid));
    } else if (parseInt(p.bought_in)) {
        grid.appendChild(sheetBtn('Cash out…', 'gdCashOut', pid));
        grid.appendChild(sheetBtn('Bust out (' + gdMoney(0) + ')', 'gdBust', pid, true));
    }
    if (live && (parseInt(SESSION && SESSION.num_tables) || 1) > 1) {
        grid.appendChild(sheetBtn('Move to another table…', 'gdMoveTable', pid));
    }
    if (live && p.table_number) {
        grid.appendChild(sheetBtn('Unassign seat', 'gdUnassign', pid));
    }
    grid.appendChild(sheetBtn('Notes…', 'gdNotes', pid));
    grid.appendChild(sheetBtn('Money ledger', 'gdLedger', pid));
    grid.appendChild(sheetBtn('Remove from game', 'gdRemove', pid, true));
}

window.gdRebuy = function (pid, delta) {
    delta = parseInt(delta) || 1;
    var p = playerById(pid);
    if (p && delta > 0 && parseInt(p.eliminated)) { gdCloseSheet(); gdReenter(pid); return; }
    rebuyWithCutoff(pid, delta).then(function (j) {
        if (!j) { refreshSheet(); return; }     // declined at the cutoff
        if (j.reentered || j.reopened) {
            if (j.status) { GD.status = j.status; renderLifecycle(); }
            pollRoster(); pollClock();
        } else {
            mergePlayer(j.player); takePool(j.pool);
        }
        refreshSheet();
    }).catch(gdErr);
};
window.gdAddon = function (pid, delta) {
    gdAction('update_addons', { player_id: pid, delta: parseInt(delta) || 1 }).then(function (j) {
        mergePlayer(j.player); takePool(j.pool);
        refreshSheet();
    }).catch(gdErr);
};

/* ── The break add-on, in bulk ──────────────────────────────────────────
 * One tap gives every player still in their add-on (one each: anyone who
 * already has one is skipped, so a second tap never doubles up). The button
 * sits above the roster whenever there is someone to give one to. */
function addonEligible() {
    var r = { eligible: [], taken: [] };
    (PLAYERS || []).forEach(function (p) {
        if (parseInt(p.removed) || (p.approval_status || 'approved') === 'pending' || !playerIn(p)) return;
        if ((parseInt(p.addons) || 0) > 0) r.taken.push(p); else r.eligible.push(p);
    });
    return r;
}
var escHtmlAny = function (s) { return gdEsc(s); };
// Rebuy OR add-on: a player's next add-on is free while the buy-in's allowance
// lasts (pk_addon_allowance on the server; rebuys use it first).
function addonFreeFor(p) {
    var shared = parseInt(SESSION.addons_share_rebuys) === 1;
    var n = shared ? Math.max(0, (parseInt(SESSION.rebuys_included) || 0) - (parseInt(p.rebuys) || 0)) : (parseInt(SESSION.addons_included) || 0);
    return (parseInt(p.addons) || 0) < n;
}
// The confirm's money line for a set of add-ons about to be recorded.
function addonCostLine(list, money) {
    var free = list.filter(addonFreeFor), paid = list.filter(function (p) { return !addonFreeFor(p); });
    var each = money(parseInt(SESSION.addon_amount)) + ' each';
    if (!paid.length) return 'All free with the buy-in; nothing to collect.';
    if (!free.length) return each + '.';
    var shown = paid.slice(0, 3).map(function (p) { return escHtmlAny(gdNameT(p)); });
    var names = paid.length > 3 ? shown.join(', ') + ' and ' + (paid.length - 3) + ' more' : (shown.length > 1 ? shown.slice(0, -1).join(', ') + ' and ' + shown[shown.length - 1] : shown[0]);
    return 'Free for ' + free.length + ' (came with the buy-in). ' + names + ' used their free rebuy and pay ' + each + '.';
}
function renderBreakAddon() {
    var box = el('gdBreakAddon');
    if (!box) return;
    var n = (!isCash() && SESSION && parseInt(SESSION.addon_allowed) && GD.status !== 'finished') ? addonEligible().eligible.length : 0;
    box.textContent = '';
    if (!n) return;
    var b = document.createElement('button');
    b.type = 'button'; b.className = 'gd-break-addon';
    b.textContent = '+ Add-on for everyone still in (' + n + ')';
    b.dataset.act = 'gdBulkAddons';
    box.appendChild(b);
}
window.gdBulkAddons = function () {
    var e = addonEligible();
    var n = e.eligible.length;
    if (!n) { pkAlert(e.taken.length ? 'Everyone still in already has an add-on.' : 'Nobody is in the game.'); return; }
    var msg = 'Record an add-on for <b>' + n + '</b> player' + (n === 1 ? '' : 's') + ' still in?';
    if (e.taken.length) msg += '<br><br>' + e.taken.length + ' already ' + (e.taken.length === 1 ? 'has' : 'have') + ' one and ' + (e.taken.length === 1 ? 'is' : 'are') + ' skipped.';
    msg += '<br><br>' + addonCostLine(e.eligible, gdMoney);
    pkConfirm(msg, { title: 'Add-on', okLabel: 'Record' }).then(function (ok) {
        if (!ok) return;
        gdAction('bulk_addons', { session_id: GD.sessionId, player_ids: e.eligible.map(function (p) { return p.id; }).join(',') }).then(function (j) {
            takePlayers(j.players); takePool(j.pool);
            showSnack('Add-on recorded for ' + j.recorded + ' player' + (j.recorded === 1 ? '' : 's'), 'OK', null);
        }).catch(gdErr);
    });
};
window.gdBountyToggle = function (pid) {
    gdAction('toggle_bounty', { player_id: pid }).then(function (j) {
        mergePlayer(j.player); takePool(j.pool);
        refreshSheet();
    }).catch(gdErr);
};
window.gdJackpotToggle = function (pid) {
    gdAction('toggle_jackpot', { player_id: pid }).then(function (j) {
        mergePlayer(j.player); takePool(j.pool);
        refreshSheet();
    }).catch(gdErr);
};
window.gdNotes = function (pid) {
    var p = playerById(pid);
    gdCloseSheet();
    pkPrompt('Notes for ' + (p ? gdNameK(p) : ''), { 'default': (p && p.notes) || '', okLabel: 'Save' }).then(function (v) {
        if (v === null || v === undefined) return;
        gdAction('update_notes', { player_id: pid, notes: v }).then(function (j) {
            mergePlayer(j.player);
        }).catch(gdErr);
    });
};
window.gdLedger = function (pid) {
    var p = playerById(pid);
    gdCloseSheet();
    fetch('/checkin_dl.php?action=get_ledger&player_id=' + parseInt(pid), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (!j || !j.ok) { pkAlert(gdEsc((j && j.error) || 'Could not load the ledger')); return; }
            var rows = (j.ledger || []).map(function (e) {
                var line = (e.time || '') + ' · ' + (e.detail || e.event_type || '');
                if (e.voided) line = '(cleared) ' + line;
                return gdEsc(line);
            });
            pkAlert(rows.length ? rows.join('<br>') : 'No money entries yet.',
                    { title: gdEsc((p ? gdNameT(p) : '') + ' — ledger') });
        })
        .catch(function () { gdNoteFail(); pkAlert('Could not load the ledger'); });
};
window.gdRemove = function (pid) {
    var p = playerById(pid);
    gdCloseSheet();
    pkConfirm('Remove <b>' + (p ? gdNameK(p) : '') + '</b> from the game and the invite list?',
              { okLabel: 'Remove', danger: true }).then(function (ok) {
        if (!ok) return;
        gdAction('remove_player', { player_id: pid }).then(function (j) {
            // Response is {pool} only — delete the row ourselves.
            var i = PLAYERS.findIndex(function (x) { return parseInt(x.id) === parseInt(pid); });
            if (i >= 0) PLAYERS.splice(i, 1);
            var els = rowEls.get(parseInt(pid));
            if (els) { els.root.remove(); rowEls.delete(parseInt(pid)); }
            takePool(j.pool);
            renderPending(); renderRoster();
        }).catch(gdErr);
    });
};

/* ── Add walk-in ───────────────────────────────────────────────────────── */

window.gdAddWalkin = function () {
    pkPrompt('Walk-in’s name', { okLabel: 'Add' }).then(function (name) {
        name = String(name || '').trim();
        if (!name) return;
        gdAction('add_walkin', { session_id: GD.sessionId, name: name }).then(function (j) {
            takePlayers(j.players); takePool(j.pool);
            // A fresh walk-in is not bought in, so 3 of the 4 views hide them —
            // an add that shows nothing reads as a failure and gets retried.
            var els = rowEls.get(parseInt(j.player_id));
            if (!els) { gdSetView('all'); els = rowEls.get(parseInt(j.player_id)); }
            if (els) {
                els.root.scrollIntoView({ block: 'center', behavior: gdScrollBehavior() });
                els.root.classList.remove('gd-flash');
                void els.root.offsetWidth;           // restart the animation
                els.root.classList.add('gd-flash');
            }
        }).catch(gdErr);
    });
};

/* Read-only state accessor for the QA suites — the app state is deliberately
 * closure-scoped, and the tests must not be able to mutate it by accident. */
window.gdDebug = function () {
    return { players: PLAYERS, pool: POOL, session: SESSION, view: VIEW,
             timer: T, csrf: GD.csrf, tickets: TICKETS,
             gameType: GD.gameType, sheet: { mode: SHEET_MODE, pid: SHEET_PID } };
};

/* ── Boot ──────────────────────────────────────────────────────────────── */

document.querySelectorAll('#gdViewSeg button').forEach(function (b) {
    b.classList.toggle('active', b.dataset.view === VIEW);
});
renderLifecycle();
initWakeLock();
// Baseline the freshness clocks at boot: without this, a page whose very
// first poll never succeeds has base=0 and the stale banner can never speak.
lastClockOkAt = Date.now(); lastRosterOkAt = Date.now();
pollClock();
pollRoster();
scheduleClock();
scheduleRoster();
// Thumb positioning waits for the first roster paint (a hidden control
// measures zero); pk-seg's resize hook keeps it right afterwards.
requestAnimationFrame(function () {
    if (typeof positionSegThumb === 'function') positionSegThumb('gdViewSeg', false);
});

})();
