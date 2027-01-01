<?php
/**
 * Message thread — 1:1 (?user=N, created lazily on first send) or group
 * (?conv=N). Opening marks messages read + clears matching bell rows; a 4s
 * poll appends incoming bubbles (with chime) and doubles as the presence
 * heartbeat that suppresses alerts. Sending goes through messages_dl.php.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_dm.php';

$current = require_login();
$db  = get_db();
$uid = (int)$current['id'];
$site_name = get_setting('site_name', 'Game Night');
$csrf = csrf_token();

$conv  = null;
$other = null;

$event_id = (int)($_GET['event'] ?? 0);
$conv_id  = (int)($_GET['conv'] ?? 0);
if ($event_id > 0) {
    // Event chat entry: visible event + roster membership (synced on the spot).
    $vis = event_visibility_sql('e', $uid);
    $eq = $db->prepare("SELECT e.* FROM events e WHERE e.id = ? AND {$vis['sql']}");
    $eq->execute(array_merge([$event_id], $vis['params']));
    $event = $eq->fetch();
    $eq->closeCursor();
    if (!$event) {
        http_response_code(404);
        exit('Event not found.');
    }
    $conv = dm_event_chat_get_or_create($db, $event);
    dm_sync_event_chat($db, $conv);
    if (!dm_participant($db, (int)$conv['id'], $uid)) {
        http_response_code(403);
        exit('The event chat is for the host and guests who RSVPed yes. RSVP on the event page to join.');
    }
    $conv = dm_conversation($db, (int)$conv['id']); // fresh title post-sync
} elseif ($conv_id > 0) {
    $conv = dm_conversation($db, $conv_id);
    if ($conv && !empty($conv['event_id'])) dm_sync_event_chat($db, $conv);
    if (!$conv || !dm_participant($db, $conv_id, $uid)) {
        http_response_code(404);
        exit('Unknown conversation.');
    }
} else {
    $other_id = (int)($_GET['user'] ?? 0);
    $s = $db->prepare('SELECT id, username, role FROM users WHERE id = ?');
    $s->execute([$other_id]);
    $other = $s->fetch();
    $s->closeCursor();
    if ($other && $other_id === $uid) {
        header('Location: /messages.php');
        exit;
    }
    if (!$other) {
        http_response_code(404);
        exit('Unknown user.');
    }
    $conv = dm_conversation_for($db, $uid, $other_id);
    if (!$conv && !dm_can_send_pair($db, $current, $other)) {
        http_response_code(403);
        exit('You can only message people you share a league, event, or contact link with.');
    }
}

$isGroup = $conv && !empty($conv['is_group']);
$isEventChat = $conv && !empty($conv['event_id']) && dm_event_chat_event_exists($db, (int)$conv['event_id']);
$title   = $conv ? dm_conversation_title($db, $conv, $uid) : $other['username'];
$members = $conv ? dm_participants($db, (int)$conv['id']) : [];
// A league game's chat shows people by the league's names for them.
$chatNames = dm_conv_names($db, $conv ?: null);
// An event chat's members are the people going. When the host has hidden the
// guest list, only whoever runs the event sees that list here (v1.35.0).
$hideMembers = false;
if ($isEventChat) {
    $hg = $db->prepare('SELECT hide_guest_list FROM events WHERE id = ?');
    $hg->execute([(int)$conv['event_id']]);
    $canRunEvent = can_manage_event($db, (int)$conv['event_id'], $uid, ($current['role'] ?? '') === 'admin', 'any');
    $hideMembers = (int)$hg->fetchColumn() === 1 && !$canRunEvent;
    $hg->closeCursor();
}
// Whoever runs the event can take out the people who were added to its chat by
// hand. Everyone else is here through the guest list and leaves by it.
$canRemove = $isEventChat && !empty($canRunEvent);

$messages = [];
if ($conv) {
    $me = dm_participant($db, (int)$conv['id'], $uid);
    $mark = max((int)($me['cleared_before_id'] ?? 0), 0);
    $q = $db->prepare('SELECT m.id, m.sender_id, m.body, m.attachment, m.created_at, u.username, u.avatar_path
                       FROM dm_messages m JOIN users u ON u.id = m.sender_id
                       WHERE m.conversation_id = ? AND m.id > ? ORDER BY m.id');
    $q->execute([(int)$conv['id'], $mark]);
    $messages = $q->fetchAll();

    dm_touch_seen($db, (int)$conv['id'], $uid);
    dm_mark_read($db, (int)$conv['id'], $uid);
    // Clear this conversation's bell rows so badges drop.
    $links = [dm_thread_link($conv, 0)];
    if (!$isGroup) {
        foreach ($members as $p) {
            if ((int)$p['user_id'] !== $uid) $links[] = '/message_thread.php?user=' . (int)$p['user_id'];
        }
    } else {
        $links = ['/message_thread.php?conv=' . (int)$conv['id']];
    }
    $in = implode(',', array_fill(0, count($links), '?'));
    $db->prepare("UPDATE user_notifications SET is_read = 1
                  WHERE user_id = ? AND notify_type = 'dm' AND is_read = 0 AND link IN ($in)")
       ->execute(array_merge([$uid], $links));
}

// People I could add (eligible minus current members). Works for groups,
// event chats (extras are marked manual_add so the roster sync keeps them),
// and existing 1:1 threads — adding to a 1:1 converts it into a group.
$addable = [];
$myPart  = $conv ? dm_participant($db, (int)$conv['id'], $uid) : null;
if ($conv && ($isEventChat || count($members) < MAX_DM_GROUP_MEMBERS)) {
    $addable = dm_eligible_recipients($db, $current);
    foreach ($members as $p) unset($addable[(int)$p['user_id']]);
}

// Reactions on what this viewer can see, drawn by the same script that keeps
// them current (renderAllReactions), and the number the poll compares.
$reactMap = $conv ? dm_reactions_for($db, (int)$conv['id'], $mark, $uid) : [];
$reactRev = $conv ? (int)$db->query('SELECT react_rev FROM dm_conversations WHERE id = ' . (int)$conv['id'])->fetchColumn() : 0;

$viewer_tz = new DateTimeZone(display_timezone($uid));
$utc_tz    = new DateTimeZone('UTC');
$lastId = $messages ? (int)end($messages)['id'] : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?> &ndash; Messages &ndash; <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .dt-wrap { max-width: 680px; margin: 1.25rem auto 2rem; padding: 0 1rem; }
        .dt-head { display:flex; align-items:center; gap:.6rem; margin-bottom:.35rem; flex-wrap:wrap; }
        .dt-head h1 { font-size:1.3rem; font-weight:800; color:var(--fg-1e293b, #1e293b); margin:0; flex:1; min-width:0; }
        .dt-members { font-size:.78rem; color:var(--fg-64748b, #64748b); margin:0 0 .9rem; }
        .dt-rm { font:inherit; font-weight:600; color:var(--fg-dc2626, #dc2626); background:none; border:0; padding:.1rem .2rem; cursor:pointer; text-decoration:underline; }
        .dt-msgs { display:flex; flex-direction:column; gap:.45rem; margin-bottom:1rem; }
        /* A message is an item: the bubble on its line, the reaction chips
           under it. Mine sit on the right. The picker opens on a right-click
           or a long press on the bubble (v1.54.1); the react button beside it
           is for the keyboard only, out of sight until it has keyboard focus. */
        .dt-item { position:relative; display:flex; flex-direction:column; align-items:flex-start; }
        .dt-item.mine { align-items:flex-end; }
        .dt-line { position:relative; display:flex; align-items:center; max-width:85%; min-width:0; }
        .dt-react-btn { position:absolute; top:50%; left:calc(100% + .3rem); width:1px; height:1px; margin:0; padding:0; overflow:hidden; clip-path:inset(50%); white-space:nowrap; border:0; border-radius:50%; background:var(--bg-ffffff, #ffffff); font-size:1rem; line-height:1; cursor:pointer; }
        .dt-item.mine .dt-react-btn { left:auto; right:calc(100% + .3rem); }
        .dt-react-btn:focus-visible { width:32px; height:32px; margin-top:-16px; overflow:visible; clip-path:none; border:1px solid var(--bd-e2e8f0, #e2e8f0); }
        /* Pressing and holding a bubble opens the picker on a touch screen, so
           the phone's own text selection and callout stay out of its way
           there (Copy in the picker stands in). Links and pictures keep theirs. */
        @media (hover: none) {
            .dt-bubble { -webkit-user-select:none; user-select:none; -webkit-touch-callout:none; }
            .dt-bubble a, .dt-bubble img { -webkit-touch-callout:default; }
        }
        .dt-hint { margin:.4rem 0 0; font-size:.75rem; color:var(--fg-64748b, #64748b); }
        .dt-hint-touch { display:none; }
        @media (hover: none) { .dt-hint-mouse { display:none; } .dt-hint-touch { display:inline; } }
        .dt-pick-copy { display:block; margin-top:.3rem; padding:.35rem .5rem; width:100%; border:0; border-top:1px solid var(--bd-e2e8f0, #e2e8f0); border-radius:0 0 10px 10px; background:none; font:inherit; font-size:.85rem; font-weight:600; color:var(--fg-334155, #334155); text-align:left; cursor:pointer; }
        .dt-pick-copy:hover { background:var(--bg-f1f5f9, #f1f5f9); }
        .dt-pick-copy[hidden] { display:none; }
        /* Reactions sit on the bubble's top corner, as on an iPhone: the far
           corner from the sender's side (top right on theirs, top left on
           mine), a little over the edge, one round badge per emoji, each
           overlapping the one before. The whole cluster is one button that
           lists who reacted (v1.54.1). */
        .dt-item.has-reacts { margin-top:.75rem; }
        .dt-reacts { position:absolute; top:-1.1rem; right:-.55rem; z-index:2; }
        .dt-item.mine .dt-reacts { right:auto; left:-.55rem; }
        .dt-reacts:empty { display:none; }
        .dt-tap { display:flex; align-items:center; padding:0; margin:0; border:0; background:none; font:inherit; cursor:pointer; border-radius:999px; }
        .dt-tap-e { display:inline-flex; align-items:center; justify-content:center; min-width:28px; height:28px; padding:0 .3rem; border-radius:999px; background:var(--bg-e2e8f0, #e2e8f0); color:var(--fg-334155, #334155); box-shadow:0 0 0 2px var(--bg, #f8fafc); font-size:.9rem; line-height:1; }
        .dt-tap-e + .dt-tap-e { margin-left:-.3rem; }
        .dt-tap-e.mine { background:var(--bg-dbeafe, #dbeafe); color:var(--fg-1d4ed8, #1d4ed8); box-shadow:0 0 0 2px var(--bg, #f8fafc), inset 0 0 0 1.5px var(--bd-93c5fd, #93c5fd); }
        .dt-tap-n { font-size:.72rem; font-weight:700; margin-left:.12rem; }
        .dt-picker, .dt-who { position:absolute; z-index:30; background:var(--bg-ffffff, #ffffff); border:1px solid var(--bd-e2e8f0, #e2e8f0); border-radius:14px; box-shadow:0 6px 24px rgba(15,23,42,.16); padding:.3rem; }
        .dt-picker { bottom:100%; left:0; margin-bottom:.25rem; max-width:min(22rem, 100%); }
        .dt-item.mine .dt-picker { left:auto; right:0; }
        .dt-picker.below { bottom:auto; top:100%; margin:.25rem 0 0; }
        .dt-pick-row { display:flex; flex-wrap:wrap; gap:.1rem; }
        .dt-pick-grid { display:grid; grid-template-columns:repeat(auto-fill, 2.4rem); gap:.1rem; margin-top:.3rem; padding-top:.3rem; border-top:1px solid var(--bd-e2e8f0, #e2e8f0); max-height:12rem; overflow-y:auto; }
        .dt-pick-grid[hidden] { display:none; }
        .dt-pick { width:2.4rem; height:2.4rem; border:0; border-radius:10px; background:none; font-size:1.35rem; line-height:1; cursor:pointer; padding:0; }
        .dt-pick:hover, .dt-pick[aria-pressed="true"] { background:var(--bg-eff6ff, #eff6ff); }
        .dt-pick[aria-pressed="true"] { box-shadow:inset 0 0 0 2px var(--bd-93c5fd, #93c5fd); }
        .dt-pick-more { font-size:1.1rem; font-weight:700; color:var(--fg-64748b, #64748b); }
        .dt-who { top:100%; left:0; margin-top:.25rem; min-width:12rem; max-width:min(20rem, 100%); padding:.5rem .7rem; font-size:.85rem; color:var(--fg-1e293b, #1e293b); }
        .dt-item.mine .dt-who { left:auto; right:0; }
        .dt-who ul { list-style:none; margin:0; padding:0; max-height:12rem; overflow-y:auto; }
        .dt-who li { display:flex; gap:.5rem; align-items:center; padding:.15rem 0; }
        .dt-who-e { font-size:1.1rem; width:1.5rem; text-align:center; }
        .dt-who-rm { margin-top:.4rem; font:inherit; font-size:.8rem; font-weight:600; color:var(--fg-dc2626, #dc2626); background:none; border:0; padding:.2rem 0; cursor:pointer; text-decoration:underline; }
        .dt-bubble { max-width:100%; min-width:0; padding:.5rem .8rem; border-radius:12px; font-size:.9rem; white-space:pre-wrap; word-wrap:break-word; }
        .dt-bubble.theirs { background:var(--bg-f1f5f9, #f1f5f9); color:var(--fg-1e293b, #1e293b); align-self:flex-start; border-bottom-left-radius:4px; }
        .dt-bubble.mine { background:#2563eb; color:#fff; align-self:flex-end; border-bottom-right-radius:4px; }
        .dt-bubble a { color:inherit; text-decoration:underline; word-break:break-all; }
        /* Pictures in a bubble (.pk-pics, style.css) and the composer: the box
           holds the text AND the pictures being attached (.cm-compose / .cm-thumbs,
           shared with the comment boxes). */
        .dt-bubble a.pk-pic { text-decoration:none; }
        .dt-compose { flex:1; min-width:0; }
        #dtAttach { min-width:44px; font-size:1.1rem; }
        .dt-sender { font-size:.68rem; font-weight:700; color:var(--fg-7c3aed, #7c3aed); margin-bottom:.15rem; display:flex; align-items:center; gap:.3rem; }
        .dt-when { font-size:.65rem; opacity:.65; margin-top:.2rem; }
        .dt-form { display:flex; gap:.5rem; align-items:flex-end; }
        .dt-form textarea { flex:1; min-height:64px; padding:.5rem .7rem; border:0; font-size:.9rem; font-family:inherit; resize:vertical; width:100%; box-sizing:border-box; background:transparent; }
        .dt-form textarea:focus { outline:none; }
        .dt-add-card { display:none; background:var(--bg-faf5ff, #faf5ff); border:1.5px solid var(--bd-ddd6fe, #ddd6fe); border-radius:10px; padding:.6rem .8rem; margin-bottom:.9rem; }
        .dt-add-card.open { display:flex; gap:.5rem; flex-wrap:wrap; align-items:center; }
        .dt-add-card select { flex:1; min-width:180px; padding:.4rem .55rem; border:1.5px solid var(--bd-ddd6fe, #ddd6fe); border-radius:8px; font-size:.88rem; }
    </style>
</head>
<body>
<?php $nav_active = 'messages'; require __DIR__ . '/_nav.php'; ?>
<div role="main" class="dt-wrap">
    <div class="dt-head">
        <a href="/messages.php" class="btn btn-outline" style="font-size:.8rem;padding:.3rem .6rem">&laquo; Messages</a>
        <h1><?= htmlspecialchars($title) ?></h1>
        <?php if ($addable): ?>
        <button class="btn btn-outline" type="button" style="font-size:.8rem;padding:.3rem .6rem" data-toggle-class="dtAdd:open">Add people</button>
        <?php endif; ?>
        <?php if ($isEventChat): ?>
            <a class="btn btn-outline" style="font-size:.8rem;padding:.3rem .6rem;text-decoration:none" href="/event.php?id=<?= (int)$conv['event_id'] ?>">View event</a>
            <?php if (!empty($myPart['manual_add'])): ?>
            <button class="btn btn-outline" type="button" style="font-size:.8rem;padding:.3rem .6rem;color:var(--fg-dc2626, #dc2626);border-color:var(--bd-fecaca, #fecaca)" data-act="leaveGroup">Leave chat</button>
            <?php endif; ?>
        <?php elseif ($isGroup): ?>
            <button class="btn btn-outline" type="button" style="font-size:.8rem;padding:.3rem .6rem;color:var(--fg-dc2626, #dc2626);border-color:var(--bd-fecaca, #fecaca)" data-act="leaveGroup">Leave group</button>
        <?php elseif ($conv && $messages): ?>
            <button class="btn btn-outline" type="button" style="font-size:.8rem;padding:.3rem .6rem" data-act="clearConvo">Delete conversation</button>
        <?php endif; ?>
    </div>
    <?php if ($isGroup && $hideMembers): ?>
    <p class="dt-members">Membership follows the event roster (host + everyone going). The host keeps the guest list private.</p>
    <?php elseif ($isGroup): ?>
    <?php $byHand = 0; ?>
    <p class="dt-members"><?= count($members) ?> members:
        <?php foreach ($members as $mi => $p):
            $removable = $canRemove && !empty($p['manual_add']) && (int)$p['user_id'] !== $uid;
            if ($removable) $byHand++;
            $mName = htmlspecialchars(dm_shown_name((string)$p['username'], $chatNames), ENT_QUOTES | ENT_SUBSTITUTE);
        ?><?= $mi ? ', ' : '' ?><?= $mName ?><?php if ($removable): ?> <button type="button" class="dt-rm" data-act="removeMember" data-a1="<?= (int)$p['user_id'] ?>" data-a2="<?= $mName ?>" aria-label="Remove <?= $mName ?> from this chat">Remove</button><?php endif; ?><?php endforeach; ?>
        <?= $isEventChat ? ' &middot; membership follows the event roster (host + everyone going)' : '' ?><?= $byHand ? '. Someone you added by hand stays until you remove them.' : '' ?></p>
    <?php endif; ?>
    <?php if ($addable): ?>
    <div class="dt-add-card" id="dtAdd">
        <select id="dtAddUser">
            <option value="">Add to <?= $isGroup ? 'group' : 'conversation' ?>&hellip;</option>
            <?php foreach ($addable as $aid => $aname): ?>
            <option value="<?= (int)$aid ?>"><?= htmlspecialchars($aname) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn" type="button" data-act="addMember" data-a1="@self">Add</button>
        <?php if ($isEventChat): ?>
        <span style="flex-basis:100%;font-size:.72rem;color:var(--fg-7c3aed, #7c3aed)">Adds them to this chat only — it does not invite them to the event.</span>
        <?php elseif (!$isGroup): ?>
        <span style="flex-basis:100%;font-size:.72rem;color:var(--fg-7c3aed, #7c3aed)">Adding someone turns this into a group chat — they'll only see messages from now on.</span>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="dt-msgs" id="dtMsgs">
        <?php if (!$messages): ?>
        <p id="dtEmpty" style="color:var(--fg-64748b, #64748b)">No messages yet — say hello below.</p>
        <?php else: foreach ($messages as $m):
            $mine = (int)$m['sender_id'] === $uid;
            try { $when = (new DateTime((string)$m['created_at'], $utc_tz))->setTimezone($viewer_tz)->format('M j g:ia'); }
            catch (Throwable $e) { $when = ''; }
        ?>
        <div class="dt-item <?= $mine ? 'mine' : 'theirs' ?>" data-mid="<?= (int)$m['id'] ?>"><div class="dt-line"><div class="dt-bubble <?= $mine ? 'mine' : 'theirs' ?>"><?php if ($isGroup && !$mine): ?><div class="dt-sender"><?= avatar_html($m['username'], $m['avatar_path'] ?? null, 16) ?> <?= htmlspecialchars(dm_shown_name((string)$m['username'], $chatNames), ENT_QUOTES | ENT_SUBSTITUTE) ?></div><?php endif; ?><?= dm_linkify($m['body']) ?><?= pictures_html(attachment_list($m['attachment'] ?? null), DM_UPLOAD_URL) ?><div class="dt-when"><?= htmlspecialchars($when) ?></div></div><button type="button" class="dt-react-btn" data-act="openReact" data-a1="<?= (int)$m['id'] ?>" data-a2="@self" aria-label="React to this message" aria-haspopup="true" aria-expanded="false">&#128578;</button><div class="dt-reacts"></div></div></div>
        <?php endforeach; endif; ?>
    </div>

    <div class="dt-form">
        <div class="dt-compose cm-compose">
            <textarea id="dtBody" maxlength="4000" placeholder="Write a message&hellip; (paste a screenshot to attach it)"></textarea>
            <div class="cm-thumbs" id="dtThumbs" hidden></div>
        </div>
        <input type="file" id="dtFile" accept="image/jpeg,image/png,image/gif,image/webp" multiple hidden data-act-change="pictureChosen" data-change-a1="@self">
        <button class="btn btn-secondary" type="button" id="dtAttach" data-act="pickPicture" title="Attach a picture" aria-label="Attach a picture">&#128247;</button>
        <button class="btn" type="button" id="dtSend" data-act="sendMsg" data-a1="@self">Send</button>
    </div>
    <p class="dt-hint" id="dtHint"><span class="dt-hint-mouse">Right-click a message to react or copy it.</span><span class="dt-hint-touch">Press and hold a message to react or copy it.</span></p>
</div>
<?php require __DIR__ . '/_footer.php'; ?>
<script nonce="<?= csp_nonce() ?>">
var CSRF = <?= js_json($csrf) ?>;
var CONV = <?= $conv ? (int)$conv['id'] : 0 ?>;
var OTHER = <?= $other ? (int)$other['id'] : 0 ?>;
var IS_GROUP = <?= $isGroup ? 'true' : 'false' ?>;
var LAST_ID = <?= $lastId ?>;
var REACT_REV = <?= $reactRev ?>;
var REACTIONS_QUICK = <?= js_json(DM_REACTIONS_QUICK) ?>;
var REACTIONS_MORE = <?= js_json(DM_REACTIONS_MORE) ?>;
var REACTIONS_INITIAL = <?= js_json((object)$reactMap) ?>;

function post(data) {
    var fd = new FormData();
    fd.append('csrf_token', CSRF);
    if (CONV) fd.append('conv_id', CONV);
    else fd.append('user_id', OTHER);
    for (var k in data) fd.append(/^image\[\d+\]$/.test(k) ? 'image[]' : k, data[k]);
    return fetch('/messages_dl.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function(r) { return r.json(); });
}

// Escape-then-linkify; keep in sync with dm_linkify() in _dm.php.
function linkify(text) {
    var esc = String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                          .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    return esc.replace(/(?:https?:\/\/|www\.)[^\s<]*[^\s<.,!?;:)\]'"]/gi, function (url) {
        var href = /^http/i.test(url) ? url : 'https://' + url;
        return '<a href="' + href + '" target="_blank" rel="noopener noreferrer">' + url + '</a>';
    });
}

function appendBubble(m) {
    var empty = document.getElementById('dtEmpty');
    if (empty) empty.remove();
    var d = document.createElement('div');
    d.className = 'dt-bubble ' + (m.mine ? 'mine' : 'theirs');
    var html = '';
    if (IS_GROUP && !m.mine && m.sender) {
        var senderEsc = String(m.sender_name || m.sender).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        var av = (typeof window.gnAvatarHtml === 'function') ? window.gnAvatarHtml(m.sender, m.avatar_path, 16) + ' ' : '';
        html += '<div class="dt-sender">' + av + senderEsc + '</div>';
    }
    html += linkify(m.body || '');
    if (m.attachments && m.attachments.length) {
        // The URLs are the server's own paths; escaped like everything else that lands in markup.
        html += '<div class="pk-pics">' + m.attachments.map(function (a) {
            var u = String(a).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
            return '<a class="pk-pic" href="' + u + '" target="_blank" rel="noopener"><img src="' + u + '" alt="Picture" loading="lazy"></a>';
        }).join('') + '</div>';
    }
    d.innerHTML = html;
    var w = document.createElement('div');
    w.className = 'dt-when';
    w.textContent = m.when || '';
    d.appendChild(w);
    var item = messageItem(d, m.id, m.mine);
    document.getElementById('dtMsgs').appendChild(item);
    item.scrollIntoView({ block: 'nearest' });
}

// ── Reactions (v1.54.0) ─────────────────────────────────────────────────────
// One per person per message: picking another swaps it, picking the same one
// takes it off. Nobody is alerted. Everything here is built with DOM calls
// and textContent; names come from other people.

// The bubble inside its item, with the (keyboard-only) react button and the
// reactions on its corner.
function messageItem(bubble, id, mine) {
    var item = document.createElement('div');
    item.className = 'dt-item ' + (mine ? 'mine' : 'theirs');
    var line = document.createElement('div');
    line.className = 'dt-line';
    line.appendChild(bubble);
    var reacts = document.createElement('div');
    reacts.className = 'dt-reacts';
    if (id) {
        item.setAttribute('data-mid', String(id));
        line.appendChild(reactButton(id));
    }
    line.appendChild(reacts);
    item.appendChild(line);
    return item;
}
function reactButton(id) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'dt-react-btn';
    b.setAttribute('data-act', 'openReact');
    b.setAttribute('data-a1', String(id));
    b.setAttribute('data-a2', '@self');
    b.setAttribute('aria-label', 'React to this message');
    b.setAttribute('aria-haspopup', 'true');
    b.setAttribute('aria-expanded', 'false');
    b.textContent = '\u{1F642}';
    return b;
}
function itemFor(mid) { return document.querySelector('.dt-item[data-mid="' + Number(mid) + '"]'); }
function emojiName(e) { return REACTIONS_QUICK[e] || REACTIONS_MORE[e] || 'Reaction'; }

function renderReacts(mid, list) {
    var item = itemFor(mid);
    if (!item) return;
    var box = item.querySelector('.dt-reacts');
    var bubble = item.querySelector('.dt-bubble');
    box.replaceChildren();
    list = list || [];
    item.classList.toggle('has-reacts', list.length > 0);
    if (list.length) {
        var tap = document.createElement('button');
        tap.type = 'button';
        tap.className = 'dt-tap';
        tap.setAttribute('data-act', 'openWho');
        tap.setAttribute('data-a1', String(mid));
        tap.setAttribute('data-a2', '@self');
        var said = [];
        list.forEach(function (r) {
            var names = (r.who || []).join(', ');
            said.push(emojiName(r.e) + ' ' + r.n + ' (' + names + ')');
            var e = document.createElement('span');
            e.className = 'dt-tap-e' + (r.mine ? ' mine' : '');
            e.title = names;
            e.appendChild(document.createTextNode(r.e));
            if (r.n > 1) {
                var n = document.createElement('span');
                n.className = 'dt-tap-n';
                n.textContent = String(r.n);
                e.appendChild(n);
            }
            tap.appendChild(e);
        });
        tap.setAttribute('aria-label', 'Reactions: ' + said.join(', ') + '. Show who reacted');
        box.appendChild(tap);
    }
    // A short message is made wide enough to carry its reactions.
    if (bubble) bubble.style.minWidth = list.length ? (box.offsetWidth + 4) + 'px' : '';
    item._reacts = list;
}
function renderAllReactions(map) {
    map = map || {};
    document.querySelectorAll('.dt-item[data-mid]').forEach(function (item) {
        var mid = item.getAttribute('data-mid');
        renderReacts(mid, map[mid] || []);
    });
    // A list that is open follows the change.
    if (WHO_MID && itemFor(WHO_MID)) fillWho(WHO_MID);
}

var PICK_MID = 0, PICK_BTN = null, PICK_BY_POINTER = false, WHO_MID = 0, WHO_BTN = null;
var picker = null, whoBox = null;

function pickButton(e, name) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'dt-pick';
    b.setAttribute('data-act', 'pickReaction');
    b.setAttribute('data-a1', e);
    b.setAttribute('aria-label', name);
    b.setAttribute('aria-pressed', 'false');
    b.title = name;
    b.textContent = e;
    return b;
}
function buildPicker() {
    picker = document.createElement('div');
    picker.className = 'dt-picker';
    picker.id = 'dtPicker';
    picker.setAttribute('role', 'group');
    picker.setAttribute('aria-label', 'Pick a reaction');
    var row = document.createElement('div');
    row.className = 'dt-pick-row';
    Object.keys(REACTIONS_QUICK).forEach(function (e) { row.appendChild(pickButton(e, REACTIONS_QUICK[e])); });
    var more = document.createElement('button');
    more.type = 'button';
    more.className = 'dt-pick dt-pick-more';
    more.id = 'dtPickMore';
    more.setAttribute('data-act', 'toggleMoreReactions');
    more.setAttribute('aria-label', 'More reactions');
    more.setAttribute('aria-expanded', 'false');
    more.textContent = '+';
    row.appendChild(more);
    var grid = document.createElement('div');
    grid.className = 'dt-pick-grid';
    grid.id = 'dtPickGrid';
    grid.hidden = true;
    Object.keys(REACTIONS_MORE).forEach(function (e) { grid.appendChild(pickButton(e, REACTIONS_MORE[e])); });
    var copy = document.createElement('button');
    copy.type = 'button';
    copy.className = 'dt-pick-copy';
    copy.id = 'dtPickCopy';
    copy.setAttribute('data-act', 'copyMessageText');
    copy.textContent = '\u{1F4CB} Copy text';
    picker.appendChild(row);
    picker.appendChild(grid);
    picker.appendChild(copy);
}
// The words of a message as its sender typed them: the bubble without the
// sender's name, the pictures and the time. Links show their own text.
function messageText(mid) {
    var item = itemFor(mid);
    var b = item && item.querySelector('.dt-bubble');
    if (!b) return '';
    var c = b.cloneNode(true);
    c.querySelectorAll('.dt-sender, .dt-when, .pk-pics').forEach(function (n) { n.remove(); });
    return c.textContent.trim();
}
function copyMessageText() {
    var text = messageText(PICK_MID);
    closeReactPopups(!PICK_BY_POINTER);
    if (!text) return;
    pkCopy(text).then(function (ok) {
        if (typeof pkAnnounce === 'function') pkAnnounce(ok ? 'Message copied' : 'Could not copy the message');
        if (!ok) pkAlert('Your browser would not let the page copy that. Select the text and copy it instead.');
    });
}
function myReaction(mid) {
    var item = itemFor(mid), mine = '';
    ((item && item._reacts) || []).forEach(function (r) { if (r.mine) mine = r.e; });
    return mine;
}

// btn is the message's react button. byPointer: opened by a right-click or a
// long press, so focus never goes back to that (hidden) button afterwards.
function openReact(mid, btn, byPointer) {
    mid = Number(mid);
    var again = PICK_MID === mid;
    closeReactPopups(false);
    if (again) { if (!byPointer) btn.focus(); return; }
    var item = itemFor(mid);
    if (!item) return;
    if (!picker) buildPicker();
    PICK_MID = mid; PICK_BTN = btn; PICK_BY_POINTER = !!byPointer;
    picker.querySelector('#dtPickCopy').hidden = messageText(mid) === '';
    var mine = myReaction(mid);
    picker.querySelectorAll('.dt-pick[data-a1]').forEach(function (b) {
        b.setAttribute('aria-pressed', b.getAttribute('data-a1') === mine ? 'true' : 'false');
    });
    // The grid opens by itself when my reaction lives in it.
    var inMore = mine !== '' && !REACTIONS_QUICK[mine];
    picker.querySelector('#dtPickGrid').hidden = !inMore;
    picker.querySelector('#dtPickMore').setAttribute('aria-expanded', inMore ? 'true' : 'false');
    item.appendChild(picker);
    placePicker();
    btn.setAttribute('aria-expanded', 'true');
    var first = picker.querySelector('.dt-pick[aria-pressed="true"]') || picker.querySelector('.dt-pick');
    if (first) first.focus({ preventScroll: true });
}
// Above the message, unless the site's sticky header (the first nav) would
// cover it: then under it. Either way scrolled into view if it runs off.
function placePicker() {
    picker.classList.remove('below');
    var nav = document.querySelector('nav');
    var limit = nav ? Math.max(0, nav.getBoundingClientRect().bottom) : 0;
    if (picker.getBoundingClientRect().top < limit + 8) picker.classList.add('below');
    picker.scrollIntoView({ block: 'nearest' });
}
function toggleMoreReactions() {
    var grid = picker.querySelector('#dtPickGrid');
    grid.hidden = !grid.hidden;
    picker.querySelector('#dtPickMore').setAttribute('aria-expanded', grid.hidden ? 'false' : 'true');
    placePicker();
    if (!grid.hidden) { var f = grid.querySelector('.dt-pick'); if (f) f.focus(); }
}
function pickReaction(e) {
    var mid = PICK_MID;
    closeReactPopups(!PICK_BY_POINTER);
    sendReaction(mid, e);
}
function sendReaction(mid, e) {
    post({ action: 'react', message_id: mid, emoji: e }).then(function (j) {
        if (!j.ok) { pkAlert(j.error || 'That did not go through.'); return; }
        renderReacts(mid, j.reactions);
        if (WHO_MID === mid) fillWho(mid);
        if (typeof pkAnnounce === 'function') {
            pkAnnounce(j.result === 'removed' ? 'Reaction removed' : 'Reacted ' + emojiName(e));
        }
    }, function () { pkAlert('That did not go through. Check your connection and try again.'); });
}

function openWho(mid, chip) {
    var again = WHO_MID === mid;
    closeReactPopups(false);
    if (again) { chip.focus(); return; }
    var item = itemFor(mid);
    if (!item) return;
    if (!whoBox) {
        whoBox = document.createElement('div');
        whoBox.className = 'dt-who';
        whoBox.id = 'dtWho';
        whoBox.setAttribute('role', 'dialog');
        whoBox.setAttribute('aria-label', 'Who reacted');
        whoBox.tabIndex = -1;
    }
    WHO_MID = mid; WHO_BTN = chip;
    item.appendChild(whoBox);
    fillWho(mid);
    whoBox.scrollIntoView({ block: 'nearest' });
    whoBox.focus({ preventScroll: true });
}
function fillWho(mid) {
    var item = itemFor(mid);
    var list = (item && item._reacts) || [];
    if (!list.length) { closeReactPopups(false); return; }
    var ul = document.createElement('ul');
    var mine = false;
    list.forEach(function (r) {
        if (r.mine) mine = true;
        (r.who || []).forEach(function (name) {
            var li = document.createElement('li');
            var e = document.createElement('span');
            e.className = 'dt-who-e';
            e.textContent = r.e;
            e.setAttribute('aria-label', emojiName(r.e));
            var n = document.createElement('span');
            n.textContent = name;
            li.appendChild(e); li.appendChild(n);
            ul.appendChild(li);
        });
    });
    whoBox.replaceChildren(ul);
    if (mine) {
        var rm = document.createElement('button');
        rm.type = 'button';
        rm.className = 'dt-who-rm';
        rm.setAttribute('data-act', 'removeMyReaction');
        rm.textContent = 'Remove your reaction';
        whoBox.appendChild(rm);
    }
}
function removeMyReaction() {
    var mid = WHO_MID, chip = WHO_BTN;
    closeReactPopups(false);
    sendReaction(mid, '');
    if (chip && document.contains(chip)) chip.focus();
}

function closeReactPopups(refocus) {
    if (picker && picker.parentNode) picker.parentNode.removeChild(picker);
    if (whoBox && whoBox.parentNode) whoBox.parentNode.removeChild(whoBox);
    if (PICK_BTN) PICK_BTN.setAttribute('aria-expanded', 'false');
    var back = PICK_BY_POINTER ? WHO_BTN : (PICK_BTN || WHO_BTN);
    PICK_MID = 0; PICK_BTN = null; PICK_BY_POINTER = false; WHO_MID = 0; WHO_BTN = null;
    if (refocus && back && document.contains(back)) back.focus();
}
// A press anywhere else closes them; the buttons that open them decide for
// themselves (pressing the same one again closes it).
document.addEventListener('pointerdown', function (e) {
    if (!(e.target instanceof Element)) return;
    if (e.target.closest('.dt-picker, .dt-who, .dt-react-btn, .dt-tap')) return;
    if (PICK_MID || WHO_MID) closeReactPopups(false);
});
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && (PICK_MID || WHO_MID)) { e.preventDefault(); closeReactPopups(true); }
});

// Right-click a bubble, or press and hold it on a touch screen, to open the
// picker (v1.54.1). The browser keeps its own menu on a link or a picture,
// with text selected, and with Shift held.
function bubbleTarget(e) {
    var t = e.target;
    if (!(t instanceof Element)) return null;
    var bubble = t.closest('.dt-bubble');
    var item = bubble && bubble.closest('.dt-item[data-mid]');
    if (!item || t.closest('a, img, video')) return null;
    return item;
}
function openFromBubble(item) {
    var mid = Number(item.getAttribute('data-mid'));
    if (PICK_MID === mid) return;
    openReact(mid, item.querySelector('.dt-react-btn'), true);
}
var dtMsgs = document.getElementById('dtMsgs');
dtMsgs.addEventListener('contextmenu', function (e) {
    var item = bubbleTarget(e);
    if (!item || e.shiftKey) return;
    var sel = window.getSelection();
    if (sel && !sel.isCollapsed && item.contains(sel.anchorNode)) return;
    e.preventDefault();
    openFromBubble(item);
});
var PRESS = null;   // { timer, x, y, fired }
function pressCancel() {
    if (PRESS && PRESS.timer) clearTimeout(PRESS.timer);
    if (PRESS && !PRESS.fired) PRESS = null;
}
dtMsgs.addEventListener('pointerdown', function (e) {
    pressCancel();
    if (e.pointerType !== 'touch' || !e.isPrimary) return;
    var item = bubbleTarget(e);
    if (!item) return;
    PRESS = { x: e.clientX, y: e.clientY, fired: false, timer: setTimeout(function () {
        if (!PRESS) return;
        PRESS.fired = true; PRESS.timer = 0;
        if (navigator.vibrate) { try { navigator.vibrate(10); } catch (err) {} }
        openFromBubble(item);
        // The tap that ends this press is not a tap.
        setTimeout(function () { PRESS = null; }, 800);
    }, 500) };
});
dtMsgs.addEventListener('pointermove', function (e) {
    if (PRESS && !PRESS.fired && Math.hypot(e.clientX - PRESS.x, e.clientY - PRESS.y) > 10) pressCancel();
});
['pointerup', 'pointercancel'].forEach(function (t) { dtMsgs.addEventListener(t, pressCancel); });
window.addEventListener('scroll', pressCancel, { passive: true, capture: true });
dtMsgs.addEventListener('click', function (e) {
    if (PRESS && PRESS.fired) { e.preventDefault(); e.stopPropagation(); PRESS = null; }
}, true);

renderAllReactions(REACTIONS_INITIAL);

// Pictures ride with a message (up to six): picked with the 📷 button, or
// pasted into the box (a screenshot, say). They show as thumbnails INSIDE the
// box, each with an ×, until Send. Checked here as the server checks them, so
// a refusal is instant; the preview is a data: URL (the CSP allows those for
// images, and not blob:).
var PENDING_FILES = [];
var MAX_PICS = 6;
function pickPicture() { document.getElementById('dtFile').click(); }
function pictureChosen(inp) { if (inp && inp.files && inp.files.length) { addPictures(inp.files); inp.value = ''; } }
function addPictures(list) {
    for (var i = 0; i < list.length; i++) {
        var file = list[i];
        if (!/^image\/(jpeg|png|gif|webp)$/.test(file.type || '')) { pkAlert('Only JPEG, PNG, GIF or WebP pictures can be attached.'); continue; }
        if (file.size > 8 * 1024 * 1024) { pkAlert('A picture is too large (8 MB each at most).'); continue; }
        if (PENDING_FILES.length >= MAX_PICS) { pkAlert('At most ' + MAX_PICS + ' pictures in one message.'); break; }
        PENDING_FILES.push(file);
    }
    renderThumbs();
}
function removePicture(i) { PENDING_FILES.splice(i, 1); renderThumbs(); }
function renderThumbs() {
    var box = document.getElementById('dtThumbs');
    box.innerHTML = '';
    box.hidden = PENDING_FILES.length === 0;
    PENDING_FILES.forEach(function (file, i) {
        var t = document.createElement('div'); t.className = 'cm-thumb';
        var img = document.createElement('img'); img.alt = file.name || 'Pasted picture'; img.title = img.alt;
        var r = new FileReader(); r.onload = function () { img.src = String(r.result); }; r.readAsDataURL(file);
        var x = document.createElement('button'); x.type = 'button'; x.className = 'cm-thumb-x'; x.setAttribute('aria-label', 'Remove ' + img.alt); x.textContent = '\u00d7';
        x.setAttribute('data-act', 'removePicture'); x.setAttribute('data-a1', String(i));
        t.appendChild(img); t.appendChild(x); box.appendChild(t);
    });
}
function dropPicture() { PENDING_FILES = []; renderThumbs(); }
document.getElementById('dtBody').addEventListener('paste', function (e) {
    var files = e.clipboardData && e.clipboardData.files;
    if (files && files.length && /^image\//.test(files[0].type || '')) { e.preventDefault(); addPictures(files); }
});

// One message on its way at a time. pkBusy() disables the Send button while
// it travels, which stops a second click, but Enter calls sendMsg() directly
// and the box used to keep its words until the server answered: Enter twice
// in that second posted the same message twice.
var SENDING = false;
function sendMsg(btn) {
    if (SENDING) return;
    var ta = document.getElementById('dtBody');
    var body = ta.value.trim();
    var files = PENDING_FILES.slice();
    if (!body && !files.length) return;
    var data = { action: 'send', body: body };
    files.forEach(function (f, i) { data['image[' + i + ']'] = f; });
    // The box empties now, not when the answer comes back, so what is typed
    // meanwhile is the next message and is not wiped by this one landing.
    ta.value = '';
    dropPicture();
    SENDING = true;
    // Refused or never arrived: the words and pictures go back in the box.
    var putBack = function (msg) {
        ta.value = body + (ta.value ? '\n' + ta.value : '');
        PENDING_FILES = files.concat(PENDING_FILES).slice(0, MAX_PICS);
        renderThumbs();
        pkAlert(msg);
    };
    var p = post(data).then(function(j) {
        if (!j.ok) { putBack(j.error || 'Send failed.'); return; }
        appendBubble({ id: j.id || 0, mine: true, body: body, attachments: j.attachments || [], when: 'now' });
        if (j.id) LAST_ID = Math.max(LAST_ID, j.id);
        if (j.conv_id && !CONV) CONV = j.conv_id;
    }, function () {
        putBack('The message did not send. Check your connection and try again.');
    }).then(function () { SENDING = false; });
    if (typeof pkBusy === 'function') pkBusy(btn, p);
}

function clearConvo() {
    pkConfirm('Delete this conversation from your view? The other person keeps their copy.').then(function(yes) {
        if (!yes) return;
        post({ action: 'clear' }).then(function(j) {
            if (j.ok) location.href = '/messages.php';
            else pkAlert(j.error || 'Failed.');
        });
    });
}

function leaveGroup() {
    pkConfirm('Leave this group? You will stop receiving its messages.').then(function(yes) {
        if (!yes) return;
        post({ action: 'leave' }).then(function(j) {
            if (j.ok) location.href = '/messages.php';
            else pkAlert(j.error || 'Failed.');
        });
    });
}

// The host takes a hand-added person out of an event chat (remove_member).
function removeMember(id, name) {
    // The dialog renders its message as HTML, and a name is somebody's own choice.
    var safe = String(name).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    pkConfirm('Remove ' + safe + ' from this chat? They will stop getting its messages.').then(function(yes) {
        if (!yes) return;
        post({ action: 'remove_member', member_id: id }).then(function(j) {
            if (j.ok) location.reload();
            else pkAlert(j.error || 'Failed.');
        }, function() { pkAlert('That did not go through. Check your connection and try again.'); });
    });
}

function addMember(btn) {
    var v = document.getElementById('dtAddUser').value;
    if (!v) { pkAlert('Pick a person first.'); return; }
    var p = post({ action: 'add_members', user_ids: v }).then(function(j) {
        if (!j.ok) { pkAlert(j.error || 'Failed.'); return; }
        // Reload by conversation id: a 1:1 that just became a group is no
        // longer reachable via its old ?user= address.
        location.href = '/message_thread.php?conv=' + (j.conv_id || CONV);
    });
    if (typeof pkBusy === 'function') pkBusy(btn, p);
}

document.getElementById('dtBody').addEventListener('keydown', function(e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && e.keyCode !== 229 && window.innerWidth > 700) {
        e.preventDefault();
        sendMsg(document.getElementById('dtSend'));
    }
});

// Live updates: quick poll while the tab is visible, idle when hidden.
setInterval(function() {
    if (document.hidden) return;
    if (!CONV && !OTHER) return;
    post({ action: 'since', after_id: LAST_ID, react_rev: REACT_REV }).then(function(j) {
        if (!j.ok || !j.messages) return;
        var incoming = false;
        j.messages.forEach(function(m) {
            if (m.id <= LAST_ID) return;
            LAST_ID = m.id;
            if (!m.mine) { appendBubble(m); incoming = true; }
        });
        // Only sent when something changed since REACT_REV. A reaction never chimes.
        if (j.reactions) renderAllReactions(j.reactions);
        if (typeof j.react_rev === 'number') REACT_REV = j.react_rev;
        if (incoming && typeof window.gnChime === 'function') window.gnChime();
    }).catch(function() {});
}, 4000);

window.scrollTo(0, document.body.scrollHeight);
</script>
</body>
</html>
