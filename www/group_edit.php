<?php
/**
 * Make or change one group of people: its name and who is in it.
 *
 *   /group_edit.php              a new group of your own contacts
 *   /group_edit.php?league_id=N  a new group of that league's members (owner and managers)
 *   /group_edit.php?id=N         an existing group
 *
 * Reached from the Groups view on /contacts.php and from a league's Members
 * tab. Saves through groups_dl.php; the rules are in svc/groups.php.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/svc/groups.php';

$current   = require_login();
$db        = get_db();
$site_name = get_setting('site_name', 'Game Night');
$uid       = (int)$current['id'];
$actor     = gn_web_actor($current);
$csrf      = csrf_token();

$gid       = (int)($_GET['id'] ?? 0);
$league_id = 0;
$group     = null;
$inGroup   = [];
if ($gid > 0) {
    $group = gn_group_guard($db, $actor, $gid);
    if (isset($group['ok'])) { http_response_code(404); exit('Group not found.'); }
    $league_id = (int)($group['league_id'] ?? 0);
    $col = $league_id > 0 ? 'league_member_id' : 'contact_id';
    $cur = $db->prepare("SELECT $col FROM people_group_members WHERE group_id = ? AND $col IS NOT NULL");
    $cur->execute([$gid]);
    $inGroup = array_flip(array_map('intval', $cur->fetchAll(PDO::FETCH_COLUMN)));
} else {
    $league_id = max(0, (int)($_GET['league_id'] ?? 0));
}

$league_name = '';
if ($league_id > 0) {
    $lg = $db->prepare('SELECT name FROM leagues WHERE id = ?');
    $lg->execute([$league_id]);
    $league_name = (string)db_val($lg);
    if ($league_name === '' || !gn_group_league_ok($actor, $league_id)) { http_response_code(404); exit('Group not found.'); }
}

// Everyone the group can hold: the league's members, or your own contacts.
$people = [];
if ($league_id > 0) {
    $q = $db->prepare("SELECT lm.id, lm.user_id, u.username, lm.known_as, lm.contact_name, lm.contact_email, lm.contact_phone
                       FROM league_members lm LEFT JOIN users u ON u.id = lm.user_id
                       WHERE lm.league_id = ?
                       ORDER BY LOWER(COALESCE(u.username, lm.contact_name, ''))");
    $q->execute([$league_id]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $acct = $r['user_id'] !== null && $r['username'] !== null;
        $name = (string)($acct ? $r['username'] : $r['contact_name']);
        $known = $acct ? (string)($r['known_as'] ?? '') : '';
        if ($known !== '' && strcasecmp($known, $name) === 0) { $name = $known; $known = ''; }   // only the capitals differ (v1.59.2)
        $sub = $acct ? '' : trim((string)($r['contact_email'] ?? '') . ((!empty($r['contact_email']) && !empty($r['contact_phone'])) ? '  ·  ' : '') . (string)($r['contact_phone'] ?? ''));
        $people[] = ['id' => (int)$r['id'], 'name' => $name !== '' ? $name : '(no name)',
                     'known' => ($known !== '' && strcasecmp($known, $name) !== 0) ? $known : '', 'sub' => $sub, 'pending' => !$acct,
                     'search' => strtolower($name . ' ' . $known . ' ' . $sub)];
    }
} else {
    $q = $db->prepare('SELECT id, contact_name, contact_email, contact_phone FROM user_contacts WHERE owner_user_id = ? ORDER BY LOWER(contact_name)');
    $q->execute([$uid]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sub = trim((string)($r['contact_email'] ?? '') . ((!empty($r['contact_email']) && !empty($r['contact_phone'])) ? '  ·  ' : '') . (string)($r['contact_phone'] ?? ''));
        $name = (string)($r['contact_name'] ?? '');
        $people[] = ['id' => (int)$r['id'], 'name' => $name !== '' ? $name : '(no name)', 'known' => '', 'sub' => $sub, 'pending' => false,
                     'search' => strtolower($name . ' ' . $sub)];
    }
}

// The other groups each person is already in (issue 172): the league's
// groups for a league group, this host's own for a contacts group, never the
// group being edited. Overlap is allowed; the page shows it, can hide those
// people, and asks before saving someone newly ticked who is in another.
$others = [];
if ($league_id > 0) {
    $og = $db->prepare("SELECT m.league_member_id AS pid, g.name FROM people_group_members m JOIN people_groups g ON g.id = m.group_id
                        WHERE g.league_id = ? AND g.id <> ? AND m.league_member_id IS NOT NULL ORDER BY LOWER(g.name)");
    $og->execute([$league_id, $gid]);
} else {
    $og = $db->prepare("SELECT m.contact_id AS pid, g.name FROM people_group_members m JOIN people_groups g ON g.id = m.group_id
                        WHERE g.league_id IS NULL AND g.owner_user_id = ? AND g.id <> ? AND m.contact_id IS NOT NULL ORDER BY LOWER(g.name)");
    $og->execute([$uid, $gid]);
}
foreach ($og->fetchAll(PDO::FETCH_ASSOC) as $r) $others[(int)$r['pid']][] = (string)$r['name'];

$back      = $league_id > 0 ? '/league.php?id=' . $league_id . '&tab=members' : '/contacts.php?view=groups';
$backLabel = $league_id > 0 ? $league_name : 'Contacts';
$heading   = $group ? 'Edit group' : 'New group';
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $h($heading) ?> &ndash; <?= $h($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .ge-wrap { max-width: 640px; margin: 1.25rem auto 2rem; padding: 0 1rem; }
        .ge-head { display: flex; align-items: center; gap: .6rem; margin-bottom: 1rem; flex-wrap: wrap; }
        .ge-head h1 { font-size: 1.3rem; font-weight: 800; color: var(--fg-1e293b, #1e293b); margin: 0; flex: 1; }
        .ge-card { background: var(--bg-ffffff, #ffffff); border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 12px; padding: 1.1rem 1.25rem; }
        .ge-field { margin-bottom: 1rem; }
        .ge-field > label, .ge-label { display: block; font-size: .8rem; font-weight: 700; color: var(--fg-475569, #475569); margin-bottom: .25rem; }
        .ge-field input[type="text"] {
            width: 100%; padding: .5rem .65rem; border: 1.5px solid var(--bd-cbd5e1, #cbd5e1); border-radius: 8px;
            font: inherit; color: var(--fg-1e293b, #1e293b); box-sizing: border-box; background: var(--bg-ffffff, #ffffff);
        }
        .ge-hint { font-size: .78rem; color: var(--fg-64748b, #64748b); margin-top: .25rem; }
        .ge-tools { display: flex; gap: .5rem; align-items: center; margin-bottom: .5rem; flex-wrap: wrap; }
        .ge-tools input[type="text"] { flex: 1; min-width: 160px; }
        .ge-list { max-height: 46vh; overflow-y: auto; border: 1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 8px; background: var(--bg-ffffff, #ffffff); }
        .ge-row { display: flex; align-items: center; gap: .6rem; padding: .45rem .65rem; border-bottom: 1px solid var(--bd-f1f5f9, #f1f5f9); cursor: pointer; }
        .ge-row[hidden], .ge-none[hidden] { display: none; }
        .ge-row:last-child { border-bottom: none; }
        .ge-row:hover { background: var(--bg-f8fafc, #f8fafc); }
        .ge-row input { flex: none; width: 1.05rem; height: 1.05rem; }
        .ge-row-main { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        .ge-row-name { font-size: .9rem; font-weight: 600; color: var(--fg-1e293b, #1e293b); }
        .ge-row-sub { font-size: .76rem; color: var(--fg-64748b, #64748b); margin-left: .4rem; }
        .ge-tag { font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; padding: .1rem .45rem; border-radius: 999px;
                  background: var(--bg-fef3c7, #fef3c7); color: var(--fg-92400e, #92400e); white-space: nowrap; }
        .ge-also { display: block; margin-top: .15rem; font-size: .74rem; color: var(--fg-64748b, #64748b); }
        .ge-chip { display: inline-block; font-size: .7rem; font-weight: 600; padding: .05rem .45rem; margin: .05rem .2rem .05rem 0; border-radius: 999px;
                   background: var(--bg-eff6ff, #eff6ff); color: var(--fg-1e40af, #1e40af); border: 1px solid var(--bd-bfdbfe, #bfdbfe); white-space: nowrap; }
        .ge-hide { display: flex; align-items: center; gap: .35rem; flex-basis: 100%; font-size: .82rem; color: var(--fg-475569, #475569); cursor: pointer; }
        .ge-hide input { width: 1rem; height: 1rem; margin: 0; }
        .ge-none { padding: 1rem; text-align: center; font-size: .85rem; color: var(--fg-64748b, #64748b); }
        .ge-count { font-size: .82rem; color: var(--fg-475569, #475569); font-weight: 600; margin-top: .5rem; }
        .ge-actions { display: flex; gap: .6rem; align-items: center; margin-top: 1.1rem; flex-wrap: wrap; }
        .ge-actions-end { display: flex; flex: 1; justify-content: flex-end; }
        .ge-del { background: var(--bg-ffffff, #ffffff); color: var(--fg-dc2626, #dc2626); border: 1.5px solid var(--bd-fecaca, #fecaca); border-radius: 8px; padding: .45rem .9rem; font-size: .85rem; font-weight: 600; cursor: pointer; }
        .ge-del:hover { background: var(--bg-fee2e2, #fee2e2); }
    </style>
</head>
<body>
<?php $nav_active = $league_id > 0 ? 'leagues' : 'contacts'; $nav_user = $current; require __DIR__ . '/_nav.php'; ?>
<div role="main" class="ge-wrap">
    <div class="ge-head">
        <a href="<?= $h($back) ?>" class="btn btn-outline" style="font-size:.8rem;padding:.3rem .6rem">&laquo; <?= $h($backLabel) ?></a>
        <h1><?= $h($heading) ?></h1>
    </div>

    <div class="ge-card">
        <div class="ge-field">
            <label for="geName">Group name</label>
            <input type="text" id="geName" maxlength="<?= GN_GROUP_NAME_MAX ?>" value="<?= $h($group['name'] ?? '') ?>" placeholder="Regulars, Backups&hellip;" autocomplete="off">
            <div class="ge-hint">
                <?php if ($league_id > 0): ?>
                    A set of <?= $h($league_name) ?> members you can add to an event's guest list in one go. Only the league's owner and managers see the group and its name.
                <?php else: ?>
                    A set of your contacts you can add to an event's guest list in one go. Only you see the group and its name.
                <?php endif; ?>
            </div>
        </div>

        <div class="ge-field" style="margin-bottom:0">
            <span class="ge-label" id="gePeopleLabel"><?= $league_id > 0 ? 'Members in this group' : 'Contacts in this group' ?></span>
            <?php if (!$people): ?>
                <div class="ge-list"><div class="ge-none">
                    <?php if ($league_id > 0): ?>This league has no members yet.
                    <?php else: ?>You have no contacts yet. Add some on the <a href="/contacts.php">Contacts</a> page first.<?php endif; ?>
                </div></div>
            <?php else: ?>
                <div class="ge-tools">
                    <input type="text" id="geSearch" placeholder="Search&hellip;" aria-label="Search people" autocomplete="off" data-act-input="geFilter" data-input-a1="@value">
                    <button type="button" class="btn btn-outline" style="font-size:.8rem;padding:.3rem .6rem" data-act="geSelectShown">Select all shown</button>
                    <button type="button" class="btn btn-outline" style="font-size:.8rem;padding:.3rem .6rem" data-act="geClearShown">Clear shown</button>
                    <?php if ($others): ?>
                    <label class="ge-hide"><input type="checkbox" id="geHideGrouped"> Hide people already in another group</label>
                    <?php endif; ?>
                </div>
                <div class="ge-list" id="geList" role="group" aria-labelledby="gePeopleLabel">
                    <?php foreach ($people as $p): ?>
                    <label class="ge-row<?= isset($others[$p['id']]) ? ' has-others' : '' ?>" data-search="<?= $h($p['search']) ?>">
                        <input type="checkbox" class="ge-cb" value="<?= (int)$p['id'] ?>"<?= isset($inGroup[$p['id']]) ? ' checked' : '' ?>>
                        <span class="ge-row-main">
                            <span class="ge-row-name"><?= $h($p['name']) ?></span><?php if ($p['known'] !== ''): ?> <span class="pk-known" title="Known as in the league">(<?= $h($p['known']) ?>)</span><?php endif; ?>
                            <?php if ($p['sub'] !== ''): ?><span class="ge-row-sub"><?= $h($p['sub']) ?></span><?php endif; ?>
                            <?php if (isset($others[$p['id']])): ?><span class="ge-also">Also in <?php foreach ($others[$p['id']] as $_on): ?><span class="ge-chip"><?= $h($_on) ?></span><?php endforeach; ?></span><?php endif; ?>
                        </span>
                        <?php if ($p['pending']): ?><span class="ge-tag" title="Has not signed up yet">Pending</span><?php endif; ?>
                    </label>
                    <?php endforeach; ?>
                    <div class="ge-none" id="geNoMatch" hidden>Nobody matches that search.</div>
                </div>
                <div class="ge-count" id="geCount" aria-live="polite"></div>
            <?php endif; ?>
        </div>

        <div class="ge-actions">
            <button class="btn" type="button" id="geSave" data-act="geSave" data-a1="@self">Save group</button>
            <a href="<?= $h($back) ?>" class="btn btn-outline">Cancel</a>
            <?php if ($group): ?>
            <span class="ge-actions-end"><button class="ge-del" type="button" data-act="geDelete">Delete group</button></span>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php require __DIR__ . '/_footer.php'; ?>
<script nonce="<?= csp_nonce() ?>">
var CSRF = <?= js_json($csrf) ?>;
var GID = <?= (int)$gid ?>;
var LEAGUE = <?= (int)$league_id ?>;
var BACK = <?= js_json($back) ?>;

function gePost(data) {
    var fd = new FormData();
    fd.append('csrf_token', CSRF);
    for (var k in data) fd.append(k, data[k]);
    return fetch('/groups_dl.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
}
function geRows() { return [].slice.call(document.querySelectorAll('#geList .ge-row')); }
function geShown() { return geRows().filter(function (r) { return !r.hidden; }); }

function geFilter() {
    var s = document.getElementById('geSearch');
    var q = (s ? s.value : '').toLowerCase().trim();
    var hideBox = document.getElementById('geHideGrouped');
    var hideGrouped = !!(hideBox && hideBox.checked);
    var any = false;
    geRows().forEach(function (r) {
        var hit = !q || (r.dataset.search || '').indexOf(q) !== -1;
        // Someone ticked for this group stays in view, so the list never
        // hides who is in it.
        if (hit && hideGrouped && r.classList.contains('has-others') && !r.querySelector('.ge-cb').checked) hit = false;
        r.hidden = !hit;
        if (hit) any = true;
    });
    var none = document.getElementById('geNoMatch');
    if (none) none.hidden = any;
}
function geSetShown(on) {
    geShown().forEach(function (r) { r.querySelector('.ge-cb').checked = on; });
    geCount();
}
function geSelectShown() { geSetShown(true); }
function geClearShown() { geSetShown(false); }
function geCount() {
    var el = document.getElementById('geCount');
    if (!el) return;
    var n = document.querySelectorAll('#geList .ge-cb:checked').length;
    el.textContent = n + (n === 1 ? ' person' : ' people') + ' in this group';
}
function geEsc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
async function geSave(btn) {
    var name = document.getElementById('geName').value.trim();
    if (!name) { pkAlert('Give the group a name.'); return; }
    // Anyone ticked in this edit who is already in another group: say so and
    // ask. People who were in this group when the page opened are not asked
    // about again.
    var byGroup = {}, people = [];
    geRows().forEach(function (r) {
        var cb = r.querySelector('.ge-cb');
        if (!cb.checked || cb.defaultChecked || !r.classList.contains('has-others')) return;
        people.push(r.querySelector('.ge-row-name').textContent);
        [].forEach.call(r.querySelectorAll('.ge-chip'), function (c) { byGroup[c.textContent] = (byGroup[c.textContent] || 0) + 1; });
    });
    if (people.length) {
        var parts = Object.keys(byGroup).map(function (g) { return byGroup[g] + ' in <strong>' + geEsc(g) + '</strong>'; });
        var msg = '<p style="margin:0">' + people.length + (people.length === 1 ? ' person you added is' : ' people you added are') + ' already in another group: '
                + parts.join(', ') + '.</p><p style="margin:.5rem 0 0">' + people.map(geEsc).join(', ') + '</p>';
        if (!(await pkConfirm(msg, { title: 'Already in a group', okLabel: 'Save anyway' }))) return;
    }
    var ids = [].map.call(document.querySelectorAll('#geList .ge-cb:checked'), function (c) { return parseInt(c.value, 10); });
    var data = { action: 'save', group_id: GID, name: name, people: JSON.stringify(ids) };
    if (!GID && LEAGUE) data.league_id = LEAGUE;
    var p = gePost(data).then(function (j) {
        if (!j.ok) { pkAlert(j.error || 'Save failed.'); return; }
        location.href = BACK;
    }).catch(function () { pkAlert('Request failed. The group was not saved.'); });
    if (typeof pkBusy === 'function') pkBusy(btn, p);
}
async function geDelete() {
    if (!(await pkConfirm('Delete this group? The people in it stay where they are, and events it was added to are not touched.'))) return;
    gePost({ action: 'delete', group_id: GID }).then(function (j) {
        if (j.ok) location.href = BACK;
        else pkAlert(j.error || 'Failed.');
    });
}
var geListEl = document.getElementById('geList');
if (geListEl) geListEl.addEventListener('change', geCount);
var geHideEl = document.getElementById('geHideGrouped');
if (geHideEl) geHideEl.addEventListener('change', geFilter);
geCount();
</script>
</body>
</html>
