/*
 * Reactions on posts and their replies, and Mute replies (issue 199).
 * Markup from _post_social.php: .pr-bar[data-pr-kind][data-pr-id] holds the
 * chips (data-pr="chip") and the add button (data-pr="add"); one shared
 * picker #prPick (printed by _footer.php) opens under the button pressed.
 * Answers come from post_social_dl.php. Also opens the replies of a post
 * when the address points at one (#cmt-<id>, the link in a reply notice).
 */
(function () {
    'use strict';
    var pick = null, openBtn = null;

    function picker() { return pick || (pick = document.getElementById('prPick')); }

    function say(msg) {
        if (window.pkAlert) window.pkAlert(msg);
        else if (window.pkAnnounce) window.pkAnnounce(msg);
    }

    function post(data) {
        var p = picker();
        var fd = new FormData();
        fd.append('csrf_token', p ? p.getAttribute('data-csrf') : '');
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        return fetch('/post_social_dl.php', {
            method: 'POST', body: fd, credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (r) {
            return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Reload the page and try again.' }; });
        }).catch(function () { return { ok: false, error: 'Could not reach the site. Check your connection and try again.' }; });
    }

    function esc(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function redraw(bar, groups) {
        bar.querySelectorAll('.pr-chip').forEach(function (c) { c.remove(); });
        var add = bar.querySelector('[data-pr="add"]');
        groups.forEach(function (g) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'pr-chip' + (g.mine ? ' mine' : '');
            b.setAttribute('data-pr', 'chip');
            b.setAttribute('data-e', g.e);
            b.setAttribute('aria-pressed', g.mine ? 'true' : 'false');
            b.setAttribute('aria-label', g.e + ' ' + g.n + ': ' + g.label);
            b.title = g.label;
            b.innerHTML = esc(g.e) + '<span class="pr-n">' + (g.n | 0) + '</span>';
            bar.insertBefore(b, add);
        });
    }

    function react(bar, emoji) {
        if (bar.getAttribute('aria-busy') === 'true') return;
        bar.setAttribute('aria-busy', 'true');
        post({ action: 'react', kind: bar.getAttribute('data-pr-kind'), id: bar.getAttribute('data-pr-id'), emoji: emoji })
            .then(function (j) {
                bar.removeAttribute('aria-busy');
                if (!j.ok) { say(j.error || 'Could not save that.'); return; }
                redraw(bar, j.groups || []);
                if (window.pkAnnounce) window.pkAnnounce(j.what === 'removed' ? 'Reaction removed' : 'Reacted ' + emoji);
            });
    }

    function closePick(refocus) {
        var p = picker();
        if (!p || p.hidden) return;
        p.hidden = true;
        var more = p.querySelector('.pr-more'), mb = p.querySelector('.pr-more-btn');
        if (more) more.hidden = true;
        if (mb) mb.setAttribute('aria-expanded', 'false');
        if (openBtn) {
            openBtn.setAttribute('aria-expanded', 'false');
            if (refocus) openBtn.focus();
        }
        openBtn = null;
    }

    function place(btn) {
        var p = picker();
        var r = btn.getBoundingClientRect();
        var w = p.offsetWidth, vw = document.documentElement.clientWidth;
        var left = Math.max(8, Math.min(r.left + window.scrollX, window.scrollX + vw - w - 8));
        p.style.left = left + 'px';
        p.style.top = (r.bottom + window.scrollY + 6) + 'px';
    }

    function openPick(btn) {
        var p = picker();
        if (!p) return;
        if (openBtn === btn && !p.hidden) { closePick(true); return; }
        closePick(false);
        if (p.parentNode !== document.body) document.body.appendChild(p);
        p.hidden = false;
        openBtn = btn;
        btn.setAttribute('aria-expanded', 'true');
        place(btn);
        var first = p.querySelector('.pr-pick-e');
        if (first) first.focus();
    }

    document.addEventListener('click', function (e) {
        var t = e.target.closest('[data-pr], .pr-pick-e, .pr-more-btn');
        var p = picker();
        if (!t) {
            if (p && !p.hidden && !p.contains(e.target)) closePick(false);
            return;
        }
        if (t.classList.contains('pr-more-btn')) {
            var more = p.querySelector('.pr-more');
            more.hidden = !more.hidden;
            t.setAttribute('aria-expanded', more.hidden ? 'false' : 'true');
            if (openBtn) place(openBtn);
            if (!more.hidden) { var f = more.querySelector('.pr-pick-e'); if (f) f.focus(); }
            return;
        }
        if (t.classList.contains('pr-pick-e')) {
            var bar = openBtn && openBtn.closest('.pr-bar');
            var emoji = t.getAttribute('data-e');
            closePick(true);
            if (bar) react(bar, emoji);
            return;
        }
        var kind = t.getAttribute('data-pr');
        if (kind === 'add') { e.preventDefault(); openPick(t); return; }
        if (kind === 'chip') { react(t.closest('.pr-bar'), t.getAttribute('data-e')); return; }
        if (kind === 'mute') {
            var box = t.closest('.pr-mute');
            var on = t.getAttribute('data-on') === '1';
            t.disabled = true;
            post({ action: 'mute', post_id: box.getAttribute('data-pr-post'), on: on ? '1' : '0' }).then(function (j) {
                t.disabled = false;
                if (!j.ok) { say(j.error || 'Could not save that.'); return; }
                var muted = j.muted === 1;
                box.querySelector('.pr-mute-txt').textContent = muted
                    ? 'You are not told about new replies to this post.'
                    : 'You are told about new replies to this post.';
                t.setAttribute('data-on', muted ? '0' : '1');
                t.setAttribute('aria-pressed', muted ? 'true' : 'false');
                t.innerHTML = muted ? '&#128276; Unmute replies' : '&#128277; Mute replies';
                if (window.pkAnnounce) window.pkAnnounce(muted ? 'Replies muted' : 'Replies unmuted');
            });
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && picker() && !picker().hidden) { e.preventDefault(); closePick(true); }
    });
    window.addEventListener('resize', function () { if (openBtn) place(openBtn); });

    // A reply notice links to #cmt-<id>: open that post's replies and show it.
    function openFromHash() {
        var m = /^#cmt-(\d+)$/.exec(location.hash || '');
        if (!m) return;
        var c = document.getElementById('cmt-' + m[1]);
        if (!c) return;
        var body = c.closest('.comments-body');
        if (body && body.style.display === 'none') {
            var sec = body.closest('.comments-section');
            var pid = sec && sec.id ? sec.id.replace('csec-', '') : '';
            if (pid && typeof window.toggleComments === 'function') window.toggleComments(pid);
            else body.style.display = '';
        }
        c.classList.add('pr-flash');
        c.scrollIntoView({ block: 'center' });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', openFromHash);
    else openFromHash();
    window.addEventListener('hashchange', openFromHash);
})();
