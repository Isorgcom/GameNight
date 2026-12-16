/**
 * Tournament Timer layout engine (renderer + built-in layouts).
 *
 * A layout is a JSON tree:
 *   node       := { row: [node…], …props } | { col: [node…], …props } | { cell: {…} }
 *   container  := weight (flex-grow), gap ("0.5vh"), pad, bg, align, border,
 *                 radius (border-radius), glow (frame halo, needs a border)
 *   cell       := text        string; may contain <elements> and newlines
 *                 size        font size as % of viewport height (scales anywhere)
 *                 fit         true = fill the box instead (clock cells)
 *                 color/bg/bold/pad/align/weight/border/opacity/spacing
 *                 radius      border-radius ("1.6vh"); clips the box image too
 *                 glow        true = a neon halo in the text's own colour, or a
 *                             colour string; a bordered cell glows along its
 *                             frame as well (see glowText / glowBox)
 *                 clockColors true = colour tracks warn/critical thresholds
 *                 when        visibility gate: a WHEN key or a condition object
 *                             {state,hasAnte,hasRebuys,round}; false = cell hidden
 *                 variants    [{ when, text?, color?, bg?, bold?, opacity?, glow? }] —
 *                             conditional emphasis, first match wins over base
 *                             (conditional per-cell styling). Structural props
 *                             (size/align/weight) stay base-only.
 *                 scroll      'up' | 'left': the content moves. up rolls like film
 *                             credits, and ONLY when the content is taller than
 *                             the box; left is a ticker that always moves.
 *                 scrollSpeed 'slow' | 'normal' | 'fast' (em per second, so the
 *                             pace survives capCell's shrink); scrollPhase 0..1
 *                             starts the loop part-way (0.5 = a second panel
 *                             shows the other half). Ignored on fit cells and on
 *                             image/QR/chips/seats/video cells.
 *                 payouts     true = the payout table (place, dotted leader,
 *                             reward per row), drawn as DOM like chips;
 *                             payoutsRemaining true = only places still to be won.
 *                 players     true = the players list (photo, name, finishing
 *                             place per row), drawn as DOM like payouts: the
 *                             field first, then the knocked-out by place.
 *                             playersPhoto / playersName / playersPlace false
 *                             hides that column (absent = shown); playersLayout
 *                             'grid' draws cards instead of rows; playersWho
 *                             'in' = no place yet, 'out' = placed (winner included).
 *
 * A condition (in `when` or a variant) is a WHEN key string, or an object whose
 * clauses AND together: state (running|paused|on_break|pre_game|game_over),
 * hasAnte, hasRebuys, round (">3","even","all",…).
 *
 * A screen may also carry `cycle` (seconds): when the first matching screen
 * has one, the display rotates through every matching screen that also has
 * one, each shown for its own duration. Screens without `cycle` keep the
 * first-match-wins rule, so a Break screen ordered first still takes over.
 *
 * A layout may carry `styles` — a name → {visual props} map. A cell opts in
 * with style:"name" and inherits size/fit/color/bg/bold/pad/align/opacity/
 * spacing/font/glow/radius from it; the cell's own props win over the shared ones. Text,
 * when, variants and images never come from a shared style.
 *
 * The tree renders to nested flexbox, so nothing can overlap or leave the
 * screen — the property the absolutely-positioned theme model could not give.
 * Cell text is authored data: every string lands via textContent, elements become
 * <span data-el>, and nothing is ever innerHTML'd. Keep it that way; the
 * editor phase will feed user input straight through this path.
 *
 * Four built-in layouts ship as starting points: Classic (three-column),
 * Black & Green (banded), Minimalist, and Two Column.
 */
(function () {
'use strict';

/* ── Built-in layouts ─────────────────────────────────────────────────── */

/* What a display shows when nothing has chosen for it: no ?layout=, no layout
 * bound to the game, and nothing remembered on this device. Named once so the
 * three fallback sites cannot drift apart. Changing it only affects displays
 * that never made a choice — a bound game and a device that has picked before
 * both keep what they have. */
var DEFAULT_LAYOUT = 'showcase';

var LAYOUTS = {

    classic: {
        name: 'Classic',
        bg: { color: '#1d4ed8', gradient: ['#1e40af', '#2563eb'] },
        root: { col: [
            { cell: { text: '<eventName>', size: 4.6, bold: true, color: '#1e3a8a', bg: '#f8fafc', pad: '0.6vh 1vw' } },
            { cell: { text: '<buyinLine>', size: 2.0, color: '#dbeafe', pad: '0.4vh 0' } },
            { row: [
                { col: [
                    { cell: { text: 'Round\n<level>',      size: 2.4, color: '#fff' } },
                    { cell: { text: 'Entries\n<entries>',  size: 2.4, color: '#fff' } },
                    { cell: { text: 'Players In\n<players>', size: 2.4, color: '#fff' } },
                    { cell: { text: 'Rebuys\n<rebuys>',    size: 2.4, color: '#fff', when: 'has_rebuys' } },
                    { cell: { text: 'Chip Count\n<chipCount>', size: 2.4, color: '#fff' } },
                    { cell: { text: 'Avg Stack\n<avgStack>',   size: 2.4, color: '#fff' } },
                    { cell: { text: 'Total Pot\n<pot>',    size: 2.4, color: '#fff' } }
                ], weight: 1, gap: '0.3vh', pad: '1vh 0.5vw', justify: 'center' },
                { col: [
                    { cell: { text: '<clock>', fit: true, bold: true, color: '#fff', clockColors: true, variants: [
                        { when: 'game_over', text: 'GAME OVER', color: '#ef4444' },
                        { when: 'on_break',  color: '#fbbf24' }
                    ] }, weight: 5 },
                    { cell: { text: '<gameName>', size: 3.0, color: '#dbeafe' }, weight: 1 },
                    { cell: { text: 'Blinds\n<blinds>', size: 4.2, bold: true, color: '#fff' }, weight: 2 },
                    { cell: { text: 'Ante: <ante>', size: 2.6, color: '#dbeafe', when: 'has_ante' }, weight: 1 }
                ], weight: 3 },
                { col: [
                    { cell: { text: 'Current Time\n<currentTime>', size: 2.4, color: '#fff' } },
                    { cell: { text: 'Elapsed Time\n<elapsedTime>', size: 2.4, color: '#fff' } },
                    { cell: { text: 'Next Break\n<nextBreak>',     size: 2.4, color: '#fff' } }
                ], weight: 1, gap: '0.5vh', pad: '1vh 0.5vw', justify: 'center' }
            ], weight: 1 },
            { cell: { text: 'Next Round: <nextBlinds>', size: 2.4, color: '#bfdbfe', bg: 'rgba(15,23,42,0.35)', pad: '0.8vh 0' } },
            { cell: { text: '<prizes>', size: 2.2, color: '#fff', bg: 'rgba(15,23,42,0.45)', pad: '0.8vh 1vw' } }
        ] }
    },

    black_green: {
        name: 'Black & Green',
        bg: { color: '#000' },
        root: { col: [
            { cell: { text: '<eventName>', size: 4.4, bold: true, color: '#22c55e', pad: '0.8vh 0' } },
            { cell: { text: 'Round: <level>      Next Break: <nextBreak>      Players Remaining: <players>',
                      size: 2.2, bold: true, color: '#000', bg: '#16a34a', pad: '0.7vh 1vw' } },
            { col: [
                { cell: { text: '<clock>', fit: true, bold: true, color: '#fff', clockColors: true }, weight: 4 },
                { cell: { text: '<gameName>', size: 2.8, color: '#e2e8f0' }, weight: 1 },
                { cell: { text: 'Blinds: <blinds>', size: 4.0, bold: true, color: '#22c55e' }, weight: 1.4 },
                { cell: { text: 'Ante: <ante>', size: 2.4, color: '#86efac', when: 'has_ante' }, weight: 0.8 },
                { cell: { text: 'Next Round: <nextGameName>\nNext Blinds: <nextBlinds>', size: 2.2, color: '#94a3b8' }, weight: 1.2 }
            ], weight: 1, pad: '1vh 0' },
            { cell: { text: '# Entries: <entries>   # Chips: <chipCount>   Prize Pool: <pot>   # Rebuys: <rebuys>',
                      size: 2.2, bold: true, color: '#000', bg: '#16a34a', pad: '0.7vh 1vw' } }
        ] }
    },

    minimalist: {
        name: 'Minimalist',
        bg: { color: '#000' },
        root: { col: [
            { cell: { text: '<clock>', fit: true, bold: true, color: '#fff', clockColors: true }, weight: 3 },
            { row: [
                { cell: { text: 'Small Blind\n<smallBlind>', size: 3.4, color: '#cbd5e1' }, weight: 1 },
                { cell: { text: 'Big Blind\n<bigBlind>',     size: 3.4, color: '#cbd5e1' }, weight: 1 }
            ], weight: 1 },
            { cell: { text: 'Ante\n<ante>', size: 3.0, color: '#94a3b8', when: 'has_ante' }, weight: 0.8 }
        ], pad: '2vh 2vw' }
    },

    two_column: {
        name: 'Two Column',
        bg: { color: '#065f46', gradient: ['#064e3b', '#059669'] },
        root: { col: [
            { cell: { text: '<eventName>', size: 4.2, bold: true, color: '#064e3b', bg: '#f0fdf4', pad: '0.6vh 1vw' } },
            { row: [
                { col: [
                    { cell: { text: 'Next Break: <nextBreak>',   size: 2.1, color: '#0f172a', align: 'left' } },
                    { cell: { text: 'Elapsed Time: <elapsedTime>', size: 2.1, color: '#0f172a', align: 'left' } },
                    { cell: { text: 'Current Time: <currentTime>', size: 2.1, color: '#0f172a', align: 'left' } },
                    { cell: { text: 'Round: <level>',            size: 2.1, color: '#0f172a', align: 'left' } },
                    { cell: { text: 'Entries: <entries>',        size: 2.1, color: '#0f172a', align: 'left' } },
                    { cell: { text: 'Players In: <players>',     size: 2.1, color: '#0f172a', align: 'left' } },
                    { cell: { text: 'Chip Count: <chipCount>',   size: 2.1, color: '#0f172a', align: 'left' } },
                    { cell: { text: 'Avg Stack: <avgStack>',     size: 2.1, color: '#0f172a', align: 'left' } },
                    { cell: { text: 'Total Pot: <pot>',          size: 2.1, color: '#0f172a', align: 'left' } },
                    { cell: { text: '<prizeList>', size: 1.9, color: '#334155', align: 'left' }, weight: 1 }
                ], weight: 1, bg: '#f8fafc', pad: '1vh 1vw', gap: '0.2vh' },
                { col: [
                    { cell: { text: '<clock>', fit: true, bold: true, color: '#fff', clockColors: true }, weight: 3 },
                    { cell: { text: '<gameName>', size: 2.6, color: '#d1fae5' }, weight: 0.8 },
                    { cell: { text: 'Blinds\n<blinds>', size: 4.0, bold: true, color: '#fff' }, weight: 1.6 },
                    { cell: { text: 'Next Round: <nextGameName>\nNext Blinds: <nextBlinds>', size: 2.1, color: '#a7f3d0' }, weight: 1 }
                ], weight: 2.2 }
            ], weight: 1 }
        ] }
    }
};

/* ── Live state, normalised for elements ────────────────────────────────── */

var S = {
    eventName: TB_EVENT_TITLE || 'Tournament Timer',
    level: 1, remaining: 900, running: false, isBreak: false, gameOver: false,
    fetchedAt: Date.now(),
    synced: false,          // first poll always takes the server's word
    // Exactly one of these is non-null once the server has answered: an epoch
    // ms deadline while running, a frozen millisecond count while paused.
    anchorEndsAt: null,
    anchorRemainingMs: null,
    levels: [], sb: 0, bb: 0, ante: 0, nsb: null, nbb: null, nante: null, nextIsBreak: false,
    players: '-', entries: '-', rebuys: 0, pot: '-', chipCount: '-', avgStack: '-',
    stillNum: 0, totalNum: 0, chipsNum: 0,
    buyIns: 0, addOns: 0, elimNum: 0, cashedNum: 0,
    lastElim: '', lastElimPlace: 0,   // most recent knockout: name + finishing place
    seatPlayers: [],        // still-in players with seats, for the seat map (place set only on the winner)
    outPlayers: [],         // knocked-out players with their finishing place, for the players list
    bountyPool: 0, jackpotPool: 0,
    game: null,             // fees, chips per buy-in, table plan, start time
    // prizeRows is the source ({place, label, reward}); prizes (the joined
    // "1st: $525" strings the text elements read) is DERIVED in refreshDerived().
    prizes: [], prizeRows: [], warnSecs: 60,
    sample: !TB_SESSION_ID
};

if (S.sample) {
    S.eventName = 'Saturday Night Poker';
    S.level = 5; S.remaining = 754; S.running = true;
    S.levels = [
        { level_number: 5, small_blind: 75,  big_blind: 150, ante: 0,  duration_minutes: 20, is_break: 0 },
        { level_number: 6, small_blind: 100, big_blind: 200, ante: 25, duration_minutes: 20, is_break: 0 },
        { level_number: 7, small_blind: 0,   big_blind: 0,   ante: 0,  duration_minutes: 10, is_break: 1 },
        { level_number: 8, small_blind: 150, big_blind: 300, ante: 50, duration_minutes: 20, is_break: 0 }
    ];
    S.players = '12/18'; S.entries = 18; S.rebuys = 3; S.pot = '$1,050';
    S.buyIns = 18; S.addOns = 4; S.elimNum = 6; S.cashedNum = 2;
    S.lastElim = 'Danny R.'; S.lastElimPlace = 13;
    S.bountyPool = 9000; S.jackpotPool = 3600;
    S.game = { buyin: 2500, rebuy: 2500, addon: 1000, start_chips: 5000, addon_chips: 5000,
               tables: 2, seats: 9, start_date: '2026-08-15', start_time: '19:00' };
    // Two of them walk-ins with no account, so the preview shows the initials
    // fallback the way a real game would.
    S.seatPlayers = [
        { name: 'Bryce',   table: 1, seat: 1, avatar: null },
        { name: 'Maria',   table: 1, seat: 2, avatar: null },
        { name: 'Deuce',   table: 1, seat: 3, avatar: null },
        { name: 'Kat',     table: 1, seat: 4, avatar: null },
        { name: 'Hollis',  table: 1, seat: 5, avatar: null },
        { name: 'Ana',     table: 1, seat: 6, avatar: null },
        { name: 'Jimmy',   table: 1, seat: 7, avatar: null },
        { name: 'Pistol',  table: 1, seat: 8, avatar: null },
        { name: 'June',    table: 1, seat: 9, avatar: null },
        // Three more at a second table, so the field is the 12 the counts
        // say and the players list shows all of them. The seat map still
        // draws table 1, the busiest, as before.
        { name: 'Marco',   table: 2, seat: 1, avatar: null },
        { name: 'Lena',    table: 2, seat: 2, avatar: null },
        { name: 'Teddy',   table: 2, seat: 3, avatar: null }
    ];
    // The six knockouts so far (18 entered, 12 left), best finisher first;
    // Danny R. in 13th is the <lastEliminated> sample above.
    S.outPlayers = [
        { name: 'Danny R.', place: 13, avatar: null },
        { name: 'Priya',    place: 14, avatar: null },
        { name: 'Walt',     place: 15, avatar: null },
        { name: 'Shauna',   place: 16, avatar: null },
        { name: 'Gus',      place: 17, avatar: null },
        { name: 'Kenji',    place: 18, avatar: null }
    ];
    S.chipCount = '67,500'; S.avgStack = '5,625';
    S.stillNum = 12; S.totalNum = 18; S.chipsNum = 67500;
    // Six places (summing to the sample pot) rather than three: enough rows to
    // overflow a modest side panel, so a scrolling payout table actually
    // scrolls in the editor preview.
    S.prizeRows = [420, 252, 158, 95, 73, 52].map(function (usd, i) {
        return { place: i + 1, label: ordinal(i + 1), reward: '$' + usd.toLocaleString('en-US') };
    });
    S.chips = [{ v: 25, c: '#ffffff' }, { v: 100, c: '#ef4444' }, { v: 500, c: '#22c55e' },
               { v: 1000, c: '#2563eb' }, { v: 5000, c: '#0f172a' }];
}

/* The Default Layout: what an unconfigured display shows (DEFAULT_LAYOUT), the
 * feature tour, and the layout to copy when starting a design.
 * Three screens demonstrate the engine's three switching ideas at once — a
 * catch-all Main, a state-conditioned Break that takes over on its own, and a
 * device-conditioned Phone view for whoever scans the QR. Along the way it uses
 * a share QR, per-cell conditions (the ante line only exists in an ante round),
 * a paused-clock variant, and a one-minute warning before the blinds move.
 *
 * The Phone screen is listed FIRST on purpose: screens are scanned in order and
 * the first match wins, so a phone keeps its simple view even during a break,
 * and the break is announced there by a conditional cell instead. Deliberately
 * no chip legend and no seat map: both render nothing until a host has entered
 * a chip set or seated players, and a showcase that looks broken on a fresh
 * install is worse than one that shows less. */
LAYOUTS.showcase = {
    // Display name only. The KEY stays `showcase`: it is what
    // timer_state.layout_builtin stores for a game bound to this layout, so
    // renaming it would orphan every existing binding.
    name: 'Default Layout',
    screens: [
        {
            name: 'Phone',
            when: 'mobile',
            bg: { color: '#0b1220', gradient: ['#0b1220', '#111827'] },
            root: { col: [
                // No weights anywhere, and the column centres itself. A weight
                // is flex-grow: weight the cells and they stretch, each
                // centring its text inside a tall box, which reads as dead
                // bands rather than bigger type. Sized cells plus `justify:
                // center` keep the stack together in the middle of the phone.
                // Sizes are % of viewport height and deliberately large; a
                // cell that outgrows its width is capped down automatically.
                { cell: { text: 'ON BREAK', size: 5, bold: true, color: '#fbbf24', when: 'on_break' } },
                { cell: { text: '<clock>', size: 16, bold: true, color: '#f8fafc', clockColors: true,
                          variants: [{ when: 'paused', color: '#f87171' }] } },
                { cell: { text: '<blinds.now>', size: 8, bold: true, color: '#fbbf24' } },
                { cell: { text: 'Ante <blinds.ante>', size: 4, color: '#94a3b8', when: 'hasAnte' } },
                { cell: { text: 'Next: <blinds.next>', size: 4, color: '#f8fafc' } },
                { cell: { text: 'Round <round.num>  ·  <players.left> of <players.total> left',
                          size: 3, color: '#94a3b8' } }
            ], pad: '3vh 4vw', gap: '2vh', justify: 'center' }
        },
        {
            name: 'Break',
            when: 'on_break',
            bg: { color: '#0b1220', gradient: ['#0b1220', '#111827'] },
            root: { col: [
                { cell: { text: 'ON BREAK', size: 7, bold: true, color: '#fbbf24' }, weight: 2 },
                { cell: { text: '<clock>', fit: true, bold: true, color: '#34d399' }, weight: 4 },
                { cell: { text: 'Back with <blinds.next>', size: 3.2, color: '#f8fafc' }, weight: 1 },
                { row: [
                    { cell: { text: '·', size: 2, opacity: 0 }, weight: 1 },
                    { col: [
                        { cell: { text: '', size: 2, qr: 'display' }, weight: 3 },
                        { cell: { text: 'Scan to watch on your phone', size: 1.8, color: '#94a3b8' }, weight: 0.7 }
                    ], weight: 1.1, gap: '0.3vh' },
                    { cell: { text: '·', size: 2, opacity: 0 }, weight: 1 }
                ], weight: 3.4, gap: '1vw' },
                { cell: { text: '<event.name>', size: 2.2, color: '#94a3b8' }, weight: 0.8 }
            ], pad: '2vh 1.6vw', gap: '1vh' }
        },
        {
            name: 'Main',
            bg: { color: '#0b1220', gradient: ['#0b1220', '#111827'] },
            root: { col: [
                { row: [
                    { col: [
                        { cell: { text: '<event.name>', size: 3, bold: true, color: '#f8fafc', align: 'left' }, weight: 1 },
                        { cell: { text: '<game.name>', size: 2.1, color: '#94a3b8', align: 'left' }, weight: 0.8 },
                        { cell: { text: 'Round <round.num> of <round.total>', size: 2.1, color: '#94a3b8', align: 'left' }, weight: 0.8 }
                    ], weight: 2.6, gap: '0.4vh', justify: 'center' },
                    { cell: { text: '<clock>', fit: true, bold: true, color: '#f8fafc', clockColors: true,
                              variants: [
                                  { when: 'paused',    color: '#f87171' },
                                  { when: 'game_over', text: 'GAME OVER', color: '#ef4444' }
                              ] }, weight: 5 },
                    { col: [
                        { cell: { text: '', size: 2, qr: 'display' }, weight: 3 },
                        { cell: { text: 'Scan to watch', size: 1.7, color: '#94a3b8' }, weight: 0.8 }
                    ], weight: 2, gap: '0.3vh' }
                ], weight: 28, gap: '1vw' },
                // Blinds over next level, not beside it: stacked, the current
                // blinds get the full width of the board and the next level
                // reads as a footnote to them instead of a rival panel.
                { col: [
                    { col: [
                        { cell: { text: 'BLINDS', size: 2.4, bold: true, color: '#fbbf24' }, weight: 0.8 },
                        { cell: { text: '<blinds.now>', size: 13, bold: true, color: '#f8fafc' }, weight: 3.4 },
                        { cell: { text: 'Ante <blinds.ante>', size: 3, color: '#fcd34d', when: 'hasAnte' }, weight: 0.8 }
                    ], weight: 3, bg: 'rgba(251,191,36,0.12)', border: '3px solid rgba(251,191,36,0.65)',
                       pad: '1.2vh 1vw', gap: '0.2vh' },
                    { row: [
                        { col: [
                            { cell: { text: 'NEXT LEVEL', size: 1.9, bold: true, color: '#94a3b8' }, weight: 0.8 },
                            { cell: { text: '<blinds.next>', size: 4, bold: true, color: '#f8fafc' }, weight: 1 }
                        ], weight: 1, gap: '0.2vh' },
                        { col: [
                            { cell: { text: 'NEXT BREAK', size: 1.9, bold: true, color: '#94a3b8' }, weight: 0.8 },
                            { cell: { text: '<time.nextBreak>', size: 4, bold: true, color: '#f8fafc' }, weight: 1 }
                        ], weight: 1, gap: '0.2vh' }
                    ], weight: 1.15, bg: 'rgba(255,255,255,0.05)', border: '2px solid rgba(148,163,184,0.35)',
                       pad: '0.9vh 1vw', gap: '1vw' }
                ], weight: 46, gap: '1vh' },
                { row: [
                    { col: [
                        { cell: { text: 'PLAYERS', size: 1.9, bold: true, color: '#94a3b8' }, weight: 0.8 },
                        { cell: { text: '<players.left> of <players.total>', size: 3.1, bold: true, color: '#f8fafc' }, weight: 1 }
                    ], weight: 1, gap: '0.2vh' },
                    { col: [
                        { cell: { text: 'AVG STACK', size: 1.9, bold: true, color: '#94a3b8' }, weight: 0.8 },
                        { cell: { text: '<chips.avg>  (<chips.avgBB>)', size: 3.1, bold: true, color: '#f8fafc' }, weight: 1 }
                    ], weight: 1, gap: '0.2vh' },
                    { col: [
                        { cell: { text: 'ENTRIES', size: 1.9, bold: true, color: '#94a3b8' }, weight: 0.8 },
                        { cell: { text: '<players.entries>', size: 3.1, bold: true, color: '#f8fafc' }, weight: 1 }
                    ], weight: 1, gap: '0.2vh' },
                    { col: [
                        { cell: { text: 'PRIZE POOL', size: 1.9, bold: true, color: '#94a3b8' }, weight: 0.8 },
                        { cell: { text: '<money.pot>', size: 3.1, bold: true, color: '#34d399' }, weight: 1 }
                    ], weight: 1, gap: '0.2vh' }
                ], weight: 22, gap: '0.8vw', bg: 'rgba(255,255,255,0.04)', pad: '1vh 1vw' },
                { cell: { text: '<prizes.line>', size: 2, color: '#94a3b8' }, weight: 8 }
            ], pad: '2vh 1.6vw', gap: '1.2vh' }
        }
    ],
    triggers: [
        // The ask: one minute of warning before the blinds move.
        { when: 'clock.seconds <= 60 and running', do: [{ sound: 'preset:countdown' }, { flash: 'screen' }] },
        { when: 'levelChange', do: [{ sound: 'preset:chime' }, { announce: 'Blinds are now <blinds.now>' }] },
        { when: 'onBreak',  do: [{ sound: 'preset:gentle' }] },
        { when: 'gameOver', do: [{ sound: 'preset:casino' }], once: true }
    ]
};

/* PCF, cut the per-box way: the felt is the only full-screen image; every
 * plate is its own transparent PNG carried by its box (bgImage), so plates
 * move, resize and reflow WITH their boxes — no aspect lock, no registration,
 * no geometry constants to keep in step. Tabs and the "Chips:" label are baked
 * into their plates' pixels (flex boxes cannot overlap; a plate's own art
 * can). Art ships in www/img/timer_beta/ (why safeImageSrc/pk_lo_img allow
 * that prefix); regenerated by the pcf2 art builder in the session scratchpad.
 * Keeps the paused-red clock variant and a QR on every device. */
LAYOUTS.pcf = {"v": 1,"screens": [{"name": "Phone break","when": "mobile and onBreak","bg": {"image": "/img/timer_beta/pcf2-felt.jpg"},"root": {"col": [{"cell": {"text": "","size": 2,"bgImage": "/img/timer_beta/pcf2-logoplate.png","bgImageFit": "contain"},"weight": 1.6},{"cell": {"text": "<clock>","fit": true,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-clock-orange.png","pad": "1.5vh 4vw","variants": [{"when": "paused","text": "<clock>","color": "#ef4444"}]},"weight": 4.2},{"col": [{"cell": {"text": "BREAK","size": 7,"color": "#ffffff","bold": true},"weight": 2},{"cell": {"text": "Next up: <nextBlinds>","size": 2.6,"color": "#ffffff","bold": true},"weight": 1}],"weight": 4,"bgImage": "/img/timer_beta/pcf2-breakpanel.png","pad": "5vh 2vw 1.5vh"},{"col": [{"cell": {"text": "Round: <level>","size": 2.2,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "<playersLeft> of <playersTotal> Players","size": 2.2,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "Total Chips: <chipCount>","size": 2.2,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "Avg Stack: <avgStack>  (<avgStackBB>)","size": 2.2,"color": "#ffffff","bold": true},"weight": 1}],"weight": 3.6,"bgImage": "/img/timer_beta/pcf2-panel.png","pad": "2vh 2vw"}],"pad": "1.5vh 3vw","gap": "1vh"}},{"name": "Break","when": "on_break","bg": {"image": "/img/timer_beta/pcf2-felt.jpg"},"root": {"col": [{"row": [{"col": [{"cell": {"text": "","size": 2,"bgImage": "/img/timer_beta/pcf2-logoplate.png","bgImageFit": "contain"},"weight": 1.5},{"cell": {"text": "","size": 2,"qr": "display","pad": "0.6vh 0"},"weight": 1.35},{"cell": {"text": "·","size": 2,"opacity": 0},"weight": 0.15}],"weight": 3.2,"gap": "0.8vh"},{"cell": {"text": "<clock>","size": 15.5,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-clock-orange.png","pad": "1.5vh 2vw","variants": [{"when": "paused","text": "<clock>","color": "#ef4444"}]},"weight": 6.6},{"col": [{"cell": {"text": "·","size": 2,"opacity": 0},"weight": 1.15},{"cell": {"text": "<gameName>","size": 2,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-gameplate.png","pad": "1vh 0.8vw"},"weight": 1.15},{"cell": {"text": "·","size": 2,"opacity": 0},"weight": 0.6}],"weight": 2.4}],"weight": 29,"gap": "0.9vw"},{"row": [{"col": [{"cell": {"text": "Round: <level>","size": 3.1,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "<playersLeft> of <playersTotal> Players","size": 3.1,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "Total Chips: <chipCount>","size": 3.1,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "Avg Stack: <avgStack>  (<avgStackBB>)","size": 3.1,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "Next Break in: <nextBreak>","size": 3.1,"color": "#ffffff","bold": true},"weight": 1}],"weight": 4.7,"bgImage": "/img/timer_beta/pcf2-panel.png","pad": "2.5vh 1vw"},{"col": [{"cell": {"text": "BREAK","size": 9,"color": "#ffffff","bold": true},"weight": 2},{"cell": {"text": "Next up: <nextBlinds>","size": 3.4,"color": "#ffffff","bold": true},"weight": 1}],"weight": 5.3,"bgImage": "/img/timer_beta/pcf2-breakpanel.png","pad": "5vh 1vw 2vh"}],"weight": 50.5,"gap": "0.9vw"}],"pad": "2.2vh 1.6vw","gap": "1.6vh"}},{"name": "Phone","when": "mobile","bg": {"image": "/img/timer_beta/pcf2-felt.jpg"},"root": {"col": [{"cell": {"text": "","size": 2,"bgImage": "/img/timer_beta/pcf2-logoplate.png","bgImageFit": "contain"},"weight": 1.6},{"cell": {"text": "<clock>","fit": true,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-clock-dark.png","pad": "1.5vh 4vw","variants": [{"when": "paused","text": "<clock>","color": "#ef4444"}]},"weight": 4.2},{"cell": {"text": "<gameName>","size": 1.9,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-gameplate.png","pad": "0.8vh 2vw"},"weight": 1.1},{"cell": {"text": "<blinds>","size": 5,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-blinds.png","pad": "4vh 3vw 1vh"},"weight": 2.8},{"cell": {"text": "<nextBlinds>","size": 2.8,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-nextblinds.png","pad": "3.5vh 3vw 1vh"},"weight": 2.1},{"col": [{"cell": {"text": "Round: <level>","size": 2.2,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "<playersLeft> of <playersTotal> Players","size": 2.2,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "Total Chips: <chipCount>","size": 2.2,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "Avg Stack: <avgStack>  (<avgStackBB>)","size": 2.2,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "Next Break in: <nextBreak>","size": 2.2,"color": "#ffffff","bold": true},"weight": 1}],"weight": 4.2,"bgImage": "/img/timer_beta/pcf2-panel.png","pad": "2vh 2vw"},{"cell": {"text": "<prizes.line>","size": 1.8,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-bar-plain.png","pad": "0 3vw"},"weight": 1.4}],"pad": "1.5vh 3vw","gap": "1vh"}},{"name": "Final Table","when": "players.left <= 10 and players.left > 1","bg": {"image": "/img/timer_beta/pcf2-felt.jpg"},"root": {"col": [{"row": [{"col": [{"cell": {"text": "","size": 2,"bgImage": "/img/timer_beta/pcf2-logoplate.png","bgImageFit": "contain"},"weight": 1.5},{"cell": {"text": "","size": 2,"qr": "display","pad": "0.6vh 0"},"weight": 1.35},{"cell": {"text": "·","size": 2,"opacity": 0},"weight": 0.15}],"weight": 3.2,"gap": "0.8vh"},{"cell": {"text": "<clock>","size": 15.5,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-clock-dark.png","pad": "1.5vh 2vw","variants": [{"when": "paused","text": "<clock>","color": "#ef4444"}]},"weight": 6.6},{"col": [{"cell": {"text": "·","size": 2,"opacity": 0},"weight": 1.15},{"cell": {"text": "<gameName>","size": 2,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-gameplate.png","pad": "1vh 0.8vw"},"weight": 1.15},{"cell": {"text": "·","size": 2,"opacity": 0},"weight": 0.6}],"weight": 2.4}],"weight": 29,"gap": "0.9vw"},{"row": [{"cell": {"text": "FINAL TABLE","size": 4.2,"color": "#e8862a","bold": true},"weight": 1}],"weight": 8},{"row": [{"cell": {"text": "","size": 2.6,"color": "#ffffff","bold": true,"seats": true},"weight": 1}],"weight": 42.5}],"pad": "2.2vh 1.6vw","gap": "1.2vh"}},{"name": "Main","bg": {"image": "/img/timer_beta/pcf2-felt.jpg"},"root": {"col": [{"row": [{"col": [{"cell": {"text": "","size": 2,"bgImage": "/img/timer_beta/pcf2-logoplate.png","bgImageFit": "contain"},"weight": 1.5},{"cell": {"text": "","size": 2,"qr": "display","pad": "0.6vh 0"},"weight": 1.35},{"cell": {"text": "·","size": 2,"opacity": 0},"weight": 0.15}],"weight": 3.2,"gap": "0.8vh"},{"cell": {"text": "<clock>","size": 15.5,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-clock-dark.png","pad": "1.5vh 2vw","variants": [{"when": "paused","text": "<clock>","color": "#ef4444"}]},"weight": 6.6},{"col": [{"cell": {"text": "·","size": 2,"opacity": 0},"weight": 1.15},{"cell": {"text": "<gameName>","size": 2,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-gameplate.png","pad": "1vh 0.8vw"},"weight": 1.15},{"cell": {"text": "·","size": 2,"opacity": 0},"weight": 0.6}],"weight": 2.4}],"weight": 29,"gap": "0.9vw"},{"row": [{"col": [{"cell": {"text": "Round: <level>","size": 3.1,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "<playersLeft> of <playersTotal> Players","size": 3.1,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "Total Chips: <chipCount>","size": 3.1,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "Avg Stack: <avgStack>  (<avgStackBB>)","size": 3.1,"color": "#ffffff","bold": true},"weight": 1},{"cell": {"text": "Next Break in: <nextBreak>","size": 3.1,"color": "#ffffff","bold": true},"weight": 1}],"weight": 4.7,"bgImage": "/img/timer_beta/pcf2-panel.png","pad": "2.5vh 1vw"},{"col": [{"cell": {"text": "<blinds>","size": 7.5,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-blinds.png","pad": "5vh 2vw 1.5vh"},"weight": 2},{"cell": {"text": "<nextBlinds>","size": 4,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-nextblinds.png","pad": "4.5vh 1.5vw 1vh"},"weight": 1.45}],"weight": 5.3,"gap": "1.4vh"}],"weight": 42,"gap": "0.9vw"},{"row": [{"cell": {"text": "<prizes.line>","size": 2.8,"color": "#ffffff","bold": true,"bgImage": "/img/timer_beta/pcf2-bar-plain.png","pad": "0 3vw"},"weight": 1}],"weight": 8.5,"pad": "0 6vw"}],"pad": "2.2vh 1.6vw","gap": "1.6vh"}}],"triggers": [{"when": "levelChange","do": [{"sound": "preset:chime"}]},{"when": "clock.seconds <= 60 and running","do": [{"sound": "preset:tick"},{"flash": "screen"}]},{"when": "players.left <= 10 and players.left > 1","do": [{"sound": "preset:casino"},{"flash": "screen"}],"once": true}],"name": "PCF Poker Chip Forum"};

/* The default built-in leads every list of built-ins. Pickers iterate
 * Object.keys(LAYOUTS), which is insertion order, and this one is defined
 * after the compact built-ins because its definition is long — so put it
 * first here rather than hoisting a hundred lines. Re-assigning an existing
 * key does not move it, so the rest keep their order. */
/* Card Room: the classic green card-room board (modelled on the Bravo clock
 * every casino ran for twenty years). White grid lines on felt green, a yellow
 * brand row, the title band, and the three things that make it read as THAT
 * board: two "Remaining Places" panels that roll like credits (payout tables
 * with scroll:'up', the right one half a loop behind), the label/value
 * columns anchored to the top of their panels, and the welcome ticker along
 * the bottom. Courier for the payouts, bold sans for everything else. The
 * yellow bar under the clock stands in for Bravo's level-progress line. The
 * panels only roll once the paid places outgrow them, so a three-place home
 * game reads as a still list, exactly as the original does. */
LAYOUTS.cardroom = {
    name: 'Card Room',
    screens: [{
        name: 'Main',
        bg: { color: '#063b1d' },
        root: { col: [
            { cell: { text: 'TOURNAMENT CLOCK', size: 3.4, color: '#f5ea36', bg: '#020302', border: '1px solid rgba(255,255,255,.84)', pad: '0.6vh 0', spacing: '0.02em' }, weight: 0.9 },
            { cell: { text: '<event.name>', size: 4.4, bold: true, color: '#ffffff', bg: '#0b4a27', border: '1px solid rgba(255,255,255,.84)', pad: '0.5vh 1vw' }, weight: 1.0 },
            { row: [
                { col: [
                    { cell: { text: 'Remaining Places', size: 2.3, font: 'mono', bold: true, color: '#ffffff', pad: '0.4vh 0 0.1vh' } },
                    { cell: { text: '', payouts: true, payoutsRemaining: true, scroll: 'up', font: 'mono', size: 3.9, bold: true, color: '#ffffff', pad: '0.2vh 0.8vw 0.4vh' }, weight: 1 }
                ], weight: 1.3, border: '1px solid rgba(255,255,255,.84)' },
                { col: [
                    { cell: { text: '<round.orBreak>', size: 3.4, bold: true, color: '#ffffff', border: '1px solid rgba(255,255,255,.84)', pad: '0.3vh 0',
                              variants: [{ when: 'on_break', text: 'BREAK', color: '#f5ea36' }] }, weight: 0.3 },
                    { cell: { text: '<clock>', fit: true, bold: true, color: '#ffffff', clockColors: true, pad: '0.4vh 1.5vw',
                              variants: [{ when: 'game_over', text: 'GAME OVER', color: '#ff5a4f' }] }, weight: 1 },
                    // The level-progress line: a hairline of the accent colour. Its
                    // dot is the same colour as its background, so it reads as a bar
                    // while still counting as content (an empty cell hides itself).
                    { cell: { text: '·', size: 0.6, color: '#f5ea36', bg: '#f5ea36' }, weight: 0.035 }
                ], weight: 2.1, border: '1px solid rgba(255,255,255,.84)' },
                { col: [
                    { cell: { text: 'Remaining Places', size: 2.3, font: 'mono', bold: true, color: '#ffffff', pad: '0.4vh 0 0.1vh' } },
                    { cell: { text: '', payouts: true, payoutsRemaining: true, scroll: 'up', scrollPhase: 0.5, font: 'mono', size: 3.9, bold: true, color: '#ffffff', pad: '0.2vh 0.8vw 0.4vh' }, weight: 1 }
                ], weight: 1.3, border: '1px solid rgba(255,255,255,.84)' }
            ], weight: 4.0 },
            { row: [
                { col: [
                    // An unweighted row inside a top-justified column hugs the
                    // top of the panel; the two cells split it into a right-aligned
                    // label column and a left-aligned value column.
                    { col: [
                        { row: [
                            { cell: { text: 'Ante:\nSmall Blind:\nBig Blind:', size: 3.3, bold: true, color: '#ffffff', align: 'right', pad: '0.6vh 0.5vw 0 0' }, weight: 1.15 },
                            { cell: { text: '<blinds.ante>\n<blinds.small>\n<blinds.big>', size: 3.3, bold: true, color: '#ffffff', align: 'left', pad: '0.6vh 0 0 0.5vw',
                                      variants: [{ when: 'on_break', text: '-\n-\n-' }] }, weight: 0.85 }
                        ] }
                    ], weight: 3.6, justify: 'flex-start', border: '1px solid rgba(255,255,255,.84)' },
                    { row: [
                        { col: [
                            { cell: { text: 'Entrants', size: 2.4, bold: true, color: '#ffffff', border: '1px solid rgba(255,255,255,.84)', pad: '0.2vh 0' } },
                            { cell: { text: '<players.total>', size: 4.2, bold: true, color: '#ffffff' }, weight: 1 }
                        ], weight: 1, border: '1px solid rgba(255,255,255,.84)' },
                        { col: [
                            { cell: { text: 'Players Left', size: 2.4, bold: true, color: '#ffffff', border: '1px solid rgba(255,255,255,.84)', pad: '0.2vh 0' } },
                            { cell: { text: '<players.left>', size: 4.2, bold: true, color: '#ffffff' }, weight: 1 }
                        ], weight: 1, border: '1px solid rgba(255,255,255,.84)' }
                    ], weight: 1.4 }
                ], weight: 1 },
                { col: [
                    { row: [
                        { cell: { text: 'Prize Pool:\nNext Ante:\nNext Blinds:\nTotal Chips:\nAvg. Chips:\nNext Break:', size: 2.9, bold: true, color: '#ffffff', align: 'right', pad: '0.6vh 0.5vw 0 0' }, weight: 1 },
                        { cell: { text: '<money.pot>\n<blinds.nextAnte>\n<blinds.nextSmall> - <blinds.nextBig>\n<chips.total>\n<chips.avg>\n<time.nextBreak>', size: 2.9, bold: true, color: '#ffffff', align: 'left', pad: '0.6vh 0 0 0.5vw' }, weight: 1.1 }
                    ] },
                    // Where Bravo hangs its wall clock.
                    { cell: { text: '<time.now>', size: 2.6, bold: true, color: '#ffffff', align: 'right', pad: '0 1vw 0.6vh 0' } }
                ], weight: 1, justify: 'space-between', border: '1px solid rgba(255,255,255,.84)' }
            ], weight: 5.2 },
            { cell: { text: 'WELCOME TO THE GAME  -  GOOD LUCK!', size: 2.5, bold: true, color: '#f5ea36', bg: '#020302', scroll: 'left', border: '1px solid rgba(255,255,255,.84)', pad: '0.3vh 0' }, weight: 0.7 }
        ], pad: '1.2vh 1vw', gap: '0' }
    }]
};

LAYOUTS = Object.assign({ showcase: LAYOUTS.showcase }, LAYOUTS);


/* Kept in step with fmtChips() in timer.js: the literal
 * amount, grouped, never 2K. The fraction-digit branch matters now that blinds
 * can be money — this version had no options, so a .50 blind rendered as "0.5".
 * Number() first because get_state hands these back as strings, and String's
 * own toLocaleString ignores the options object entirely. */
function ordinal(n) {
    var v = n % 100;
    var suf = (v >= 11 && v <= 13) ? 'th' : ({ 1: 'st', 2: 'nd', 3: 'rd' })[n % 10] || 'th';
    return n + suf;
}
/* Short numbers: a layout with `numbers: 'short'` prints chip counts and
 * blinds as 1.6K, 51.1K, 460K, 1.5M (one decimal, trimmed; three digits and
 * up keep none). Whole numbers from a thousand up only; money keeps its
 * dollars (fmtMoney never comes here). Set per layout in renderLayoutObj. */
var NUM_SHORT = false;
function fmtShort(v) {
    var unit = Math.abs(v) >= 1e6 ? [1e6, 'M'] : [1e3, 'K'];
    var q = v / unit[0];
    return (Math.abs(q) >= 100 ? q.toFixed(0) : q.toFixed(1).replace(/\.0$/, '')) + unit[1];
}
// The server sends the chip total and the average already formatted
// ("67,500"); a short-numbers layout wants them short too, so a plain
// formatted number is read back and re-printed, and anything else passes.
function fmtPre(v) {
    var s = String(v);
    return (NUM_SHORT && /^[0-9][0-9,]*$/.test(s)) ? fmtChips(Number(s.replace(/,/g, ''))) : s;
}
function fmtChips(n) {
    if (n === null || n === undefined || n === '') return '-';
    var v = Number(n);
    if (!isFinite(v)) return '-';
    if (NUM_SHORT && v % 1 === 0 && Math.abs(v) >= 1000) return fmtShort(v);
    return (v % 1 === 0)
        ? v.toLocaleString('en-US')
        : v.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
function fmtClock(sec) {
    sec = Math.max(0, Math.floor(sec));
    var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
    var p = function (x) { return String(x).padStart(2, '0'); };
    return h > 0 ? h + ':' + p(m) + ':' + p(s) : p(m) + ':' + p(s);
}
/* This screen's estimate of the server's clock, in ms to add to Date.now().
 * Cristian's algorithm: the sample with the SMALLEST round trip is the most
 * trustworthy, because the uncertainty in it is bounded by that trip. Averaging
 * is worse — one slow response poisons the estimate for as long as it is in the
 * window. */
var clockSamples = [];      // {rtt, offset}, newest last, capped
var CLOCK_SAMPLE_WINDOW = 8;

function noteClockSample(serverNowMs, requestedAt, receivedAt) {
    if (!serverNowMs) return;
    var rtt = receivedAt - requestedAt;
    // The server's answer was true roughly half a round trip before it landed.
    var offset = (serverNowMs + rtt / 2) - receivedAt;
    clockSamples.push({ rtt: rtt, offset: offset });
    if (clockSamples.length > CLOCK_SAMPLE_WINDOW) clockSamples.shift();
}
/* Median of the three fastest round trips. A single best sample is still
 * hostage to one lucky-but-asymmetric trip (the reply took longer than the
 * request, or vice versa); the median of the three least-uncertain ones throws
 * that out. It matters beyond accuracy: two screens agree on the displayed
 * second only while their offset ESTIMATES agree, so shrinking the spread
 * between screens is what keeps a video wall in step. */
function clockOffset() {
    if (!clockSamples.length) return 0;
    var byRtt = clockSamples.slice().sort(function (a, b) { return a.rtt - b.rtt; });
    var take = byRtt.slice(0, Math.min(3, byRtt.length))
                    .map(function (x) { return x.offset; })
                    .sort(function (a, b) { return a - b; });
    return take[(take.length - 1) >> 1];
}
function serverNow() { return Date.now() + clockOffset(); }

/* Seconds left. Derived from the ANCHOR when the server sent one: ends_at is a
 * constant between commands, so every tick and every screen computes the same
 * value and the display cannot stutter. The old interpolate-from-last-poll path
 * is kept as a fallback for a server that does not send an anchor yet. */
function liveRemaining() {
    if (S.anchorEndsAt !== null) return (S.anchorEndsAt - serverNow()) / 1000;
    if (S.anchorRemainingMs !== null) return S.anchorRemainingMs / 1000;
    return S.running ? S.remaining - (Date.now() - S.fetchedAt) / 1000 : S.remaining;
}
function findLevel(n) {
    for (var i = 0; i < S.levels.length; i++) if ((S.levels[i].level_number | 0) === n) return S.levels[i];
    return null;
}
// Countdown to the start of the next break: what's left of this level plus the
// full length of every level between here and the first is_break row.
function nextBreakSecs() {
    if (S.isBreak) return 0;
    var secs = liveRemaining(), i, found = false;
    for (i = 0; i < S.levels.length; i++) {
        var lv = S.levels[i];
        if ((lv.level_number | 0) <= S.level) continue;
        if (lv.is_break | 0) { found = true; break; }
        secs += (lv.duration_minutes | 0) * 60;
    }
    return found ? secs : null;
}
// Play time so far: completed levels plus the used part of this one. Ignores
// pauses, which is the honest label for a blind-schedule elapsed figure.
function elapsedSecs() {
    var secs = 0;
    for (var i = 0; i < S.levels.length; i++) {
        var lv = S.levels[i];
        if ((lv.level_number | 0) < S.level) secs += (lv.duration_minutes | 0) * 60;
        else if ((lv.level_number | 0) === S.level) secs += (lv.duration_minutes | 0) * 60 - liveRemaining();
    }
    return Math.max(0, secs);
}

/* ── Element registry — add an element, get it everywhere ─────────────── */

var ELEMENTS = {
    eventName:    function () { return S.eventName; },
    level:        function () { return S.isBreak ? 'Break' : String(S.level); },
    clock:        function () { return fmtClock(liveRemaining()); },
    gameName:     function () { return S.isBreak ? 'BREAK' : "No Limit Texas Hold 'Em"; },
    nextGameName: function () { return S.nextIsBreak ? 'Break' : "No Limit Texas Hold 'Em"; },
    smallBlind:   function () { return S.noSchedule ? '—' : fmtChips(S.sb); },
    bigBlind:     function () { return S.noSchedule ? '—' : fmtChips(S.bb); },
    ante:         function () { return S.ante ? fmtChips(S.ante) : '-'; },
    blinds:       function () {
        if (S.noSchedule) return '—';
        return S.isBreak ? 'On Break' : fmtChips(S.sb) + ' / ' + fmtChips(S.bb);
    },
    nextBlinds:   function () {
        if (S.nsb === null) return '-';
        if (S.nextIsBreak) return 'Break';
        return fmtChips(S.nsb) + ' / ' + fmtChips(S.nbb) + (S.nante ? '  Ante ' + fmtChips(S.nante) : '');
    },
    players:      function () { return String(S.players); },
    entries:      function () { return String(S.entries); },
    rebuys:       function () { return String(S.rebuys); },
    pot:          function () { return String(S.pot); },
    chipCount:    function () { return fmtPre(S.chipCount); },
    avgStack:     function () { return fmtPre(S.avgStack); },
    buyinLine:    function () { return S.sample ? '$25.00 Buy-in  ·  $25.00 Rebuys' : ''; },
    currentTime:  function () {
        var d = new Date(), h = d.getHours(), m = String(d.getMinutes()).padStart(2, '0');
        var ap = h >= 12 ? 'pm' : 'am'; h = h % 12 || 12;
        return h + ':' + m + ' ' + ap;
    },
    elapsedTime:  function () { return fmtClock(elapsedSecs()); },
    nextBreak:    function () { var s = nextBreakSecs(); return s === null ? '-' : (S.isBreak ? 'now' : fmtClock(s)); },
    prizes:       function () { return S.prizes.length ? S.prizes.join('    ') : ''; },
    prizeList:    function () { return S.prizes.length ? 'Prizes\n' + S.prizes.join('\n') : ''; },
    // Same places, one per line, WITHOUT a heading — for a cell that already
    // writes its own label above them. prizeList would print a second "Prizes".
    prizesStacked: function () { return S.prizes.join('\n'); },
    playersLeft:  function () { return String(S.stillNum); },
    playersTotal: function () { return String(S.totalNum); },
    // Average stack in big blinds — the poker-meaningful health number a
    // a poker display shows. Falls back to '-' before chips are counted.
    avgStackBB:   function () {
        if (S.chipsNum > 0 && S.stillNum > 0 && S.bb > 0) return Math.round((S.chipsNum / S.stillNum) / S.bb) + ' BB';
        return '-';
    },
    // "Level 5" or "Break" — a single label that follows the break state, so a
    // layout needs one cell instead of a level cell plus a break variant.
    levelOrBreak: function () { return S.isBreak ? 'Break' : 'Level ' + S.level; },

    /* ── The next level's blinds, one part at a time ──────────────────────
     * <nextBlinds> gives the whole line, which is what most layouts want. A
     * design that puts each number in its own box drawn for it needs the parts
     * separately, and had no way to ask. */
    nextSmallBlind: function () { return S.nsb === null ? '-' : (S.nextIsBreak ? 'Break' : fmtChips(S.nsb)); },
    nextBigBlind:   function () { return S.nbb === null ? '-' : (S.nextIsBreak ? 'Break' : fmtChips(S.nbb)); },
    nextAnte:       function () { return S.nante ? fmtChips(S.nante) : '-'; },

    /* ── Counts ───────────────────────────────────────────────────────────
     * entries counts buy-ins INCLUDING rebuys; these are the separate figures
     * a host reads out at the table. */
    buyIns:      function () { return String(S.buyIns); },
    addOns:      function () { return String(S.addOns); },
    eliminated:  function () { return String(S.elimNum); },
    cashedOut:   function () { return String(S.cashedNum); },
    // The most recent knockout — pair with the playerEliminated trigger:
    // announce "Out: <lastEliminated>" speaks the actual name.
    lastEliminated:      function () { return S.lastElim || '-'; },
    lastEliminatedPlace: function () { return S.lastElimPlace > 0 ? ordinal(S.lastElimPlace) : '-'; },

    /* ── Money ────────────────────────────────────────────────────────────
     * Stored in cents everywhere, shown as whole currency here. prizePool is
     * the same figure as <pot>, named the way a screen labels it. */
    prizePool:   function () { return S.pot; },
    bountyPool:  function () { return money(S.bountyPool); },
    jackpotPool: function () { return money(S.jackpotPool); },
    buyInFee:    function () { return S.game ? money(S.game.buyin) : '-'; },
    rebuyFee:    function () { return S.game ? money(S.game.rebuy) : '-'; },
    addOnFee:    function () { return S.game ? money(S.game.addon) : '-'; },

    /* ── Setup ────────────────────────────────────────────────────────────
     * What a player asks before the cards are out: what does a buy-in get me,
     * where am I sitting, when does it start. */
    startChips:  function () { return S.game ? fmtChips(S.game.start_chips) : '-'; },
    addOnChips:  function () { return S.game ? fmtChips(S.game.addon_chips) : '-'; },
    tables:      function () { return S.game ? String(S.game.tables) : '-'; },
    seats:       function () { return S.game ? String(S.game.seats) : '-'; },
    startTime:   function () {
        if (!S.game || !S.game.start_time) return '-';
        var t = String(S.game.start_time).split(':');
        var h = parseInt(t[0], 10); if (isNaN(h)) return '-';
        var ap = h >= 12 ? 'pm' : 'am'; h = h % 12 || 12;
        return h + ':' + (t[1] || '00') + ' ' + ap;
    },

    /* ── Rounds until the break ───────────────────────────────────────────
     * <nextBreak> answers "how long"; this answers "how many more rounds",
     * which is what a table asks when deciding whether to order food. Derived
     * from the schedule already on the display, so it costs no extra state. */
    roundsToBreak: function () {
        if (S.isBreak) return 'now';
        var n = 0;
        for (var i = 0; i < S.levels.length; i++) {
            var L = S.levels[i];
            if ((L.level_number | 0) <= (S.level | 0)) continue;
            if (L.is_break) return String(n);
            n++;
        }
        return '-';
    },
    // How many rounds the schedule holds in total, breaks excluded.
    roundsTotal: function () {
        var n = 0;
        for (var i = 0; i < S.levels.length; i++) if (!S.levels[i].is_break) n++;
        return String(n);
    }
};

/* Cents to a whole-currency string. Every money figure on the wire is cents. */
function money(c) {
    var v = Math.round((Number(c) || 0) / 100);
    return '$' + v.toLocaleString('en-US');
}

/* The namespaced vocabulary. These are the names the editor shows and the
 * docs teach: grouped by subject so they sort together (blinds.small,
 * blinds.big, blinds.next...). The flat registry keys underneath are
 * implementation names. <clock> stays undotted: it is the one everyone
 * types first. */
var ELEMENT_NS = {
    'event.name': 'eventName',
    'game.name': 'gameName', 'game.next': 'nextGameName',
    'round.num': 'level', 'round.orBreak': 'levelOrBreak',
    'round.total': 'roundsTotal', 'round.toBreak': 'roundsToBreak',
    'time.now': 'currentTime', 'time.elapsed': 'elapsedTime',
    'time.nextBreak': 'nextBreak', 'time.start': 'startTime',
    'blinds.small': 'smallBlind', 'blinds.big': 'bigBlind', 'blinds.ante': 'ante',
    'blinds.now': 'blinds', 'blinds.next': 'nextBlinds',
    'blinds.nextSmall': 'nextSmallBlind', 'blinds.nextBig': 'nextBigBlind', 'blinds.nextAnte': 'nextAnte',
    'players.line': 'players', 'players.left': 'playersLeft', 'players.total': 'playersTotal',
    'players.entries': 'entries', 'players.buyIns': 'buyIns', 'players.rebuys': 'rebuys',
    'players.addOns': 'addOns', 'players.out': 'eliminated', 'players.cashed': 'cashedOut',
    'players.lastOut': 'lastEliminated', 'players.lastOutPlace': 'lastEliminatedPlace',
    'chips.total': 'chipCount', 'chips.avg': 'avgStack', 'chips.avgBB': 'avgStackBB',
    'chips.start': 'startChips', 'chips.addOn': 'addOnChips',
    'money.pot': 'prizePool', 'money.bounty': 'bountyPool', 'money.jackpot': 'jackpotPool',
    'money.buyIn': 'buyInFee', 'money.rebuy': 'rebuyFee', 'money.addOn': 'addOnFee',
    'money.line': 'buyinLine',
    'prizes.line': 'prizes', 'prizes.list': 'prizeList', 'prizes.stacked': 'prizesStacked',
    'table.count': 'tables', 'table.seats': 'seats'
};

/* One lowercase index over canonical names, aliases and layout-defined custom
 * elements. Rebuilt whenever the custom set changes. */
var elementIndex = Object.create(null);
function rebuildElementIndex() {
    // No prototype: a lookup of "constructor" or "toString" must find nothing.
    elementIndex = Object.create(null);
    Object.keys(ELEMENTS).forEach(function (n) { elementIndex[n.toLowerCase()] = n; });
    Object.keys(ELEMENT_NS).forEach(function (a) {
        var target = ELEMENT_NS[a];
        if (ELEMENTS[target]) elementIndex[a.toLowerCase()] = target;
    });
}
rebuildElementIndex();

// State predicates. `always` is the implicit default; the rest map a tournament
// state to a boolean; these are the condition clauses.
var WHEN = {
    always:     function () { return true; },
    running:    function () { return S.running && !S.isBreak && !S.gameOver; },
    paused:     function () { return !S.running && !S.gameOver; },
    on_break:   function () { return S.isBreak; },
    pre_game:   function () { return S.level <= 1 && !S.running && !S.gameOver; },
    has_ante:   function () { return (S.ante | 0) > 0; },
    has_rebuys: function () { return (S.rebuys | 0) > 0; },
    game_over:  function () { return S.gameOver; }
};

/* ── Sound + triggers ─────────────────────────────────────────────────────
 * The classic timer's preset alarms, ported as DATA: each preset is a list of
 * tone segments [wave, f0, f1, at, dur, gain, env] played through one Web
 * Audio context. env: 0 = flat, 1 = fade out, 2 = fade in and out. No files,
 * no downloads, no CSP media changes — a preset is ~40 bytes of numbers. */
var TB_PRESETS = {
    buzzer:     [['square', 180, 0, 0, 1.2, 0.3, 1]],
    chime:      [['sine', 523, 0, 0, 0.3, 0.3, 0], ['sine', 659, 0, 0.35, 0.3, 0.3, 0], ['sine', 784, 0, 0.7, 0.3, 0.3, 0]],
    casino:     [1200, 1400, 1200, 1400, 1600].map(function (f, i) { return ['sine', f, 0, i * 0.15, 0.15, 0.25, 1]; }),
    horn:       [['sawtooth', 200, 600, 0, 1.0, 0.25, 1]],
    countdown:  [['sine', 800, 0, 0, 0.15, 0.3, 0], ['sine', 800, 0, 0.6, 0.15, 0.3, 0], ['sine', 800, 0, 1.2, 0.15, 0.3, 0], ['sine', 1200, 0, 1.8, 0.8, 0.35, 1]],
    double:     [['square', 700, 0, 0, 0.2, 0.25, 0], ['square', 700, 0, 0.4, 0.2, 0.25, 0]],
    descending: [0, 1, 2].map(function (i) { return ['sine', 880 - i * 110, 0, i, 0.4, 0.35, 0]; }),
    five3s:     [0, 1, 2, 3, 4].map(function (i) { return ['sine', 880, 0, i * 0.6, 0.35, 0.3, 0]; }),
    tick:       [0, 1, 2, 3, 4, 5, 6, 7].map(function (i) { return ['sine', 2000, 0, i * 0.12, 0.02, 0.15, 0]; }),
    pulse:      [0, 0.15, 0.6, 0.75].map(function (d) { return ['sine', 80, 0, d, 0.15, 0.3, 1]; }),
    chirp:      [0, 1, 2, 3].map(function (i) { return ['sine', 1500, 2500, i * 0.25, 0.1, 0.2, 0]; }),
    gentle:     [['sine', 440, 0, 0, 1.5, 0.2, 2]]
};
var TB_PRESET_NAMES = {
    buzzer: 'Buzzer', chime: 'Chime', casino: 'Casino bells', horn: 'Air horn',
    countdown: '3-2-1-go', double: 'Double beep', descending: 'Descending', five3s: 'Five beeps',
    tick: 'Tick tick', pulse: 'Heartbeat', chirp: 'Chirp', gentle: 'Gentle tone'
};

var tbAudioCtx = null;
// Chrome, an iPhone and an iPad all refuse speechSynthesis.speak() until one
// call has been made from inside a press.
var tbSpeechUnlocked = false;
function tbAudioRunning() { return !!(tbAudioCtx && tbAudioCtx.state === 'running'); }
function tbEnsureCtx() {
    if (!tbAudioCtx) {
        tbAudioCtx = new (window.AudioContext || window.webkitAudioContext)();
        // The banner and the speaker button follow the context's real state:
        // an iPad interrupts it when the browser goes to the background, and
        // a TV's may never start at all.
        try { tbAudioCtx.addEventListener('statechange', function () { tbSyncSound(); }); } catch (e) {}
    }
    return tbAudioCtx;
}
/* A browser lets a page make sound only after a press on it (a tap, a click,
 * OK on a remote). This runs on EVERY press until the context is really
 * running. It used to latch after the first one whether or not that worked,
 * and a first touch that was a swipe, which does not count as a press, left
 * the screen silent until it was reloaded. A screen with its speaker button
 * off never touches audio at all. */
function tbUnlockAudio() {
    if (!soundOn) return;
    try {
        var ctx = tbEnsureCtx();
        if (ctx.state !== 'running') {
            var p = ctx.resume();
            if (p && typeof p.then === 'function') p.then(function () { tbSyncSound(); }).catch(function () {});
            // One silent sample: an older iPhone or iPad starts the context
            // only when something is played inside the press.
            var buf = ctx.createBuffer(1, 1, 22050);
            var src = ctx.createBufferSource();
            src.buffer = buf; src.connect(ctx.destination); src.start(0);
        }
    } catch (e) {}
    if (!tbSpeechUnlocked && tbLayoutSoundActions('announce') && typeof speechSynthesis !== 'undefined') {
        try {
            var u = new SpeechSynthesisUtterance(' ');
            u.volume = 0;
            speechSynthesis.speak(u);
            tbSpeechUnlocked = true;
        } catch (e) {}
    }
    tbSyncSound();
}
document.addEventListener('click', tbUnlockAudio, true);
document.addEventListener('touchend', tbUnlockAudio, true);
// OK on a TV remote arrives as a key, and a TV may have no pointer at all.
document.addEventListener('keydown', tbUnlockAudio, true);
// Sent to a TV, this page sits in tv.php's frame and the press may land on
// that outer page instead; it passes the news on. Same origin only.
window.addEventListener('message', function (e) {
    if (e.origin === location.origin && e.data === 'gn-tv-press') tbUnlockAudio();
});
// An iPad stops the context when the browser leaves the screen. Coming back,
// ask for it again; where that needs a press, the banner returns to say so.
document.addEventListener('visibilitychange', function () {
    if (document.visibilityState !== 'visible' || !tbAudioCtx || !soundOn) return;
    try { if (tbAudioCtx.state !== 'running') tbAudioCtx.resume().then(function () { tbSyncSound(); }).catch(function () {}); } catch (e) {}
    tbSyncSound();
});

function safeSoundSrc(v) {
    return (typeof v === 'string' && /^\/uploads\/timer_sounds\/[A-Za-z0-9._-]{1,160}$/.test(v)) ? v : null;
}

/* Sound policy: host/event screens sound by default, a key-scanned screen is
 * someone's PHONE and starts muted. The toggle persists per display. A cast
 * screen is the TV, which has no toggle at all, so it always sounds; a screen
 * sent by Send to TV (TB_TV) is a TV too and starts with sound on. */
var soundOn = (function () {
    if (typeof TB_CAST !== 'undefined' && TB_CAST) return true;
    try {
        var saved = localStorage.getItem('tb_sound_on');
        if (saved !== null) return saved === '1';
    } catch (e) {}
    if (typeof TB_TV !== 'undefined' && TB_TV) return true;
    return !(typeof TB_KEY !== 'undefined' && TB_KEY);
})();

var soundHook = null;   // QA observation point — set via TBPreview, embed only

/* How many of the showing layout's trigger actions make a noise (a sound or a
 * spoken announcement), or only those of one kind. A layout with none is
 * silent on every screen however the speaker button is set. */
function tbLayoutSoundActions(kind) {
    var n = 0, t = (typeof CURRENT_LAYOUT !== 'undefined' && CURRENT_LAYOUT && CURRENT_LAYOUT.triggers) || [];
    for (var i = 0; i < t.length; i++) {
        var d = (t[i] && t[i].do) || [];
        for (var k = 0; k < d.length; k++) {
            if (!d[k] || typeof d[k] !== 'object') continue;
            if (kind ? d[k][kind] : (d[k].sound || d[k].announce)) n++;
        }
    }
    return n;
}
/* What this screen can be heard doing; the speaker button and the banner both
 * show it:
 *   off     the speaker button is off
 *   none    sound is on and the layout has nothing to play
 *   locked  sound is on and the browser has not let it start: no press yet
 *   on      sound is on and can be heard */
function tbSoundStatus() {
    if (!soundOn) return 'off';
    if (!tbLayoutSoundActions()) return 'none';
    if (soundHook || (typeof TB_EMBED !== 'undefined' && TB_EMBED)) return 'on';
    return tbAudioRunning() ? 'on' : 'locked';
}
var TB_IS_TV = (typeof TB_TV !== 'undefined' && TB_TV) || (typeof TB_CAST !== 'undefined' && TB_CAST) ||
    /SMART-TV|SmartTV|Tizen|Web0S|NetCast|BRAVIA|VIDAA|GoogleTV|Android TV|\bAFT[A-Z0-9]+\b/.test(navigator.userAgent || '');
function tbUnlockWording() {
    if (TB_IS_TV) return 'Press OK on the remote to turn sound on';
    if (('ontouchstart' in window) || navigator.maxTouchPoints) return 'Tap anywhere to turn sound on';
    return 'Click anywhere to turn sound on';
}
var TB_SND_LABELS = {
    off:    'Sound is off. Press to turn it on.',
    none:   'Sound is on, but this layout has no sounds in it.',
    locked: 'Sound is on, but this screen needs a press before it can play.',
    on:     'Sound is on. Press to turn it off.'
};
var tbSndBannerTimer = null;
function tbSyncSound() {
    var st = tbSoundStatus();
    var btn = document.getElementById('tbSndBtn');
    if (btn) {
        btn.classList.toggle('tb-snd-off', st === 'off');
        btn.classList.toggle('tb-snd-warn', st === 'none' || st === 'locked');
        btn.textContent = st === 'off' ? '🔇' : '🔊';   // muted / loud speaker
        btn.setAttribute('aria-pressed', soundOn ? 'true' : 'false');
        btn.setAttribute('aria-label', TB_SND_LABELS[st]);
        btn.title = TB_SND_LABELS[st];
        btn.dataset.snd = st;
    }
    var ban = document.getElementById('tbSndBanner');
    if (!ban) return;
    if (st !== 'locked') {
        if (tbSndBannerTimer) { clearTimeout(tbSndBannerTimer); tbSndBannerTimer = null; }
        ban.hidden = true;
        return;
    }
    if (!ban.hidden || tbSndBannerTimer) return;
    // A context that is allowed to start still reports "suspended" for a
    // moment after it is made; wait that out so the banner never flickers.
    tbSndBannerTimer = setTimeout(function () {
        tbSndBannerTimer = null;
        if (tbSoundStatus() !== 'locked') return;
        ban.textContent = tbUnlockWording();
        ban.hidden = false;
    }, 900);
}
/* Ask the browser, once a layout that makes sound is showing, whether it will
 * let this screen play: make the context now and read its state, so the banner
 * goes up only where sound is really blocked. */
function tbProbeSound() {
    if (!soundOn || soundHook || !tbLayoutSoundActions()) { tbSyncSound(); return; }
    if (typeof TB_EMBED !== 'undefined' && TB_EMBED) { tbSyncSound(); return; }
    try { tbEnsureCtx(); } catch (e) {}
    tbSyncSound();
}
// Editor preview only: pretend to be this device class ('mobile'/'tablet'/
// 'desktop', null = honest detection). Set via TBPreview.device().
var deviceOverride = null;
/* ── Stream mute during trigger sounds ────────────────────────────────────
 * Ported from the classic timer (§7.15.1): postMessage mute/unmute to
 * YouTube / Vimeo embeds so a streaming cell doesn't drown out an alarm.
 * Other hosts (Twitch, Kick, Prime) expose no message API — they simply
 * keep playing, same as the classic timer. Honours the same localStorage
 * toggle ('gn.muteStreamDuringAlarms', default ON) so a device's choice on
 * the classic timer carries over here. */
var STREAM_MUTED_BY_ALARM = false;
var STREAM_UNMUTE_TIMER = null;
// Fade defaults. Out fast enough to clear the way for the alarm, back in slow
// enough not to startle a room. Deliberately asymmetric: a duck that returns as
// abruptly as it left is more noticeable than the duck itself. A layout can
// override any of these (see tbStreamCfg) without touching the defaults, so an
// existing layout keeps behaving exactly as it did.
var STREAM_FADE_OUT_MS = 250;
var STREAM_FADE_IN_MS  = 600;
var STREAM_HOLD_MS     = 5000;
var STREAM_DUCK_TO     = 0;

// Layout-level audio settings, read fresh each time because a layout can be
// swapped under a running display.
function tbStreamCfg() {
    var c = (CURRENT_LAYOUT && CURRENT_LAYOUT.stream) || {};
    var num = function (v, dflt, lo, hi) {
        v = parseFloat(v);
        return (isNaN(v) || v < lo || v > hi) ? dflt : v;
    };
    return {
        fadeOut: num(c.fadeOut, STREAM_FADE_OUT_MS, 50, 10000),
        fadeIn:  num(c.fadeIn,  STREAM_FADE_IN_MS,  50, 10000),
        hold:    num(c.hold,    STREAM_HOLD_MS,     500, 60000),
        duckTo:  num(c.duckTo,  STREAM_DUCK_TO,     0, 1)
    };
}

/* Ramp a media element's volume instead of cutting it.
 *
 * Eased with a raised cosine so both ends are smooth; a linear ramp over this
 * distance has an audible corner where it starts and stops. Any ramp already
 * running on the element is cancelled first, so overlapping alarms cannot leave
 * two rAF loops fighting over one volume. */
function tbFadeVolume(vid, to, ms, done) {
    if (vid._fadeRaf) { cancelAnimationFrame(vid._fadeRaf); vid._fadeRaf = null; }
    var from = vid.volume;
    to = Math.max(0, Math.min(1, to));
    if (ms <= 0 || Math.abs(from - to) < 0.005) {
        try { vid.volume = to; } catch (e) {}
        if (done) done();
        return;
    }
    var t0 = performance.now();
    vid._fadeRaf = requestAnimationFrame(function step(now) {
        var k = Math.min(1, (now - t0) / ms);
        var e = 0.5 - Math.cos(Math.PI * k) / 2;
        try { vid.volume = Math.max(0, Math.min(1, from + (to - from) * e)); } catch (err) {}
        if (k < 1) { vid._fadeRaf = requestAnimationFrame(step); }
        else { vid._fadeRaf = null; if (done) done(); }
    });
}

function tbStreamMute(on, cfg, fadeOutMs) {
    cfg = cfg || tbStreamCfg();
    // fadeOutMs lets a trigger's warm-up stretch the ramp for one alarm without
    // changing the layout's own setting.
    var outMs = (fadeOutMs === undefined) ? cfg.fadeOut : fadeOutMs;
    videoFrames.forEach(function (frame) {
        if (!frame.isConnected || !frame.src) return;
        if (frame.tagName === 'VIDEO') {
            // A real media element: ramp it rather than cut it. Both the mute
            // state AND the level are remembered, because a host who muted
            // deliberately must not be unmuted by the fade back in, and one who
            // set a quiet level must return to THAT, never to full volume.
            if (on) {
                if (frame.dataset.preAlarmMuted === undefined) {
                    frame.dataset.preAlarmMuted = frame.muted ? '1' : '0';
                    frame.dataset.preAlarmVol   = String(frame.volume);
                }
                if (frame.muted) return;             // nothing audible to duck
                // Ducking TO a level rather than to zero keeps the stream
                // present under the alarm; a full drop can read as a dropout.
                // Only mute outright when the target really is silence.
                tbFadeVolume(frame, cfg.duckTo, outMs, function () {
                    if (cfg.duckTo <= 0) frame.muted = true;
                });
            } else {
                var wasMuted = frame.dataset.preAlarmMuted === '1';
                var vol = parseFloat(frame.dataset.preAlarmVol);
                if (isNaN(vol)) vol = 1;
                delete frame.dataset.preAlarmMuted;
                delete frame.dataset.preAlarmVol;
                if (wasMuted) return;                // host had it off; leave it
                frame.muted = false;
                if (cfg.duckTo <= 0) { try { frame.volume = 0; } catch (e) {} }
                tbFadeVolume(frame, vol, cfg.fadeIn);
            }
            return;
        }
        // Provider embeds only expose mute/unMute over postMessage and their
        // current level cannot be read back, so ramping blind could hand the
        // room a louder stream than the host set. They stay a hard duck.
        try {
            var host = new URL(frame.src).hostname;
            if (/youtube/.test(host)) {
                frame.contentWindow.postMessage(JSON.stringify({
                    event: 'command', func: on ? 'mute' : 'unMute', args: []
                }), '*');
            } else if (/vimeo/.test(host)) {
                frame.contentWindow.postMessage(JSON.stringify({
                    method: 'setMuted', value: !!on
                }), '*');
            }
        } catch (e) {}
    });
}
function tbMuteStreamForAlarm(durationMs, fadeOutMs) {
    if (!videoFrames.length) return;
    try {
        if (localStorage.getItem('gn.muteStreamDuringAlarms') === 'false') return;
    } catch (e) {}
    var cfg = tbStreamCfg();
    // Flag BEFORE muting, not after: muting a <video> fires volumechange, and
    // the preference listener must be able to tell the alarm's ducking from the
    // host reaching for the volume. Set afterwards, one alarm would be recorded
    // as "the host wants this muted" and every later load would start silent.
    STREAM_MUTED_BY_ALARM = true;
    tbStreamMute(true, cfg, fadeOutMs);
    if (STREAM_UNMUTE_TIMER) clearTimeout(STREAM_UNMUTE_TIMER);
    STREAM_UNMUTE_TIMER = setTimeout(function () {
        if (STREAM_MUTED_BY_ALARM) {
            tbStreamMute(false, cfg);
            // Hold the flag until the ramp FINISHES, not merely until the call
            // returns. Every step of the fade fires volumechange, and the
            // preference listener must not read the ramp as the host reaching
            // for the volume; it would store a half-faded level as their
            // setting and the stream would come back quieter after every alarm.
            setTimeout(function () { STREAM_MUTED_BY_ALARM = false; }, cfg.fadeIn + 80);
        }
        STREAM_UNMUTE_TIMER = null;
    }, durationMs);
}

/* Play a trigger sound, optionally after a WARM-UP.
 *
 * Without a warm-up the duck and the alarm start together, so the alarm's first
 * moment lands while the stream is still at full volume — the exact "sudden"
 * effect this exists to remove. With one, the stream ramps down over `warmupMs`
 * FIRST and the sound waits for it, arriving into audio that has already made
 * room. The duck window is extended by the same amount so the hold still covers
 * the sound itself rather than being eaten by the ramp. */
function tbPlaySound(val, warmupMs) {
    if (!soundOn) return;
    if (typeof val !== 'string') return;
    var cfg = tbStreamCfg();
    warmupMs = Math.max(0, Math.min(10000, +warmupMs || 0));
    if (warmupMs > 0 && videoFrames.length) {
        // Ramp over the warm-up rather than the layout's normal fade, hold for
        // the warm-up plus the usual window, and delay the sound to the bottom
        // of the ramp.
        tbMuteStreamForAlarm(warmupMs + cfg.hold, warmupMs);
        setTimeout(function () { tbPlaySoundNow(val); }, warmupMs);
        return;
    }
    tbMuteStreamForAlarm(cfg.hold);
    tbPlaySoundNow(val);
}

function tbPlaySoundNow(val) {
    // The QA hook fires HERE, not at tbPlaySound, so it observes the moment the
    // sound is actually heard. With a warm-up that is after the ramp, and a hook
    // placed earlier would report the sound as instant and hide the very
    // ordering this feature exists to create.
    if (soundHook) { soundHook(val); return; }   // heard, not played
    var ctx;
    try { ctx = tbEnsureCtx(); } catch (e) { return; }
    if (val.indexOf('preset:') === 0) {
        var segs = TB_PRESETS[val.slice(7)];
        if (!segs) return;
        tbWhenRunning(ctx, function () { tbScheduleSegs(ctx, segs); });
        return;
    }
    var src = safeSoundSrc(val);
    if (!src) return;
    tbWhenRunning(ctx, function () { tbPlayFile(ctx, src); });
}

/* Play only on a context that is really running. Tones scheduled on a
 * suspended one sit on its frozen clock and then all play together, late, at
 * the first press: three level changes on a silent screen became three chimes
 * at once. So a sound that cannot start within a moment is dropped, and the
 * banner says why the screen is quiet. */
function tbWhenRunning(ctx, play) {
    if (ctx.state === 'running') { play(); return; }
    var asked = Date.now(), p = null;
    try { p = ctx.resume(); } catch (e) {}
    if (p && typeof p.then === 'function') {
        p.then(function () {
            if (ctx.state === 'running' && Date.now() - asked < 1500) play();
            tbSyncSound();
        }).catch(function () {});
    }
    tbSyncSound();
}

function tbScheduleSegs(ctx, segs) {
    try {
        var t = ctx.currentTime;
        segs.forEach(function (sg) {
            var o = ctx.createOscillator(), g = ctx.createGain();
            o.type = sg[0]; o.frequency.setValueAtTime(sg[1], t + sg[3]);
            if (sg[2]) o.frequency.linearRampToValueAtTime(sg[2], t + sg[3] + sg[4]);
            if (sg[6] === 2) {
                g.gain.setValueAtTime(0, t + sg[3]);
                g.gain.linearRampToValueAtTime(sg[5], t + sg[3] + 0.1);
                g.gain.linearRampToValueAtTime(0, t + sg[3] + sg[4]);
            } else if (sg[6] === 1) {
                g.gain.setValueAtTime(sg[5], t + sg[3]);
                g.gain.linearRampToValueAtTime(0, t + sg[3] + sg[4]);
            } else {
                g.gain.value = sg[5];
            }
            o.connect(g); g.connect(ctx.destination);
            o.start(t + sg[3]); o.stop(t + sg[3] + sg[4] + 0.02);
        });
    } catch (e) {}
}

/* An uploaded sound goes through the same context as the presets. An <audio>
 * element started from a timer is refused on an iPhone or iPad however many
 * times the screen has been tapped; a running context is not. The element is
 * the fallback for a file the context cannot decode. */
var tbFileBuffers = {};
function tbPlayFile(ctx, src) {
    function start(buf) {
        try {
            var n = ctx.createBufferSource(), g = ctx.createGain();
            n.buffer = buf; g.gain.value = 0.8;
            n.connect(g); g.connect(ctx.destination); n.start(0);
        } catch (e) {}
    }
    if (tbFileBuffers[src]) { start(tbFileBuffers[src]); return; }
    fetch(src)
        .then(function (r) { if (!r.ok) throw new Error('missing'); return r.arrayBuffer(); })
        .then(function (ab) { return new Promise(function (res, rej) { ctx.decodeAudioData(ab, res, rej); }); })
        .then(function (buf) { tbFileBuffers[src] = buf; start(buf); })
        .catch(function () {
            try { var a = new Audio(src); a.volume = 0.8; a.play().catch(function () {}); } catch (e) {}
        });
}

/* ── Triggers: fire when a condition BECOMES true ─────────────────────────
 * Edge, not state. Each trigger arms only after its first evaluation, so a
 * display that joins late never fires for a condition that has been true for
 * an hour; it fires on false->true, re-arms on true->false, and honours
 * cooldown (min seconds between fires) and once (never again this session). */
var triggerState = [];
var condTickLevel = null, condLevelUp = false;
var condTickElim = null, condPlayerOut = false;
function condTickUpdate() {
    var lv = S.level | 0;
    condLevelUp = (condTickLevel !== null && lv !== condTickLevel);
    condTickLevel = lv;
    // Count going UP is a knockout; an elimination UNDO moves it down and
    // must stay silent.
    var el = S.elimNum | 0;
    condPlayerOut = (condTickElim !== null && el > condTickElim);
    condTickElim = el;
}
function resetTriggers() {
    triggerState = ((CURRENT_LAYOUT && CURRENT_LAYOUT.triggers) || []).map(function () {
        return { armed: false, wasTrue: false, lastFired: 0, doneOnce: false };
    });
}

var takeoverTimer = null;
var flashTimer = null;
function runTriggerActions(list) {
    for (var i = 0; i < (list || []).length; i++) {
        var act = list[i];
        if (!act || typeof act !== 'object') continue;
        // warmup is in SECONDS in the layout (that is the unit an author thinks
        // in); tbPlaySound wants ms.
        if (act.sound) tbPlaySound(act.sound, (parseFloat(act.warmup) || 0) * 1000);
        if (act.flash) {
            root.classList.remove('tb-flash');
            void root.offsetWidth;                    // restart the animation
            root.classList.add('tb-flash');
            // Clear after the pulse (reduced-motion never fires animationend,
            // so a timeout, per the house rule). One timer: a re-fire resets
            // it rather than yanking the class mid-pulse.
            if (flashTimer) clearTimeout(flashTimer);
            flashTimer = setTimeout(function () {
                flashTimer = null;
                root.classList.remove('tb-flash');
            }, 1800);
        }
        if (act.announce && soundOn && typeof speechSynthesis !== 'undefined') {
            try {
                // Elements resolve at fire time: "Blinds up: <blinds>" speaks
                // the actual numbers.
                var text = String(act.announce).replace(/<([a-zA-Z][a-zA-Z0-9.]*)>/g, function (m, n) {
                    var v = elementValue(n);
                    return v === null ? '' : v;
                });
                if (soundHook) { soundHook('announce:' + text); }   // QA observes the RESOLVED text
                else {
                    speechSynthesis.cancel();
                    speechSynthesis.speak(new SpeechSynthesisUtterance(text));
                }
            } catch (e) {}
        }
        if (act.takeover && CURRENT_LAYOUT && CURRENT_LAYOUT.screens) {
            for (var si = 0; si < CURRENT_LAYOUT.screens.length; si++) {
                if (CURRENT_LAYOUT.screens[si].name === act.takeover) {
                    // Latest takeover wins; one timeout, no stacking.
                    if (takeoverTimer) clearTimeout(takeoverTimer);
                    forceScreen = si;
                    buildScreen(pickScreen());
                    var secs = Math.max(1, Math.min(120, act.seconds | 0 || 8));
                    takeoverTimer = setTimeout(function () {
                        takeoverTimer = null;
                        forceScreen = null;
                        if (CURRENT_LAYOUT) buildScreen(pickScreen());
                    }, secs * 1000);
                    break;
                }
            }
        }
    }
}

var _evalingTriggers = false;
function evalTriggers() {
    var trigs = (CURRENT_LAYOUT && CURRENT_LAYOUT.triggers) || [];
    if (!trigs.length) return;
    // Re-entrancy: a takeover action rebuilds the screen, and buildScreen's
    // updateAll would land back here before st.wasTrue is written — the same
    // trigger would fire recursively until the stack died.
    if (_evalingTriggers) return;
    _evalingTriggers = true;
    if (triggerState.length !== trigs.length) resetTriggers();
    var now = Date.now();
    for (var i = 0; i < trigs.length; i++) {
        var tg = trigs[i], st = triggerState[i];
        var isTrue;
        try { isTrue = matchCond(tg.when); } catch (e) { isTrue = false; }
        if (!st.armed) {            // first look: record, never fire
            st.armed = true;
            st.wasTrue = !!isTrue;
            continue;
        }
        if (isTrue && !st.wasTrue) {
            var cd = (tg.cooldown | 0) * 1000;
            if (!(tg.once && st.doneOnce) && (!cd || now - st.lastFired >= cd)) {
                st.lastFired = now;
                st.doneOnce = true;
                // A throwing action must not strand _evalingTriggers true —
                // that would kill every trigger for the rest of the session.
                try { runTriggerActions(tg['do']); } catch (e) {}
            }
        }
        st.wasTrue = !!isTrue;
    }
    _evalingTriggers = false;
}

/* ── Condition expressions ────────────────────────────────────────────────
 * A `when` may be a string expression: "bigBlind > 10000", "playersLeft <= 9
 * and not onBreak", "(round >= 6 or entries > 20) and running". Parsed with a
 * real grammar and evaluated against a REGISTRY of live values — never eval,
 * same discipline as everything else user-authored here.
 *
 *   expr    := or
 *   or      := and (("or"|"||") and)*
 *   and     := not (("and"|"&&") not)*
 *   not     := ("not"|"!") not | cmp
 *   cmp     := operand (("<"|"<="|">"|">="|"="|"=="|"!="|"<>") operand)?
 *   operand := number | identifier | "(" expr ")"
 *
 * Identifiers are case-insensitive (the same decision element lookup made:
 * failing over capitalisation is the worst kind of dead, because it looks
 * right). An unknown identifier or a parse error makes the whole condition
 * FALSE, never silently true — the old clause matcher ignored what it did not
 * know, which is how a mistyped clause "worked" by matching everything. */

// The registry IS the foundation: one map, raw numbers only (a formatted
// "10,000" compares as text). Adding a value here + the PHP whitelist is the
// whole cost of a new comparable; grammar, editor hints and docs read this.
var COND_VALUES = {
    round:        function () { return S.level | 0; },
    level:        function () { return S.level | 0; },
    smallblind:   function () { return Number(S.sb) || 0; },
    bigblind:     function () { return Number(S.bb) || 0; },
    ante:         function () { return Number(S.ante) || 0; },
    playersleft:  function () { return S.stillNum | 0; },
    playerstotal: function () { return S.totalNum | 0; },
    entries:      function () { return Number(S.entries) || 0; },
    buyins:       function () { return S.buyIns | 0; },
    rebuys:       function () { return S.rebuys | 0; },
    addons:       function () { return S.addOns | 0; },
    eliminated:   function () { return S.elimNum | 0; },
    chipcount:    function () { return S.chipsNum | 0; },
    avgstack:     function () { return (S.chipsNum > 0 && S.stillNum > 0) ? Math.round(S.chipsNum / S.stillNum) : 0; },
    prizepool:    function () { var m = /^\$?([\d,]+)/.exec(String(S.pot)); return m ? Number(m[1].replace(/,/g, '')) : 0; },
    tables:       function () { return S.game ? (S.game.tables | 0) : 0; },
    seats:        function () { return S.game ? (S.game.seats | 0) : 0; },
    minutesleft:  function () { return Math.floor(liveRemaining() / 60); },
    secondsleft:  function () { return Math.floor(liveRemaining()); },
    // True for exactly one update tick when the level number changes (either
    // direction — a host rewinding a level is still a change worth a chime).
    // Snapshotted once per tick in condTickUpdate(), never computed on read:
    // variants evaluate a condition many times per paint, and a read that
    // mutated its own history would answer differently mid-tick.
    levelchange:  function () { return condLevelUp; },
    levelup:      function () { return condLevelUp; },   // spoken alias
    playereliminated: function () { return condPlayerOut; },
    playerout:        function () { return condPlayerOut; },   // spoken alias
    // What kind of screen is LOOKING at this display. Evaluated live (per
    // tick, like everything here) and per device, so one layout can hide its
    // chip legend on a phone or show the QR cell only on the TV: with casting,
    // every scanner runs the same layout on a different class of screen.
    //
    // "Coarse pointer" is the signal, not touch: a touch LAPTOP has a fine
    // primary pointer and calls itself a PC, which is what its user would say.
    // The phone/tablet split is the smaller viewport side, which rotation
    // cannot change.
    // deviceOverride first: the editor's Desktop/Tablet/Phone preview toggle
    // forces these so a layout's device conditions can be auditioned from a PC.
    mobile:       function () { return deviceOverride ? deviceOverride === 'mobile'  : (isCoarse() && minSide() < 600); },
    tablet:       function () { return deviceOverride ? deviceOverride === 'tablet'  : (isCoarse() && minSide() >= 600); },
    desktop:      function () { return deviceOverride ? deviceOverride === 'desktop' : !isCoarse(); },
    pc:           function () { return deviceOverride ? deviceOverride === 'desktop' : !isCoarse(); },   // spoken alias
    // Booleans, riding the same WHEN predicates the state clauses use.
    running:      function () { return WHEN.running(); },
    paused:       function () { return WHEN.paused(); },
    onbreak:      function () { return WHEN.on_break(); },
    pregame:      function () { return WHEN.pre_game(); },
    gameover:     function () { return WHEN.game_over(); },
    hasante:      function () { return WHEN.has_ante(); },
    hasrebuys:    function () { return WHEN.has_rebuys(); }
};

// The namespaced spellings, registered over the same functions — grouped so
// they sort together, exactly like the element names. States, events and
// device classes read naturally flat and stay that way.
(function () {
    var ns = {
        'blinds.small': 'smallblind', 'blinds.big': 'bigblind', 'blinds.ante': 'ante',
        'players.left': 'playersleft', 'players.total': 'playerstotal',
        'players.entries': 'entries', 'players.buyins': 'buyins', 'players.rebuys': 'rebuys',
        'players.addons': 'addons', 'players.out': 'eliminated',
        'chips.total': 'chipcount', 'chips.avg': 'avgstack',
        'money.pot': 'prizepool',
        'table.count': 'tables', 'table.seats': 'seats',
        'clock.minutes': 'minutesleft', 'clock.seconds': 'secondsleft'
    };
    Object.keys(ns).forEach(function (d) { COND_VALUES[d] = COND_VALUES[ns[d]]; });
})();

function isCoarse() {
    try { if (window.matchMedia) return window.matchMedia('(pointer: coarse)').matches; } catch (e) {}
    return ('ontouchstart' in window) || (navigator.maxTouchPoints | 0) > 0;
}
function minSide() { return Math.min(window.innerWidth, window.innerHeight); }

// Presentation-cased names, for the editor's hint line and the help page.
// `pc` resolves but stays out of the hint: one canonical name to read there.
var COND_NAMES = ['round',
    'blinds.small', 'blinds.big', 'blinds.ante',
    'players.left', 'players.total', 'players.entries', 'players.buyIns',
    'players.rebuys', 'players.addOns', 'players.out',
    'chips.total', 'chips.avg', 'money.pot', 'table.count', 'table.seats',
    'clock.minutes', 'clock.seconds',
    'levelChange', 'playerEliminated',
    'running', 'paused', 'onBreak', 'preGame', 'gameOver', 'hasAnte', 'hasRebuys',
    'mobile', 'tablet', 'desktop'];

function condLex(src) {
    var toks = [], i = 0, s = String(src);
    while (i < s.length) {
        var c = s[i];
        if (c === ' ' || c === '\t' || c === '\n') { i++; continue; }
        if (c === '(' || c === ')') { toks.push({ t: c }); i++; continue; }
        var op = /^(<=|>=|==|!=|<>|&&|\|\||[<>=!])/.exec(s.slice(i));
        if (op) { toks.push({ t: 'op', v: op[1] }); i += op[1].length; continue; }
        var num = /^\d+(\.\d+)?/.exec(s.slice(i));
        if (num) { toks.push({ t: 'num', v: parseFloat(num[0]) }); i += num[0].length; continue; }
        var id = /^[a-zA-Z][a-zA-Z0-9.]*/.exec(s.slice(i));
        if (id) { toks.push({ t: 'id', v: id[0] }); i += id[0].length; continue; }
        throw new Error('Unexpected "' + c + '" at position ' + (i + 1));
    }
    return toks;
}

// Parses to a closure tree; evaluation per tick is just calling it.
function condParse(toks) {
    var pos = 0;
    function peek() { return toks[pos]; }
    function isWord(w) { var t = peek(); return t && t.t === 'id' && t.v.toLowerCase() === w; }
    function isOp(v) { var t = peek(); return t && t.t === 'op' && t.v === v; }

    function operand() {
        var t = peek();
        if (!t) throw new Error('Expression ends where a value was expected');
        if (t.t === '(') {
            pos++;
            var e = orExpr();
            if (!peek() || peek().t !== ')') throw new Error('Missing closing ")"');
            pos++;
            return e;
        }
        if (t.t === 'num') { pos++; var n = t.v; return function () { return n; }; }
        if (t.t === 'id') {
            var key = t.v.toLowerCase();
            if (key === 'true')  { pos++; return function () { return true; }; }
            if (key === 'false') { pos++; return function () { return false; }; }
            var fn = COND_VALUES[key];
            if (!fn) throw new Error('"' + t.v + '" is not a value the timer knows');
            pos++;
            return fn;
        }
        throw new Error('Unexpected "' + (t.v || t.t) + '"');
    }
    function cmp() {
        var left = operand();
        var t = peek();
        if (t && t.t === 'op' && t.v !== '&&' && t.v !== '||' && t.v !== '!') {
            var op = t.v; pos++;
            var right = operand();
            return function () {
                var a = Number(left()), b = Number(right());
                switch (op) {
                    case '<': return a < b;   case '<=': return a <= b;
                    case '>': return a > b;   case '>=': return a >= b;
                    case '!=': case '<>': return a !== b;
                    default: return a === b;                    // = and ==
                }
            };
        }
        return function () { return !!left(); };               // bare boolean
    }
    function notExpr() {
        if (isWord('not') || isOp('!')) { pos++; var e = notExpr(); return function () { return !e(); }; }
        return cmp();
    }
    function andExpr() {
        var left = notExpr();
        while (isWord('and') || isOp('&&')) {
            pos++;
            var right = notExpr();
            left = (function (a, b) { return function () { return a() && b(); }; })(left, right);
        }
        return left;
    }
    function orExpr() {
        var left = andExpr();
        while (isWord('or') || isOp('||')) {
            pos++;
            var right = andExpr();
            left = (function (a, b) { return function () { return a() || b(); }; })(left, right);
        }
        return left;
    }
    var out = orExpr();
    if (pos < toks.length) throw new Error('Unexpected "' + (toks[pos].v || toks[pos].t) + '" after the expression');
    return out;
}

// Cache per source string: conditions re-evaluate every tick, and a layout has
// a handful of distinct expressions at most. A failed compile caches too — the
// string will not get righter, and it must read as FALSE, not as absent.
var condCache = {};
function compileCond(src) {
    if (condCache.hasOwnProperty(src)) return condCache[src];
    var out;
    try { out = { fn: condParse(condLex(src)), error: null }; }
    catch (e) { out = { fn: null, error: e.message || 'Invalid expression' }; }
    condCache[src] = out;
    return out;
}

// Numeric comparison for a round clause: ">3", "<=5", "=1", "even", "odd", "all".
function roundMatches(spec) {
    if (!spec || spec === 'all') return true;
    if (spec === 'even') return (S.level % 2) === 0;
    if (spec === 'odd')  return (S.level % 2) === 1;
    var m = String(spec).match(/^(<=|>=|<|>|=|!=)?\s*(\d+)$/);
    if (!m) return true;
    var op = m[1] || '=', n = parseInt(m[2], 10), v = S.level;
    switch (op) {
        case '<':  return v < n;   case '<=': return v <= n;
        case '>':  return v > n;   case '>=': return v >= n;
        case '!=': return v !== n; default:   return v === n;
    }
}

// A condition is a WHEN key (string shorthand) or an object of clauses that AND
// together: { state, hasAnte, hasRebuys, round }. Empty / missing = always.
function matchCond(cond) {
    if (cond === undefined || cond === null || cond === '' || cond === 'always') return true;
    if (typeof cond === 'string') {
        if (WHEN[cond]) return WHEN[cond]();          // state shorthand, as ever
        // Anything else is an expression. One that does not compile is FALSE:
        // matching everything is how a typo used to look like it worked.
        var c = compileCond(cond);
        if (!c.fn) return false;
        try { return !!c.fn(); } catch (e) { return false; }
    }
    if (cond.state && WHEN[cond.state] && !WHEN[cond.state]()) return false;
    if (cond.hasAnte === true  && (S.ante | 0) <= 0) return false;
    if (cond.hasAnte === false && (S.ante | 0) >  0) return false;
    if (cond.hasRebuys === true  && (S.rebuys | 0) <= 0) return false;
    if (cond.hasRebuys === false && (S.rebuys | 0) >  0) return false;
    if (cond.round && !roundMatches(cond.round)) return false;
    return true;
}

/* ── Renderer: JSON tree → nested flexbox ─────────────────────────────── */

var root = document.getElementById('tbRoot');

/* A layout may lock the shape it was authored at. Without this the background
   art is cropped to fill the screen while the text spreads over the whole of
   it, so on anything but the design's own ratio the two drift apart — on a
   21:9 monitor a 16:10 design loses a third of its height and nothing lands in
   the buttons drawn for it. */
function applyAspect() {
    var a = CURRENT_LAYOUT && +CURRENT_LAYOUT.aspect;
    if (!a || !isFinite(a) || a < 0.4 || a > 4) {
        root.classList.remove('tb-aspect');
        document.body.classList.remove('tb-letterbox');
        root.style.removeProperty('--tb-aspect');
        root.style.removeProperty('--tb-scale');
        return;
    }
    root.classList.add('tb-aspect');
    document.body.classList.add('tb-letterbox');
    root.style.setProperty('--tb-aspect', a);
    var wantW = window.innerHeight * a;
    root.style.setProperty('--tb-scale', wantW > window.innerWidth ? (window.innerWidth / wantW) : 1);
}
window.addEventListener('resize', function () { requestAnimationFrame(applyAspect); setTimeout(applyAspect, 500); });
var allCells = [];   // { el, inner, spec, variants, elSpans, lastText, lastVariant, isFit }
var whenBoxes = [];  // containers (row/col) carrying a `when` — toggled in updateAll
var fitCells = [];   // subset of allCells with fit:true
var qrCells  = [];   // cells rendering a QR code
var chipCells = [];  // cells rendering the chip legend
var seatCells = [];  // cells rendering the final-table seat map
var clockCells = []; // cells whose colour tracks warn/critical
var videoFrames = []; // live streaming <iframe>s — the alarm mute walks these
var payoutCells = []; // cells drawing the payout table (place · leader · reward)
var playerCells = []; // cells drawing the players list (photo · name · place)

/* Reduced motion is decided HERE, at build time, not only in CSS. If a media
 * rule alone switched the scroll animation off, an overflowing `up` list would
 * simply be clipped (its cap is width-only, see capCell). Built as a plain
 * cell instead, it takes the ordinary height cap and stays readable. A change
 * of preference rebuilds the screen so the cells are re-made the other way. */
var reduceMotion = false;
try {
    var rmq = window.matchMedia('(prefers-reduced-motion: reduce)');
    reduceMotion = rmq.matches;
    var onRm = function (e) { reduceMotion = e.matches; if (CURRENT_LAYOUT && activeScreen >= 0) buildScreen(activeScreen); };
    if (rmq.addEventListener) rmq.addEventListener('change', onRm); else if (rmq.addListener) rmq.addListener(onRm);
} catch (e) {}

function applyBox(el, node) {
    if (node.weight !== undefined) { el.style.flexGrow = String(node.weight); el.style.flexBasis = '0'; }
    if (node.gap) el.style.gap = node.gap;
    if (node.pad) el.style.padding = node.pad;
    if (node.bg) el.style.background = node.bg;
    applyBoxImage(el, node);
    if (node.border) el.style.border = node.border;
    if (node.radius) el.style.borderRadius = node.radius;
    // A container's frame glow is static (it has no variants). A cell's rides
    // applyEmphasis so a variant can switch it, together with the text halo.
    if (node.glow && node.border && !node.cell) el.style.boxShadow = glowBox(node.glow);
    if (node.justify) el.style.justifyContent = node.justify;
    // A cell's ring lives in its spec (mounted by buildCell); a container's here.
    if (node.ring && !node.cell) mountRing(el, node.ring);
}

/* ── Countdown ring ──
 * `ring` on a box or a cell draws the level's progress as a circle inscribed
 * in the element's shorter side, behind its content: a band that drains
 * (`arc`) or marks that go out one by one (`ticks`), the Classic timer's
 * radial-ring and radial-checks brought across. The svg is inset 0 with
 * preserveAspectRatio meet, so it is the box's own size and moves with it;
 * the content stacks above it (CSS .tb-ringed). `color` is the time left
 * (`true` = currentColor, so a ring on a clockColors clock cell turns amber
 * and red with the digits), `done` the time gone, `rim` an optional thin
 * circle at the outer edge, `width` the band's thickness as a fraction of
 * the radius, `direction` which way the time gone fills from 12 o'clock.
 * Progress is time gone over the level's length; a break level counts the
 * same way; with no schedule nothing is gone. Nodes, never innerHTML. */
var ringNodes = [];
var SVG_NS = 'http://www.w3.org/2000/svg';
function svgEl(tag, attrs) {
    var e = document.createElementNS(SVG_NS, tag);
    for (var k in attrs) if (attrs.hasOwnProperty(k)) e.setAttribute(k, attrs[k]);
    return e;
}
// One arc of a circle: degrees, 0 at the top, increasing clockwise.
function arcPath(cx, cy, r, a0, a1) {
    function pt(a) { var rad = (a - 90) * Math.PI / 180; return [cx + r * Math.cos(rad), cy + r * Math.sin(rad)]; }
    var p0 = pt(a0), p1 = pt(a1), large = (a1 - a0) <= 180 ? 0 : 1;
    return 'M ' + p0[0].toFixed(3) + ' ' + p0[1].toFixed(3) + ' A ' + r + ' ' + r + ' 0 ' + large + ' 1 ' + p1[0].toFixed(3) + ' ' + p1[1].toFixed(3);
}
var RING_STYLES = ['ticks', 'pills', 'dots', 'spokes', 'wedges', 'arc', 'comet', 'pie'];
// A point on the ring: degrees from the top, clockwise.
function ringPt(r, a) { var rad = (a - 90) * Math.PI / 180; return [50 + r * Math.cos(rad), 50 + r * Math.sin(rad)]; }
function pts(list) { return list.map(function (p) { return p[0].toFixed(2) + ' ' + p[1].toFixed(2); }).join(' L '); }
// A tapered mark: half-widths w0 at radius r0 (inside) and w1 at r1 (outside),
// as angular offsets so the sides stay radial.
function wedgePath(a, r0, r1, w0, w1) {
    var d0 = (w0 / r0) * 180 / Math.PI, d1 = (w1 / r1) * 180 / Math.PI;
    return 'M ' + pts([ringPt(r0, a - d0), ringPt(r0, a + d0), ringPt(r1, a + d1), ringPt(r1, a - d1)]) + ' Z';
}
// The time left as a band thick at the head (where it is draining) and
// tapering to nothing at its far end: outer edge forward, inner edge back.
function cometPath(f, cw, Rin, Rout) {
    var span = 360 * (1 - f);
    if (span < 0.5) return '';
    var head = cw ? 360 * f : 360 - 360 * f;
    var n = Math.max(8, Math.ceil(span / 6)), outer = [], inner = [];
    for (var k = 0; k <= n; k++) {
        var u = k / n, a = cw ? head + span * u : head - span * u;
        outer.push(ringPt(Rout, a));
        inner.push(ringPt(Rout - (Rout - Rin) * (1 - u), a));
    }
    inner.reverse();
    return 'M ' + pts(outer) + ' L ' + pts(inner) + ' Z';
}
// The time left as a filled slice from the centre.
function piePath(f, cw, R) {
    var span = 360 * (1 - f);
    if (span < 0.2) return '';
    if (span > 359.8) return 'M 50 ' + (50 - R) + ' A ' + R + ' ' + R + ' 0 1 1 50 ' + (50 + R) + ' A ' + R + ' ' + R + ' 0 1 1 50 ' + (50 - R) + ' Z';
    var a0 = cw ? 360 * f : 0, a1 = a0 + span, p0 = ringPt(R, a0), p1 = ringPt(R, a1);
    return 'M 50 50 L ' + p0[0].toFixed(2) + ' ' + p0[1].toFixed(2) + ' A ' + R + ' ' + R + ' 0 ' + (span > 180 ? 1 : 0) + ' 1 ' + p1[0].toFixed(2) + ' ' + p1[1].toFixed(2) + ' Z';
}
function mountRing(el, ring) {
    if (!ring || typeof ring !== 'object') return;
    var style = RING_STYLES.indexOf(ring.style) >= 0 ? ring.style : 'ticks';
    var oval = ring.shape === 'oval';
    var ticks = Math.max(4, Math.min(120, Math.round(Number(ring.ticks) || 60)));
    var width = Math.max(0.02, Math.min(0.45, Number(ring.width) || 0.12));
    var left = glowColour(ring.color) || '#e8c547';
    var done = (typeof ring.done === 'string' && ring.done) ? ring.done : 'rgba(255,255,255,0.3)';
    var rim = (typeof ring.rim === 'string' && ring.rim) ? ring.rim : '';
    var cw = ring.direction !== 'ccw';
    // Oval: the drawing is stretched to the box instead of inscribed in its
    // shorter side; strokes are then set in pixels (layoutRings) so a
    // stretched ring keeps an even line.
    var svg = svgEl('svg', { viewBox: '0 0 100 100', preserveAspectRatio: oval ? 'none' : 'xMidYMid meet', 'aria-hidden': 'true' });
    svg.setAttribute('class', 'tb-ring' + (oval ? ' tb-ring-oval' : ''));
    // Units are percent of the shorter side (50 = the whole radius): the rim
    // at the edge, a gap, then the band from Rout in to Rin.
    var rimW = rim ? 1.2 : 0;
    var bandW = 50 * width;
    var Rout = 50 - (rim ? rimW + 2 : 0), Rin = Rout - bandW, r = Rout - bandW / 2;
    var rec = { el: el, svg: svg, style: style, oval: oval, ticks: ticks, cw: cw, left: left, done: done,
                lit: -1, lastOff: null, lastFrac: -1, paths: [], attr: 'stroke', fg: null, C: 0, r: r, Rin: Rin, Rout: Rout, innerR: Rin };
    var stroked = function (e, sw) {
        e.setAttribute('stroke-width', sw.toFixed(2));
        e.setAttribute('data-sw', sw.toFixed(3));
        if (oval) e.setAttribute('vector-effect', 'non-scaling-stroke');
        return e;
    };
    if (rim) svg.appendChild(stroked(svgEl('circle', { cx: 50, cy: 50, r: (50 - rimW / 2).toFixed(2), fill: 'none', stroke: rim }), rimW));
    var step = 360 / ticks, slot = 2 * Math.PI * r / ticks;   // the tangential room each mark has
    if (style === 'arc') {
        svg.appendChild(stroked(svgEl('circle', { cx: 50, cy: 50, r: r.toFixed(3), fill: 'none', stroke: done }), bandW));
        var C = 2 * Math.PI * r;
        // One dash the length of the circle, starting at the top: the offset
        // decides how much of it shows, and its sign which way it drains.
        var fg = stroked(svgEl('circle', { cx: 50, cy: 50, r: r.toFixed(3), fill: 'none', stroke: left,
                                           'stroke-dasharray': C.toFixed(3), 'stroke-dashoffset': '0', transform: 'rotate(-90 50 50)' }), bandW);
        fg.setAttribute('class', 'tb-ring-fg');
        svg.appendChild(fg);
        rec.fg = fg; rec.C = C;
    } else if (style === 'comet') {
        // A thin track for the whole circle, the tapered band over it.
        svg.appendChild(stroked(svgEl('circle', { cx: 50, cy: 50, r: r.toFixed(3), fill: 'none', stroke: done }), Math.max(0.6, bandW * 0.18)));
        rec.fg = svgEl('path', { d: '', fill: left });
        svg.appendChild(rec.fg);
    } else if (style === 'pie') {
        svg.appendChild(svgEl('circle', { cx: 50, cy: 50, r: Rout.toFixed(3), fill: done }));
        rec.fg = svgEl('path', { d: '', fill: left });
        svg.appendChild(rec.fg);
        rec.innerR = Rout * 0.98;   // nothing to stay clear of but the edge
    } else {
        var gap = Math.min(6, step * 0.18), wedge = step - gap, p;
        for (var i = 0; i < ticks; i++) {
            var a = i * step;
            if (style === 'ticks') {
                p = stroked(svgEl('path', { d: arcPath(50, 50, r, a + gap / 2, a + gap / 2 + wedge), fill: 'none', stroke: left }), bandW);
            } else if (style === 'spokes') {
                var q0 = ringPt(Rin, a), q1 = ringPt(Rout, a);
                p = stroked(svgEl('line', { x1: q0[0].toFixed(2), y1: q0[1].toFixed(2), x2: q1[0].toFixed(2), y2: q1[1].toFixed(2), stroke: left }), Math.max(0.5, slot * 0.22));
            } else if (style === 'pills') {
                var sw = Math.max(0.8, Math.min(slot * 0.55, bandW * 0.9));
                var s0 = ringPt(Rin + sw / 2, a), s1 = ringPt(Rout - sw / 2, a);   // shortened so the round caps stay in the band
                p = stroked(svgEl('line', { x1: s0[0].toFixed(2), y1: s0[1].toFixed(2), x2: s1[0].toFixed(2), y2: s1[1].toFixed(2), stroke: left, 'stroke-linecap': 'round' }), sw);
            } else if (style === 'dots') {
                var c = ringPt(r, a);
                p = svgEl('circle', { cx: c[0].toFixed(2), cy: c[1].toFixed(2), r: Math.max(0.6, Math.min(bandW / 2, slot * 0.38)).toFixed(2), fill: left });
                rec.attr = 'fill';
            } else {   // wedges
                p = svgEl('path', { d: wedgePath(a, Rin, Rout, slot * 0.09, slot * 0.39), fill: left });
                rec.attr = 'fill';
            }
            svg.appendChild(p);
            rec.paths.push(p);
        }
    }
    el.classList.add('tb-ringed');
    el.insertBefore(svg, el.firstChild);
    ringNodes.push(rec);
}
/* A ringed element pads itself: its content sits in a rectangle inscribed in
 * the band's inner circle (1.6R wide by 1.1R tall, wider than tall because a
 * clock is), whatever the box's shape, so the stack inside can never cross
 * the ring; an oval ring scales the two axes apart. Run from fitAll (so a fit
 * cell inside measures the padded box) and so on every resize; the author's
 * `pad` is overridden. An oval's strokes are set here in pixels. */
function layoutRings() {
    for (var i = 0; i < ringNodes.length; i++) {
        var r = ringNodes[i], el = r.el;
        var w = el.clientWidth, h = el.clientHeight;
        if (!w || !h) continue;
        var Rx = (r.oval ? w : Math.min(w, h)) / 100 * r.innerR, Ry = (r.oval ? h : Math.min(w, h)) / 100 * r.innerR;
        el.style.padding = Math.max(0, (h - Ry * 1.1) / 2).toFixed(1) + 'px ' + Math.max(0, (w - Rx * 1.6) / 2).toFixed(1) + 'px';
        if (r.oval) {
            var k = Math.min(w, h) / 100, els = r.svg.querySelectorAll('[data-sw]');
            for (var j = 0; j < els.length; j++) els[j].setAttribute('stroke-width', (parseFloat(els[j].getAttribute('data-sw')) * k).toFixed(2));
            // A non-scaling stroke measures its dashes along the STRETCHED path
            // in pixels, so the arc's one dash must be the ellipse's perimeter
            // in pixels (Ramanujan), or it repeats round the ring.
            if (r.style === 'arc') {
                var a = r.r * w / 100, b = r.r * h / 100;
                r.C = Math.PI * (3 * (a + b) - Math.sqrt((3 * a + b) * (a + 3 * b)));
                r.fg.setAttribute('stroke-dasharray', r.C.toFixed(3));
                r.lastOff = null;   // re-offset on the next tick
            }
        }
    }
}
function ringFraction() {
    var lv = findLevel(S.level);
    var total = lv ? (lv.duration_minutes | 0) * 60 : 0;
    if (total <= 0) return 0;
    var f = (total - liveRemaining()) / total;
    return f < 0 ? 0 : f > 1 ? 1 : f;
}
/* Per tick, from updateAll: the arc moves its offset, the marks flip only
 * when the count of spent ones changes (never 120 attribute writes a tick). */
function drawRings() {
    if (!ringNodes.length) return;
    var frac = ringFraction();
    for (var i = 0; i < ringNodes.length; i++) {
        var r = ringNodes[i];
        if (r.style === 'arc') {
            var off = (r.C * frac * (r.cw ? -1 : 1)).toFixed(3);
            if (r.lastOff !== off) { r.lastOff = off; r.fg.setAttribute('stroke-dashoffset', off); }
        } else if (r.style === 'comet' || r.style === 'pie') {
            if (Math.abs(frac - r.lastFrac) < 0.001) continue;
            r.lastFrac = frac;
            r.fg.setAttribute('d', r.style === 'pie' ? piePath(frac, r.cw, r.Rout) : cometPath(frac, r.cw, r.Rin, r.Rout));
        } else {
            var lit = Math.round(r.ticks * frac);
            if (lit === r.lit) continue;
            r.lit = lit;
            for (var k = 0; k < r.paths.length; k++) {
                var idx = r.cw ? k : (r.ticks - 1 - k);
                r.paths[k].setAttribute(r.attr, idx < lit ? r.done : r.left);
            }
        }
    }
}

/* Glow: a neon halo. `true` glows in the element's own colour (currentColor,
 * so an elStyles span, a variant colour and the clock's warn/critical colours
 * each glow in theirs); a string names the colour. Text gets two wide rings of
 * text-shadow in em, so the halo scales with the type; a bordered box glows
 * along its frame too, outside and in. A container has no text of its own and
 * gets the frame glow only (a text-shadow on it would inherit into every
 * child cell). The cell keeps overflow:hidden, so a fit cell wants a little
 * padding or the halo is cut at the box's edge.
 *
 * The rings are FADED with color-mix(), never full strength: a tight ring in
 * the text's own colour at 100% smudged the counters of small type (a 2.6vh
 * label at 720p) into an unreadable blob. The glyph itself stays crisp; only a
 * soft light sits behind it. A browser without color-mix (an older TV set)
 * gets the same rings at full strength, which still reads because there is no
 * tight ring. */
var glowMix = (function () {
    try { return !!(window.CSS && CSS.supports && CSS.supports('color', 'color-mix(in srgb, red 50%, transparent)')); } catch (e) { return false; }
})();
function glowColour(g) { return g === true ? 'currentColor' : (typeof g === 'string' && g) ? g : ''; }
function glowFade(c, pct) { return glowMix ? 'color-mix(in srgb, ' + c + ' ' + pct + '%, transparent)' : c; }
function glowText(g) {
    var c = glowColour(g);
    return c ? '0 0 0.3em ' + glowFade(c, 55) + ', 0 0 0.9em ' + glowFade(c, 40) : '';
}
function glowBox(g) {
    var c = glowColour(g);
    return c ? '0 0 0.9vh ' + glowFade(c, 75) + ', inset 0 0 0.5vh ' + glowFade(c, 45) : '';
}

/* A box's OWN background image — a plate that moves and resizes WITH the box,
 * so a value can never misalign with the artwork behind it. One full-screen
 * picture with plates painted in makes the layout land cells on pixels it
 * cannot see; per-box art removes the registration problem instead of tuning
 * it. Default fit is STRETCH: plate art is drawn for the box it decorates, and
 * covering exactly the box's area is the point. */
function applyBoxImage(el, node) {
    var src = safeImageSrc(node.bgImage);
    if (!src) return;
    el.style.backgroundImage = 'url("' + src + '")';
    el.style.backgroundSize = node.bgImageFit === 'cover' ? 'cover'
                            : node.bgImageFit === 'contain' ? 'contain' : '100% 100%';
    el.style.backgroundPosition = 'center';
    el.style.backgroundRepeat = 'no-repeat';
}

// Build the element/text spans for one line of cell content into `inner`,
// appending any {el,name} element spans it creates to `elList`.
// Layout-defined custom elements: a flat name→plain-text map applied to every
// screen. Resolved after the built-ins, so a built-in name always wins.
var customEls = Object.create(null);
var hasOwn = Object.prototype.hasOwnProperty;
/* The layout's custom elements as a prototype-free map. The names come from
 * the layout JSON, and a layout is a file anyone can import: a name like
 * "hasOwnProperty" must neither shadow a method on the map nor be found
 * through Object.prototype. (The server refuses those names on save; this
 * covers a layout handed straight to setLayout.) */
function customElementMap(src) {
    var m = Object.create(null);
    if (!src || typeof src !== 'object') return m;
    for (var k in src) if (hasOwn.call(src, k) && !(k in Object.prototype)) m[k] = src[k];
    return m;
}
// A layout-defined custom element wins nothing over a built-in (the built-in is
// checked first), but it IS matched exactly rather than case-insensitively: the
// author chose that name and typed it into their own layout.
function resolveElement(name) {
    var canon = elementIndex[String(name).toLowerCase()];
    if (canon) return canon;
    return hasOwn.call(customEls, name) ? name : null;
}
function isKnownElement(name) { return resolveElement(name) !== null; }
function elementValue(name) {
    var canon = resolveElement(name);
    if (canon === null) return null;
    if (hasOwn.call(ELEMENTS, canon)) return String(ELEMENTS[canon]());
    if (hasOwn.call(customEls, canon)) return String(customEls[canon]);
    return null;
}

/* Per-element styling within one cell: every element is already its own span,
 * so "<ante> bold and orange inside the blinds line" is a style applied at
 * span-build time from the cell's elStyles map. Keys match the element the
 * author MEANT: case-insensitive through the same index as element
 * lookup itself — a style on "Ante" must hit <ante>, and one on "round" must
 * hit <level>. `scale` is an em multiplier, deliberately relative: capCell()
 * shrinks an overflowing cell by font-size, and a styled element must shrink
 * WITH its line, not hold still while the rest compresses. */
function applyElStyle(span, name, elStyles) {
    if (!elStyles) return;
    var want = (resolveElement(name) || name).toLowerCase();
    for (var k in elStyles) {
        if (!elStyles.hasOwnProperty(k)) continue;
        if ((resolveElement(k) || k).toLowerCase() !== want) continue;
        var st = elStyles[k];
        if (st && typeof st === 'object') {
            if (st.color) span.style.color = st.color;
            if (st.bold === true) span.style.fontWeight = '700';
            if (st.bold === false) span.style.fontWeight = '400';
            if (typeof st.scale === 'number') span.style.fontSize = st.scale + 'em';
        }
        return;
    }
}

function buildInner(inner, text, elList, elStyles) {
    var lines = String(text || '').split('\n');
    for (var li = 0; li < lines.length; li++) {
        if (li > 0) inner.appendChild(document.createElement('br'));
        var parts = lines[li].split(/(<[a-zA-Z][a-zA-Z0-9.]*>)/);
        for (var pi = 0; pi < parts.length; pi++) {
            var p = parts[pi];
            if (!p) continue;
            var m = p.match(/^<([a-zA-Z][a-zA-Z0-9.]*)>$/);
            if (m && isKnownElement(m[1])) {
                var span = document.createElement('span');
                span.setAttribute('data-el', m[1]);
                applyElStyle(span, m[1], elStyles);
                inner.appendChild(span);
                elList.push({ el: span, name: m[1] });
            } else {
                // Unknown elements render visibly (⟨name⟩) rather than vanishing —
                // the editor relies on this to flag typos.
                inner.appendChild(document.createTextNode(m ? '⟨' + m[1] + '⟩' : p));
            }
        }
    }
}

// Only these props may differ between a cell's base and its conditional
// variants; structural props (size/align/weight) stay base-only so a variant
// can never reflow the layout, only re-emphasise it.
var VARIANT_PROPS = ['text', 'color', 'bg', 'bold', 'opacity', 'glow'];

// Named fonts: key → CSS stack. A layout carries the KEY, never a raw
// font-family string — the same rule as image paths and QR targets: a layout
// is a shareable document, so it names looks this engine defines rather than
// carrying CSS of its own (the server sanitizer enforces the same list).
// Two tiers, one contract. The first eight are system faces every device
// already has; the rest are BUNDLED woff2 files (www/fonts/ via fonts.css,
// same-origin so the closed CSP covers them). Either way each stack ends in
// faces of the same SHAPE, so text painted before a webfont arrives — or on
// a device that never gets it — still reads as the intended kind of letter.
var FONTS = {
    serif:     "Georgia, 'Times New Roman', serif",
    mono:      "Consolas, Menlo, 'Courier New', monospace",
    condensed: "'Arial Narrow', 'Helvetica Condensed', sans-serif-condensed, sans-serif",
    wide:      "Verdana, Geneva, Tahoma, sans-serif",
    heavy:     "'Arial Black', 'Segoe UI Black', sans-serif",
    impact:    "Impact, Haettenschweiler, 'Arial Black', sans-serif",
    script:    "'Segoe Script', 'Brush Script MT', cursive",
    comic:     "'Comic Sans MS', 'Chalkboard SE', 'Comic Neue', cursive",
    // Bundled (fonts.css) — display faces picked for a tournament wall:
    // condensed scoreboard caps, a heavy poster face, a 7-segment clock,
    // luxury casino serifs, a saloon western, a neon sign, a brush script.
    bebas:     "'Bebas Neue', 'Arial Narrow', sans-serif",
    oswald:    "Oswald, 'Arial Narrow', sans-serif",
    anton:     "Anton, 'Arial Black', sans-serif",
    orbitron:  "Orbitron, 'Segoe UI', sans-serif",
    digital:   "'DSEG7', Consolas, monospace",
    cinzel:    "Cinzel, Georgia, serif",
    playfair:  "'Playfair Display', Georgia, serif",
    rye:       "Rye, Georgia, serif",
    monoton:   "Monoton, 'Arial Black', sans-serif",
    lobster:   "Lobster, 'Segoe Script', cursive"
};

// Apply the emphasis props of `spec` to the element, clearing any the spec
// omits so a variant switching off leaves no residue.
function applyEmphasis(el, spec) {
    el.style.color = spec.color || '';
    // backgroundColor, never the `background` shorthand: the shorthand resets
    // background-image, silently erasing a box's own plate art on the first
    // update pass — the same trap the chip discs hit.
    el.style.backgroundColor = spec.bg || '';
    el.style.fontWeight = spec.bold ? '700' : '';
    el.style.opacity = spec.opacity !== undefined ? String(spec.opacity) : '';
    // The halo follows the variant like the colour does. The frame glow only
    // where the cell draws a frame; an unframed cell leaves box-shadow alone.
    el.style.textShadow = glowText(spec.glow);
    if (el.style.borderStyle) el.style.boxShadow = glowBox(spec.glow);
}

// Only same-origin timer-layout upload paths are allowed as image sources;
// anything else (external URL, another feature's upload, javascript:, …) is
// dropped. The server sanitizer enforces the same rule.
function safeImageSrc(v) {
    if (typeof v !== 'string') return null;
    // Uploads, or the repo's own timer artwork (built-in layouts ship theirs
    // as static files). Both same-origin, both closed lists of writers.
    return (/^\/uploads\/timer_layouts\/[A-Za-z0-9._-]{1,120}$/.test(v)
         || /^\/img\/timer_beta\/[a-z0-9._-]{1,80}$/.test(v)) ? v : null;
}

// A direct media URL: HLS (.m3u8) or a plain file, from ANY https host. These
// get a <video>, not an iframe — an iframe would download the file or show bare
// browser chrome. No allowlist on purpose: a host picks the source for their own
// game without waiting on an admin. Nothing is given away by that, because the
// URL only becomes a <video> src and CSP media-src already allows any https
// origin. Tested against the PATHNAME, not the whole URL, so a provider link
// that merely mentions .mp4 in a query string still takes the embed path.
function mediaStreamUrl(raw) {
    if (!raw) return '';
    var u;
    try { u = new URL(String(raw).trim()); } catch (e) { return ''; }
    // https ONLY, matching pk_lo_stream_url exactly. This used to accept http
    // and silently rewrite it to https, which told the author their link was
    // fine while the server rejected the very same string on save. It was also
    // wishful: a host serving plain http usually has no https listener at all,
    // so the rewritten URL could not have played either.
    if (u.protocol !== 'https:') return '';
    if (!/\.(m3u8|mp4|m4v|webm)$/i.test(u.pathname)) return '';
    return u.toString();
}


/* Keeping several screens showing the SAME MOMENT.
 *
 * Two browsers opening one HLS stream each join at whatever segment boundary
 * they happen to land on and then hold that offset forever, so a second display
 * sits visibly behind the first. hls.js cannot fix this on its own: it steers
 * toward ITS OWN view of the live edge, which is a per-client notion, and it
 * ignores any gap inside its tolerance.
 *
 * The shared reference is #EXT-X-PROGRAM-DATE-TIME, which hls-game.service emits
 * on every segment. It stamps each segment with an absolute wall-clock time, so
 * every screen can steer toward `now - TB_SYNC_TARGET_MS` instead of toward its
 * own arrival time. Screens then converge on each other rather than merely on
 * "live", and a display that rebuffers catches back up instead of falling behind
 * for the rest of the night.
 *
 * Corrections are gentle by default: a small drift is closed by nudging
 * playbackRate, which is invisible, and only a real dislocation earns a seek.
 */
var TB_SYNC_TARGET_MS = 8000;   // where every screen aims to sit behind wall clock
var TB_SYNC_DEAD_MS   = 400;    // close enough; leave it alone
var TB_SYNC_SEEK_MS   = 5000;   // past this it is a dislocation, not drift: jump
var TB_SYNC_SANE_MS   = 120000; // beyond this, distrust the input rather than act
var TB_SYNC_EVERY_MS  = 2000;

// Wall-clock time of the frame on screen right now, or null when the stream
// carries no PDT. hls.js exposes it directly; Safari plays HLS natively and
// instead offers the stream's start date, which currentTime is an offset from.
function tbProgramDate(vid, h) {
    if (h && h.playingDate) return h.playingDate;
    if (typeof vid.getStartDate === 'function') {
        var start = vid.getStartDate();
        var t = start && start.getTime ? start.getTime() : NaN;
        if (!isNaN(t)) return new Date(t + vid.currentTime * 1000);
    }
    return null;
}

// Steer one element toward the shared target. Returns the interval id so the
// cache sweep can stop it when the element is disposed.
function tbStartLiveSync(vid, h) {
    try { vid.preservesPitch = true; } catch (e) {}
    return setInterval(function () {
        if (vid.paused || vid.readyState < 2 || !vid.isConnected) return;
        var pd = tbProgramDate(vid, h);
        if (!pd) return;
        // Positive drift = we are BEHIND the target and must move forward.
        var drift = (Date.now() - TB_SYNC_TARGET_MS) - pd.getTime();

        // A device whose clock is wrong, or a stale PDT, produces a huge figure.
        // Chasing it would seek endlessly and look far worse than the drift we
        // set out to fix, so treat it as "no usable reference" and stand down.
        if (!isFinite(drift) || Math.abs(drift) > TB_SYNC_SANE_MS) {
            if (vid.playbackRate !== 1) { try { vid.playbackRate = 1; } catch (e) {} }
            return;
        }

        if (Math.abs(drift) > TB_SYNC_SEEK_MS) {
            var want = vid.currentTime + drift / 1000;
            var sk = vid.seekable;
            if (sk && sk.length) {
                // Never seek outside what is actually buffered/available, or the
                // element stalls instead of catching up.
                want = Math.min(Math.max(want, sk.start(0) + 0.5),
                                sk.end(sk.length - 1) - 0.5);
            }
            if (isFinite(want) && Math.abs(want - vid.currentTime) > 0.25) {
                try { vid.currentTime = want; } catch (e) {}
            }
            try { vid.playbackRate = 1; } catch (e) {}
            return;
        }

        if (Math.abs(drift) <= TB_SYNC_DEAD_MS) {
            if (vid.playbackRate !== 1) { try { vid.playbackRate = 1; } catch (e) {} }
            return;
        }
        // Proportional nudge. Deliberately small: pitch is corrected, so this is
        // inaudible, and closing a couple of seconds over ~20s is imperceptible
        // where a seek would be a visible jolt.
        var rate = 1 + Math.max(-0.05, Math.min(0.08, drift / 15000));
        try { vid.playbackRate = rate; } catch (e) {}
    }, TB_SYNC_EVERY_MS);
}

// Point a <video> at a source, bringing hls.js in for .m3u8 where the browser
// has no native HLS. Safari (and iOS in general) plays HLS directly, so it
// never loads the library. Live position is steered by tbStartLiveSync() against
// the stream's PROGRAM-DATE-TIME, so several screens agree with each other and
// not merely with their own idea of the live edge.
// hls.js is loaded on first use, not with the page. attachHls() returns at once
// with a handle whose destroy() works before or after the library arrives; the
// buildCell() caller keeps it in videoCache and only ever calls destroy().
var tbHlsLib = null;
function tbLoadHls() {
    if (window.Hls) return Promise.resolve(window.Hls);
    if (tbHlsLib) return tbHlsLib;
    tbHlsLib = new Promise(function (resolve) {
        var s = document.createElement('script');
        s.src = window.TB_HLS_URL || '/vendor/hls.min.js';
        s.onload = function () { resolve(window.Hls || null); };
        s.onerror = function () { resolve(null); };   // native fallback below
        document.head.appendChild(s);
    });
    return tbHlsLib;
}
function attachHls(vid, src) {
    if (!/\.m3u8(\?|$)/i.test(src)) { vid.src = src; return; }
    if (window.Hls) return attachHlsNow(vid, src);
    var handle = {
        h: null, dead: false,
        destroy: function () { this.dead = true; if (this.h) this.h.destroy(); }
    };
    tbLoadHls().then(function () {
        if (handle.dead) return;
        handle.h = attachHlsNow(vid, src) || null;
        // The first play() ran before there was a source; try again now, with
        // the same sound-first, muted-if-refused handling.
        if (vid.paused && vid.isConnected) tbTryPlay(vid);
    });
    return handle;
}
function attachHlsNow(vid, src) {
    // hls.js FIRST, native only as the fallback — hls.js's own documented order,
    // and it must be this way round. Chromium answers "maybe" to
    // canPlayType('application/vnd.apple.mpegurl'), which is truthy, but cannot
    // actually demux HLS: handing it the .m3u8 direct produced
    // DEMUXER_ERROR_COULD_NOT_PARSE and "The element has no supported sources",
    // so testing canPlayType first silently routed every Chrome and Edge display
    // into a player that can never start. Safari was the only browser the cell
    // ever worked in. Where MSE is genuinely absent — iOS, which has no MSE for
    // video — isSupported() is false and the native path below still runs.
    if (!window.Hls || !window.Hls.isSupported()) {
        vid.src = src;
        if (vid.canPlayType('application/vnd.apple.mpegurl')) {
            vid._tbSync = tbStartLiveSync(vid, null);
        }
        return;
    }
    var h = new window.Hls({
        lowLatencyMode: true,
        backBufferLength: 30,
        liveSyncDurationCount: 3,
        // 1 disables hls.js's own catch-up. It steers toward this client's live
        // edge, which pulls AGAINST the wall-clock target the screens share, and
        // two controllers fighting over playbackRate never settles.
        maxLiveSyncPlaybackRate: 1
    });
    // A display runs unattended for hours, so a blip must not end the night.
    // These are hls.js's own documented recoveries; only an unrecoverable
    // error tears the instance down.
    h.on(window.Hls.Events.ERROR, function (evt, data) {
        if (!data || !data.fatal) return;
        if (data.type === window.Hls.ErrorTypes.NETWORK_ERROR) { h.startLoad(); }
        else if (data.type === window.Hls.ErrorTypes.MEDIA_ERROR) { h.recoverMediaError(); }
        else { try { h.destroy(); } catch (e) {} }
    });
    h.loadSource(src);
    h.attachMedia(vid);
    vid._tbSync = tbStartLiveSync(vid, h);
    return h;
}

/* A <video> must SURVIVE buildScreen().
 *
 * buildScreen() wipes the tree and rebuilds it on every screen change: cycling,
 * a break screen, a trigger takeover. Rebuilding a video cell from scratch each
 * time meant a fresh element, a fresh hls.js, a fresh manifest fetch — the
 * stream visibly restarted every few minutes and any unmute the host had done
 * was lost with the old element. So elements are cached by source and re-parented
 * into the new tree instead of recreated, and the sweep below disposes only the
 * ones the new screen genuinely dropped. */
var videoCache = {};

// The host's sound choice, remembered per device. Mirrors the classic timer's
// gn.muteStreamDuringAlarms convention. Default UNMUTED: a stream nobody can
// hear is not what anyone put on the display for.
// Key is versioned (…2) on purpose. Before v0.2117 an autoplay-forced mute was
// written here as though the host had chosen it, so any device that opened a
// stream in that window carries a poisoned `true` that would keep the sound off
// forever — and the gesture unmute correctly refuses to override a stored
// preference, so it could never heal itself. Reading a new key retires those
// values without asking anyone to clear site data; the old one is deleted on
// sight so it does not linger.
function tbStreamMutePref() {
    try {
        localStorage.removeItem('gn.tbStreamMuted');
        return localStorage.getItem('gn.tbStreamMuted2') === 'true';
    } catch (e) { return false; }
}
function tbSetStreamMutePref(m) {
    try { localStorage.setItem('gn.tbStreamMuted2', m ? 'true' : 'false'); } catch (e) {}
}
// The level as well as the switch. Now that the alarm ramps rather than mutes,
// a host who turned the stream down to sit under table talk should find it
// there next time instead of back at full.
// Versioned alongside the mute key, and for the same reason: a level captured
// mid-fade or during a forced mute could be stored as 0, which looks identical
// to a muted stream but is NOT cleared by unmuting, so it would survive every
// fix above. A stored 0 is also treated as unset — nobody deliberately sets a
// stream to silent-but-unmuted, and reading it back as full volume is the
// recoverable choice.
function tbStreamVolPref() {
    var v;
    try {
        localStorage.removeItem('gn.tbStreamVolume');
        v = parseFloat(localStorage.getItem('gn.tbStreamVolume2'));
    } catch (e) { v = NaN; }
    return (isNaN(v) || v <= 0 || v > 1) ? 1 : v;
}
function tbSetStreamVolPref(v) {
    try { localStorage.setItem('gn.tbStreamVolume2', String(Math.max(0, Math.min(1, v)))); } catch (e) {}
}

// Autoplay WITH sound needs user activation, and a display that has been
// clicked (Start) usually has it. Ask for sound first and fall back to muted
// only if the browser actually refuses, rather than assuming it will.
// True only while autoplay policy is forcing a mute on us. The preference
// listener checks it for the same reason it checks STREAM_MUTED_BY_ALARM:
// without it, the browser's refusal to autoplay with sound gets written down as
// "the host wants this muted", and every later load starts silent for good.
var STREAM_FORCING_MUTE = false;

function tbTryPlay(vid) {
    var p;
    try { p = vid.play(); } catch (e) { return; }
    if (p && p.catch) {
        p.catch(function (err) {
            // Only an autoplay-policy refusal means "not allowed with sound".
            // Anything else (no source attached yet while hls.js is still
            // loading, an aborted load) must not be taken as one, or the
            // stream is muted for no reason; play is retried once it attaches.
            if (err && err.name && err.name !== 'NotAllowedError') return;
            if (!vid.muted) {
                // A page that has never been clicked has no user activation, so
                // autoplay WITH SOUND is refused. Fall back to muted rather than
                // showing a frozen frame, mark it, and let the first tap on the
                // display restore the sound (see tbArmUnmuteOnGesture).
                STREAM_FORCING_MUTE = true;
                vid.muted = true;
                vid.dataset.autoMuted = '1';
                STREAM_FORCING_MUTE = false;
                var q; try { q = vid.play(); } catch (e) { return; }
                if (q && q.catch) q.catch(function () {});
            }
        });
    }
}

/* Give the host their sound back on the first real interaction.
 *
 * Autoplay policy only blocks sound BEFORE the page has been interacted with;
 * once it has, unmuting is allowed. A timer display is always touched (the host
 * starts the clock), so binding one listener turns "always starts muted" into
 * "muted for the first few seconds". Only videos WE muted are touched, and only
 * when the stored preference actually asks for sound. */
var _unmuteArmed = false;
function tbArmUnmuteOnGesture() {
    if (_unmuteArmed) return;
    _unmuteArmed = true;
    var go = function () {
        if (tbStreamMutePref()) return;      // the host chose silence; respect it
        videoFrames.forEach(function (v) {
            if (v.tagName !== 'VIDEO' || v.dataset.autoMuted !== '1') return;
            // Marker first: unmuting here IS the host getting what they asked
            // for, so the resulting volumechange should be recorded normally.
            delete v.dataset.autoMuted;
            v.muted = false;
            try { v.volume = tbStreamVolPref(); } catch (e) {}
            if (v.paused) { var q; try { q = v.play(); } catch (e) {} if (q && q.catch) q.catch(function () {}); }
        });
    };
    ['pointerdown', 'touchend', 'keydown'].forEach(function (evt) {
        document.addEventListener(evt, go, { passive: true });
    });
}

// Dispose cached players the rebuilt tree no longer contains. Anything still
// connected is on screen and must keep playing untouched.
function sweepVideoCache() {
    Object.keys(videoCache).forEach(function (k) {
        var rec = videoCache[k];
        if (rec.el && rec.el.isConnected) {
            if (rec.el.paused) tbTryPlay(rec.el);
            return;
        }
        // The sync loop outlives the element unless it is stopped here: it holds
        // a reference to the <video>, so leaving it running leaks the element
        // and keeps ticking against a player that no longer exists.
        if (rec.el && rec.el._tbSync) { clearInterval(rec.el._tbSync); rec.el._tbSync = null; }
        if (rec.hls) { try { rec.hls.destroy(); } catch (e) {} }
        delete videoCache[k];
    });
}

// Normalize a user-pasted streaming URL into a safe embed URL — the classic
// timer's normalizeStreamUrl, ported verbatim so the two timers accept the
// same links. Returns '' for anything unrecognised so the iframe stays blank
// (dashed placeholder) rather than loading an arbitrary cross-origin page.
// The server sanitizer (pk_lo_stream_url) enforces the same host list on
// save; the global CSP frame-src is the third, browser-enforced copy. Twitch
// needs a parent= matching the embedding hostname — sourced from
// location.hostname so it works in dev (localhost) and prod without settings.
function normalizeStreamUrl(raw) {
    if (!raw) return '';
    raw = String(raw).trim();
    var u;
    try { u = new URL(raw); } catch (e) { return ''; }
    if (u.protocol !== 'https:' && u.protocol !== 'http:') return '';
    var h = u.hostname.replace(/^www\./, '').toLowerCase();
    // YouTube — full watch URL, short youtu.be, embed/, live/, shorts/.
    // `?enablejsapi=1` lets this page postMessage mute/unmute commands —
    // used by the alarm-mute feature.
    var YT = 'https://www.youtube-nocookie.com/embed/';
    var YT_PARAMS = '?enablejsapi=1';
    if (h === 'youtube.com' || h === 'm.youtube.com' || h === 'music.youtube.com') {
        var v = u.searchParams.get('v');
        if (v) return YT + encodeURIComponent(v) + YT_PARAMS;
        var m = u.pathname.match(/^\/(?:embed|live|shorts)\/([\w-]{6,})/);
        if (m) return YT + m[1] + YT_PARAMS;
    }
    if (h === 'youtu.be') {
        var id = u.pathname.replace(/^\//, '').split('/')[0];
        if (id) return YT + encodeURIComponent(id) + YT_PARAMS;
    }
    // YouTube TV — try the /watch/<id> as a regular embed; live/subscription
    // content won't play inside the iframe, but shared VOD will.
    if (h === 'tv.youtube.com') {
        var mtv = u.pathname.match(/^\/watch\/([\w-]{6,})/);
        if (mtv) return YT + mtv[1] + YT_PARAMS;
    }
    if (h === 'youtube-nocookie.com') {
        if (raw.indexOf('enablejsapi=') === -1) {
            return raw + (raw.indexOf('?') === -1 ? '?' : '&') + 'enablejsapi=1';
        }
        return raw;
    }
    // Twitch — first path segment is the channel name.
    if (h === 'twitch.tv') {
        var ch = u.pathname.replace(/^\//, '').split('/')[0];
        if (ch) return 'https://player.twitch.tv/?channel=' + encodeURIComponent(ch)
            + '&parent=' + encodeURIComponent(location.hostname || 'localhost');
    }
    if (h === 'player.twitch.tv') {
        u.searchParams.set('parent', location.hostname || 'localhost');
        return u.toString();
    }
    // Vimeo — extract the numeric video ID and use player.vimeo.com.
    if (h === 'vimeo.com') {
        var vparts = u.pathname.split('/').filter(Boolean);
        for (var vi = vparts.length - 1; vi >= 0; vi--) {
            if (/^\d{5,}$/.test(vparts[vi])) {
                return 'https://player.vimeo.com/video/' + vparts[vi];
            }
        }
    }
    if (h === 'player.vimeo.com') return raw;
    // Kick — channel URL; embed lives at player.kick.com/<channel>.
    if (h === 'kick.com') {
        var kch = u.pathname.replace(/^\//, '').split('/')[0];
        if (kch) return 'https://player.kick.com/' + encodeURIComponent(kch);
    }
    if (h === 'player.kick.com') return raw;
    // Prime Video — best-effort pass-through; Amazon usually refuses framing.
    if (h === 'primevideo.com' || h === 'amazon.com' || h.endsWith('.amazon.com')) {
        return raw;
    }
    // Admin-allowlisted custom hosts (Settings → General). Forced to https —
    // an http embed would be mixed-content blocked. Must stay in sync with
    // the CSP frame-src built in auth.php.
    var rawHost = u.hostname.toLowerCase();
    var extra = window.TB_STREAM_HOSTS || [];
    for (var ei = 0; ei < extra.length; ei++) {
        var pat = String(extra[ei]).toLowerCase();
        var hit = (pat.indexOf('*.') === 0) ? rawHost.endsWith(pat.slice(1)) : (rawHost === pat);
        if (hit) { u.protocol = 'https:'; return u.toString(); }
    }
    // Unknown host — render nothing (safer than allowing arbitrary embeds).
    return '';
}

function buildCell(spec) {
    var el = document.createElement('div');
    el.className = 'tb-cell';
    var inner = document.createElement('div');
    inner.className = 'tb-cell-inner';
    el.appendChild(inner);

    // Image cell: an <img> filling the box. src is validated; never innerHTML.
    var imgSrc = safeImageSrc(spec.image);
    if (imgSrc) {
        el.classList.add('tb-cell-img');
        var img = document.createElement('img');
        img.src = imgSrc;
        img.alt = '';
        img.className = 'tb-img' + (spec.imageFit === 'cover' ? ' tb-img-cover' : '');
        inner.appendChild(img);
    }

    // Chip legend: the denominations in play, each as a coloured disc with its
    // value — the thing everyone asks at colour-up. A cell type rather than a
    // text element because it is DOM (coloured discs), not a string; the values
    // themselves still land via textContent.
    if (spec.chips) {
        el.classList.add('tb-cell-chips');
        chipCells.push({ el: el, inner: inner, drawn: null });
    }

    // Final-table seat map: the layout says WHERE the table sits, the game
    // says who is in which seat. A cell type for the same reason chips is —
    // it draws DOM (a felt, seats, avatars), not a string.
    if (spec.seats) {
        el.classList.add('tb-cell-seats');
        seatCells.push({ el: el, inner: inner, spec: spec, drawn: null });
    }

    // Payout table: every paid place as a row (place, dotted leader, reward).
    // DOM for the same reason chips is: the leader is a drawn line, not text.
    // The places come from the game; the layout only says where and how big.
    if (spec.payouts) {
        el.classList.add('tb-cell-payouts');
        payoutCells.push({ el: el, inner: inner, spec: spec, drawn: null });
    }

    // Players list: everyone who bought in, the field first and then the
    // knocked-out with their finishing place. DOM like payouts (an avatar disc
    // per row); the names and places come from the game, the layout only says
    // where, how big and which columns.
    if (spec.players) {
        el.classList.add('tb-cell-players');
        if (spec.playersLayout === 'grid') el.classList.add('tb-pl-grid');
        playerCells.push({ el: el, inner: inner, spec: spec, drawn: null });
    }

    // QR cell: a code another screen scans to join this display.
    //
    // The URL is built HERE from the session's own remote_key — never from
    // anything the layout author typed. A layout is a shareable document, so an
    // author-supplied QR payload would be a phishing primitive aimed at a wall
    // of screens: what people scan has to be decided by the app, not the file.
    // `qr` therefore names a target from a whitelist; it carries no content.
    if (spec.qr) {
        el.classList.add('tb-cell-qr');
        var qimg = document.createElement('img');
        qimg.className = 'tb-qr';
        qimg.alt = 'QR code to open this timer on another screen';
        inner.appendChild(qimg);
        qrCells.push({ el: el, img: qimg, target: spec.qr, drawn: null });
    }

    // Streaming video cell: an <iframe> filling the box — the classic timer's
    // stream panel as a layout cell. The layout stores the RAW pasted URL;
    // the iframe only ever loads what normalizeStreamUrl() built from it, so
    // an unrecognised host draws the dashed placeholder instead of an embed
    // (CSP frame-src would refuse it anyway — belt and braces). The src is an
    // attribute assignment, never innerHTML.
    if ('video' in spec) {
        el.classList.add('tb-cell-video');
        // A direct media URL (HLS or a file) becomes a real player; anything
        // else is a provider embed and goes in an iframe below.
        var mSrc = mediaStreamUrl(spec.video);
        var vSrc = mSrc ? '' : normalizeStreamUrl(spec.video);
        if (mSrc) {
            var rec = videoCache[mSrc], vid;
            if (rec && rec.el) {
                // Already playing from an earlier screen: re-parent it, do not
                // rebuild it. Moving the node keeps the buffer and the sound.
                vid = rec.el;
            } else {
                vid = document.createElement('video');
                vid.className = 'tb-video';
                vid.autoplay = true;
                // `controls` is how the host changes sound on the TV; the iframe
                // path gets that from the provider's own player.
                vid.controls = true;
                vid.muted = tbStreamMutePref();
                try { vid.volume = tbStreamVolPref(); } catch (e) {}
                vid.setAttribute('playsinline', '');
                rec = videoCache[mSrc] = { el: vid, hls: attachHls(vid, mSrc) };
                // Remember what the host chose, so it survives the next rebuild
                // AND the next page load. Ignored while the alarm holds the
                // channel, or ducking would be recorded as an intentional mute.
                vid.addEventListener('volumechange', function () {
                    // Neither the alarm's ramp nor an autoplay-forced mute is the
                    // host expressing a preference; recording either makes the
                    // stream come back silent forever.
                    //
                    // The autoMuted MARKER does that job rather than a flag,
                    // because volumechange fires asynchronously: a flag set and
                    // cleared around the assignment is already false again by the
                    // time this runs. The marker survives until the gesture
                    // handler clears it, which is exactly the window we need.
                    if (STREAM_MUTED_BY_ALARM || STREAM_FORCING_MUTE) return;
                    if (vid.dataset.autoMuted === '1') return;
                    tbSetStreamMutePref(vid.muted);
                    tbSetStreamVolPref(vid.volume);
                });
                tbArmUnmuteOnGesture();
            }
            if (window.TB_EMBED) vid.style.pointerEvents = 'none';
            inner.appendChild(vid);
            videoFrames.push(vid);
        } else if (vSrc) {
            var ifr = document.createElement('iframe');
            ifr.className = 'tb-video';
            ifr.src = vSrc;
            ifr.setAttribute('frameborder', '0');
            ifr.setAttribute('allow', 'autoplay; encrypted-media; picture-in-picture; fullscreen');
            ifr.setAttribute('allowfullscreen', '');
            // In the editor preview the iframe must not swallow the click
            // that selects its cell (direct manipulation) — and nobody
            // operates the video from inside the editor anyway.
            if (window.TB_EMBED) ifr.style.pointerEvents = 'none';
            inner.appendChild(ifr);
            videoFrames.push(ifr);
        } else {
            // No/unrecognised URL: a visible stub, same idea as tb-qr-empty —
            // the editor needs to see the cell's footprint, never a blank.
            el.classList.add('tb-video-empty');
        }
    }

    // Scrolling: the inner is re-parented into a TRACK, which is what moves.
    // The animation lives on the track and the track is never replaced, so
    // the content can be re-cloned (syncScroll) without restarting the loop.
    // Off for fit cells (fit means fill the box, nothing to overflow), for the
    // DOM cell kinds that draw their own thing, and when the viewer asked
    // their device for reduced motion (see reduceMotion above).
    var scroll = (spec.scroll === 'up' || spec.scroll === 'left') && !spec.fit && !reduceMotion
              && !imgSrc && !spec.qr && !spec.chips && !spec.seats && !('video' in spec) ? spec.scroll : null;
    var track = null;
    if (scroll) {
        track = document.createElement('div');
        track.className = 'tb-scroll-track';
        el.classList.add('tb-scroll-' + scroll);
        el.appendChild(track);
        track.appendChild(inner);   // rec.inner stays the content node everything else touches
    }

    // Structural / base-only styling, set once.
    if (spec.fit) el.classList.add('tb-fit');
    else el.style.fontSize = (spec.size || 2.4) + 'vh';
    if (spec.pad) el.style.padding = spec.pad;
    // Cell-level border. Static on purpose (border is not a VARIANT_PROP, so
    // applyEmphasis never clears it). The sanitizer has always preserved
    // `border` on cells, but nothing painted it — a cell border only rendered
    // when the author happened to put it on the node wrapper instead.
    if (spec.border) el.style.border = spec.border;
    if (spec.radius) el.style.borderRadius = spec.radius;
    if (spec.ring) mountRing(el, spec.ring);
    applyBoxImage(el, spec);
    // As a RATIO of the cell's font, not a fixed vh: capCell() shrinks
    // overflowing text by font-size, and discs pinned in vh would ignore the
    // shrink and overflow the bar on a narrow screen while their numbers
    // dutifully got smaller beside them.
    if (spec.chipSize) el.style.setProperty('--tb-chip-disc', (spec.chipSize / (spec.size || 2.4)).toFixed(3) + 'em');
    // The digit boxes (.tb-dg) read the spacing back as --tb-ls, so a spaced
    // clock keeps its gaps: letter-spacing lands inside each box, after the
    // digit, and the box has to be that much wider to hold it.
    if (spec.spacing) { el.style.letterSpacing = spec.spacing; el.style.setProperty('--tb-ls', spec.spacing); }
    // Base-only like size/align: a font swap changes metrics, so it must not
    // arrive via a variant and reflow the layout mid-game.
    if (spec.font && FONTS[spec.font]) el.style.fontFamily = FONTS[spec.font];
    // A ticker's track must start at the left edge whatever the alignment says
    // (the stylesheet pins it too; this keeps the inline style from arguing).
    if (spec.align === 'left')  { if (scroll !== 'left') el.style.justifyContent = 'flex-start'; el.style.textAlign = 'left'; }
    if (spec.align === 'right') { if (scroll !== 'left') el.style.justifyContent = 'flex-end';   el.style.textAlign = 'right'; }
    if (spec.clockColors) clockCells.push(el);

    var rec = {
        el: el, inner: inner, spec: spec, isImage: !!imgSrc || !!spec.qr || !!spec.chips || !!spec.seats || !!spec.payouts || !!spec.players || ('video' in spec),
        variants: Array.isArray(spec.variants) ? spec.variants : [],
        elSpans: [], lastText: null, lastVariant: -2, isFit: !!spec.fit,
        scroll: scroll, track: track, clone: null, scrollKey: null
    };
    allCells.push(rec);
    if (spec.fit) fitCells.push(rec);
    return el;
}

// Shared named styles: layout-level name → visual-prop map; cells opt in via
// style:"name". Merge order: shared props under the cell's own (cell wins).
// Only visual props transfer — text/when/variants/image stay per-cell.
var sharedStyles = {};
var SHARED_KEYS = ['size', 'fit', 'color', 'bg', 'bold', 'pad', 'align', 'opacity', 'spacing', 'font', 'glow', 'radius'];

function withSharedStyle(spec) {
    var st = (spec && typeof spec.style === 'string') ? sharedStyles[spec.style] : null;
    if (!st || typeof st !== 'object') return spec;
    var merged = {};
    for (var i = 0; i < SHARED_KEYS.length; i++) {
        if (st[SHARED_KEYS[i]] !== undefined) merged[SHARED_KEYS[i]] = st[SHARED_KEYS[i]];
    }
    for (var k in spec) if (Object.prototype.hasOwnProperty.call(spec, k)) merged[k] = spec[k];
    return merged;
}

function buildNode(node, path) {
    var el;
    if (node.cell) {
        el = buildCell(withSharedStyle(node.cell));
        applyBox(el, node);
    } else {
        var kids = node.row || node.col || [];
        el = document.createElement('div');
        el.className = node.row ? 'tb-row' : 'tb-col';
        applyBox(el, node);
        for (var i = 0; i < kids.length; i++) el.appendChild(buildNode(kids[i], path.concat(i)));
        // A container's `when` hides the whole row/column, space and all: the
        // flex item leaves the layout and its siblings absorb the share.
        if (node.when !== undefined) whenBoxes.push({ el: el, when: node.when, shown: null });
    }
    // The node's address in the layout tree ("2.0.1"): the editor selects,
    // highlights and edits through these.
    el.setAttribute('data-path', path.join('.'));
    return el;
}

var CURRENT_LAYOUT = null;   // normalized {screens:[...]}
var activeScreen = -1;       // index currently built into the DOM
var forceScreen = null;      // editor pins a screen; null = auto by condition
var _building = false;       // guards against updateAll re-entrancy while building

// A layout is either single-screen ({bg, root}) or multi-screen
// ({screens:[{name, when, bg, root}]}). Normalize to the screens form so the
// renderer only deals with one shape. Screens are scanned in order; the first
// whose condition matches wins, and a screen with no `when` is the default.
function normalizeScreens(layout) {
    if (layout && Array.isArray(layout.screens) && layout.screens.length) return layout;
    // customElements / styles / triggers are layout-level; carry them across.
    return {
        screens: [{ name: 'Main', bg: layout ? layout.bg : null, root: layout ? layout.root : { col: [] } }],
        customElements: layout ? layout.customElements : undefined,
        styles: layout ? layout.styles : undefined,
        triggers: layout ? layout.triggers : undefined
    };
}

// Rotation state for `cycle` screens. Session-only; reset on layout load.
var _cycScreen = -1;   // screen index the rotation is currently showing
var _cycSince = 0;     // when it was entered (ms epoch)

function pickScreen() {
    var scr = CURRENT_LAYOUT.screens;
    if (forceScreen !== null && scr[forceScreen]) return forceScreen;
    var matching = [];
    for (var i = 0; i < scr.length; i++) {
        if (scr[i].when === undefined || scr[i].when === null || matchCond(scr[i].when)) matching.push(i);
    }
    if (!matching.length) return scr.length - 1;
    var first = matching[0];
    // Cycling: only when the screen that WOULD win opts in. That keeps a
    // no-cycle screen ordered first (Break) absolute: it interrupts any
    // rotation for as long as its condition matches.
    if (!(scr[first].cycle > 0)) { _cycScreen = -1; return first; }
    var set = matching.filter(function (ix) { return scr[ix].cycle > 0; });
    if (set.length < 2) { _cycScreen = -1; return first; }
    var now = Date.now();
    var pos = set.indexOf(_cycScreen);
    if (pos === -1) { _cycScreen = set[0]; _cycSince = now; }           // (re)enter the rotation
    else if (now - _cycSince >= scr[_cycScreen].cycle * 1000) {
        _cycScreen = set[(pos + 1) % set.length];                       // dwell over → next
        _cycSince = now;
    }
    return _cycScreen;
}

function buildScreen(idx) {
    _building = true;
    activeScreen = idx;
    customEls = customElementMap(CURRENT_LAYOUT && CURRENT_LAYOUT.customElements);
    sharedStyles = (CURRENT_LAYOUT && CURRENT_LAYOUT.styles && typeof CURRENT_LAYOUT.styles === 'object')
        ? CURRENT_LAYOUT.styles : {};
    rebuildElementIndex();
    var screen = CURRENT_LAYOUT.screens[idx] || { root: { col: [] } };
    fitCells = []; clockCells = []; allCells = []; whenBoxes = []; qrCells = []; chipCells = []; seatCells = []; videoFrames = []; payoutCells = []; playerCells = []; ringNodes = [];
    root.textContent = '';
    root.style.background = '';
    root.style.backgroundImage = '';
    if (screen.bg) {
        root.style.background = screen.bg.gradient
            ? 'linear-gradient(160deg, ' + screen.bg.gradient[0] + ', ' + screen.bg.gradient[1] + ')'
            : (screen.bg.color || '#000');
        // Background image sits over the colour/gradient (validated same-origin).
        var bgImg = safeImageSrc(screen.bg.image);
        if (bgImg) {
            root.style.backgroundImage = 'url("' + bgImg + '")';
            root.style.backgroundSize = screen.bg.imageFit === 'contain' ? 'contain'
                                      : screen.bg.imageFit === 'stretch' ? '100% 100%' : 'cover';
            root.style.backgroundPosition = 'center';
            root.style.backgroundRepeat = 'no-repeat';
        }
    }
    applyAspect();
    var top = buildNode(screen.root || { col: [] }, []);
    top.classList.add('tb-top');
    if (screen.root && screen.root.pad) top.style.padding = screen.root.pad;
    root.appendChild(top);
    _building = false;
    updateAll();
    requestAnimationFrame(fitAll);
    drawQrCells();
    drawChipCells();
    drawSeatCells();
    drawPayoutCells();
    drawPlayerCells();
    // After the tree exists: dispose players this screen dropped, and resume
    // any that were paused by being detached during the rebuild.
    sweepVideoCache();
}

function renderLayoutObj(layout) {
    NUM_SHORT = !!(layout && layout.numbers === 'short');
    CURRENT_LAYOUT = normalizeScreens(layout);
    _cycScreen = -1;   // new layout, new screen indices — restart any rotation
    // New layout, new triggers: drop armed/fired state and cancel any takeover
    // the OLD layout was holding, or its pinned screen index would point into
    // the new layout's screen list.
    if (takeoverTimer) { clearTimeout(takeoverTimer); takeoverTimer = null; forceScreen = null; }
    resetTriggers();
    tbProbeSound();
    buildScreen(pickScreen());
}

function renderLayout(key) {
    renderLayoutObj(LAYOUTS[key] || LAYOUTS.classic);
}

/* ── Update loop ──────────────────────────────────────────────────────── */

// Refresh one element span in place; multiline ones (prizeList) rebuild breaks.
function paintElSpan(t) {
    var v = elementValue(t.name);
    if (v === null) v = '⟨' + t.name + '⟩';
    if (v.indexOf('\n') !== -1) {
        if (t.el.getAttribute('data-multi') !== v) {
            t.el.setAttribute('data-multi', v);
            t.el.textContent = '';
            var ls = v.split('\n');
            for (var j = 0; j < ls.length; j++) {
                if (j > 0) t.el.appendChild(document.createElement('br'));
                t.el.appendChild(document.createTextNode(ls[j]));
            }
        }
    } else if (DIGIT_BOX_ELEMENTS[resolveElement(t.name)]) {
        setDigitBoxes(t.el, v);
    } else if (t.el.textContent !== v) {
        t.el.textContent = v;
    }
}

/* The ticking elements paint each digit in a box one "0" wide (.tb-dg, 1ch),
 * so the text keeps its width whatever the digits say. .tb-cell-inner asks
 * the font for tabular figures, but the request only works where the face
 * has them: of the bundled fonts only Bebas Neue and DSEG7 do, and in
 * Orbitron a 1 is less than half the width of a 0, so 12:31 came out
 * narrower than 12:32 and a centred clock shuffled sideways every second
 * (and a width-limited fit cell re-fitted on top of that). Only the elements
 * that change every second or minute get boxes; a blinds line changes once a
 * level, and boxing its digits would only loosen it. Nodes, never innerHTML. */
var DIGIT_BOX_ELEMENTS = { clock: 1, nextBreak: 1, currentTime: 1, elapsedTime: 1 };
function setDigitBoxes(el, v) {
    if (el.getAttribute('data-dg') === v) return;
    el.setAttribute('data-dg', v);
    el.textContent = '';
    var run = '';
    for (var i = 0; i < v.length; i++) {
        var ch = v.charAt(i);
        if (ch >= '0' && ch <= '9') {
            if (run) { el.appendChild(document.createTextNode(run)); run = ''; }
            var d = document.createElement('span');
            d.className = 'tb-dg';
            d.textContent = ch;
            el.appendChild(d);
        } else run += ch;
    }
    if (run) el.appendChild(document.createTextNode(run));
}

// The active spec for a cell right now: its base, with the first matching
// variant's emphasis props merged over it. Variant index -1 means base only.
function resolveCell(rec) {
    for (var i = 0; i < rec.variants.length; i++) {
        if (matchCond(rec.variants[i].when)) return i;
    }
    return -1;
}

function updateAll() {
    if (typeof syncControls === 'function') syncControls();
    // The chip set can change mid-game (a host edits it in Setup), so the
    // legend belongs on the update path, not only on build. It is keyed on the
    // set's contents and returns immediately when nothing moved.
    drawChipCells();
    drawSeatCells();
    // The payout structure (and the places still open) can change mid-game.
    drawPayoutCells();
    // And a knockout moves a player from one half of the list to the other.
    drawPlayerCells();
    condTickUpdate();
    evalTriggers();
    // State may have moved us to a different screen (e.g. onto the break
    // screen). Rebuild for it, unless we're mid-build ourselves.
    if (!_building && CURRENT_LAYOUT && pickScreen() !== activeScreen) {
        buildScreen(pickScreen());
        return;
    }
    // Container gates first: like cells, evaluated per tick so a device- or
    // state-conditioned row/column follows along live.
    for (var wb = 0; wb < whenBoxes.length; wb++) {
        var box = whenBoxes[wb], show;
        try { show = matchCond(box.when); } catch (e) { show = true; }
        if (show !== box.shown) { box.shown = show; box.el.style.display = show ? '' : 'none'; }
    }
    // Cells whose overflow self-heal needs a measurement. Measured after the
    // loop, all reads together, so a tick costs one layout instead of one per
    // cell (reading scrollWidth right after the writes above forced a fresh
    // layout every iteration).
    var healCheck = [];
    for (var a = 0; a < allCells.length; a++) {
        var rec = allCells[a];

        // A cell's `when` gates visibility outright (no matching style → hidden).
        if (rec.spec.when !== undefined && !matchCond(rec.spec.when)) {
            rec.el.style.display = 'none';
            continue;
        }

        // Pick the active variant; only touch the DOM when it changed.
        var vi = rec.variants.length ? resolveCell(rec) : -1;
        var active = vi >= 0 ? rec.variants[vi] : rec.spec;
        if (vi !== rec.lastVariant) {
            rec.lastVariant = vi;
            // Emphasis: variant value if the variant sets it, else base value.
            var eff = {};
            for (var k = 0; k < VARIANT_PROPS.length; k++) {
                var key = VARIANT_PROPS[k];
                eff[key] = (vi >= 0 && active[key] !== undefined) ? active[key] : rec.spec[key];
            }
            applyEmphasis(rec.el, eff);
            // Text is a variant prop too, so rebuild the inner when it changes —
            // but never for an image cell (that would wipe its <img>).
            var newText = (vi >= 0 && active.text !== undefined) ? active.text : rec.spec.text;
            if (!rec.isImage && newText !== rec.lastText) {
                rec.lastText = newText;
                rec.inner.textContent = '';
                rec.elSpans = [];
                buildInner(rec.inner, newText, rec.elSpans, rec.spec.elStyles);
            }
        }

        // Live element values.
        for (var t = 0; t < rec.elSpans.length; t++) paintElSpan(rec.elSpans[t]);

        // A cell whose content resolved to nothing hides entirely, so an empty
        // prize bar or buy-in line paints no bare background band. Image cells
        // are exempt — they have no text content but should still show.
        // Auto-hide an empty cell. A chip legend is "empty" when the game has
        // no chip set — it draws nodes rather than text, so the text test would
        // call it empty always, and the isImage exemption would call it full
        // always. Deciding it here keeps ONE place that hides empty cells.
        var blank = rec.spec && (rec.spec.chips || rec.spec.seats || rec.spec.payouts || rec.spec.players) ? !rec.inner.firstChild
                  : (!rec.isImage && !rec.spec.bgImage && rec.inner.textContent.trim() === '');
        rec.el.style.display = blank ? 'none' : '';

        // Declared sizes are a maximum: when the rendered text changes SHAPE
        // (same digit-normalisation as the fit cells, so a ticking clock never
        // re-measures), re-check that it still fits its box and shrink the
        // inner if not — 2,000,000 / 4,000,000 by round 19 must compress, not
        // walk out over the artwork.
        //
        // A ticker (scroll left) exists to overflow and is never capped. A
        // credits cell (scroll up) is capped by WIDTH only: a row wider than
        // the box shrinks, but height overflow is the thing that scrolls, so
        // the height clause of the self-heal must not fire for it, or it
        // would re-cap every tick for a list that overflows on purpose.
        if (!rec.isFit && !blank && rec.scroll !== 'left'
            && (!rec.isImage || (rec.spec && (rec.spec.chips || rec.spec.payouts || rec.spec.players)))) {
            var ckey = fitShape(rec.inner.textContent);
            if (ckey !== rec.capLastText) { rec.capLastText = ckey; capCell(rec); }
            // Self-heal: a phone rotation can invalidate a cap AFTER it was
            // measured (iOS grows vh fonts later than the resize event), and a
            // ticking clock never changes shape — without this the overflow
            // sticks until the text itself does.
            else { healCheck.push(rec); continue; }   // syncScroll runs after the heal pass
        }
        // After the cap, so the measured font (and so the pace) is final.
        if (rec.scroll && !blank) syncScroll(rec);
    }
    if (healCheck.length) {
        var overflowing = healCheck.filter(function (r) {
            return r.inner.scrollWidth > r.el.clientWidth + 1
                || (r.scroll !== 'up' && r.inner.scrollHeight > r.el.clientHeight + 1);
        });
        for (var hc = 0; hc < overflowing.length; hc++) capCell(overflowing[hc]);
        for (var hs = 0; hs < healCheck.length; hs++) if (healCheck[hs].scroll) syncScroll(healCheck[hs]);
    }

    var rem = liveRemaining();
    for (var c = 0; c < clockCells.length; c++) {
        var el = clockCells[c];
        el.classList.toggle('tb-crit', rem <= 30);
        el.classList.toggle('tb-warn', rem > 30 && rem <= S.warnSecs);
        el.classList.toggle('tb-paused', !S.running && !S.sample);
    }
    drawRings();

    // Re-fit only the fit cells whose rendered text actually changed SHAPE.
    // Digits are interchangeable here: with tabular figures every digit is the
    // same width, so 03:54 and 03:53 need identical sizes, and re-measuring
    // between them can only introduce jitter (a font WITHOUT tabular figures
    // measures a hair narrower or wider and the clock pumps once a second).
    // Normalising digits away means a tick never re-fits; a real shape change
    // — 9:59 to 10:00, or a break label appearing — still does.
    for (var f = 0; f < fitCells.length; f++) {
        var fc = fitCells[f], key = fitShape(fc.inner.textContent);
        if (key !== fc.fitLastText) { fc.fitLastText = key; fitCell(fc); }
    }
}

function fitShape(t) { return String(t).replace(/[0-9]/g, '0'); }

/* Fit-to-box: measure at a probe size, scale to the limiting dimension. */
function fitCell(fc) {
    var boxW = fc.el.clientWidth, boxH = fc.el.clientHeight;
    if (!boxW || !boxH) return;
    // A ringed cell's padding is the ring's: measure the box inside it, or the
    // text fits the whole cell and crosses the band.
    if (fc.el.classList.contains('tb-ringed')) {
        var cs = getComputedStyle(fc.el);
        boxW -= (parseFloat(cs.paddingLeft) || 0) + (parseFloat(cs.paddingRight) || 0);
        boxH -= (parseFloat(cs.paddingTop) || 0) + (parseFloat(cs.paddingBottom) || 0);
        if (boxW <= 0 || boxH <= 0) return;
    }
    fc.inner.style.fontSize = '100px';
    var w = fc.inner.scrollWidth, h = fc.inner.scrollHeight;
    if (!w || !h) return;
    var size = Math.max(8, Math.floor(100 * Math.min(boxW / w, boxH / h) * 0.92));
    fc.inner.style.fontSize = size + 'px';
}
/* Declared sizes are a MAXIMUM, not a promise. A sized cell whose text has
 * outgrown its box (blinds at 2,000,000 / 4,000,000 by round 19) walks out
 * over the artwork; shrink the INNER instead, and let it grow back when the
 * text shortens. The declared size stays on the cell element — resetting the
 * inner to 'inherit' before measuring is what makes growth possible. */
function capCell(rec) {
    // A chip legend (and the payout table, and the players list) is isImage
    // for auto-hide purposes but its rows are DOM nodes sized in em — font
    // shrink is exactly how it compresses, so it takes the cap. True image/QR
    // cells stay out (object-fit contains them).
    if (rec.isImage && !(rec.spec && (rec.spec.chips || rec.spec.payouts || rec.spec.players))) return;
    if (rec.scroll === 'left') return;                // a ticker exists to overflow
    rec.inner.style.fontSize = '';
    var boxW = rec.el.clientWidth, boxH = rec.el.clientHeight;
    if (!boxW || !boxH) return;
    var w = rec.inner.scrollWidth, h = rec.inner.scrollHeight;
    if (!w || !h) return;
    // Credits (scroll up) are capped by width only: height overflow scrolls.
    var ratio = rec.scroll === 'up' ? boxW / w : Math.min(boxW / w, boxH / h);
    if (ratio >= 1) return;                           // fits at its declared size
    var base = parseFloat(getComputedStyle(rec.el).fontSize) || 16;
    var scaled = Math.max(8, Math.floor(base * ratio * 0.95));
    rec.inner.style.fontSize = scaled + 'px';
}
function fitAll() {
    layoutRings();
    for (var i = 0; i < fitCells.length; i++) fitCell(fitCells[i]);
    for (var j = 0; j < allCells.length; j++) {
        if (!allCells[j].isFit) capCell(allCells[j]);
    }
    // Same settle pass: a resize or rotation changes what overflows and how
    // far a loop has to travel, so re-measure the scrolling cells too.
    for (var k = 0; k < allCells.length; k++) {
        if (allCells[k].scroll) syncScroll(allCells[k]);
    }
}
/* A rotation is not one resize: iOS settles the viewport (and vh-based font
 * sizes) over a few hundred ms AFTER the resize event, so a single next-frame
 * fit measures stale geometry and leaves the clock walked out of its box.
 * Fit now for the common case, then twice more as the flip settles. */
function scheduleRefit() {
    requestAnimationFrame(fitAll);
    setTimeout(fitAll, 180);
    setTimeout(fitAll, 500);
}
// A bundled face arriving after the first paint changes every metric a fit
// was measured on (the fallback is the same shape, not the same width: a
// fitted Orbitron clock measured on the fallback came out 5% too big), so a
// font load re-fits the way a resize does.
if (document.fonts && document.fonts.addEventListener) document.fonts.addEventListener('loadingdone', scheduleRefit);

/* ── Scrolling cells ──────────────────────────────────────────────────────
 * Two motions, both CSS keyframes on the cell's TRACK (see buildCell), with
 * only the numbers coming from here: a duration and a start offset, written
 * as custom properties. Keyframes rather than the Web Animations API because
 * reduced motion is then one media rule in the stylesheet, and because
 * buildScreen() emptying #tbRoot ends every animation with its element, so
 * there is nothing to cancel and no timer to leak.
 *
 * `up` (film credits): the content is cloned ONCE, the clone sits absolutely
 * positioned directly below the original, and the track translates by -100%
 * of its own height, which puts the clone exactly where the original was. An
 * in-flow clone would double the content height, and that height is the flex
 * basis of every unweighted cell, so the column would re-share its space each
 * time the clone came and went. The absolute clone adds nothing to layout.
 * It only scrolls when the content is taller than the box: a short list sits
 * still and reads as a list. The clone is a DOM copy (cloneNode) of content
 * that was itself built via textContent, so nothing is ever parsed. Its
 * <span data-el> copies are never painted; instead the sync key includes the
 * original's raw text and inline font, so any change re-clones on the tick it
 * lands (and, the animation being on the track, without restarting the loop).
 *
 * `left` (ticker): the track carries padding-left:100%, so the text starts
 * just past the right edge, and translates by -100% of its own width, which
 * carries it fully off the left. Always moves; a banner that sat still would
 * look broken.
 *
 * Speeds are em per second, so a capped (shrunk) list keeps its pace and the
 * pace reads the same on a phone and a wall. */
var SCROLL_RATE = {
    up:   { slow: 0.4, normal: 0.65, fast: 1.1 },   // ~10 rows at line-height 1.25 loop in ~20s
    left: { slow: 4,   normal: 6.5,  fast: 10  }    // a 60-char banner crosses a 16:9 wall in ~16s
};
function syncScroll(rec) {
    if (!rec.track) return;
    var cs = getComputedStyle(rec.el), boxW = rec.el.clientWidth;
    var boxH = rec.el.clientHeight - (parseFloat(cs.paddingTop) || 0) - (parseFloat(cs.paddingBottom) || 0);
    if (!boxW || boxH <= 0) return;                    // hidden, or not laid out yet
    var rates = SCROLL_RATE[rec.scroll], speed = rates[rec.spec.scrollSpeed] || rates.normal;
    var fontPx = parseFloat(getComputedStyle(rec.inner).fontSize) || 16;   // AFTER the cap
    var phase = Math.min(1, Math.max(0, Number(rec.spec.scrollPhase) || 0));
    var key, over, dur = 0;
    if (rec.scroll === 'up') {
        var h = rec.inner.scrollHeight;
        over = h > boxH + 1;
        // Raw textContent, NOT fitShape(): the clone must show the digits the
        // original shows, so a tick that changes a number must re-clone.
        key = [over, h, boxH, rec.inner.style.fontSize, rec.inner.textContent].join('');
        if (key === rec.scrollKey) return;
        rec.scrollKey = key;
        if (rec.clone) { rec.clone.remove(); rec.clone = null; }
        if (over) {
            rec.clone = rec.inner.cloneNode(true);
            rec.clone.classList.add('tb-scroll-clone');
            rec.clone.setAttribute('aria-hidden', 'true');
            rec.track.appendChild(rec.clone);
            dur = Math.min(180, Math.max(4, (h / fontPx) / speed));
        }
    } else {
        var w = rec.inner.scrollWidth;
        over = true;
        key = [w, boxW, fontPx].join('');
        if (key === rec.scrollKey) return;
        rec.scrollKey = key;
        dur = Math.min(180, Math.max(3, ((boxW + w) / fontPx) / speed));
    }
    rec.el.classList.toggle('tb-scrolling', over);
    if (over) {
        rec.track.style.setProperty('--tb-scroll-dur', dur.toFixed(2) + 's');
        rec.track.style.setProperty('--tb-scroll-delay', (-phase * dur).toFixed(2) + 's');
    }
}

/* ── QR cells ─────────────────────────────────────────────────────────────
 * Targets are resolved here, from app state, so a layout can never choose what
 * a scanner is sent to. 'display' opens this timer read-only on the scanning
 * device; whether that device can also CONTROL is decided by who is logged in
 * on it — get_state returns can_control from the session, and every command
 * re-checks manage rights server-side. The key buys a view, nothing more. */
function qrTargetUrl(target) {
    var key = (typeof TB_CAST_KEY !== 'undefined' && TB_CAST_KEY) ? TB_CAST_KEY : null;
    if (!key) return null;
    if (target === 'display') return location.origin + '/timer.php?key=' + encodeURIComponent(key);
    return null;
}

/* Redrawn only when the set actually changes — this runs on every tick. */
/* ── Final-table seat map ─────────────────────────────────────────────────
 * An ellipse of seats around a felt, each still-in player at their assigned
 * seat: avatar (their photo when they have one, initials on a hue disc when
 * they do not — same algorithm as avatar_html in db.php), name, seat badge.
 * Empty seats draw as dim rings so the table's shape reads even short-handed.
 *
 * Which table: spec.table pins one; the default is the table holding the most
 * still-in players (ties -> lowest number), which at an actual final table is
 * simply THE table. Two players on the same seat (the DB has no constraint)
 * both render, nudged apart — the display must never lose a player. */
// Same algorithm as avatar_hue() (db.php) / gnAvatarHue (avatar.js), so a
// player's initials disc is the same colour on the wall as in the app.
function avatarHue(name) {
    var s = String(name || '').toLowerCase().trim(), h = 0;
    for (var i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) >>> 0;
    return s.length ? h % 360 : 210;
}
function safeAvatarSrc(v) {
    return (typeof v === 'string' && /^\/uploads\/avatars\/[A-Za-z0-9._/-]{1,160}$/.test(v)) ? v : null;
}
// One player's avatar as a disc: their photo when they have one, else their
// first initial on the hue disc. Shared by the seat map and the players list
// so the two never drift apart. The src is an attribute assignment, never
// innerHTML, and only a path safeAvatarSrc() accepts is ever loaded.
function avatarDisc(pl, className) {
    var disc = document.createElement('div');
    disc.className = className;
    var src = safeAvatarSrc(pl.avatar);
    if (src) {
        var img = document.createElement('img');
        img.src = src;
        img.alt = '';
        disc.appendChild(img);
    } else {
        disc.style.background = 'hsl(' + avatarHue(pl.name) + ',60%,30%)';
        var ch = String(pl.name || '').replace(/[^a-zA-Z0-9]/g, '').charAt(0);
        disc.textContent = (ch || '?').toUpperCase();
    }
    return disc;
}

function drawSeatCells() {
    if (!seatCells.length) return;
    for (var i = 0; i < seatCells.length; i++) {
        var c = seatCells[i];
        var players = S.seatPlayers || [];
        // Pinned table, or the busiest one.
        var tableNo = c.spec.table | 0;
        if (!tableNo) {
            var counts = {};
            for (var p0 = 0; p0 < players.length; p0++) {
                var t = players[p0].table | 0;
                counts[t] = (counts[t] || 0) + 1;
            }
            var best = 0;
            for (var k in counts) {
                if (!best || counts[k] > counts[best] || (counts[k] === counts[best] && +k < +best)) best = +k;
            }
            tableNo = best || 1;
        }
        var seated = players.filter(function (p) { return (p.table | 0) === tableNo; });
        // A still-in player with NO seat (manual seating, or freshly restored)
        // must never vanish from the display: they wait in a tray under the
        // table until the host seats them.
        var unseated = players.filter(function (p) { return !(p.table | 0) || !(p.seat | 0); });

        // Seat count: the room's configured seats, stretched if anyone is
        // over-sat (pick_random_seat legitimately hands out seat N+1 when a
        // table is full).
        var nSeats = (S.game && (S.game.seats | 0)) || 9;
        for (var p1 = 0; p1 < seated.length; p1++) nSeats = Math.max(nSeats, seated[p1].seat | 0);

        var key = JSON.stringify([tableNo, nSeats, seated, unseated]);
        if (c.drawn === key) continue;
        c.drawn = key;
        c.inner.textContent = '';
        if (!seated.length && !unseated.length) continue;   // updateAll hides it

        var wrap = document.createElement('div');
        wrap.className = 'tb-seatmap';
        // The table itself: rail (leather edge), felt, betting line — layered
        // stadium shapes, the racetrack silhouette of a real seating chart.
        var rail = document.createElement('div');
        rail.className = 'tb-seatmap-rail';
        var felt = document.createElement('div');
        felt.className = 'tb-seatmap-felt';
        var line = document.createElement('div');
        line.className = 'tb-seatmap-line';
        felt.appendChild(line);
        var centre = document.createElement('div');
        centre.className = 'tb-seatmap-centre';
        centre.textContent = 'TABLE ' + tableNo;
        felt.appendChild(centre);
        rail.appendChild(felt);
        wrap.appendChild(rail);

        var bySeat = {};
        for (var p2 = 0; p2 < seated.length; p2++) {
            var sn = seated[p2].seat | 0;
            (bySeat[sn] = bySeat[sn] || []).push(seated[p2]);
        }

        // Walk the stadium's perimeter by distance, so seats space evenly
        // along straights and arcs alike. Working in the wrap's 100x100
        // percent space; the CSS margins leave that ring for the seats.
        var SX = 40, SY = 36;          // half-extents of the seat ring
        var SS = 16;                    // half-length of each straight rail
        var AX = SX - SS;               // arc horizontal radius
        var arcLen = Math.PI * Math.sqrt((AX * AX + SY * SY) / 2);   // ~half-ellipse
        var per = 4 * SS + 2 * arcLen; // two straights + two arc ends
        function stadiumPoint(d) {
            d = ((d % per) + per) % per;
            // Segment 1: bottom straight, centre -> left (clockwise for the viewer).
            if (d < SS) return { x: 50 - d, y: 50 + SY };
            d -= SS;
            // Segment 2: left arc, bottom -> top.
            if (d < arcLen) {
                var t1 = Math.PI / 2 + Math.PI * (d / arcLen);
                return { x: 50 - SS + AX * Math.cos(t1), y: 50 + SY * Math.sin(t1) };
            }
            d -= arcLen;
            // Segment 3: top straight, left -> right.
            if (d < 2 * SS) return { x: 50 - SS + d, y: 50 - SY };
            d -= 2 * SS;
            // Segment 4: right arc, top -> bottom.
            if (d < arcLen) {
                var t2 = -Math.PI / 2 + Math.PI * (d / arcLen);
                return { x: 50 + SS + AX * Math.cos(t2), y: 50 + SY * Math.sin(t2) };
            }
            // Segment 5: bottom straight, right -> centre.
            d -= arcLen;
            return { x: 50 + SS - d, y: 50 + SY };
        }
        for (var seat = 1; seat <= nSeats; seat++) {
            var pt = stadiumPoint((seat - 1) * per / nSeats);
            var cx = pt.x, cy = pt.y;
            var here = bySeat[seat] || [null];
            for (var d = 0; d < here.length; d++) {
                var pl = here[d];
                var node = document.createElement('div');
                node.className = 'tb-seat' + (pl ? '' : ' tb-seat-empty');
                node.style.left = (cx + d * 4) + '%';
                node.style.top = (cy + d * 4) + '%';

                var disc;
                if (pl) {
                    disc = avatarDisc(pl, 'tb-seat-disc');
                } else {
                    disc = document.createElement('div');
                    disc.className = 'tb-seat-disc';
                    disc.textContent = String(seat);
                }
                node.appendChild(disc);

                if (pl) {
                    var nm = document.createElement('div');
                    nm.className = 'tb-seat-name';
                    nm.textContent = pl.name;
                    node.appendChild(nm);
                    var badge = document.createElement('div');
                    badge.className = 'tb-seat-num';
                    badge.textContent = String(seat);
                    node.appendChild(badge);
                }
                wrap.appendChild(node);
            }
        }
        if (unseated.length) {
            var tray = document.createElement('div');
            tray.className = 'tb-seat-tray';
            var lbl = document.createElement('span');
            lbl.className = 'tb-seat-tray-label';
            lbl.textContent = 'Awaiting seat:';
            tray.appendChild(lbl);
            for (var u = 0; u < unseated.length; u++) {
                var un = document.createElement('span');
                un.className = 'tb-seat-tray-name';
                un.textContent = unseated[u].name;
                tray.appendChild(un);
            }
            wrap.appendChild(tray);
        }
        c.inner.appendChild(wrap);
    }
}

function drawChipCells() {
    if (!chipCells.length) return;
    var key = JSON.stringify(S.chips || []);
    for (var i = 0; i < chipCells.length; i++) {
        var c = chipCells[i];
        if (c.drawn === key) continue;
        c.drawn = key;
        c.inner.textContent = '';
        var list = S.chips || [];
        // Visibility is not decided here: updateAll() owns hiding empty cells,
        // and two places writing style.display means whichever runs last wins.
        for (var j = 0; j < list.length; j++) {
            var wrap = document.createElement('span');
            wrap.className = 'tb-chip';
            var disc = document.createElement('span');
            disc.className = 'tb-chip-disc';
            disc.style.background = list[j].c;
            // A photo of the real chip, drawn over the colour rather than
            // instead of it: if the file is ever deleted the legend degrades to
            // the colour it always had, instead of a row of empty rings.
            var cimg = safeImageSrc(list[j].img);
            if (cimg) {
                disc.style.backgroundImage = 'url("' + cimg + '")';
                disc.style.backgroundSize = 'cover';
                disc.style.backgroundPosition = 'center';
                disc.classList.add('tb-chip-photo');
            }
            var val = document.createElement('span');
            val.className = 'tb-chip-val';
            val.textContent = fmtChips(list[j].v);
            wrap.appendChild(disc);
            wrap.appendChild(val);
            c.inner.appendChild(wrap);
        }
    }
}

/* ── Payout table ─────────────────────────────────────────────────────────
 * One row per paid place: place, a dotted leader, the reward. Rows are DOM
 * (the leader is a drawn line) and every text lands via textContent. Keyed on
 * the rows themselves so a tick that changes nothing redraws nothing.
 * `payoutsRemaining` shows only the places still to be won: the places are
 * taken from the bottom up, so a place is open while its number is no higher
 * than the count still playing. Before anyone is counted (pre-game) the whole
 * structure shows. */
function payoutRowsFor(spec) {
    var rows = S.prizeRows || [];
    if (spec.payoutsRemaining && S.stillNum > 0) {
        rows = rows.filter(function (r) { return r.place <= S.stillNum; });
    }
    return rows;
}
function drawPayoutCells() {
    if (!payoutCells.length) return;
    for (var i = 0; i < payoutCells.length; i++) {
        var c = payoutCells[i], rows = payoutRowsFor(c.spec), key = JSON.stringify(rows);
        if (c.drawn === key) continue;
        c.drawn = key;
        c.inner.textContent = '';
        // Visibility is not decided here: updateAll() owns hiding empty cells
        // (same rule as the chip legend).
        for (var j = 0; j < rows.length; j++) {
            var row = document.createElement('div');
            row.className = 'tb-pay-row';
            var place = document.createElement('span');
            place.className = 'tb-pay-place';
            place.textContent = rows[j].label;
            var lead = document.createElement('span');
            lead.className = 'tb-pay-lead';
            var amt = document.createElement('span');
            amt.className = 'tb-pay-amt';
            amt.textContent = rows[j].reward;
            row.appendChild(place);
            row.appendChild(lead);
            row.appendChild(amt);
            c.inner.appendChild(row);
        }
    }
}

/* ── Players list ─────────────────────────────────────────────────────────
 * Everyone who bought in: the field first (in seat order, as the server sends
 * it), then the knocked-out by finishing place. A row is avatar disc, name
 * and — once the player has a place — a dotted leader and the place; the grid
 * draws the same as cards with the place as a badge on the disc. Keyed on the
 * rows like the payout table, so a tick that changes nothing redraws nothing.
 *
 * "Placed" and "knocked out" are NOT the same set: the winner is a still-in
 * row holding 1st (eliminate_player never eliminates the last survivor). So
 * `playersWho: 'out'` means has-a-place, the winner included (a results board
 * without its winner is wrong), and dimming keys on `out`, never on `place`,
 * so the winner stays bright at game over. */
function playersRowsFor(spec) {
    var rows = [], i;
    var inn = S.seatPlayers || [], out = S.outPlayers || [];
    for (i = 0; i < inn.length; i++) {
        rows.push({ name: String(inn[i].name || ''), avatar: inn[i].avatar || null,
                    place: (inn[i].place | 0) > 0 ? (inn[i].place | 0) : 0, out: false, i: rows.length });
    }
    for (i = 0; i < out.length; i++) {
        rows.push({ name: String(out[i].name || ''), avatar: out[i].avatar || null,
                    place: (out[i].place | 0) > 0 ? (out[i].place | 0) : 0, out: true, i: rows.length });
    }
    if (spec.playersWho === 'in')  rows = rows.filter(function (r) { return !r.place; });
    if (spec.playersWho === 'out') rows = rows.filter(function (r) { return r.place > 0; });
    // Unplaced first in input order, then by place. The index breaks ties so
    // the order never leans on the browser's sort being stable (a TV's may not).
    rows.sort(function (a, b) {
        if (!a.place !== !b.place) return a.place ? 1 : -1;
        if (a.place !== b.place) return a.place - b.place;
        return a.i - b.i;
    });
    return rows;
}
function drawPlayerCells() {
    if (!playerCells.length) return;
    for (var i = 0; i < playerCells.length; i++) {
        var c = playerCells[i], spec = c.spec, rows = playersRowsFor(spec), key = JSON.stringify(rows);
        if (c.drawn === key) continue;
        c.drawn = key;
        c.inner.textContent = '';
        // Visibility is not decided here: updateAll() owns hiding empty cells
        // (same rule as the chip legend and the payout table).
        var showPhoto = spec.playersPhoto !== false, showPlace = spec.playersPlace !== false;
        // Every column off would draw a list of blank rows; nobody means that.
        var showName = spec.playersName !== false || (!showPhoto && !showPlace);
        var grid = spec.playersLayout === 'grid';
        for (var j = 0; j < rows.length; j++) {
            var r = rows[j];
            var row = document.createElement('div');
            row.className = (grid ? 'tb-pl-card' : 'tb-pl-row') + (r.out ? ' tb-pl-out' : '');
            if (grid) {
                if (showPhoto) {
                    var dw = document.createElement('span');
                    dw.className = 'tb-pl-discwrap';
                    dw.appendChild(avatarDisc(r, 'tb-pl-disc'));
                    if (showPlace && r.place) {
                        var badge = document.createElement('span');
                        badge.className = 'tb-pl-badge';
                        badge.textContent = ordinal(r.place);
                        dw.appendChild(badge);
                    }
                    row.appendChild(dw);
                }
                if (showName) {
                    var nm = document.createElement('div');
                    nm.className = 'tb-pl-name';
                    nm.textContent = r.name;
                    row.appendChild(nm);
                }
                // No disc for the badge to sit on: the place becomes a line.
                if (showPlace && r.place && !showPhoto) {
                    var pl = document.createElement('div');
                    pl.className = 'tb-pl-place';
                    pl.textContent = ordinal(r.place);
                    row.appendChild(pl);
                }
            } else {
                if (showPhoto) row.appendChild(avatarDisc(r, 'tb-pl-disc'));
                if (showName) {
                    var nm2 = document.createElement('span');
                    nm2.className = 'tb-pl-name';
                    nm2.textContent = r.name;
                    row.appendChild(nm2);
                }
                if (showPlace && r.place) {
                    var lead = document.createElement('span');
                    lead.className = 'tb-pay-lead';
                    var pl2 = document.createElement('span');
                    pl2.className = 'tb-pl-place';
                    pl2.textContent = ordinal(r.place);
                    row.appendChild(lead);
                    row.appendChild(pl2);
                }
            }
            c.inner.appendChild(row);
        }
    }
}

function drawQrCells() {
    if (!qrCells.length) return;
    for (var i = 0; i < qrCells.length; i++) {
        var q = qrCells[i];
        var url = qrTargetUrl(q.target);
        // The library missing is the only case with nothing to draw: keep the
        // dashed footprint so the cell still shows its size and position.
        if (typeof qrcode === 'undefined') {
            if (q.drawn !== '__placeholder__') {
                q.drawn = '__placeholder__';
                q.img.removeAttribute('src');
                // Drop the alt too: a src-less <img> renders its alt text, and
                // the cell is already labelled by the dashed placeholder.
                q.img.alt = '';
                q.el.classList.add('tb-qr-empty');
            }
            continue;
        }
        // Sample and embed modes have no session, so there is no honest code
        // to show — but a dashed stub reads as a broken cell in the editor.
        // Draw a REAL code so the author sees the true footprint and contrast,
        // pointed somewhere deliberately absurd so a stale screenshot of it
        // can never pass for a live link. Anyone who scans the preview has
        // been rickrolled, which is its own documentation.
        var sample = !url;
        if (sample) url = 'https://youtu.be/dQw4w9WgXcQ';
        if (q.drawn === url) continue;
        q.drawn = url;
        q.img.alt = sample ? 'Sample QR code (the real one appears on a live game)'
                           : 'QR code to open this timer on another screen';
        q.el.classList.remove('tb-qr-empty');
        try {
            if (window.pkQr) {
                // pk-qr.js: the site's icon over the middle (level H), as on every QR of the
                // site. Only in a cell with room for it: a logo on a small code costs modules
                // (H packs ~25% more per side than M) and gains nothing a camera can see.
                var room = Math.min(q.el.clientWidth || 0, q.el.clientHeight || 0);
                var icon = typeof TB_SITE_ICON !== 'undefined' ? TB_SITE_ICON : '';
                pkQr.into(q.img, url, { logo: room >= 160 ? icon : '' });
            } else {
                var qr = qrcode(0, 'M');
                qr.addData(url);
                qr.make();
                q.img.src = qr.createDataURL(8, 2);
            }
        } catch (e) {
            q.drawn = null;
        }
    }
}

function refreshDerived() {
    var cur = findLevel(S.level), nxt = findLevel(S.level + 1);
    // A LIVE game with an empty schedule: the timer has no blind preset, so
    // there are no numbers to show and no level to advance into. Flagged so
    // the blinds elements render '—' instead of a confident-looking 0/0, and
    // so the controller banner can say what is actually wrong.
    S.noSchedule = !S.sample && S.levels.length === 0;
    S.isBreak = !!(cur && (cur.is_break | 0));
    S.sb = cur ? cur.small_blind : 0;
    S.bb = cur ? cur.big_blind : 0;
    S.ante = cur ? cur.ante : 0;
    S.nextIsBreak = !!(nxt && (nxt.is_break | 0));
    S.nsb = nxt ? nxt.small_blind : null;
    S.nbb = nxt ? nxt.big_blind : null;
    S.nante = nxt ? nxt.ante : null;
    // The joined strings the prize text elements read, derived from the rows
    // the payout table draws — one source, so the two can never disagree.
    // Drive with setState({prizeRows}), never prizes.
    S.prizes = (S.prizeRows || []).map(function (r) { return r.label + ': ' + r.reward; });
}

// Display-mode hook: set by the layout-picker section so a change to the
// event's stored layout (event_display.php) is followed without a reload.
var onEventLayout = null;

/* How far the server may disagree with the local countdown before we believe
 * it. compute_live_state() answers in WHOLE seconds, computed at request time,
 * and the reply takes a variable few tens of milliseconds to arrive — so
 * snapping to it on every 2-second poll moved the countdown backwards and
 * forwards by a second or two. The clock and "next break" stuttered
 * (1:18:30 → 1:18:27 → 1:18:29) instead of counting down. Anything smaller
 * than this is poll noise; anything larger is a real correction — someone
 * adjusted the clock, or this tab was asleep. */
var RESYNC_TOLERANCE = 2.5;

function applyTimerSync(t, requestedAt) {
    var lvl = t.current_level | 0;
    var rem = t.time_remaining_seconds | 0;
    var run = !!(t.is_running | 0);

    // Anchor path: level and running state are discrete and safe to take
    // verbatim; the countdown is derived, never assigned, so there is nothing
    // for a poll to jog. RESYNC_TOLERANCE below exists only for the legacy
    // path — with an anchor the stutter is not smoothed, it is impossible.
    if (t.ends_at_ms || t.remaining_ms !== null && t.remaining_ms !== undefined) {
        S.level = lvl;
        S.running = run;
        S.remaining = rem;                 // kept for anything still reading it
        S.fetchedAt = Date.now();
        S.synced = true;
        S.anchorEndsAt = t.ends_at_ms ? +t.ends_at_ms : null;
        S.anchorRemainingMs = (t.remaining_ms === null || t.remaining_ms === undefined) ? null : +t.remaining_ms;
        return;
    }
    S.anchorEndsAt = null; S.anchorRemainingMs = null;
    // Compare against the CURRENT local value before touching state.
    var drift = Math.abs(rem - liveRemaining());
    // A level change, a start/stop, or a paused clock is always authoritative;
    // there is nothing to interpolate and the value genuinely moved.
    var structural = !S.synced || lvl !== S.level || run !== S.running || !run;
    if (!structural && drift <= RESYNC_TOLERANCE) return;
    S.level = lvl;
    S.remaining = rem;
    S.running = run;
    // Stamp the sample at the MIDPOINT of the round trip, not on arrival: the
    // server's answer was true somewhere in the middle of it, so crediting it
    // to the end builds the whole latency into the displayed time.
    S.fetchedAt = requestedAt + (Date.now() - requestedAt) / 2;
    S.synced = true;
}

function poll() {
    // A screen opened by QR has no event access, so it must poll by key — the
    // same authorisation it used to open the page.
    var byKey = (typeof TB_KEY !== 'undefined' && TB_KEY);
    if (!TB_SESSION_ID && !byKey) return;
    var requestedAt = Date.now();
    var url = byKey
        ? '/timer_dl.php?action=get_state&key=' + encodeURIComponent(TB_KEY)
        : '/timer_dl.php?action=get_state&session_id=' + TB_SESSION_ID;
    fetch(url)
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (!j || !j.ok) return;
            if (typeof onEventLayout === 'function') onEventLayout(j.layout_id || null, j.layout_builtin || null);
            // Number(), never |0: epoch milliseconds is ~1.79e12 and a bitwise
            // OR truncates to 32 bits, which turned the server's clock into
            // near-zero and the countdown into a 496307-hour number.
            noteClockSample(Number(j.server_now_ms) || 0, requestedAt, Date.now());
            // A new build shipped while this screen was open: reload once and
            // come back on the fresh code. Displays run for hours — without
            // this, no fix ever reaches a screen that is already on the wall.
            if (typeof TB_ASSET_V !== 'undefined' && TB_ASSET_V && j.asset_v
                && Number(j.asset_v) !== Number(TB_ASSET_V) && !window._tbReloading) {
                window._tbReloading = true;   // one reload, not a loop
                setTimeout(function () { location.reload(); }, 500);
                return;
            }
            applyTimerSync(j.timer, requestedAt);
            S.levels = j.levels || [];
            S.chips = Array.isArray(j.chips) ? j.chips : [];
            S.warnSecs = (j.sounds && j.sounds.warning_seconds) || 60;
            if (j.event_title) S.eventName = j.event_title;
            S.gameOver = j.session_status === 'finished';
            var p = j.pool;
            if (p) {
                S.stillNum = p.still_playing | 0; S.totalNum = p.total_players | 0; S.chipsNum = p.chips_in_play | 0;
                S.players = S.stillNum + '/' + S.totalNum;
                S.entries = p.total_buyins | 0;
                S.rebuys = p.total_rebuys | 0;
                S.pot = '$' + ((p.pool_total | 0) / 100).toLocaleString('en-US');
                S.chipCount = (p.chips_in_play | 0) > 0 ? fmtChips(p.chips_in_play) : '-';
                S.avgStack = (p.chips_in_play | 0) > 0 && (p.still_playing | 0) > 0
                    ? fmtChips(Math.round(p.chips_in_play / p.still_playing)) : '-';
                S.buyIns = p.bought_in | 0;
                S.addOns = p.total_addons | 0;
                S.elimNum = p.eliminated | 0;
                S.cashedNum = p.cashed_out | 0;
                S.bountyPool = p.bounty_collected | 0;
                S.jackpotPool = p.jackpot_collected | 0;
            }
            S.game = j.game || null;
            S.seatPlayers = Array.isArray(j.players) ? j.players : [];
            S.outPlayers = Array.isArray(j.players_out) ? j.players_out : [];
            S.lastElim = (j.last_eliminated && j.last_eliminated.name) ? String(j.last_eliminated.name) : '';
            S.lastElimPlace = (j.last_eliminated && j.last_eliminated.place) ? (j.last_eliminated.place | 0) : 0;
            var rows = [];
            var pay = j.payouts || [], poolCents = p ? (p.pool_total | 0) : 0;
            // Rounded when the game asks for it (pk-payouts.js).
            var payAmts = window.pkPayoutAmounts ? pkPayoutAmounts(poolCents, pay, p ? p.payout_round : 0) : null;
            for (var i = 0; i < pay.length; i++) {
                // A place's reward is whatever the structure grants — a cut of
                // a real pool, points, an entry ticket, a named prize, or
                // several at once (Payout 2.0). The dollar amount is one part
                // among equals, not the gatekeeper it used to be: a free
                // points league has no pool, and its prize elements rendered
                // BLANK on a live game because nothing else was consulted.
                var parts = [];
                if (poolCents && Number(pay[i].percentage) > 0) {
                    var payCents = payAmts ? (payAmts[pay[i].place | 0] || 0) : Math.round(poolCents * Number(pay[i].percentage) / 100);
                    parts.push('$' + Math.round(payCents / 100).toLocaleString('en-US'));
                }
                if ((pay[i].points | 0) > 0) parts.push((pay[i].points | 0) + ' pts');
                if ((pay[i].ticket_cents | 0) > 0) parts.push('🎟 $' + ((pay[i].ticket_cents | 0) / 100).toLocaleString('en-US'));
                if (pay[i].prize_label) parts.push(String(pay[i].prize_label));
                if (parts.length) rows.push({ place: pay[i].place | 0, label: ordinal(pay[i].place | 0), reward: parts.join(' · ') });
            }
            S.prizeRows = rows;   // S.prizes follows in refreshDerived()
            // Control: whether this viewer may drive the timer, and the CSRF
            // token to do it. The server re-checks manage rights on every
            // command regardless, so these only decide what the client offers.
            CAN_CONTROL = !!j.can_control;
            if (j.csrf_token) CSRF = j.csrf_token;
            refreshDerived();
            updateNoBlindsBanner();
            updateAll();
        })
        .catch(function () { /* transient network errors: keep ticking on last state */ });
}

/* ── No-schedule banner ───────────────────────────────────────────────────
 * A live game whose timer has no blind preset shows '—' blinds (see
 * refreshDerived) — but only someone who can FIX it gets told why. Guests and
 * cast screens see the quiet dashes; the host sees the amber banner. Built in
 * JS rather than the page so the editor's embed preview (sample data, no
 * session) can never grow one. */
function updateNoBlindsBanner() {
    if (window.TB_EMBED) return;
    var el = document.getElementById('tbNoBlinds');
    var want = !!(S.noSchedule && CAN_CONTROL);
    if (want && !el) {
        el = document.createElement('div');
        el.id = 'tbNoBlinds';
        el.textContent = 'This game has no blind schedule — pick one in Setup → Blinds, then reload this display.';
        document.body.appendChild(el);
    }
    if (el) el.style.display = want ? '' : 'none';
}

// Whether keyboard control is live: a real event session, the viewer can
// control it, we have a CSRF token, and we are not the editor's preview iframe.
var CAN_CONTROL = false;
var CSRF = null;
function controlArmed() {
    return !window.TB_EMBED && !!TB_SESSION_ID && CAN_CONTROL && !!CSRF;
}
function sendCommand(cmd) {
    if (!controlArmed()) return;
    var body = new URLSearchParams();
    body.set('action', 'command');
    body.set('cmd', cmd);
    body.set('session_id', String(TB_SESSION_ID));
    body.set('csrf_token', CSRF);
    fetch('/timer_dl.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: String(body) })
        .then(function (r) { return r.json(); })
        .then(function (j) { if (j && j.csrf_token) CSRF = j.csrf_token; poll(); })   // reflect the new state at once
        .catch(function () {});
}

// On-screen control tray. It only exists in the DOM on an event-linked, non
// -embed page; syncControls() (called from updateAll) reveals it once
// get_state confirms the viewer can control, and keeps the play/stop button in
// sync with the running state.
var ctrls = document.getElementById('tbControls');
if (ctrls) {
    ctrls.addEventListener('click', function (e) {
        var btn = e.target.closest('button');
        if (!btn) return;
        // data-tb, not data-act: this page carries no shared dispatcher, and
        // a control that claims the shared name reads as dead to the sweep
        // (and would fire twice if pk-dispatch.js were ever added here).
        if (btn.getAttribute('data-tb') === 'fullscreen') {
            var fe = document.documentElement;
            if (document.fullscreenElement) document.exitFullscreen();
            else if (fe.requestFullscreen) fe.requestFullscreen();
            else if (fe.webkitRequestFullscreen) fe.webkitRequestFullscreen();
            return;
        }
        if (btn.getAttribute('data-tb') === 'exit') { leaveTimer(); return; }
        var cmd = btn.getAttribute('data-cmd');
        if (cmd) sendCommand(cmd);
    });
}
// Leave the display for the game's console. Installed as an app there is no
// address bar and no back button, so this is the only way off the timer short
// of closing the app. Fullscreen is dropped first so the console does not
// arrive fullscreen with its own chrome hidden.
function leaveTimer() {
    var url = (typeof TB_EXIT_URL === 'string' && TB_EXIT_URL) ? TB_EXIT_URL : '/calendar.php';
    try {
        if (document.fullscreenElement || document.webkitFullscreenElement) {
            (document.exitFullscreen || document.webkitExitFullscreen).call(document);
        }
    } catch (e) {}
    window.location.href = url;
}
/* ── Fullscreen, for any viewer ───────────────────────────────────────────
 * The tray's fullscreen button only exists once the server says this viewer can
 * CONTROL the game. A screen opened by scanning the QR code usually cannot, and
 * that is exactly the screen most likely to want fullscreen, so it gets its own
 * button.
 *
 * iOS is the interesting case: Safari implements the Fullscreen API for <video>
 * and nothing else, on iPad included. Feature-detected rather than sniffed, and
 * where it is missing the button explains Add to Home Screen instead of being a
 * control that does nothing. */
var fsBtn = document.getElementById('tbFsBtn');
var fsHint = document.getElementById('tbFsHint');
// Sent to a TV (TB_TV), this page sits inside tv.php's frame and fullscreen
// belongs to THAT document: it was entered there with a press of OK before
// the game arrived, and it has to outlive this frame being pointed at another
// game. Same origin, so the parent document is reachable, and a press inside
// the frame counts for the parent too (activation reaches every ancestor).
// Anywhere else, this document.
var fsDoc = document;
try {
    if (typeof TB_TV !== 'undefined' && TB_TV && window.parent !== window && window.parent.document) fsDoc = window.parent.document;
} catch (e) {}
var fsRoot = fsDoc.documentElement;
var canFullscreen = !!(fsRoot.requestFullscreen || fsRoot.webkitRequestFullscreen);
// Launched from the home screen, or already fullscreen: no chrome to escape.
function inStandalone() {
    return !!navigator.standalone ||
           (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
}
function toggleFullscreen() {
    if (canFullscreen) {
        if (fsDoc.fullscreenElement || fsDoc.webkitFullscreenElement) {
            (fsDoc.exitFullscreen || fsDoc.webkitExitFullscreen).call(fsDoc);
        } else {
            var p = (fsRoot.requestFullscreen || fsRoot.webkitRequestFullscreen).call(fsRoot);
            // Should the parent refuse (no activation reached it), fill this
            // frame instead: still the whole screen, just not kept across games.
            if (fsDoc !== document && p && typeof p.catch === 'function') {
                p.catch(function () { try { document.documentElement.requestFullscreen(); } catch (e) {} });
            }
        }
        return;
    }
    if (!fsHint) return;
    // No API here. Say what actually works on this device.
    fsHint.textContent = '';
    var line = document.createElement('div');
    line.textContent = 'This browser cannot go fullscreen on its own.';
    var how = document.createElement('div');
    how.style.marginTop = '.35rem';
    how.appendChild(document.createTextNode('Tap '));
    var b1 = document.createElement('b'); b1.textContent = 'Share';
    how.appendChild(b1);
    how.appendChild(document.createTextNode(' then '));
    var b2 = document.createElement('b'); b2.textContent = 'Add to Home Screen';
    how.appendChild(b2);
    how.appendChild(document.createTextNode(' — opening the timer from that icon fills the screen, and it remembers this game.'));
    fsHint.appendChild(line);
    fsHint.appendChild(how);
    fsHint.hidden = false;
    clearTimeout(fsHint._t);
    fsHint._t = setTimeout(function () { if (fsHint) fsHint.hidden = true; }, 9000);
}
if (fsBtn) {
    if (inStandalone()) fsBtn.remove();
    else fsBtn.addEventListener('click', function (e) { e.stopPropagation(); toggleFullscreen(); });
}

/* A short line in the middle of the screen's foot, gone after a few seconds.
 * Shares the fullscreen hint's box, so the two never overlap. */
function tbToast(text) {
    if (!fsHint) return;
    fsHint.textContent = text;
    fsHint.hidden = false;
    clearTimeout(fsHint._t);
    fsHint._t = setTimeout(function () { if (fsHint) fsHint.hidden = true; }, 4000);
}
/* The speaker button. It was drawn and wired to nothing from the day the
 * layout engine shipped (v0.2089): a screen opened from the QR code starts
 * with sound off and could not be given it, and no screen could be silenced. Turning it on plays two beeps at once,
 * which is also the test that this screen can be heard at all. */
var sndBtn = document.getElementById('tbSndBtn');
if (sndBtn) {
    sndBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        soundOn = !soundOn;
        try { localStorage.setItem('tb_sound_on', soundOn ? '1' : '0'); } catch (err) {}
        if (soundOn) {
            tbUnlockAudio();                    // this press is the one the browser wants
            tbPlaySoundNow('preset:double');
            tbToast(tbLayoutSoundActions() ? 'Sound on' : 'Sound on. This layout has no sounds in it, so nothing will play during the game.');
        } else {
            try { if (typeof speechSynthesis !== 'undefined') speechSynthesis.cancel(); } catch (err) {}
            tbToast('Sound off');
        }
        tbSyncSound();
    });
    tbSyncSound();
}
var sndBanner = document.getElementById('tbSndBanner');
if (sndBanner) sndBanner.addEventListener('click', function () { tbUnlockAudio(); });

// Auto-hide: the tray is solid while active, then fades fully out after a few
// seconds of no interaction. Any pointer move, tap or key brings it back.
var idleTimer = null;
function showControls() {
    // The fullscreen button follows the same idle rule but exists without the
    // tray, so it is faded independently rather than as part of it.
    if (fsBtn) fsBtn.classList.remove('tb-idle');
    var sB = document.getElementById('tbSndBtn');
    if (sB) sB.classList.remove('tb-idle');
    var cB = document.getElementById('tbCastBtn');
    if (cB) cB.classList.remove('tb-idle');
    if (ctrls && !ctrls.hidden) ctrls.classList.remove('tb-idle');
    if (idleTimer) clearTimeout(idleTimer);
    idleTimer = setTimeout(function () {
        if (ctrls) ctrls.classList.add('tb-idle');
        if (fsBtn) fsBtn.classList.add('tb-idle');
        if (sB) sB.classList.add('tb-idle');
        if (cB) cB.classList.add('tb-idle');
    }, 3000);
}
['mousemove', 'mousedown', 'touchstart', 'keydown'].forEach(function (ev) {
    document.addEventListener(ev, showControls, { passive: true });
});
showControls();

function syncControls() {
    if (!ctrls) return;
    var armed = controlArmed();
    var wasHidden = ctrls.hidden;
    ctrls.hidden = !armed;
    // First time it becomes available, reveal it and start the idle countdown.
    if (armed && wasHidden) showControls();
    if (!armed && idleTimer) { clearTimeout(idleTimer); idleTimer = null; }
    var play = document.getElementById('tbPlayBtn');
    if (play) {
        play.classList.toggle('is-running', S.running);
        play.innerHTML = S.running ? '&#9208;' : '&#9654;';   // ⏸ / ▶
    }
}

/* Sample mode loops its clock so the display always looks alive. */
function tick() {
    if (S.sample && S.running && liveRemaining() <= 0) {
        S.remaining = 1200; S.fetchedAt = Date.now();
    }
    updateAll();
}

/* The repaint loop, locked to the clock's own second boundary.
 * A free-running setInterval(tick, 500) paints the right VALUE but at a phase
 * that has nothing to do with when the second turns over. Where the two sat
 * close together, timer jitter and each poll's few-ms change to the clock
 * offset carried the boundary back and forth across the tick, and a second
 * stayed up for half a second or a second and a half: the count stumbled.
 *
 * Two drivers, one job each:
 *  - A FRAME loop watches for the displayed second to change and repaints on
 *    the very frame it does. A timer cannot do this well: setTimeout lands
 *    anywhere from on time to a few tens of ms late (coarse OS timers, a busy
 *    thread), and that lateness differs second to second, which the eye reads
 *    as an uneven beat even at 1000ms +/- 40. A frame callback is tied to the
 *    screen's refresh, so every second turns over on the first frame it can
 *    and holds for the same number of frames.
 *  - A TIMER loop beats on the half second for everything else that rides
 *    updateAll, and covers the boundary too when frames are not running (a
 *    hidden tab gets no animation frames). */
var TICK_LAND_MS = 12;
var paintedSec = null;      // the whole second the last tick painted
var framePaintAt = 0;       // when the frame loop last painted a boundary
function shownSec() {
    var rem = liveRemaining();
    return isFinite(rem) ? Math.max(0, Math.floor(rem)) : null;
}
function nextTickDelay() {
    var rem = liveRemaining();
    if (!S.running || !isFinite(rem) || rem <= 0) return 500;
    var toBoundary = (rem - Math.floor(rem)) * 1000 + TICK_LAND_MS;   // ms until fmtClock's floor() drops
    if (toBoundary > 500 + TICK_LAND_MS) toBoundary -= 500;
    return Math.max(TICK_LAND_MS, toBoundary);
}
function safeTick() {
    try { tick(); } catch (e) { if (window.console) console.error(e); }
    paintedSec = shownSec();
}
function runTickLoop() {
    // The frame loop has just painted this boundary: do not repaint it a few
    // ms later, the work would only compete with the next frame.
    if (!(paintedSec === shownSec() && Date.now() - framePaintAt < 120)) safeTick();
    setTimeout(runTickLoop, nextTickDelay());
}
function runFrameLoop() {
    if (S.running && shownSec() !== paintedSec) { safeTick(); framePaintAt = Date.now(); }
    requestAnimationFrame(runFrameLoop);
}
function startClockLoops() {
    setTimeout(runTickLoop, 500);
    if (window.requestAnimationFrame) requestAnimationFrame(runFrameLoop);
}

/* ── Embed mode: the editor drives this page inside an iframe ─────────── */

if (window.TB_EMBED) {
    window.TBPreview = {
        builtins:  LAYOUTS,
        // Which built-in an unconfigured display shows, so the editor can
        // mirror it instead of guessing.
        defaultKey: DEFAULT_LAYOUT,
        // The named-font whitelist, so the editor's picker can never offer a
        // face this engine won't paint (same pattern as elementNames).
        fonts: FONTS,
        setLayout: function (layoutObj) { renderLayoutObj(layoutObj); },
        setState:  function (partial) { Object.assign(S, partial); refreshDerived(); updateAll(); },
        refresh:   function () { updateAll(); requestAnimationFrame(fitAll); },
        // Editor pins the screen it is editing so the preview shows it
        // regardless of the sample state; null returns to auto-by-condition.
        forceScreen: function (i) { forceScreen = (i === null || i === undefined) ? null : i; if (CURRENT_LAYOUT) buildScreen(pickScreen()); },
        activeScreenIndex: function () { return activeScreen; },
        elementNames: function () { return Object.keys(ELEMENTS).concat(Object.keys(customEls)); },
        // The canonical name behind any spelling (<round.num> and <level> are
        // one element), so the editor's Element styles can offer each element
        // once and match a style to it the way applyElStyle() will.
        resolveElement: function (name) { return resolveElement(name); },
        // The advertised (namespaced) element list: dotted names plus the
        // undotted icons and the layout's custom elements.
        elementNamesNS: function () {
            return ['clock'].concat(Object.keys(ELEMENT_NS)).concat(Object.keys(customEls));
        },
        // Condition expressions: the editor validates through the renderer's
        // own parser rather than reimplementing the grammar, so the tick the
        // author sees and the truth the display computes can never disagree.
        validateCondition: function (src) {
            var t = String(src || '').trim();
            if (t === '') return { ok: true, error: null };
            var c = compileCond(t);
            return { ok: !!c.fn, error: c.error };
        },
        // Streaming-URL check: the editor validates a pasted link through the
        // renderer's own normalizer (same reason as validateCondition — the
        // tick the author sees and what the display loads can never disagree).
        normalizeStreamUrl: function (raw) { return normalizeStreamUrl(raw); },
        // Exposed for the editor's paste check: without it the editor would
        // judge direct media URLs by the embed rules and call a perfectly good
        // .m3u8 unrecognised while the server accepted it.
        mediaStreamUrl: function (raw) { return mediaStreamUrl(raw); },
        conditionNames: function () { return COND_NAMES.slice(); },
        // Trigger "Test" button: run an action list right now, ignoring
        // when/cooldown/once — auditioning, not simulating.
        runActions: function (list) { runTriggerActions(list); },
        // QA hooks: the engine is IIFE-wrapped, so the suite observes sound
        // policy and would-be playback here instead of stubbing internals.
        // Exposed so a test can assert the warm-up ordering (ramp first, sound
        // second) without waiting on real audio.
        streamCfg: function () { return tbStreamCfg(); },
        sound: {
            on:   function () { return soundOn; },
            set:  function (v) { soundOn = !!v; },
            safe: function (v) { return safeSoundSrc(v); },
            hook: function (fn) { soundHook = fn; }
        },
        // Preview device toggle: force mobile/tablet/desktop conditions, or
        // null for honest detection. Triggers re-arm first so a device flip
        // never edge-fires a sound in the editor.
        device: function (d) {
            deviceOverride = (d === 'mobile' || d === 'tablet' || d === 'desktop') ? d : null;
            resetTriggers();
            updateAll();
        },
        // Current value of every element, for the editor's picker (so it can show
        // "<clock> — 12:31" and never drift from the renderer's real list).
        elementValues: function () {
            var out = {};
            Object.keys(ELEMENTS).forEach(function (n) { try { out[n] = String(ELEMENTS[n]()); } catch (e) { out[n] = ''; } });
            // The namespaced spellings too, so a picker showing blinds.small
            // can label it with the same live value smallBlind carries.
            Object.keys(ELEMENT_NS).forEach(function (n) {
                var t = ELEMENT_NS[n];
                if (ELEMENTS[t]) { try { out[n] = String(ELEMENTS[t]()); } catch (e) { out[n] = ''; } }
            });
            Object.keys(customEls).forEach(function (n) { out[n] = String(customEls[n]); });
            return out;
        },
        select:    function (pathStr) {
            document.querySelectorAll('.tb-selected').forEach(function (n) { n.classList.remove('tb-selected'); });
            if (pathStr === null || pathStr === undefined) return;
            var el = document.querySelector('[data-path="' + pathStr + '"]');
            if (el) el.classList.add('tb-selected');
        },
        onSelect: null
    };
    document.addEventListener('click', function (e) {
        var el = e.target.closest ? e.target.closest('[data-path]') : null;
        if (!el || !window.TBPreview.onSelect) return;
        e.preventDefault();
        window.TBPreview.onSelect(el.getAttribute('data-path'));
    }, true);
    window.addEventListener('resize', scheduleRefit);
    refreshDerived();
    // No seed paint. The editor pushes the real layout via setLayout as soon
    // as it boots, and anything painted here shows through as a flash of the
    // wrong design during the handoff (Classic did, once the editor stopped
    // booting on Classic itself). An empty root over the black page background
    // reads as loading instead. The update loop tolerates the layoutless
    // window: every consumer of CURRENT_LAYOUT guards on it, and the cell
    // arrays start empty. Seeding a trigger-free built-in is not an option
    // either, since any visible seed that differs from what the editor loads
    // brings the flash right back.
    startClockLoops();
} else {

/* ── Preview mode: the layout editor's Preview button ────────────────────
 * The editor writes the layout it is editing, the sample state its chip has
 * and the screen it has pinned to localStorage['tbe.preview'] on every
 * change; this tab paints it and follows the storage event, so what the
 * author sees here is what the editor shows, full-screen and live. No
 * polling, no picker, nothing saved: a layout that only exists in the editor
 * is shown without ever touching the server. */
var PREVIEW_KEY = 'tbe.preview';
function applyPreview(raw) {
    var d = null;
    try { d = JSON.parse(raw || 'null'); } catch (e) { d = null; }
    if (!d || !d.layout) return;
    if (d.state && typeof d.state === 'object') { Object.assign(S, d.state); refreshDerived(); }
    forceScreen = (d.screen === null || d.screen === undefined) ? null : (d.screen | 0);
    renderLayoutObj(d.layout);
    updateAll();
    requestAnimationFrame(fitAll);
}
function bootPreview() {
    try { applyPreview(localStorage.getItem(PREVIEW_KEY)); } catch (e) {}
    window.addEventListener('storage', function (e) { if (e.key === PREVIEW_KEY) applyPreview(e.newValue); });
}

/* ── Layout picker (display mode) ─────────────────────────────────────── */

var sel = document.getElementById('tbLayoutSelect');
var saved = null;
try { saved = localStorage.getItem('tb_layout'); } catch (e) {}
var params = new URLSearchParams(location.search);
// Priority: explicit ?layout= URL > the event's stored choice (a saved row
// OR a built-in key) > this browser's remembered pick > classic.
var eventLayoutId = (typeof TB_EVENT_LAYOUT_ID !== 'undefined' && TB_EVENT_LAYOUT_ID) ? (TB_EVENT_LAYOUT_ID | 0) : null;
var eventLayoutKey = (typeof TB_EVENT_LAYOUT_KEY !== 'undefined' && TB_EVENT_LAYOUT_KEY) ? String(TB_EVENT_LAYOUT_KEY) : null;
var urlOverride = !!params.get('layout');
var manualOverride = false;   // picking at the TV opts out of following, until reload
var pick = params.get('layout')
        || (eventLayoutId ? 'id:' + eventLayoutId : null)
        || (eventLayoutKey && LAYOUTS[eventLayoutKey] ? eventLayoutKey : null)
        || saved;

// A key names one timer, and that timer names one layout, so a scanned screen
// can read the layout it is meant to show without an account.
function castKeyParam() {
    var k = (typeof TB_KEY !== 'undefined' && TB_KEY) ? TB_KEY : null;
    return k ? '&key=' + encodeURIComponent(k) : '';
}

// Follow the event's binding live: when get_state reports a different
// binding (row id or built-in key) than the one applied, swap. Overrides win.
onEventLayout = function (lid, lkey) {
    lid = lid ? (lid | 0) : null;
    lkey = lkey ? String(lkey) : null;
    if (urlOverride || manualOverride || (lid === eventLayoutId && lkey === eventLayoutKey)) return;
    eventLayoutId = lid;
    eventLayoutKey = lkey;
    if (lid) {
        // A scanned screen asks by KEY: it may not be logged in, and even if it
        // is, the layout belongs to the host rather than to whoever scanned it.
        fetch('/timer_layouts_dl.php?action=get_layout&id=' + lid + castKeyParam())
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (j && j.ok && j.layout) {
                    renderLayoutObj(j.layout);
                    if (sel) sel.value = 'id:' + lid;
                }
            })
            .catch(function () {});
    } else if (lkey && LAYOUTS[lkey]) {
        renderLayout(lkey);
        if (sel) sel.value = lkey;
    }
    // binding cleared entirely: keep showing what's up
};

// The picker only exists when the corner bar does — a scanned screen has no
// bar, and populating a control that is not there threw on the first
// appendChild and took the whole display with it.
if (sel) {
    Object.keys(LAYOUTS).forEach(function (k) {
        var o = document.createElement('option');
        o.value = k; o.textContent = LAYOUTS[k].name;
        sel.appendChild(o);
    });

    // Saved layouts load after the built-ins; the picker groups them.
    fetch('/timer_layouts_dl.php?action=get_layouts')
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (!j || !j.ok || !j.layouts.length) return;
            var grp = document.createElement('optgroup');
            grp.label = 'Saved';
            j.layouts.forEach(function (L) {
                var o = document.createElement('option');
                o.value = 'id:' + L.id;
                o.textContent = L.name + (L.is_global ? ' (site)' : (L.league_name ? ' (' + L.league_name + ')' : ''));
                grp.appendChild(o);
            });
            sel.appendChild(grp);
            // Only reflect the choice in the control. Rendering it happens at
            // boot below, because this list never arrives on a screen that has
            // no picker — which is how a scanned display ended up showing the
            // built-in default instead of the layout the host chose.
            if (/^id:\d+$/.test(pick || '')) sel.value = pick;
        })
        .catch(function () {});
}

function applyPick(v) {
    if (/^id:\d+$/.test(v)) {
        fetch('/timer_layouts_dl.php?action=get_layout&id=' + v.slice(3) + castKeyParam())
            .then(function (r) { return r.json(); })
            // Accept both stored shapes: single-screen {root} and the
            // normalized {screens:[…]} every editor save produces. The old
            // .root-only guard silently ignored all multi-screen layouts.
            .then(function (j) { if (j && j.ok && j.layout && (j.layout.root || j.layout.screens)) renderLayoutObj(j.layout); })
            .catch(function () {});
    } else {
        renderLayout(v);
    }
}

if (!/^id:\d+$/.test(pick || '') && !LAYOUTS[pick]) pick = DEFAULT_LAYOUT;
// First paint, independent of the picker: a saved layout is fetched by id (with
// the cast key when there is one), a built-in is rendered outright. A preview
// tab paints from the editor's handover instead (bootPreview, at boot below).
if (!window.TB_PREVIEW) applyPick(pick);
if (sel) {
    if (LAYOUTS[pick]) sel.value = pick;
    sel.addEventListener('change', function () {
        manualOverride = true;   // a hands-on pick at the display wins over the event binding
        try { localStorage.setItem('tb_layout', sel.value); } catch (e) {}
        applyPick(sel.value);
    });
}

window.addEventListener('resize', scheduleRefit);
window.addEventListener('orientationchange', scheduleRefit);

// Keyboard control on a live, event-linked display: Space start/stop, Left/Right
// previous/next level. Only reaches the wire when controlArmed() (a session,
// the viewer can control it, a CSRF token, not the editor preview); the server
// re-checks manage rights on every command. Suppressed while typing.
document.addEventListener('keydown', function (e) {
    if (e.target.closest && e.target.closest('input, textarea, select, [contenteditable]')) return;
    if (!controlArmed()) return;
    if (e.code === 'Space') { e.preventDefault(); sendCommand('toggle_play'); }
    else if (e.code === 'ArrowRight') { e.preventDefault(); sendCommand('skip_next'); }
    else if (e.code === 'ArrowLeft')  { e.preventDefault(); sendCommand('skip_prev'); }
});

/* ── Keep the screen awake ────────────────────────────────────────────────
 * A tournament clock is watched, not touched, so the phone or tablet showing it
 * dims and sleeps mid-level. Both mechanisms, exactly as timer.js does it:
 *
 *   navigator.wakeLock  — the real API, but absent on iOS Safari over plain
 *                         HTTP, which is precisely how a LAN second screen is
 *                         opened from a QR code.
 *   NoSleep.js          — a hidden silent video; the only thing that works
 *                         there. Needs a genuine user gesture to start.
 *
 * So: try the API on load, and try BOTH again inside the first tap. The banner
 * says so, and removes itself the moment either one takes. */
var wakeLock = null, wakeHeld = false, noSleep = null, noSleepOn = false;
var wakeBanner = document.getElementById('tbWakeBanner');
try { if (typeof NoSleep !== 'undefined') noSleep = new NoSleep(); } catch (e) {}

function hideWakeBanner() {
    if (!wakeBanner) return;
    wakeBanner.style.opacity = '0';
    setTimeout(function () { if (wakeBanner) wakeBanner.remove(); wakeBanner = null; }, 600);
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
    if (!('wakeLock' in navigator) || wakeHeld) return;
    try {
        navigator.wakeLock.request('screen').then(function (wl) {
            wakeLock = wl; wakeHeld = true; if (!wakeNeedsVideo()) hideWakeBanner();
            // iOS can drop the lock while the page is still showing; ask again.
            wl.addEventListener('release', function () { wakeLock = null; wakeHeld = false; if (document.visibilityState === 'visible') setTimeout(requestWakeLock, 1000); });
        }).catch(function () {});
    } catch (e) {}
}
function acquireWakeFromGesture() {
    requestWakeLock();                       // the gesture is captured at call time
    startWakeVideo();
    if (!noSleep || noSleepOn) return;
    var p;
    try { p = noSleep.enable(); } catch (e) { return; }
    if (p && typeof p.then === 'function') {
        p.then(function () { noSleepOn = true; if (!wakeNeedsVideo()) hideWakeBanner(); }).catch(function () {});
    } else {
        noSleepOn = true; if (!wakeNeedsVideo()) hideWakeBanner();  // older builds resolve synchronously
    }
}
// Nothing to prompt on a desktop: it does not sleep out from under a viewer,
// and a banner asking for a tap would just be noise on a projector feed.
if (!('ontouchstart' in window) && !navigator.maxTouchPoints) hideWakeBanner();
requestWakeLock();
document.addEventListener('click', acquireWakeFromGesture, true);
document.addEventListener('touchend', acquireWakeFromGesture, true);
document.addEventListener('visibilitychange', function () {
    if (document.visibilityState !== 'visible') return;
    wakeHeld = false;
    requestWakeLock();     // NoSleep needs a fresh gesture, so it is not restarted here
    poll();                // and resync at once — a hidden tab has throttled intervals
});

refreshDerived();
if (window.TB_PREVIEW) bootPreview();
else applyPick(LAYOUTS[pick] ? pick : DEFAULT_LAYOUT);
poll();   // a no-op with no session and no key, as in a preview tab
startClockLoops();
setInterval(poll, 2000);
}
})();
