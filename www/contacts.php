<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/svc/groups.php';

$current   = require_login();
$db        = get_db();
$site_name = get_setting('site_name', 'Game Night');
$uid       = (int)$current['id'];
$csrf      = csrf_token();

$rows = $db->prepare(
    "SELECT c.*, u.username AS linked_username, u.email AS linked_email,
            u.preferred_contact AS linked_pref
     FROM user_contacts c
     LEFT JOIN users u ON u.id = c.linked_user_id
     WHERE c.owner_user_id = ?
     ORDER BY CASE WHEN c.linked_user_id IS NULL THEN 1 ELSE 0 END, LOWER(c.contact_name)"
);
$rows->execute([$uid]);
$contacts = $rows->fetchAll();

// Labels for a linked user's own preferred_contact (their setting wins over
// the owner's invite_via once they have an account).
$prefLabels = ['email' => 'Email', 'sms' => 'Text', 'whatsapp' => 'WhatsApp', 'both' => 'Email + text', 'none' => 'None'];

// Groups: named sets of these contacts (svc/groups.php). The Groups view
// lists them; the People grid shows each contact's groups as chips.
$groups = gn_groups_list($db, gn_web_actor($current), ['people' => true])['groups'];
$chips  = [];   // contact id => [group name, ...]
foreach ($groups as $g) foreach ($g['people'] as $p) $chips[(int)$p['contact_id']][] = $g['name'];
$view = ($_GET['view'] ?? '') === 'groups' ? 'groups' : 'people';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Contacts — <?= htmlspecialchars($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .c-wrap { max-width: 1100px; margin: 1.25rem auto; padding: 0 1rem; }
        .c-header { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; margin-bottom: 1rem; }
        .c-header h1 { font-size: 1.5rem; font-weight: 700; margin: 0; }
        .c-header p { color: var(--fg-64748b, #64748b); font-size: .9rem; margin: .25rem 0 0; }

        .c-toolbar { display: flex; gap: .5rem; flex-wrap: wrap; align-items: center; margin-bottom: .75rem; }
        .c-btn { background: #2563eb; color: #fff; border: none; border-radius: 6px; padding: .45rem .9rem; font-size: .85rem; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; }
        .c-btn:hover { background: #1d4ed8; }
        .c-btn-ghost { background: var(--bg-ffffff, #ffffff); color: var(--fg-475569, #475569); border: 1.5px solid var(--bd-cbd5e1, #cbd5e1); }
        .c-btn-ghost:hover { background: var(--bg-f1f5f9, #f1f5f9); }

        .c-add-card { background: var(--bg-f8fafc, #f8fafc); border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 10px; padding: .75rem 1rem; margin-bottom: .75rem; }
        .c-add-card h3 { margin: 0 0 .5rem; font-size: 1rem; }
        .c-add-grid { display: grid; grid-template-columns: 1fr 1.5fr 1fr auto; gap: .5rem; align-items: end; }
        .c-add-grid label { font-size: .8rem; color: var(--fg-475569, #475569); font-weight: 600; display: flex; flex-direction: column; gap: .2rem; }
        .c-add-grid input { padding: .4rem .5rem; border: 1.5px solid var(--bd-cbd5e1, #cbd5e1); border-radius: 6px; font: inherit; }

        .c-import-card { display: none; background: var(--bg-fffbeb, #fffbeb); border: 1.5px solid var(--bd-fde68a, #fde68a); border-radius: 10px; padding: .75rem 1rem; margin-bottom: .75rem; gap: .75rem; flex-wrap: wrap; align-items: center; }
        .c-import-card.open { display: flex; }

        #cGrid { width: 100%; border-collapse: collapse; font-size: .875rem; background: var(--bg-ffffff, #ffffff); border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 10px; overflow: hidden; }
        #cGrid th { background: var(--bg-f1f5f9, #f1f5f9); color: var(--fg-475569, #475569); font-weight: 600; font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; padding: .55rem .75rem; border-bottom: 2px solid var(--bd-e2e8f0, #e2e8f0); border-right: 1px solid var(--bd-e2e8f0, #e2e8f0); text-align: left; white-space: nowrap; position: sticky; top: 0; z-index: 2; }
        #cGrid td { padding: .5rem .75rem; border-bottom: 1px solid var(--bd-e2e8f0, #e2e8f0); border-right: 1px solid var(--bd-e2e8f0, #e2e8f0); vertical-align: middle; color: var(--fg-1e293b, #1e293b); }
        #cGrid tr:last-child td { border-bottom: none; }
        #cGrid td:last-child, #cGrid th:last-child { border-right: none; }
        #cGrid tr:hover td { background: var(--bg-f8fafc, #f8fafc); }
        #cGrid tr.c-pending td { background: #fffbeb33; }
        #cGrid tr.c-pending:hover td { background: var(--bg-fef3c7, #fef3c7); }

        .c-num-col { width: 44px; text-align: right; color: var(--fg-64748b, #64748b); font-weight: 600; }
        .c-status-col { width: 100px; text-align: center; }
        .c-name-col { min-width: 160px; }
        .c-phone-col { width: 150px; }
        .c-notes-col { min-width: 140px; max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--fg-64748b, #64748b); }
        .c-act-col { width: 90px; text-align: center; }

        #cGrid tbody tr { cursor: pointer; }
        .c-name-link { color: var(--fg-2563eb, #2563eb); font-weight: 600; text-decoration: none; }
        .c-name-link:hover { text-decoration: underline; }
        .c-muted { color: var(--fg-64748b, #64748b); }
        .c-msg-btn { background: var(--bg-ffffff, #ffffff); color: var(--fg-2563eb, #2563eb); border: 1.5px solid var(--bd-bfdbfe, #bfdbfe); border-radius: 6px; padding: .22rem .6rem; font-size: .75rem; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; }
        .c-msg-btn:hover { background: var(--bg-eff6ff, #eff6ff); }

        .c-badge { display: inline-block; font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; padding: .15rem .5rem; border-radius: 999px; }
        .c-badge-linked { background: var(--bg-dcfce7, #dcfce7); color: var(--fg-166534, #166534); }
        .c-badge-pending { background: var(--bg-fef3c7, #fef3c7); color: var(--fg-92400e, #92400e); }

        .c-del-btn { background: transparent; border: 1px solid var(--bd-fecaca, #fecaca); color: var(--fg-dc2626, #dc2626); border-radius: 6px; padding: .25rem .55rem; font-size: .95rem; line-height: 1; cursor: pointer; }
        .c-del-btn:hover { background: var(--bg-fee2e2, #fee2e2); }

        #cSaved { display: none; margin: .5rem 0; font-size: .78rem; color: var(--fg-16a34a, #16a34a); }

        .c-viewbar { margin-bottom: .85rem; }
        .c-chip { display: inline-block; font-size: .72rem; font-weight: 600; padding: .1rem .5rem; margin: .08rem .2rem .08rem 0; border-radius: 999px;
                  background: var(--bg-eff6ff, #eff6ff); color: var(--fg-1e40af, #1e40af); border: 1px solid var(--bd-bfdbfe, #bfdbfe); white-space: nowrap; }
        .c-groups-col { min-width: 110px; }
        .c-groups-intro { color: var(--fg-64748b, #64748b); font-size: .88rem; margin: 0 0 .75rem; max-width: 62ch; }
        .c-group-list { list-style: none; margin: 0; padding: 0; background: var(--bg-ffffff, #ffffff); border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 10px; overflow: hidden; }
        .c-group-list li + li { border-top: 1px solid var(--bd-e2e8f0, #e2e8f0); }
        .c-group-row { display: flex; align-items: baseline; gap: .75rem; padding: .7rem .9rem; text-decoration: none; color: var(--fg-1e293b, #1e293b); }
        .c-group-row:hover { background: var(--bg-f8fafc, #f8fafc); text-decoration: none; }
        .c-group-name { font-weight: 700; color: var(--fg-2563eb, #2563eb); white-space: nowrap; }
        .c-group-count { font-size: .8rem; font-weight: 600; color: var(--fg-475569, #475569); white-space: nowrap; }
        .c-group-names { flex: 1; min-width: 0; font-size: .8rem; color: var(--fg-64748b, #64748b); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        @media (max-width: 720px) {
            .c-group-row { flex-wrap: wrap; row-gap: .15rem; }
            .c-group-names { flex-basis: 100%; }
        }

        @media (max-width: 720px) {
            .c-add-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

<?php $nav_active = 'contacts'; $nav_user = $current; require __DIR__ . '/_nav.php'; ?>

<div role="main" class="c-wrap">
    <div class="c-header">
        <div>
            <h1>My Contacts <span style="color:var(--fg-64748b, #64748b);font-weight:600">(<?= count($contacts) ?>)</span></h1>
            <p>Your private address book. Only visible to you — never shared with other users.</p>
        </div>
    </div>

    <div class="c-viewbar">
        <div class="pk-seg" id="cViewSeg" aria-label="Show">
            <span class="pk-seg-thumb"></span>
            <button type="button" data-view="people"<?= $view === 'people' ? ' class="active"' : '' ?> data-act="cSetView" data-a1="people">People</button>
            <button type="button" data-view="groups"<?= $view === 'groups' ? ' class="active"' : '' ?> data-act="cSetView" data-a1="groups">Groups<?= $groups ? ' (' . count($groups) . ')' : '' ?></button>
        </div>
    </div>

    <div id="cViewGroups"<?= $view === 'groups' ? '' : ' hidden' ?>>
        <p class="c-groups-intro">A group is a set of your contacts you can add to an event's guest list in one go: your regulars, your backups. Only you see your groups and their names.</p>
        <div class="c-toolbar">
            <a class="c-btn" href="/group_edit.php">+ New group</a>
        </div>
        <?php if (!$groups): ?>
            <div style="background:var(--bg-ffffff, #ffffff);border:1.5px dashed var(--bd-cbd5e1, #cbd5e1);border-radius:10px;padding:2.5rem;text-align:center;color:var(--fg-64748b, #64748b)">
                No groups yet. Make one, tick the people in it, and add them all to an event from its editor with <strong>+ Add a group</strong>.
            </div>
        <?php else: ?>
        <ul class="c-group-list">
            <?php foreach ($groups as $g):
                $names = array_map(fn($p) => (string)$p['name'], $g['people']);
            ?>
            <li><a class="c-group-row" href="/group_edit.php?id=<?= (int)$g['id'] ?>">
                <span class="c-group-name"><?= htmlspecialchars($g['name']) ?></span>
                <span class="c-group-count"><?= (int)$g['count'] ?> <?= (int)$g['count'] === 1 ? 'person' : 'people' ?></span>
                <span class="c-group-names"><?= htmlspecialchars(implode(', ', $names)) ?></span>
            </a></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </div>

    <div id="cViewPeople"<?= $view === 'people' ? '' : ' hidden' ?>>
    <div class="c-toolbar">
        <a class="c-btn c-btn-ghost" href="/contacts_dl.php?action=export">&#8681; Export CSV</a>
        <button class="c-btn c-btn-ghost" type="button" data-toggle-class="cImport:open">&#8679; Import CSV</button>
    </div>

    <div class="c-add-card">
        <h3>Add a contact</h3>
        <div class="c-add-grid">
            <label>Name <input type="text" id="acName" placeholder="Display name"></label>
            <label>Email <input type="email" id="acEmail" placeholder="name@example.com"></label>
            <label>Phone <input type="tel" id="acPhone" placeholder="Optional"></label>
            <button class="c-btn" type="button" data-act="addContact">Add</button>
        </div>
    </div>

    <div class="c-import-card" id="cImport">
        <form method="post" action="/contacts_dl.php" enctype="multipart/form-data" style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;flex:1">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="import_csv">
            <input type="file" name="csv_file" accept=".csv" required style="font-size:.82rem;padding:.3rem .5rem;border:1.5px solid var(--bd-e2e8f0, #e2e8f0);border-radius:6px;background:var(--bg-ffffff, #ffffff)">
            <button type="submit" class="c-btn">Import</button>
        </form>
        <div style="font-size:.78rem;color:var(--fg-92400e, #92400e);flex-basis:100%">
            CSV columns: <code>name, email, phone</code>. Existing contacts (by email) are skipped.
        </div>
    </div>

    <?php if (!empty($_SESSION['flash'])):
        $f = $_SESSION['flash']; unset($_SESSION['flash']);
        $c = $f['type'] === 'success' ? 'background:var(--bg-dcfce7, #dcfce7);color:var(--fg-14532d, #14532d);border:1px solid var(--bd-86efac, #86efac)' : 'background:var(--bg-fee2e2, #fee2e2);color:var(--fg-7f1d1d, #7f1d1d);border:1px solid var(--bd-fca5a5, #fca5a5)';
    ?>
        <div style="padding:.55rem .85rem;border-radius:8px;font-size:.85rem;margin-bottom:.75rem;<?= $c ?>"><?= htmlspecialchars($f['msg']) ?></div>
    <?php endif; ?>

    <?php if (empty($contacts)): ?>
        <div style="background:var(--bg-ffffff, #ffffff);border:1.5px dashed var(--bd-cbd5e1, #cbd5e1);border-radius:10px;padding:2.5rem;text-align:center;color:var(--fg-64748b, #64748b)">
            No contacts yet. Add one above, import a CSV, or invite people to an event — they'll be saved here automatically.
        </div>
    <?php else: ?>
    <div style="overflow-x:auto">
    <table id="cGrid">
        <thead>
            <tr>
                <th class="c-num-col">#</th>
                <th class="c-status-col">Status</th>
                <th class="c-name-col">Name</th>
                <?php if ($groups): ?><th class="c-groups-col">Groups</th><?php endif; ?>
                <th>Email</th>
                <th class="c-phone-col">Phone</th>
                <th title="When a contact has both an email and a phone, invites go out on this channel">Invite via</th>
                <th class="c-notes-col">Notes</th>
                <th class="c-act-col">Message</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($contacts as $i => $c):
            // Linked only counts when the joined user actually still exists.
            $isLinked = !empty($c['linked_user_id']) && !empty($c['linked_username']);
            // No Message button for a contact card that is yourself.
            $canMsg = $isLinked && (int)$c['linked_user_id'] !== $uid;
            $cid = (int)$c['id'];
            $hasBoth = !empty($c['contact_email']) && !empty($c['contact_phone']);
        ?>
            <tr data-contact-id="<?= $cid ?>"<?= $isLinked ? '' : ' class="c-pending"' ?> data-href="/contact_edit.php?id=<?= $cid ?>" title="Click to edit this contact">
                <td class="c-num-col"><?= $i + 1 ?></td>
                <td class="c-status-col">
                    <?php if ($isLinked): ?>
                        <span class="c-badge c-badge-linked">Linked</span>
                    <?php else: ?>
                        <span class="c-badge c-badge-pending">Pending</span>
                    <?php endif; ?>
                </td>
                <td class="c-name-col">
                    <a class="c-name-link" href="/contact_edit.php?id=<?= $cid ?>" data-stop="1"><?= htmlspecialchars($c['contact_name'] ?? '') ?></a>
                </td>
                <?php if ($groups): ?><td class="c-groups-col"><?php foreach ($chips[$cid] ?? [] as $gn): ?><span class="c-chip"><?= htmlspecialchars($gn) ?></span><?php endforeach; ?></td><?php endif; ?>
                <td><?= $c['contact_email'] !== null && $c['contact_email'] !== '' ? htmlspecialchars($c['contact_email']) : '<span class="c-muted">&mdash;</span>' ?></td>
                <td class="c-phone-col"><?= $c['contact_phone'] !== null && $c['contact_phone'] !== '' ? htmlspecialchars($c['contact_phone']) : '<span class="c-muted">&mdash;</span>' ?></td>
                <td>
                    <?php if ($isLinked): ?>
                        <?= htmlspecialchars($prefLabels[$c['linked_pref'] ?? 'email'] ?? 'Email') ?>
                        <span class="c-muted" style="font-size:.72rem" title="This person has an account; invites follow their own notification preference">(theirs)</span>
                    <?php elseif ($hasBoth): ?>
                        <?= ($c['invite_via'] ?? 'email') === 'sms' ? 'Text' : 'Email' ?>
                    <?php else: ?>
                        <span class="c-muted">&mdash;</span>
                    <?php endif; ?>
                </td>
                <td class="c-notes-col" title="<?= htmlspecialchars($c['notes'] ?? '') ?>"><?= $c['notes'] !== null && $c['notes'] !== '' ? htmlspecialchars($c['notes']) : '' ?></td>
                <td class="c-act-col" data-stop="1">
                    <?php if ($canMsg): ?>
                    <a class="c-msg-btn" href="/message_thread.php?user=<?= (int)$c['linked_user_id'] ?>" title="Send a private message">&#9993; Message</a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p style="color:var(--fg-64748b, #64748b);font-size:.78rem;margin-top:.5rem">Click any contact to edit their details, invite channel, notes<?= $groups ? ' or groups' : '' ?>.</p>
    <?php endif; ?>
    </div>
</div>

<script nonce="<?= csp_nonce() ?>">
var CSRF = <?= js_json($csrf) ?>;

function post(data) {
    var fd = new FormData();
    fd.append('csrf_token', CSRF);
    for (var k in data) fd.append(k, data[k]);
    // keepalive: lets an autosave finish even if the user navigates away
    // mid-request (the cause of "my phone number didn't stick").
    return fetch('/contacts_dl.php', { method: 'POST', body: fd, credentials: 'same-origin', keepalive: true }).then(function(r) { return r.json(); });
}


// People | Groups. The thumb is placed after the footer (pk-seg.js loads there).
var C_VIEW = <?= js_json($view) ?>;
function cSetView(v) {
    if (v !== 'groups') v = 'people';
    if (v === C_VIEW) return;
    var dir = segTravelDirection('cViewSeg', 'data-view', C_VIEW, v);
    C_VIEW = v;
    [].forEach.call(document.querySelectorAll('#cViewSeg button'), function (b) { b.classList.toggle('active', b.getAttribute('data-view') === v); });
    positionSegThumb('cViewSeg', true);
    var people = document.getElementById('cViewPeople'), groups = document.getElementById('cViewGroups');
    people.hidden = v !== 'people';
    groups.hidden = v !== 'groups';
    slideViewIn(v === 'people' ? people : groups, dir);
    try { history.replaceState(null, '', v === 'groups' ? '/contacts.php?view=groups' : '/contacts.php'); } catch (e) {}
}

function addContact() {
    var name  = document.getElementById('acName').value.trim();
    var email = document.getElementById('acEmail').value.trim();
    var phone = document.getElementById('acPhone').value.trim();
    if (!name)  { pkAlert('Name is required.'); return; }
    if (!email && !phone) { pkAlert('Enter an email or phone.'); return; }
    post({ action: 'add_contact', contact_name: name, contact_email: email, contact_phone: phone }).then(function(j) {
        if (j.ok) location.reload();
        else pkAlert(j.error || 'Failed');
    });
}

</script>

<?php require __DIR__ . '/_footer.php'; ?>
<script src="/_phone_input.js?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/_phone_input.js') ?: 0)) ?>"></script>
<script nonce="<?= csp_nonce() ?>">initPhoneAutoFormat(); positionSegThumb('cViewSeg', false);</script>
</body>
</html>
