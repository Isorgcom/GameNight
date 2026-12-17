<?php
/**
 * Edit one contact — reached by clicking a row on /contacts.php. All changes
 * save in one explicit Save (contacts_dl.php save_row); Delete and Message
 * live here too, keeping the list page clean.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/svc/groups.php';

$current   = require_login();
$db        = get_db();
$site_name = get_setting('site_name', 'Game Night');
$uid       = (int)$current['id'];
$csrf      = csrf_token();

$cid = (int)($_GET['id'] ?? 0);
$rs = $db->prepare(
    "SELECT c.*, u.username AS linked_username, u.preferred_contact AS linked_pref
     FROM user_contacts c
     LEFT JOIN users u ON u.id = c.linked_user_id
     WHERE c.id = ? AND c.owner_user_id = ?"
);
$rs->execute([$cid, $uid]);
$c = $rs->fetch();
$rs->closeCursor();
if (!$c) {
    http_response_code(404);
    exit('Contact not found.');
}
$isLinked = !empty($c['linked_user_id']) && !empty($c['linked_username']);
$canMsg   = $isLinked && (int)$c['linked_user_id'] !== $uid;
// The host's own groups, and which of them this contact is in.
$ceActor  = gn_web_actor($current);
$myGroups = gn_groups_list($db, $ceActor)['groups'];
$inGroups = array_flip(gn_person_group_ids($db, $ceActor, 'contact', $cid));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Contact &ndash; <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .ce-wrap { max-width: 560px; margin: 1.25rem auto 2rem; padding: 0 1rem; }
        .ce-head { display: flex; align-items: center; gap: .6rem; margin-bottom: 1rem; flex-wrap: wrap; }
        .ce-head h1 { font-size: 1.3rem; font-weight: 800; color: var(--fg-1e293b, #1e293b); margin: 0; flex: 1; }
        .ce-card { background: var(--bg-ffffff, #ffffff); border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 12px; padding: 1.1rem 1.25rem; }
        .ce-field { margin-bottom: .9rem; }
        .ce-field label { display: block; font-size: .8rem; font-weight: 700; color: var(--fg-475569, #475569); margin-bottom: .25rem; }
        .ce-field input, .ce-field select, .ce-field textarea {
            width: 100%; padding: .5rem .65rem; border: 1.5px solid var(--bd-cbd5e1, #cbd5e1); border-radius: 8px;
            font: inherit; color: var(--fg-1e293b, #1e293b); box-sizing: border-box; background: var(--bg-ffffff, #ffffff);
        }
        .ce-field .ce-hint { font-size: .75rem; color: var(--fg-64748b, #64748b); margin-top: .25rem; }
        .ce-actions { display: flex; gap: .6rem; align-items: center; margin-top: 1.1rem; flex-wrap: wrap; }
        .ce-del { margin-left: auto; background: var(--bg-ffffff, #ffffff); color: var(--fg-dc2626, #dc2626); border: 1.5px solid var(--bd-fecaca, #fecaca); border-radius: 8px; padding: .45rem .9rem; font-size: .85rem; font-weight: 600; cursor: pointer; }
        .ce-del:hover { background: var(--bg-fee2e2, #fee2e2); }
        .ce-groups { display: flex; flex-wrap: wrap; gap: .35rem .9rem; }
        .ce-groups label { display: inline-flex; align-items: center; gap: .4rem; font-size: .9rem; font-weight: 500; color: var(--fg-1e293b, #1e293b); margin: 0; cursor: pointer; }
        .ce-groups input { width: 1.05rem; height: 1.05rem; padding: 0; }
        .c-badge { display: inline-block; font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; padding: .15rem .5rem; border-radius: 999px; }
        .c-badge-linked { background: var(--bg-dcfce7, #dcfce7); color: var(--fg-166534, #166534); }
        .c-badge-pending { background: var(--bg-fef3c7, #fef3c7); color: var(--fg-92400e, #92400e); }
    </style>
</head>
<body>
<?php $nav_active = 'contacts'; $nav_user = $current; require __DIR__ . '/_nav.php'; ?>
<div role="main" class="ce-wrap">
    <div class="ce-head">
        <a href="/contacts.php" class="btn btn-outline" style="font-size:.8rem;padding:.3rem .6rem">&laquo; Contacts</a>
        <h1>Edit Contact</h1>
        <?php if ($isLinked): ?>
            <span class="c-badge c-badge-linked" title="This contact has a <?= htmlspecialchars($site_name) ?> account (<?= htmlspecialchars($c['linked_username']) ?>)">Linked</span>
            <?php if ($canMsg): ?>
            <a class="btn btn-outline" style="font-size:.8rem;padding:.3rem .6rem" href="/message_thread.php?user=<?= (int)$c['linked_user_id'] ?>">&#9993; Message</a>
            <?php endif; ?>
        <?php else: ?>
            <span class="c-badge c-badge-pending" title="No account yet — invites go to their email or phone">Pending</span>
        <?php endif; ?>
    </div>

    <div class="ce-card">
        <div class="ce-field">
            <label for="ceName">Name</label>
            <input type="text" id="ceName" value="<?= htmlspecialchars($c['contact_name'] ?? '') ?>">
        </div>
        <div class="ce-field">
            <label for="ceEmail">Email</label>
            <input type="email" id="ceEmail" value="<?= htmlspecialchars($c['contact_email'] ?? '') ?>" placeholder="(none)">
        </div>
        <div class="ce-field">
            <label for="cePhone">Phone</label>
            <input type="tel" id="cePhone" value="<?= htmlspecialchars($c['contact_phone'] ?? '') ?>" placeholder="(none)">
            <div class="ce-hint">A contact needs at least an email or a phone number.</div>
        </div>
        <div class="ce-field">
            <label for="ceVia">Send invites via</label>
            <?php if ($isLinked):
                $prefLabels = ['email' => 'Email', 'sms' => 'Text message', 'whatsapp' => 'WhatsApp', 'both' => 'Email + text', 'none' => 'None'];
            ?>
            <input type="text" value="<?= htmlspecialchars($prefLabels[$c['linked_pref'] ?? 'email'] ?? 'Email') ?> (their setting)" disabled style="background:var(--bg-f8fafc, #f8fafc);color:var(--fg-64748b, #64748b)">
            <input type="hidden" id="ceVia" value="<?= htmlspecialchars($c['invite_via'] ?? 'email') ?>">
            <div class="ce-hint">This contact has a <?= htmlspecialchars($site_name) ?> account, so invites follow the contact method they chose in their own settings.</div>
            <?php else: ?>
            <select id="ceVia">
                <option value="email" <?= ($c['invite_via'] ?? 'email') !== 'sms' ? 'selected' : '' ?>>Email</option>
                <option value="sms" <?= ($c['invite_via'] ?? 'email') === 'sms' ? 'selected' : '' ?>>Text message</option>
            </select>
            <div class="ce-hint">Used when both an email and a phone are on file. Once this person registers, their own notification preference takes over.</div>
            <?php endif; ?>
        </div>
        <div class="ce-field">
            <label for="ceNotes">Notes</label>
            <textarea id="ceNotes" rows="2"><?= htmlspecialchars($c['notes'] ?? '') ?></textarea>
        </div>
        <div class="ce-field">
            <span style="display:block;font-size:.8rem;font-weight:700;color:var(--fg-475569, #475569);margin-bottom:.25rem" id="ceGroupsLabel">Groups</span>
            <?php if ($myGroups): ?>
            <div class="ce-groups" role="group" aria-labelledby="ceGroupsLabel">
                <?php foreach ($myGroups as $g): ?>
                <label><input type="checkbox" class="ce-group-cb" value="<?= (int)$g['id'] ?>"<?= isset($inGroups[(int)$g['id']]) ? ' checked' : '' ?>> <?= htmlspecialchars($g['name']) ?></label>
                <?php endforeach; ?>
            </div>
            <div class="ce-hint">Add a whole group to an event's guest list in one go. Only you see your groups.</div>
            <?php else: ?>
            <div class="ce-hint" style="margin-top:0">You have no groups yet. <a href="/contacts.php?view=groups">Make one</a> to add your regulars to an event in one go.</div>
            <?php endif; ?>
        </div>
        <div class="ce-actions">
            <button class="btn" type="button" id="ceSave" data-act="saveContact" data-a1="@self">Save</button>
            <a href="/contacts.php" class="btn btn-outline">Cancel</a>
            <button class="ce-del" type="button" data-act="deleteContact">Delete contact</button>
        </div>
    </div>
</div>
<?php require __DIR__ . '/_footer.php'; ?>
<script src="/_phone_input.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/_phone_input.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>">
initPhoneAutoFormat();
var CSRF = <?= js_json($csrf) ?>;
var CID = <?= $cid ?>;

function post(data) {
    var fd = new FormData();
    fd.append('csrf_token', CSRF);
    for (var k in data) fd.append(k, data[k]);
    return fetch('/contacts_dl.php', { method: 'POST', body: fd, credentials: 'same-origin', keepalive: true }).then(function(r) { return r.json(); });
}

function saveContact(btn) {
    var p = post({
        action: 'save_row',
        contact_id: CID,
        contact_name: document.getElementById('ceName').value,
        contact_email: document.getElementById('ceEmail').value,
        contact_phone: document.getElementById('cePhone').value,
        invite_via: document.getElementById('ceVia').value,
        notes: document.getElementById('ceNotes').value
    }).then(function(j) {
        if (!j.ok) { pkAlert(j.error || 'Save failed.'); return; }
        // The contact is saved; its groups go with the same press.
        var boxes = document.querySelectorAll('.ce-group-cb');
        if (!boxes.length) { location.href = '/contacts.php'; return; }
        var ids = [].filter.call(boxes, function (b) { return b.checked; }).map(function (b) { return parseInt(b.value, 10); });
        var fd = new FormData();
        fd.append('csrf_token', CSRF); fd.append('action', 'set_contact_groups');
        fd.append('contact_id', CID); fd.append('groups', JSON.stringify(ids));
        return fetch('/groups_dl.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (g) {
                if (!g.ok) { pkAlert('The contact was saved, but its groups were not: ' + (g.error || 'request failed') + '.'); return; }
                location.href = '/contacts.php';
            });
    });
    if (typeof pkBusy === 'function') pkBusy(btn, p);
}

async function deleteContact() {
    if (!(await pkConfirm('Delete this contact? This cannot be undone.'))) return;
    post({ action: 'delete_contact', contact_id: CID }).then(function(j) {
        if (j.ok) location.href = '/contacts.php';
        else pkAlert(j.error || 'Failed.');
    });
}
</script>
</body>
</html>
