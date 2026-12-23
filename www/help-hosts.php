<?php
require_once __DIR__ . '/auth.php';

// Without this the nav partial sees a GUEST even when someone is signed in
// ($user is only set inside require_login, which a public page never calls) —
// and with landing-page mode on, a guest gets no nav at all.
$current = current_user();

$site_name   = get_setting('site_name', 'Game Night');
$nav_active  = 'help';
$allow_reg   = get_setting('allow_registration', '1') === '1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Host Guide &mdash; <?= htmlspecialchars($site_name) ?></title>
    <?php render_seo_meta('Host Guide', 'Step-by-step guide to hosting a game night: set up a league, invite guests, adjust event settings, track RSVPs, and run the tournament timer.', 'help-hosts.php'); ?>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .help-wrap { max-width: 760px; margin: 2rem auto 4rem; padding: 0 1.5rem; }
        .help-wrap h1 { font-size: 2rem; margin-bottom: .5rem; }
        .help-wrap .subtitle { color: var(--fg-64748b, #64748b); margin-bottom: 2.5rem; font-size: 1.05rem; }
        .help-step { margin-bottom: 2.5rem; }
        .help-step h2 { font-size: 1.35rem; margin: 0 0 .75rem; display: flex; align-items: center; gap: .6rem; }
        .help-step .step-num {
            display: inline-flex; align-items: center; justify-content: center;
            width: 32px; height: 32px; border-radius: 50%;
            background: var(--accent, #2563eb); color: #fff;
            font-size: .95rem; font-weight: 600; flex-shrink: 0;
        }
        .help-step p { margin: .5rem 0; line-height: 1.6; color: var(--fg-334155, #334155); }
        .help-step ul { margin: .5rem 0 .5rem 1.25rem; line-height: 1.6; color: var(--fg-334155, #334155); }
        .help-step .hint {
            background: var(--bg-f1f5f9, #f1f5f9); border-left: 3px solid #94a3b8;
            padding: .75rem 1rem; margin: .75rem 0; font-size: .92rem; color: var(--fg-475569, #475569);
            border-radius: 4px;
        }
        .help-step img.help-shot {
            max-width: 100%; height: auto; border: 1px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 6px;
            margin: .75rem 0; display: block;
        }
        .help-cta {
            text-align: center; padding: 2.5rem 1rem;
            background: var(--bg-f8fafc, #f8fafc); border-radius: 8px; margin-top: 2rem;
        }
        .help-cta p { color: var(--fg-475569, #475569); margin-bottom: 1.25rem; }
        .help-back { display: inline-block; margin-bottom: 1rem; color: var(--fg-64748b, #64748b); text-decoration: none; font-size: .9rem; }
        .help-back:hover { color: var(--fg-2563eb, #2563eb); }
    </style>
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>

<div role="main" class="help-wrap">
    <a href="/" class="help-back">&larr; Back to home</a>
    <h1>Host Guide</h1>
    <p class="subtitle">Everything you need to run a game night, start to finish &mdash; from setting up your group to running the tournament clock.</p>
    <div class="hint" style="margin-bottom:1.5rem"><strong>New here?</strong> The home page shows a <em>Your first game night</em> card with the four steps that matter, each ticking itself off as you go, and the pages it points to carry short tips of their own. This guide is the long version of the same path.</div>

    <div class="help-step">
        <h2><span class="step-num">1</span> Set up your league <em style="font-weight:400;color:var(--fg-64748b, #64748b);font-size:1rem">(optional)</em></h2>
        <p>A <strong>league</strong> is your private group &mdash; your poker crew, board game club, or any circle. It scopes events, contacts, and stats so different groups don't see each other's stuff.</p>
        <p>From the home page, open <a href="/leagues.php"><strong>Leagues</strong></a> in the nav and create one. Give it a name and you're done.</p>
        <p><strong>Getting people in.</strong> The league's <strong>Settings</strong> tab has its invite link, with <strong>Show QR</strong> to put a code on your screen for new players to scan and <strong>Print</strong> for a card to leave on the table. Whoever scans it joins the league (or asks to, if you approve joins) without being added to any game. Managers have their own link and code on the <strong>Members</strong> tab, and so does every member once you switch on <strong>Members can invite people</strong>; you see who invited each new player. <strong>Regenerate</strong> stops every one of those links and any printed code.</p>
        <p><strong>Known as.</strong> Members show up under their screen names. On the league's <strong>Members</strong> tab, owners and managers can give each member a <em>Known as</em> name ("Mike R." for pokerking77) that everyone in the league then sees on the standings, the player pages and the guest picker. A name you typed when adding a contact becomes their known-as name on its own once they link their account.</p>
        <img class="help-shot" width="695" height="674" decoding="async" src="/img/help/leagues-create.png?v=<?= @filemtime(__DIR__ . '/img/help/leagues-create.png') ?: 0 ?>" alt="League creation form">
        <div class="hint"><strong>This step is optional</strong> &mdash; you can create and run events without a league at all. A league only matters when you want to keep separate groups' events, contacts, and stats apart. If you only ever host the same crew, you can skip it.</div>
    </div>

    <div class="help-step">
        <h2><span class="step-num">2</span> Add your roster <em style="font-weight:400;color:var(--fg-64748b, #64748b);font-size:1rem">(optional, but recommended)</em></h2>
        <p>Open <a href="/contacts.php"><strong>Contacts</strong></a> and add the people you'll invite. You can add them by name plus email or phone &mdash; <em>they don't need to sign up first</em>.</p>
        <ul>
            <li>Bulk-add with <strong>Import CSV</strong>: a file of names and emails, one per line (<strong>Export CSV</strong> gives you the shape)</li>
            <li>When a contact later creates an account on the site, they auto-link to the entry you already made &mdash; no double work</li>
            <li><strong>Groups</strong>: switch the Contacts page from <strong>People</strong> to <strong>Groups</strong> and press <strong>+ New group</strong> to name a set of people (&ldquo;Regulars&rdquo;, &ldquo;Backups&rdquo;) and tick who is in it. A person can be in several groups. A league has groups of its own, kept by its owner and managers on the league&rsquo;s <strong>Members</strong> tab. A group&rsquo;s name is your own label: guests and ordinary league members never see it.</li>
        </ul>
        <img class="help-shot" width="1600" height="578" loading="lazy" decoding="async" src="/img/help/contacts-add.png?v=<?= @filemtime(__DIR__ . '/img/help/contacts-add.png') ?: 0 ?>" alt="Adding a contact">
        <div class="hint"><strong>Optional, but recommended.</strong> A saved roster makes inviting people in the next step a couple of clicks instead of retyping the same emails every event &mdash; but you can always invite someone who isn't in your contacts yet.</div>
    </div>

    <div class="help-step">
        <h2><span class="step-num">3</span> Create the event</h2>
        <p>Click <strong>+ Add Event</strong> on the home page or the <a href="/calendar.php"><strong>Calendar</strong></a>, or click the date you want on the calendar grid (<a href="/my_events.php"><strong>My Events</strong></a>, under your avatar menu, has the same button). The <strong>Add Event</strong> page opens with everything on one screen: the event itself across the top, a toolbar of options under it, and the guest list below.</p>
        <p>The core fields:</p>
        <ul>
            <li><strong>League</strong>: the group this event belongs to, or <strong>None</strong>.</li>
            <li><strong>Who Can Join</strong>: <em>Invited Players Only</em> (just the people you invite can see it and join), <em>All League Members</em> (everyone in the league can see it and join, or ask to), or <em>Anyone (Public)</em>, for site admins.</li>
            <li>The <strong>colour</strong> swatch beside the heading tags the event on the calendar.</li>
            <li><strong>Title</strong> (required), <strong>Date</strong> (required; today to start), <strong>Time</strong> (7:00 PM to start) and <strong>Duration</strong> (30m to 8h, or none).</li>
            <li><strong>Venue name</strong> and <strong>Address</strong>, both optional; the event page turns an address into an <em>Open in Maps</em> link.</li>
        </ul>
        <p>Need notes for guests? Click <strong>+ Description</strong>. Then the buttons at the right of the toolbar: with nobody on the guest list yet there is just <strong>Add Event</strong>. Once you have added guests it reads <strong>Save without sending</strong>, beside a green <strong>Save &amp; Send Invites</strong> that saves and sends every invitation straight away. Either way you land on the event's page, and anything unsent can be sent from there.</p>
        <img class="help-shot" width="1600" height="331" loading="lazy" decoding="async" src="/img/help/event-create.png?v=<?= @filemtime(__DIR__ . '/img/help/event-create.png') ?: 0 ?>" alt="The Add Event page with a title, date and venue filled in, the Poker and Reminders toggles on, and a single Add Event button">
        <div class="hint"><strong>Who Can Join</strong> controls who can <em>see</em> the event and put themselves on it. Sending invitations is a separate step (next): with <em>Invited Players Only</em> you can invite people, even in waves, without the rest of your league seeing the game or joining it before their turn.</div>
    </div>

    <div class="help-step">
        <h2><span class="step-num">4</span> Invite your guests</h2>
        <p>The guest list is the bottom half of the same page. <strong>Invited</strong> is on the right. On the left, <strong>All users</strong> lists the people you can pick from: your saved Contacts who have an account, plus the members of the league you chose. A brand-new host sees only themselves there, which is normal. Search with the box at the top, then move people across with the arrow buttons (<strong>&rsaquo;</strong> adds the selected, <strong>&raquo;</strong> adds everyone, <strong>&lsaquo;</strong> and <strong>&laquo;</strong> take them back), or double-click a name. On a phone, tap <strong>+ Add from users</strong> above the Invited list to open that same list full-screen: a tap adds a name, a second tap takes it off, and <strong>Done</strong> brings you back.</p>
        <ul>
            <li>Inviting someone who isn't on the site? Click <strong>+ Add Name</strong> above the Invited list and type their name and an email address or phone number; they don't need an account. For a first event this is the way in, and everyone you add is saved to your Contacts for next time.</li>
            <li>For each invitee you can preset an <strong>RSVP</strong> (Yes / No / Maybe) and a <strong>Role</strong>: <em>Invitee</em> or <em>Manager</em> (a Manager can edit the event with you).</li>
            <li>On a league event, tick <strong>Hide non-members</strong> to narrow the left list to your league.</li>
            <li><strong>People from</strong>, above the list of names, chooses whose people that list shows: your contacts, or one of your leagues. It does not move the event. The <strong>League</strong> field at the top still decides who can see the game, who can run it and whose standings it counts in, so to borrow players from another league, change <strong>People from</strong> and leave <strong>League</strong> alone.</li>
            <li><strong>+ Add a group</strong>, above the Invited list, adds everyone in one of your groups, or every member of the event&rsquo;s league, in one go. Anyone already on the list is skipped. The group is copied as it stands: changing the group later does not change this event.</li>
            <li><strong>Inviting in waves.</strong> To ask your regulars first and your backups only if seats are left, press <strong>+ Add a later wave</strong> under the Invited list. The list splits into sections, each under its own header: <em>First invitations</em>, then <em>Wave 2: not invited yet</em>. From then on the people you add go into the wave, whichever way you add them: from the list of users, with <strong>+ Add Name</strong> or with <strong>+ Add a group</strong>. The section new people join is tinted and its button reads <strong>Adding here</strong>; press another section's name, or its <strong>+ Add people</strong>, to add there instead. You can also drag someone already on the list into a wave. People in a wave are not invited, cannot see the event and get no reminders until you send their wave. You send a wave yourself from the event page (step 6). To have it go out by itself, switch on <strong>Schedule send</strong> on the wave's header and pick a date and time: it goes out at that moment if a seat is open. Waves use <em>First to say yes</em> seating (step 5), so adding one switches the event to it and says so. Only someone who has not been invited yet can be moved into a wave.</li>
            <li><strong>From the keyboard:</strong> Tab into either list and the arrow keys walk the names, selecting as they go (hold Shift to select a run); Enter invites a name from All users or removes one from Invited, Delete removes too, and Alt+&uarr; / Alt+&darr; move an invited guest up or down the list, which in <em>List order</em> seating is the order that decides who gets a seat when the event is full.</li>
        </ul>
        <p>Every invitee gets a <strong>one-tap RSVP link</strong> delivered however they prefer, email, SMS or WhatsApp, so they can answer without logging in. <strong>Save &amp; Send Invites</strong> sends them as you save; <strong>Save without sending</strong> holds them, and the event page offers a <strong>Send Invitations</strong> button when you're ready. To have them go out by themselves later, switch on <strong>Send the invitations later</strong> at the top of the Invited list (with waves, it is <strong>Schedule send</strong> on the <em>First invitations</em> header) and pick a date and time: they go out within a few minutes of it and you get a notice when they have. Until then nobody is sent anything, not even a reminder. A later wave timed before them waits for them.</p>
        <img class="help-shot" width="1600" height="775" loading="lazy" decoding="async" src="/img/help/event-invite.png?v=<?= @filemtime(__DIR__ . '/img/help/event-invite.png') ?: 0 ?>" alt="The guest list: All users on the left, Invited on the right with two guests typed into + Add Name rows, and the Save & Send Invites button above">
        <p><strong>Inviting people you don't have a number for?</strong> Save the event, then tap <strong>Share invite</strong> on the event page. <strong>Share&hellip;</strong> opens your phone's share sheet, so you can AirDrop the link to the phones around you or post it in a group chat; <strong>Show QR</strong> puts a code on your screen for people to scan. Whoever opens it types their name and an email or phone and lands on your list. With <strong>People who join need my OK</strong> ticked (the default) they wait in <em>Pending Approval</em> until you let them in. The link shows the venue's name and how many seats are left, but not the address; guests get that once they're on the list. To show who's coming there too, set <strong>Guest list</strong> to <em>Public on the invite link</em> in the editor's Guest options. <strong>Turn link off</strong> stops a link that went further than you meant.</p>
        <p><strong>Want the invite to look like your party?</strong> Open the event and choose <strong>More &rarr; Invite design</strong> (or <strong>Save &amp; design invite</strong> in the editor, which saves without sending anything). Pick a ready-made look or put your own together: a <strong>cover picture</strong> (a photo, a poster or a GIF), a <strong>background</strong>, an <strong>accent colour</strong>, a <strong>title font</strong> and an <strong>effect</strong> such as confetti or falling chips that plays for a few seconds when the invite opens. The preview beside the choices is the real invite, and each pick is saved as you make it. Your guests see the design on the shared invite link, on their own link and on the QR poster; the invitation email carries the cover and the accent colour, and the cover is the picture that shows when the link is pasted into a chat. Design it before you send the invitations and the email goes out wearing it. If you have connected Claude to your account, you can also just ask it: &ldquo;make the invite look like a casino night&rdquo; picks a look, and &ldquo;use the same look as last month&rsquo;s game&rdquo; copies one over, cover picture and all. A new cover picture is still added here on the site.</p>
        <div class="hint">You don't have to line everyone up now; you can also add players <strong>later, during check-in</strong> on event day, by typing their name on the dashboard or letting them register through the walk-in QR code (see step 7).</div>
        <div class="hint">Each guest's contact method comes from their own profile, so the site routes each invite correctly; you don't pick the channel per person. In the Invited list the glyph on a green chip beside a name is the address their invites go to; a bare grey one is on file but not used. For a guest without an account it follows the <strong>Invite via</strong> setting on your Contacts page. Guests with accounts can also <strong>Sign up to attend</strong> on their own and <strong>Leave this event</strong> later if plans change. You are not on your own guest list until you put yourself there: <strong>Add yourself to the guest list</strong> on the event page does it.</div>
    </div>

    <div class="help-step">
        <h2><span class="step-num">5</span> Adjust the event's settings</h2>
        <p>The toolbar under the event fields holds the options that shape how it behaves:</p>
        <ul>
            <li><strong>Poker</strong> (on to start) shows the poker row: <strong>Type</strong> (<em>Tournament</em> or <em>Cash</em>), <strong>Buy-in $</strong>, <strong>Tables</strong>, <strong>Seats</strong>, a <strong>Deadline</strong> for RSVPs (None / 24h / 48h / 72h), and <strong>Played</strong>: in person, or online at FinalTable, which adds a <strong>Game</strong> and <strong>Betting</strong> pick. A capacity line totals the seats.</li>
            <li><strong>Reminders</strong> (on to start): the <strong>Send reminders</strong> dropdown lists the reminders that will go out, each a number and a unit before the start (<strong>2 days</strong> and <strong>12 hours</strong> to begin with). Change a number or its unit, press <strong>+ Add reminder</strong> for another (up to six, say <strong>30 minutes</strong> before), or the &times; to drop one. With every row removed, none are sent.</li>
            <li><strong>Guest options</strong> opens a small menu: <strong>Waitlist</strong> (once you're at capacity, extra guests are marked <em>Waitlisted</em>), <strong>Seating</strong> (shown once the event has a seat limit; see below), <strong>Require approval</strong> (RSVPs need your sign-off; guests sit at <em>Pending</em> until you approve them), <strong>Guest list</strong> (who sees it: <em>Guests see it</em>, where a guest sees who else is coming once they sign in and anyone opening a link without signing in sees only a headcount; <em>Hidden</em>, where guests can't see who else is coming; or <em>Public on the invite link</em>, where anyone who opens your shared invite link or a guest's own link sees who's on the list without signing in, as first name and last initial), and, when Poker is off, <strong>Max guests</strong> (blank for no limit; with Poker on, capacity is tables &times; seats).</li>
        </ul>
        <p><strong>Seating</strong> decides who gets a seat when you invite more people than fit:</p>
        <ul>
            <li><strong>List order</strong> (what a new event starts with): the top of your Invited list holds the seats, and everyone below the cutoff waits. They move up, in list order, as people above them say No.</li>
            <li><strong>First to say yes</strong>: everyone on the list is invited, and the invitation says how many seats there are. A Yes takes a seat; a Maybe takes none. A Yes that arrives after the last seat is kept on the waiting list in the order it came in, and that guest is told their place. When a seated guest says No or is removed, the first person waiting gets the seat at once: they are told, and so are you. With <strong>Waitlist</strong> off, a Yes to a full game is turned away instead. The poker RSVP <strong>Deadline</strong> does not apply here.</li>
        </ul>
        <p>Either way you can seat anyone yourself with <strong>Give seat</strong>, a walk-in or a buy-in at the table always gets a seat, and lowering the seat count never takes a seat away from someone who has one.</p>
        <p>To change any of this later, open the event, click <strong>Edit</strong>, adjust, and <strong>Save Changes</strong>.</p>
        <img class="help-shot" width="1600" height="589" loading="lazy" decoding="async" src="/img/help/event-settings.png?v=<?= @filemtime(__DIR__ . '/img/help/event-settings.png') ?: 0 ?>" alt="The toolbar with Poker and Reminders on and the Guest options menu open, with the poker row beneath">
        <div class="hint">As guests respond, each one carries a status: <strong>Approved</strong>, <strong>Pending</strong> (awaiting your approval), <strong>Waitlisted</strong> (past capacity), <strong>Denied</strong>, or <strong>Not invited yet</strong> (in a later wave you have not sent).</div>
    </div>

    <div class="help-step">
        <h2><span class="step-num">6</span> Track RSVPs</h2>
        <p>Open the event and look at the <strong>Invites</strong> list. You'll see each person's response &mdash; yes, no, maybe, or no answer yet &mdash; and you can change it for them or hit <strong>Resend</strong> to send their invitation again.</p>
        <p>If the invitations are set to go out later, a blue line says when and to how many people, with <strong>Change time</strong>, <strong>Clear time</strong> and <strong>Send now</strong>. Invitations not sent yet with no time show <strong>Set a time</strong> beside <strong>Send Invitations</strong>.</p>
        <p>If the event has later waves, a <strong>Waves of invitations</strong> box sits above the list. It shows how many seats are open and, for each wave, how many people are still waiting to be invited. <strong>Send now</strong> invites that wave on the spot, whether or not seats are open; <strong>Set a time</strong> has it go out by itself. A wave whose time comes while every seat is taken is <em>not</em> sent: you get a notice saying so, the box shows it in amber, and <strong>Send now</strong> is still there if you want them invited anyway. In <em>First to say yes</em> seating the list also has a <strong>Waitlist</strong> group in the order people answered, each with a <strong>Give seat</strong> button.</p>
        <p><strong>More &rarr; Message history</strong> (or <strong>History</strong> at the top of the Invites list) shows everything the event has sent and received: each invitation, reminder and message, who it reached and how, what people replied, and the reminders still to go out &mdash; as a timeline, or one thread per guest.</p>
        <p>Reminder messages go out automatically before the event &mdash; you don't need to nudge anyone manually. They reach every approved guest who hasn't said no, including people you typed in without an account; anyone who answers No is skipped, and anyone you take off the list stops getting them.</p>
        <img class="help-shot" width="723" height="573" loading="lazy" decoding="async" src="/img/help/event-rsvps.png?v=<?= @filemtime(__DIR__ . '/img/help/event-rsvps.png') ?: 0 ?>" alt="Guest RSVP list">
        <div class="hint"><strong>Calling it off?</strong> Open the event, choose <strong>More &rarr; Cancel event</strong>, and everyone on the guest list is told it is off. The event stays on your calendar and in My Events, marked <em>Cancelled</em>: it takes no RSVPs or walk-ins and its game can't be run, but <strong>Duplicate event</strong> turns it into a new one whenever you are ready. A cancelled or past event can also be deleted for good.</div>
    </div>

    <div class="help-step">
        <h2><span class="step-num">7</span> Start the game</h2>
        <p>On event day, open the event and press <strong>Manage Game</strong>. An event saved with <strong>Poker</strong> on (the usual case; it is on unless you turned it off) already has its game, with the buy-in, tables and seats you set, and everyone who answered Yes is on the list. You land straight on the dashboard.</p>
        <p>An event saved without poker shows a short <strong>Start Poker Session</strong> form first instead: the game type (<em>Tournament</em> or <em>Cash Game</em>), the buy-in, for a tournament the rebuy, add-on and starting chips, and the number of tables. <strong>Create Session &amp; Import Players</strong> pulls in everyone who RSVP'd Yes.</p>
        <p>On the dashboard, add walk-ins with the name field and <strong>+ Add</strong>, filter by <strong>All / RSVP Yes / Playing / Out</strong> (guests who have not said Yes yet, and guests who said No, wait under a <strong>haven't said yes</strong> and a <strong>said no</strong> line at the foot of All, out of the count; <strong>Show</strong> brings them back for someone who turns up anyway), and tick <strong>Buy In</strong> as each player pays: that checks them in and gives them a seat. The <strong>Table</strong> view shows who sits where, with <strong>Move&hellip;</strong>, <strong>Add Table</strong> when the room outgrows one, and <strong>Balance</strong> to even the tables out. The <strong>QR</strong> button opens a registration screen players can scan to sign themselves in, and <strong>? Help</strong> on the dashboard explains every control on it. From the keyboard, the arrow keys move along the view strip and Setup's tabs, Escape closes a dialog, a menu or Setup, and on a phone the <strong>&#9662;</strong> at the end of a player's card opens it.</p>
        <img class="help-shot" width="1280" height="860" loading="lazy" decoding="async" src="/img/help/checkin-start.png?v=<?= @filemtime(__DIR__ . '/img/help/checkin-start.png') ?: 0 ?>" alt="The check-in dashboard with a session running: player rows with buy-in, rebuys, table, seat and status, the Setup button, the List / Table / Log / Payouts / Chop views, and the prize pool">
        <p>When you're ready to play, click <strong>Timer</strong> to put the tournament clock on the big screen. It runs the blind schedule from <strong>Setup &rarr; Blinds</strong>, with your default structure loaded for you, breaks included. Everything about the game, blinds included, is edited in <strong>Setup</strong>, which is the next step.</p>
        <img class="help-shot" width="1138" height="1119" loading="lazy" decoding="async" src="/img/help/blind-structure.png?v=<?= @filemtime(__DIR__ . '/img/help/blind-structure.png') ?: 0 ?>" alt="Setup → Blinds: the level grid with durations, blinds, antes, a break and start times">
        <p>New games open on the <strong>Tournament Timer</strong>, with designable layouts, break and final-table screens, a QR code that puts the clock on any phone or TV, and sounds. If you would rather have <strong>Tournament Timer Classic</strong>, the original, choose it under <strong>Settings</strong> and your new games start there instead; any single game can switch either way under <strong>Setup &rarr; Timer</strong>. A game that is still on Classic asks you, once, whether you would like to move to the Tournament Timer.</p>
        <img class="help-shot" width="500" height="350" loading="lazy" decoding="async" src="/img/help/timer-choice.png?v=<?= @filemtime(__DIR__ . '/img/help/timer-choice.png') ?: 0 ?>" alt="The one-time prompt: Try the Tournament Timer, with Not now, Keep Classic and Use the Tournament Timer buttons" style="max-width:min(420px, 100%)">
        <p>If you can manage the game, the display carries a control tray along its bottom edge: start / stop, previous and next level, <strong>&minus;1m</strong> / <strong>+1m</strong>, reset the level, undo, fullscreen, and <strong>Exit</strong> back to check-in. From a keyboard, the space bar starts and stops and the arrow keys step a level. Everyone else sees a clean clock. Eliminations and rebuys are marked here on the check-in dashboard as the night goes on (every player row has them), and the display follows.</p>
        <img class="help-shot" width="1600" height="900" loading="lazy" decoding="async" src="/img/help/timer-running.png?v=<?= @filemtime(__DIR__ . '/img/help/timer-running.png') ?: 0 ?>" alt="The Tournament Timer's Default Layout on a live game: the clock, blinds, next level and next break, players, average stack, entries and prize pool, the QR code, and the control tray along the bottom">
        <p>To put the clock on a TV, open <strong><?= htmlspecialchars(preg_replace('#^https?://#', '', rtrim(get_site_url(), '/')), ENT_QUOTES | ENT_SUBSTITUTE) ?>/tv</strong> in the TV's web browser (bookmark it for next time). It shows a short code and a QR code: scan the QR code with your phone, or press <strong>TV</strong> on the check-in dashboard and type the code, then tap the game. The TV switches to the clock in a few seconds and runs on its own. This works from an iPhone or iPad too. With a Chromecast, Chrome on a laptop or an Android phone can instead use the <strong>Cast</strong> button in the timer's corner.</p>
        <div class="hint">The display, putting it on more screens and building a layout of your own are covered in the <a href="/help-timer.php">Timer Guide</a>. Prefer the original clock? <strong>Tournament Timer Classic</strong> is a switch away under Setup &rarr; Timer.</div>
        <p>At the end, <strong>Finish</strong> locks in the standings and payouts and the stats update. It warns first if players are still in or no payout structure is set, and <strong>Reopen</strong> puts the game back if something was wrong. A tournament finishes by itself when the last player is eliminated.</p>
        <div class="hint"><strong>Payouts aren't loaded by default.</strong> A game made from the event's Poker settings starts with no payout structure, so the <strong>Payouts</strong> card is empty. If you want payout tracking (who finishes in the money, and for how much), set up a split first: <strong>Edit in Setup</strong> on the Payouts card, which is <strong>Setup &rarr; Payouts &amp; Rewards</strong>.</div>
        <div class="hint">If you turned on <strong>Approval</strong> for the event, players who register by scanning the QR code land in <strong>pending approval</strong> until you wave them in from the check-in dashboard.</div>
    </div>

    <div class="help-step">
        <h2><span class="step-num">8</span> Set the game up</h2>
        <p>Everything that defines the game lives behind the <strong>Setup</strong> button on the check-in dashboard. It opens an editor with a tab per topic:</p>
        <ul>
            <li><strong>Game</strong> &mdash; game type, buy-in, rebuys and add-ons, how many rebuys and add-ons are free with the buy-in, the level after which rebuys close, starting chips, tables and seats, and which league the event belongs to.</li>
            <li><strong>Payouts &amp; Rewards</strong> &mdash; the payout split, plus points, entry-ticket values, prize labels, bounties and jackpots.</li>
            <li><strong>Blinds</strong> &mdash; the level schedule as an editable grid (<strong>Level, Duration, Small Blind, Big Blind, Ante, Start Time</strong>), with breaks, undo/redo, and a generator that builds a ladder for you.</li>
            <li><strong>Timer</strong> &mdash; whether this game uses Tournament Timer Classic or the Tournament Timer, and which layout its display shows. The <a href="/help-timer.php">Timer Guide</a> covers the display, putting it on a TV or more screens, and the layout editor.</li>
            <li><strong>Chip set</strong> &mdash; the denominations and colours drawn on the display as a legend, so players can see what each colour is worth at colour-up.</li>
        </ul>
        <p>Blinds, Timer and Chip set apply to tournaments, so they're hidden for a cash game. Blinds and Timer also stay locked until the game has actually been saved as a tournament.</p>
        <img class="help-shot" width="944" height="500" loading="lazy" decoding="async" src="/img/help/setup-editor.png?v=<?= @filemtime(__DIR__ . '/img/help/setup-editor.png') ?: 0 ?>" alt="The game Setup editor showing its Game, Payouts &amp; Rewards, Blinds, Timer and Chip set tabs">
        <p><strong>Save game</strong> commits the whole editor at once &mdash; every tab, including the blind schedule &mdash; and leaves you exactly where you were, on the same tab, with the button confirming <em>Saved &#10003;</em> for a moment. Setting a game up usually takes a few passes, so saving is a checkpoint rather than an exit. Use <strong>Close</strong> (or Escape) when you're done; if anything is still unsaved you'll be asked before it's discarded.</p>
        <div class="hint"><strong>Presets save the whole editor.</strong> The <strong>Game preset</strong> line at the top of Setup tells you whether this game came from a preset and whether it has drifted from it; <strong>Show presets</strong> opens the controls, which store game setup, payouts and rewards, the blind schedule and the timer settings as one reusable recipe &mdash; so next week's game is one <strong>Load</strong> away. Once opened, the controls stay open on that browser.</div>
    </div>

    <div class="help-step">
        <h2><span class="step-num">9</span> Put a video on the display <em style="font-weight:400;color:var(--fg-64748b, #64748b);font-size:1rem">(optional)</em></h2>
        <p>A layout cell can hold video &mdash; the ball game, a stream, a movie &mdash; alongside the clock and blinds. In the layout editor, pick a cell, choose <strong>Use a video stream instead</strong>, and paste a link. YouTube, Twitch, Vimeo and Kick work as-is.</p>
        <p>For anything else, GameNight needs one thing: <strong>a public https address ending in <code>.m3u8</code> or <code>.mp4</code></strong>. No approval, no admin, no allow-list &mdash; paste it and it plays. <code>.m3u8</code> is the format live streams use; <code>.mp4</code> is a plain file.</p>
        <p>How you get that address depends on your source:</p>
        <ul>
            <li><strong>It already gives you one.</strong> Most IPTV subscriptions hand you an https <code>.m3u8</code>. Paste it. Nothing to set up, and this covers most people.</li>
            <li><strong>It doesn't.</strong> A security camera, a raw TV feed or an RTMP stream can't play in a browser and has to be repackaged. Run a restreamer (datarhei Restreamer is the ready-made one) and put <strong>Cloudflare Tunnel</strong> or <strong>Tailscale Funnel</strong> in front of it &mdash; both hand you a public https address for free, with no port forwarding and no certificates to manage.</li>
        </ul>
        <div class="hint"><strong>It has to be https, and it has to be public.</strong> This site runs over https, and browsers refuse to load video over a plain <code>http</code> connection, so an http link can never play no matter how good the stream is. An address like <code>http://192.168.1.50:8080</code> fails twice over: it's not https, and it means nothing on anyone else's phone. If a link is rejected, the editor tells you exactly which of these went wrong.</div>
        <div class="hint"><strong>Everyone watching pulls from wherever the stream lives.</strong> If that's a box in your house, every screen showing it is using your upload at once. One TV in the room is comfortable; a dozen phones is not. Consider putting the video on the big screen and letting people use the QR code for the clock.</div>
        <p>For a live stream, set your restreamer to <strong>2-second segments</strong>. That puts the display about six to ten seconds behind live instead of half a minute. If the source is already H.264, copy it rather than re-encoding &mdash; re-encoding a live feed adds delay and CPU load for nothing.</p>
    </div>

    <div class="help-cta">
        <p>Ready to host your first game night?</p>
        <div class="cta-group">
            <?php if ($allow_reg && !current_user()): ?>
            <a href="/register.php" class="btn btn-primary" style="padding:.65rem 2rem">Create Your Free Account</a>
            <?php elseif (!current_user()): ?>
            <a href="/login.php" class="btn btn-primary" style="padding:.65rem 2rem">Sign In</a>
            <?php else: ?>
            <a href="/leagues.php" class="btn btn-primary" style="padding:.65rem 2rem">Go to My Leagues</a>
            <?php endif; ?>
            <a href="/help-guests.php" class="btn btn-outline" style="padding:.65rem 2rem">Guest Guide</a>
        </div>
    </div>
</div>

<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
