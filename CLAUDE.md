# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Running the App

```bash
# Start (recommended)
docker compose up -d --build

# Update after git pull
docker compose down && docker compose up -d --build
```

First-time setup: copy `config/config.example.php` to `config/config.php`. The database schema is auto-created on first request. Default login: `admin@localhost` / `admin`.

There are no tests and no build step — this is a runtime PHP application.

## Stack

- **Backend**: PHP 8.x + Apache (mod_rewrite)
- **Database**: SQLite via PDO — file path from `DB_PATH` in `config/config.php`
- **Frontend**: Server-rendered HTML, vanilla JS, single stylesheet (`www/style.css`)
- **Email**: PHPMailer (downloaded at container start by `docker-entrypoint.sh`)
- **Rich text**: Jodit + Quill editors (also downloaded at container start)
- **SMS**: Twilio, Plivo, Telnyx, or Vonage (configured via admin UI)

## Architecture

**Monolithic server-rendered PHP.** Each feature is a `.php` page with a corresponding `_dl.php` data endpoint that handles AJAX POST requests and returns JSON.

| File pattern | Purpose |
|---|---|
| `www/*.php` | Full-page HTML views |
| `www/*_dl.php` | AJAX data endpoints (POST → JSON) |
| `www/db.php` | SQLite schema, migrations, and all DB helpers |
| `www/auth.php` | Session management, `require_login()`, security headers |
| `www/mail.php` | PHPMailer wrapper |
| `www/sms.php` | SMS provider abstraction |
| `www/upload.php` | File upload handler; stores files under `uploads/` |
| `www/_nav.php` | Shared navigation partial (included in page views) |
| `www/_footer.php` | Shared footer partial |
| `www/cron.php` | Scheduled tasks (called by cron/container timer) |
| `config/config.php` | Only required config: `DB_PATH` (gitignored) |

**Key DB helpers** (all in `db.php`):
```php
get_db()                  // Singleton PDO instance
get_setting($key)         // Read from site_settings table
set_setting($key, $val)   // Write to site_settings table
db_log_activity(...)      // Audit log
db_init()                 // Auto-creates schema + runs migrations on first call
sanitize_html($html)      // Strip disallowed tags before storing rich text
normalize_phone($phone)   // Normalize to E.164 format
build_event_by_date(...)  // Expand recurring events into date-keyed array
```

**Auth helpers** (in `auth.php`):
```php
require_login()           // Redirects to /login.php if unauthenticated
current_user()            // Returns user row array or null
$user['role']             // 'admin' or 'user'
```

## Database Migrations

Schema and migrations live entirely in `db_init()` inside `www/db.php`. New columns are added with `try/catch` around `ALTER TABLE` so they are safe to run against existing databases. No external migration tool is used.

## Reads before writes (SQLite)

A statement read with one `fetch()` / `fetchColumn()` and still held in a variable keeps a read open on the connection. While it is open, this request's next write is refused **at once** with `database is locked` if any other request is saving at that instant or has saved since. `busy_timeout` does not wait for it. Until v1.49.2 this failed about 1 in 100 refreshes of the check-in console on live.

- **Finish the read before a write or a network send**: `$stmt->closeCursor()` after the single `fetch()`, or `fetchAll()`, or a chained `$db->query(...)->fetchColumn()`, or a function whose statement dies on return.
- **A transaction starts with `$db->exec('BEGIN IMMEDIATE')`**, never `beginTransaction()`. The plain one is deferred, so its write is the same refused upgrade. `$db->commit()` and `$db->inTransaction()` both work after the raw `BEGIN`.
- **A row in an append-only log table** (`activity_log`, `poker_session_log`, `sms_log`) goes through `db_append()` in `db.php`, which saves it on a second connection when this one cannot write and notes that in the error log. Never wrap a log insert in a silent `catch`.
- **A polled endpoint writes nothing when nothing changed.** `sync_invitees()` works out the difference first and returns; it runs on every 10-second refresh from every open screen.
- **A fetch inside an expression uses `db_one($stmt)` / `db_val($stmt)`** (`db.php`): one row or one value, read finished. `if (!db_one($chk)) { ... }`, `'player' => db_one($p)`. In an `&&` or `||`, take the value on its own line first: a statement that was executed and then skipped by the short-circuit is still an open read.
- **A query that has been run and not yet read is an open read too** (PDO steps to the first row inside `execute()`). Read it on the next line, not later inside the array a page answers with: the console's refresh ran its ticket queries early, and the level rollover saved in between was refused.
- **A read counts for as long as its variable lives, including in a caller.** `gn_legacy_bridge()` runs a console script while it is itself still on the stack, and a page's own variables are alive while its shutdown functions run. Close the read where it is made; do not rely on scope.
- **A loop over rows walks `fetchAll()`, never the statement.** `foreach ($stmt as $r)` and `foreach ($db->query(...) as $r)` keep the read open for as long as the body runs, and a `break` leaves it open afterwards.
- **No file under `www/` holds an open read (v1.49.3), and every transaction starts with `BEGIN IMMEDIATE`.** `closeCursor()` after every single `fetch()`, `db_one()` / `db_val()` inside expressions, loops over `fetchAll()`, no `beginTransaction()` anywhere. Keep it that way in new code: the rule is cheaper to follow everywhere than to work out which read happens to sit in front of a save. The sender, `dispatch_queued_notification()`, is where a slip costs most: it saves its "sent" marker after a send that takes seconds, and when that save is refused the drain puts the row back and the next run sends the message again.
- **Checking it** (all in `~/qa-headless`, none in the repo). `track_reads/static.sh` reads the source: unclosed single-row reads, loops on a live cursor, deferred transactions, a read behind `&&` or `||`. `track_reads/on.sh` puts a detector into dev's copy of `db.php` (`off.sh` takes it out) that logs every save made while a read is open, with the file and line of both; run the suites and read it with `track_reads/report.py --pairs`. It found 93 such places on 47 pages in 1.49.2 that reading the code had called "mostly harmless". The load suites are `db_lock_check.js`, `console_lock_check.js`, `remember_race_check.js` and `notify_lock_check.js`; `close_reads2.py`, `late_fetch.py` and `cursor_loops.py` list (and the first one closes) what a file still holds.

## Seating, groups and waves

An event with a seat limit seats by `events.seat_mode`: `list` (the top of the guest list holds the seats; the default) or `first_yes` (everyone is invited, a Yes takes a seat, a later Yes waits in the order it came). A guest row's `approval_status` is `approved`, `pending`, `denied`, `waitlisted` or `held`. **Held** means the guest is in a wave of invitations (`event_invites.invite_wave`, timers in `event_invite_waves`) that has not gone out: they are sent nothing, see nothing they could not see anyway, and are on no list, chat or roster.

- **An answer is written only by `event_rsvp_record()`** (`db.php`). It sets `rsvp` and `responded_at`, decides seat or waiting list, moves the list up and tells whoever got the seat, in one `BEGIN IMMEDIATE`. Never `UPDATE event_invites SET rsvp` anywhere else: that is how the console's No used to leave the waiting list where it was. A seat by hand is `event_give_seat()`.
- **A guest's status is the server's.** The editor posts the order of the list, who is on it and each row's wave; `_event_save.php` keeps the status every row already has. Do not post a status from a page, and do not rebuild one from a row's position outside the list-order cut.
- **A held guest is not `approved`**, so code that asks for approved guests leaves them out without thinking about it. Code that asks for "anyone on the list", or tests `<> 'denied'`, must exclude `held` itself. Anything sent goes through `queue_event_notification()`, which refuses a held guest (and the sender checks again); only the types in `HOST_NOTICE_TYPES` (`_notifications.php`) pass. Who may be held is one rule, `event_holdable_invites()`: nobody who has been told, has answered, joined by themselves or runs the event.
- **Waves need `first_yes`.** Holding the first guest switches the event through `event_seating_apply_first_yes()`, and the event cannot return to `list` while anyone is held. `event_waves_out()` says which waves a guest can be put in without being held.
- **Groups** (`people_groups`, `svc/groups.php`) belong to one host (their contacts) or one league (its members; owner and managers only). Every read and write goes through `gn_group_guard()`. A group's name is never shown to a guest, and adding a group to an event copies its people at that moment.
- **Checking it.** `~/qa-headless/seating/`: `seat_mode_check.js`, `groups_check.js`, `waves_check.js`, `seating_api_check.js`, `held_unit.body.php` (through `unit_run.js`), and `parity.js`, which plays the same guest-list states through the last release and the working copy and lists every difference. They run in their own throwaway copy of the site (`lib.js`), never on dev.

## Security Conventions

- All forms use `csrf_token()` / `csrf_verify()` — always include CSRF tokens in new forms
- All DB queries use PDO prepared statements — never interpolate user input into SQL
- Security headers (CSP, X-Frame-Options, etc.) are set in `auth.php` and applied globally
- RSVP tokens allow one-click RSVP without login (stored in `event_invites.rsvp_token`)
- **Authorization resolves through ids, never display strings.** Event authority comes from `event_invites.user_id` via `can_manage_event()` / `event_visibility_sql()`. A row with a NULL `user_id` is an invitee with no account and confers nothing. Never reintroduce a `LOWER(users.username) = LOWER(event_invites.username)` join: a username is user-chosen, so matching on it lets someone aim their account at another person's invite.
- **Escaping into an HTML attribute depends on whether the attribute holds data or code.** Since the handler conversion every attribute holds **data**, so PHP uses `htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE)` or a cast like `(int)$id`; JS in `timer_classic.php` uses `escAttr()`. **Do not reach for `json_encode()`** — it was correct only while attributes carried JS source (`onclick="fn(<?= ... ?>)"`), and none remain. `pk-dispatch.js` passes a `data-a*` value through as a **string** with no parse, so a JSON-encoded object arrives as text: that is why every calendar chip navigated to `/event.php?id=undefined` until v0.2083. Pass the scalars the handler needs. `ENT_QUOTES` must always be paired with `ENT_SUBSTITUTE`, or one invalid UTF-8 byte makes `htmlspecialchars()` return `''` and the attribute silently vanishes. Note `escHtml()` covers `<`, `>` and `&` but **not quotes**, so it is not safe for attribute context; never `addslashes(htmlspecialchars(...))` (the entity encoding leaves no raw quote, so `addslashes` is a no-op and the browser decodes it back before compiling the handler).
- **Six pre-push sweeps** (PHP parse errors, parse errors in PHP-*generated* JavaScript, affected browser suites, the double-dispatch sweep, known-bad escaping, and the declarative-markup check). See `SECURITY.md` for the commands and why each exists. Run them before any push touching more than one PHP file, and again against production after a deploy. The double-dispatch sweep needs an admin session or it silently skips every admin page. `php -l` cannot see the generated-JS class of break: one `SyntaxError` discards the whole `<script>` block and every function in it, so the page renders and nothing works.
- **An asset that gains behaviour gets a cache-buster in the same change.** Every local `.js`/`.css` tag carries `?v=<?= APP_VERSION . '.' . filemtime(...) ?>`. Without it a stale cached copy is not merely out of date, it is a broken feature: markup emitting `data-*` attributes an old script has never seen leaves the control silently dead. Cost this the whole nav in v0.2073 (fixed v0.2074) and the stylesheet in v0.2062.

**CSP is closed as of v0.2079:** `script-src-attr 'none'` plus a per-request nonce on `script-src`/`script-src-elem`, after all 401 inline `on*` handlers were converted to `data-act*` markup. An inline handler added now will simply not fire. Follow the conversion pattern in `SECURITY.md` for any new control.

## UI Conventions

### Segmented control + slide — the preferred switcher

**When a user picks between sibling views, panes or filters, use the segmented control with the sliding thumb, and slide the new content in behind it.** This is the house style: prefer it over tab strips, underlined tabs, radio groups or plain button rows. It is in use on the check-in console's view strip, its player filter, and the Setup editor's tabs — new switchers should match rather than invent a fourth idiom.

Styles are in `www/style.css` and behaviour in `www/pk-seg.js`, which `_footer.php` loads on every page — so any page can use this, no per-page wiring:

| Piece | Where | What it does |
|---|---|---|
| `.pk-seg` + `.pk-seg-thumb` | `style.css` | the pill track and the accent-filled thumb |
| `.pk-seg.thumb-off` | `style.css` | hides the thumb when the selection lives outside the control |
| `positionSegThumb(segId, animate)` | `pk-seg.js` | measures the active button and moves the thumb. `animate: false` on a fresh render (nothing moved), `true` on a user click |
| `positionAllSegThumbs(animate)` | `pk-seg.js` | re-measures every `.pk-seg[id]` on the page; already wired to `resize` |
| `segTravelDirection(segId, attr, from, to)` | `pk-seg.js` | which way the thumb travelled, `1` right / `-1` left. Reads the **live** button order, so an absent segment doesn't break it |
| `slideViewIn(el, dir)` | `pk-seg.js` | slides the newly-shown content in from that side |

Markup contract:

```html
<div class="pk-seg" id="mySeg">
  <span class="pk-seg-thumb"></span>
  <button data-x="a" class="active">A</button>
  <button data-x="b">B</button>
</div>
```

`pk-seg.js` is loaded **without `defer`** on purpose: a page may put its own inline `<script>` after the footer (`checkin.php` does) and must see these already defined.

Note `_admin_tabs.php` is a different thing and should stay as it is — those tabs are links to separate *pages*, not an in-page switcher.

Timings are deliberate and shared: **thumb `.2s`**, **content `.32s`**, both `cubic-bezier(.4,0,.2,1)`. Don't introduce new durations for the same gesture.

Rules that keep it from breaking:

- **Content enters from the side the thumb travelled.** Never a fixed direction — that is what makes it read as movement rather than a flicker.
- **Re-measure the thumb whenever the strip's widths change**, not only when the selection changes: a segment being shown, hidden, enabled or disabled all move the buttons.
- **A hidden control measures zero.** `positionSegThumb()` bails when the element isn't rendered, so it never writes a zero-width thumb over a good position. Position *after* a control becomes visible, not before.
- **Don't replay the animation when the value didn't change** (a re-render or a click on the already-active segment).
- **Reduced motion is handled centrally** — `@media (prefers-reduced-motion: reduce)` sets `animation: none`, and `slideViewIn()` has a timeout fallback because `animationend` never fires in that case. Reuse the helper and you get this for free.

### Other UI conventions

- **Amber means warning, blue means information.** Warnings use `#fffbeb` / `#f59e0b` / `#92400e` (see `.pk-setup-cta`, the ticket-target warning, the seat-cutoff divider). A warning styled in blue reads as a tip and gets ignored.
- **Never `margin-left: auto` in a wrapping flex row.** It pins to the right end of whichever *line* the element lands on, so the element drifts between rows as the window resizes. Group the row's children instead so it breaks in one deliberate place.
- Full pages over modals for multi-step flows.
- **Keyboard and screen readers (v1.33.1).** Never write `outline:none` on a `:focus` rule without a visible replacement: `style.css` ends with a zero-specificity `:where(:focus-visible)` ring that any such rule silently defeats. A clickable thing is a `<button>` or an `<a href>`, never a `div`/`span`/`img` with `data-act`, and never `href="javascript:…"` (the CSP blocks it). An icon-only button gets an `aria-label`; `title` is not a name. Page modals built as `.modal-overlay > .modal` get dialog semantics, focus handling and Escape from `pk-modal.js` (footer) with no wiring; a modal that declares `role="dialog"` itself is left to manage its own. Toasts and "Saved" flashes call `pkAnnounce(msg)` so screen readers hear them.
- **Dark mode (v1.34.0): colours are tokens.** On any page that uses the site nav, never write a bare hex colour for text, a background or a border. Write the role token named after the light colour with that colour as its fallback: `color:var(--fg-64748b, #64748b)`, `background:var(--bg-fef2f2, #fef2f2)`, `border-color:var(--bd-e2e8f0, #e2e8f0)`, and if the token is new, add its dark value to both dark blocks near the top of `style.css`. A strong fill (a blue button with white text) stays a plain colour, the same in both modes. A page with its own look pins `<html lang="en" data-theme="light">`. Emails never use tokens (no CSS variables in mail clients). Check with `~/qa-headless/dark_surface_check.js` and `dark_contrast_check.js`.
- **Heavy libraries load on first use.** Jodit via `pkLoadJodit(js, css)` (`pk-dialogs.js`), hls.js via `tbLoadHls()` (`timer_display.js`). Don't add a `<script src>` for either to a page.
- All dialogs go through the `pk*` helpers in `pk-dialogs.js` — never native `alert`/`confirm`/`prompt`. Use `pkCopy()` for clipboard writes; `navigator.clipboard` is undefined outside a secure context and throws synchronously.

## Dates & Times

- All dates stored in UTC
- Displayed in the site-configured timezone via `date_default_timezone_set()` applied at page load
- Timezone is stored in `site_settings` and managed through the admin panel

## Deployment Notes

- Production server: see memory/reference for IP — SSH access via key auth
- `www/` is the web root; `config/` and `db/` must stay outside it
- The container connects to the `npm_default` Docker network for Nginx Proxy Manager
- `db/` and `uploads/` directories must be owned by `www-data`
- HTTP 500 on fresh deploy usually means wrong ownership on `db/`

## Dev → Git → Live Flow

There are two local clones of this repo:

| Path | Container | URL | Role |
|---|---|---|---|
| `/home/bryce/Claude/GameNight` (this repo) | `gamenight` | local | **Edit here.** Source of truth for git. |
| `/home/bryce/Claude/GameNight-dev` | `gamenight-dev` | http://localhost:8080 | **Test target.** Mirrors edits from GameNight before they ship. |

**Per-edit sync rule:** every time you Edit/Write a file under this repo, immediately mirror it to the same relative path in `/home/bryce/Claude/GameNight-dev/`. Mirror only the files you touched — do **not** bulk-rsync, because `GameNight-dev` legitimately differs in dev-only paths: `docker-compose.yml` (dev container name + port), `config/config.php` (gitignored local config), `db/` and `uploads/` (runtime state), and `vendor/` / `www/phpadmin/phpliteadmin.php` (downloaded by `docker-entrypoint.sh`). Never mirror those paths or anything under `.git/`.

If `GameNight` and `GameNight-dev` diverge on tracked source files, that almost always means one side hasn't pulled from origin — fix it with `git pull` rather than copying files around. The per-edit mirror is for **uncommitted** edits in transit, not for reconciling missed commits.

**Push gate:** do not `git push` to origin until the user has tested at http://localhost:8080 and explicitly confirmed. The full sequence is:

1. Edit in `GameNight` → mirror to `GameNight-dev` (same edit, same path).
2. If the dev container is down or the change is server-side (PHP), restart it: `cd /home/bryce/Claude/GameNight-dev && docker compose up -d --build`. For pure PHP/static edits the bind-mount picks them up live — no rebuild needed.
3. User verifies at http://localhost:8080.
4. On confirmation: `git add` + `git commit` + `git push` from `GameNight` — to the branch for feature/fix work, or straight to `main` for a small change (see **Branches & Pull Requests**).
5. Branch work: bump `www/version.php` + add the `CHANGELOG.md` entry as the final commit, then `gh pr merge --squash`. GitHub squashes using the PR title/body and deletes the branch.
6. Tag the release on `main` (see **Release Tags**) and push the tag.
7. Deploy to live: SSH to the production server and `git pull`; never scp from Windows (CRLF).

## Version

`APP_VERSION` in `www/version.php`, edited by hand, and **semantic since v1.0.0**. Semver against the people using the site, not against any API:

| Change | Number |
|---|---|
| Something new at the table, in the calendar or in the admin pages; a rule, a payout or a timing that behaves differently; a new setting | **minor** — 1.1.0 |
| A fix for something somebody could have hit; anything invisible from outside | **patch** — 1.0.1 |
| A feature removed, or changed so that what a host already knew is now wrong | **major** — 2.0.0 |

**Bump exactly once per release**, in the commit that ships it — never during in-dev iterations against `gamenight-dev`. The four-digit numbers up to `v0.2129` were a build counter and are history; do not add to them.

## Cutting a release

1. Rename `## [Unreleased]` in `CHANGELOG.md` to `## [vX.Y.Z] - YYYY-MM-DD` and open a fresh empty `## [Unreleased]` above it. Entries that landed in separate commits each add their own heading, so the section can hold two **Added** or two **Fixed**; merge them into one of each, in the file's order, without rewording.
2. Set `APP_VERSION` in `www/version.php` to the same number. Nothing else carries it — `WORKFLOW.md`'s "App version at time of writing" line is a note, updated when that file is edited anyway.
3. That rename and that bump are the **last commit** of the work, so the changelog and the number ride with the code. On a branch, it is the final commit before `gh pr merge --squash`.
4. Annotated tag on the squash commit on `main`, then push both:

```bash
git tag -a v1.1.0 <commit> -m "1.1.0: short summary of the release"
git push origin main v1.1.0
```

5. `gh release create v1.1.0 --title 1.1.0 --notes-file <file>` with that section's notes.
6. Deploy is a pull: `ssh root@gamenight.poker`, `git pull` in the app directory, and `docker compose down && up -d --build` only when the change needs a rebuild. The number shows in the footer of every page, read from `www/version.php`, so that is the check.

Tags are how "what exactly was running when this broke?" gets answered, and how a rollback point is found — tag the squash commit on `main`, never a branch tip. (Tags before `v0.0155` are historical and irregular, and `gamenight-standalone-*` belongs to the tournament-timer fork, not this release line.)

## Branches & Pull Requests

Small, low-risk changes (docs, a one-line fix) go straight to `main`. Feature and fix work happens on a branch off `main` named `GameNight-<Topic>`, and **lands through a pull request** — never a local `git merge`.

The repo is configured to enforce the convention: squash is the only merge method (so `main` keeps one commit per release), the head branch is deleted automatically on merge, and the squash commit takes its **title from the PR title and its body from the PR description**. Write the release description in the PR body and it becomes the permanent commit message on `main`.

```bash
git push -u origin GameNight-<Topic>          # after the user confirms on dev
gh pr create --title "Short release summary (vX.Y)" --body "$(cat <<'EOF'
What changed and why, in the same long-form style as CHANGELOG.md.
EOF
)"
gh pr merge --squash                          # squashes, deletes the branch
```

The PR page permanently preserves every individual commit and diff, so a merged branch can be deleted safely — **no archive tag is needed for PR-merged work**. Recover the granular history any time from the PR, or with `gh pr checkout <number>`.

Archive tags remain the fallback for a branch that was merged *without* a PR (anything squash-merged locally before this workflow, e.g. `archive/payout2.0`):

```bash
git tag -a archive/<topic> origin/GameNight-<Topic> -m "Archived tip — squash-merged as <sha> / vX.Y"
git push origin archive/<topic>
git ls-remote --tags origin | grep archive/<topic>   # confirm on the REMOTE first
git push origin --delete GameNight-<Topic>
```

Never merge or delete a branch until the user has confirmed testing is done — merging it "for more testing" is a promotion, not sign-off. Long-running work can sit in a **draft** PR (`gh pr create --draft`) so the diff and history accumulate somewhere visible before it is ready.

## Changelog

`CHANGELOG.md` updates ride in the same commit as the code that introduced them — never as a follow-up. Entries land under the standing `## [Unreleased]` heading at the top of the file, grouped under **Security / Added / Changed / Fixed / Infrastructure** as applicable; cutting a release renames that heading (see **Cutting a release**). It is written for the people who use the site and the person who runs it, not for whoever is reading the diff: a refactor, a rename, a test-only change or a dependency bump that nothing shows belongs in the commit message and nowhere else. Match the long-form prose style of existing entries: lead with a bolded one-line summary, then 2–6 sentences explaining the *why*, the affected files/identifiers, and any operator notes. Stage `CHANGELOG.md` with the code files and `www/version.php` in the same `git add`.
