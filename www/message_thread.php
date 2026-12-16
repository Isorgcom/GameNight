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
// An event chat's members are the people going. When the host has hidden the
// guest list, only whoever runs the event sees that list here (v1.35.0).
$hideMembers = false;
if ($isEventChat) {
    $hg = $db->prepare('SELECT hide_guest_list FROM events WHERE id = ?');
    $hg->execute([(int)$conv['event_id']]);
    $canRunEvent = can_manage_event($db, (int)$conv['event_id'], $uid, ($current['role'] ?? '') === 'admin');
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
        .dt-bubble { max-width:78%; padding:.5rem .8rem; border-radius:12px; font-size:.9rem; white-space:pre-wrap; word-wrap:break-word; }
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
            $mName = htmlspecialchars((string)$p['username'], ENT_QUOTES | ENT_SUBSTITUTE);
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
        <div class="dt-bubble <?= $mine ? 'mine' : 'theirs' ?>"><?php if ($isGroup && !$mine): ?><div class="dt-sender"><?= avatar_html($m['username'], $m['avatar_path'] ?? null, 16) ?> <?= htmlspecialchars($m['username']) ?></div><?php endif; ?><?= dm_linkify($m['body']) ?><?= pictures_html(attachment_list($m['attachment'] ?? null), DM_UPLOAD_URL) ?><div class="dt-when"><?= htmlspecialchars($when) ?></div></div>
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
</div>
<?php require __DIR__ . '/_footer.php'; ?>
<script nonce="<?= csp_nonce() ?>">
var CSRF = <?= js_json($csrf) ?>;
var CONV = <?= $conv ? (int)$conv['id'] : 0 ?>;
var OTHER = <?= $other ? (int)$other['id'] : 0 ?>;
var IS_GROUP = <?= $isGroup ? 'true' : 'false' ?>;
var LAST_ID = <?= $lastId ?>;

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
        var senderEsc = String(m.sender).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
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
    document.getElementById('dtMsgs').appendChild(d);
    d.scrollIntoView({ block: 'nearest' });
}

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
        appendBubble({ mine: true, body: body, attachments: j.attachments || [], when: 'now' });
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
    post({ action: 'since', after_id: LAST_ID }).then(function(j) {
        if (!j.ok || !j.messages) return;
        var incoming = false;
        j.messages.forEach(function(m) {
            if (m.id <= LAST_ID) return;
            LAST_ID = m.id;
            if (!m.mine) { appendBubble(m); incoming = true; }
        });
        if (incoming && typeof window.gnChime === 'function') window.gnChime();
    }).catch(function() {});
}, 4000);

window.scrollTo(0, document.body.scrollHeight);
</script>
</body>
</html>
