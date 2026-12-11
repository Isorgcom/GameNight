<?php
/**
 * Admin: banned addresses.
 *
 * An admin bans an address or a range here, and sees and edits what is banned.
 * The site refuses a banned address itself, on every page and endpoint (see
 * ip_ban_enforce() in db.php); on a server that runs the firewall helper
 * (fail2ban/sync-bans.sh) the same list is copied into the firewall, and this
 * page shows whether the two are in step.
 *
 * All changes go through admin_bans_dl.php (POST → JSON). ?ip= prefills the
 * form: the Logs tab links here with the address of a row.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_ip_bans.php';

$current = require_login();
if (($current['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('Access denied.');
}

$site_name = get_setting('site_name', 'Game Night');
$token     = csrf_token();

try {
    ip_bans_maintain();
} catch (Throwable $e) {
    error_log('GameNight: banned-address upkeep failed: ' . $e->getMessage());
}
$payload = ip_bans_admin_payload();

// An address handed over by the Logs tab. Shown in the form, never acted on.
$prefill = '';
$prefill_note = '';
if (isset($_GET['ip']) && is_string($_GET['ip'])) {
    $norm = ip_ban_normalize($_GET['ip']);
    if ($norm !== null) {
        $check = ip_bans_admin_check($norm);
        if (!empty($check['banned']) || ip_ban_protected($norm) !== null) {
            $prefill_note = (string)($check['msg'] ?? '');
        } else {
            $prefill = ip_ban_display($norm);
        }
    }
}
$my_ip = get_client_ip();
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Banned Addresses &ndash; <?= $h($site_name) ?></title>
    <link rel="stylesheet" href="/style.css?v=<?= htmlspecialchars(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .ib-help { color:var(--fg-64748b, #64748b); font-size:.9rem; line-height:1.55; margin:0 0 1.1rem; max-width:62rem; }
        .ib-grid { display:grid; grid-template-columns:3fr 2fr; gap:1.25rem; align-items:start; margin-bottom:1.25rem; }
        @media (max-width: 860px) { .ib-grid { grid-template-columns:1fr; } }
        .ib-card { background:var(--bg-ffffff, #ffffff); border:1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius:10px; padding:1.25rem; }
        .ib-card + .ib-card { margin-top:1.25rem; }
        .ib-grid .ib-card + .ib-card { margin-top:0; }
        .ib-card h2 { font-size:1.05rem; font-weight:700; margin:0 0 .85rem; }
        .ib-field { margin-bottom:.85rem; }
        .ib-field > label, .ib-label { display:block; font-size:.78rem; font-weight:700; color:var(--fg-475569, #475569); margin-bottom:.3rem; }
        .ib-field input[type=text], .ib-field textarea, .ib-field select {
            width:100%; box-sizing:border-box; padding:.5rem .6rem; border:1.5px solid var(--bd-e2e8f0, #e2e8f0);
            border-radius:8px; font-size:.9rem; font-family:inherit;
        }
        .ib-field textarea, .ib-mono { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; }
        .ib-field select { max-width:16rem; }
        .ib-field .hint { font-size:.76rem; color:var(--fg-64748b, #64748b); margin:.3rem 0 0; line-height:1.5; }
        .ib-check { display:flex; align-items:flex-start; gap:.5rem; cursor:pointer; font-size:.88rem; font-weight:600; color:var(--fg-334155, #334155); }
        .ib-check input { width:16px; height:16px; margin-top:.15rem; flex:none; }
        .ib-warn { background:var(--bg-fffbeb, #fffbeb); border:1.5px solid #f59e0b; color:var(--fg-92400e, #92400e); border-radius:8px; padding:.7rem .9rem; font-size:.82rem; line-height:1.5; margin-bottom:.85rem; }
        .ib-actions { display:flex; flex-wrap:wrap; gap:.5rem; }
        .ib-btn { background:var(--bg-f1f5f9, #f1f5f9); border:none; border-radius:6px; padding:.4rem .85rem; font-size:.8rem; font-weight:600; cursor:pointer; color:var(--fg-334155, #334155); }
        .ib-btn:hover { background:var(--bg-e2e8f0, #e2e8f0); }
        .ib-btn.primary { background:#2563eb; color:#fff; }
        .ib-btn.primary:hover { filter:brightness(1.05); }
        .ib-btn.danger { background:var(--bg-fef2f2, #fef2f2); color:var(--fg-b91c1c, #b91c1c); }
        .ib-btn.danger:hover { background:var(--bg-fee2e2, #fee2e2); }
        .ib-btn.sm { padding:.28rem .6rem; font-size:.74rem; }
        .ib-msg { font-size:.84rem; margin:.6rem 0 0; min-height:1em; line-height:1.5; color:var(--fg-166534, #166534); }
        .ib-msg.err { color:var(--fg-b91c1c, #b91c1c); }
        .ib-msg.plain { color:var(--fg-334155, #334155); }
        .ib-problems { margin:.4rem 0 0; padding-left:1.1rem; font-size:.82rem; color:var(--fg-b91c1c, #b91c1c); line-height:1.5; }
        .ib-problems code { font-size:.8rem; }
        .ib-scroll { overflow-x:auto; -webkit-overflow-scrolling:touch; }
        .ib-table { width:100%; border-collapse:collapse; font-size:.875rem; min-width:640px; }
        .ib-table th, .ib-table td { padding:.55rem .6rem; border-bottom:1px solid var(--bd-f1f5f9, #f1f5f9); text-align:left; vertical-align:top; }
        .ib-table th { font-size:.7rem; text-transform:uppercase; letter-spacing:.05em; color:var(--fg-64748b, #64748b); font-weight:700; white-space:nowrap; }
        .ib-table td { white-space:normal; }
        .ib-table td.ib-note { min-width:7.5rem; max-width:22rem; overflow-wrap:anywhere; }
        .ib-table td.ib-acts { white-space:nowrap; text-align:right; }
        .ib-table td.ib-addr { white-space:nowrap; }
        .ib-nw { white-space:nowrap; }
        .ib-table code { font-size:.84rem; }
        .ib-sub { display:block; font-size:.74rem; color:var(--fg-64748b, #64748b); }
        .ib-pill { display:inline-block; padding:.1rem .5rem; border-radius:999px; font-size:.72rem; font-weight:700; white-space:nowrap; }
        .ib-pill.on  { background:var(--bg-dcfce7, #dcfce7); color:var(--fg-166534, #166534); }
        .ib-pill.off { background:var(--bg-f1f5f9, #f1f5f9); color:var(--fg-475569, #475569); }
        .ib-empty { color:var(--fg-64748b, #64748b); font-size:.9rem; margin:0; }
        .ib-fw { border:1.5px solid; border-radius:10px; padding:.8rem 1rem; margin-bottom:1.25rem; font-size:.88rem; line-height:1.5; }
        .ib-fw.ok   { background:var(--bg-f0fdf4, #f0fdf4); border-color:var(--bd-86efac, #86efac); color:var(--fg-166534, #166534); }
        .ib-fw.info { background:var(--bg-eff6ff, #eff6ff); border-color:var(--bd-bfdbfe, #bfdbfe); color:var(--fg-1e40af, #1e40af); }
        .ib-fw.warn { background:var(--bg-fffbeb, #fffbeb); border-color:#f59e0b; color:var(--fg-92400e, #92400e); }
        .ib-extra { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:.82rem; line-height:1.7; background:var(--bg-f8fafc, #f8fafc); border:1.5px solid var(--bd-e2e8f0, #e2e8f0); border-radius:8px; padding:.6rem .75rem; margin:0 0 .75rem; white-space:pre-wrap; overflow-wrap:anywhere; color:var(--fg-1e293b, #1e293b); }
        .ib-list { margin:0; padding-left:1.1rem; font-size:.84rem; color:var(--fg-475569, #475569); line-height:1.55; }
        .ib-list li + li { margin-top:.35rem; }
        .ib-row { display:flex; gap:.5rem; }
        .ib-row input { flex:1; min-width:0; }
    </style>
</head>
<body>

<?php $nav_active = 'site-settings'; $nav_user = $current; require __DIR__ . '/_nav.php'; ?>

<div role="main" class="dash-wrap">
    <?php $admin_tab = 'bans'; require __DIR__ . '/_admin_tabs.php'; ?>
    <h1 style="font-size:1.5rem;font-weight:700;margin:0 0 .35rem">Banned Addresses</h1>
    <p class="ib-help">
        An address on this list is turned away by the site at once: every page, the API and the
        Claude connector answer "Access denied" before anything else runs. Use it for a bot that
        keeps coming back from the same place. A ban is one address, or a range written the way a
        network is: <code>198.51.100.0/24</code> covers 198.51.100.0 to 198.51.100.255.
    </p>

    <div id="ibFw" hidden></div>

    <div class="ib-grid">
        <div class="ib-card">
            <h2 id="ibHeading">Ban an address</h2>
            <form id="ibForm" data-act-submit="ibSaveSubmit" autocomplete="off">
                <input type="hidden" id="ibId" value="">
                <div class="ib-field" id="ibAddrField">
                    <label for="ibAddresses">Addresses or ranges</label>
                    <textarea id="ibAddresses" rows="4" spellcheck="false" autocapitalize="off"
                              placeholder="203.0.113.7&#10;198.51.100.0/24"><?= $h($prefill) ?></textarea>
                    <p class="hint">One or several, separated by spaces, commas or new lines, so a list copied from
                        somewhere else pastes straight in. The widest range that can be banned is /16
                        (65,536 addresses). Your own address (<span class="ib-mono"><?= $h($my_ip) ?></span>) and this
                        server's own networks are always refused.</p>
                </div>
                <div class="ib-field" id="ibEditField" hidden>
                    <span class="ib-label">Editing</span>
                    <code id="ibEditAddr"></code>
                    <p class="hint">The address itself cannot be changed. To ban a different one, lift this ban and add the other.</p>
                </div>
                <div class="ib-field" id="ibWidenField">
                    <label class="ib-check" for="ibWiden">
                        <input type="checkbox" id="ibWiden">
                        <span>Ban the whole /24 around a single address</span>
                    </label>
                    <p class="hint">Turns 203.0.113.7 into 203.0.113.0/24, the 256 addresses around it, for a bot that
                        hops between neighbours. A range you typed yourself is left as typed.</p>
                </div>
                <div class="ib-field">
                    <label for="ibNote">Note <span style="font-weight:400;color:var(--fg-64748b, #64748b)">(optional)</span></label>
                    <input type="text" id="ibNote" maxlength="<?= (int)IP_BAN_NOTE_MAX ?>" placeholder="e.g. sign-up bot, December">
                </div>
                <div class="ib-field">
                    <label for="ibExpiry">Lasts</label>
                    <select id="ibExpiry"></select>
                </div>
                <div class="ib-warn" id="ibWarn">
                    A ban shuts out everyone at that address, not only the bot, and a range can hold real
                    people who use the same provider. Where the server's firewall follows this list, the
                    ban also cuts the other way: this server can no longer reach those addresses, so mail,
                    texts and certificate renewals headed there would fail. Ban hosting ranges, not mail or
                    phone providers.
                </div>
                <div class="ib-actions">
                    <button type="submit" class="ib-btn primary" id="ibSaveBtn">Ban</button>
                    <button type="button" class="ib-btn" id="ibCancelBtn" data-act="ibReset" hidden>Cancel</button>
                </div>
                <p class="ib-msg" id="ibMsg" role="status"></p>
                <ul class="ib-problems" id="ibProblems" hidden></ul>
            </form>
        </div>

        <div class="ib-card">
            <h2>Is this address banned?</h2>
            <form data-act-submit="ibCheckSubmit" autocomplete="off">
                <div class="ib-field">
                    <label for="ibCheckAddr">Address</label>
                    <div class="ib-row">
                        <input type="text" id="ibCheckAddr" class="ib-mono" spellcheck="false" autocapitalize="off" placeholder="203.0.113.7">
                        <button type="submit" class="ib-btn" id="ibCheckBtn">Check</button>
                    </div>
                </div>
                <p class="ib-msg plain" id="ibCheckMsg" role="status" style="margin-top:0"><?= $h($prefill_note) ?></p>
            </form>
            <h2 style="margin-top:1.1rem">What a ban covers</h2>
            <ul class="ib-list">
                <li>Pages, sign-up and sign-in, invite and RSVP links, the API and the Claude connector are all refused.</li>
                <li>Pictures and other plain files are still served by the site itself. On a server running the
                    firewall helper, the firewall drops those too.</li>
                <li>A ban takes hold on the next request. Lifting one is just as quick.</li>
                <li>Locked yourself out? Add <code>define('IP_BANS_DISABLED', true);</code> to
                    <code>config/config.php</code>, fix the list, then take the line out.</li>
            </ul>
        </div>
    </div>

    <div class="ib-card">
        <h2>On the list <span id="ibCount" style="font-weight:400;color:var(--fg-64748b, #64748b)"></span></h2>
        <div id="ibList"></div>
    </div>

    <div class="ib-card" id="ibExtraCard" hidden>
        <h2>In the firewall, not on this list</h2>
        <p class="ib-help" id="ibExtraHelp" style="margin-bottom:.75rem"></p>
        <div class="ib-extra" id="ibExtra"></div>
        <button type="button" class="ib-btn" data-act="ibUseExtra">Copy into the form</button>
    </div>
</div>

<?php require __DIR__ . '/_footer.php'; ?>

<script nonce="<?= csp_nonce() ?>">
const IB_CSRF = <?= js_json($token) ?>;
let   IB      = <?= js_json($payload) ?>;

function ibEsc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
function ibEl(id) { return document.getElementById(id); }
// "Dec 11, 2026 3:08 AM" as markup that only ever breaks between the date and
// the time, so a narrow column stacks them instead of splitting either.
function ibWhen(s) {
    const m = /^(.+\d{4}) (\d{1,2}:\d{2} [AP]M)$/.exec(String(s || ''));
    return m ? `<span class="ib-nw">${ibEsc(m[1])}</span> <span class="ib-nw">${ibEsc(m[2])}</span>` : ibEsc(s);
}

// ── Drawing ──────────────────────────────────────────────────────────────────
function ibRender() {
    const fw = IB.firewall, fwBox = ibEl('ibFw');
    if (fw) {
        fwBox.className = 'ib-fw ' + (fw.tone === 'ok' ? 'ok' : fw.tone === 'warn' ? 'warn' : 'info');
        fwBox.textContent = fw.text;
        fwBox.hidden = false;
    } else {
        fwBox.hidden = true;
    }

    const bans = IB.bans || [];
    ibEl('ibCount').textContent = bans.length ? '(' + bans.length + ' of ' + IB.max + ')' : '';
    const box = ibEl('ibList');
    if (!bans.length) {
        box.innerHTML = '<p class="ib-empty">Nothing is banned. Add an address above, or use the Ban link beside an address on the Logs tab.</p>';
    } else {
        const where = b => {
            if (b.fw === 'on')  return '<span class="ib-pill on">Site and firewall</span>';
            if (b.fw === 'off') return '<span class="ib-pill off">Site</span><span class="ib-sub">not in the firewall yet</span>';
            if (b.fw === 'na')  return '<span class="ib-pill off">Site</span><span class="ib-sub">the firewall helper skips IPv6</span>';
            return '<span class="ib-pill off">Site</span>';
        };
        box.innerHTML = '<div class="ib-scroll"><table class="ib-table"><thead><tr>'
            + '<th>Address</th><th>Note</th><th>Added</th><th>Lasts until</th><th>Turned away</th><th>In force</th><th></th>'
            + '</tr></thead><tbody>' + bans.map(b => `<tr>
                <td class="ib-addr"><code>${ibEsc(b.show)}</code></td>
                <td class="ib-note">${ibEsc(b.note)}</td>
                <td>${ibWhen(b.added)}${b.by ? `<span class="ib-sub">by ${ibEsc(b.by)}</span>` : ''}</td>
                <td>${b.expires ? ibWhen(b.expires) : '<span class="ib-nw">Lifted by hand</span>'}</td>
                <td>${Number(b.hits).toLocaleString()}${b.last_hit ? `<span class="ib-sub">last ${ibWhen(b.last_hit)}</span>` : ''}</td>
                <td>${where(b)}</td>
                <td class="ib-acts">
                    <button type="button" class="ib-btn sm" data-act="ibEdit" data-a1="${Number(b.id)}">Edit</button>
                    <button type="button" class="ib-btn sm danger" data-act="ibLift" data-a1="${Number(b.id)}">Lift</button>
                </td>
            </tr>`).join('') + '</tbody></table></div>';
    }

    const extra = (fw && fw.extra) || [];
    const card = ibEl('ibExtraCard');
    if (extra.length || (fw && fw.other)) {
        let help = '';
        if (extra.length) {
            help = (extra.length === 1 ? 'One address is' : extra.length + ' addresses are')
                + ' banned in the server\'s firewall but not here'
                + (fw.observe ? '. Copy them into the form and ban them, so this list becomes the whole record before the firewall helper is switched to enforce.'
                              : '. The firewall helper lifts these the next time it runs, because this list is the record. To keep them, copy them into the form and ban them.');
        }
        if (fw.other) {
            help += (help ? ' ' : '') + (fw.other === 1 ? 'One more firewall entry is' : fw.other + ' more firewall entries are')
                + ' of a kind the helper leaves alone (IPv6, or wider than /16).';
        }
        ibEl('ibExtraHelp').textContent = help;
        ibEl('ibExtra').textContent = extra.join('\n');
        ibEl('ibExtra').hidden = !extra.length;
        card.querySelector('button').hidden = !extra.length;
        card.hidden = false;
    } else {
        card.hidden = true;
    }
}

function ibMsg(text, kind) {
    const m = ibEl('ibMsg');
    m.textContent = text || '';
    m.className = 'ib-msg' + (kind === 'err' ? ' err' : '');
}

function ibProblems(list) {
    const ul = ibEl('ibProblems');
    if (!list || !list.length) { ul.hidden = true; ul.innerHTML = ''; return; }
    ul.innerHTML = list.map(p => `<li><code>${ibEsc(p[0])}</code> ${ibEsc(p[1])}</li>`).join('');
    ul.hidden = false;
}

// The "Lasts" choices. Editing adds "leave as it is" on top, and the day
// counts then run from the moment of saving, which the labels say.
function ibExpiryOptions(editing, current) {
    const sel = ibEl('ibExpiry');
    const opts = [];
    if (editing) opts.push(['keep', 'As it is (' + (current ? 'until ' + current : 'lifted by hand') + ')']);
    opts.push(['never', 'Until I lift it'],
              ['1',  editing ? '1 day from now'   : '1 day'],
              ['7',  editing ? '7 days from now'  : '7 days'],
              ['30', editing ? '30 days from now' : '30 days']);
    sel.innerHTML = opts.map(o => `<option value="${o[0]}">${ibEsc(o[1])}</option>`).join('');
    sel.value = editing ? 'keep' : 'never';
}

// ── Talking to the server ────────────────────────────────────────────────────
// A change needs the admin's own password once every 10 minutes. The server
// says so with {reauth:true}; ask, and send the same request again with it.
async function ibPost(fields) {
    for (let tries = 0; tries < 4; tries++) {
        const data = new URLSearchParams();
        data.set('csrf_token', IB_CSRF);
        for (const k in fields) data.set(k, fields[k]);
        let r;
        try {
            const res = await fetch('/admin_bans_dl.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: data.toString(),
                credentials: 'same-origin'
            });
            r = await res.json();
        } catch (e) {
            return { ok: false, error: 'The server did not answer as expected. Reload the page and try again.' };
        }
        if (!r || !r.reauth) return r || { ok: false, error: 'The server did not answer as expected.' };
        if (r.error) await pkAlert(ibEsc(r.error));
        const pw = await pkPrompt('Enter your own password to change the ban list. It is not asked again for 10 minutes.',
                                  { title: 'Confirm it is you', okLabel: 'Confirm', inputType: 'password' });
        if (pw === null || pw === undefined || pw === '') return { ok: false, cancelled: true };
        fields = Object.assign({}, fields, { admin_password: pw });
    }
    return { ok: false, error: 'That password was not accepted. Nothing was changed.' };
}

function ibTake(r) {
    if (r && Array.isArray(r.bans)) { IB = { bans: r.bans, firewall: r.firewall || null, max: r.max || IB.max }; ibRender(); }
}

// ── Add and edit ─────────────────────────────────────────────────────────────
async function ibSave() {
    const id = ibEl('ibId').value;
    const fields = id
        ? { action: 'update', id: id, note: ibEl('ibNote').value, expiry: ibEl('ibExpiry').value }
        : { action: 'add', addresses: ibEl('ibAddresses').value, note: ibEl('ibNote').value,
            expiry: ibEl('ibExpiry').value, widen: ibEl('ibWiden').checked ? 1 : '' };
    if (!id && !fields.addresses.trim()) { ibMsg('Enter at least one address or range.', 'err'); ibProblems(null); return; }
    ibMsg(''); ibProblems(null);
    let r = await ibPost(fields);
    if (r.cancelled) return;
    if (!r.ok && r.confirm) {
        const go = await pkConfirm(ibEsc(r.confirm) + ' Ban anyway?', { title: 'People use this address', okLabel: 'Ban anyway', danger: true });
        if (!go) return;
        r = await ibPost(Object.assign({}, fields, { confirmed: 1 }));
        if (r.cancelled) return;
    }
    ibTake(r);
    if (!r.ok) { ibMsg(r.error || 'That did not work.', 'err'); ibProblems(r.problems); return; }
    ibReset();
    ibMsg(r.msg || 'Saved.');
    pkAnnounce(r.msg || 'Saved');
}
function ibSaveSubmit() { pkBusy(ibEl('ibSaveBtn'), ibSave()); return false; }

function ibEdit(id) {
    const b = (IB.bans || []).find(x => Number(x.id) === Number(id));
    if (!b) return;
    ibEl('ibId').value = b.id;
    ibEl('ibEditAddr').textContent = b.show;
    ibEl('ibNote').value = b.note || '';
    ibExpiryOptions(true, b.expires);
    ibEl('ibAddrField').hidden = true;
    ibEl('ibWidenField').hidden = true;
    ibEl('ibWarn').hidden = true;
    ibEl('ibEditField').hidden = false;
    ibEl('ibCancelBtn').hidden = false;
    ibEl('ibHeading').textContent = 'Edit a ban';
    ibEl('ibSaveBtn').textContent = 'Save';
    ibMsg(''); ibProblems(null);
    ibEl('ibHeading').scrollIntoView({ block: 'nearest' });
    ibEl('ibNote').focus();
}

function ibReset() {
    ibEl('ibId').value = '';
    ibEl('ibAddresses').value = '';
    ibEl('ibNote').value = '';
    ibEl('ibWiden').checked = false;
    ibExpiryOptions(false, '');
    ibEl('ibAddrField').hidden = false;
    ibEl('ibWidenField').hidden = false;
    ibEl('ibWarn').hidden = false;
    ibEl('ibEditField').hidden = true;
    ibEl('ibCancelBtn').hidden = true;
    ibEl('ibHeading').textContent = 'Ban an address';
    ibEl('ibSaveBtn').textContent = 'Ban';
    ibMsg(''); ibProblems(null);
}

async function ibLift(id) {
    const b = (IB.bans || []).find(x => Number(x.id) === Number(id));
    if (!b) return;
    const go = await pkConfirm('Lift the ban on <strong>' + ibEsc(b.show) + '</strong>? It can reach the site again at once.',
                               { title: 'Lift this ban', okLabel: 'Lift ban', danger: true });
    if (!go) return;
    const r = await ibPost({ action: 'delete', id: b.id });
    if (r.cancelled) return;
    ibTake(r);
    if (String(ibEl('ibId').value) === String(b.id)) ibReset();
    if (!r.ok) { ibMsg(r.error || 'That did not work.', 'err'); return; }
    ibMsg(r.msg || 'Lifted.');
    pkAnnounce(r.msg || 'Lifted');
}

// ── Is this address banned? ──────────────────────────────────────────────────
async function ibCheck() {
    const m = ibEl('ibCheckMsg');
    const v = ibEl('ibCheckAddr').value.trim();
    if (!v) { m.textContent = 'Enter an address.'; m.className = 'ib-msg err'; return; }
    const r = await ibPost({ action: 'check', address: v });
    ibTake(r);
    m.textContent = r.ok ? (r.msg || '') : (r.error || 'That did not work.');
    m.className = 'ib-msg ' + (r.ok ? 'plain' : 'err');
    pkAnnounce(m.textContent);
}
function ibCheckSubmit() { pkBusy(ibEl('ibCheckBtn'), ibCheck()); return false; }

// The firewall's own entries, into the form, for the admin to look over and ban.
function ibUseExtra() {
    const extra = (IB.firewall && IB.firewall.extra) || [];
    if (!extra.length) return;
    ibReset();
    ibEl('ibAddresses').value = extra.join('\n');
    ibEl('ibNote').value = 'from the firewall list';
    ibEl('ibHeading').scrollIntoView({ block: 'nearest' });
    ibEl('ibAddresses').focus();
}

ibExpiryOptions(false, '');
ibRender();
</script>
</body>
</html>
