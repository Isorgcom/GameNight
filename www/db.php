<?php
require_once __DIR__ . '/version.php';
// Load credentials from config file stored outside the web root
if (file_exists('/var/config/config.php')) {
    require_once '/var/config/config.php';
}
if (!defined('DB_PATH')) {
    define('DB_PATH', '/var/db/app.db'); // fallback for local dev
}

// ── Encryption key for sensitive settings (auto-generated if missing) ────────
// Rate-limit constants
if (!defined('MAX_INVITEES_PER_EVENT'))    define('MAX_INVITEES_PER_EVENT', 200);
if (!defined('MAX_NOTIFICATIONS_PER_DAY')) define('MAX_NOTIFICATIONS_PER_DAY', 20);
if (!defined('DRAIN_PAUSE_ON_429_MINUTES')) define('DRAIN_PAUSE_ON_429_MINUTES', 15);
// Registration / walk-in attempts per IP per hour (accommodates typos during signup while
// still blocking brute-force / scraping; bumped from 5 → 20 in 0.18001).
if (!defined('MAX_REGISTRATION_ATTEMPTS_PER_HOUR')) define('MAX_REGISTRATION_ATTEMPTS_PER_HOUR', 20);
// A sign-up that never verifies is removed by cron.php after this many days (v1.19.8).
if (!defined('UNVERIFIED_ACCOUNT_DAYS')) define('UNVERIFIED_ACCOUNT_DAYS', 7);
// Minimum password length used by every registration / password-change / reset flow.
if (!defined('MIN_PASSWORD_LENGTH')) define('MIN_PASSWORD_LENGTH', 8);
// Security rate limits (v0.19015)
if (!defined('MAX_COMMENTS_PER_HOUR'))                    define('MAX_COMMENTS_PER_HOUR', 20);
if (!defined('MAX_VERIFY_CODE_ATTEMPTS_PER_DAY'))         define('MAX_VERIFY_CODE_ATTEMPTS_PER_DAY', 20);
if (!defined('MAX_LOGIN_FAILURES_PER_USER_PER_HOUR'))     define('MAX_LOGIN_FAILURES_PER_USER_PER_HOUR', 5);
if (!defined('MAX_RSVP_TOKEN_FLIPS'))                     define('MAX_RSVP_TOKEN_FLIPS', 10);
if (!defined('MAX_DM_MESSAGES_PER_HOUR'))                 define('MAX_DM_MESSAGES_PER_HOUR', 60);
if (!defined('MAX_DM_NEW_CONVERSATIONS_PER_DAY'))         define('MAX_DM_NEW_CONVERSATIONS_PER_DAY', 10);
if (!defined('MAX_DM_GROUP_MEMBERS'))                     define('MAX_DM_GROUP_MEMBERS', 20);
if (!defined('MAX_TICKETS_PER_DAY'))                      define('MAX_TICKETS_PER_DAY', 5);
if (!defined('MAX_TICKET_REPLIES_PER_HOUR'))              define('MAX_TICKET_REPLIES_PER_HOUR', 20);
// 100, not the original 20: a timer-layout import re-uploads every embedded
// image and burns one slot each — an artwork-heavy layout carries ~10, so 20
// let two imports exhaust a user's whole day (admins are exempt either way).
// Overridable per-install from config.php like every constant here.
if (!defined('MAX_UPLOADS_PER_DAY'))                      define('MAX_UPLOADS_PER_DAY', 100);

if (!defined('APP_SECRET')) {
    // The key behind encrypt_value(): SMTP / SMS / WhatsApp tokens, the
    // sign-in bridge's private key, every authenticator secret and API key.
    // It is minted once and must be READ BACK from disk before use: a secret
    // that could not be written would be a new one on every request, and
    // everything encrypted under it would be lost quietly. So an unwritable
    // or empty file stops the site with a clear message instead.
    $secretFile = dirname(DB_PATH) . '/.app_secret';
    $secretVal  = file_exists($secretFile) ? trim((string)@file_get_contents($secretFile)) : '';
    if ($secretVal === '') {
        $generated = bin2hex(random_bytes(32));
        $wrote = @file_put_contents($secretFile, $generated, LOCK_EX);
        @chmod($secretFile, 0600);
        $secretVal = $wrote === strlen($generated) ? trim((string)@file_get_contents($secretFile)) : '';
    }
    if (strlen($secretVal) < 32) {
        error_log("GameNight: the app secret file $secretFile cannot be written or read (check that the db/ directory is owned by www-data); refusing to run with a per-request secret.");
        http_response_code(500);
        exit('The app secret file cannot be written; see the server log.');
    }
    define('APP_SECRET', $secretVal);
    unset($secretFile, $secretVal, $generated, $wrote);
}

/**
 * The name a league shows for a member: the "known as" name an owner or
 * manager gave them (league_members.known_as) when there is one, else the
 * account's screen name. A known-as name that only differs from the screen
 * name in capitals is that name as the member spells it (v1.59.2).
 */
function league_display_name(?string $known_as, string $username): string {
    $k = trim((string)$known_as);
    return $k !== '' ? $k : $username;
}

/**
 * Known-as names of a league's pending contacts (added by email or phone, not
 * joined), keyed by the lower-cased name the league typed for them. On a
 * league game such a person is a typed-in guest under that name, so this is
 * how their known-as name is found there (v1.58.0). Display only: a name
 * confers nothing.
 */
function league_pending_known(PDO $db, int $league_id): array {
    $out = [];
    if ($league_id <= 0) return $out;
    $q = $db->prepare("SELECT LOWER(TRIM(contact_name)) AS n, TRIM(known_as) AS k FROM league_members
                        WHERE league_id = ? AND user_id IS NULL AND known_as IS NOT NULL AND TRIM(known_as) <> '' AND TRIM(COALESCE(contact_name, '')) <> ''");
    $q->execute([$league_id]);
    foreach ($q->fetchAll() as $r) { if ((string)$r['k'] !== (string)$r['n'] && !isset($out[$r['n']])) $out[$r['n']] = (string)$r['k']; }
    return $out;
}

/**
 * The league's names for an event's guests, for places that write plain text
 * (the Confirm RSVP page, the WHO text, the host's RSVP notice; v1.59.x,
 * issue 210): ['mode' => known_as_first, 'known' => [lower(guest name) =>
 * known-as name]]. Every member with an account, a guest row by its
 * invite's user_id, typed-in guests by a pending contact's typed name. Empty off a league event. Display only.
 */
function event_league_names(PDO $db, int $event_id): array {
    $out = ['mode' => 0, 'known' => []];
    try {
        $q = $db->prepare('SELECT league_id FROM events WHERE id = ?');
        $q->execute([$event_id]);
        $lid = (int)db_val($q);
        if ($lid <= 0) return $out;
        $out = league_names($db, $lid);
        // A guest row keeps the name it was invited under, which can differ from the account's.
        $k = $db->prepare("SELECT LOWER(i.username) AS n, TRIM(lm.known_as) AS k FROM event_invites i
                             JOIN league_members lm ON lm.user_id = i.user_id AND lm.league_id = ?
                            WHERE i.event_id = ? AND i.occurrence_date IS NULL AND TRIM(COALESCE(lm.known_as, '')) <> ''");
        $k->execute([$lid, $event_id]);
        foreach ($k->fetchAll() as $r) $out['known'][(string)$r['n']] = (string)$r['k'];
    } catch (Throwable $e) {}
    return $out;
}

/**
 * The same for a league with no event in hand (a post, a league notice):
 * every member with an account by lower(username), then pending contacts by
 * their typed name. ['mode' => known_as_first, 'known' => [...]].
 */
function league_names(PDO $db, int $league_id): array {
    $out = ['mode' => 0, 'known' => []];
    if ($league_id <= 0) return $out;
    try {
        $out['mode'] = league_known_first($db, $league_id);
        $k = $db->prepare("SELECT LOWER(u.username) AS n, TRIM(lm.known_as) AS k FROM league_members lm
                             JOIN users u ON u.id = lm.user_id
                            WHERE lm.league_id = ? AND TRIM(COALESCE(lm.known_as, '')) <> ''");
        $k->execute([$league_id]);
        foreach ($k->fetchAll() as $r) $out['known'][(string)$r['n']] = (string)$r['k'];
        $out['known'] += league_pending_known($db, $league_id);
    } catch (Throwable $e) {}
    return $out;
}

/** A league's known-as names by account id, for league_name_html() and post_reactions_for(). */
function league_known_by_id(PDO $db, int $league_id): array {
    $out = [];
    if ($league_id <= 0) return $out;
    try {
        $k = $db->prepare("SELECT user_id, TRIM(known_as) AS k FROM league_members
                            WHERE league_id = ? AND user_id IS NOT NULL AND TRIM(COALESCE(known_as, '')) <> ''");
        $k->execute([$league_id]);
        foreach ($k->fetchAll() as $r) $out[(int)$r['user_id']] = (string)$r['k'];
    } catch (Throwable $e) {}
    return $out;
}

/**
 * A guest's name as plain text by event_league_names(): mode 0 the name
 * (or the known-as name when only the capitals differ), 1 "Known (name)",
 * 2 the known-as name. $main_only drops the "(name)" part, for a list
 * that will be shortened or has no room.
 */
function event_guest_name_text(string $name, array $names, bool $main_only = false): string {
    $k = (string)($names['known'][strtolower(trim($name))] ?? '');
    if ($k === '' || $k === $name) return $name;
    if (strcasecmp($k, $name) === 0) return $k;
    $mode = (int)($names['mode'] ?? 0);
    if ($mode === 2) return $k;
    if ($mode === 1) return $main_only ? $k : $k . ' (' . $name . ')';
    return $name;
}

/** How this league shows its members' names: 0 screen name first, 1 known-as first, 2 known-as only. */
function league_known_first(PDO $db, ?int $league_id): int {
    if (!$league_id) return 0;
    $q = $db->prepare('SELECT known_as_first FROM leagues WHERE id = ?');
    $q->execute([$league_id]);
    return max(0, min(2, (int)db_val($q)));
}

/**
 * A member's name as markup by the league's $mode (league_known_first()):
 * 0 the screen name with the league's name for them after it in a small tag,
 * 1 the other way round, 2 the known-as name alone (the screen name on hover).
 * A known-as name that only differs in capitals takes the screen name's
 * place in every mode, with no tag (v1.59.2: "Jim (jim)" says nothing).
 */
function league_name_html(string $username, ?string $known_as, int $mode, string $tag_title = 'Known as in the league'): string {
    $k = trim((string)$known_as);
    if ($k === '' || $k === $username) return htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE);
    if (strcasecmp($k, $username) === 0) return htmlspecialchars($k, ENT_QUOTES | ENT_SUBSTITUTE);
    if ($mode === 2) return '<span title="' . htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE) . '">' . htmlspecialchars($k, ENT_QUOTES | ENT_SUBSTITUTE) . '</span>';
    [$main, $other, $title] = $mode === 1 ? [$k, $username, 'Their name on the site'] : [$username, $k, $tag_title];
    return htmlspecialchars($main, ENT_QUOTES | ENT_SUBSTITUTE)
         . ' <span class="pk-known" title="' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE) . '">(' . htmlspecialchars($other, ENT_QUOTES | ENT_SUBSTITUTE) . ')</span>';
}

/**
 * Comment pictures live under uploads/comments/ as u<uid>_<32 hex>.<ext>.
 * comment_unlink_attachments() removes the files of the comments matched by
 * $where (a comments WHERE clause with ? placeholders); every path that
 * deletes comment rows calls it first, since a row's file would otherwise
 * stay on disk forever (cron's sweep covers an orphan nothing references).
 */
const COMMENT_UPLOAD_DIR = __DIR__ . '/uploads/comments/';
const COMMENT_UPLOAD_URL = '/uploads/comments/';
function comment_unlink_attachments(PDO $db, string $where, array $params): int {
    $n = 0;
    try {
        $q = $db->prepare("SELECT attachment FROM comments WHERE attachment IS NOT NULL AND attachment <> '' AND ($where)");
        $q->execute($params);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            foreach (attachment_list((string)$raw) as $f) {
                $path = COMMENT_UPLOAD_DIR . basename($f);
                if (is_file($path) && @unlink($path)) $n++;
            }
        }
    } catch (Throwable $e) { /* files are best-effort; the rows still go */ }
    return $n;
}

/**
 * Pictures posted with a message or a comment (v1.13.0). pictures_check()
 * validates every file of the $field input (one file, or an image[] array)
 * the way upload.php does: real bytes of a JPEG / PNG / GIF / WebP that
 * decode, 8 MB each, at most $max per post, and the sender's daily upload cap
 * counted per file. Nothing is written. Returns ['ok' => true, 'files' =>
 * [[tmp, ext], …]] or ['ok' => false, 'error' => …]. pictures_store() then
 * moves them into $dir as u<uid>_<32 hex>.<ext> and returns the basenames, or
 * unlinks what it wrote and returns null when a move fails.
 */
const PICTURES_PER_POST = 6;
function pictures_check(string $field, int $uid, bool $isAdmin, int $max = PICTURES_PER_POST): array {
    if (empty($_FILES[$field])) return ['ok' => true, 'files' => []];
    $f = $_FILES[$field];
    $names = is_array($f['name']) ? $f['name'] : [$f['name']];
    $items = [];
    foreach ($names as $i => $n) {
        $err = is_array($f['error']) ? $f['error'][$i] : $f['error'];
        if ((int)$err === UPLOAD_ERR_NO_FILE) continue;
        $items[] = [
            'error' => (int)$err,
            'size'  => (int)(is_array($f['size']) ? $f['size'][$i] : $f['size']),
            'tmp'   => (string)(is_array($f['tmp_name']) ? $f['tmp_name'][$i] : $f['tmp_name']),
        ];
    }
    if (!$items) return ['ok' => true, 'files' => []];
    if (count($items) > $max) return ['ok' => false, 'error' => "At most $max pictures at a time."];
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $exts  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $out = [];
    foreach ($items as $it) {
        if ($it['error'] !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => 'A picture did not upload. Try again.'];
        if ($it['size'] > 8 * 1024 * 1024) return ['ok' => false, 'error' => 'A picture is too large (8 MB each at most).'];
        $mime = (string)$finfo->file($it['tmp']);
        if (!isset($exts[$mime])) return ['ok' => false, 'error' => 'Only JPEG, PNG, GIF or WebP pictures can be attached.'];
        if (@getimagesize($it['tmp']) === false) return ['ok' => false, 'error' => 'One of the files is not a readable picture.'];
        $out[] = [$it['tmp'], $exts[$mime]];
    }
    if (!$isAdmin) {
        $capQ = get_db()->prepare("SELECT COUNT(*) FROM activity_log WHERE user_id = ? AND action LIKE 'uploaded image:%' AND created_at > datetime('now', '-1 day')");
        $capQ->execute([$uid]);
        if ((int)db_val($capQ) + count($out) > MAX_UPLOADS_PER_DAY) return ['ok' => false, 'error' => 'Daily picture limit reached. Try again tomorrow.'];
    }
    return ['ok' => true, 'files' => $out];
}
function pictures_store(array $files, string $dir, int $uid): ?array {
    if (!$files) return [];
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return null;
    $names = [];
    foreach ($files as [$tmp, $ext]) {
        $name = 'u' . $uid . '_' . bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($tmp, $dir . $name)) { foreach ($names as $n) @unlink($dir . $n); return null; }
        @chmod($dir . $name, 0644);
        $names[] = $name;
    }
    return $names;
}
/** The stored attachment column: a JSON list of basenames (a bare name from the first build reads as a list of one). */
function attachment_list(?string $raw): array {
    $raw = trim((string)$raw);
    if ($raw === '') return [];
    if ($raw[0] === '[') { $a = json_decode($raw, true); return is_array($a) ? array_values(array_filter(array_map('strval', $a), fn($x) => $x !== '')) : []; }
    return [$raw];
}
function attachment_store(array $names): ?string { return $names ? json_encode(array_values($names)) : null; }
/** The thumbnails of a message or comment: each opens full size in a new tab. */
function pictures_html(array $names, string $urlPrefix): string {
    if (!$names) return '';
    $h = '<div class="pk-pics">';
    foreach ($names as $n) {
        $u = htmlspecialchars($urlPrefix . rawurlencode(basename((string)$n)), ENT_QUOTES | ENT_SUBSTITUTE);
        $h .= '<a class="pk-pic" href="' . $u . '" target="_blank" rel="noopener"><img src="' . $u . '" alt="Picture" loading="lazy"></a>';
    }
    return $h . '</div>';
}
function pictures_urls(array $names, string $urlPrefix): array { return array_map(fn($n) => $urlPrefix . basename((string)$n), $names); }

/**
 * One CSV cell for fputcsv(): a value whose first character is one of
 * = + - @ TAB CR gets a leading apostrophe, so a spreadsheet opening the
 * export reads it as text and not as a formula (a guest's name or note is
 * their own typing). Every export on the site goes through this.
 */
function csv_cell($v): string {
    $v = (string)$v;
    if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) return "'" . $v;
    return $v;
}

/**
 * The reminder list a host or an API caller sent, made storable: whole
 * minutes from 1 to REMINDER_OFFSETS_MAX_MINUTES (28 days), no repeats,
 * largest first, at most REMINDER_OFFSETS_MAX of them. Stored as JSON on
 * events.reminder_offsets and in the default_reminder_offsets setting; the
 * fixed order keeps a re-save with the same reminders from reading as a
 * change. An empty result is a real answer (no reminders): see
 * queue_reminders_for_event() in _notifications.php.
 */
const REMINDER_OFFSETS_MAX = 6;
const REMINDER_OFFSETS_MAX_MINUTES = 40320;
function reminder_offsets_clean($raw): array {
    if (!is_array($raw)) return [];
    $out = [];
    foreach ($raw as $m) {
        if (is_array($m) || is_object($m)) continue;
        $n = (int)$m;
        if ($n > 0 && $n <= REMINDER_OFFSETS_MAX_MINUTES) $out[$n] = $n;
    }
    rsort($out, SORT_NUMERIC);
    return array_slice($out, 0, REMINDER_OFFSETS_MAX);
}

/**
 * JSON for a value written INTO A SCRIPT BLOCK: `var X = <?= js_json($v) ?>;`.
 * HEX_TAG keeps "<!--" and "</script>" (and "<script>") out of the output,
 * which the HTML parser would otherwise act on inside the block whatever the
 * JSON quoting; the other HEX flags make the same output safe in a quoted
 * attribute. Invalid UTF-8 is substituted rather than turning the whole
 * value into `false`, which printed as `var X = ;` and threw the block away.
 * `null` is the last resort. Attributes carry data, not JSON: see SECURITY.md.
 */
function js_json($v, int $flags = 0): string {
    $j = json_encode($v, $flags | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
    return $j === false ? 'null' : $j;
}

function encrypt_value(string $plaintext): string {
    $key = hash('sha256', APP_SECRET, true);
    $iv = random_bytes(16);
    $encrypted = openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    return 'enc:' . base64_encode($iv . $encrypted);
}

function decrypt_value(string $stored): string {
    if (!str_starts_with($stored, 'enc:')) return $stored; // plaintext (not yet encrypted)
    $key = hash('sha256', APP_SECRET, true);
    $data = base64_decode(substr($stored, 4));
    if ($data === false || strlen($data) < 17) return '';
    $iv = substr($data, 0, 16);
    $encrypted = substr($data, 16);
    $decrypted = openssl_decrypt($encrypted, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    return $decrypted !== false ? $decrypted : '';
}

function get_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dir = dirname(DB_PATH);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $pdo = new PDO('sqlite:' . DB_PATH);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA journal_mode=WAL');
        // Wait up to 5s on lock contention before returning SQLITE_BUSY. Without this,
        // concurrent writers (web request + forked cron_drain.php + scheduled cron tick)
        // race and immediately fail with "database is locked", silently dropping notifications.
        // It covers one writer waiting for another. It does NOT cover a write made
        // while this connection still has a read open (one fetch(), the statement
        // kept in a variable): if another request is saving just then, or has saved
        // since, that write is refused at once, however long the timeout. Finish the
        // read first (closeCursor()); see db_append() for the rows that must be
        // saved regardless.
        $pdo->exec('PRAGMA busy_timeout = 5000');
        // Enforce FK constraints. SQLite defaults to OFF for backwards compat, which made
        // every ON DELETE CASCADE in the schema decorative — orphans accumulated across
        // poker_sessions, blind_preset_levels, timer_state, etc. db_init() runs a one-shot
        // cleanup the first time it sees this PRAGMA enabled.
        $pdo->exec('PRAGMA foreign_keys = ON');
        db_init($pdo);
        // Apply stored timezone immediately so all date() calls use it
        $tz = $pdo->query("SELECT value FROM site_settings WHERE key='timezone'")->fetchColumn();
        if ($tz && in_array($tz, DateTimeZone::listIdentifiers())) {
            date_default_timezone_set($tz);
        }
    }
    return $pdo;
}

function db_init(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id                  INTEGER PRIMARY KEY AUTOINCREMENT,
            username            TEXT    UNIQUE NOT NULL,
            password_hash       TEXT    NOT NULL,
            email               TEXT,
            role                TEXT    NOT NULL DEFAULT 'user',
            created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_login          DATETIME,
            must_change_password INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS activity_log (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id    INTEGER NOT NULL,
            action     TEXT    NOT NULL,
            ip         TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS site_settings (
            key   TEXT PRIMARY KEY,
            value TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS posts (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            title      TEXT    NOT NULL,
            content    TEXT    NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS events (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            title       TEXT    NOT NULL,
            description TEXT,
            start_date  TEXT    NOT NULL,
            end_date    TEXT,
            start_time  TEXT,
            end_time    TEXT,
            color       TEXT    NOT NULL DEFAULT '#2563eb',
            created_by  INTEGER NOT NULL,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (created_by) REFERENCES users(id)
        );

        CREATE TABLE IF NOT EXISTS comments (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            type       TEXT    NOT NULL,
            content_id INTEGER NOT NULL,
            user_id    INTEGER NOT NULL,
            body       TEXT    NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id)
        );

        CREATE INDEX IF NOT EXISTS idx_comments_lookup ON comments(type, content_id);

        CREATE TABLE IF NOT EXISTS event_messages (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            event_id        INTEGER NOT NULL,
            occurrence_date TEXT,
            token           TEXT    NOT NULL UNIQUE,
            subject         TEXT    NOT NULL,
            body_html       TEXT    NOT NULL,
            audience        TEXT    NOT NULL DEFAULT 'yes',
            created_by      INTEGER,
            created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (event_id) REFERENCES events(id)
        );

        CREATE INDEX IF NOT EXISTS idx_event_messages_event ON event_messages(event_id);

        CREATE TABLE IF NOT EXISTS event_exceptions (
            id       INTEGER PRIMARY KEY AUTOINCREMENT,
            event_id INTEGER NOT NULL,
            date     TEXT    NOT NULL,
            UNIQUE(event_id, date),
            FOREIGN KEY (event_id) REFERENCES events(id)
        );

        CREATE TABLE IF NOT EXISTS event_invites (
            id       INTEGER PRIMARY KEY AUTOINCREMENT,
            event_id INTEGER NOT NULL,
            username TEXT    NOT NULL,
            phone    TEXT,
            email    TEXT,
            rsvp     TEXT,
            FOREIGN KEY (event_id) REFERENCES events(id)
        );
    ");

    // Add must_change_password column if it doesn't exist yet (safe on existing DBs)
    try { $pdo->exec("ALTER TABLE users ADD COLUMN must_change_password INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}

    // Add pinned column to posts if it doesn't exist yet (safe on existing DBs)
    try { $pdo->exec("ALTER TABLE posts ADD COLUMN pinned INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE posts ADD COLUMN hidden INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // League-scoped posts: league_id IS NULL = global admin post (current behavior preserved).
    try { $pdo->exec("ALTER TABLE posts ADD COLUMN league_id INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE posts ADD COLUMN author_id INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE posts ADD COLUMN is_rules_post INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_posts_league ON posts(league_id, created_at)"); } catch (Exception $e) {}
    // At most one rules post per league. Partial index so global posts (league_id IS NULL) are unaffected.
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_posts_one_rules_per_league ON posts(league_id, is_rules_post) WHERE is_rules_post = 1"); } catch (Exception $e) {}
    // Public share-link token for league posts. Token-bearer can view a single post without league membership.
    try { $pdo->exec("ALTER TABLE posts ADD COLUMN share_token TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_posts_share_token ON posts(share_token) WHERE share_token IS NOT NULL"); } catch (Exception $e) {}

    // Per-user personal hide: "user X hid post Y from their own feed" (does not affect anyone else).
    // Modeled on user_help_bubble_dismissed (composite PK, both FKs cascade).
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS user_post_hidden (
        user_id    INTEGER NOT NULL,
        post_id    INTEGER NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, post_id),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}

    // Add phone to users if it doesn't exist yet
    try { $pdo->exec("ALTER TABLE users ADD COLUMN phone TEXT"); } catch (Exception $e) {}

    // Add rsvp to event_invites if it doesn't exist yet
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN rsvp TEXT"); } catch (Exception $e) {}

    // Add rsvp_token to event_invites for email RSVP without login
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN rsvp_token TEXT"); } catch (Exception $e) {}

    // Add event_role to event_invites for per-event manager permissions
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN event_role TEXT NOT NULL DEFAULT 'invitee'"); } catch (Exception $e) {}

    // Add occurrence_date to event_invites for per-occurrence invite tracking
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN occurrence_date TEXT"); } catch (Exception $e) {}

    // Per-event host approval gate for self-signups and walk-ins
    try { $pdo->exec("ALTER TABLE events ADD COLUMN requires_approval INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Per-event toggle: hide the "who's coming" guest list on the public RSVP/event pages
    try { $pdo->exec("ALTER TABLE events ADD COLUMN hide_guest_list INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN approval_status TEXT NOT NULL DEFAULT 'approved'"); } catch (Exception $e) {}

    // Unique index on lowercase email (login identifier) — safe on existing DBs
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_users_email ON users(LOWER(email)) WHERE email IS NOT NULL"); } catch (Exception $e) {}
    // Phone uniqueness (partial index so NULL phones don't collide). Added 0.19000 to support
    // phone-only signup paths; duplicate-phone rows in existing data will cause CREATE INDEX
    // to fail harmlessly — the try/catch keeps us moving.
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_users_phone ON users(phone) WHERE phone IS NOT NULL"); } catch (Exception $e) {}

    // Email verification
    try { $pdo->exec("ALTER TABLE users ADD COLUMN email_verified INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Mark all existing users as already verified (they pre-date this feature)
    try { $pdo->exec("UPDATE users SET email_verified=1 WHERE email_verified=0 AND created_at < '2026-04-01'"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS email_verifications (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id    INTEGER NOT NULL,
        token_hash TEXT    NOT NULL UNIQUE,
        expires_at DATETIME NOT NULL,
        used       INTEGER NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )"); } catch (Exception $e) {}
    // The address a token confirms when it was issued for an email CHANGE from
    // Settings; NULL for the signup verification.
    try { $pdo->exec("ALTER TABLE email_verifications ADD COLUMN new_email TEXT"); } catch (Exception $e) {}
    // Addresses that used the stop link in a verification email (v1.19.8): no
    // more sign-up or verification mail goes to them. register_user() answers a
    // suppressed address like a registered one; send_verification_email()
    // sends nothing. The same link clears the row again (email_stop.php).
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS email_suppressions (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        email      TEXT    NOT NULL UNIQUE,
        reason     TEXT    NOT NULL DEFAULT '',
        ip         TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}

    // Password reset tokens
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS password_resets (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id    INTEGER NOT NULL,
        token_hash TEXT    NOT NULL UNIQUE,
        expires_at DATETIME NOT NULL,
        used       INTEGER NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )"); } catch (Exception $e) {}

    // Persistent "Remember me" auth tokens (30-day auto-login)
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS remember_tokens (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id      INTEGER NOT NULL,
        token_hash   TEXT    NOT NULL UNIQUE,
        expires_at   DATETIME NOT NULL,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_used_at DATETIME,
        user_agent   TEXT,
        ip           TEXT,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )"); } catch (Exception $e) {}

    // SMS log table
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS sms_log (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        direction  TEXT    NOT NULL DEFAULT 'outbound',
        phone      TEXT    NOT NULL,
        body       TEXT    NOT NULL,
        provider   TEXT,
        status     TEXT,
        error      TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}

    // Add raw API response to SMS log for debugging
    try { $pdo->exec("ALTER TABLE sms_log ADD COLUMN raw_response TEXT"); } catch (Exception $e) {}
    // Delivery correlation: which event/recipient a log row belongs to (set via
    // notif_log_context() by the notification dispatcher; NULL for other sends).
    try { $pdo->exec("ALTER TABLE sms_log ADD COLUMN event_id INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE sms_log ADD COLUMN username TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sms_log_event ON sms_log(event_id)"); } catch (Exception $e) {}
    // What kind of notification the row was (invite, reminder, event_message,
    // rsvp_reply, conversation, ...): set through notif_log_context() by the
    // dispatcher and the conversation code. NULL before 1.15.0 and for sends
    // outside them; event_history.php classifies NULL rows by correlation.
    try { $pdo->exec("ALTER TABLE sms_log ADD COLUMN notify_type TEXT"); } catch (Exception $e) {}
    // Conversation key: digits-only 10-digit phone so inbound (provider-native),
    // outbound (E.164) and WhatsApp rows all match. NULL for email rows, whose
    // phone column holds an address (the 10-digit guard excludes them).
    try { $pdo->exec("ALTER TABLE sms_log ADD COLUMN phone_digits TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sms_log_phone_digits ON sms_log(phone_digits, created_at)"); } catch (Exception $e) {}
    // One-shot backfill of phone_digits (90-day retention keeps the table small).
    try {
        if (get_setting('sms_log_digits_backfilled', '') !== '1') {
            $rows = $pdo->query("SELECT id, phone FROM sms_log WHERE phone_digits IS NULL")->fetchAll();
            $upd  = $pdo->prepare('UPDATE sms_log SET phone_digits = ? WHERE id = ?');
            foreach ($rows as $r) {
                $d = preg_replace('/\D/', '', (string)$r['phone']);
                if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);
                if (strlen($d) === 10) $upd->execute([$d, $r['id']]);
            }
            set_setting('sms_log_digits_backfilled', '1');
        }
    } catch (Exception $e) {}

    // Sticky phone -> event conversation binding so a reply days after the last
    // outbound still lands in the same host conversation. Refreshed on every
    // attributed inbound and every host reply; pruned by cron.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS sms_conversation_bind (
        phone_digits TEXT PRIMARY KEY,
        event_id     INTEGER NOT NULL,
        username     TEXT,
        updated_at   DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}

    // Pending "which event is your message about?" question after an ambiguous
    // inbound text (phone-keyed like sms_pending_poll; 30-min TTL at read).
    // body = the original message, delivered once the sender picks a number.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS sms_pending_conv (
        phone_digits TEXT PRIMARY KEY,
        body         TEXT NOT NULL,
        options      TEXT NOT NULL,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE sms_pending_conv ADD COLUMN log_id INTEGER"); } catch (Exception $e) {}

    // Numbers that asked for texts to stop (v1.50.0; read and written only
    // through _sms_optout.php). One row per 10-digit number, kept when the
    // person opts back in (stopped = 0) so that a late or repeated notice from
    // the provider can be told from a new one by changed_at. source says how
    // the site learned of it: 'keyword' (a STOP that reached sms_webhook.php),
    // 'provider' (the provider's own notice) or 'refused' (a send the provider
    // refused). hosts_told_at is the claim on the one notice each host gets.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS sms_optouts (
        phone_digits  TEXT PRIMARY KEY,
        stopped       INTEGER NOT NULL DEFAULT 1,
        source        TEXT    NOT NULL DEFAULT 'keyword',
        provider      TEXT,
        contact_ref   TEXT,
        changed_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        hosts_told_at DATETIME
    )"); } catch (Exception $e) {}

    // Conversation flag: only rows that are part of a real host<->guest exchange
    // (attributed free text in, host composer replies out) appear in the
    // conversation view. Commands, RSVPs, reminders and other automated traffic
    // stay in the full notification log only.
    try { $pdo->exec("ALTER TABLE sms_log ADD COLUMN is_conversation INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // One-shot backfill: past attributed inbound that isn't command vocabulary
    // was conversation (outbound can't be told apart retroactively; skipped).
    try {
        if (get_setting('sms_conv_flag_backfilled', '') !== '1') {
            $cmds = ['yes','y','going','attend','no','n','not going','decline','maybe','m','unsure',
                     'help','h','?','commands','menu','info','events','list','e','status','s',
                     'stop','unsubscribe','quit','start','subscribe','resume','which','where',
                     'switch','change','all','confirm','admin','who','count','pending'];
            $rows = $pdo->query("SELECT id, body FROM sms_log WHERE direction='inbound' AND event_id IS NOT NULL AND is_conversation=0")->fetchAll();
            $upd  = $pdo->prepare('UPDATE sms_log SET is_conversation = 1 WHERE id = ?');
            foreach ($rows as $r) {
                $k = strtolower(trim((string)$r['body']));
                if ($k === '' || in_array($k, $cmds, true)) continue;
                if (preg_match('/^(all|\d+)(\s+(yes|no|maybe))?$/', $k)) continue;
                if (preg_match('/^(who|count|msg|remind|cancel|approve)\b/', $k)) continue;
                $upd->execute([$r['id']]);
            }
            set_setting('sms_conv_flag_backfilled', '1');
        }
    } catch (Exception $e) {}

    // Persistent retry queue for emails whose inline retries were exhausted on a
    // transient SMTP failure. Drained by cron.php (process_email_retry_queue).
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS email_retry_queue (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        to_address      TEXT    NOT NULL,
        to_name         TEXT    NOT NULL DEFAULT '',
        subject         TEXT    NOT NULL,
        body            TEXT    NOT NULL,
        attempts        INTEGER NOT NULL DEFAULT 0,
        last_error      TEXT,
        next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        created_at      DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_email_retry_due ON email_retry_queue(next_attempt_at)"); } catch (Exception $e) {}
    // Delivery correlation carried through retries (must run after the CREATE above).
    try { $pdo->exec("ALTER TABLE email_retry_queue ADD COLUMN event_id INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE email_retry_queue ADD COLUMN username TEXT"); } catch (Exception $e) {}
    // A parked email keeps its notification kind, so the recovered row's log
    // entry carries it (1.15.0, the event's message history).
    try { $pdo->exec("ALTER TABLE email_retry_queue ADD COLUMN notify_type TEXT"); } catch (Exception $e) {}
    // A parked email keeps its attachments (JSON [{path,name}]) so the retry
    // carries the host's PDF too (v1.9.0, Message guests attachments).
    try { $pdo->exec("ALTER TABLE email_retry_queue ADD COLUMN attachments TEXT"); } catch (Exception $e) {}
    // Message guests can attach one PDF: the original name for display, the
    // stored file under uploads/event_messages/ (named by the message token).
    try { $pdo->exec("ALTER TABLE event_messages ADD COLUMN attachment_name TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE event_messages ADD COLUMN attachment_file TEXT"); } catch (Exception $e) {}

    try { $pdo->exec("CREATE TABLE IF NOT EXISTS short_links (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        code       TEXT UNIQUE NOT NULL,
        target_url TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}

    try { $pdo->exec("CREATE TABLE IF NOT EXISTS sms_pending_rsvp (
        user_id    INTEGER PRIMARY KEY,
        rsvp_value TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}

    // Pending admin/host SMS command awaiting a CONFIRM reply (cancel/msg/remind).
    // One in-flight command per user; INSERT OR REPLACE overwrites any prior pending one.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS sms_pending_admin (
        user_id    INTEGER PRIMARY KEY,
        command    TEXT NOT NULL,
        event_id   INTEGER NOT NULL,
        payload    TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}

    // Add preferred_contact column if it doesn't exist yet
    try { $pdo->exec("ALTER TABLE users ADD COLUMN preferred_contact TEXT NOT NULL DEFAULT 'email'"); } catch (Exception $e) {}

    // Severity level for log entries (info, warning, critical)
    try { $pdo->exec("ALTER TABLE activity_log ADD COLUMN severity TEXT NOT NULL DEFAULT 'info'"); } catch (Exception $e) {}

    // Admin notes field for users
    try { $pdo->exec("ALTER TABLE users ADD COLUMN notes TEXT"); } catch (Exception $e) {}

    // Per-user My Events time range preferences
    try { $pdo->exec("ALTER TABLE users ADD COLUMN my_events_past_days INTEGER NOT NULL DEFAULT 30"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN last_poker_default INTEGER NOT NULL DEFAULT 1"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN phone_verified INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN my_events_future_days INTEGER NOT NULL DEFAULT 7"); } catch (Exception $e) {}
    // Update existing users from old default of 90 to new default of 7
    try { $pdo->exec("UPDATE users SET my_events_future_days = 7 WHERE my_events_future_days = 90"); } catch (Exception $e) {}

    // Event notification deduplication for cron reminders
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS event_notifications_sent (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        event_id INTEGER NOT NULL,
        occurrence_date TEXT NOT NULL,
        user_identifier TEXT NOT NULL,
        notification_type TEXT NOT NULL,
        sent_at TEXT NOT NULL,
        UNIQUE(event_id, occurrence_date, user_identifier, notification_type)
    )"); } catch (Exception $e) {}

    // Poker game night tables
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS poker_sessions (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        event_id        INTEGER NOT NULL UNIQUE,
        buyin_amount    INTEGER NOT NULL DEFAULT 2000,
        rebuy_amount    INTEGER NOT NULL DEFAULT 2000,
        addon_amount    INTEGER NOT NULL DEFAULT 1000,
        rebuy_allowed   INTEGER NOT NULL DEFAULT 1,
        addon_allowed   INTEGER NOT NULL DEFAULT 1,
        max_rebuys      INTEGER NOT NULL DEFAULT 0,
        rebuys_included INTEGER NOT NULL DEFAULT 0,
        addons_included INTEGER NOT NULL DEFAULT 0,
        addons_share_rebuys INTEGER NOT NULL DEFAULT 0,
        payout_round    INTEGER NOT NULL DEFAULT 0,
        rebuy_cutoff_level INTEGER NOT NULL DEFAULT 0,
        starting_chips  INTEGER NOT NULL DEFAULT 5000,
        num_tables      INTEGER NOT NULL DEFAULT 1,
        status          TEXT NOT NULL DEFAULT 'setup',
        notes           TEXT,
        created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}

    try { $pdo->exec("CREATE TABLE IF NOT EXISTS poker_players (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        session_id      INTEGER NOT NULL,
        user_id         INTEGER,
        display_name    TEXT NOT NULL,
        checked_in      INTEGER NOT NULL DEFAULT 0,
        bought_in       INTEGER NOT NULL DEFAULT 0,
        rebuys          INTEGER NOT NULL DEFAULT 0,
        addons          INTEGER NOT NULL DEFAULT 0,
        table_number    INTEGER,
        seat_number     INTEGER,
        eliminated      INTEGER NOT NULL DEFAULT 0,
        finish_position INTEGER,
        payout          INTEGER NOT NULL DEFAULT 0,
        notes           TEXT,
        created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (session_id) REFERENCES poker_sessions(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )"); } catch (Exception $e) {}

    try { $pdo->exec("CREATE TABLE IF NOT EXISTS poker_payouts (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        session_id   INTEGER NOT NULL,
        place        INTEGER NOT NULL,
        percentage   REAL NOT NULL,
        UNIQUE(session_id, place),
        FOREIGN KEY (session_id) REFERENCES poker_sessions(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}

    // Per-session activity log surfaced on the check-in screen (append-only,
    // hosts only). Tracks the full money/roster timeline: adds, buy-ins,
    // rebuys, add-ons, cash-in/out, eliminations, removals.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS poker_session_log (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        session_id   INTEGER NOT NULL,
        user_id      INTEGER,
        event_type   TEXT    NOT NULL,
        player_id    INTEGER,
        player_name  TEXT,
        amount       INTEGER,
        detail       TEXT    NOT NULL,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (session_id) REFERENCES poker_sessions(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_psl_session ON poker_session_log(session_id, id)"); } catch (Exception $e) {}
    // Per-player ledger "void": a manager can clear a bad money entry. The row is
    // kept (struck-through, tamper-evident) and its effect reversed on the player.
    try { $pdo->exec("ALTER TABLE poker_session_log ADD COLUMN voided INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_session_log ADD COLUMN voided_by INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_session_log ADD COLUMN voided_at DATETIME"); } catch (Exception $e) {}

    // Poker schema migrations
    try { $pdo->exec("ALTER TABLE events ADD COLUMN is_poker INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN game_type TEXT NOT NULL DEFAULT 'tournament'"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN cash_out INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN cash_in INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN rsvp TEXT DEFAULT NULL"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN removed INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN auto_assign_tables INTEGER NOT NULL DEFAULT 1"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN seats_per_table INTEGER NOT NULL DEFAULT 8"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN addon_chips INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Default addon_chips to starting_chips where still zero (first run after this migration)
    try { $pdo->exec("UPDATE poker_sessions SET addon_chips = starting_chips WHERE addon_chips = 0"); } catch (Exception $e) {}

    // Cash-game reconciliation: host tips collected (cents) and the actual cash
    // counted in the box at wrap-up (cents, NULL until counted).
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN tips INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN cash_counted INTEGER"); } catch (Exception $e) {}
    // The cash box's starting cash (cents): what the host had in it before the
    // first buy-in, kept on hand to make change and pay out. A new game starts
    // with the last amount its host saved (users.last_cash_float), copied in by
    // the trigger so every place that creates a game gets it.
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN cash_float INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN last_cash_float INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_poker_sessions_cash_float
        AFTER INSERT ON poker_sessions
        BEGIN
            UPDATE poker_sessions SET cash_float = COALESCE((SELECT u.last_cash_float FROM events e JOIN users u ON u.id = e.created_by
                                                             WHERE e.id = NEW.event_id), 0)
            WHERE id = NEW.id;
        END"); } catch (Exception $e) {}

    // One-shot: convert poker_players.addons from cents to a count.
    // Old semantics: each non-zero row held dollars (cents) of add-on taken.
    // New semantics: integer count of add-ons taken.
    try {
        if (get_setting('addons_migrated_to_count') !== '1') {
            $pdo->exec("UPDATE poker_players
                SET addons = CASE
                    WHEN addons = 0 THEN 0
                    ELSE MAX(1, addons / (SELECT CASE WHEN addon_amount > 0 THEN addon_amount ELSE 1 END FROM poker_sessions WHERE id = session_id))
                END
                WHERE addons > 0");
            set_setting('addons_migrated_to_count', '1');
        }
    } catch (Exception $e) {}

    // Per-user (optionally per-league) remembered poker session defaults.
    // A new event created by the same user auto-pre-fills from their last save.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS user_session_defaults (
        id                  INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id             INTEGER NOT NULL,
        league_id           INTEGER,
        game_type           TEXT    DEFAULT 'tournament',
        buyin_amount        INTEGER DEFAULT 2000,
        rebuy_amount        INTEGER DEFAULT 2000,
        addon_amount        INTEGER DEFAULT 1000,
        starting_chips      INTEGER DEFAULT 5000,
        addon_chips         INTEGER DEFAULT 5000,
        rebuy_allowed       INTEGER DEFAULT 1,
        addon_allowed       INTEGER DEFAULT 1,
        max_rebuys          INTEGER DEFAULT 0,
        rebuys_included     INTEGER DEFAULT 0,
        addons_included     INTEGER DEFAULT 0,
        addons_share_rebuys INTEGER DEFAULT 0,
        payout_round        INTEGER DEFAULT 0,
        rebuy_cutoff_level  INTEGER DEFAULT 0,
        num_tables          INTEGER DEFAULT 1,
        seats_per_table     INTEGER DEFAULT 8,
        auto_assign_tables  INTEGER DEFAULT 1,
        updated_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id)  REFERENCES users(id)   ON DELETE CASCADE,
        FOREIGN KEY (league_id) REFERENCES leagues(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    // SQLite treats NULLs as distinct in UNIQUE constraints, which breaks personal-scope upserts.
    // Two partial unique indexes handle the two cases cleanly.
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_usd_user_league ON user_session_defaults(user_id, league_id) WHERE league_id IS NOT NULL"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_usd_user_personal ON user_session_defaults(user_id) WHERE league_id IS NULL"); } catch (Exception $e) {}

    // Blind structure presets for poker timer
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS blind_presets (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        name        TEXT NOT NULL,
        created_by  INTEGER NOT NULL DEFAULT 0,
        is_default  INTEGER NOT NULL DEFAULT 0,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}

    // Personal vs global preset visibility (admin can create global presets visible to all users)
    try { $pdo->exec("ALTER TABLE blind_presets ADD COLUMN is_global INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE blind_presets ADD COLUMN league_id INTEGER"); } catch (Exception $e) {}
    // Copy-on-write event schedules: session_id NULL = library preset, non-NULL
    // = a private copy owned by that poker session (event_blinds.php). Local
    // copies never appear in library listings and die with their session.
    try { $pdo->exec("ALTER TABLE blind_presets ADD COLUMN session_id INTEGER"); } catch (Exception $e) {}

    try { $pdo->exec("CREATE TABLE IF NOT EXISTS blind_preset_levels (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        preset_id        INTEGER NOT NULL,
        level_number     INTEGER NOT NULL,
        small_blind      INTEGER NOT NULL,
        big_blind        INTEGER NOT NULL,
        ante             INTEGER NOT NULL DEFAULT 0,
        duration_minutes INTEGER NOT NULL DEFAULT 15,
        is_break         INTEGER NOT NULL DEFAULT 0,
        UNIQUE(preset_id, level_number),
        FOREIGN KEY (preset_id) REFERENCES blind_presets(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}

    // Payout structure presets (tournament payouts) — scoped like blind_presets
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS payout_structures (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        name        TEXT NOT NULL,
        created_by  INTEGER NOT NULL DEFAULT 0,
        is_default  INTEGER NOT NULL DEFAULT 0,
        is_global   INTEGER NOT NULL DEFAULT 0,
        league_id   INTEGER,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}

    try { $pdo->exec("CREATE TABLE IF NOT EXISTS payout_structure_places (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        structure_id  INTEGER NOT NULL,
        place         INTEGER NOT NULL,
        percentage    REAL NOT NULL,
        UNIQUE(structure_id, place),
        FOREIGN KEY (structure_id) REFERENCES payout_structures(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}

    // Seed a default payout structure (50/30/20) if none exists
    try {
        $has = (int)$pdo->query("SELECT COUNT(*) FROM payout_structures")->fetchColumn();
        if ($has === 0) {
            $pdo->exec("INSERT INTO payout_structures (name, created_by, is_default, is_global) VALUES ('50/30/20 payouts only', 0, 1, 1)");
            $sid = (int)$pdo->lastInsertId();
            $pdo->exec("INSERT INTO payout_structure_places (structure_id, place, percentage) VALUES ($sid, 1, 50.0), ($sid, 2, 30.0), ($sid, 3, 20.0)");
        }
    } catch (Exception $e) {}

    // Payout presets also capture the session-level reward recipe (bounty,
    // jackpot entry) so a freeroll/points/jackpot structure round-trips.
    // NULL = legacy structure that doesn't touch those settings on load.
    try { $pdo->exec("ALTER TABLE payout_structures ADD COLUMN bounty_amount INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE payout_structures ADD COLUMN bounty_points INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE payout_structures ADD COLUMN jackpot_amount INTEGER"); } catch (Exception $e) {}
    // Presets capture the Game tab too (buy-in, chips, rebuys/add-ons, tables)
    // as a JSON blob; NULL = legacy preset that leaves those settings alone.
    try { $pdo->exec("ALTER TABLE payout_structures ADD COLUMN game_config TEXT"); } catch (Exception $e) {}

    // ── Multi-reward payouts: points / entry tickets / prize labels / bounties ──
    // Per-place reward dimensions live beside the cash percentage on both the
    // preset places and the per-session copy (same DELETE+INSERT rewrite).
    try { $pdo->exec("ALTER TABLE payout_structure_places ADD COLUMN points INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE payout_structure_places ADD COLUMN ticket_cents INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE payout_structure_places ADD COLUMN prize_label TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_payouts ADD COLUMN points INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_payouts ADD COLUMN ticket_cents INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_payouts ADD COLUMN prize_label TEXT"); } catch (Exception $e) {}
    // Bounty config + satellite target on the session; bounty_amount is carved
    // out of buyin_amount (buyin stays the total collected per player).
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN bounty_amount INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN bounty_points INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN ticket_target_event_id INTEGER"); } catch (Exception $e) {}
    // Durable per-player reward record (recomputed by pk_apply_tournament_payouts,
    // same contract as payout); eliminated_by = poker_players.id of the KO-er.
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN points INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN bounties_won INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN bounty_cash INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN eliminated_by INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN bounty_amount INTEGER DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN bounty_points INTEGER DEFAULT 0"); } catch (Exception $e) {}

    // League progressive jackpots (Bad Beat / Royal Flush): funded by per-buy-in
    // carve-outs configured on tournament sessions, paid out via host-recorded
    // hits with per-recipient splits. Balance is cents; the log is append-only.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS league_jackpots (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        league_id    INTEGER NOT NULL,
        jackpot_type TEXT NOT NULL,
        balance      INTEGER NOT NULL DEFAULT 0,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(league_id, jackpot_type)
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS league_jackpot_log (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        jackpot_id   INTEGER NOT NULL,
        session_id   INTEGER,
        event_type   TEXT NOT NULL,
        player_name  TEXT,
        amount       INTEGER NOT NULL,
        detail       TEXT,
        created_by   INTEGER,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (jackpot_id) REFERENCES league_jackpots(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ljl_jackpot ON league_jackpot_log(jackpot_id, id)"); } catch (Exception $e) {}
    // Jackpot ledger corrections mirror the game ledger: entries are voided
    // (reversing their balance effect), never deleted.
    try { $pdo->exec("ALTER TABLE league_jackpot_log ADD COLUMN voided INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE league_jackpot_log ADD COLUMN voided_by INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE league_jackpot_log ADD COLUMN voided_at DATETIME"); } catch (Exception $e) {}
    // Per-buy-in jackpot contribution (cents), carved out of buyin_amount.
    // Single league fund; the hit type (bad beat / royal flush) is recorded on
    // the payout, not as separate pots.
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN jackpot_badbeat INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN jackpot_royal INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN jackpot_badbeat INTEGER DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN jackpot_royal INTEGER DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN jackpot_amount INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN jackpot_amount INTEGER DEFAULT 0"); } catch (Exception $e) {}
    // Jackpot is an OPTIONAL side entry (on top of the buy-in), tracked per player.
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN jackpot_in INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Collection modes: bounty and jackpot can each be baked into the buy-in
    // (everyone, carved/withheld) or an optional per-player side purchase.
    // Defaults preserve prior behavior: bounty baked, jackpot optional.
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN bounty_optional INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN jackpot_optional INTEGER NOT NULL DEFAULT 1"); } catch (Exception $e) {}
    // Rebuys and add-ons that come with the buy-in (v1.9.0): a player's first N
    // of each are part of the entry fee, recorded at $0 and not charged to the
    // pool (calc_pool).
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN rebuys_included INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN addons_included INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN rebuys_included INTEGER DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN addons_included INTEGER DEFAULT 0"); } catch (Exception $e) {}
    // Rebuy OR add-on (v1.9.0): the included rebuys are one allowance shared
    // with add-ons. A rebuy uses it first; an add-on is free only while some
    // of it is left (pk_addon_allowance, calc_pool).
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN addons_share_rebuys INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN addons_share_rebuys INTEGER DEFAULT 0"); } catch (Exception $e) {}
    // Round payouts (v1.25.0): cents each place's prize is rounded to (500 =
    // the nearest $5), 0 = exact. First place takes the difference, so the
    // prizes still add up to what the percentages assign (pk_payout_amounts).
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN payout_round INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN payout_round INTEGER DEFAULT 0"); } catch (Exception $e) {}
    // Rebuy cutoff (v1.9.0): no rebuys once the clock is past this blind level
    // (0 = all game). Enforced in checkin_dl.php update_rebuys, host override.
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN rebuy_cutoff_level INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN rebuy_cutoff_level INTEGER DEFAULT 0"); } catch (Exception $e) {}
    // Has a host ever saved Setup (or loaded a preset) for this session? Drives
    // the "this game isn't set up yet" prompt on the check-in console. It has to
    // be a flag, not a guess from the numbers: a $0 buy-in is a perfectly valid
    // freeroll, so sniffing values nags forever on a game that IS configured.
    // Backfill runs only on the ALTER's success path, i.e. exactly once, and
    // marks every pre-existing session as done — they predate the flag and no
    // host should be told an old game is unconfigured.
    try {
        $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN setup_saved INTEGER NOT NULL DEFAULT 0");
        $pdo->exec("UPDATE poker_sessions SET setup_saved = 1");
    } catch (Exception $e) {}
    // The house chip set: denominations paired with a colour, as JSON
    // [{"v":25,"c":"#ffffff"}, …]. Per session rather than global because a
    // deep-stack night and a turbo genuinely use different chips, and it rides
    // with a game preset so a recurring game does not re-enter it every week.
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN chip_set TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE payout_structures ADD COLUMN chip_set TEXT"); } catch (Exception $e) {}
    // Which preset this game was set up from. Nullable and deliberately NOT a
    // foreign key: the preset may be deleted later, and the game keeps running
    // on the settings it copied. The check-in Setup bar reads it to answer
    // "where did this game's setup come from, and have I changed it since?" —
    // before this, that state lived only in a JS variable and was forgotten on
    // every reload, so the bar always claimed "Custom (unsaved)".
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN preset_structure_id INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN bounty_in INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Rebuy re-entry support: when an eliminated player rebuys back in, the
    // knockout is BANKED on the eliminator (they physically collected the
    // bounty) before the live eliminated_by link is cleared; the re-entering
    // player's head-bounty is marked claimed so it can't pay out twice.
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN bounties_banked INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN bounty_cash_banked INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN bounty_claimed INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN bounty_optional INTEGER DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE user_session_defaults ADD COLUMN jackpot_optional INTEGER DEFAULT 1"); } catch (Exception $e) {}
    // One-shot merge of the short-lived split funds (badbeat/royal) into the
    // single 'main' fund per league; log rows follow their fund.
    try {
        if (get_setting('jackpot_merged_single', '') !== '1') {
            $pdo->exec("UPDATE poker_sessions SET jackpot_amount = COALESCE(jackpot_badbeat,0) + COALESCE(jackpot_royal,0) WHERE COALESCE(jackpot_amount,0) = 0");
            $pdo->exec("UPDATE user_session_defaults SET jackpot_amount = COALESCE(jackpot_badbeat,0) + COALESCE(jackpot_royal,0) WHERE COALESCE(jackpot_amount,0) = 0");
            $leagues = $pdo->query("SELECT DISTINCT league_id FROM league_jackpots WHERE jackpot_type != 'main'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($leagues as $lid) {
                $sum = (int)$pdo->query("SELECT COALESCE(SUM(balance),0) FROM league_jackpots WHERE league_id = " . (int)$lid)->fetchColumn();
                $pdo->prepare("INSERT INTO league_jackpots (league_id, jackpot_type, balance) VALUES (?, 'main', 0)
                               ON CONFLICT(league_id, jackpot_type) DO NOTHING")->execute([(int)$lid]);
                $mainId = (int)$pdo->query("SELECT id FROM league_jackpots WHERE league_id = " . (int)$lid . " AND jackpot_type = 'main'")->fetchColumn();
                $pdo->prepare("UPDATE league_jackpot_log SET jackpot_id = ? WHERE jackpot_id IN (SELECT id FROM league_jackpots WHERE league_id = ? AND jackpot_type != 'main')")
                    ->execute([$mainId, (int)$lid]);
                $pdo->prepare("UPDATE league_jackpots SET balance = ? WHERE id = ?")->execute([$sum, $mainId]);
                $pdo->prepare("DELETE FROM league_jackpots WHERE league_id = ? AND jackpot_type != 'main'")->execute([(int)$lid]);
            }
            set_setting('jackpot_merged_single', '1');
        }
    } catch (Exception $e) {}

    // Entry tickets: a funded seat at a specific target event, issued at Finish
    // Game from a place with ticket_cents > 0. ('tickets' is taken by support.)
    // target FK is SET NULL so cancelling the target orphans the ticket for the
    // host to re-target or convert to cash rather than silently deleting it.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS poker_entry_tickets (
        id                  INTEGER PRIMARY KEY AUTOINCREMENT,
        source_session_id   INTEGER NOT NULL,
        source_place        INTEGER,
        player_id           INTEGER NOT NULL,
        user_id             INTEGER,
        display_name        TEXT NOT NULL,
        target_event_id     INTEGER,
        value_cents         INTEGER NOT NULL,
        status              TEXT NOT NULL DEFAULT 'issued',
        redeemed_session_id INTEGER,
        redeemed_player_id  INTEGER,
        issued_at           DATETIME DEFAULT CURRENT_TIMESTAMP,
        resolved_at         DATETIME,
        resolved_by         INTEGER,
        FOREIGN KEY (source_session_id) REFERENCES poker_sessions(id) ON DELETE CASCADE,
        FOREIGN KEY (target_event_id)   REFERENCES events(id) ON DELETE SET NULL
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pet_target ON poker_entry_tickets(target_event_id, status)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pet_source ON poker_entry_tickets(source_session_id)"); } catch (Exception $e) {}

    try { $pdo->exec("CREATE TABLE IF NOT EXISTS timer_state (
        id                     INTEGER PRIMARY KEY AUTOINCREMENT,
        session_id             INTEGER NOT NULL UNIQUE,
        preset_id              INTEGER,
        current_level          INTEGER NOT NULL DEFAULT 1,
        time_remaining_seconds INTEGER NOT NULL DEFAULT 900,
        is_running             INTEGER NOT NULL DEFAULT 0,
        remote_key             TEXT,
        started_at             DATETIME,
        updated_at             DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (session_id) REFERENCES poker_sessions(id) ON DELETE CASCADE,
        FOREIGN KEY (preset_id) REFERENCES blind_presets(id) ON DELETE SET NULL
    )"); } catch (Exception $e) {}

    // Send to TV (tv.php / tv_send.php / tv_dl.php): a TV browser shows a short
    // code and polls with its secret until a host binds a game to the code.
    // One-shot: the row is deleted when the TV collects its link. No foreign
    // key on session_id on purpose, so deleting a game never trips over a
    // pairing; a stale one points at nothing and the TV just keeps waiting.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS tv_pairings (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        code       TEXT    NOT NULL,
        secret     TEXT    NOT NULL UNIQUE,
        session_id INTEGER,
        target     TEXT,
        paired_by  INTEGER,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        paired_at  DATETIME
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tv_pairings_code ON tv_pairings(code)"); } catch (Exception $e) {}
    // 'button' for a DealerButton's pairing (v1.42.1); NULL for a TV.
    try { $pdo->exec("ALTER TABLE tv_pairings ADD COLUMN device TEXT"); } catch (Exception $e) {}

    // DealerButtons paired to an account (v1.42.1, _button.php). The button
    // holds a long token; only its hash is kept. token_hash stays NULL from
    // the host's claim until the button collects its token on its next poll.
    // Remove in Settings sets revoked_at rather than deleting the row.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS button_devices (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id      INTEGER NOT NULL,
        name         TEXT    NOT NULL,
        token_hash   TEXT    UNIQUE,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_seen_at DATETIME,
        last_ip      TEXT,
        revoked_at   DATETIME,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_button_devices_user ON button_devices(user_id)"); } catch (Exception $e) {}

    // When a game started and finished (v1.42.1), for a paired button's choice
    // of game: the most recently started of several being played, and "Game
    // over" for half an hour after one finishes. Kept by a trigger rather than
    // by each writer, because six places change a session's status (the
    // console, auto-finish on the last knockout, reopen, FinalTable's start
    // and finish, and the API through the console bridge). Reopening a game
    // clears finished_at and keeps started_at. A game already running when
    // this lands has no started_at; the button falls back to its clock's.
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN started_at DATETIME"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE poker_sessions ADD COLUMN finished_at DATETIME"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_poker_sessions_status_times
        AFTER UPDATE OF status ON poker_sessions
        WHEN NEW.status IS NOT OLD.status
        BEGIN
            UPDATE poker_sessions SET
                started_at  = CASE WHEN NEW.status = 'active' AND started_at IS NULL THEN datetime('now') ELSE started_at END,
                finished_at = CASE WHEN NEW.status = 'finished' THEN datetime('now') ELSE NULL END
            WHERE id = NEW.id;
        END"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE timer_state ADD COLUMN commanded_at DATETIME"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE timer_state ADD COLUMN prev_state TEXT"); } catch (Exception $e) {}  // one-deep undo: pre-command {l,r,run,ts} JSON
    try { $pdo->exec("ALTER TABLE timer_state ADD COLUMN user_id INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE timer_state ADD COLUMN warning_seconds INTEGER NOT NULL DEFAULT 60"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE timer_state ADD COLUMN alarm_sound TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE timer_state ADD COLUMN start_sound TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE timer_state ADD COLUMN warning_sound TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE timer_state ADD COLUMN theme_id INTEGER"); } catch (Exception $e) {}
    // Which Tournament Timer layout this game's display shows (event_display.php):
    // a saved timer_layouts row (layout_id) OR a built-in key (layout_builtin,
    // e.g. 'classic') — built-ins aren't rows, so binding one stores its key
    // instead of forcing a pointless library copy. At most one is set.
    try { $pdo->exec("ALTER TABLE timer_state ADD COLUMN layout_id INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE timer_state ADD COLUMN layout_builtin TEXT"); } catch (Exception $e) {}
    // Opt-in: this game's Timer button opens the Tournament Timer instead
    // of the classic timer (switch lives in Setup → Blinds).
    try { $pdo->exec("ALTER TABLE timer_state ADD COLUMN use_beta INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Game presets also carry the blind schedule + timer settings, so loading
    // one restores the ENTIRE setup: JSON blobs, NULL = legacy preset.
    try { $pdo->exec("ALTER TABLE payout_structures ADD COLUMN blind_levels TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE payout_structures ADD COLUMN timer_config TEXT"); } catch (Exception $e) {}

    // Timer themes (visual customization of the timer screen). Scope mirrors blind_presets:
    // personal / league / global / default. Properties stored as a JSON blob so the schema
    // can evolve (new themable props) without ALTERs.
    // Tournament Timer layouts: a layout is a JSON tree of rows/columns/cells (see
    // TOURNAMENT_TIMER.md). Same scoping columns as timer_themes; `layout` is the
    // sanitized JSON document (pk_layout_sanitize() in timer_layouts_dl.php).
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS timer_layouts (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        name        TEXT NOT NULL,
        created_by  INTEGER NOT NULL DEFAULT 0,
        is_global   INTEGER NOT NULL DEFAULT 0,
        league_id   INTEGER,
        layout      TEXT NOT NULL DEFAULT '{}',
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}

    try { $pdo->exec("CREATE TABLE IF NOT EXISTS timer_themes (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        name        TEXT NOT NULL,
        created_by  INTEGER NOT NULL DEFAULT 0,
        is_default  INTEGER NOT NULL DEFAULT 0,
        is_global   INTEGER NOT NULL DEFAULT 0,
        league_id   INTEGER,
        properties  TEXT NOT NULL DEFAULT '{}',
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}

    try {
        $has = (int)$pdo->query("SELECT COUNT(*) FROM timer_themes")->fetchColumn();
        if ($has === 0) {
            // Default theme shipped with fresh installs. Snapshot of the curated
            // layout — green/teal gradient background, panels positioned for a
            // tournament table. Edit in the timer's theme editor and re-seed if you
            // want a different look out of the box.
            $defaultPropsJson = <<<'JSON'
{
  "background": {
    "type": "gradient",
    "color": "#0f172a",
    "gradient": { "from": "#008000", "to": "#004040", "angle": 130 },
    "image_url": ""
  },
  "elements": {
    "event_name":    { "visible": true,  "color": "#ffffff", "scale": 1,    "pos": { "x": 50,    "y": 6.4 } },
    "player_count":  { "visible": true,  "color": "#94a3b8", "scale": 1,    "pos": { "x": 5.6,   "y": 35.1 } },
    "pool_total":    { "visible": true,  "color": "#94a3b8", "scale": 1,    "pos": { "x": 5.6,   "y": 31.7 } },
    "level_label":   { "visible": true,  "color": "#94a3b8", "scale": 1,    "pos": { "x": 50,    "y": 23.4 } },
    "blinds":        { "visible": true,  "color": "#ffffff", "scale": 1,    "pos": { "x": 50,    "y": 33.9 } },
    "clock":         { "visible": true,  "color_green": "#22c55e", "color_yellow": "#fbbf24", "color_red": "#ef4444",
                       "scale": 1, "warning_seconds": 120, "critical_seconds": 30, "pos": { "x": 50, "y": 57.9 } },
    "paused_label":  { "visible": true,  "color": "#ff0000", "scale": 6,    "pos": { "x": 50,    "y": 57.9 },
                       "letter_spacing": "wider", "font": "serif", "bold": true, "italic": true, "uppercase": false },
    "next_level":    { "visible": true,  "color": "#94a3b8", "scale": 1,    "pos": { "x": 50,    "y": 82.1 } },
    "avg_stack":     { "visible": true,  "color": "#94a3b8", "scale": 1.1,  "pos": { "x": 4.5,   "y": 8.3 } },
    "payouts":       { "visible": true,  "color": "#94a3b8", "scale": 1.55, "pos": { "x": 90.8,  "y": 13.7 } },
    "qr":            { "visible": true,                       "scale": 1.1, "pos": { "x": 93.8,  "y": 91.7 } },
    "image":         { "visible": false, "url": "",           "scale": 1,    "pos": { "x": 50,    "y": 50 } },
    "rebuys":        { "visible": true,  "color": "#94a3b8", "scale": 1,    "pos": { "x": 4.5,   "y": 28.3 } },
    "chips_in_play": { "visible": true,  "color": "#94a3b8", "scale": 1,    "pos": { "x": 5.9,   "y": 24.9 } },
    "next_break":    { "visible": true,  "color": "#94a3b8", "scale": 1,    "pos": { "x": 7.5,   "y": 21.9 } },
    "streaming":     { "visible": false, "scale": 1,         "url": "",    "pos": { "x": 15.9,  "y": 88.0 } }
  },
  "tray": { "bg_color": "#1e293b", "button_color": "#e2e8f0", "accent_color": "#2563eb" }
}
JSON;
            $stmt = $pdo->prepare("INSERT INTO timer_themes (name, created_by, is_default, is_global, properties) VALUES ('Default', 0, 1, 1, ?)");
            $stmt->execute([$defaultPropsJson]);
        }
    } catch (Exception $e) {}

    // Walk-up QR registration token per event
    try { $pdo->exec("ALTER TABLE events ADD COLUMN walkin_token TEXT"); } catch (Exception $e) {}

    // Rate-limit table for walk-up registration submissions
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS walkin_attempts (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        ip         TEXT    NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}

    // Phone/WhatsApp verification codes for registration
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS phone_verifications (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id    INTEGER NOT NULL,
        code_hash  TEXT    NOT NULL,
        method     TEXT    NOT NULL DEFAULT 'sms',
        expires_at DATETIME NOT NULL,
        used       INTEGER NOT NULL DEFAULT 0,
        attempts   INTEGER NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )"); } catch (Exception $e) {}

    // Track which verification method the user chose at registration
    try { $pdo->exec("ALTER TABLE users ADD COLUMN verification_method TEXT NOT NULL DEFAULT 'email'"); } catch (Exception $e) {}

    // Subscription tier scaffolding. Values: 'Free', 'Personal', 'League', 'OriginalSupporters'.
    // tier_source examples: 'manual', 'stripe', 'comp', 'os_backfill'. NULL on Free defaults.
    // tier_granted_by = admin user id when set via the admin UI, NULL for self-paid.
    // tier_expires_at = NULL means never expires (Free, OS, manual grants).
    try { $pdo->exec("ALTER TABLE users ADD COLUMN tier TEXT NOT NULL DEFAULT 'Free'"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN tier_expires_at DATETIME"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN tier_source TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN tier_granted_by INTEGER"); } catch (Exception $e) {}

    // Per-user timezone preference. NULL = follow site timezone (the default).
    try { $pdo->exec("ALTER TABLE users ADD COLUMN timezone TEXT"); } catch (Exception $e) {}

    // ─── Opt-in Multi-Factor Authentication (per user) ─────────────────────────
    // mfa_method: 'totp' (authenticator app) or 'sms'. mfa_totp_secret holds the
    // base32 TOTP secret, stored ENCRYPTED via encrypt_value() (decrypt on read).
    try { $pdo->exec("ALTER TABLE users ADD COLUMN mfa_enabled INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN mfa_method TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN mfa_totp_secret TEXT"); } catch (Exception $e) {}
    // Whether the user has dismissed (or acted on) the "enable two-factor" dashboard
    // banner. 0 = still show the nudge (any MFA-less user); set to 1 on dismiss or enable.
    try { $pdo->exec("ALTER TABLE users ADD COLUMN mfa_offer_dismissed INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Tournament Timer opt-in. Deliberately nullable: NULL = never answered (the
    // check-in console asks ONCE), 1 = new games default to the layout
    // display, 0 = classic. Applied at timer-row creation, so a game's own
    // Setup switch always wins afterwards.
    try { $pdo->exec("ALTER TABLE users ADD COLUMN beta_timer INTEGER"); } catch (Exception $e) {}
    // v1.34.0: light / dark appearance. NULL = follow the device (auto).
    try { $pdo->exec("ALTER TABLE users ADD COLUMN theme TEXT"); } catch (Exception $e) {}
    // v1.36.0: one row per message a host sends to an event's guests (a host
    // message, a poll, the text commands MSG and REMIND), from the site, the
    // API or a text. The two daily caps in svc/messages.php count these; cron
    // drops rows after 7 days.
    $pdo->exec("CREATE TABLE IF NOT EXISTS host_sends (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        event_id   INTEGER NOT NULL,
        user_id    INTEGER NOT NULL,
        kind       TEXT    NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_host_sends_user ON host_sends(user_id, created_at)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_host_sends_event ON host_sends(event_id, created_at)"); } catch (Exception $e) {}
    // v1.38.0: one-time confirmation codes for the API's and connected apps'
    // risky actions (gn_confirm() in svc/common.php).
    $pdo->exec("CREATE TABLE IF NOT EXISTS confirm_codes (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        code_hash  TEXT    NOT NULL UNIQUE,
        user_id    INTEGER NOT NULL,
        token_id   INTEGER,
        action     TEXT    NOT NULL,
        target     TEXT    NOT NULL,
        expires_at DATETIME NOT NULL,
        used_at    DATETIME
    )");
    // v1.38.0: the refresh token a connection used before its latest rotation.
    // Presented again, it means a copy is in someone else's hands: the
    // connection is ended (oauth/token.php).
    try { $pdo->exec("ALTER TABLE api_tokens ADD COLUMN prev_refresh_hash TEXT"); } catch (Exception $e) {}
    // v1.37.0: how a reset link was sent (email, sms, whatsapp). A reset finished
    // from an emailed link proves the inbox, so it verifies the address.
    try { $pdo->exec("ALTER TABLE password_resets ADD COLUMN channel TEXT"); } catch (Exception $e) {}
    // How many guests the send went to: the delivery limit adds these up.
    try { $pdo->exec("ALTER TABLE host_sends ADD COLUMN recipients INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // How many of those went out as a text (SMS or WhatsApp), added by the
    // dispatcher as each queued notice is sent: per-host usage for any future
    // paid tier, where texts cost money and email does not.
    try { $pdo->exec("ALTER TABLE host_sends ADD COLUMN texts INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // v1.35.0, one-shot: a guest linked to an account keeps no email or phone on
    // the invite row. Saves used to copy the account's own details there, and
    // the host's guest list then showed them, so anyone who could save an event
    // could read any account's address by typing its username. Delivery to a
    // linked guest reads the account at send time, so nothing is lost. Rows whose
    // account no longer exists keep theirs (delivery falls back to the row).
    try {
        if (get_setting('invite_account_contact_cleared', '') !== '1') {
            $pdo->exec("UPDATE event_invites SET email = NULL, phone = NULL
                        WHERE user_id IS NOT NULL AND user_id IN (SELECT id FROM users)
                          AND (email IS NOT NULL OR phone IS NOT NULL)");
            set_setting('invite_account_contact_cleared', '1');
        }
    } catch (Exception $e) {}
    // Highest TOTP time-step this user has already authenticated with. Used to
    // reject reuse of a still-valid code within its window (one-time use per step).
    try { $pdo->exec("ALTER TABLE users ADD COLUMN mfa_totp_last_step INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Account self-service (v1.12.4). session_epoch is bumped by every password
    // change or reset; a session still carrying the old value is signed out on
    // its next request (current_user()). pending_email is a new address that
    // takes effect only when the confirmation link sent to it is used
    // (verify_email.php), so an account can never be pointed at an address its
    // holder does not control.
    try { $pdo->exec("ALTER TABLE users ADD COLUMN session_epoch INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN pending_email TEXT"); } catch (Exception $e) {}

    // Single-use MFA recovery codes (shown once at enable time; sha256-hashed at rest).
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS mfa_recovery_codes (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id    INTEGER NOT NULL,
        code_hash  TEXT    NOT NULL,
        used       INTEGER NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_mfa_recovery_user ON mfa_recovery_codes(user_id)"); } catch (Exception $e) {}

    // ─── Leagues ───────────────────────────────────────────────
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS leagues (
        id                 INTEGER PRIMARY KEY AUTOINCREMENT,
        name               TEXT    NOT NULL,
        description        TEXT,
        owner_id           INTEGER NOT NULL,
        default_visibility TEXT    NOT NULL DEFAULT 'league',
        approval_mode      TEXT    NOT NULL DEFAULT 'manual',
        is_hidden          INTEGER NOT NULL DEFAULT 0,
        invite_code        TEXT    UNIQUE,
        created_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (owner_id) REFERENCES users(id)
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_leagues_owner  ON leagues(owner_id)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_leagues_hidden ON leagues(is_hidden)"); } catch (Exception $e) {}

    try { $pdo->exec("CREATE TABLE IF NOT EXISTS league_members (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        league_id  INTEGER NOT NULL,
        user_id    INTEGER NOT NULL,
        role       TEXT    NOT NULL DEFAULT 'member',
        joined_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (league_id, user_id),
        FOREIGN KEY (league_id) REFERENCES leagues(id),
        FOREIGN KEY (user_id)   REFERENCES users(id)
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_league_members_user   ON league_members(user_id)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_league_members_league ON league_members(league_id)"); } catch (Exception $e) {}

    try { $pdo->exec("CREATE TABLE IF NOT EXISTS league_join_requests (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        league_id    INTEGER NOT NULL,
        user_id      INTEGER NOT NULL,
        message      TEXT,
        status       TEXT    NOT NULL DEFAULT 'pending',
        requested_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        decided_at   DATETIME,
        decided_by   INTEGER,
        UNIQUE (league_id, user_id, status),
        FOREIGN KEY (league_id) REFERENCES leagues(id),
        FOREIGN KEY (user_id)   REFERENCES users(id)
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_join_requests_league ON league_join_requests(league_id, status)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_join_requests_user   ON league_join_requests(user_id, status)"); } catch (Exception $e) {}

    // ─── Public read-only API keys (one key = one bound league_id) ────────────
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS api_keys (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        key_hash     TEXT    NOT NULL UNIQUE,
        label        TEXT    NOT NULL,
        league_id    INTEGER NOT NULL,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_used_at DATETIME,
        revoked_at   DATETIME,
        FOREIGN KEY (league_id) REFERENCES leagues(id)
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS api_request_log (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        key_id     INTEGER,
        ip         TEXT,
        method     TEXT,
        path       TEXT,
        status     INTEGER,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_api_log_key_time ON api_request_log(key_id, created_at)"); } catch (Exception $e) {}
    // ─── Connected apps: relying parties for the sign-in bridge (connect.php) ──
    // One row per external app that may receive a signed identity token. The
    // base_url is the only place a token may be redirected to; the slug is the
    // token's audience. The signing keypair itself lives in site_settings
    // (sso_private_pem, encrypted / sso_public_pem), not here.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS sso_apps (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        slug         TEXT    NOT NULL UNIQUE,
        name         TEXT    NOT NULL,
        base_url     TEXT    NOT NULL,
        enabled      INTEGER NOT NULL DEFAULT 1,
        created_by   INTEGER,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_used_at DATETIME
    )"); } catch (Exception $e) {}
    // FinalTable: the bearer key a connected app takes on POST /api/games and
    // the control routes. Stored ENCRYPTED via encrypt_value() and read with
    // decrypt_value() (the users.mfa_totp_secret pattern). NULL = the app is
    // paired for sign-in only; a poker event cannot be played online there
    // until an admin pastes a key on the Connected Apps page.
    try { $pdo->exec("ALTER TABLE sso_apps ADD COLUMN api_key TEXT"); } catch (Exception $e) {}
    // One FinalTable game per online event (the poker_sessions UNIQUE habit).
    // "Set up again" after a finish or a cancel replaces the row: a new game,
    // a new webhook secret. last_status is the newest clock/heartbeat/ending
    // payload FinalTable sent; last_read caches GET /api/games/:id so a page
    // full of viewers polling costs one outbound call per ten seconds.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS finaltable_games (
        id                INTEGER PRIMARY KEY AUTOINCREMENT,
        event_id          INTEGER NOT NULL UNIQUE,
        app_id            INTEGER NOT NULL,
        game_id           TEXT    NOT NULL,
        code              TEXT,
        rail              TEXT,
        join_url          TEXT,
        rail_url          TEXT,
        webhook_secret    TEXT    NOT NULL,
        status            TEXT    NOT NULL DEFAULT 'registering',
        outcome           TEXT,
        reason            TEXT,
        last_status       TEXT,
        last_event_at     DATETIME,
        last_heartbeat_at DATETIME,
        last_read         TEXT,
        last_read_at      DATETIME,
        started_at        DATETIME,
        ended_at          DATETIME,
        created_by        INTEGER,
        created_at        DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
        FOREIGN KEY (app_id)   REFERENCES sso_apps(id)
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ft_games_game ON finaltable_games(game_id)"); } catch (Exception $e) {}
    // Who was sent to that game, as a JSON list of account ids. The receiver
    // writes results for these people and nobody else: a signed delivery
    // naming an id that never went would otherwise have this side make the
    // account a player, and an approved invite beside it. NULL on a game set
    // up before this column existed, which means "do not check" - a table
    // already running must keep recording its results.
    try { $pdo->exec("ALTER TABLE finaltable_games ADD COLUMN roster TEXT"); } catch (Exception $e) {}
    // Every delivery FinalTable has made, keyed (game, delivery id). The INSERT
    // is the lock: a UNIQUE failure is a retry of one already handled, answered
    // 200 and dropped. Heartbeats carry delivery_id NULL and never land here.
    // Pruned by cron.php at 30 days.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS finaltable_deliveries (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        game_id     TEXT    NOT NULL,
        delivery_id INTEGER NOT NULL,
        event       TEXT,
        received_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(game_id, delivery_id)
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ft_deliveries_received ON finaltable_deliveries(received_at)"); } catch (Exception $e) {}
    // Per-key permission scopes. Comma-separated; existing keys default to 'read' so
    // adding write endpoints (e.g. POST /api/v1/users) cannot be exercised by an old
    // sister-site key without an explicit re-mint.
    try { $pdo->exec("ALTER TABLE api_keys ADD COLUMN scopes TEXT NOT NULL DEFAULT 'read'"); } catch (Exception $e) {}
    // Personal API tokens (API v2, v1.26.0). Where an api_keys row belongs to a
    // league and acts as its owner, a token belongs to a PERSON and can do what
    // that person can do on the site. Stored as sha256 of the whole token
    // ("gnp_" + 64 hex), shown once at minting. client_id / expires_at /
    // refresh_hash are for tokens issued through the OAuth sign-in; a token
    // minted by hand in Settings leaves them NULL and does not expire.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS api_tokens (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id      INTEGER NOT NULL,
        token_hash   TEXT    NOT NULL UNIQUE,
        label        TEXT    NOT NULL DEFAULT '',
        scopes       TEXT    NOT NULL DEFAULT 'read',
        client_id    INTEGER,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_used_at DATETIME,
        expires_at   DATETIME,
        refresh_hash TEXT,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_api_tokens_user ON api_tokens(user_id)"); } catch (Exception $e) {}
    // api_request_log rows made with a personal token carry token_id (key_id NULL).
    try { $pdo->exec("ALTER TABLE api_request_log ADD COLUMN token_id INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_api_request_log_token ON api_request_log(token_id, created_at)"); } catch (Exception $e) {}
    // OAuth sign-in for assistants (v1.30.0). An app such as Claude that connects
    // to /mcp sends the person here to sign in and say what it may do, instead
    // of the person copying a token. oauth_clients is who has asked: either
    // registered itself (kind 'dcr', client_id is a random string we issued)
    // or identified by a URL whose document we fetched (kind 'cimd', client_id
    // IS that URL). oauth_codes are the short-lived, single-use codes the
    // consent page hands back. The tokens themselves are api_tokens rows with
    // client_id set, so everything that revokes, limits and logs a personal
    // token does the same for these.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS oauth_clients (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        client_id     TEXT    NOT NULL UNIQUE,
        kind          TEXT    NOT NULL DEFAULT 'dcr',
        client_name   TEXT    NOT NULL DEFAULT '',
        redirect_uris TEXT    NOT NULL DEFAULT '[]',
        created_ip    TEXT,
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        fetched_at    DATETIME
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS oauth_codes (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        code_hash      TEXT    NOT NULL UNIQUE,
        client_pk      INTEGER NOT NULL,
        user_id        INTEGER NOT NULL,
        redirect_uri   TEXT    NOT NULL,
        code_challenge TEXT    NOT NULL,
        scopes         TEXT    NOT NULL,
        resource       TEXT    NOT NULL,
        expires_at     DATETIME NOT NULL,
        used_at        DATETIME,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    // For a token issued through the sign-in: when its refresh token stops
    // being good (pushed forward each time it is used).
    try { $pdo->exec("ALTER TABLE api_tokens ADD COLUMN refresh_expires_at DATETIME"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_api_tokens_refresh ON api_tokens(refresh_hash)"); } catch (Exception $e) {}
    // Replays of a POST that carried an Idempotency-Key (API v2, v1.27.0): the
    // first answer is kept for a day and handed back, so a client that never
    // saw it (a dropped connection, a retrying agent) cannot create a second
    // event by asking again.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS api_idempotency (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        token_id   INTEGER NOT NULL,
        idem_key   TEXT    NOT NULL,
        path       TEXT    NOT NULL,
        status     INTEGER NOT NULL,
        body       TEXT    NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (token_id, idem_key, path)
    )"); } catch (Exception $e) {}
    // One-shot: prune any pre-existing revoked api_keys rows. Revoke now hard-deletes,
    // so legacy soft-revoked rows would just sit invisible forever. Guarded by a
    // site_setting flag so it runs once and then no-ops on every db_init thereafter.
    try {
        if (get_setting('api_keys_revoked_pruned', '') !== '1') {
            $pdo->exec('DELETE FROM api_keys WHERE revoked_at IS NOT NULL');
            set_setting('api_keys_revoked_pruned', '1');
        }
    } catch (Exception $e) {}

    // One-shot: clean FK orphans accumulated while SQLite FK enforcement was off.
    // From this commit on, get_db() sets PRAGMA foreign_keys = ON, but existing
    // orphans need to be cleared once. Order matters: clean leaves before parents
    // so cascades don't fight us.
    try {
        if (get_setting('fk_orphan_cleanup_v1', '') !== '1') {
            // Dead blind preset levels (114 on prod at deploy time)
            $pdo->exec('DELETE FROM blind_preset_levels WHERE preset_id NOT IN (SELECT id FROM blind_presets)');
            // timer_state with dead preset → null out (FK declares ON DELETE SET NULL anyway)
            $pdo->exec('UPDATE timer_state SET preset_id = NULL WHERE preset_id IS NOT NULL AND preset_id NOT IN (SELECT id FROM blind_presets)');
            // timer_state with dead session → delete (FK declares ON DELETE CASCADE)
            $pdo->exec('DELETE FROM timer_state WHERE session_id NOT IN (SELECT id FROM poker_sessions)');
            // Dead poker_sessions → delete (cascades into players/payouts/timer_state)
            $pdo->exec('DELETE FROM poker_sessions WHERE event_id NOT IN (SELECT id FROM events)');
            // poker_players pointing at deleted users → null the FK, keep history (display_name + removed)
            $pdo->exec('UPDATE poker_players SET user_id = NULL, removed = 1 WHERE user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM users)');
            // activity_log: NOT NULL FK to users; only option is delete (rows would be 90d-pruned anyway)
            $pdo->exec('DELETE FROM activity_log WHERE user_id NOT IN (SELECT id FROM users)');
            // user_session_defaults pointing at dead users or leagues
            $pdo->exec('DELETE FROM user_session_defaults WHERE user_id NOT IN (SELECT id FROM users) OR league_id NOT IN (SELECT id FROM leagues)');
            set_setting('fk_orphan_cleanup_v1', '1');
        }
    } catch (Exception $e) {
        error_log('fk_orphan_cleanup_v1 failed: ' . $e->getMessage());
    }

    // Drop pending_notifications.event_id FK. cancel_event rows are queued for
    // events that are about to be deleted; the drain handles missing events via
    // the payload fallback (title/start_date). With FK enforcement now ON, the
    // FK prevents this design from working and 500s any event delete that has
    // un-drained queued notifications (the common case under load).
    try {
        $fkRows = $pdo->query("PRAGMA foreign_key_list(pending_notifications)")->fetchAll();
        if (!empty($fkRows)) {
            $pdo->exec("BEGIN");
            $pdo->exec("ALTER TABLE pending_notifications RENAME TO pending_notifications_old");
            $pdo->exec("CREATE TABLE pending_notifications (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                event_id        INTEGER NOT NULL,
                username        TEXT    NOT NULL,
                notify_type     TEXT    NOT NULL DEFAULT 'invite',
                created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
                attempted_at    DATETIME,
                attempts        INTEGER NOT NULL DEFAULT 0,
                scheduled_for   DATETIME,
                payload         TEXT,
                occurrence_date TEXT
            )");
            $pdo->exec("INSERT INTO pending_notifications
                           (id, event_id, username, notify_type, created_at,
                            attempted_at, attempts, scheduled_for, payload, occurrence_date)
                        SELECT id, event_id, username, notify_type, created_at,
                               attempted_at, COALESCE(attempts, 0), scheduled_for, payload, occurrence_date
                        FROM pending_notifications_old");
            $pdo->exec("DROP TABLE pending_notifications_old");
            // Indexes are dropped along with the table; re-create them.
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pending_notifications_unsent ON pending_notifications(attempted_at) WHERE attempted_at IS NULL");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pending_notifications_scheduled ON pending_notifications(scheduled_for) WHERE attempted_at IS NULL");
            $pdo->exec("COMMIT");
        }
    } catch (Exception $e) {
        try { $pdo->exec("ROLLBACK"); } catch (Exception $e2) {}
        error_log('pending_notifications FK migration failed: ' . $e->getMessage());
    }

    // Drop the FK on timer_state.session_id. Standalone timer (no event_id) inserts
    // rows with a negative sentinel session_id (-user_id for logged-in users, or
    // -crc32(php_session_id) for guests) so a single user/visitor gets one persistent
    // timer without needing a real poker_sessions row. With FK enforcement now ON,
    // those inserts fail and /timer.php 500s for every standalone visit. Keep the
    // preset_id FK (positive real IDs with ON DELETE SET NULL — that one's fine).
    try {
        $fkRows = $pdo->query("PRAGMA foreign_key_list(timer_state)")->fetchAll();
        $hasSessionFk = false;
        foreach ($fkRows as $fk) {
            if (($fk['table'] ?? '') === 'poker_sessions') { $hasSessionFk = true; break; }
        }
        if ($hasSessionFk) {
            $pdo->exec("BEGIN");
            $pdo->exec("ALTER TABLE timer_state RENAME TO timer_state_old");
            $pdo->exec("CREATE TABLE timer_state (
                id                     INTEGER PRIMARY KEY AUTOINCREMENT,
                session_id             INTEGER NOT NULL UNIQUE,
                preset_id              INTEGER,
                current_level          INTEGER NOT NULL DEFAULT 1,
                time_remaining_seconds INTEGER NOT NULL DEFAULT 900,
                is_running             INTEGER NOT NULL DEFAULT 0,
                remote_key             TEXT,
                started_at             DATETIME,
                updated_at             DATETIME DEFAULT CURRENT_TIMESTAMP,
                commanded_at           DATETIME,
                user_id                INTEGER,
                warning_seconds        INTEGER NOT NULL DEFAULT 60,
                alarm_sound            TEXT,
                start_sound            TEXT,
                warning_sound          TEXT,
                FOREIGN KEY (preset_id) REFERENCES blind_presets(id) ON DELETE SET NULL
            )");
            $pdo->exec("INSERT INTO timer_state (id, session_id, preset_id, current_level,
                            time_remaining_seconds, is_running, remote_key, started_at,
                            updated_at, commanded_at, user_id, warning_seconds,
                            alarm_sound, start_sound, warning_sound)
                        SELECT id, session_id, preset_id, current_level,
                               time_remaining_seconds, is_running, remote_key, started_at,
                               updated_at, commanded_at, user_id,
                               COALESCE(warning_seconds, 60),
                               alarm_sound, start_sound, warning_sound
                        FROM timer_state_old");
            $pdo->exec("DROP TABLE timer_state_old");
            $pdo->exec("COMMIT");
        }
    } catch (Exception $e) {
        try { $pdo->exec("ROLLBACK"); } catch (Exception $e2) {}
        error_log('timer_state FK migration failed: ' . $e->getMessage());
    }

    // Drop the FK on activity_log.user_id. Anonymous events (register_attempt,
    // failed_login, password_reset_request, walkin_rsvp, API calls, ...) write
    // user_id=0 as a "no real user" sentinel; with FK enforcement now ON, those
    // inserts fail and crash the request. The admin log viewer already treats
    // user_id=0 as anonymous via LEFT JOIN ... AND a.user_id != 0.
    try {
        $fkRows = $pdo->query("PRAGMA foreign_key_list(activity_log)")->fetchAll();
        if (!empty($fkRows)) {
            $pdo->exec("BEGIN");
            $pdo->exec("ALTER TABLE activity_log RENAME TO activity_log_old");
            $pdo->exec("CREATE TABLE activity_log (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id    INTEGER NOT NULL,
                action     TEXT    NOT NULL,
                ip         TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                severity   TEXT    NOT NULL DEFAULT 'info'
            )");
            $pdo->exec("INSERT INTO activity_log (id, user_id, action, ip, created_at, severity)
                        SELECT id, user_id, action, ip, created_at,
                               COALESCE(severity, 'info')
                        FROM activity_log_old");
            $pdo->exec("DROP TABLE activity_log_old");
            $pdo->exec("COMMIT");
        }
    } catch (Exception $e) {
        try { $pdo->exec("ROLLBACK"); } catch (Exception $e2) {}
        error_log('activity_log FK migration failed: ' . $e->getMessage());
    }

    // Event visibility + league linkage
    try { $pdo->exec("ALTER TABLE events ADD COLUMN league_id  INTEGER"); } catch (Exception $e) {}
    // In-app notification inbox: one row per notification per registered
    // recipient, written by the dispatcher alongside the email/SMS send. This is
    // the durable history behind the nav bell; outbound channel prefs never
    // suppress it. Pruned at 90 days by cron.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS user_notifications (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id     INTEGER NOT NULL,
        event_id    INTEGER,
        notify_type TEXT    NOT NULL,
        subject     TEXT    NOT NULL,
        body        TEXT,
        link        TEXT,
        is_read     INTEGER NOT NULL DEFAULT 0,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_notif ON user_notifications(user_id, is_read, id)"); } catch (Exception $e) {}
    // Web Push subscriptions: one row per browser/device a user enabled
    // notifications on. endpoint is the push-service URL (unique per browser);
    // p256dh/auth are the client keys for RFC 8291 payload encryption. Rows
    // are pruned when the push service answers 404/410 (subscription revoked).
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id     INTEGER NOT NULL,
        endpoint    TEXT    NOT NULL UNIQUE,
        p256dh      TEXT    NOT NULL,
        auth        TEXT    NOT NULL,
        label       TEXT,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_used   DATETIME,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_push_subs_user ON push_subscriptions(user_id)"); } catch (Exception $e) {}
    // "No thanks" on the browser-notifications opt-in prompt (footer card).
    // Same pattern as mfa_offer_dismissed: server-side and permanent; the
    // prompt's "Not now" is a 30-day localStorage snooze instead.
    try { $pdo->exec("ALTER TABLE users ADD COLUMN push_prompt_dismissed INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Per-category outbound notification preferences (JSON; absent key = enabled).
    try { $pdo->exec("ALTER TABLE users ADD COLUMN notify_prefs TEXT"); } catch (Exception $e) {}
    // Profile photo path ('/uploads/<name>'); NULL = show a colored initial.
    try { $pdo->exec("ALTER TABLE users ADD COLUMN avatar_path TEXT"); } catch (Exception $e) {}

    // Per-contact invite channel: when a contact has both an email and a phone,
    // the owner picks which one invites go to ('email' or 'sms'). Registered
    // users' own preferred_contact still wins once they have an account.
    try { $pdo->exec("ALTER TABLE user_contacts ADD COLUMN invite_via TEXT NOT NULL DEFAULT 'email'"); } catch (Exception $e) {}

    // Direct messages: conversations + participants. 1:1 threads carry a
    // pair_key ('minId:maxId', UNIQUE — NULLs are distinct so groups don't
    // collide); groups have pair_key NULL, is_group=1, optional title. All
    // per-member state (cleared watermark for soft delete, read pointer,
    // presence heartbeat, outbound-alert stamp) lives on dm_participants.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS dm_conversations (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        is_group        INTEGER NOT NULL DEFAULT 0,
        title           TEXT,
        created_by      INTEGER,
        pair_key        TEXT UNIQUE,
        last_message_at DATETIME,
        created_at      DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS dm_participants (
        id                INTEGER PRIMARY KEY AUTOINCREMENT,
        conversation_id   INTEGER NOT NULL,
        user_id           INTEGER NOT NULL,
        cleared_before_id INTEGER NOT NULL DEFAULT 0,
        last_read_msg_id  INTEGER NOT NULL DEFAULT 0,
        last_seen_at      DATETIME,
        last_alert_at     DATETIME,
        joined_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (conversation_id, user_id),
        FOREIGN KEY (conversation_id) REFERENCES dm_conversations(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id)         REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_dm_part_user ON dm_participants(user_id, conversation_id)"); } catch (Exception $e) {}

    // One-shot migration from the v0.2036 pair-based schema (user_a_id/user_b_id
    // with per-side a_*/b_* columns) to the participant model. Detected by the
    // old column; rebuilds dm_conversations and seeds two participant rows per
    // pair, converting read_at history into per-member read pointers.
    try {
        $dmCols = $pdo->query("PRAGMA table_info(dm_conversations)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (in_array('user_a_id', $dmCols, true)) {
            // FKs OFF for the rebuild: dm_messages references dm_conversations
            // with ON DELETE CASCADE, and DROP TABLE performs an implicit
            // DELETE that would cascade-wipe every message. (PRAGMA cannot
            // change inside a transaction, so it brackets the BEGIN/COMMIT.)
            $pdo->exec("PRAGMA foreign_keys=OFF");
            $pdo->exec("BEGIN");
            $pdo->exec("CREATE TABLE dm_conversations_new (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                is_group        INTEGER NOT NULL DEFAULT 0,
                title           TEXT,
                created_by      INTEGER,
                pair_key        TEXT UNIQUE,
                last_message_at DATETIME,
                created_at      DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
            $pdo->exec("INSERT INTO dm_conversations_new (id, is_group, title, created_by, pair_key, last_message_at, created_at)
                        SELECT id, 0, NULL, NULL, user_a_id || ':' || user_b_id, last_message_at, created_at
                        FROM dm_conversations");
            foreach ([['a', 'b'], ['b', 'a']] as [$me, $them]) {
                $pdo->exec("INSERT OR IGNORE INTO dm_participants
                            (conversation_id, user_id, cleared_before_id, last_read_msg_id, last_seen_at, last_alert_at, joined_at)
                            SELECT c.id, c.user_{$me}_id, c.{$me}_cleared_before_id,
                                   COALESCE((SELECT MAX(m.id) FROM dm_messages m
                                             WHERE m.conversation_id = c.id
                                               AND m.sender_id = c.user_{$them}_id
                                               AND m.read_at IS NOT NULL), 0),
                                   c.{$me}_last_seen_at, c.{$me}_last_alert_at, c.created_at
                            FROM dm_conversations c");
            }
            $pdo->exec("DROP TABLE dm_conversations");
            $pdo->exec("ALTER TABLE dm_conversations_new RENAME TO dm_conversations");
            $pdo->exec("COMMIT");
            $pdo->exec("PRAGMA foreign_keys=ON");
        }
    } catch (Exception $e) {
        try { $pdo->exec("ROLLBACK"); } catch (Exception $e2) {}
        try { $pdo->exec("PRAGMA foreign_keys=ON"); } catch (Exception $e2) {}
        error_log('dm participant migration failed: ' . $e->getMessage());
    }
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS dm_messages (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        conversation_id INTEGER NOT NULL,
        sender_id       INTEGER NOT NULL,
        body            TEXT    NOT NULL,
        created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
        read_at         DATETIME,
        FOREIGN KEY (conversation_id) REFERENCES dm_conversations(id) ON DELETE CASCADE,
        FOREIGN KEY (sender_id)       REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    // A picture attached to a message (v1.13.0): the basename of a file under
    // uploads/dm/. A message may carry a picture and no text (body = '').
    try { $pdo->exec("ALTER TABLE dm_messages ADD COLUMN attachment TEXT"); } catch (Exception $e) {}
    // A picture on an event or post comment (v1.13.0): a basename under uploads/comments/.
    try { $pdo->exec("ALTER TABLE comments ADD COLUMN attachment TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_dm_msg_conv   ON dm_messages(conversation_id, id)"); } catch (Exception $e) {}
    // Emoji reactions on a message (v1.54.0): one per person per message,
    // from the allow-list in _dm.php (DM_REACTIONS). react_rev goes up on every
    // add, swap or removal in a conversation, so the thread's 4-second poll can
    // tell "nothing changed" from one number and fetch the reactions only then.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS dm_reactions (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        message_id INTEGER NOT NULL,
        user_id    INTEGER NOT NULL,
        emoji      TEXT    NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (message_id, user_id),
        FOREIGN KEY (message_id) REFERENCES dm_messages(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id)    REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_dm_react_user ON dm_reactions(user_id, created_at)"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE dm_conversations ADD COLUMN react_rev INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Event chat: a group conversation bound to an event. Membership is synced
    // from the roster (host + approved RSVP-yes registered guests + managers)
    // on open/send; one chat per event (partial unique index).
    try { $pdo->exec("ALTER TABLE dm_conversations ADD COLUMN event_id INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_dm_conv_event ON dm_conversations(event_id) WHERE event_id IS NOT NULL"); } catch (Exception $e) {}
    // Manually-added members of an event chat (guests of the chat, not the
    // event): the roster sync must not remove them.
    try { $pdo->exec("ALTER TABLE dm_participants ADD COLUMN manual_add INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // A remember-me secret is changed in place on every return visit. The one
    // it replaced stays good until the new one is used, and is answered with
    // that same new one (consume_remember_cookie()): its hash, and the new
    // secret sealed under a key only the old secret gives.
    try { $pdo->exec("ALTER TABLE remember_tokens ADD COLUMN prev_hash TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE remember_tokens ADD COLUMN prev_next TEXT"); } catch (Exception $e) {}

    // The newest message a member's last email/text alert was about, so "newer
    // than what I was told about" is an id comparison (dm_alert_drain()).
    // The fill runs once, with the ALTER: everything already alerted, and
    // everything older than the old 10-minute wait plus a sweep, counts as
    // handled, so the first run of the quick alerts cannot re-send old ones.
    try {
        $pdo->exec("ALTER TABLE dm_participants ADD COLUMN last_alert_msg_id INTEGER NOT NULL DEFAULT 0");
        $pdo->exec("UPDATE dm_participants SET last_alert_msg_id = COALESCE((
                        SELECT MAX(m.id) FROM dm_messages m
                        WHERE m.conversation_id = dm_participants.conversation_id
                          AND m.created_at <= COALESCE(dm_participants.last_alert_at, datetime('now', '-15 minutes'))
                    ), 0)");
    } catch (Exception $e) {}

    // Support tickets: the first ticket_messages row is the description;
    // is_admin_reply snapshots the sender's role at write time so display
    // stays correct if roles change later.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS tickets (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id    INTEGER NOT NULL,
        subject    TEXT    NOT NULL,
        status     TEXT    NOT NULL DEFAULT 'open',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS ticket_messages (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        ticket_id       INTEGER NOT NULL,
        user_id         INTEGER NOT NULL,
        is_admin_reply  INTEGER NOT NULL DEFAULT 0,
        body            TEXT    NOT NULL,
        screenshot_path TEXT,
        created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tickets_user ON tickets(user_id, status)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ticket_msgs  ON ticket_messages(ticket_id, id)"); } catch (Exception $e) {}

    // League seasons: manager-defined date windows for standings + champions.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS league_seasons (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        league_id   INTEGER NOT NULL,
        name        TEXT    NOT NULL,
        start_date  TEXT    NOT NULL,
        end_date    TEXT    NOT NULL,
        created_by  INTEGER,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (league_id) REFERENCES leagues(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE events ADD COLUMN visibility TEXT NOT NULL DEFAULT 'invitees_only'"); } catch (Exception $e) {}
    // Any pre-existing events were created under the old "everything public" model — keep them public.
    try { $pdo->exec("UPDATE events SET visibility='public' WHERE visibility IS NULL OR visibility=''"); } catch (Exception $e) {}
    // Leagues no longer support public default_visibility — coerce any stragglers to 'league'.
    try { $pdo->exec("UPDATE leagues SET default_visibility='league' WHERE default_visibility <> 'league'"); } catch (Exception $e) {}

    // ─── League pending contacts ───────────────────────────────────────────
    // Allow league_members rows that represent a pending contact (no user account yet).
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN contact_name  TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN contact_email TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN contact_phone TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN invited_by    INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN invited_at    DATETIME"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN invite_token  TEXT"); } catch (Exception $e) {}
    // A pending row that is an invitation to one specific account (v1.12.6):
    // only that account may accept it (league_invite.php), and the row carries
    // only what the inviter typed, never the account's own details.
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN invited_user_id INTEGER"); } catch (Exception $e) {}
    // The name this league knows a member by (v1.13.0): set by an owner or
    // manager, seen by every member beside the screen name. Filled from the
    // typed contact_name when a pending row links to an account.
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN known_as TEXT"); } catch (Exception $e) {}

    // Relax user_id NOT NULL if still present (SQLite can't drop NOT NULL directly).
    try {
        $info = $pdo->query("PRAGMA table_info(league_members)")->fetchAll();
        $needs_rebuild = false;
        foreach ($info as $col) {
            if ($col['name'] === 'user_id' && (int)$col['notnull'] === 1) { $needs_rebuild = true; break; }
        }
        if ($needs_rebuild) {
            $pdo->exec("BEGIN");
            $pdo->exec("ALTER TABLE league_members RENAME TO league_members_old");
            $pdo->exec("CREATE TABLE league_members (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                league_id INTEGER NOT NULL,
                user_id INTEGER,
                role TEXT NOT NULL DEFAULT 'member',
                joined_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                contact_name  TEXT,
                contact_email TEXT,
                contact_phone TEXT,
                invited_by    INTEGER,
                invited_at    DATETIME,
                invite_token  TEXT,
                invited_user_id INTEGER,
                known_as      TEXT,
                FOREIGN KEY (league_id) REFERENCES leagues(id),
                FOREIGN KEY (user_id)   REFERENCES users(id)
            )");
            $pdo->exec("INSERT INTO league_members
                        (id, league_id, user_id, role, joined_at, contact_name, contact_email, contact_phone, invited_by, invited_at, invite_token, invited_user_id, known_as)
                        SELECT id, league_id, user_id, role, joined_at, contact_name, contact_email, contact_phone, invited_by, invited_at, invite_token, invited_user_id, known_as
                        FROM league_members_old");
            $pdo->exec("DROP TABLE league_members_old");
            $pdo->exec("COMMIT");
        }
    } catch (Exception $e) {
        try { $pdo->exec("ROLLBACK"); } catch (Exception $e2) {}
    }

    // When a pending contact was last sent a reminder of their invitation
    // (v1.52.0, UTC). With invited_at it keeps a bulk resend from reaching
    // anyone twice in a day (gn_league_invite_route() in svc/leagues.php).
    // Added after the rebuild above, which would not carry it.
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN last_resent_at DATETIME"); } catch (Exception $e) {}
    // How that reminder went: email | text | both | whatsapp, or failed (the
    // provider refused it). Shown on the pending row.
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN last_resent_via TEXT"); } catch (Exception $e) {}
    // Tell the owner (and whoever added them) when someone joins (v1.53.4,
    // issue 164). On by default; the switch is on the league's Settings tab.
    try { $pdo->exec("ALTER TABLE leagues ADD COLUMN notify_joins INTEGER NOT NULL DEFAULT 1"); } catch (Exception $e) {}
    // How a league shows its members (v1.58.0): 0 screen name first with the
    // known-as name in a small tag (the default), 1 known-as name first with
    // the screen name in the tag, 2 the known-as name only. Owner's choice.
    try { $pdo->exec("ALTER TABLE leagues ADD COLUMN known_as_first INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Emoji reactions on posts and on their replies (issue 199), one per
    // person, from the same allow-list as chats (DM_REACTIONS_* in _dm.php).
    // They go with the post, the reply or the account. Nobody is told.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS post_reactions (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        post_id    INTEGER NOT NULL,
        user_id    INTEGER NOT NULL,
        emoji      TEXT    NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (post_id, user_id),
        FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS comment_reactions (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        comment_id INTEGER NOT NULL,
        user_id    INTEGER NOT NULL,
        emoji      TEXT    NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (comment_id, user_id),
        FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id)    REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_post_react_user ON post_reactions(user_id, created_at)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_comment_react_user ON comment_reactions(user_id, created_at)"); } catch (Exception $e) {}
    // Replies to a post (issue 199): one row per post and person who has been
    // told about a reply or muted the post. muted: Mute replies on the post.
    // last_sent_at: the last email or text about this post; within the hour
    // after it, replies go to the bell only and are counted in unsent, and
    // cron sends one "N new replies" once the hour is up (_post_social.php).
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS post_reply_watch (
        post_id      INTEGER NOT NULL,
        user_id      INTEGER NOT NULL,
        muted        INTEGER NOT NULL DEFAULT 0,
        last_sent_at DATETIME,
        unsent       INTEGER NOT NULL DEFAULT 0,
        last_comment_id INTEGER,
        PRIMARY KEY (post_id, user_id),
        FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_post_reply_unsent ON post_reply_watch(unsent, last_sent_at)"); } catch (Exception $e) {}
    // Members can invite people (issues 150 and 181): the owner's switch, off
    // by default; owners and managers can always. Each member who can invite
    // has their own link (league_members.ref_code, made on first use), so a
    // join or a join request records who brought the person in (referred_by,
    // a user id). Regenerating the league's link clears every ref_code.
    try { $pdo->exec("ALTER TABLE leagues ADD COLUMN members_can_invite INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN ref_code TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN referred_by INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE league_join_requests ADD COLUMN referred_by INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_league_members_ref ON league_members(ref_code) WHERE ref_code IS NOT NULL"); } catch (Exception $e) {}

    // Telling a league's members about a post (v1.53.0, issue 174). A post is
    // sent at most once: notified_at (UTC) is set when the owner or a manager
    // sends it, with who sent it and to how many. Each person it goes to is a
    // row in league_post_sends, sent in the background by league_post_drain()
    // (_league_post_notify.php): result is sent | muted (an account that
    // turned League news off: bell only) | bell (an account with no email or
    // text to send to: bell only) | queued (the mail server was down; the
    // email waits in email_retry_queue) | skipped (no way to reach a person
    // without an account) | failed | dropped (the post or the person was gone
    // by the time it was their turn).
    try { $pdo->exec("ALTER TABLE posts ADD COLUMN notified_at DATETIME"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE posts ADD COLUMN notified_by INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE posts ADD COLUMN notified_count INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS league_post_sends (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        post_id          INTEGER NOT NULL,
        league_member_id INTEGER NOT NULL,
        user_id          INTEGER,
        host_send_id     INTEGER,
        created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
        attempted_at     DATETIME,
        result           TEXT,
        FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_league_post_sends ON league_post_sends(post_id, league_member_id)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_league_post_sends_due ON league_post_sends(attempted_at) WHERE attempted_at IS NULL"); } catch (Exception $e) {}

    // (Re-)create indexes. The prior non-unique user/league indexes are fine.
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_league_members_user   ON league_members(user_id)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_league_members_league ON league_members(league_id)"); } catch (Exception $e) {}
    // Replace old non-conditional UNIQUE(league_id, user_id) with one that ignores NULL user_id.
    try { $pdo->exec("DROP INDEX IF EXISTS sqlite_autoindex_league_members_1"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_league_members_user ON league_members(league_id, user_id) WHERE user_id IS NOT NULL"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_league_members_contact_email ON league_members(league_id, LOWER(contact_email)) WHERE user_id IS NULL AND contact_email IS NOT NULL"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_league_members_invite_token ON league_members(invite_token) WHERE invite_token IS NOT NULL"); } catch (Exception $e) {}

    // Deduplicate event_invites (keep the row with the lowest sort_order or lowest id)
    try {
        $pdo->exec("DELETE FROM event_invites WHERE id NOT IN (
            SELECT MIN(id) FROM event_invites GROUP BY event_id, LOWER(username), COALESCE(occurrence_date, '')
        )");
    } catch (Exception $e) {}
    // Unique index on (event_id, username, occurrence_date) to prevent future duplicates
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_event_invites_user ON event_invites(event_id, LOWER(username), COALESCE(occurrence_date, ''))"); } catch (Exception $e) {}

    // Enforce case-insensitive uniqueness on users.username at the DB layer.
    // The inline UNIQUE on the column is byte-sensitive, so "Jeremy" and "jeremy"
    // could coexist even though every app-layer lookup treats them as the same user.
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_users_username_nocase ON users (username COLLATE NOCASE)"); } catch (Exception $e) {}

    // Calendar's main month/week query filters by start_date and end_date. Without
    // these indexes the planner full-scans events on every page load.
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_events_start_date ON events(start_date)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_events_end_date   ON events(end_date) WHERE end_date IS NOT NULL"); } catch (Exception $e) {}

    // Per-event waitlist toggle (default ON for backwards compat)
    try { $pdo->exec("ALTER TABLE events ADD COLUMN waitlist_enabled INTEGER NOT NULL DEFAULT 1"); } catch (Exception $e) {}

    // ─── Per-user personal contacts (Issue #14) ────────────────────────
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS user_contacts (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        owner_user_id   INTEGER NOT NULL,
        linked_user_id  INTEGER,
        contact_name    TEXT    NOT NULL,
        contact_email   TEXT,
        contact_phone   TEXT,
        notes           TEXT,
        created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (owner_user_id)  REFERENCES users(id),
        FOREIGN KEY (linked_user_id) REFERENCES users(id)
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_contacts_owner  ON user_contacts(owner_user_id)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_contacts_linked ON user_contacts(linked_user_id) WHERE linked_user_id IS NOT NULL"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_user_contacts_email ON user_contacts(owner_user_id, LOWER(contact_email)) WHERE contact_email IS NOT NULL AND contact_email <> ''"); } catch (Exception $e) {}

    // Pending notifications queue (invite emails sent async by cron, not inline on save)
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS pending_notifications (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        event_id     INTEGER NOT NULL,
        username     TEXT    NOT NULL,
        notify_type  TEXT    NOT NULL DEFAULT 'invite',
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        attempted_at DATETIME,
        attempts     INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY (event_id) REFERENCES events(id)
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pending_notifications_unsent ON pending_notifications(attempted_at) WHERE attempted_at IS NULL"); } catch (Exception $e) {}

    // Unified queue columns: scheduled_for (NULL = send ASAP), payload (JSON for type-specific data),
    // occurrence_date (for per-occurrence reminders/cancellations on recurring events).
    try { $pdo->exec("ALTER TABLE pending_notifications ADD COLUMN scheduled_for DATETIME"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE pending_notifications ADD COLUMN payload TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE pending_notifications ADD COLUMN occurrence_date TEXT"); } catch (Exception $e) {}
    // The account a queued row is addressed to. Set when the row is queued (the
    // caller's id, or the invite row's host-made link); the dispatcher never
    // resolves the username to an account. NULL = a typed-in invitee with no
    // account, reached through the contact details on the invite row.
    try { $pdo->exec("ALTER TABLE pending_notifications ADD COLUMN user_id INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pending_notifications_scheduled ON pending_notifications(scheduled_for) WHERE attempted_at IS NULL"); } catch (Exception $e) {}
    // Per-event reads (the Invites panel's 4 s poll, the message history page)
    // walked the whole table before this index.
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pending_notifications_event ON pending_notifications(event_id)"); } catch (Exception $e) {}

    // ─── In-app help bubbles ("ghost bubble" hints) ─────────────────────
    // Admin-authored tips shown as a small floating/anchored chat bubble on
    // selected screens. One row per tip; screen_key is the page basename.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS help_bubbles (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        screen_key      TEXT    NOT NULL,
        title           TEXT,
        body            TEXT    NOT NULL,
        anchor_selector TEXT,
        sort_order      INTEGER NOT NULL DEFAULT 0,
        enabled         INTEGER NOT NULL DEFAULT 1,
        created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at      DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_help_bubbles_screen ON help_bubbles(screen_key, sort_order, id)"); } catch (Exception $e) {}

    // One row = "this user has dismissed help for this screen" (hidden until reset).
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS user_help_dismissed (
        user_id      INTEGER NOT NULL,
        screen_key   TEXT    NOT NULL,
        dismissed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, screen_key),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    // Optional step/group index: tips sharing the same bubble_index appear together
    // as one step. NULL = the tip is its own step (default, backward-compatible).
    try { $pdo->exec("ALTER TABLE help_bubbles ADD COLUMN bubble_index INTEGER"); } catch (Exception $e) {}

    // "Always show" pin: a pinned bubble reappears every visit even after the
    // user dismisses the screen's help with the X (X only closes it for that
    // page view). Pinned bubbles are never written to the dismissal table.
    try { $pdo->exec("ALTER TABLE help_bubbles ADD COLUMN always_show INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // hosts_only: shown only to someone who can manage the page's event (or,
    // off an event page, someone who may create events). The event page is
    // read by guests too, and a tip about Manage Game pointed at a button a
    // guest does not have floats in the corner saying nothing useful.
    try { $pdo->exec("ALTER TABLE help_bubbles ADD COLUMN hosts_only INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}

    // Per-BUBBLE dismissal (replaces the per-screen user_help_dismissed table,
    // which is kept but no longer read). Tracking by bubble id means tips added
    // after a user dismissed a screen still auto-show for them.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS user_help_bubble_dismissed (
        user_id      INTEGER NOT NULL,
        bubble_id    INTEGER NOT NULL,
        dismissed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, bubble_id),
        FOREIGN KEY (user_id)   REFERENCES users(id)        ON DELETE CASCADE,
        FOREIGN KEY (bubble_id) REFERENCES help_bubbles(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}

    // One-shot: convert old screen-level dismissals to per-bubble rows so prior
    // dismissals keep meaning "dismissed what existed at the time".
    try {
        if (get_setting('help_dismissals_migrated', '') !== '1') {
            $pdo->exec("INSERT OR IGNORE INTO user_help_bubble_dismissed (user_id, bubble_id)
                        SELECT d.user_id, b.id FROM user_help_dismissed d
                        JOIN help_bubbles b ON b.screen_key = d.screen_key");
            set_setting('help_dismissals_migrated', '1');
        }
    } catch (Exception $e) {}

    // The first-event tour: help bubbles on the two host-only screens a
    // first-time host crosses after the home page's "Your first game night"
    // card (_first_night.php). Shipped with the code so a fresh install has
    // them, seeded once and keyed on the title per screen, so an admin's
    // later edits or deletions stand. Enabled, one step each, pinned to the
    // controls they explain. Not on the event page: guests see that screen
    // too, and a host-only tip with nothing to point at floats in the corner.
    try {
        if (get_setting('help_first_event_tips_v1', '') !== '1') {
            $tips = [
                ['event_edit', 'Start with a title and a date',
                 "Everything else can wait. Poker is on, so the buy-in, tables and seats are already here to tweak, and the time starts at 7:00 PM.",
                 '#eTitle', 1],
                ['event_edit', 'Invite anyone by name',
                 "+ Add Name takes a name and an email or phone; nobody needs an account. People you have invited before show up under All users on the left.",
                 '#eAddNameBtn', 2],
                ['event_edit', 'Two ways to save',
                 "Add Event saves quietly. Once guests are on the list, Save & Send Invites beside it sends every invitation as you save. You can also send later from the event page.",
                 '#eSubmitBtn', 3],
                ['checkin', 'Set the game up first',
                 "Buy-in, chips, rebuys, blinds and payouts live under Setup. Save the game and the Timer button is ready.",
                 '#setupBtn', 1],
                ['checkin', 'Then the clock',
                 "Timer puts the tournament clock on the big screen. Its guide, under Help, covers layouts, casting to phones and sounds.",
                 '#timerLink', 2],
            ];
            $has = $pdo->prepare('SELECT 1 FROM help_bubbles WHERE screen_key = ? AND title = ?');
            $ins = $pdo->prepare('INSERT INTO help_bubbles (screen_key, title, body, anchor_selector, sort_order, enabled) VALUES (?, ?, ?, ?, ?, 1)');
            foreach ($tips as $t) {
                $has->execute([$t[0], $t[1]]);
                if (!db_val($has)) $ins->execute($t);
            }
            set_setting('help_first_event_tips_v1', '1');
        }
    } catch (Exception $e) {}

    // v2 (1.8.11): the three event_edit tips reworded to match the page (Poker
    // follows the last event, the header reads All Users, the phone has no
    // left) and the save tip anchored to the phone's own save button as well.
    // Only a tip whose body is still the v1 text is touched: an admin's edit
    // stands, as the v1 seed promised.
    try {
        if (get_setting('help_first_event_tips_v2', '') !== '1') {
            $v2 = [
                ['Start with a title and a date',
                 "Everything else can wait. Poker is on, so the buy-in, tables and seats are already here to tweak, and the time starts at 7:00 PM.",
                 "Everything else can wait. With Poker on, the buy-in, tables and seats are here to tweak, and the time starts at 7:00 PM.",
                 '#eTitle'],
                ['Invite anyone by name',
                 "+ Add Name takes a name and an email or phone; nobody needs an account. People you have invited before show up under All users on the left.",
                 "+ Add Name takes a name and an email or phone; nobody needs an account. People you have invited before show up under All Users (beside this list on a computer, above it on a phone).",
                 '#eAddNameBtn'],
                ['Two ways to save',
                 "Add Event saves quietly. Once guests are on the list, Save & Send Invites beside it sends every invitation as you save. You can also send later from the event page.",
                 "Add Event saves quietly. Once guests are on the list it reads Save without sending, and Save & Send beside it sends every invitation as you save. You can also send later from the event page.",
                 '#eSubmitBtn, .edit-actions-mobile [data-save="quiet"]'],
            ];
            $upd = $pdo->prepare('UPDATE help_bubbles SET body = ?, anchor_selector = ? WHERE screen_key = ? AND title = ? AND body = ?');
            foreach ($v2 as $t) $upd->execute([$t[2], $t[3], 'event_edit', $t[0], $t[1]]);
            set_setting('help_first_event_tips_v2', '1');
        }
    } catch (Exception $e) {}

    // v3 (1.14.5): the phone editor regrouped. All Users is a full-screen sheet
    // behind + Add from users there, and the phone's quiet save button reads
    // Add Event / Save. Same rule as v2: only a body still at the v2 text moves.
    try {
        if (get_setting('help_first_event_tips_v3', '') !== '1') {
            $v3 = [
                ['Invite anyone by name',
                 "+ Add Name takes a name and an email or phone; nobody needs an account. People you have invited before show up under All Users (beside this list on a computer, above it on a phone).",
                 "+ Add Name takes a name and an email or phone; nobody needs an account. People you have invited before show up under All Users: beside this list on a computer, or behind + Add from users on a phone."],
                ['Two ways to save',
                 "Add Event saves quietly. Once guests are on the list it reads Save without sending, and Save & Send beside it sends every invitation as you save. You can also send later from the event page.",
                 "Add Event saves quietly. Once guests are on the list it reads Save without sending on a computer, and Save & Send beside it sends every invitation as you save. You can also send later from the event page."],
            ];
            $upd = $pdo->prepare('UPDATE help_bubbles SET body = ? WHERE screen_key = ? AND title = ? AND body = ?');
            foreach ($v3 as $t) $upd->execute([$t[2], 'event_edit', $t[0], $t[1]]);
            set_setting('help_first_event_tips_v3', '1');
        }
    } catch (Exception $e) {}

    // The seeded site default was named "Standard (50/30/20)" when presets
    // held only a payout split. The preset bar now sits above every Setup tab
    // and a preset can carry the whole game, so on the Blinds tab that name
    // read as a blind choice (a host's report, 2026-10-21). The seed still
    // holds only the split, so say so. Only the untouched seed is renamed: an
    // admin who renamed it, or saved a whole game into it, keeps theirs.
    try {
        if (get_setting('default_preset_renamed_v1', '') !== '1') {
            $pdo->exec("UPDATE payout_structures SET name = '50/30/20 payouts only'
                         WHERE name = 'Standard (50/30/20)' AND created_by = 0
                           AND game_config IS NULL AND blind_levels IS NULL AND timer_config IS NULL");
            set_setting('default_preset_renamed_v1', '1');
        }
    } catch (Exception $e) {}

    // v1.12.8: cron_token, waha_api_key and vapid_private_pem joined
    // ENCRYPTED_SETTINGS. A value stored before that is plain text, which
    // get_setting() still reads; re-saving it once writes the encrypted form.
    try {
        if (get_setting('settings_encrypted_v2', '') !== '1') {
            foreach (['cron_token', 'waha_api_key', 'vapid_private_pem'] as $k) {
                $raw = $pdo->prepare('SELECT value FROM site_settings WHERE key = ?');
                $raw->execute([$k]);
                $v = $raw->fetchColumn();
                $raw->closeCursor();
                if ($v !== false && $v !== '' && !str_starts_with((string)$v, 'enc:')) set_setting($k, (string)$v);
            }
            set_setting('settings_encrypted_v2', '1');
        }
    } catch (Exception $e) {}

    // The event page's two tips, hosts only: Manage Game and Message guests
    // are the host's buttons, and a guest reading the same page must not be
    // told about controls they do not have. Same seeding rules as above.
    try {
        if (get_setting('help_event_page_tips_v1', '') !== '1') {
            $tips = [
                ['event', 'This is where the night runs from',
                 "Manage Game holds the players, buy-ins, blinds, payouts and the clock. Set the game up there before the first hand.",
                 'a[href^="/checkin.php?event_id="]', 1],
                ['event', 'Tell everyone where',
                 "Message guests sends the address and final details to everyone at once, by whatever each of them uses.",
                 'button[data-act="openEventMsgModal"]', 2],
            ];
            $has = $pdo->prepare('SELECT 1 FROM help_bubbles WHERE screen_key = ? AND title = ?');
            $ins = $pdo->prepare('INSERT INTO help_bubbles (screen_key, title, body, anchor_selector, sort_order, enabled, hosts_only) VALUES (?, ?, ?, ?, ?, 1, 1)');
            foreach ($tips as $t) {
                $has->execute([$t[0], $t[1]]);
                if (!db_val($has)) $ins->execute($t);
            }
            set_setting('help_event_page_tips_v1', '1');
        }
    } catch (Exception $e) {}

    // ─── Event polls (host → Yes/Maybe invitees; counts shown, voters never) ──
    // Votes are stored linked to a recipient (enables change-vote, double-vote
    // prevention, and turnout display) but the UI only ever shows counts.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS event_polls (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        event_id   INTEGER NOT NULL,
        title      TEXT    NOT NULL,
        status     TEXT    NOT NULL DEFAULT 'open',
        created_by INTEGER NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        closed_at  DATETIME,
        FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS poll_questions (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        poll_id    INTEGER NOT NULL,
        question   TEXT    NOT NULL,
        sort_order INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY (poll_id) REFERENCES event_polls(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS poll_options (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        question_id INTEGER NOT NULL,
        label       TEXT    NOT NULL,
        sort_order  INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY (question_id) REFERENCES poll_questions(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    // One row per invited respondent; `token` powers the no-login answer page.
    // username matches event_invites.username (covers pending contacts too).
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS poll_recipients (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        poll_id      INTEGER NOT NULL,
        username     TEXT    NOT NULL,
        token        TEXT    NOT NULL UNIQUE,
        notified_at  DATETIME,
        submit_count INTEGER NOT NULL DEFAULT 0,
        UNIQUE (poll_id, username),
        FOREIGN KEY (poll_id) REFERENCES event_polls(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS poll_answers (
        question_id  INTEGER NOT NULL,
        recipient_id INTEGER NOT NULL,
        option_id    INTEGER NOT NULL,
        answered_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (question_id, recipient_id),
        FOREIGN KEY (question_id)  REFERENCES poll_questions(id)  ON DELETE CASCADE,
        FOREIGN KEY (recipient_id) REFERENCES poll_recipients(id) ON DELETE CASCADE,
        FOREIGN KEY (option_id)    REFERENCES poll_options(id)    ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    // Stateful reply-by-text poll conversation, keyed by phone (10 digits) so it
    // also works for pending contacts with no users row. question_idx = the
    // question the next numeric reply answers. Expires after 48h.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS sms_pending_poll (
        phone        TEXT PRIMARY KEY,
        recipient_id INTEGER NOT NULL,
        question_idx INTEGER NOT NULL DEFAULT 0,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (recipient_id) REFERENCES poll_recipients(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}

    // One-shot: clean up pending_notifications + event_notifications_sent rows that point
    // to events already deleted. Prior versions did not cascade event deletes into these
    // tables, so older databases accumulate orphans.
    try {
        if (get_setting('orphan_notifications_cleaned', '') !== '1') {
            $pdo->exec("DELETE FROM pending_notifications    WHERE event_id NOT IN (SELECT id FROM events)");
            $pdo->exec("DELETE FROM event_notifications_sent WHERE event_id NOT IN (SELECT id FROM events)");
            set_setting('orphan_notifications_cleaned', '1');
        }
    } catch (Exception $e) {}

    // Per-event reminder configuration
    try { $pdo->exec("ALTER TABLE events ADD COLUMN reminders_enabled INTEGER NOT NULL DEFAULT 1"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE events ADD COLUMN reminder_offsets TEXT"); } catch (Exception $e) {}  // JSON array of minutes; NULL = use site default
    try { $pdo->exec("ALTER TABLE events ADD COLUMN reminders_queued INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}

    // Seed the site default reminders if unset (2 days and 12 hours before).
    // Since 1.20.0 a host types any number and unit, so the former preset
    // catalog setting (reminder_offsets_available) is no longer read.
    if (get_setting('default_reminder_offsets', '') === '') {
        set_setting('default_reminder_offsets', '[2880,720]');
    }

    // ─── Priority invite ordering + RSVP deadline ───────────────────────
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN sort_order INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE events ADD COLUMN rsvp_deadline_hours INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE events ADD COLUMN rsvp_deadline_processed INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE events ADD COLUMN location TEXT"); } catch (Exception $e) {}  // free-text venue/address; shown with an Open-in-Maps link
    try { $pdo->exec("ALTER TABLE events ADD COLUMN max_guests INTEGER"); } catch (Exception $e) {}  // non-poker capacity (NULL = unlimited); poker capacity stays seats*tables
    // Security (v0.19015): cap how many times an `rsvp_token` can flip the RSVP value so a stolen
    // or shoulder-surfed QR/email link can't be replayed indefinitely.
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN rsvp_token_flips INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}

    // Event authority used to be resolved by matching users.username against the
    // free-text event_invites.username. Invites for people with no account store
    // a typed name, an email, a phone or "pending:<id>", so anyone who could
    // choose that username inherited that invite's visibility and, if it was a
    // co-host row, full host control of the event. Authority now hangs off this
    // column instead. NULL means "not a known account", which grants nothing.
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN user_id INTEGER"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_event_invites_user ON event_invites(user_id)"); } catch (Exception $e) {}
    // ONE-SHOT backfill, guarded by a site_setting flag exactly like the api_keys
    // prune above. This ran unguarded in v0.2070-v0.2080 and db_init() executes on
    // every request, so it kept re-materialising the username->account link that
    // was just removed from can_manage_event() and event_visibility_sql(): an
    // attacker who registered a name matching an unlinked invite had their id
    // written into that row on their very next page load, inheriting its
    // visibility and, on a co-host row, full host control. The read path was
    // fixed and a writer was left recreating the hole.
    //
    // It must stay one-shot. Linking is the HOST's decision, made when they add
    // someone who already has an account (see the INSERT sites, which now all
    // resolve user_id at write time). It must never happen later because a
    // stranger claimed the name.
    try {
        if (get_setting('event_invites_user_id_backfilled', '') !== '1') {
            $pdo->exec("UPDATE event_invites
                           SET user_id = (SELECT u.id FROM users u
                                           WHERE LOWER(u.username) = LOWER(event_invites.username)) -- ONE-SHOT BACK-FILL, see above
                         WHERE user_id IS NULL");
            set_setting('event_invites_user_id_backfilled', '1');
        }
    } catch (Exception $e) {}
    // ONE-SHOT: queued notifications gained user_id in v1.12.3. Rows queued
    // before then are addressed by copying the invite row's own link, inside
    // the same event (no name-to-account resolution). Guarded like the block
    // above so it never re-runs.
    try {
        if (get_setting('pending_notifications_user_id_backfilled', '') !== '1') {
            $pdo->exec("UPDATE pending_notifications
                           SET user_id = (SELECT ei.user_id FROM event_invites ei
                                           WHERE ei.event_id = pending_notifications.event_id
                                             AND LOWER(ei.username) = LOWER(pending_notifications.username)
                                             AND ei.occurrence_date IS NULL
                                           LIMIT 1)
                         WHERE user_id IS NULL");
            set_setting('pending_notifications_user_id_backfilled', '1');
        }
    } catch (Exception $e) {}

    // ─── Public league landing pages (/league/<slug>) ───────────────────
    // venue_name is the publishable half of an event's location: shown on public
    // league pages/feeds, while `location` (street address) stays members-only.
    try { $pdo->exec("ALTER TABLE events ADD COLUMN venue_name TEXT"); } catch (Exception $e) {}
    // Online play: sso_apps.id of the FinalTable server a poker tournament is
    // played on; NULL = in person. Set in the event editor's poker bar.
    try { $pdo->exec("ALTER TABLE events ADD COLUMN online_app_id INTEGER"); } catch (Exception $e) {}
    // The game and the betting that table plays, in FinalTable's own keys
    // ('razz', 'fixed'); NULL = Hold'em no-limit, as every table was before
    // there was a pick. Set beside online_app_id and cleared with it.
    try { $pdo->exec("ALTER TABLE events ADD COLUMN online_game TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE events ADD COLUMN online_limit TEXT"); } catch (Exception $e) {}
    // A cancelled event keeps its row (guest list, settings, comments) so the
    // host can duplicate it later; cancelled_at set means it no longer takes
    // RSVPs, walk-ins, reminders, edits or a game (cancel_event_keep()).
    try { $pdo->exec("ALTER TABLE events ADD COLUMN cancelled_at DATETIME"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE events ADD COLUMN cancelled_by INTEGER"); } catch (Exception $e) {}
    // Share invite link (invite.php): its own token, separate from walkin_token,
    // so a host can turn off a forwarded link without breaking the door QR.
    // NULL = no link (never minted, or turned off). share_requires_approval:
    // people joining through the link wait for the host (default on).
    try { $pdo->exec("ALTER TABLE events ADD COLUMN share_token TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE events ADD COLUMN share_requires_approval INTEGER NOT NULL DEFAULT 1"); } catch (Exception $e) {}
    // Public guest list (v1.43.0): the invite link also shows who is on the
    // list, as short names (public_short_name()). Never 1 together with
    // hide_guest_list; event_save() stores 0 whenever the list is hidden.
    try { $pdo->exec("ALTER TABLE events ADD COLUMN guest_list_public INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Invite design: the host's look for this event's invitation (cover,
    // background, accent, title font, effect) as JSON. NULL = the standard
    // look. Read only through invite_design_decode() (_invite_design.php),
    // which re-checks every value against its closed list.
    try { $pdo->exec("ALTER TABLE events ADD COLUMN invite_design TEXT"); } catch (Exception $e) {}
    // How a guest got on the list when they put themselves there: 'share'
    // (invite link) or 'walkin' (door QR); NULL = added by a host or the API.
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN join_source TEXT"); } catch (Exception $e) {}

    // ── Seating, waves and groups ────────────────────────────────────────
    // seat_mode: who gets a seat when the list is longer than the seat count.
    //   'list'      the top of the list holds the seats; the rest wait their
    //               turn (the only behaviour before this column existed).
    //   'first_yes' everyone on the list is invited; a Yes takes a seat, and a
    //               Yes after the last seat waits in the order it arrived.
    // Read through event_capacity(), written by event_save().
    try { $pdo->exec("ALTER TABLE events ADD COLUMN seat_mode TEXT NOT NULL DEFAULT 'list'"); } catch (Exception $e) {}
    // invite_wave: which round of invitations this guest belongs to. Wave 1
    // goes out with Send Invitations. A guest in a later wave has
    // approval_status = 'held' until that wave is sent (event_wave_send()),
    // and a held guest is not 'approved', so every query that asks for
    // approved guests leaves them out: no invitation, no reminder, no host
    // message, no chat, no place on a guest list or in the console.
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN invite_wave INTEGER NOT NULL DEFAULT 1"); } catch (Exception $e) {}
    // A roster row taken off the console because its guest is held for a later
    // wave, so sync_invitees() puts it back when the wave is sent (a row the
    // host removed stays removed).
    try { $pdo->exec("ALTER TABLE poker_players ADD COLUMN held_out INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // When the stored answer last changed. Written only by event_rsvp_record().
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN responded_at DATETIME"); } catch (Exception $e) {}
    // What a guest wrote with their answer, for the hosts only (issue 211).
    // Written only by event_rsvp_record(); cleared when the answer changes.
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN rsvp_note TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE sms_pending_rsvp ADD COLUMN rsvp_note TEXT"); } catch (Exception $e) {}
    // Every change of a guest's answer, for the hosts' History page. Written
    // only by event_rsvp_record(), inside its transaction. Keyed by the name on
    // the list, not the row, so it outlives a guest who is removed.
    $pdo->exec("CREATE TABLE IF NOT EXISTS event_rsvp_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        event_id INTEGER NOT NULL REFERENCES events(id) ON DELETE CASCADE,
        username TEXT NOT NULL,
        old_rsvp TEXT,
        new_rsvp TEXT,
        note TEXT,
        by_host INTEGER NOT NULL DEFAULT 0,
        actor_id INTEGER,
        via TEXT,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_event_rsvp_log_event ON event_rsvp_log(event_id, id)");
    // One row per wave after the first that the host has touched: its timer
    // (send_at, UTC, NULL = by hand only), when and by whom it went out, and
    // when a timer was passed over (skipped_at, with the reason) because the
    // game was full or the first invitations had not gone out.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS event_invite_waves (
        event_id    INTEGER NOT NULL,
        wave        INTEGER NOT NULL,
        send_at     DATETIME,
        sent_at     DATETIME,
        sent_by     INTEGER,
        skipped_at  DATETIME,
        skip_reason TEXT,
        PRIMARY KEY (event_id, wave),
        FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_invite_waves_due ON event_invite_waves(send_at) WHERE sent_at IS NULL AND skipped_at IS NULL AND send_at IS NOT NULL"); } catch (Exception $e) {}
    // A co-host who is not playing (issue 190): runs the event and gets the
    // host's notices and its chat, but is no guest, so no seat, list, roster
    // or guest message ever counts them. See event_offlist_hosts().
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS event_cohosts (
        event_id   INTEGER NOT NULL,
        user_id    INTEGER NOT NULL,
        added_by   INTEGER,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (event_id, user_id),
        FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id)  REFERENCES users(id)  ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_event_cohosts_user ON event_cohosts(user_id)"); } catch (Exception $e) {}
    // What a co-host may do (issue 206): a comma list of EVENT_ABILITIES. NULL
    // is every one of them (every co-host before this column existed), '' is
    // none: they can open the game and watch. `rights` for a co-host who is
    // not playing, `host_rights` for a guest whose event_role is 'manager'.
    // Read only through event_rights().
    try { $pdo->exec("ALTER TABLE event_cohosts ADD COLUMN rights TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE event_invites ADD COLUMN host_rights TEXT"); } catch (Exception $e) {}
    // A league owner or manager the owner has picked to get every league
    // game's host notices and chat without being on its list (issue 190).
    try { $pdo->exec("ALTER TABLE league_members ADD COLUMN game_notices INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // A named set of people. It belongs to one host (owner_user_id; its people
    // come from that host's user_contacts) or to one league (league_id; its
    // people are league_members rows, account or not). Exactly one of the two
    // is set. Read and written only through svc/groups.php. A group's name is
    // the host's own label ("Tier 2") and is never shown to a guest.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS people_groups (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        owner_user_id INTEGER,
        league_id     INTEGER,
        name          TEXT    NOT NULL,
        sort_order    INTEGER NOT NULL DEFAULT 0,
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        CHECK ((owner_user_id IS NULL) <> (league_id IS NULL)),
        FOREIGN KEY (owner_user_id) REFERENCES users(id)   ON DELETE CASCADE,
        FOREIGN KEY (league_id)     REFERENCES leagues(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_people_groups_owner  ON people_groups(owner_user_id)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_people_groups_league ON people_groups(league_id)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS people_group_members (
        group_id         INTEGER NOT NULL,
        contact_id       INTEGER,
        league_member_id INTEGER,
        CHECK ((contact_id IS NULL) <> (league_member_id IS NULL)),
        FOREIGN KEY (group_id)         REFERENCES people_groups(id)  ON DELETE CASCADE,
        FOREIGN KEY (contact_id)       REFERENCES user_contacts(id)  ON DELETE CASCADE,
        FOREIGN KEY (league_member_id) REFERENCES league_members(id) ON DELETE CASCADE
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_pgm_contact ON people_group_members(group_id, contact_id) WHERE contact_id IS NOT NULL"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_pgm_member  ON people_group_members(group_id, league_member_id) WHERE league_member_id IS NOT NULL"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pgm_contact_rev ON people_group_members(contact_id)"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pgm_member_rev  ON people_group_members(league_member_id)"); } catch (Exception $e) {}

    try { $pdo->exec("CREATE TABLE IF NOT EXISTS share_attempts (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        event_id   INTEGER NOT NULL,
        ip         TEXT    NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )"); } catch (Exception $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_share_attempts_event ON share_attempts(event_id, ip, created_at)"); } catch (Exception $e) {}
    // Addresses and ranges an admin has banned (v1.47.0). This table is the
    // record; a request is refused from the file ip_bans_export() writes, so a
    // banned visitor never costs a database open (see ip_ban_enforce()).
    // cidr is always normalised by ip_ban_normalize(): "203.0.113.0/24", a
    // single address as /32 or /128. expires_at NULL = until someone lifts it.
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS ip_bans (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        cidr        TEXT    NOT NULL UNIQUE,
        note        TEXT    NOT NULL DEFAULT '',
        created_by  INTEGER,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        expires_at  DATETIME,
        hits        INTEGER NOT NULL DEFAULT 0,
        last_hit_at DATETIME
    )"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE leagues ADD COLUMN slug TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE leagues ADD COLUMN public_page INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE leagues ADD COLUMN banner_path TEXT"); } catch (Exception $e) {}
    // How the banner fills its box on the public page: 'cover' crops the edges to
    // fill, 'contain' scales the whole image to fit and letterboxes the remainder.
    try { $pdo->exec("ALTER TABLE leagues ADD COLUMN banner_fit TEXT NOT NULL DEFAULT 'cover'"); } catch (Exception $e) {}
    // Search engines list a public league page only when its owner opts in.
    // Public (reachable by link) and indexed (found by strangers searching a
    // player's name) are different promises; the default keeps the second one.
    try { $pdo->exec("ALTER TABLE leagues ADD COLUMN seo_index INTEGER NOT NULL DEFAULT 0"); } catch (Exception $e) {}
    // Backfill slugs for pre-existing leagues (idempotent: only touches NULL/empty)
    try {
        $rows = $pdo->query("SELECT id, name FROM leagues WHERE slug IS NULL OR slug = ''")->fetchAll();
        if ($rows) {
            $chk = $pdo->prepare('SELECT 1 FROM leagues WHERE slug = ? AND id <> ?');
            $upd = $pdo->prepare('UPDATE leagues SET slug = ? WHERE id = ?');
            foreach ($rows as $r) {
                $base = league_slugify((string)$r['name']);
                if ($base === '') $base = 'league-' . (int)$r['id'];
                $slug = $base; $n = 2;
                while (true) {
                    $chk->execute([$slug, (int)$r['id']]);
                    if (!db_val($chk)) break;
                    $slug = $base . '-' . $n++;
                }
                $upd->execute([$slug, (int)$r['id']]);
            }
        }
    } catch (Exception $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_leagues_slug ON leagues(slug)"); } catch (Exception $e) {}

    // Seed default blind structure if none exists
    $presetCount = $pdo->query('SELECT COUNT(*) FROM blind_presets WHERE is_default = 1')->fetchColumn();
    if ((int)$presetCount === 0) {
        $pdo->prepare('INSERT INTO blind_presets (name, created_by, is_default) VALUES (?, 0, 1)')
            ->execute(['Standard Tournament']);
        $defaultPresetId = (int)$pdo->lastInsertId();
        $lvlIns = $pdo->prepare('INSERT INTO blind_preset_levels (preset_id, level_number, small_blind, big_blind, ante, duration_minutes, is_break) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $defaultLevels = [
            [1,  25,    50,    0,    15, 0],
            [2,  50,    100,   0,    15, 0],
            [3,  75,    150,   0,    15, 0],
            [4,  100,   200,   0,    15, 0],
            [5,  150,   300,   25,   15, 0],
            [6,  0,     0,     0,    10, 1],  // Break
            [7,  200,   400,   50,   15, 0],
            [8,  300,   600,   75,   15, 0],
            [9,  400,   800,   100,  15, 0],
            [10, 0,     0,     0,    10, 1],  // Break
            [11, 500,   1000,  100,  12, 0],
            [12, 600,   1200,  200,  12, 0],
            [13, 800,   1600,  200,  12, 0],
            [14, 1000,  2000,  300,  10, 0],
            [15, 1500,  3000,  400,  10, 0],
            [16, 2000,  4000,  500,  10, 0],
            [17, 3000,  6000,  1000, 10, 0],
            [18, 4000,  8000,  1000, 10, 0],
            [19, 5000,  10000, 2000, 10, 0],
            [20, 10000, 20000, 3000, 10, 0],
        ];
        foreach ($defaultLevels as $lv) {
            $lvlIns->execute([$defaultPresetId, $lv[0], $lv[1], $lv[2], $lv[3], $lv[4], $lv[5]]);
        }
    }

    // Seed default site_settings on a fresh DB (INSERT OR IGNORE — never overwrites existing values)
    $ins = $pdo->prepare('INSERT OR IGNORE INTO site_settings (key, value) VALUES (?, ?)');

    if (defined('DEFAULT_SETTINGS') && is_array(DEFAULT_SETTINGS)) {
        foreach (DEFAULT_SETTINGS as $k => $v) {
            $ins->execute([$k, $v]);
        }
    }

    // Auto-seed banner paths if the files shipped with the repo are present
    foreach ([
        'banner_path'        => '/uploads/banner.png',
        'header_banner_path' => '/uploads/header_banner.png',
    ] as $key => $path) {
        if (file_exists(__DIR__ . $path)) {
            $ins->execute([$key, $path]);
        }
    }

    // Seed a default admin if no users exist
    $count = $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ((int)$count === 0) {
        $hash = password_hash('admin', PASSWORD_BCRYPT);
        $pdo->prepare(
            "INSERT INTO users (username, password_hash, email, role, must_change_password, email_verified) VALUES (?, ?, ?, 'admin', 1, 1)"
        )->execute(['admin', $hash, 'admin@localhost']);
    }

    // Seed a welcome post once on first install (never re-create if user deleted it)
    $welcomeSeeded = $pdo->query("SELECT COUNT(*) FROM site_settings WHERE key='welcome_post_seeded'")->fetchColumn();
    if ((int)$welcomeSeeded === 0) {
        $pdo->prepare("INSERT INTO site_settings (key, value) VALUES ('welcome_post_seeded', '1')")->execute();
        $postCount = $pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn();
    if ((int)$postCount === 0) {
        $welcomeContent = '<img src="/uploads/header_banner.png" alt="Welcome to Game Night" style="width:100%;border-radius:8px;margin-bottom:1rem">'
            . '<p style="font-size:1.1rem">&#128075; Welcome to <strong>Game Night</strong>! This is your home base for planning get-togethers, running poker nights, and keeping your crew in the loop. Here\'s a quick tour of what you can do.</p>'
            . '<h3>See what\'s coming up</h3>'
            . '<ul>'
            . '<li><strong><a href="/calendar.php">Calendar</a></strong>: Browse upcoming game nights and tournaments. Open any event to see the details and RSVP <em>Yes</em>, <em>No</em>, or <em>Maybe</em> so the host knows to expect you.</li>'
            . '<li><strong><a href="/my_events.php">My Events</a></strong>: Everything you\'re invited to or attending, gathered in one place.</li>'
            . '</ul>'
            . '<h3>Join the community</h3>'
            . '<ul>'
            . '<li><strong><a href="/leagues.php">Leagues</a></strong>: Your regular crews. Join one to get its events, announcements, and a shared leaderboard. Browse public leagues or hop in with an invite link.</li>'
            . '<li><strong><a href="/stats.php">Stats &amp; Leaderboard</a></strong>: Follow your poker results over time, games played, wins, best finishes, and how you stack up against everyone else.</li>'
            . '<li><strong><a href="/contacts.php">Contacts</a></strong>: Keep an address book of the people you play with so inviting them to your own events is a snap.</li>'
            . '</ul>'
            . '<h3>Make it yours</h3>'
            . '<ul>'
            . '<li><strong><a href="/settings.php">My Settings</a></strong>: Set your display name, choose how you\'d like to be notified (email, SMS, or both), and switch on <strong>two-factor authentication</strong> to keep your account secure.</li>'
            . '</ul>'
            . '<h3>Hosting your own night?</h3>'
            . '<p>Game Night isn\'t just for showing up, you can run the whole thing:</p>'
            . '<ul>'
            . '<li><strong>Create an event</strong> from the <a href="/calendar.php">Calendar</a>, invite your friends, and watch the RSVPs roll in.</li>'
            . '<li><strong>Run a poker game</strong> with the live check-in dashboard: track buy-ins, rebuys, add-ons, cash-outs, eliminations, table seating, and payouts, for both tournaments and cash games.</li>'
            . '<li><strong><a href="/timer.php">Tournament Timer</a></strong>: a full-screen blind-level clock you can cast to a TV, with a QR code so players can follow along on their phones.</li>'
            . '</ul>'
            . '<h3>Need a hand?</h3>'
            . '<p>We\'ve got friendly walkthroughs for both sides of the table: the <a href="/help-guests.php">Guest Guide</a> if you\'re here to play, and the <a href="/help-hosts.php">Host Guide</a> if you\'re running the show.</p>'
            . '<p style="margin-top:1.5rem;padding:1rem 1.25rem;background:#f0fdf4;border-radius:8px;border:1px solid #bbf7d0">That\'s the tour! Jump in, RSVP to something, and we\'ll see you at the table. &#127922;</p>';
        $pdo->prepare('INSERT INTO posts (title, content, pinned) VALUES (?, ?, 1)')
            ->execute(['Welcome to Game Night!', $welcomeContent]);
    }
    }
}

// Settings that contain secrets — automatically encrypted at rest
define('ENCRYPTED_SETTINGS', [
    'smtp_pass', 'smtp_password',
    'sms_token', 'sms_webhook_secret', 'sms_webhook_token',
    'wa_token', 'waha_api_key',
    'shortio_api_key',
    'sso_private_pem',
    'cron_token',
    'vapid_private_pem',
]);

$_settings_cache = [];

function get_setting(string $key, string $default = ''): string {
    global $_settings_cache;
    if (!isset($_settings_cache[$key])) {
        $stmt = get_db()->prepare('SELECT value FROM site_settings WHERE key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetchColumn();
        $stmt->closeCursor();
        $val = $row !== false ? $row : $default;
        // Decrypt sensitive settings
        if (in_array($key, ENCRYPTED_SETTINGS, true) && $val !== '' && $val !== $default) {
            $val = decrypt_value($val);
        }
        $_settings_cache[$key] = $val;
    }
    return $_settings_cache[$key];
}

function set_setting(string $key, string $value): void {
    global $_settings_cache;
    // Encrypt sensitive settings before storing
    $store = $value;
    if (in_array($key, ENCRYPTED_SETTINGS, true) && $value !== '') {
        $store = encrypt_value($value);
    }
    get_db()->prepare('INSERT INTO site_settings (key, value) VALUES (?, ?)
        ON CONFLICT(key) DO UPDATE SET value = excluded.value')
        ->execute([$key, $store]);
    $_settings_cache[$key] = $value; // cache the decrypted value
}

// ─── Delivery-log correlation context ─────────────────────────────────────────
// The notification dispatcher sets this around its send call so sms_log rows
// (email/SMS/WhatsApp alike) record which event and recipient they belong to.
// Sends outside the dispatcher (password resets, league notices) leave it unset
// and log with NULLs, exactly as before.
// The third element names the kind of notification (the queue row's
// notify_type, or 'conversation' / 'auto_reply' for the conversation code), so
// the log row says what it was without reading its wording. Callers that
// destructure two elements keep working.
function notif_log_context(?int $event_id, ?string $username, ?string $notify_type = null): void {
    $GLOBALS['_notif_log_ctx'] = ($event_id !== null || $username !== null || $notify_type !== null)
        ? ['event_id' => $event_id, 'username' => $username, 'notify_type' => $notify_type]
        : null;
}
function notif_log_context_get(): array {
    $c = $GLOBALS['_notif_log_ctx'] ?? null;
    return [$c['event_id'] ?? null, $c['username'] ?? null, $c['notify_type'] ?? null];
}

// ─── In-app help bubbles ────────────────────────────────────────────────
// Curated whitelist of screens the admin can attach help tips to. Keys are the
// page basename (basename($_SERVER['SCRIPT_NAME'], '.php')); values are labels
// for the admin dropdown. Both admin_help.php and _footer.php read this.
define('HELP_SCREENS', [
    'index'      => 'Home / Dashboard',
    'calendar'   => 'Calendar',
    'event_edit' => 'Event editor (add/edit event)',
    'my_events'  => 'My Events',
    'event'      => 'Event page',
    'leagues'    => 'Leagues list',
    'league'     => 'League page',
    'contacts'   => 'Contacts',
    'checkin'    => 'Check-in',
    'walkin'     => 'Walk-in registration',
    'stats'      => 'Stats',
    'timer'      => 'Tournament Timer',
    'settings'   => 'My Settings',
]);

/** Enabled help tips for a screen, in display order. */
function help_bubbles_for_screen(string $screen): array {
    if ($screen === '' || !array_key_exists($screen, HELP_SCREENS)) return [];
    $stmt = get_db()->prepare(
        'SELECT id, screen_key, title, body, anchor_selector, bubble_index, always_show, hosts_only, sort_order, enabled
         FROM help_bubbles WHERE screen_key = ? AND enabled = 1
         ORDER BY sort_order, id'
    );
    $stmt->execute([$screen]);
    return $stmt->fetchAll();
}

/**
 * Enabled tips this user should still be shown on a screen: pinned ones
 * (always_show) plus any the user hasn't individually dismissed. Empty array
 * means "everything dismissed" — the footer then offers only the "?" pill.
 */
function help_fresh_bubbles_for_screen(int $userId, string $screen): array {
    if ($screen === '' || !array_key_exists($screen, HELP_SCREENS)) return [];
    $stmt = get_db()->prepare(
        'SELECT b.id, b.screen_key, b.title, b.body, b.anchor_selector, b.bubble_index, b.always_show, b.hosts_only, b.sort_order, b.enabled
         FROM help_bubbles b
         LEFT JOIN user_help_bubble_dismissed d ON d.bubble_id = b.id AND d.user_id = ?
         WHERE b.screen_key = ? AND b.enabled = 1 AND (b.always_show = 1 OR d.bubble_id IS NULL)
         ORDER BY b.sort_order, b.id'
    );
    $stmt->execute([$userId, $screen]);
    return $stmt->fetchAll();
}

/**
 * Record the user's X on a screen's help: dismisses each non-pinned enabled
 * bubble individually (idempotent). Pinned (always_show) bubbles are never
 * recorded so they reappear next visit; bubbles added later have no row and
 * therefore auto-show too.
 */
function help_dismiss_screen(int $userId, string $screen): void {
    get_db()->prepare(
        'INSERT OR IGNORE INTO user_help_bubble_dismissed (user_id, bubble_id)
         SELECT ?, id FROM help_bubbles WHERE screen_key = ? AND enabled = 1 AND always_show = 0'
    )->execute([$userId, $screen]);
}

/** Clear all of a user's dismissals so every screen's help shows again. */
function help_reset_user(int $userId): void {
    get_db()->prepare('DELETE FROM user_help_bubble_dismissed WHERE user_id = ?')->execute([$userId]);
    get_db()->prepare('DELETE FROM user_help_dismissed WHERE user_id = ?')->execute([$userId]);
}

/**
 * Whether the signed-in viewer counts as a host for hosts_only tips. On a
 * screen that carries an event (`id` on the event page and the editor,
 * `event_id` on check-in and its satellites) that means someone who can
 * manage that event; anywhere else, someone who may create events at all.
 * Admins are hosts everywhere. Called only when a hosts_only tip is present
 * on the screen, so the ordinary page pays nothing for it.
 */
function help_viewer_is_host(array $user, string $screen): bool {
    $isAdmin = ($user['role'] ?? '') === 'admin';
    if ($isAdmin) return true;
    $eid = in_array($screen, ['event', 'event_edit'], true)
        ? (int)($_GET['id'] ?? 0)
        : (int)($_GET['event_id'] ?? 0);
    if ($eid > 0) {
        return can_manage_event(get_db(), $eid, (int)$user['id'], false);
    }
    return get_setting('allow_user_events', '0') === '1';
}

/**
 * Admin-configurable allowlist of extra hosts the tournament-timer streaming
 * panel may embed (on top of the built-in YouTube/Twitch/Vimeo/Kick/Prime set).
 * Stored in the `stream_allowed_hosts` setting as a free-form list; this parses
 * and STRICTLY validates it so the output is safe to splice into a CSP frame-src
 * directive and into the client-side embed allowlist.
 *
 * Each entry may be a bare hostname (sub.example.com) or a single-level wildcard
 * (*.example.com). Pasted full URLs are tolerated (scheme/path are stripped).
 * Anything containing CSP-significant characters (spaces, ; , : ' " /) is rejected.
 * Returns a de-duplicated, lowercased list of host patterns.
 */
function stream_allowed_hosts(): array {
    $raw = get_setting('stream_allowed_hosts', '');
    if ($raw === '') return [];
    $out = [];
    foreach (preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) as $tok) {
        $h = strtolower(trim($tok));
        $h = preg_replace('#^https?://#', '', $h); // tolerate a pasted URL
        $h = preg_replace('#/.*$#', '', $h);        // drop any path
        // Bare hostname or "*." + hostname; no ports, no other punctuation.
        if (preg_match('/^(\*\.)?([a-z0-9-]+\.)+[a-z]{2,}$/', $h)) {
            $out[$h] = true;
        }
    }
    return array_keys($out);
}

/**
 * Emit SEO + social-share meta tags into a page <head>. Pages keep their own
 * <title>; this adds the description, canonical link, Open Graph, and Twitter
 * card tags so search snippets and shared-link previews look right.
 * $path is the request path relative to the site root ('' for the homepage,
 * 'help-hosts.php' for a page, etc.).
 */
function render_seo_meta(string $title, string $description, string $path = '', ?string $imageAbs = null): void {
    $site   = get_site_url();
    $url    = $site . '/' . ltrim($path, '/');
    $name   = get_setting('site_name', 'Game Night');
    // Share image: a per-page image when the caller has one (a league banner),
    // else the 1200x630 card uploaded under Search & Sharing, else the nav
    // banner, else the site icon. The nav banner is 3:1 and gets cropped on
    // social cards, which is why the dedicated setting exists.
    $img = '';
    if ($imageAbs === null || $imageAbs === '') {
        foreach (['seo_og_image_path', 'header_banner_path', 'banner_path'] as $k) {
            $img = get_setting($k, '');
            if ($img !== '') break;
        }
        $imgAbs = $img !== '' ? $site . $img : '';
    } else {
        $imgAbs = $imageAbs;
        $img    = strpos($imageAbs, $site . '/') === 0 ? substr($imageAbs, strlen($site)) : '';
    }
    // Width/height let a crawler lay the card out before fetching the image.
    // Local uploads only; getimagesize() is core PHP, no GD required.
    $dims = null;
    if ($img !== '' && preg_match('#^/uploads/[A-Za-z0-9._/-]+$#', $img) && is_file(__DIR__ . $img)) {
        $dims = @getimagesize(__DIR__ . $img) ?: null;
    }
    $e = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE);
    echo "\n    <meta name=\"description\" content=\"" . $e($description) . "\">";
    echo "\n    <link rel=\"canonical\" href=\"" . $e($url) . "\">";
    echo "\n    <meta property=\"og:type\" content=\"website\">";
    echo "\n    <meta property=\"og:site_name\" content=\"" . $e($name) . "\">";
    echo "\n    <meta property=\"og:locale\" content=\"en_US\">";
    echo "\n    <meta property=\"og:title\" content=\"" . $e($title) . "\">";
    echo "\n    <meta property=\"og:description\" content=\"" . $e($description) . "\">";
    echo "\n    <meta property=\"og:url\" content=\"" . $e($url) . "\">";
    if ($imgAbs !== '') {
        echo "\n    <meta property=\"og:image\" content=\"" . $e($imgAbs) . "\">";
        if ($dims && !empty($dims[0]) && !empty($dims[1])) {
            echo "\n    <meta property=\"og:image:width\" content=\"" . (int)$dims[0] . "\">";
            echo "\n    <meta property=\"og:image:height\" content=\"" . (int)$dims[1] . "\">";
        }
    }
    echo "\n    <meta name=\"twitter:card\" content=\"" . ($imgAbs !== '' ? 'summary_large_image' : 'summary') . "\">";
    echo "\n    <meta name=\"twitter:title\" content=\"" . $e($title) . "\">";
    echo "\n    <meta name=\"twitter:description\" content=\"" . $e($description) . "\">";
    if ($imgAbs !== '') echo "\n    <meta name=\"twitter:image\" content=\"" . $e($imgAbs) . "\">";
    // Trailing newline: the PHP close tag after a call to this helper swallows
    // the one newline that follows it, which glued the next tag onto this line.
    echo "\n";
}

/**
 * Site-ownership proofs for Google Search Console and Bing Webmaster Tools.
 * Only the landing page calls this; a token is a bare identifier, so anything
 * else stored in the setting is refused here as well as at save time.
 */
function render_seo_verification(): void {
    $e = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE);
    $tags = ['google_site_verification' => 'google-site-verification', 'bing_site_verification' => 'msvalidate.01'];
    foreach ($tags as $key => $metaName) {
        $v = trim(get_setting($key, ''));
        if ($v !== '' && preg_match('/^[A-Za-z0-9_-]{1,128}$/', $v)) {
            echo "\n    <meta name=\"" . $metaName . "\" content=\"" . $e($v) . "\">\n";
        }
    }
}

/**
 * Normalise a pasted verification token. Search Console hands out a whole
 * <meta … content="TOKEN"> tag and people paste it as-is; take the content.
 * Returns '' for anything that is not a plain token afterwards.
 */
function seo_verification_token(string $raw): string {
    $raw = trim($raw);
    if (preg_match('/content\s*=\s*["\']([^"\']+)["\']/i', $raw, $m)) $raw = trim($m[1]);
    return preg_match('/^[A-Za-z0-9_-]{1,128}$/', $raw) ? $raw : '';
}

/**
 * Emit one JSON-LD block. JSON_HEX_TAG keeps a "</script>" inside any string
 * (a setting, a league name) from ending the block early; the nonce is
 * belt-and-braces, since browsers never execute a data block.
 */
function render_jsonld(array $data): void {
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    if ($json === false) return;
    $nonce = function_exists('csp_nonce') ? csp_nonce() : '';
    echo "\n    <script type=\"application/ld+json\""
       . ($nonce !== '' ? ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES | ENT_SUBSTITUTE) . '"' : '')
       . ">" . $json . "</script>\n";
}

/**
 * Fetch the latest published APP_VERSION from the public GitHub repo.
 * Returns the version string (e.g. "0.19301") or null on any failure —
 * no exceptions escape, so callers can treat null as "couldn't check".
 */
function fetch_remote_version(): ?string {
    if (!defined('UPDATE_SOURCE_URL') || UPDATE_SOURCE_URL === '') return null;
    $ch = curl_init(UPDATE_SOURCE_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_USERAGENT      => 'GameNight-update-check',
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    // curl_close() intentionally omitted — a no-op (and deprecated) on PHP 8+.
    if ($body === false || $code !== 200) return null;
    if (!preg_match("/define\\(\\s*'APP_VERSION'\\s*,\\s*'([^']+)'\\s*\\)/", $body, $m)) return null;
    $v = trim($m[1]);
    return $v !== '' ? $v : null;
}

/**
 * Refresh the cached latest_version from GitHub, at most once per 24h
 * (pass $force = true to bypass the gate, e.g. an admin "Check now").
 * On a failed fetch the previously cached value is left untouched, so a
 * GitHub blip never clears a known-good value.
 *
 * Returns true if a version was successfully fetched this call. With
 * $force = true a false return means the fetch failed; without $force a
 * false return may also mean the 24h gate skipped the check.
 */
function run_update_check(bool $force = false): bool {
    if (!$force) {
        $last = (int)get_setting('latest_version_checked_at', '0');
        if (time() - $last < 86400) return false;
    }
    $remote = fetch_remote_version();
    // Always record that we attempted a check; only overwrite the version on success.
    set_setting('latest_version_checked_at', (string)time());
    if ($remote !== null) {
        set_setting('latest_version', $remote);
        return true;
    }
    return false;
}

/**
 * True iff a successfully-fetched latest_version is strictly newer than the
 * running APP_VERSION. Cheap (cached settings read) — safe to call per-request.
 */
function update_available(): bool {
    $latest = get_setting('latest_version', '');
    if ($latest === '') return false;
    return version_compare(APP_VERSION, $latest, '<');
}

/**
 * Named timezone options shown to both admins (site-wide setting) and users (personal pref).
 * Keys are human-readable labels; values are IANA identifiers. Order is by UTC offset.
 */
function get_timezone_options(): array {
    static $opts = null;
    if ($opts === null) {
        $opts = [
            'UTC-12:00 — International Date Line West'          => 'Etc/GMT+12',
            'UTC-11:00 — American Samoa'                        => 'Pacific/Pago_Pago',
            'UTC-10:00 — Hawaii'                                => 'Pacific/Honolulu',
            'UTC-09:30 — Marquesas Islands'                     => 'Pacific/Marquesas',
            'UTC-09:00 — Alaska'                                => 'America/Anchorage',
            'UTC-08:00 — Pacific Time (US & Canada)'            => 'America/Los_Angeles',
            'UTC-07:00 — Mountain Time (US & Canada)'           => 'America/Denver',
            'UTC-07:00 — Arizona (no DST)'                      => 'America/Phoenix',
            'UTC-06:00 — Central Time (US & Canada)'            => 'America/Chicago',
            'UTC-05:00 — Eastern Time (US & Canada)'            => 'America/New_York',
            'UTC-04:00 — Atlantic Time (Canada)'                => 'America/Halifax',
            'UTC-03:30 — Newfoundland'                          => 'America/St_Johns',
            'UTC-03:00 — Buenos Aires'                          => 'America/Argentina/Buenos_Aires',
            'UTC-03:00 — Sao Paulo'                             => 'America/Sao_Paulo',
            'UTC-02:00 — Mid-Atlantic'                          => 'Etc/GMT+2',
            'UTC-01:00 — Azores'                                => 'Atlantic/Azores',
            'UTC+00:00 — London, Dublin, Lisbon'                => 'Europe/London',
            'UTC+00:00 — Reykjavik (no DST)'                    => 'Atlantic/Reykjavik',
            'UTC+01:00 — Paris, Berlin, Rome, Madrid'           => 'Europe/Paris',
            'UTC+02:00 — Helsinki, Cairo, Johannesburg'         => 'Europe/Helsinki',
            'UTC+03:00 — Moscow, Nairobi'                       => 'Europe/Moscow',
            'UTC+03:00 — Baghdad'                               => 'Asia/Baghdad',
            'UTC+03:30 — Tehran'                                => 'Asia/Tehran',
            'UTC+04:00 — Dubai, Abu Dhabi'                      => 'Asia/Dubai',
            'UTC+04:00 — Baku'                                  => 'Asia/Baku',
            'UTC+04:30 — Kabul'                                 => 'Asia/Kabul',
            'UTC+05:00 — Karachi, Islamabad'                    => 'Asia/Karachi',
            'UTC+05:30 — Mumbai, Kolkata, New Delhi'            => 'Asia/Kolkata',
            'UTC+05:45 — Kathmandu'                             => 'Asia/Kathmandu',
            'UTC+06:00 — Dhaka, Almaty'                         => 'Asia/Dhaka',
            'UTC+06:30 — Yangon'                                => 'Asia/Yangon',
            'UTC+07:00 — Bangkok, Hanoi, Jakarta'               => 'Asia/Bangkok',
            'UTC+08:00 — Beijing, Singapore, Hong Kong'         => 'Asia/Shanghai',
            'UTC+08:00 — Perth'                                 => 'Australia/Perth',
            'UTC+08:45 — Eucla'                                 => 'Australia/Eucla',
            'UTC+09:00 — Tokyo, Osaka'                          => 'Asia/Tokyo',
            'UTC+09:00 — Seoul'                                 => 'Asia/Seoul',
            'UTC+09:30 — Darwin (no DST)'                       => 'Australia/Darwin',
            'UTC+09:30 — Adelaide'                              => 'Australia/Adelaide',
            'UTC+10:00 — Sydney, Melbourne'                     => 'Australia/Sydney',
            'UTC+10:00 — Brisbane (no DST)'                     => 'Australia/Brisbane',
            'UTC+10:30 — Lord Howe Island'                      => 'Australia/Lord_Howe',
            'UTC+11:00 — Solomon Islands, New Caledonia'        => 'Pacific/Guadalcanal',
            'UTC+12:00 — Auckland, Wellington'                  => 'Pacific/Auckland',
            'UTC+12:00 — Fiji'                                  => 'Pacific/Fiji',
            'UTC+12:45 — Chatham Islands'                       => 'Pacific/Chatham',
            'UTC+13:00 — Tonga'                                 => 'Pacific/Tongatapu',
            'UTC+13:00 — Samoa'                                 => 'Pacific/Apia',
            'UTC+14:00 — Line Islands (Kiribati)'               => 'Pacific/Kiritimati',
        ];
    }
    return $opts;
}

/**
 * Returns the IANA timezone to use for display purposes.
 * - If $user_id is passed and that user has a personal timezone set, returns it.
 * - Else if the current session is logged in and that user has a personal timezone, returns it.
 * - Otherwise falls back to the site-wide timezone from site_settings.
 *
 * Pass an explicit $user_id when rendering content addressed to a specific recipient
 * (e.g. notification bodies in cron context), where the viewer differs from the user.
 */
/**
 * Enrich an event row with `start_time_display` / `end_time_display` formatted in
 * the viewer's timezone. Event times are stored as wall-clock strings interpreted
 * in the site's timezone; this helper parses them in site tz, converts to viewer
 * tz, and formats as "g:ia" to match the calendar's JS fmt12().
 *
 * Pass $occ_date for recurring-event occurrences so the displayed date matches
 * the actual occurrence (not the master event's start_date).
 */
function event_display_times(array $ev, DateTimeZone $site_tz, DateTimeZone $viewer_tz, ?string $occ_date = null): array {
    $ev['start_time_display'] = '';
    $ev['end_time_display']   = '';
    // `_input` fields are the same instants formatted as Y-m-d / H:i so the edit form's
    // <input type="date"> and <input type="time"> pre-fill in the viewer's tz.
    // Defaults match the raw fields so the JS can fall through when no time is set.
    $ev['start_date_input']   = $ev['start_date'] ?? null;
    $ev['end_date_input']     = $ev['end_date']   ?? null;
    $ev['start_time_input']   = !empty($ev['start_time']) ? substr($ev['start_time'], 0, 5) : null;
    $ev['end_time_input']     = !empty($ev['end_time'])   ? substr($ev['end_time'],   0, 5) : null;

    $base_date = $occ_date ?: ($ev['start_date'] ?? null);
    if ($base_date && !empty($ev['start_time'])) {
        $dt = new DateTime($base_date . ' ' . $ev['start_time'], $site_tz);
        $dt->setTimezone($viewer_tz);
        $ev['start_time_display'] = $dt->format('g:ia');
        $ev['start_time_input']   = $dt->format('H:i');
        $ev['start_date_input']   = $dt->format('Y-m-d');
    }
    if ($base_date && !empty($ev['end_time'])) {
        $end_base = $ev['end_date'] ?: $base_date;
        $dt = new DateTime($end_base . ' ' . $ev['end_time'], $site_tz);
        $dt->setTimezone($viewer_tz);
        $ev['end_time_display'] = $dt->format('g:ia');
        $ev['end_time_input']   = $dt->format('H:i');
        $ev['end_date_input']   = $dt->format('Y-m-d');
    }
    return $ev;
}

/**
 * Convert a (date, time) pair submitted by the form (in the viewer's tz) into the
 * site-tz wall-clock equivalent for storage. Returns ['date' => 'Y-m-d', 'time' => 'H:i'].
 * If $time is null or empty, returns the date untouched (all-day events have no tz).
 */
function form_datetime_to_site_tz(string $date, ?string $time, DateTimeZone $viewer_tz, DateTimeZone $site_tz): array {
    if ($time === null || $time === '') {
        return ['date' => $date, 'time' => null];
    }
    $dt = new DateTime($date . ' ' . $time, $viewer_tz);
    $dt->setTimezone($site_tz);
    return ['date' => $dt->format('Y-m-d'), 'time' => $dt->format('H:i')];
}

/**
 * Build timezone-aware display strings for an event's date/time.
 *
 * Event start/end times are stored as wall-clock in the SITE timezone. This
 * renders them in the viewer's timezone (their account tz if logged in, else
 * the site tz) with a tz abbreviation, and also returns ISO-8601 instants so
 * the client can re-localize to the browser's own timezone. The client step
 * matters for invite-link / RSVP viewers, who are typically logged out and so
 * have no account timezone for the server to use.
 *
 * Returns: date_lbl, time_lbl (server fallback: viewer/site tz, labeled),
 *          start_iso, end_iso (ISO-8601 with offset for the client, or null).
 */
function event_public_time_labels(string $date, ?string $start_time, ?string $end_time, ?int $viewer_id = null): array {
    $site_tz = new DateTimeZone(get_setting('timezone', 'UTC'));
    $view_tz = new DateTimeZone(display_timezone($viewer_id));

    $out = ['date_lbl' => '', 'time_lbl' => '', 'start_iso' => null, 'end_iso' => null];

    if ($start_time === null || $start_time === '') {
        // All-day / date-only event: tz-agnostic, no conversion.
        $out['date_lbl'] = date('l, F j, Y', strtotime($date));
        return $out;
    }

    $startDt = new DateTime($date . ' ' . $start_time, $site_tz);
    $startDt->setTimezone($view_tz);
    $out['date_lbl']  = $startDt->format('l, F j, Y');
    $out['time_lbl']  = $startDt->format('g:i A T');
    $out['start_iso'] = $startDt->format('c');

    if ($end_time !== null && $end_time !== '') {
        $endDt   = new DateTime($date . ' ' . $end_time, $site_tz);
        $startSt = new DateTime($date . ' ' . $start_time, $site_tz);
        if ($endDt < $startSt) $endDt->modify('+1 day'); // crossed midnight
        $endDt->setTimezone($view_tz);
        $out['time_lbl'] .= ' &ndash; ' . $endDt->format('g:i A T');
        $out['end_iso']   = $endDt->format('c');
    }

    return $out;
}

function display_timezone(?int $user_id = null): string {
    static $cache = [];
    $site_tz = get_setting('timezone', 'UTC');
    $uid = $user_id ?? ($_SESSION['user_id'] ?? null);
    if (!$uid) return $site_tz;
    if (!array_key_exists($uid, $cache)) {
        $stmt = get_db()->prepare('SELECT timezone FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $tz = (string)$stmt->fetchColumn();
        $stmt->closeCursor();
        $cache[$uid] = ($tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true)) ? $tz : null;
    }
    return $cache[$uid] ?? $site_tz;
}

/**
 * Re-anchor every timed event's stored wall-clock from $oldTz to $newTz so each
 * event keeps its real absolute instant when the site timezone is changed.
 *
 * Event times are stored as wall-clock in the site timezone, so naively changing
 * the site tz would silently shift every event's displayed time (and desync the
 * UTC reminder schedule). By converting the stored wall-clock through old->new,
 * the absolute instant is preserved: no viewer's displayed time changes, and
 * reminders (stored in UTC) stay valid. All-day events (no start_time) are
 * date-only and tz-agnostic, so they are left untouched. Returns events updated.
 *
 * Call this BEFORE persisting the new timezone setting. Safe to nest inside an
 * existing transaction; rolls back its own work and returns 0 on failure.
 */
function rebase_event_times_for_tz_change(PDO $db, string $oldTz, string $newTz): int {
    if ($oldTz === $newTz || $oldTz === '' || $newTz === '') return 0;
    $known = DateTimeZone::listIdentifiers();
    if (!in_array($oldTz, $known, true) || !in_array($newTz, $known, true)) return 0;

    $from = new DateTimeZone($oldTz);
    $to   = new DateTimeZone($newTz);

    $rows = $db->query(
        "SELECT id, start_date, start_time, end_date, end_time
           FROM events
          WHERE start_time IS NOT NULL AND start_time <> ''"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;

    $upd = $db->prepare('UPDATE events SET start_date=?, start_time=?, end_date=?, end_time=? WHERE id=?');
    $ownTxn = !$db->inTransaction();
    if ($ownTxn) $db->exec('BEGIN IMMEDIATE');
    try {
        $n = 0;
        foreach ($rows as $r) {
            $startDt = new DateTime($r['start_date'] . ' ' . $r['start_time'], $from);
            $startDt->setTimezone($to);
            $newSd = $startDt->format('Y-m-d');
            $newSt = $startDt->format('H:i');

            $newEd = null; $newEt = null;
            if (!empty($r['end_time'])) {
                // End instant uses the explicit end_date if set, else the ORIGINAL start_date.
                $endBase = $r['end_date'] ?: $r['start_date'];
                $endDt = new DateTime($endBase . ' ' . $r['end_time'], $from);
                $endDt->setTimezone($to);
                $newEt = $endDt->format('H:i');
                $endDate = $endDt->format('Y-m-d');
                // Mirror the editor convention: only store end_date when it differs from start.
                $newEd = ($endDate !== $newSd) ? $endDate : null;
            } elseif (!empty($r['end_date'])) {
                // Multi-day span without an end time: dates are tz-agnostic, keep as-is.
                $newEd = $r['end_date'];
            }

            $upd->execute([$newSd, $newSt, $newEd, $newEt, $r['id']]);
            $n++;
        }
        if ($ownTxn) $db->commit();
        return $n;
    } catch (Throwable $e) {
        if ($ownTxn && $db->inTransaction()) $db->rollBack();
        error_log('[GameNight] rebase_event_times_for_tz_change failed: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Returns the approval_status a new event_invites row should be created with,
 * given the source of the signup:
 *   - 'creator' — added by the creator/manager via the editor (always 'approved')
 *   - 'self'    — user self-signed-up via the sign-up button or walk-in QR
 *
 * Self-signups are 'pending' only if the event has requires_approval=1, otherwise
 * 'approved' (preserving current behavior for events without the gate enabled).
 */
function invite_approval_status(int $event_id, string $source): string {
    if ($source === 'creator') return 'approved';
    $stmt = get_db()->prepare('SELECT requires_approval FROM events WHERE id = ?');
    $stmt->execute([$event_id]);
    return ((int)$stmt->fetchColumn() === 1) ? 'pending' : 'approved';
}

/**
 * Notify the event creator that a new pending signup is waiting for approval.
 * Used by walk-in and self-signup paths. Quietly does nothing if notifications
 * are globally disabled. Caller must have already loaded auth.php (which defines
 * send_notification()) — this function does not include it, because doing so
 * would redeclare conflict with auth_dl.php in contexts like walkin.php.
 */
function notify_creator_of_pending(int $event_id, string $signup_username): void {
    if (get_setting('notifications_enabled', '0') !== '1') return;
    if (!function_exists('send_notification')) return;
    $db = get_db();
    $stmt = $db->prepare('SELECT e.title, e.start_date, u.username, u.email, u.phone, u.preferred_contact
                          FROM events e JOIN users u ON u.id = e.created_by WHERE e.id = ?');
    $stmt->execute([$event_id]);
    $row = $stmt->fetch();
    $stmt->closeCursor();
    if (!$row) return;
    $month  = substr($row['start_date'], 0, 7);
    $url    = get_site_url() . '/calendar.php?m=' . urlencode($month) . '&open=' . $event_id . '&date=' . urlencode($row['start_date']);
    $signup_username = event_guest_name_text($signup_username, event_league_names($db, $event_id));   // the league's name (issue 210)
    $smsBody = "$signup_username is waiting for your approval to join:\n{$row['title']}\nWhen: " . date('D, M j', strtotime((string)$row['start_date'])) . "\n\nReview: $url";
    $htmlBody = '<p><strong>' . htmlspecialchars($signup_username) . '</strong> is waiting for your approval to join '
              . '<em>' . htmlspecialchars($row['title']) . '</em> on ' . htmlspecialchars($row['start_date']) . '.</p>'
              . '<p style="margin-top:1.5rem"><a href="' . htmlspecialchars($url) . '" style="background:#2563eb;color:#fff;padding:.5rem 1.2rem;border-radius:6px;text-decoration:none;font-weight:600">Review Pending Signups</a></p>';
    send_notification($row['username'], $row['email'] ?? '', $row['phone'] ?? '',
        $row['preferred_contact'] ?? 'email',
        'New signup waiting for approval: ' . $row['title'],
        $smsBody, $htmlBody);
}

/**
 * Cascade-delete a league and all its dependent rows:
 *   events -> (poker_sessions -> poker_players/payouts/timer_state), event_invites,
 *   event_exceptions, event_notifications_sent, comments; then league_join_requests,
 *   league_members, leagues.
 * Used by the league-owner delete UI AND by the user-delete cleanup when a league
 * would otherwise become orphaned.
 */
function delete_league_cascade(PDO $db, int $league_id): void {
    $evIds = $db->prepare('SELECT id FROM events WHERE league_id = ?');
    $evIds->execute([$league_id]);
    $evIds = array_map('intval', array_column($evIds->fetchAll(), 'id'));

    if (!empty($evIds)) {
        $placeholders = implode(',', array_fill(0, count($evIds), '?'));

        // An event's invite cover picture goes with it (v1.45.2): read here,
        // while the rows exist, and removed once they are gone. Until then a
        // league's deleted events left their pictures on disk.
        require_once __DIR__ . '/_invite_design.php';
        $evCovers = [];
        foreach ($evIds as $evCoverId) {
            $evCover = invite_design_for_event($db, $evCoverId)['cover'];
            if ($evCover !== '') $evCovers[] = $evCover;
        }

        // Poker-session cascade
        $sessIds = $db->prepare("SELECT id FROM poker_sessions WHERE event_id IN ($placeholders)");
        $sessIds->execute($evIds);
        $sessIds = array_map('intval', array_column($sessIds->fetchAll(), 'id'));
        if (!empty($sessIds)) {
            $sp = implode(',', array_fill(0, count($sessIds), '?'));
            $db->prepare("DELETE FROM poker_players  WHERE session_id IN ($sp)")->execute($sessIds);
            $db->prepare("DELETE FROM poker_payouts  WHERE session_id IN ($sp)")->execute($sessIds);
            $db->prepare("DELETE FROM timer_state    WHERE session_id IN ($sp)")->execute($sessIds);
            $db->prepare("DELETE FROM poker_sessions WHERE id         IN ($sp)")->execute($sessIds);
        }

        $db->prepare("DELETE FROM event_invites    WHERE event_id IN ($placeholders)")->execute($evIds);
        $db->prepare("DELETE FROM event_exceptions WHERE event_id IN ($placeholders)")->execute($evIds);
        try { $db->prepare("DELETE FROM event_notifications_sent WHERE event_id IN ($placeholders)")->execute($evIds); } catch (Throwable $e) {}
        try { $db->prepare("DELETE FROM pending_notifications    WHERE event_id IN ($placeholders)")->execute($evIds); } catch (Throwable $e) {}
        comment_unlink_attachments($db, "type='event' AND content_id IN ($placeholders)", $evIds);
        $db->prepare("DELETE FROM comments WHERE type='event' AND content_id IN ($placeholders)")->execute($evIds);
        $db->prepare("DELETE FROM events   WHERE id IN ($placeholders)")->execute($evIds);
        foreach ($evCovers as $evCover) invite_design_cover_unlink($evCover);
    }

    // League-scoped posts and their comments
    try {
        $postIds = $db->prepare('SELECT id FROM posts WHERE league_id = ?');
        $postIds->execute([$league_id]);
        $postIds = array_map('intval', array_column($postIds->fetchAll(), 'id'));
        if (!empty($postIds)) {
            $pp = implode(',', array_fill(0, count($postIds), '?'));
            comment_unlink_attachments($db, "type='post' AND content_id IN ($pp)", $postIds);
            $db->prepare("DELETE FROM comments WHERE type='post' AND content_id IN ($pp)")->execute($postIds);
            $db->prepare("DELETE FROM posts WHERE id IN ($pp)")->execute($postIds);
        }
    } catch (Throwable $e) {}

    $db->prepare('DELETE FROM league_join_requests WHERE league_id = ?')->execute([$league_id]);
    $db->prepare('DELETE FROM league_members       WHERE league_id = ?')->execute([$league_id]);
    // api_keys references the league without ON DELETE CASCADE, so the row
    // delete below fails while a key exists (a league with an API key could not
    // be deleted, and its last member's account deletion died the same way).
    $db->prepare('DELETE FROM api_request_log WHERE key_id IN (SELECT id FROM api_keys WHERE league_id = ?)')->execute([$league_id]);
    $db->prepare('DELETE FROM api_keys            WHERE league_id = ?')->execute([$league_id]);
    $db->prepare('DELETE FROM leagues              WHERE id = ?')        ->execute([$league_id]);
}

/**
 * Fully delete a user and all associated data (invites, comments, tokens, etc.).
 * Poker players are soft-removed (removed=1) to preserve game history.
 *
 * League ownership: if the user owns any leagues, ownership auto-transfers to the
 * longest-tenured manager (or oldest member if no managers). If no one else is
 * in the league, the league is cascade-deleted.
 */
function delete_user_account(int $user_id): void {
    $db = get_db();
    $un = $db->prepare('SELECT username FROM users WHERE id = ?');
    $un->execute([$user_id]);
    $username = $un->fetchColumn();
    $un->closeCursor();

    // Best effort: end their sessions on every FinalTable that has a key. A
    // sign-out there is not a ban - the next sign-in through the bridge works
    // as before - but the account is about to stop existing here, so the
    // bridge will refuse it. Never blocks the delete.
    try {
        require_once __DIR__ . '/_finaltable.php';
        finaltable_sign_out_everywhere($db, $user_id);
    } catch (Throwable $e) { /* best-effort */ }

    // ── League ownership transfer / cascade delete for orphaned leagues ──
    $ownedStmt = $db->prepare('SELECT id FROM leagues WHERE owner_id = ?');
    $ownedStmt->execute([$user_id]);
    foreach ($ownedStmt->fetchAll() as $ownedRow) {
        $league_id = (int)$ownedRow['id'];
        // Find a successor: prefer manager, fall back to any member, excluding the deleted user
        $succ = $db->prepare(
            "SELECT user_id FROM league_members
             WHERE league_id = ? AND user_id <> ? AND user_id IS NOT NULL
             ORDER BY CASE role WHEN 'manager' THEN 0 ELSE 1 END, joined_at ASC
             LIMIT 1"
        );
        $succ->execute([$league_id, $user_id]);
        $new_owner = $succ->fetchColumn();
        $succ->closeCursor();
        if ($new_owner) {
            $db->prepare('UPDATE leagues SET owner_id = ? WHERE id = ?')->execute([(int)$new_owner, $league_id]);
            $db->prepare("UPDATE league_members SET role = 'owner' WHERE league_id = ? AND user_id = ?")
               ->execute([$league_id, (int)$new_owner]);
        } else {
            // Nobody else to own it — cascade-delete the whole league
            delete_league_cascade($db, $league_id);
        }
    }

    // Remove remaining league memberships (for leagues where user was member/manager, not owner)
    $db->prepare('DELETE FROM league_members WHERE user_id = ?')->execute([$user_id]);
    $db->prepare('DELETE FROM league_join_requests WHERE user_id = ?')->execute([$user_id]);

    // Personal contacts owned by this user → delete; contacts linked to this user → unlink
    try { $db->prepare('DELETE FROM user_contacts WHERE owner_user_id = ?')->execute([$user_id]); } catch (Exception $e) {}
    try { $db->prepare('UPDATE user_contacts SET linked_user_id = NULL WHERE linked_user_id = ?')->execute([$user_id]); } catch (Exception $e) {}

    // The account's own invite rows and queued notifications, by id. A typed-in
    // row that merely shares the name is someone else's invitee and stays.
    $db->prepare('DELETE FROM event_invites WHERE user_id = ?')->execute([$user_id]);
    try { $db->prepare('DELETE FROM pending_notifications WHERE user_id = ?')->execute([$user_id]); } catch (Exception $e) {}
    if ($username) {
        // Notification dedup log keyed on username — clear so re-adding the name as a custom invitee fires fresh SMS/email.
        try { $db->prepare('DELETE FROM event_notifications_sent WHERE LOWER(user_identifier) = LOWER(?)')->execute([$username]); } catch (Exception $e) {}
    }
    // NULL the user_id while preserving roster history (display_name + removed flag).
    // user_id stayed pointing at a now-dead user before; with FK enforcement on, that
    // would block the user delete.
    $db->prepare('UPDATE poker_players SET user_id = NULL, removed = 1 WHERE user_id = ?')->execute([$user_id]);
    // activity_log.user_id is NOT NULL with a FK; delete this user's audit rows (the 90d
    // cron prune would erase them eventually anyway).
    try { $db->prepare('DELETE FROM activity_log WHERE user_id = ?')->execute([$user_id]); } catch (Exception $e) {}
    // Reassign events created by this user to a fallback admin so the FK stays valid and
    // shared event history is preserved. If no other admin exists, the delete is refused.
    try {
        $hasEvents = $db->prepare('SELECT COUNT(*) FROM events WHERE created_by = ?');
        $hasEvents->execute([$user_id]);
        if ((int)db_val($hasEvents) > 0) {
            $fallback = $db->prepare("SELECT id FROM users WHERE role='admin' AND id <> ? ORDER BY id LIMIT 1");
            $fallback->execute([$user_id]);
            $fallback_id = $fallback->fetchColumn();
            $fallback->closeCursor();
            if (!$fallback_id) {
                throw new RuntimeException('Cannot delete user: they own events and there is no other admin to reassign to.');
            }
            $db->prepare('UPDATE events SET created_by = ? WHERE created_by = ?')->execute([(int)$fallback_id, $user_id]);
        }
    } catch (RuntimeException $e) { throw $e; } catch (Exception $e) {}
    // Preserve league/global posts authored by this user; null out the author pointer instead of deleting.
    try { $db->prepare('UPDATE posts SET author_id = NULL WHERE author_id = ?')->execute([$user_id]); } catch (Exception $e) {}
    comment_unlink_attachments($db, 'user_id = ?', [$user_id]);
    $db->prepare('DELETE FROM comments WHERE user_id = ?')->execute([$user_id]);
    $db->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$user_id]);
    $db->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$user_id]);
    $db->prepare('DELETE FROM email_verifications WHERE user_id = ?')->execute([$user_id]);
    $db->prepare('DELETE FROM phone_verifications WHERE user_id = ?')->execute([$user_id]);
    try { $db->prepare('DELETE FROM mfa_recovery_codes WHERE user_id = ?')->execute([$user_id]); } catch (Exception $e) {}
    try { $db->prepare('DELETE FROM sms_pending_rsvp WHERE user_id = ?')->execute([$user_id]); } catch (Exception $e) {}
    // Their message pictures go with their messages (the rows cascade on the
    // DELETE below; the files would not).
    try { require_once __DIR__ . '/_dm.php'; dm_unlink_attachments($db, 'sender_id = ?', [$user_id]); } catch (Throwable $e) {}
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$user_id]);
}

function get_site_url(): string {
    $url = get_setting('site_url');
    if ($url !== '') return rtrim($url, '/');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
           || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        ? 'https' : 'http';
    return $scheme . '://' . $host;
}

/**
 * Canonicalize a US phone number for storage and lookup.
 *
 * Accepts any format the user types:
 *   xxxxxxxxxx
 *   xxx-xxx-xxxx
 *   (xxx) xxx-xxxx
 *   xxx.xxx.xxxx
 *   +1 (xxx) xxx-xxxx
 *   1-xxx-xxx-xxxx
 *
 * Returns the canonical "XXX-XXX-XXXX" string used everywhere in the DB
 * (users.phone, event_invites.phone, league_members.contact_phone,
 * user_contacts.contact_phone). Anything that isn't a 10-digit NANP number
 * (or 11-digit with a leading 1) is returned unchanged — international
 * numbers are stored as typed.
 *
 * SMS provider calls use a separate helper, sms_normalize_phone(), which
 * converts the stored "XXX-XXX-XXXX" back to E.164 ("+1XXXXXXXXXX").
 */
/**
 * Deterministic hue (0-359) from a name, so a given user always gets the same
 * avatar color. MUST stay in sync with gnAvatarHue() in avatar.js.
 */
function avatar_hue(string $name): int {
    $s = strtolower(trim($name));
    $len = strlen($s);
    $h = 0;
    for ($i = 0; $i < $len; $i++) {
        $h = ($h * 31 + ord($s[$i])) & 0xFFFFFFFF;
    }
    return $len ? $h % 360 : 210;
}

/**
 * A circular avatar: the user's uploaded photo, or their first initial on a
 * deterministic colored circle. Self-contained inline sizing so it drops in
 * anywhere. MUST stay in sync with gnAvatarHtml() in avatar.js.
 */
function avatar_html(string $username, ?string $avatarPath = null, int $size = 32, string $extraClass = ''): string {
    $cls = 'gn-avatar' . ($extraClass !== '' ? ' ' . $extraClass : '');
    $dim = 'width:' . $size . 'px;height:' . $size . 'px';
    if ($avatarPath && preg_match('#^/uploads/[a-zA-Z0-9._/-]+$#', $avatarPath)) {
        return '<img class="' . htmlspecialchars($cls) . '" src="' . htmlspecialchars($avatarPath)
             . '" alt="' . htmlspecialchars($username) . '" style="' . $dim . '">';
    }
    $init = '?';
    if (preg_match('/[a-z0-9]/i', $username, $m)) $init = strtoupper($m[0]);
    $font = max(10, (int) round($size * 0.45));
    return '<span class="' . htmlspecialchars($cls) . '" style="' . $dim . ';background:hsl('
         . avatar_hue($username) . ',60%,30%);font-size:' . $font . 'px" aria-hidden="true">'
         . htmlspecialchars($init) . '</span>';
}

/**
 * A name as a page anyone can open shows it: "Brad Cooper" -> "Brad C.", so a
 * full name never appears there (the public league page, a public guest list
 * on the invite link). A one-word name is left alone. A second word gives an
 * initial only when it starts with a letter ("Bob (Mike's friend)" -> "Bob").
 * An underscore separates words like a space does: someone who joins by the
 * invite link as "Jane Smith" gets the account name "Jane_Smith"
 * (public_join_parse()), and that is a full name too.
 * A host can type anything as a guest's name, so an address is cut at the @
 * and a bare phone number becomes "Guest": no contact detail gets out this way.
 */
function public_short_name(string $n): string {
    $n = trim($n);
    if (($at = strpos($n, '@')) !== false) $n = trim(substr($n, 0, $at));
    if (!preg_match('/\p{L}/u', $n) && preg_match_all('/\d/', $n) >= 7) return 'Guest';
    $p = preg_split('/[\s_]+/', $n, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (!$p) return 'Guest';
    $out = (string)$p[0];
    if (isset($p[1]) && preg_match('/^\p{L}/u', $p[1])) $out .= ' ' . mb_strtoupper(mb_substr($p[1], 0, 1)) . '.';
    return $out;
}

/**
 * One group of a guest list ("Going (4)" and its name chips), for the event
 * page, the personal link and the invite link. $avatars and $known are keyed
 * by lower(name) and are only passed where the viewer may see them;
 * $known_first is the league's name mode (league_known_first(), v1.58.0).
 */
function ev_names_block(string $label, array $names, string $color, array $avatars = [], array $known = [], int $known_first = 0): string {
    if (empty($names)) return '';
    $out  = '<div style="margin-top:1rem"><div style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:' . $color . ';margin-bottom:.35rem">'
          . htmlspecialchars($label) . ' (' . count($names) . ')</div>';
    $out .= '<div style="display:flex;flex-wrap:wrap;gap:.35rem">';
    foreach ($names as $n) {
        $av = $avatars ? avatar_html($n, $avatars[strtolower($n)] ?? null, 20) . ' ' : '';
        $kn = $known[strtolower($n)] ?? '';
        $out .= '<span style="display:inline-flex;align-items:center;gap:.35rem;font-size:.85rem;color:var(--fg-334155, #334155);background:var(--bg-f1f5f9, #f1f5f9);border-radius:999px;padding:.2rem .7rem .2rem ' . ($av ? '.3rem' : '.7rem') . '">' . $av . league_name_html((string)$n, $kn, $known_first) . '</span>';
    }
    return $out . '</div></div>';
}

function normalize_phone(string $phone): string {
    $phone  = trim($phone);
    $digits = preg_replace('/\D/', '', $phone);
    // Strip leading country code 1
    if (strlen($digits) === 11 && $digits[0] === '1') {
        $digits = substr($digits, 1);
    }
    if (strlen($digits) === 10) {
        return substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6, 4);
    }
    return $phone; // unrecognized format — store as entered
}

// Resolve a typed username to the registered user's chosen case, so invitee
// names render the way the user spelled their own name when they registered.
// Falls back to the trimmed input for ad-hoc invitees who never registered.
/**
 * Resolve an invite's owning account AT WRITE TIME.
 *
 * event_invites.user_id is what confers event visibility and co-host authority
 * (see can_manage_event() and event_visibility_sql()). Linking must therefore
 * happen when the host adds the invite — that is the host's decision about a
 * person who already has an account. It must NEVER happen later BY NAME,
 * because then anyone who registers a matching username inherits the invite.
 * A backfill that ran on every request did exactly that between v0.2070 and
 * v0.2080.
 *
 * The one later link is by a PROVEN address, not a name: when an account
 * verifies the phone or email a host sent an invitation to, that invitation
 * is tied to it (claim_verified_invites() in auth.php). Holding the phone or
 * the mailbox is what the invitation was addressed to; a username is not.
 *
 * Returns null when no account matches, and a null user_id grants nothing.
 */
function resolve_invite_user_id(PDO $db, ?string $username): ?int {
    $username = trim((string)$username);
    if ($username === '') return null;
    $st = $db->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1');
    $st->execute([$username]);
    $id = $st->fetchColumn();
    $st->closeCursor();
    return $id !== false ? (int)$id : null;
}

function canonical_username(string $typed): string {
    $typed = trim($typed);
    if ($typed === '') return '';
    $stmt = get_db()->prepare('SELECT username FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1');
    $stmt->execute([$typed]);
    $row = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $row !== false ? $row : $typed;
}

/**
 * Resolve an invitee's email/phone from a user's saved contacts (user_contacts).
 *
 * Used to back-fill invites that were saved with no contact info (e.g. a contact added
 * to an event before its email/phone was on file). Matches the invite's username against
 * the contact's name OR a linked registered user's username, preferring rows that
 * actually carry an email. Returns ['email'=>'', 'phone'=>''] when nothing matches.
 */
function invitee_contact_from_contacts(PDO $db, int $ownerId, string $username): array {
    $username = trim($username);
    if ($ownerId <= 0 || $username === '') return ['email' => '', 'phone' => ''];
    $stmt = $db->prepare(
        "SELECT c.contact_email AS email, c.contact_phone AS phone
         FROM user_contacts c
         LEFT JOIN users u ON u.id = c.linked_user_id
         WHERE c.owner_user_id = ?
           AND (LOWER(c.contact_name) = LOWER(?) OR LOWER(u.username) = LOWER(?))
         ORDER BY (c.contact_email IS NOT NULL AND c.contact_email <> '') DESC, c.id
         LIMIT 1"
    );
    $stmt->execute([$ownerId, $username, $username]);
    $r = $stmt->fetch();
    $stmt->closeCursor();
    return ['email' => $r['email'] ?? '', 'phone' => $r['phone'] ?? ''];
}

/**
 * The channel each of a host's saved contacts is notified by, keyed by the
 * lower-cased contact name and, when the contact is linked, the account's
 * screen name: the linked account's own preferred_contact when there is one
 * (email / sms / whatsapp / both / none), else the contact's "Invite via".
 * Display only: the event editor lights the matching glyph beside a guest.
 * The dispatcher decides for real in guest_invite_channel(), which this
 * mirrors; a preferred address that is missing falls back to the other one
 * there, and the editor applies the same fallback on the page.
 */
function host_contact_prefs(PDO $db, int $ownerId): array {
    $out = [];
    if ($ownerId <= 0) return $out;
    try {
        $q = $db->prepare(
            "SELECT c.contact_name, c.invite_via, u.username AS linked_name, u.preferred_contact AS user_pref
             FROM user_contacts c
             LEFT JOIN users u ON u.id = c.linked_user_id
             WHERE c.owner_user_id = ?
             ORDER BY c.id"
        );
        $q->execute([$ownerId]);
        foreach ($q->fetchAll() as $r) {
            $pref = strtolower((string)($r['user_pref'] ?? ''));
            if ($pref === '') $pref = (($r['invite_via'] ?? '') === 'sms') ? 'sms' : 'email';
            foreach ([$r['contact_name'] ?? '', $r['linked_name'] ?? ''] as $n) {
                $k = strtolower(trim((string)$n));
                if ($k !== '' && !isset($out[$k])) $out[$k] = $pref;
            }
        }
    } catch (Throwable $e) { /* pre-migration DBs: no preferences to show */ }
    return $out;
}

function get_client_ip(): string {
    // REMOTE_ADDR only. Apache's mod_remoteip (Dockerfile) already replaces it
    // with the X-Real-IP header, but only when the connection itself comes
    // from a Docker bridge address, i.e. from the reverse proxy. Reading the
    // headers here as well meant any client that reached Apache another way
    // (the published port on dev, a container on the shared network) could
    // name its own address, and every per-address limit (login lockout,
    // sign-up, walk-in, TV pairing) keys on this value.
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip !== '' ? $ip : 'unknown';
}

// ── Banned addresses (v1.47.0) ───────────────────────────────────────────────
// An admin bans an address or a range on admin_bans.php. The ip_bans table is
// the record. Two files beside the database are rewritten from it on every
// change and by cron, and a third is appended to:
//   ip_bans.json  what ip_ban_enforce() reads on every request, so a banned
//                 visitor is refused without the database being opened
//   ip_bans.txt   what the host's firewall helper reads (fail2ban/sync-bans.sh)
//   ip_bans.hits  one line per refused request, folded into the table's
//                 hits / last_hit_at by ip_bans_fold_hits()
// A fourth, ip_bans.status, is written BY that helper (as root) and only read
// here, as untrusted text: ip_bans_firewall_status().

/**
 * Ranges a ban may never touch. The container's own scheduler calls cron.php
 * from 127.0.0.1, the WhatsApp container and a sister site reach the app from
 * the Docker bridge (172.16/12) with no proxy header, and 100.64/10 is how the
 * operator gets in over Tailscale. Checked when a ban is saved AND again on
 * every request, so a row put in the table by hand still refuses nobody here.
 */
const IP_BAN_PROTECTED = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
    '172.16.0.0/12', '192.168.0.0/16', '224.0.0.0/3', '::/127', 'fc00::/7', 'fe80::/10', 'ff00::/8'];
/** The widest range that can be banned: /16 for IPv4, /32 for IPv6. */
const IP_BAN_MIN_BITS_V4 = 16;
const IP_BAN_MIN_BITS_V6 = 32;
const IP_BAN_MAX_ROWS    = 500;
/** What the firewall helper may report in ip_bans.status. */
const IP_BAN_FW_RESULTS  = ['ok', 'observe', 'held', 'invalid', 'nolist', 'nofail2ban', 'nojail'];

/** A packed address with everything after the first $bits bits zeroed. */
function ip_mask(string $bin, int $bits): string {
    $mask = str_repeat("\xff", intdiv($bits, 8));
    if ($bits % 8) $mask .= chr((0xff << (8 - $bits % 8)) & 0xff);
    return $bin & str_pad($mask, strlen($bin), "\0");
}

/**
 * "203.0.113.7", "203.0.113.0/24", "2001:db8::/48" → [packed network (4 or 16
 * bytes, host bits zeroed), prefix length], or null. Strict on purpose: no
 * zone id, no brackets, no short or octal IPv4 forms (inet_pton refuses them;
 * ip2long would not). An IPv4-mapped IPv6 address (::ffff:a.b.c.d) comes back
 * as IPv4, so a ban and the client it is tested against are the same family.
 */
function ip_cidr_parse(string $s): ?array {
    $s = trim($s);
    if ($s === '' || strlen($s) > 49) return null;
    $bits = null;
    if (($p = strpos($s, '/')) !== false) {
        $b = substr($s, $p + 1);
        if (!preg_match('/^(0|[1-9]\d{0,2})$/D', $b)) return null;
        $bits = (int)$b;
        $s = substr($s, 0, $p);
    }
    if (!preg_match('/^[0-9A-Fa-f:.]{2,45}$/D', $s)) return null;
    $bin = @inet_pton($s);
    if ($bin === false) return null;
    if (strlen($bin) === 16 && strncmp($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12) === 0) {
        if ($bits !== null && $bits < 96) return null;
        $bin = substr($bin, 12);
        if ($bits !== null) $bits -= 96;
    }
    $max = strlen($bin) * 8;
    $bits ??= $max;
    return $bits > $max ? null : [ip_mask($bin, $bits), $bits];
}

/** The one spelling a ban is stored under ("203.0.113.0/24", "203.0.113.7/32"), or null. */
function ip_ban_normalize(string $in): ?string {
    $c = ip_cidr_parse($in);
    return $c ? inet_ntop($c[0]) . '/' . $c[1] : null;
}

/** A stored ban as a person writes it: a single address loses its /32 or /128. */
function ip_ban_display(string $cidr): string {
    return preg_replace('~^([0-9.]+)/32$|^([0-9a-f:]+)/128$~D', '$1$2', $cidr);
}

/** True when $inner (a parsed range or address) lies wholly inside $outer. */
function ip_cidr_contains(array $outer, array $inner): bool {
    return strlen($outer[0]) === strlen($inner[0]) && $outer[1] <= $inner[1] && ip_mask($inner[0], $outer[1]) === $outer[0];
}

function ip_cidr_overlaps(array $a, array $b): bool {
    return ip_cidr_contains($a, $b) || ip_cidr_contains($b, $a);
}

/** Why this address or range may not be banned, or null when it may. */
function ip_ban_protected(string $cidr): ?string {
    $c = ip_cidr_parse($cidr);
    if (!$c) return 'That is not an address or a range.';
    $v4 = strlen($c[0]) === 4;
    if ($c[1] < ($v4 ? IP_BAN_MIN_BITS_V4 : IP_BAN_MIN_BITS_V6)) {
        return 'Too wide: the widest range that can be banned is ' . ($v4 ? '/' . IP_BAN_MIN_BITS_V4 : '/' . IP_BAN_MIN_BITS_V6) . '.';
    }
    foreach (IP_BAN_PROTECTED as $p) {
        if (ip_cidr_overlaps($c, ip_cidr_parse($p))) return "It overlaps $p, which this server itself uses.";
    }
    return null;
}

/** The bans in force now, each with its parsed range under 'net'. One query per request. */
function ip_bans_active(bool $refresh = false): array {
    static $rows = null;
    if ($rows !== null && !$refresh) return $rows;
    $rows = [];
    foreach (get_db()->query("SELECT id, cidr, note, expires_at FROM ip_bans
                              WHERE expires_at IS NULL OR expires_at > datetime('now') ORDER BY id")->fetchAll() as $r) {
        $net = ip_cidr_parse((string)$r['cidr']);
        if ($net) { $r['net'] = $net; $rows[] = $r; }
    }
    return $rows;
}

/** The ban in force that covers this address or range, or null. For the admin pages; a request is tested by ip_ban_enforce(). */
function ip_ban_match(string $input): ?array {
    $c = ip_cidr_parse($input);
    if (!$c) return null;
    foreach (ip_bans_active() as $r) {
        if (ip_cidr_contains($r['net'], $c)) return $r;
    }
    return null;
}

/** Replace a file in one step (temp file, then rename), and not at all when nothing changed: the firewall helper is woken by a change. */
function ip_bans_write_file(string $path, string $content): void {
    if (is_file($path) && !is_link($path) && @file_get_contents($path) === $content) return;
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $content, LOCK_EX) !== strlen($content)) {
        @unlink($tmp);
        throw new RuntimeException('could not write ' . basename($path));
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('could not replace ' . basename($path));
    }
}

/**
 * Rewrite ip_bans.json and ip_bans.txt from the table. Call after every change.
 * Never called from db_init(): the entrypoint opens the database as root, and
 * these files must stay www-data's. An install that has never banned anything
 * gets no files, unless a firewall helper is waiting for a list (its status
 * file is there): given none it reports nothing, and the admin page could not
 * show the bans the firewall already holds, which is the first thing a host
 * with bans made by hand needs to see.
 */
function ip_bans_export(): void {
    $dir  = dirname(DB_PATH);
    $json = $dir . '/ip_bans.json';
    $txt  = $dir . '/ip_bans.txt';
    $rows = ip_bans_active(true);
    if (!$rows && !is_file($json) && !is_file($txt) && !is_file($dir . '/ip_bans.status')) return;
    $n = []; $lines = [];
    foreach ($rows as $r) {
        if (ip_ban_protected((string)$r['cidr']) !== null) continue;
        [$bin, $bits] = $r['net'];
        $exp = $r['expires_at'] ? (int)strtotime($r['expires_at'] . ' UTC') : 0;
        // family (4 or 16 bytes) → prefix length → network in hex → [row id, expiry epoch or 0]
        $n[strlen($bin)][$bits][bin2hex($bin)] = [(int)$r['id'], $exp];
        if (strlen($bin) === 4) $lines[] = $r['cidr'];
    }
    ip_bans_write_file($json, json_encode(['v' => 1, 'n' => $n], JSON_FORCE_OBJECT));
    // IPv4 only: the firewall helper does not handle IPv6. The trailer's count
    // lets it tell a whole list from one cut short.
    ip_bans_write_file($txt, "# gamenight-ip-bans 1\n" . ($lines ? implode("\n", $lines) . "\n" : '') . '# end ' . count($lines) . "\n");
}

/** Add the refusals logged since the last call to each ban's hits and last_hit_at. */
function ip_bans_fold_hits(): void {
    $f = dirname(DB_PATH) . '/ip_bans.hits';
    if (!is_file($f) || is_link($f)) return;
    $part = $f . '.' . bin2hex(random_bytes(4)) . '.fold';
    if (!@rename($f, $part)) return;
    $n = []; $last = [];
    foreach (@file($part, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (!preg_match('/^(\d{9,11}) (\d{1,9})$/D', $line, $m)) continue;
        $id = (int)$m[2];
        $n[$id] = ($n[$id] ?? 0) + 1;
        $last[$id] = max($last[$id] ?? 0, (int)$m[1]);
    }
    @unlink($part);
    if (!$n) return;
    $q = get_db()->prepare("UPDATE ip_bans SET hits = hits + ?, last_hit_at = MAX(COALESCE(last_hit_at, ''), ?) WHERE id = ?");
    foreach ($n as $id => $count) {
        $q->bindValue(1, $count, PDO::PARAM_INT);
        $q->bindValue(2, gmdate('Y-m-d H:i:s', $last[$id]));
        $q->bindValue(3, $id, PDO::PARAM_INT);
        $q->execute();
    }
}

/** Upkeep, from cron and before the admin page lists anything: count refusals, drop bans whose time is up, rewrite the files. Returns how many expired. */
function ip_bans_maintain(): int {
    ip_bans_fold_hits();
    $gone = (int)get_db()->exec("DELETE FROM ip_bans WHERE expires_at IS NOT NULL AND expires_at <= datetime('now')");
    ip_bans_export();
    return $gone;
}

/**
 * What the host's firewall helper last reported, or null when there is no
 * helper (or nothing readable from it). The file sits in a directory the web
 * server can write, so every value is checked against a closed shape before it
 * is believed, and 'in_step' is only true when the report is recent, was made
 * in enforce mode, covers the list as it is on disk right now, left nothing
 * still to add or lift, and found the firewall chain actually holding the rules.
 */
function ip_bans_firewall_status(): ?array {
    $dir = dirname(DB_PATH);
    $f   = $dir . '/ip_bans.status';
    if (!is_file($f) || is_link($f)) return null;
    $raw = @file_get_contents($f, false, null, 0, 65536);
    if (!is_string($raw) || $raw === '') return null;
    $s = ['time' => 0, 'mode' => '', 'result' => '', 'detail' => '', 'list_sha256' => '', 'listed' => 0,
          'to_add' => 0, 'to_remove' => 0, 'added' => 0, 'removed' => 0, 'chain' => '', 'other' => 0, 'jail' => []];
    foreach (explode("\n", $raw) as $line) {
        if (!preg_match('/^([a-z_0-9]{1,16})=(.{0,120})$/D', $line, $m)) continue;
        [, $k, $v] = $m;
        switch ($k) {
            case 'time': case 'listed': case 'to_add': case 'to_remove': case 'added': case 'removed': case 'other':
                if (preg_match('/^\d{1,12}$/D', $v)) $s[$k] = (int)$v;
                break;
            case 'mode':
                if ($v === 'observe' || $v === 'enforce') $s[$k] = $v;
                break;
            case 'result':
                if (in_array($v, IP_BAN_FW_RESULTS, true)) $s[$k] = $v;
                break;
            case 'chain':
                if (in_array($v, ['ok', 'missing', 'skipped'], true)) $s[$k] = $v;
                break;
            case 'detail':
                if (preg_match('~^[A-Za-z0-9 .,:/-]{0,80}$~D', $v)) $s[$k] = $v;
                break;
            case 'list_sha256':
                if (preg_match('/^[0-9a-f]{64}$/D', $v)) $s[$k] = $v;
                break;
            case 'jail':
                if (count($s['jail']) < 1000 && ($c = ip_ban_normalize($v)) !== null) $s['jail'][] = $c;
                break;
        }
    }
    $now = time();
    if ($s['time'] <= 0 || $s['time'] > $now + 300 || $s['result'] === '' || $s['mode'] === '') return null;
    $s['age']   = max(0, $now - $s['time']);
    $s['stale'] = $s['age'] > 1800;
    $txt = $dir . '/ip_bans.txt';
    $sha = is_file($txt) ? (string)@hash_file('sha256', $txt) : '';
    $s['current'] = $sha !== '' && hash_equals($sha, $s['list_sha256']);
    $s['in_step'] = !$s['stale'] && $s['mode'] === 'enforce' && $s['result'] === 'ok' && $s['current']
                    && $s['to_add'] === 0 && $s['to_remove'] === 0
                    && ($s['chain'] === 'ok' || $s['chain'] === 'skipped');
    unset($s['list_sha256']);
    return $s;
}

/**
 * Refuse a banned address. Called once, as the last statement of this file, so
 * it runs for every page, *_dl.php, /api, /mcp, /oauth, webhook and cron.php
 * before a session or the database exists. Reads ip_bans.json and nothing
 * else; anything wrong with that file lets the request through (a broken list
 * must never lock the site). Not for the command line, and switched off by
 * define('IP_BANS_DISABLED', true) in config.php, the way back in for an admin
 * who has banned themselves. Static files are served by Apache and never get
 * here: the firewall helper is what keeps a banned address off those.
 */
function ip_ban_enforce(): void {
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') return;
    if (defined('IP_BANS_DISABLED') && IP_BANS_DISABLED) return;
    try {
        $dir = dirname(DB_PATH);
        $raw = @file_get_contents($dir . '/ip_bans.json', false, null, 0, 262144);
        if (!is_string($raw) || $raw === '') return;
        $ip = ip_cidr_parse((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        if (!$ip || $ip[1] !== strlen($ip[0]) * 8) return;
        $d    = json_decode($raw, true);
        $sets = is_array($d) ? ($d['n'][strlen($ip[0])] ?? null) : null;
        if (!is_array($sets)) return;
        $hit = null;
        $now = time();
        foreach ($sets as $bits => $set) {
            $bits = (int)$bits;
            if ($bits < 1 || $bits > $ip[1] || !is_array($set)) continue;
            $e = $set[bin2hex(ip_mask($ip[0], $bits))] ?? null;
            if (is_array($e) && (empty($e[1]) || (int)$e[1] > $now)) { $hit = $e; break; }
        }
        if ($hit === null) return;
        foreach (IP_BAN_PROTECTED as $p) {
            if (ip_cidr_contains(ip_cidr_parse($p), $ip)) return;
        }
        // Counted in a file, not the database: this path opens no connection.
        // Capped, so a flood cannot grow it without limit between two folds.
        $h = $dir . '/ip_bans.hits';
        if ((int)@filesize($h) < 262144) @file_put_contents($h, $now . ' ' . (int)($hit[0] ?? 0) . "\n", FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {
        return;
    }
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    // Worded apart from the admin gate's "Access denied." so the two can be told apart.
    exit('Access denied (address blocked).');
}

/**
 * The style attribute of rich text: a short allowlist of presentation
 * properties with plain values. Anything that positions, layers, hides or
 * loads (position, z-index, display, opacity, transform, url(), expression)
 * is dropped, so a stored post cannot lay a clickjacking overlay over the
 * page or borrow the site's own layout. Returns '' when nothing survives.
 */
function sanitize_style(string $style): string {
    static $allowed = ['color', 'background-color', 'background', 'text-align', 'text-decoration', 'text-indent',
        'font-size', 'font-weight', 'font-style', 'font-family', 'line-height',
        'margin-left', 'margin-right', 'padding-left', 'padding-right', 'width', 'height', 'max-width',
        'border', 'border-collapse', 'border-color', 'border-width', 'border-style', 'vertical-align',
        'list-style-type', 'white-space'];
    $out = [];
    foreach (explode(';', $style) as $decl) {
        if (strpos($decl, ':') === false) continue;
        [$prop, $val] = explode(':', $decl, 2);
        $prop = strtolower(trim($prop));
        $val  = trim($val);
        if (!in_array($prop, $allowed, true) || $val === '' || strlen($val) > 120) continue;
        if (!preg_match('/^[a-zA-Z0-9#%.,()\'" -]+$/', $val)) continue;
        if (preg_match('/url\s*\(|expression|javascript|important|\\\\/i', $val)) continue;
        // background is a colour here, never an image.
        if ($prop === 'background' && !preg_match('/^(#[0-9a-fA-F]{3,8}|[a-zA-Z]+|rgba?\([0-9., %]+\))$/', $val)) continue;
        $out[] = $prop . ': ' . $val;
    }
    return implode('; ', $out);
}

/**
 * A log copy of an outbound message with its secrets blanked: six-digit
 * codes and the token of any link (rsvp.php?token=…, reset_password.php?token=…).
 * The message itself is sent unredacted; only what is kept afterwards (the
 * SMS log the admin can read for ninety days) carries the blanks.
 */
function redact_secrets(string $text): string {
    $text = preg_replace('/(?<!\d)\d{6}(?!\d)/', '••••••', $text);
    return preg_replace('/([?&](?:token|t|key|code|c)=)[A-Za-z0-9_-]{8,}/', '$1…', $text);
}

/**
 * Sanitize HTML from the WYSIWYG editor.
 * Allows safe formatting tags and attributes; strips scripts,
 * event handlers, and dangerous URL schemes.
 */
function sanitize_html(string $html): string {
    if (trim($html) === '') return '';

    $allowed_tags = [
        'p', 'br', 'hr', 'div', 'span',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'strong', 'em', 'u', 's', 'b', 'i',
        'ul', 'ol', 'li',
        'blockquote', 'pre', 'code',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption',
        'a', 'img',
        'iframe',
    ];

    // Per-tag allowed attributes (in addition to global ones)
    $tag_attrs = [
        'a'      => ['href', 'title', 'target', 'rel'],
        'img'    => ['src', 'alt', 'width', 'height', 'title'],
        'td'     => ['colspan', 'rowspan'],
        'th'     => ['colspan', 'rowspan', 'scope'],
        'iframe' => ['src', 'width', 'height', 'title', 'allow', 'allowfullscreen', 'frameborder', 'loading', 'referrerpolicy'],
    ];
    // style only, through sanitize_style(). No class (it would borrow the
    // site's own modal and layout classes) and no id (it would clobber the
    // ids page scripts look up); nothing on the site styles a class an
    // editor emits.
    $global_attrs = ['style'];
    $safe_schemes = ['http', 'https', 'mailto'];

    // iframe sources are restricted to known-safe embed providers. Anything else
    // gets the iframe tag itself unwrapped (text content kept, frame discarded).
    // Hosts are matched on the URL host being equal to or a subdomain of one of these.
    $iframe_allowed_hosts = [
        'youtube.com', 'youtube-nocookie.com',
        'vimeo.com', 'player.vimeo.com',
        'open.spotify.com',
        'twitch.tv',
        'google.com',  // for /maps/embed; path is checked below
    ];

    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>');
    libxml_clear_errors();

    // True if $url's host is an allowed iframe provider AND, for google.com,
    // the path is /maps/embed (so we don't allow arbitrary google subpages).
    $iframe_src_ok = function (string $url) use ($iframe_allowed_hosts): bool {
        $url = trim($url);
        if ($url === '') return false;
        // A backslash or an @ makes parse_url() and the browser disagree about
        // the host ("https://evil.example\@youtube.com/" is evil.example to a
        // browser): refused outright (v1.39.0).
        if (strpbrk($url, "\\@") !== false) return false;
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return false;
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return false;
        $host = strtolower($parts['host']);
        $path = $parts['path'] ?? '';
        foreach ($iframe_allowed_hosts as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                // Restrict google.com to the maps embed path; other google subpaths are not safe.
                if ($allowed === 'google.com' && strpos($path, '/maps/embed') !== 0) return false;
                return true;
            }
        }
        return false;
    };

    $walk = function (DOMNode $node) use (
        &$walk, $allowed_tags, $tag_attrs, $global_attrs, $safe_schemes, $iframe_src_ok
    ): void {
        $to_remove = [];
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_COMMENT_NODE) {
                $to_remove[] = [$child, false];
                continue;
            }
            if ($child->nodeType !== XML_ELEMENT_NODE) continue;

            $tag = strtolower($child->nodeName);

            if (!in_array($tag, $allowed_tags, true)) {
                // Walk the subtree BEFORE queueing the unwrap. Unwrapping promotes
                // this element's children into $node after the loop above has
                // already finished, so anything not sanitized here is emitted
                // verbatim: <div><font><img onerror=...></font></div> survived a
                // full pass, because <font> is not allowed and so was never
                // walked. One extra wrapper bought one extra pass, which is why
                // sanitizing twice was not the mitigation it looked like.
                $walk($child);
                $to_remove[] = [$child, true]; // unwrap: keep text, drop tag
                continue;
            }

            // Iframes: must point at a known-safe embed provider, or the whole tag is unwrapped.
            if ($tag === 'iframe') {
                $src = $child->getAttribute('src');
                if (!$iframe_src_ok($src)) {
                    $walk($child); // same reason as above
                    $to_remove[] = [$child, true];
                    continue;
                }
            }

            // Strip disallowed attributes
            $drop_attrs = [];
            foreach ($child->attributes as $attr) {
                $name    = strtolower($attr->name);
                $allowed = array_merge($global_attrs, $tag_attrs[$tag] ?? []);
                if (!in_array($name, $allowed, true)) {
                    $drop_attrs[] = $name;
                    continue;
                }
                // Validate URL attributes
                if (in_array($name, ['href', 'src'], true)) {
                    $val    = trim($attr->value);
                    $scheme = strtolower(strtok($val, ':'));
                    // Only allow raster data URIs (not SVG, which can embed JS)
                    $safeDataUri = preg_match(
                        '#^data:image/(jpeg|png|gif|webp);base64,[a-zA-Z0-9+/=]+$#',
                        $val
                    );
                    $safe   = in_array($scheme, $safe_schemes, true)
                           || str_starts_with($val, '/')
                           || str_starts_with($val, '#')
                           || $safeDataUri;
                    if (!$safe) $drop_attrs[] = $name;
                }
                // Keep only the allowlisted presentation properties.
                if ($name === 'style') {
                    $style = sanitize_style($attr->value);
                    if ($style === '') $drop_attrs[] = 'style';
                    else $child->setAttribute('style', $style);
                }
                // Force external links to open safely
                if ($name === 'target') {
                    $child->setAttribute('target', '_blank');
                    $rel = $child->getAttribute('rel');
                    if (strpos($rel, 'noopener') === false) {
                        $child->setAttribute('rel', trim($rel . ' noopener noreferrer'));
                    }
                }
            }
            foreach ($drop_attrs as $a) $child->removeAttribute($a);

            $walk($child);
        }

        foreach ($to_remove as [$child, $unwrap]) {
            if ($unwrap) {
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
            }
            if ($child->parentNode) $child->parentNode->removeChild($child);
        }
    };

    $body = $doc->getElementsByTagName('body')->item(0);
    if (!$body) return '';
    $walk($body);

    $out = '';
    foreach ($body->childNodes as $child) {
        $out .= $doc->saveHTML($child);
    }
    return $out;
}

/**
 * One row, or one value, from a statement, with the read finished.
 *
 * A statement read once and left alone keeps a read open on the connection,
 * and the next save is refused at once if another request is saving (see
 * db_append() below). Where the fetch has a line of its own, closeCursor()
 * on the next line does the same; these are for a fetch that sits inside an
 * expression: an if, an argument, the array a page answers with.
 */
function db_one(PDOStatement $st, int $mode = PDO::FETCH_DEFAULT) {
    $row = $st->fetch($mode);
    $st->closeCursor();
    return $row;
}
function db_val(PDOStatement $st) {
    $v = $st->fetchColumn();
    $st->closeCursor();
    return $v;
}

/** SQLite's "database is locked" (SQLITE_BUSY), by the text PDO reports it with. */
function db_is_lock_error(Throwable $e): bool {
    return $e instanceof PDOException && stripos($e->getMessage(), 'database is locked') !== false;
}

/**
 * Insert one self-contained row into an append-only table (a log), and get it
 * saved even when this connection cannot write.
 *
 * Why it sometimes cannot: a statement read with one fetch() and still held
 * in a variable keeps a read open on the connection. While it is open, this
 * connection's next write is refused AT ONCE with "database is locked" if
 * any other request is saving at that instant or has saved since the read
 * began. busy_timeout does not apply: SQLite will not wait to turn a read
 * into a write, and the read belongs to some caller up the stack. The same
 * holds for a write inside beginTransaction() after a read; a transaction
 * that reads and then writes starts with exec('BEGIN IMMEDIATE'), which
 * does wait its turn.
 *
 * On live this lost game-log and activity lines, answered an error for
 * actions that had already been saved, and (in sms_log() and _log_email(),
 * which dropped a failed write) let a message go out with nothing in the
 * send log. A second connection has no read open, so it waits its turn like
 * any writer and the row is saved.
 *
 * Not inside a transaction: a row saved on the side would outlive a
 * rollback, so there the error stays the caller's to handle, as it always was.
 *
 * Returns the new row's id, or null when it could not be saved at all (noted
 * in the error log): a log line must never turn a finished action into an
 * error page. Anything that is not a lock error still throws.
 *
 * For a row that nothing else in the request depends on. It is not a way to
 * make an ordinary write succeed: the fix for those is to finish the read
 * first (closeCursor(), fetchAll(), or let the statement go out of scope).
 */
function db_append(string $sql, array $params = []): ?int {
    $db = get_db();
    try {
        $db->prepare($sql)->execute($params);
        return (int)$db->lastInsertId();
    } catch (PDOException $e) {
        if (!db_is_lock_error($e) || $db->inTransaction()) throw $e;
    }
    $table = preg_match('/INSERT\s+INTO\s+([a-z_]+)/i', $sql, $m) ? $m[1] : 'a log table';
    try {
        $side = new PDO('sqlite:' . DB_PATH);
        $side->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $side->exec('PRAGMA busy_timeout = 5000');
        $side->exec('PRAGMA foreign_keys = ON');
        $side->prepare($sql)->execute($params);
        $id = (int)$side->lastInsertId();
        $side = null;
        error_log("GameNight: a $table row was saved on a second connection (this one had a read left open and was refused)");
        return $id;
    } catch (Throwable $e2) {
        error_log("GameNight: a $table row could not be saved: " . $e2->getMessage());
        return null;
    }
}

function db_log_activity(int $user_id, string $action, string $severity = 'info'): void {
    // Strip control characters to prevent log injection
    $action = preg_replace('/[\x00-\x1F\x7F]/', '', $action);
    db_append('INSERT INTO activity_log (user_id, action, ip, severity) VALUES (?, ?, ?, ?)',
              [$user_id, $action, get_client_ip(), $severity]);
}

function db_log_anon_activity(string $action, string $severity = 'info'): void {
    $action = preg_replace('/[\x00-\x1F\x7F]/', '', $action);
    db_append('INSERT INTO activity_log (user_id, action, ip, severity) VALUES (0, ?, ?, ?)',
              [$action, get_client_ip(), $severity]);
}

// ── Sign-up mail guard (v1.19.8) ─────────────────────────────────────────────
// A verification email can reach someone who never signed up: a script that
// feeds one victim's address to many sites' sign-up forms ("subscription
// bombing", seen here 2026-11-06). Three guards: the mail carries a stop link
// whose address lands in email_suppressions and is then refused by
// register_user() and send_verification_email(); each account gets a bounded
// number of verification mails (auth.php, VERIFY_EMAIL_SENDS_PER_*); and a
// sign-up that never verifies is removed after UNVERIFIED_ACCOUNT_DAYS by
// cron.php through sweep_unverified_accounts(), which frees the address and
// ends its life as a resend target.

/** The key in a stop link: an HMAC of the address under the app secret. */
function email_stop_key(string $email): string {
    return hash_hmac('sha256', 'email-stop:' . strtolower(trim($email)), APP_SECRET);
}

/** The stop link itself: the address (base64url) and its key. */
function email_stop_url(string $email): string {
    $e = rtrim(strtr(base64_encode(strtolower(trim($email))), '+/', '-_'), '=');
    return get_site_url() . '/email_stop.php?e=' . $e . '&k=' . email_stop_key($email);
}

/** Decodes a stop link's e= parameter; '' when it is not an address. */
function email_stop_decode(string $e): string {
    $raw = base64_decode(strtr($e, '-_', '+/'), true);
    if ($raw === false) return '';
    $raw = strtolower(trim($raw));
    return (strlen($raw) <= 254 && filter_var($raw, FILTER_VALIDATE_EMAIL)) ? $raw : '';
}

function email_suppressed(string $email): bool {
    $email = strtolower(trim($email));
    if ($email === '') return false;
    $q = get_db()->prepare('SELECT 1 FROM email_suppressions WHERE email = ?');
    $q->execute([$email]);
    $hit = (bool)$q->fetchColumn();
    $q->closeCursor();
    return $hit;
}

function email_suppress(string $email, string $reason = ''): void {
    get_db()->prepare('INSERT OR IGNORE INTO email_suppressions (email, reason, ip) VALUES (?, ?, ?)')
            ->execute([strtolower(trim($email)), $reason, get_client_ip()]);
}

function email_unsuppress(string $email): void {
    get_db()->prepare('DELETE FROM email_suppressions WHERE email = ?')->execute([strtolower(trim($email))]);
}

/** c***@example.com, for a log line an admin reads. */
function email_masked(string $email): string {
    $at = strpos($email, '@');
    if ($at === false) return $email === '' ? '' : '***';
    return substr($email, 0, 1) . '***' . substr($email, $at);
}

/**
 * Sign-ups that never verified and hold nothing: a password was set (walk-in,
 * API and admin-made accounts have none and are left alone), never signed in,
 * the chosen channel still unverified, and no invite, league, game, hosted
 * event, join request, contact or comment. $olderThanDays keeps to accounts at
 * least that old; $email to the accounts carrying that address.
 */
function unverified_signup_ids(?int $olderThanDays = null, ?string $email = null): array {
    $sql = "SELECT u.id FROM users u
            WHERE u.role = 'user' AND u.last_login IS NULL
              AND COALESCE(u.password_hash, '') <> ''
              AND ((COALESCE(u.verification_method, 'email') = 'email' AND u.email_verified = 0)
                   OR (u.verification_method IN ('sms', 'whatsapp') AND u.phone_verified = 0))
              AND NOT EXISTS (SELECT 1 FROM event_invites ei WHERE ei.user_id = u.id)
              AND NOT EXISTS (SELECT 1 FROM league_members lm WHERE lm.user_id = u.id)
              AND NOT EXISTS (SELECT 1 FROM poker_players pp WHERE pp.user_id = u.id)
              AND NOT EXISTS (SELECT 1 FROM events e WHERE e.created_by = u.id)
              AND NOT EXISTS (SELECT 1 FROM league_join_requests jr WHERE jr.user_id = u.id)
              AND NOT EXISTS (SELECT 1 FROM user_contacts uc WHERE uc.owner_user_id = u.id)
              AND NOT EXISTS (SELECT 1 FROM comments c WHERE c.user_id = u.id)";
    $args = [];
    if ($olderThanDays !== null) { $sql .= " AND u.created_at < datetime('now', ?)"; $args[] = '-' . max(1, $olderThanDays) . ' days'; }
    if ($email !== null)         { $sql .= ' AND LOWER(u.email) = ?'; $args[] = strtolower(trim($email)); }
    $q = get_db()->prepare($sql . ' ORDER BY u.id');
    $q->execute($args);
    $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    $q->closeCursor();
    return $ids;
}

/**
 * Removes one such account through delete_user_account() and leaves a line in
 * the activity log under user 0 (the account's own rows go with it). Returns
 * the username, '' when the id is gone.
 */
function remove_unverified_signup(int $id, string $why): string {
    $q = get_db()->prepare('SELECT username, email, phone, created_at FROM users WHERE id = ?');
    $q->execute([$id]);
    $u = $q->fetch(PDO::FETCH_ASSOC);
    $q->closeCursor();
    if (!$u) return '';
    delete_user_account($id);
    $contact = ($u['email'] ?? '') !== '' ? email_masked((string)$u['email']) : 'phone ending ' . substr((string)$u['phone'], -4);
    db_log_anon_activity("removed unverified sign-up {$u['username']} ($contact, registered {$u['created_at']}): $why");
    return (string)$u['username'];
}

/** cron.php: every such sign-up older than UNVERIFIED_ACCOUNT_DAYS. Returns the usernames removed. */
function sweep_unverified_accounts(): array {
    $gone = [];
    foreach (unverified_signup_ids(UNVERIFIED_ACCOUNT_DAYS) as $id) {
        $name = remove_unverified_signup($id, 'never verified within ' . UNVERIFIED_ACCOUNT_DAYS . ' days');
        if ($name !== '') $gone[] = $name;
    }
    return $gone;
}

/**
 * Expand a list of events into a by-date map within [rangeStart, rangeEnd].
 * Each entry is array_merged with ['occurrence_start' => YYYY-MM-DD].
 */
function build_event_by_date(array $events, string $rangeStart, string $rangeEnd, DateTimeZone $tz): array {
    // Events are stored as wall-clock in the SITE timezone; the calendar grid is
    // drawn in the VIEWER timezone ($tz). We must decide which day cell(s) an event
    // occupies AFTER converting its start/end into $tz — otherwise a near-midnight
    // event (e.g. 9pm–midnight) lands on the wrong day, or on two days, for anyone
    // whose tz differs from the site's. (Times are ignored for all-day events.)
    $siteTz = new DateTimeZone(get_setting('timezone', 'UTC'));
    $byDate = [];
    foreach ($events as $ev) {
        if (empty($ev['start_time'])) {
            // All-day event: date-only, timezone-independent. Bucket by raw dates
            // so multi-day all-day spans are preserved as stored.
            $firstDay = $ev['start_date'];
            $lastDay  = $ev['end_date'] ?: $ev['start_date'];
        } else {
            // Timed event: interpret stored wall-clock in site tz, convert to viewer tz.
            $startDt = new DateTime($ev['start_date'] . ' ' . $ev['start_time'], $siteTz);
            $endBase = $ev['end_date'] ?: $ev['start_date'];
            $endTime = !empty($ev['end_time']) ? $ev['end_time'] : $ev['start_time'];
            $endDt   = new DateTime($endBase . ' ' . $endTime, $siteTz);
            // Defensive: a cross-midnight event stored without an end_date parses its
            // end before its start — roll it forward a day (mirrors event_public_time_labels).
            if ($endDt < $startDt) $endDt->modify('+1 day');
            $startDt->setTimezone($tz);
            $endDt->setTimezone($tz);
            $firstDay = $startDt->format('Y-m-d');
            // Midnight-exclusive end: an event ending exactly at 00:00 stops on the
            // prior day (it ends at the very start of the next day, not "on" it).
            $endMoment = (clone $endDt)->modify('-1 second');
            $lastDay = ($endMoment >= $startDt) ? $endMoment->format('Y-m-d') : $firstDay;
            if ($lastDay < $firstDay) $lastDay = $firstDay;
        }
        $cur = new DateTime($firstDay, $tz);
        $end = new DateTime($lastDay, $tz);
        while ($cur <= $end) {
            $k = $cur->format('Y-m-d');
            if ($k >= $rangeStart && $k <= $rangeEnd) {
                $byDate[$k][] = array_merge($ev, ['occurrence_start' => $ev['start_date']]);
            }
            $cur->modify('+1 day');
        }
    }
    return $byDate;
}

// (load_exceptions / get_occurrence_invitees / get_next_occurrence removed —
// recurrence is gone from the schema and UI. The event_exceptions table and
// event_invites.occurrence_date column remain for legacy rows; delete cascades
// still clear them.)


/**
 * Build a SQL fragment that restricts an events query to rows visible to the given viewer.
 *
 * Usage:
 *   $vis = event_visibility_sql('e', $user['id'] ?? null);
 *   $sql = "SELECT ... FROM events e WHERE start_date >= ? AND {$vis['sql']}";
 *   $stmt->execute(array_merge([$start], $vis['params']));
 *
 * Visibility rules:
 *  - Admins see everything.
 *  - Guests (user_id=null) see only 'public' events.
 *  - Logged-in users see: public + events they created + league events for leagues they're in
 *    + events where they are an explicit invitee (matched by username).
 */
/**
 * Is this event cancelled? (cancel_event_keep() sets events.cancelled_at.)
 * A missing event reads as not cancelled; callers check existence themselves.
 */
function event_is_cancelled(PDO $db, int $event_id): bool {
    if ($event_id <= 0) return false;
    try {
        $st = $db->prepare('SELECT cancelled_at FROM events WHERE id = ?');
        $st->execute([$event_id]);
        $v = $st->fetchColumn();
        $st->closeCursor();
        return $v !== false && $v !== null && $v !== '';
    } catch (Exception $e) { return false; }
}

/** The words every refusal on a cancelled event uses. */
const EVENT_CANCELLED_MSG = 'This event was cancelled.';

function event_visibility_sql(string $alias = 'e', ?int $user_id = null): array {
    // Security: $alias is interpolated into SQL. Reject anything that isn't a
    // plain SQL identifier so a future caller can't pass user input through.
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
        throw new InvalidArgumentException('event_visibility_sql: invalid alias');
    }
    if ($user_id !== null) {
        $stmt = get_db()->prepare('SELECT role FROM users WHERE id = ?');
        $stmt->execute([$user_id]);
        if ((db_val($stmt) ?: '') === 'admin') {
            return ['sql' => '1=1', 'params' => []];
        }
    }
    if ($user_id === null) {
        return ['sql' => "{$alias}.visibility = 'public'", 'params' => []];
    }
    $sql = "(
        {$alias}.visibility = 'public'
        OR {$alias}.created_by = ?
        OR ({$alias}.visibility = 'league' AND {$alias}.league_id IN (
               SELECT league_id FROM league_members WHERE user_id = ?
           ))
        OR EXISTS (
               SELECT 1 FROM event_invites ei
               WHERE ei.event_id = {$alias}.id AND ei.user_id = ?
                 AND COALESCE(ei.approval_status, 'approved') <> 'held'
           )
        OR EXISTS (SELECT 1 FROM event_cohosts ec WHERE ec.event_id = {$alias}.id AND ec.user_id = ?)
        OR {$alias}.league_id IN (
               SELECT league_id FROM league_members
               WHERE user_id = ? AND role IN ('owner', 'manager') AND COALESCE(game_notices, 0) = 1
           )
    )";
    // (A guest held for a later wave of invitations has not been invited yet:
    // their row shows them nothing until the wave is sent. A co-host who is
    // not playing has no row and sees the event through event_cohosts, and a
    // league owner or manager on Game notices sees every game of the league,
    // invitees-only ones included: they are told about all of them.)
    return ['sql' => $sql, 'params' => [$user_id, $user_id, $user_id, $user_id, $user_id]];
}

/**
 * Slugs that would collide with (or confusingly imitate) app routes if a league claimed them.
 * Checked at slug-save time and by the db_init() backfill.
 */
const LEAGUE_RESERVED_SLUGS = ['new', 'edit', 'create', 'settings', 'admin', 'api', 'join', 'ics', 'feed', 'browse', 'login', 'register', 'public'];

/**
 * Build a URL slug from a league name: lowercase, ASCII, [a-z0-9-] only, max 60 chars.
 * Returns '' if nothing usable remains (caller must supply a fallback).
 */
function league_slugify(string $name): string {
    $s = strtolower(trim($name));
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    if ($t !== false && $t !== '') $s = strtolower($t);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    $s = trim(preg_replace('/-{2,}/', '-', $s), '-');
    $s = substr($s, 0, 60);
    $s = rtrim($s, '-');
    if ($s !== '' && in_array($s, LEAGUE_RESERVED_SLUGS, true)) $s .= '-league';
    return $s;
}

/**
 * Return leagues the given user is a member of, with their role.
 * Used by the event editor dropdown and UI checks.
 */
function user_leagues(int $user_id): array {
    $stmt = get_db()->prepare(
        'SELECT l.id, l.name, l.description, l.default_visibility, l.approval_mode, l.is_hidden, lm.role
         FROM league_members lm
         JOIN leagues l ON l.id = lm.league_id
         WHERE lm.user_id = ?
         ORDER BY LOWER(l.name)'
    );
    $stmt->execute([$user_id]);
    return $stmt->fetchAll();
}

/**
 * Check a user's role within a single league. Returns 'owner', 'manager', 'member', or null.
 */
/**
 * After a priority invitee declines, check if there's a waitlisted person to promote.
 * Only applies to poker events with sort_order-based priority.
 */
/**
 * An event's capacity and how full it is. capacity = seats x tables for a
 * poker event, max_guests for the rest (0 = no limit); waitlist = the event's
 * waitlist_enabled switch. Two counts, for two different questions:
 *   filled  approved base rows that answered Yes: the seats actually taken.
 *           What the share link, the invite page and the QR card show, and
 *           what decides whether someone joining by link gets a seat. An
 *           invited guest who has not answered holds nothing here (v1.19.4).
 *   held    approved base rows that have not said No: the host's own waiting
 *           list rule. The editor marks guests beyond capacity as waitlisted
 *           by their place in the list, and maybe_promote_waitlisted() moves
 *           one up only when a held seat is given back, so an unanswered
 *           invite keeps its seat there.
 * Which of the two decides a seat is the event's seating (mode):
 *   'list'       list order: `held`. The top of the list holds the seats.
 *   'first_yes'  first to say yes: `filled`. An invitation holds nothing.
 * taken is the count that mode goes by, and open the seats left by it (null
 * when the event has no limit). A guest held for a later wave is not
 * 'approved', so is in neither count.
 */
function event_capacity(PDO $db, int $event_id): array {
    $ev = $db->prepare('SELECT e.id, e.is_poker, e.waitlist_enabled, e.max_guests, e.seat_mode, ps.seats_per_table, ps.num_tables
                        FROM events e
                        LEFT JOIN poker_sessions ps ON ps.event_id = e.id
                        WHERE e.id = ?');
    $ev->execute([$event_id]);
    $row = $ev->fetch();
    $ev->closeCursor();
    $out = ['capacity' => 0, 'filled' => 0, 'held' => 0, 'waitlist' => false, 'found' => (bool)$row,
            'mode' => 'list', 'taken' => 0, 'open' => null];
    if (!$row) return $out;
    $out['waitlist'] = (bool)(int)($row['waitlist_enabled'] ?? 1);
    $out['mode']     = ($row['seat_mode'] ?? 'list') === 'first_yes' ? 'first_yes' : 'list';
    if ((int)$row['is_poker'] === 1) {
        $out['capacity'] = $row['seats_per_table'] ? (int)$row['seats_per_table'] * (int)$row['num_tables'] : 0;
    } else {
        $out['capacity'] = (int)($row['max_guests'] ?? 0);
    }
    $counts = $db->prepare(
        "SELECT SUM(CASE WHEN rsvp = 'yes' THEN 1 ELSE 0 END) AS filled,
                COUNT(*) AS held
         FROM event_invites
         WHERE event_id = ? AND occurrence_date IS NULL
           AND approval_status = 'approved' AND (rsvp IS NULL OR rsvp != 'no')"
    );
    $counts->execute([$event_id]);
    $c = $counts->fetch();
    $counts->closeCursor();
    $out['filled'] = (int)($c['filled'] ?? 0);
    $out['held']   = (int)($c['held'] ?? 0);
    $out['taken']  = $out['mode'] === 'first_yes' ? $out['filled'] : $out['held'];
    $out['open']   = $out['capacity'] > 0 ? max(0, $out['capacity'] - $out['taken']) : null;
    return $out;
}

/**
 * The seats line a guest reads on the invite link, their personal link, the
 * RSVP confirm screen and the QR poster: "6 of 18 seats left" ("spots" off a
 * poker game), or "Full". Takes event_capacity()'s answer and counts
 * `filled`, the number that decides whether a link join gets a seat. Null
 * when the event has no limit, so there is nothing to count down from.
 * 'left' is the number itself.
 */
function event_seats_label(array $cap, bool $is_poker): ?array {
    $capacity = (int)($cap['capacity'] ?? 0);
    if ($capacity <= 0) return null;
    $left = max(0, $capacity - (int)($cap['filled'] ?? 0));
    // 'hint' is a second line for first-to-say-yes seating (empty in list
    // order, where being invited is what holds the seat).
    $firstYes = ($cap['mode'] ?? 'list') === 'first_yes';
    if ($left === 0) {
        return ['text' => 'Full', 'full' => true, 'left' => 0, 'first_yes' => $firstYes,
                'hint' => $firstYes && !empty($cap['waitlist']) ? 'Say yes to go on the waiting list.' : ''];
    }
    return ['text' => $left . ' of ' . $capacity . ($is_poker ? ' seats' : ' spots') . ' left', 'full' => false, 'left' => $left,
            'first_yes' => $firstYes, 'hint' => $firstYes ? ($is_poker ? 'Seats' : 'Spots') . ' go to the first to say yes.' : ''];
}

/**
 * What a visitor to a guest's personal link (event.php?token=, the rsvp.php
 * confirm screen) sees of the guest list. That link works without signing in
 * and can be forwarded, so holding one is not the same as being a guest
 * (v1.44.0; until then it showed every full name to whoever opened it):
 *   'names'  the full list: the visitor is signed in and could open the event
 *            page, which shows them the same names
 *   'short'  short names (public_short_name()): the host made the list public
 *            on the invite link
 *   'count'  a headcount only: the list is hidden, or the visitor is signed
 *            out and the list is not public
 * $ev carries hide_guest_list and guest_list_public; $viewer is current_user().
 */
function guest_list_view_for_link(PDO $db, array $ev, int $event_id, ?array $viewer): string {
    if ((int)($ev['hide_guest_list'] ?? 0) === 1) return 'count';
    if ($viewer && !empty($viewer['id'])) {
        $vis = event_visibility_sql('e', (int)$viewer['id']);
        $st  = $db->prepare("SELECT 1 FROM events e WHERE e.id = ? AND {$vis['sql']}");
        $st->execute(array_merge([$event_id], $vis['params']));
        if (db_val($st)) return 'names';
    }
    return (int)($ev['guest_list_public'] ?? 0) === 1 ? 'short' : 'count';
}

/**
 * Give open seats to the guests at the head of the waiting list, in order,
 * and tell each of them. Seats are open by the event's own rule
 * (event_capacity()['open']). In first-to-say-yes seating the guest already
 * said Yes, so they are seated there and then, and the hosts are told who
 * got the seat. Returns the names that moved up. Runs inside the caller's
 * transaction when there is one.
 */
function maybe_promote_waitlisted(PDO $db, int $event_id): array {
    $cap = event_capacity($db, $event_id);
    if (!$cap['found'] || !$cap['waitlist']) return []; // waitlist disabled for this event
    if ($cap['capacity'] <= 0) return [];
    $openSeats = (int)$cap['open'];
    if ($openSeats <= 0) return []; // no open seats

    // Promote the top N waitlisted invitees. One who has said No is not
    // coming, so a seat is never spent on them (and they are not told
    // "you're in"); in list order such a row can still be waiting.
    $waitlist = $db->prepare(
        "SELECT id, username, email, phone FROM event_invites
         WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'waitlisted'
           AND (rsvp IS NULL OR rsvp <> 'no')
         ORDER BY COALESCE(sort_order, 999999) ASC, id ASC
         LIMIT ?"
    );
    $waitlist->execute([$event_id, $openSeats]);
    $promoted = $waitlist->fetchAll();

    if (empty($promoted)) return [];

    $upd = $db->prepare("UPDATE event_invites SET approval_status = 'approved' WHERE id = ?");
    $has_notifications = function_exists('queue_event_notification');
    if (!$has_notifications) {
        @require_once __DIR__ . '/_notifications.php';
        $has_notifications = function_exists('queue_event_notification');
    }
    $names = [];
    foreach ($promoted as $p) {
        $upd->execute([(int)$p['id']]);
        $names[] = (string)$p['username'];
        if ($has_notifications) {
            queue_event_notification($db, $event_id, $p['username'], 'waitlist_promoted');
            // First to say yes: this guest is now coming, which the hosts
            // would otherwise only find out by opening the list.
            if ($cap['mode'] === 'first_yes' && function_exists('queue_rsvp_reply_notifications')) {
                queue_rsvp_reply_notifications($db, $event_id, null, (string)$p['username'], (string)$p['username'], 'yes', 'seat');
            }
        }
    }

    // Re-compact sort_order so the edit view stays consistent
    recompact_sort_order($db, $event_id);
    return $names;
}

/**
 * Who has been told something about an event: anything sent to them, and
 * anything queued to go out now. A reminder waiting for its hour tells nobody
 * yet (and is removed when its guest is held for a later wave). Returns
 * ['names' => [lowercase name => true], 'ids' => [account id => true]]: a
 * sent marker carries only a name, a queue row both.
 *
 * A guest who has been told cannot be held back for a later wave of
 * invitations: the save and the editor both ask here.
 */
function event_told_guests(PDO $db, int $event_id): array {
    $out = ['names' => [], 'ids' => []];
    $tn = $db->prepare("SELECT user_identifier AS n, NULL AS uid FROM event_notifications_sent WHERE event_id = ?
                        UNION SELECT LOWER(username), user_id FROM pending_notifications
                              WHERE event_id = ? AND notify_type <> 'reminder'");
    $tn->execute([$event_id, $event_id]);
    foreach ($tn->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $out['names'][(string)$t['n']] = true;
        if ($t['uid'] !== null) $out['ids'][(int)$t['uid']] = true;
    }
    return $out;
}

/**
 * The guests on an event's list who can be in a wave that has not gone out:
 * [invite id => lowercase name on the list]. One already held, and one who
 * is on the list but has been reached by nothing: told nothing
 * (event_told_guests()), no answer, did not sign up by themselves, and is
 * neither a co-host nor the account that made the event. Anyone else keeps
 * the invitation they have; it cannot be taken back by moving them.
 *
 * The editor and the API ask here. The save (_event_save.php) applies the
 * same rule to the rows as posted, which can differ from the stored ones (a
 * role changed in the same save, a name that now matches an account).
 */
function event_holdable_invites(PDO $db, int $event_id): array {
    $told = event_told_guests($db, $event_id);
    $cb = $db->prepare('SELECT created_by FROM events WHERE id = ?');
    $cb->execute([$event_id]);
    $creator = (int)db_val($cb);
    $q = $db->prepare("SELECT ei.id, LOWER(ei.username) AS n, ei.user_id, ei.rsvp, ei.event_role, ei.approval_status, ei.join_source,
                              LOWER(COALESCE(u.username, '')) AS acct
                       FROM event_invites ei LEFT JOIN users u ON u.id = ei.user_id
                       WHERE ei.event_id = ? AND ei.occurrence_date IS NULL");
    $q->execute([$event_id]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $st  = (string)(($r['approval_status'] ?? '') !== '' ? $r['approval_status'] : 'approved');
        $uid = $r['user_id'] !== null ? (int)$r['user_id'] : 0;
        $free = in_array($st, ['approved', 'waitlisted'], true)
             && (string)($r['rsvp'] ?? '') === ''
             && (string)($r['event_role'] ?? 'invitee') !== 'manager'
             && empty($r['join_source'])
             && !($uid > 0 && $uid === $creator)
             && !isset($told['names'][$r['n']])
             && !($uid > 0 && isset($told['ids'][$uid]))
             && !($r['acct'] !== '' && isset($told['names'][$r['acct']]));
        if ($st === 'held' || $free) $out[(int)$r['id']] = (string)$r['n'];
    }
    return $out;
}

/**
 * Make an event first to say yes, and put its list in the state that means:
 * everyone on it is invited and a Yes takes the seat, so nobody waits because
 * of where they sit in the list. A guest who said Yes and is waiting stays on
 * the waiting list (unless the waitlist is off), and a seat that is open goes
 * to the head of it. Called inside the caller's transaction. Returns the
 * names seated (maybe_promote_waitlisted() tells them).
 */
function event_seating_apply_first_yes(PDO $db, int $event_id, bool $waitlist_on): array {
    $db->prepare("UPDATE events SET seat_mode = 'first_yes' WHERE id = ?")->execute([$event_id]);
    $db->prepare("UPDATE event_invites SET approval_status = 'approved'
                  WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'waitlisted'
                    AND (rsvp IS NULL OR rsvp <> 'yes')")->execute([$event_id]);
    if (!$waitlist_on) {
        $db->prepare("UPDATE event_invites SET approval_status = 'approved'
                      WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'waitlisted'")->execute([$event_id]);
    }
    recompact_sort_order($db, $event_id);
    return maybe_promote_waitlisted($db, $event_id);
}

/**
 * A guest's place on the waiting list, 1 for the next to be seated, or null
 * when they are not on it. Counted in list order, the order
 * maybe_promote_waitlisted() works through.
 */
function event_seat_place(PDO $db, int $invite_id): ?int {
    $st = $db->prepare(
        "SELECT COUNT(*) FROM event_invites me
         JOIN event_invites w ON w.event_id = me.event_id AND w.occurrence_date IS NULL
                             AND w.approval_status = 'waitlisted'
         WHERE me.id = ? AND me.approval_status = 'waitlisted' AND me.occurrence_date IS NULL
           AND (COALESCE(w.sort_order, 999999) < COALESCE(me.sort_order, 999999)
                OR (COALESCE(w.sort_order, 999999) = COALESCE(me.sort_order, 999999) AND w.id <= me.id))"
    );
    $st->execute([$invite_id]);
    $n = (int)db_val($st);
    return $n > 0 ? $n : null;
}

/**
 * The one place a guest's answer is written. Every path that records an RSVP
 * calls this (the link, the event page, a text, the console, both APIs), so
 * the seat rule cannot be met by one of them and missed by another.
 *
 * $rsvp is 'yes', 'no', 'maybe' or null (answer cleared). $opt:
 *   'host'    => true  a host is answering for the guest. Skips the check that
 *                      the row is open to answer, and in first-to-say-yes
 *                      seating a host's Yes is never put on the waiting list
 *                      and takes a waiting guest off it: that is how a host
 *                      gives a seat by hand.
 *   'approve' => true  also set the row to approved, as the host's RSVP control
 *                      on the event page, the console and a walk-in always have.
 *   'via'     => 'text' | 'whatsapp' | 'link'  how the guest answered, for the
 *                      History page (event_rsvp_log). Left out: on the site.
 *
 * List order: the answer is stored and, on a No, the next guest on the waiting
 * list moves up. Nothing else changes, as before this function existed.
 *
 * First to say yes: a Yes takes a seat while one is open. After the last seat
 * it is kept as a Yes on the waiting list, behind those already waiting; with
 * the waitlist off it is refused and nothing is stored ('full'). A seated
 * guest who stops saying Yes frees the seat for the head of the waiting list.
 * A waiting guest who says No or Maybe leaves the list and is an ordinary
 * invited guest again.
 *
 * Returns ok, changed (the stored answer differs from before), rsvp (stored
 * now), old, seat ('seated' | 'waitlisted' | 'full' | 'none'), place (on the
 * waiting list), promoted (names seated because of this answer), mode,
 * event_id, username. ok is false, with error, when the row is missing
 * ('not_found') or not open to a guest's answer ('not_open': pending, denied,
 * held for a later wave, or waiting in list order).
 *
 * The whole decision is made inside one BEGIN IMMEDIATE (its own unless the
 * caller already holds one), so two answers for the last seat cannot both win.
 */
function event_rsvp_record(PDO $db, int $invite_id, ?string $rsvp, array $opt = []): array {
    $rsvp    = in_array($rsvp, ['yes', 'no', 'maybe'], true) ? $rsvp : null;
    // The guest's note for the hosts (issue 211). Given: it is stored (empty
    // removes it). Not given: the old note goes when the answer changes, since
    // it was written about the old answer. No answer, no note.
    $hasNote = array_key_exists('note', $opt);
    $note    = $hasNote && $rsvp !== null ? rsvp_note_clean((string)($opt['note'] ?? '')) : null;
    $isHost  = !empty($opt['host']);
    $approve = !empty($opt['approve']);
    $out = ['ok' => false, 'error' => '', 'changed' => false, 'rsvp' => null, 'old' => null, 'seat' => 'none',
            'place' => null, 'promoted' => [], 'mode' => 'list', 'event_id' => 0, 'username' => '', 'status' => '',
            'note' => null, 'note_changed' => false];

    // Who answered for the guest, for the History page (a host only).
    $actor = 0;
    if ($isHost && function_exists('current_user')) { $cu = current_user(); $actor = (int)($cu['id'] ?? 0); }
    $via = in_array($opt['via'] ?? '', ['text', 'whatsapp', 'link'], true) ? (string)$opt['via'] : null;

    $own = !$db->inTransaction();
    if ($own) $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare('SELECT id, event_id, username, rsvp, approval_status, occurrence_date, rsvp_note FROM event_invites WHERE id = ?');
        $st->execute([$invite_id]);
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!$inv) {
            if ($own) $db->rollBack();
            $out['error'] = 'not_found';
            return $out;
        }
        $eid    = (int)$inv['event_id'];
        $old    = ($inv['rsvp'] ?? '') !== '' ? (string)$inv['rsvp'] : null;
        $status = (string)(($inv['approval_status'] ?? '') !== '' ? $inv['approval_status'] : 'approved');
        $base   = $inv['occurrence_date'] === null;
        // A row for one date of an old repeating event has no seats to count.
        $cap    = $base ? event_capacity($db, $eid) : ['capacity' => 0, 'filled' => 0, 'waitlist' => false, 'mode' => 'list'];
        $firstYes = $base && $cap['mode'] === 'first_yes';

        $out['event_id'] = $eid;
        $out['username'] = (string)$inv['username'];
        $out['old']      = $old;
        $out['rsvp']     = $old;
        $out['mode']     = $firstYes ? 'first_yes' : 'list';
        $out['status']   = $status;

        if (!$isHost && $status !== 'approved' && !($firstYes && $status === 'waitlisted')) {
            if ($own) $db->rollBack();
            $out['error'] = 'not_open';
            return $out;
        }

        $newStatus = $approve ? 'approved' : $status;
        $sort      = null;
        if ($firstYes) {
            if ($rsvp === 'yes') {
                if ($isHost) {
                    // A seat by the host's hand: a waiting guest is seated. A
                    // pending, denied or held row is only opened by 'approve'.
                    if ($status === 'waitlisted') $newStatus = 'approved';
                } elseif ($status === 'approved' && $old !== 'yes'
                          && $cap['capacity'] > 0 && $cap['filled'] >= $cap['capacity']) {
                    if (!$cap['waitlist']) {                      // full, and nowhere to wait
                        if ($own) $db->rollBack();
                        $out['ok']   = true;
                        $out['seat'] = 'full';
                        return $out;
                    }
                    $newStatus = 'waitlisted';
                    $mx = $db->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM event_invites WHERE event_id = ? AND occurrence_date IS NULL');
                    $mx->execute([$eid]);
                    $sort = (int)db_val($mx);
                }
                // Already seated, or already waiting: nothing moves.
            } elseif ($status === 'waitlisted') {
                $newStatus = 'approved';                          // leaves the waiting list
            }
        }

        $changed = $rsvp !== $old;
        $set  = ['rsvp = ?', 'approval_status = ?'];
        $args = [$rsvp, $newStatus];
        if ($changed)        { $set[] = 'responded_at = ' . ($rsvp === null ? 'NULL' : "datetime('now')"); }
        if ($sort !== null)  { $set[] = 'sort_order = ?'; $args[] = $sort; }
        $oldNote = ($inv['rsvp_note'] ?? '') !== '' ? (string)$inv['rsvp_note'] : null;
        $newNote = $hasNote ? $note : ($changed ? null : $oldNote);
        if ($newNote !== $oldNote) { $set[] = 'rsvp_note = ?'; $args[] = $newNote; }
        $out['note']         = $newNote;
        $out['note_changed'] = $newNote !== $oldNote && $newNote !== null;   // something new for the hosts to read
        $args[] = $invite_id;
        $db->prepare('UPDATE event_invites SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($args);
        // The History page's record of it: a changed answer, or new words on the same one.
        if ($base && ($changed || $out['note_changed'])) {
            $db->prepare('INSERT INTO event_rsvp_log (event_id, username, old_rsvp, new_rsvp, note, by_host, actor_id, via) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
               ->execute([$eid, (string)$inv['username'], $old, $rsvp, $newNote, $isHost ? 1 : 0, $actor ?: null, $via]);
        }

        // Did this answer give a seat back?
        $freed = $firstYes
               ? ($status === 'approved' && $old === 'yes' && $rsvp !== 'yes')
               : ($base && $rsvp === 'no');
        if ($freed) $out['promoted'] = maybe_promote_waitlisted($db, $eid);
        if ($newStatus === 'waitlisted' && $status !== 'waitlisted') recompact_sort_order($db, $eid);

        $out['ok']      = true;
        $out['changed'] = $changed;
        $out['rsvp']    = $rsvp;
        $out['status']  = $newStatus;
        if ($rsvp === 'yes') {
            $out['seat'] = $newStatus === 'waitlisted' ? 'waitlisted' : 'seated';
            if ($out['seat'] === 'waitlisted') $out['place'] = event_seat_place($db, $invite_id);
        }
        if ($own) $db->commit();
        return $out;
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * A host gives a guest a seat by hand, whatever the seat count says: the row
 * is approved and marked Yes. A guest who was waiting is told a seat opened
 * up, as when the waiting list moves by itself. Returns event_rsvp_record()'s
 * answer plus was_waiting.
 */
function event_give_seat(PDO $db, int $invite_id): array {
    $st = $db->prepare('SELECT event_id, username, approval_status FROM event_invites WHERE id = ? AND occurrence_date IS NULL');
    $st->execute([$invite_id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!$row) return ['ok' => false, 'error' => 'not_found', 'was_waiting' => false];
    // Held for a later wave: they have not been told there is an event, so a
    // seat would be given to somebody who does not know to come. The host
    // sends their wave, or moves them up, first.
    if (($row['approval_status'] ?? '') === 'held') return ['ok' => false, 'error' => 'held', 'was_waiting' => false];
    $waiting = ($row['approval_status'] ?? '') === 'waitlisted';
    $res = event_rsvp_record($db, $invite_id, 'yes', ['host' => true, 'approve' => true]);
    if ($res['ok'] && $waiting) {
        require_once __DIR__ . '/_notifications.php';
        queue_event_notification($db, (int)$row['event_id'], (string)$row['username'], 'waitlist_promoted');
    }
    return $res + ['was_waiting' => $waiting];
}

/** The id of a guest's own row on an event (not a row for one date of an old
 *  repeating event), found by the name on the list. Null when there is none. */
function event_invite_id_by_name(PDO $db, int $event_id, string $name): ?int {
    $st = $db->prepare('SELECT id FROM event_invites WHERE event_id = ? AND LOWER(username) = LOWER(?) AND occurrence_date IS NULL ORDER BY id LIMIT 1');
    $st->execute([$event_id, $name]);
    $id = db_val($st);
    return $id ? (int)$id : null;
}

/**
 * A guest left the list or lost their place by something other than an answer
 * (removed, denied, took themselves off). The seat they held goes to the head
 * of the waiting list at once, who is told "a seat opened up"; in first to
 * say yes the hosts are told too. Both seatings: in list order the removed
 * guest held a seat by their place on the list, just as one who says No does
 * (until v1.54.3 list order moved nobody up here, and a host who removed two
 * guests who never answered saw two Yes guests stay on the waiting list until
 * the next save of the editor). Returns the names seated.
 */
function event_seat_freed(PDO $db, int $event_id): array {
    if ($event_id <= 0) return [];
    return maybe_promote_waitlisted($db, $event_id);
}

/**
 * Tell the guests an editor save seated off the waiting list. In list order
 * the save puts everyone back by their place on the list, so a host who
 * removes a guest there, or drags a waiting guest up, seats someone without
 * maybe_promote_waitlisted() (which tells them itself). $wasWaiting is the
 * lowercase names that were waiting before the save; $alreadyTold the names
 * maybe_promote_waitlisted() seated during it. Only a guest who knows of the
 * event is told: they answered (not No) or were sent something. A guest
 * below the cut who was never invited gets the plain invitation instead.
 * Returns the names told.
 */
function event_tell_seated_by_save(PDO $db, int $event_id, array $wasWaiting, array $alreadyTold = []): array {
    if (!$wasWaiting) return [];
    $mode = $db->prepare('SELECT seat_mode FROM events WHERE id = ?');
    $mode->execute([$event_id]);
    // First to say yes: a seat there is taken only by a Yes, and every such
    // move goes through maybe_promote_waitlisted(). A row the save turns from
    // waiting to approved is an invited guest, not a seated one.
    if ((string)db_val($mode) === 'first_yes') return [];
    $skip = [];
    foreach ($alreadyTold as $n) $skip[strtolower((string)$n)] = true;
    $q = $db->prepare("SELECT username, user_id, rsvp FROM event_invites
                       WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'approved'
                         AND (rsvp IS NULL OR rsvp <> 'no')");
    $q->execute([$event_id]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $told = null;
    if (!function_exists('queue_event_notification')) @require_once __DIR__ . '/_notifications.php';
    $out = [];
    foreach ($rows as $r) {
        $n = strtolower((string)$r['username']);
        if (!isset($wasWaiting[$n]) || isset($skip[$n])) continue;
        if ((string)($r['rsvp'] ?? '') === '') {
            $told ??= event_told_guests($db, $event_id);
            $uid = $r['user_id'] !== null ? (int)$r['user_id'] : 0;
            if (!isset($told['names'][$n]) && !($uid > 0 && isset($told['ids'][$uid]))) continue;
        }
        if (function_exists('queue_event_notification')) queue_event_notification($db, $event_id, (string)$r['username'], 'waitlist_promoted');
        $out[] = (string)$r['username'];
    }
    return $out;
}

/** A guest's note as stored: one line, no control characters, 200 characters at most; null when empty. */
function rsvp_note_clean(?string $note): ?string {
    $note = trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$note)));
    if ($note === '') return null;
    return mb_substr($note, 0, 200);
}

/**
 * An answer by text that carries a reason: "No, working late", "1 yes
 * bringing chips", "RSVP maybe depends on work". Returns [command, note]: the
 * part the text commands already understand ("no", "1 yes", "rsvp maybe") and
 * the rest in the guest's own capitals, or null when the text is not that.
 * Only the whole words yes / no / maybe / going / not going start one (a lone
 * y, n or m with words after it is a sentence), and a bare "no problem" or
 * "yes please" style phrase is left as the message it is.
 */
function rsvp_text_with_note(string $body): ?array {
    $body = trim($body);
    if (!preg_match('/^((?:(?:\d+|all|rsvp)\s+)?(?:not\s+going|going|yes|no|maybe))\s*[\s,.;:!\-]\s*(\S.*)$/isu', $body, $m)) return null;
    $cmd  = strtolower((string)preg_replace('/\s+/', ' ', $m[1]));
    $note = rsvp_note_clean(ltrim($m[2], " ,.;:!-"));
    if ($note === null) return null;
    if (!preg_match('/^(\d+|all|rsvp)\s/', $cmd)
        && preg_match('/^(problem|prob|probs|worries|worry|idea|clue|rush|doubt|way|biggie|big deal|sweat|kidding|joke|thanks?\b.*for|thank you for|please|sir|ma\'?am|one|more|longer)\b/i', $note)) return null;
    return [$cmd, $note];
}

/**
 * Record an answer that arrived as a text (SMS or WhatsApp) and word the
 * reply. $inv carries invite_id, event_id, title, start_date. $user_id is the
 * sender's account for the activity log (null when the sender was matched by
 * the phone number typed on the invite and has no account). $from is the
 * sending number, $channel 'SMS' or 'WhatsApp'.
 *
 * Returns ok (the answer was stored), reply (the line to send back), note
 * (only when the answer did not simply take effect: the waiting list, or
 * full; used when several events are answered at once) and res
 * (event_rsvp_record()'s answer). The hosts are told when the answer changed.
 */
function event_rsvp_by_text(PDO $db, array $inv, string $rsvp, ?int $user_id, string $username, string $from, string $channel, ?string $note = null): array {
    $title = (string)($inv['title'] ?? '');
    $when  = (string)($inv['start_date'] ?? '');
    $note  = rsvp_note_clean($note);
    $res   = event_rsvp_record($db, (int)$inv['invite_id'], $rsvp, ($note !== null ? ['note' => $note] : []) + ['via' => $channel === 'whatsapp' ? 'whatsapp' : 'text']);
    if (!$res['ok']) {
        return ['ok' => false, 'reply' => "That event is not open for your RSVP right now.", 'note' => '', 'res' => $res];
    }
    if ($res['seat'] === 'full') {
        $line = 'Sorry, "' . $title . '" on ' . $when . ' is full.';
        return ['ok' => false, 'reply' => $line, 'note' => '"' . $title . '" is full.', 'res' => $res];
    }
    if ($user_id !== null) {
        db_append('INSERT INTO activity_log (user_id, action, ip) VALUES (?, ?, ?)',
                  [$user_id, "$channel RSVP $rsvp for event id: " . (int)$inv['event_id'], $from]);
    }
    if ($res['changed'] || $res['note_changed']) {
        require_once __DIR__ . '/_notifications.php';
        queue_rsvp_reply_notifications($db, (int)$inv['event_id'], null, $username, $username, $rsvp,
            $res['seat'] === 'waitlisted' ? 'waitlist' : null, ['place' => $res['place'], 'note' => $res['note']]);
    }
    $seat  = event_seat_sentence($res);
    $reply = 'Got it! Your RSVP for "' . $title . '" on ' . $when . ' is now: ' . ucfirst($rsvp) . '.'
           . ($seat !== '' ? ' ' . $seat : '')
           . ($note !== null ? ' Your note was passed to the host.' : '');
    $note  = $res['seat'] === 'waitlisted'
           ? '"' . $title . '" is full, so you are on the waiting list' . ($res['place'] ? ' (number ' . (int)$res['place'] . ')' : '') . '.'
           : '';
    return ['ok' => true, 'reply' => $reply, 'note' => $note, 'res' => $res];
}

/**
 * One sentence telling a guest where their answer left them, for a page, a
 * text reply or an email: the waiting list and their place on it, a refusal
 * because it is full, or (first to say yes only) that they have a seat. Empty
 * when there is nothing to add, which is every answer in list order.
 */
function event_seat_sentence(array $res): string {
    $seat = (string)($res['seat'] ?? '');
    if ($seat === 'waitlisted') {
        $n = (int)($res['place'] ?? 0);
        return "It's full, so you're on the waiting list" . ($n > 0 ? ' (number ' . $n . ')' : '') . ". We'll tell you if a seat opens up.";
    }
    if ($seat === 'full') return "Sorry, it's full.";
    if ($seat === 'seated' && ($res['mode'] ?? '') === 'first_yes') return 'You have a seat.';
    return '';
}

/**
 * Re-number sort_order for all invites on an event so that:
 *   1. Approved non-declined come first (by their current sort_order)
 *   2. Waitlisted come next
 *   3. Guests held for a later wave, wave by wave
 *   4. Declined (rsvp='no') come last
 * This keeps the edit view's divider line and declined section consistent
 * after promotions or RSVP changes.
 */
function recompact_sort_order(PDO $db, int $event_id): void {
    $rows = $db->prepare(
        "SELECT id FROM event_invites
         WHERE event_id = ? AND occurrence_date IS NULL
         ORDER BY
            CASE WHEN rsvp = 'no' THEN 3
                 WHEN approval_status = 'held' THEN 2
                 WHEN approval_status = 'waitlisted' THEN 1
                 ELSE 0 END,
            CASE WHEN approval_status = 'held' THEN invite_wave ELSE 0 END,
            COALESCE(sort_order, 999999), id"
    );
    $rows->execute([$event_id]);
    $upd = $db->prepare('UPDATE event_invites SET sort_order = ? WHERE id = ?');
    $i = 0;
    foreach ($rows->fetchAll() as $r) {
        $i++;
        $upd->execute([$i, (int)$r['id']]);
    }
}

/**
 * Fire-and-forget: kick off the notification-queue drain in a background process.
 * Returns immediately — the PHP web response isn't blocked by SMTP/SMS API calls.
 * Safe to call even if shell_exec is disabled (silent no-op); the 5-min cron is the safety net.
 */
function drain_queue_async(): void {
    if (!function_exists('shell_exec')) return;
    $token = get_setting('cron_token', '');
    if ($token === '') return;
    $php    = PHP_BINARY ?: '/usr/local/bin/php';
    $script = __DIR__ . '/cron_drain.php';
    // The token travels in the environment, not on the command line: a
    // process's arguments are readable by every user on the host through
    // /proc, its environment only by its own user. The trailing '&'
    // backgrounds the process; stdout/stderr redirected so PHP doesn't wait.
    @shell_exec(sprintf('CRON_TOKEN=%s %s %s > /dev/null 2>&1 &',
        escapeshellarg($token),
        escapeshellarg($php),
        escapeshellarg($script)
    ));
}

/**
 * Add a person to a user's personal contacts if not already present.
 * Called when a user invites someone to an event — organic contact list growth.
 */
function auto_add_contact(PDO $db, int $owner_user_id, string $name, string $email, string $phone): void {
    $name  = trim($name);
    $email = strtolower(trim($email));
    // Normalize the phone to E.164 so dedup and storage use one canonical form;
    // without this, "555-1234" and "(555) 1234" were treated as different people.
    $phone = trim($phone) !== '' ? normalize_phone(trim($phone)) : '';
    if ($name === '') return;
    if ($email === '' && $phone === '') return;
    // Skip if a contact already exists by email...
    if ($email !== '') {
        $chk = $db->prepare('SELECT 1 FROM user_contacts WHERE owner_user_id = ? AND LOWER(contact_email) = ? LIMIT 1');
        $chk->execute([$owner_user_id, $email]);
        if (db_val($chk)) return;
    }
    // ...or by phone. Phone-only contacts had NO dedup check before, so inviting
    // the same phone-only person to multiple events created a new row every time.
    if ($phone !== '') {
        $chk = $db->prepare('SELECT 1 FROM user_contacts WHERE owner_user_id = ? AND contact_phone = ? LIMIT 1');
        $chk->execute([$owner_user_id, $phone]);
        if (db_val($chk)) return;
    }
    // Resolve linked_user_id
    $linked = null;
    if ($email !== '') {
        $u = $db->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1');
        $u->execute([$email]);
        $linked = $u->fetchColumn() ?: null;
        $u->closeCursor();
    }
    if (!$linked && $phone !== '') {
        $u = $db->prepare('SELECT id FROM users WHERE phone = ? LIMIT 1');
        $u->execute([$phone]);
        $linked = $u->fetchColumn() ?: null;
        $u->closeCursor();
    }
    if (!$linked) {
        // Try by username (when inviting an existing user by their name)
        $u = $db->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1');
        $u->execute([$name]);
        $linked = $u->fetchColumn() ?: null;
        $u->closeCursor();
    }
    try {
        $db->prepare('INSERT INTO user_contacts (owner_user_id, linked_user_id, contact_name, contact_email, contact_phone) VALUES (?, ?, ?, ?, ?)')
           ->execute([$owner_user_id, $linked ?: null, $name, $email ?: null, $phone ?: null]);
    } catch (Exception $e) { /* duplicate or other constraint — fine */ }
}

function auto_add_to_league(PDO $db, int $event_id, int $user_id): void {
    if ($user_id <= 0) return;
    $ev = $db->prepare('SELECT league_id FROM events WHERE id = ?');
    $ev->execute([$event_id]);
    $lid = $ev->fetchColumn();
    $ev->closeCursor();   // finished before the insert (see db_append())
    if (!$lid) return;
    $ins = $db->prepare(
        "INSERT OR IGNORE INTO league_members (league_id, user_id, role, joined_at)
         VALUES (?, ?, 'member', CURRENT_TIMESTAMP)"
    );
    $ins->execute([(int)$lid, $user_id]);
    if ($ins->rowCount() > 0) league_tell_joined($db, (int)$lid, $user_id, 'event');
    league_fold_pending($db, $user_id, (int)$lid);   // an invitation or contact row for them (v1.53.1)
}

/**
 * On a league event, an APPROVED invite that has an account leads to league
 * membership; a pending or denied one does not. Called wherever an invite
 * becomes approved (the host approving a walk-in or self sign-up, the
 * console's buy-in and roster actions, the requires-approval switch turned
 * off), for one roster name or, with null, every approved row of the event.
 *
 * Who put the guest on the list decides how (v1.35.0). A guest who asked to
 * be there (join_source set: share link, walk-up QR, self sign-up) joins the
 * league. A guest the HOST added gets a league invitation they accept: nobody
 * becomes a member by someone else's act, because membership shows the
 * league's owner and managers the account's email and phone.
 */
function league_enrol_if_approved(PDO $db, int $event_id, ?string $username = null): void {
    if ($event_id <= 0) return;
    $ev = $db->prepare('SELECT league_id, created_by FROM events WHERE id = ?');
    $ev->execute([$event_id]);
    $e = $ev->fetch();
    $ev->closeCursor();   // finished before the writes below (see db_append())
    if (!$e || (int)$e['league_id'] <= 0) return;
    $sql  = "SELECT user_id, MAX(CASE WHEN COALESCE(join_source, '') <> '' THEN 1 ELSE 0 END) AS self_joined
             FROM event_invites
             WHERE event_id = ? AND occurrence_date IS NULL AND approval_status = 'approved' AND user_id IS NOT NULL";
    $args = [$event_id];
    if ($username !== null) { $sql .= ' AND LOWER(username) = LOWER(?)'; $args[] = $username; }
    $q = $db->prepare($sql . ' GROUP BY user_id');
    $q->execute($args);
    foreach ($q->fetchAll() as $r) {
        if ((int)$r['self_joined'] === 1) auto_add_to_league($db, $event_id, (int)$r['user_id']);
        else league_invite_account_quiet($db, (int)$e['league_id'], (int)$r['user_id'], '', '', (int)$e['created_by']);
    }
}

/**
 * league_invite_account() for a caller that invites as a SIDE EFFECT of
 * something else (approving a guest, buying a player in, saving an event).
 * A database too busy to take the invitation must not interrupt that: the
 * invitation is skipped, as it always was there, and noted in the error log.
 * The paths where a host adds someone to a league call the plain one and
 * report the real cause.
 */
function league_invite_account_quiet(PDO $db, int $league_id, int $user_id, string $typed_email, string $typed_phone, int $invited_by, bool $notify = true): string {
    try {
        return league_invite_account($db, $league_id, $user_id, $typed_email, $typed_phone, $invited_by, $notify);
    } catch (PDOException $e) {
        if (!db_is_lock_error($e)) throw $e;
        error_log("GameNight: a league invitation was skipped (league id=$league_id, user id=$user_id): database is locked");
        return 'already';
    }
}

/**
 * Invite a registered account to a league. Nobody becomes a member by someone
 * else's act: the account gets a pending row addressed to it (invited_user_id)
 * and a notice with the accept link, and joins when it opens that link signed
 * in (league_invite.php). The row keeps only what the inviter typed, so the
 * Members tab and the export never learn the account's other details (typing
 * someone's email used to make them a member and reveal their phone).
 * Returns 'already' (a member, or already invited) or 'invited'.
 */
function league_invite_account(PDO $db, int $league_id, int $user_id, string $typed_email, string $typed_phone, int $invited_by, bool $notify = true): string {
    if ($league_id <= 0 || $user_id <= 0) return 'already';
    $m = $db->prepare('SELECT 1 FROM league_members WHERE league_id = ? AND (user_id = ? OR (user_id IS NULL AND invited_user_id = ?)) LIMIT 1');
    $m->execute([$league_id, $user_id, $user_id]);
    if (db_val($m)) return 'already';
    $u = $db->prepare('SELECT username, email, phone, preferred_contact FROM users WHERE id = ?');
    $u->execute([$user_id]);
    $acct = $u->fetch();
    // Both reads are finished before the insert and the send below: a read
    // left open makes this connection's next write fail at once if anyone
    // else has saved in the meantime (see db_append()).
    $u->closeCursor();
    if (!$acct) return 'already';
    $typed_email = strtolower(trim($typed_email));
    $typed_phone = $typed_phone !== '' ? normalize_phone(trim($typed_phone)) : '';
    $token = bin2hex(random_bytes(16));
    try {
        $db->prepare("INSERT INTO league_members
                        (league_id, user_id, role, contact_name, contact_email, contact_phone, invited_by, invited_at, invite_token, invited_user_id)
                      VALUES (?, NULL, 'member', ?, ?, ?, ?, CURRENT_TIMESTAMP, ?, ?)")
           ->execute([$league_id, (string)$acct['username'], $typed_email ?: null, $typed_phone ?: null, $invited_by, $token, $user_id]);
    } catch (PDOException $e) {
        // A pending row for that email exists already. Only that: this used to
        // answer "already" for ANY failure, so a write refused for another
        // reason was reported to the host as "already in this league".
        if ((string)$e->getCode() !== '23000') throw $e;
        return 'already';
    }
    if ($notify && function_exists('send_notification')) {
        $ln = $db->prepare('SELECT name FROM leagues WHERE id = ?');
        $ln->execute([$league_id]);
        $lname = (string)($ln->fetchColumn() ?: 'a league');
        $ln->closeCursor();
        $url = get_site_url() . '/league_invite.php?token=' . $token;
        if (get_setting('url_shortener_enabled') === '1' && function_exists('shorten_url')) { $url = shorten_url($url); }
        send_notification(
            (string)$acct['username'], (string)($acct['email'] ?? ''), (string)($acct['phone'] ?? ''),
            (string)($acct['preferred_contact'] ?? 'email'),
            'Invitation to join ' . $lname,
            'You are invited to join the league "' . $lname . '". Accept: ' . $url,
            '<p>You are invited to join the league <strong>' . htmlspecialchars($lname) . '</strong>.</p>'
            . '<p><a href="' . htmlspecialchars($url) . '" style="background:#2563eb;color:#fff;padding:.5rem 1rem;border-radius:6px;text-decoration:none;font-weight:600">Accept the invitation</a></p>'
            . '<p style="color:#64748b;font-size:.875rem">Nothing happens unless you accept.</p>'
        );
    }
    db_log_activity($invited_by, "invited user #$user_id to league id=$league_id");
    return 'invited';
}

/**
 * Fold a pending league row (user_id NULL: a contact the host added, or an
 * invitation to an account) into a member who has joined (v1.53.1, issue 153).
 * The pending row goes; the name the host typed becomes the member's known-as
 * name if they have none and it is not just their screen name; the row's
 * group places move to the member. Nobody is told. Returns false when the
 * two rows are not a pending row and a joined member of the same league.
 */
function league_fold_pending_into(PDO $db, int $pending_id, int $member_id): bool {
    $p = $db->prepare('SELECT id, league_id, contact_name, known_as FROM league_members WHERE id = ? AND user_id IS NULL');
    $p->execute([$pending_id]);
    $pend = db_one($p);
    $m = $db->prepare('SELECT lm.id, lm.league_id, u.username FROM league_members lm JOIN users u ON u.id = lm.user_id WHERE lm.id = ?');
    $m->execute([$member_id]);
    $mem = db_one($m);
    if (!$pend || !$mem || (int)$pend['league_id'] !== (int)$mem['league_id']) return false;
    $own = !$db->inTransaction();
    if ($own) $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("UPDATE league_members
                         SET known_as = COALESCE(known_as, CASE WHEN LOWER(TRIM(COALESCE(?, ''))) IN ('', LOWER(?)) THEN NULL ELSE TRIM(?) END)
                       WHERE id = ?")
           // The pending row's own known-as name, if the league gave it one, else the typed name.
           ->execute([$_pk = (string)(($pend['known_as'] ?? '') !== '' ? $pend['known_as'] : ($pend['contact_name'] ?? '')), (string)$mem['username'], $_pk, $member_id]);
        // A group the member is already in keeps its one row (OR IGNORE).
        $db->prepare('UPDATE OR IGNORE people_group_members SET league_member_id = ? WHERE league_member_id = ?')->execute([$member_id, $pending_id]);
        $db->prepare('DELETE FROM people_group_members WHERE league_member_id = ?')->execute([$pending_id]);
        $db->prepare('DELETE FROM league_post_sends WHERE league_member_id = ?')->execute([$pending_id]);
        $db->prepare('DELETE FROM league_members WHERE id = ? AND user_id IS NULL')->execute([$pending_id]);
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return true;
}

/**
 * Give a pending league row to an account: it becomes their membership, or,
 * when they are already a member of that league (they joined by the league's
 * link first), it is folded into that membership. The second case used to be
 * refused by the one-row-per-account index, silently in the sign-up claim and
 * as an error page on the invitation link, and left the person listed twice.
 * Returns 'linked', 'folded' or 'gone'.
 */
function league_link_pending(PDO $db, int $pending_id, int $user_id): string {
    $p = $db->prepare('SELECT league_id, invited_by, contact_name FROM league_members WHERE id = ? AND user_id IS NULL');
    $p->execute([$pending_id]);
    $prow = db_one($p);
    $lid = (int)($prow['league_id'] ?? 0);
    if ($lid <= 0 || $user_id <= 0) return 'gone';
    $m = $db->prepare('SELECT id FROM league_members WHERE league_id = ? AND user_id = ?');
    $m->execute([$lid, $user_id]);
    $mid = (int)db_val($m);
    if ($mid > 0) return league_fold_pending_into($db, $pending_id, $mid) ? 'folded' : 'gone';
    $un = $db->prepare('SELECT username FROM users WHERE id = ?');
    $un->execute([$user_id]);
    $username = (string)db_val($un);
    // The typed name becomes the league's known-as name for the member,
    // unless it is just the screen name.
    $db->prepare("UPDATE league_members
                     SET user_id = ?,
                         known_as = COALESCE(known_as, CASE WHEN LOWER(COALESCE(contact_name, '')) IN ('', LOWER(?)) THEN NULL ELSE contact_name END),
                         contact_name = NULL, contact_email = NULL, contact_phone = NULL, invite_token = NULL, invited_user_id = NULL, joined_at = CURRENT_TIMESTAMP
                   WHERE id = ? AND user_id IS NULL")
       ->execute([$user_id, $username, $pending_id]);
    db_log_activity($user_id, "joined league id=$lid (was added as a contact, member id=$pending_id)");
    league_tell_joined($db, $lid, $user_id, 'added', (int)($prow['invited_by'] ?? 0), (string)($prow['contact_name'] ?? ''));
    return 'linked';
}

/**
 * Tell a league's owner, and whoever added the person if that was someone
 * else still running the league, that someone has joined (v1.53.4, issue 164).
 * $how: added (signed up or verified as a contact the league added), link
 * (the league's invite link), button (Join on the league's page), event
 * (joined one of its events). The notice goes out after the request has
 * finished (a shutdown function), never from inside a save, and once per
 * league and person however many rows were linked. Off when the league's
 * notify_joins is 0. Bell and push always; email or text by preference.
 */
function league_tell_joined(PDO $db, int $league_id, int $user_id, string $how, int $invited_by = 0, string $typed_name = ''): void {
    if ($league_id <= 0 || $user_id <= 0) return;
    static $queued = null;
    $key = $league_id . ':' . $user_id;
    if ($queued === null) {
        $queued = [];
        register_shutdown_function(function () use (&$queued) {
            foreach ($queued as $q) {
                try { league_tell_joined_now(get_db(), ...$q); }
                catch (Throwable $e) { error_log('league_tell_joined: league ' . $q[0] . ', user ' . $q[1] . ': ' . $e->getMessage()); }
            }
            $queued = [];
        });
    }
    if (!isset($queued[$key])) $queued[$key] = [$league_id, $user_id, $how, $invited_by, $typed_name];
}

/**
 * May this account hand out the league's invitation (issues 150 and 181)?
 * The owner and managers always; a member when the owner has switched on
 * "Members can invite people". $league needs members_can_invite.
 */
function league_can_invite(array $league, ?string $role): bool {
    if ($role === 'owner' || $role === 'manager') return true;
    return $role === 'member' && (int)($league['members_can_invite'] ?? 0) === 1;
}

/** This member's own invite code for the league, made on first use; null when they are not a member. */
function league_ref_code(PDO $db, int $league_id, int $user_id): ?string {
    $st = $db->prepare('SELECT id, ref_code FROM league_members WHERE league_id = ? AND user_id = ?');
    $st->execute([$league_id, $user_id]);
    $row = db_one($st);
    if (!$row) return null;
    if (!empty($row['ref_code'])) return (string)$row['ref_code'];
    for ($i = 0; $i < 5; $i++) {
        $code = substr(bin2hex(random_bytes(8)), 0, 12);
        try {
            $u = $db->prepare('UPDATE league_members SET ref_code = ? WHERE id = ? AND ref_code IS NULL');
            $u->execute([$code, (int)$row['id']]);
            if ($u->rowCount() === 1) return $code;
            // Another request made one first.
            $again = $db->prepare('SELECT ref_code FROM league_members WHERE id = ?');
            $again->execute([(int)$row['id']]);
            $got = db_val($again);
            if ($got) return (string)$got;
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') throw $e;   // a clash with another code: try again
        }
    }
    return null;
}

/** The full link a member's invite code opens. */
function league_ref_url(string $code): string {
    return get_site_url() . '/join_league.php?ref=' . rawurlencode($code);
}

/**
 * The league and the person behind a member's invite code, or null when the
 * code is unknown or no longer works: they left, or they are a member and the
 * owner has switched "Members can invite people" off.
 * Returns ['league' => row, 'referrer_id' => int, 'referrer' => name].
 */
function league_ref_lookup(PDO $db, string $code): ?array {
    if ($code === '' || !preg_match('/^[a-f0-9]{6,32}$/', $code)) return null;
    $st = $db->prepare('SELECT lm.league_id, lm.user_id, lm.role, COALESCE(NULLIF(lm.known_as, \'\'), u.username) AS name
                          FROM league_members lm JOIN users u ON u.id = lm.user_id
                         WHERE lm.ref_code = ? AND lm.user_id IS NOT NULL');
    $st->execute([$code]);
    $m = db_one($st);
    if (!$m) return null;
    $l = $db->prepare('SELECT * FROM leagues WHERE id = ?');
    $l->execute([(int)$m['league_id']]);
    $league = db_one($l);
    if (!$league || !league_can_invite($league, (string)$m['role'])) return null;
    return ['league' => $league, 'referrer_id' => (int)$m['user_id'], 'referrer' => (string)$m['name']];
}

/** The send itself; league_tell_joined() queues it. Returns who was told. */
function league_tell_joined_now(PDO $db, int $league_id, int $user_id, string $how, int $invited_by = 0, string $typed_name = ''): array {
    $l = $db->prepare('SELECT name, owner_id, COALESCE(notify_joins, 1) AS notify_joins FROM leagues WHERE id = ?');
    $l->execute([$league_id]);
    $league = db_one($l);
    if (!$league || (int)$league['notify_joins'] !== 1) return [];
    $u = $db->prepare('SELECT u.username, lm.known_as FROM users u JOIN league_members lm ON lm.user_id = u.id AND lm.league_id = ? WHERE u.id = ?');
    $u->execute([$league_id, $user_id]);
    $who = db_one($u);
    if (!$who) return [];   // gone again before the notice went out
    // 'ref': joined with a member's own invite link ($invited_by is that
    // member), who is told too, whatever their role. 'ref_approved': their
    // join request from that link was approved; only the member who invited
    // them is told (whoever approved it already knows).
    $isRef = $how === 'ref' || $how === 'ref_approved';
    $to = $how === 'ref_approved' ? [] : [(int)$league['owner_id']];
    if ($invited_by > 0 && $invited_by !== (int)$league['owner_id']) {
        $r = $db->prepare('SELECT 1 FROM league_members WHERE league_id = ? AND user_id = ?' . ($isRef ? '' : " AND role IN ('owner', 'manager')"));
        $r->execute([$league_id, $invited_by]);
        if (db_val($r)) $to[] = $invited_by;
    } elseif ($how === 'ref_approved' && $invited_by > 0) {
        $to[] = $invited_by;
    }
    $to = array_values(array_unique(array_filter($to, fn($id) => $id > 0 && $id !== $user_id)));
    if (!$to) return [];
    require_once __DIR__ . '/_notifications.php';
    // The name the league shows for them (issue 210).
    $name  = event_guest_name_text((string)$who['username'], league_names($db, $league_id));
    $lname = (string)$league['name'];
    $typed = trim($typed_name);
    $refName = '';
    if ($isRef && $invited_by > 0) {
        $rn = $db->prepare('SELECT COALESCE(NULLIF(lm.known_as, \'\'), u.username) FROM users u LEFT JOIN league_members lm ON lm.user_id = u.id AND lm.league_id = ? WHERE u.id = ?');
        $rn->execute([$league_id, $invited_by]);
        $refName = (string)(db_val($rn) ?: '');
    }
    $how_txt = match ($how) {
        'ref', 'ref_approved' => $refName !== '' ? ' with ' . $refName . '\'s invite link' : ' with a member\'s invite link',
        'link'   => ' with the league\'s invite link',
        'button' => ' from the league\'s page',
        'event'  => ' by joining one of its events',
        default  => '',
    };
    $as = ($how === 'added' && $typed !== '' && stripos($name, $typed) === false) ? ' You added them as ' . $typed . '.' : '';
    $subject = $name . ' joined ' . $lname;
    $line    = $name . ' joined "' . $lname . '"' . $how_txt . '.' . $as;
    $link    = '/league.php?id=' . $league_id . '&tab=members';
    $url     = get_site_url() . $link;
    $html    = '<p><strong>' . htmlspecialchars($name) . '</strong> joined <strong>' . htmlspecialchars($lname) . '</strong>' . htmlspecialchars($how_txt) . '.'
             . ($as !== '' ? ' You added them as <strong>' . htmlspecialchars($typed) . '</strong>.' : '') . '</p>'
             . '<p><a href="' . htmlspecialchars($url) . '">See the members</a></p>'
             . '<p style="color:#64748b;font-size:.85em">The league\'s owner can turn these off on its Settings tab.</p>';
    foreach ($to as $rid) {
        if ($isRef && $rid === $invited_by) {
            // The member who sent the link hears it in their own words.
            $mine  = $name . ' joined "' . $lname . '" with your invite link.';
            $mhtml = '<p><strong>' . htmlspecialchars($name) . '</strong> joined <strong>' . htmlspecialchars($lname) . '</strong> with your invite link.</p>'
                   . '<p><a href="' . htmlspecialchars($url) . '">See the members</a></p>';
            notify_user_direct($db, $rid, 'league_joined', $subject, $mine, $link, $mine . ' ' . $url, $mhtml);
            continue;
        }
        notify_user_direct($db, $rid, 'league_joined', $subject, $line, $link, $line . ' ' . $url, $html);
    }
    return $to;
}

/**
 * After an account becomes a member of a league (or of any league, with
 * $league_id 0), fold away the pending rows there that are plainly the same
 * person: an invitation addressed to their account, or a contact whose email
 * or phone the account has PROVEN (verified, or $proven_email / $proven_phone,
 * the one just proven). A detail typed and never verified is not evidence;
 * those rows are only shown to the host as "Same person as ...?"
 * (league_pending_lookalikes()). Returns how many rows were folded.
 */
function league_fold_pending(PDO $db, int $user_id, int $league_id = 0, string $proven_email = '', string $proven_phone = ''): int {
    if ($user_id <= 0) return 0;
    $u = $db->prepare('SELECT email, phone, email_verified, phone_verified FROM users WHERE id = ?');
    $u->execute([$user_id]);
    $acct = db_one($u);
    if (!$acct) return 0;
    $emails = array_filter(array_unique([strtolower(trim($proven_email)), (int)$acct['email_verified'] === 1 ? strtolower(trim((string)$acct['email'])) : '']));
    $phones = array_filter(array_unique([$proven_phone !== '' ? normalize_phone(trim($proven_phone)) : '', (int)$acct['phone_verified'] === 1 ? trim((string)$acct['phone']) : '']));
    $where = ['p.invited_user_id = ?'];
    $args  = [$user_id];
    if ($emails) { $where[] = 'LOWER(p.contact_email) IN (' . implode(',', array_fill(0, count($emails), '?')) . ')'; array_push($args, ...array_values($emails)); }
    if ($phones) { $where[] = 'p.contact_phone IN (' . implode(',', array_fill(0, count($phones), '?')) . ')'; array_push($args, ...array_values($phones)); }
    $sql = 'SELECT p.id AS pid, m.id AS mid FROM league_members m
              JOIN league_members p ON p.league_id = m.league_id AND p.user_id IS NULL
             WHERE m.user_id = ?' . ($league_id > 0 ? ' AND m.league_id = ?' : '') . '
               AND (p.invited_user_id IS NULL OR p.invited_user_id = ?)
               AND (' . implode(' OR ', $where) . ')
             ORDER BY p.id';
    $st = $db->prepare($sql);
    $st->execute(array_merge([$user_id], $league_id > 0 ? [$league_id] : [], [$user_id], $args));
    $n = 0;
    foreach ($st->fetchAll() as $r) {
        if (league_fold_pending_into($db, (int)$r['pid'], (int)$r['mid'])) $n++;
    }
    if ($n > 0) db_log_activity($user_id, "folded $n pending league row(s) into their membership" . ($league_id > 0 ? " (league id=$league_id)" : ''));
    return $n;
}

/**
 * For the Members tab and the roster API: each pending row that looks like a
 * member who has joined the same league, by an invitation to their account,
 * the same phone, the same email or the same name. Only a suggestion for the
 * owner or manager, who already sees every member's email and phone; merging
 * is their call (gn_league_member_merge()). [pending id => [member_id,
 * user_id, name, reason]], reason invited | phone | email | name.
 */
function league_pending_lookalikes(PDO $db, int $league_id): array {
    $st = $db->prepare(
        "SELECT p.id AS pid, m.id AS mid, m.user_id, u.username, m.known_as,
                CASE WHEN p.invited_user_id = m.user_id THEN 'invited'
                     WHEN COALESCE(p.contact_phone, '') <> '' AND p.contact_phone = u.phone THEN 'phone'
                     WHEN COALESCE(p.contact_email, '') <> '' AND LOWER(p.contact_email) = LOWER(u.email) THEN 'email'
                     ELSE 'name' END AS reason
           FROM league_members p
           JOIN league_members m ON m.league_id = p.league_id AND m.user_id IS NOT NULL
           JOIN users u ON u.id = m.user_id
          WHERE p.league_id = ? AND p.user_id IS NULL
            AND (p.invited_user_id = m.user_id
                 OR (COALESCE(p.contact_phone, '') <> '' AND p.contact_phone = u.phone)
                 OR (COALESCE(p.contact_email, '') <> '' AND LOWER(p.contact_email) = LOWER(u.email))
                 OR (TRIM(COALESCE(p.contact_name, '')) <> ''
                     AND LOWER(TRIM(p.contact_name)) IN (LOWER(u.username), LOWER(COALESCE(m.known_as, '')))))
          ORDER BY p.id, CASE reason WHEN 'invited' THEN 0 WHEN 'phone' THEN 1 WHEN 'email' THEN 2 ELSE 3 END, m.id");
    $st->execute([$league_id]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $pid = (int)$r['pid'];
        if (isset($out[$pid])) continue;
        $out[$pid] = ['member_id' => (int)$r['mid'], 'user_id' => (int)$r['user_id'],
                      'name' => (string)$r['username'], 'known_as' => ($r['known_as'] ?? '') !== '' ? (string)$r['known_as'] : null,
                      'reason' => (string)$r['reason']];
    }
    return $out;
}

/**
 * Auto-add a custom invitee to a league as a pending contact (or as a real member if
 * their email/phone already matches a registered user). Called from the event save path
 * so inviting someone to a league event surfaces them on the league Members tab.
 *
 *  - No-op if league_id <= 0, name is empty, or both email and phone are empty.
 *  - If the contact resolves to a registered user not yet in the league, insert a
 *    regular member row (user_id set).
 *  - Otherwise insert a pending row (user_id NULL) with an invite_token so the
 *    existing claim logic in register_user() can link them on signup.
 *  - Duplicates short-circuit via pre-check plus the partial UNIQUE index
 *    (league_id, LOWER(contact_email)) WHERE user_id IS NULL.
 */
function auto_add_pending_to_league(PDO $db, int $league_id, string $name, string $email, string $phone, int $invited_by): void {
    if ($league_id <= 0) return;
    $name  = trim($name);
    $email = strtolower(trim($email));
    $phone = $phone !== '' ? normalize_phone(trim($phone)) : '';
    if ($name === '') return;

    // Linked-user path: email, phone, then username fallback (matches auto_add_contact).
    $uid = 0;
    if ($email !== '') {
        $u = $db->prepare('SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1');
        $u->execute([$email]);
        $uid = (int)($u->fetchColumn() ?: 0);
        $u->closeCursor();
    }
    if ($uid === 0 && $phone !== '') {
        $u = $db->prepare('SELECT id FROM users WHERE phone = ? LIMIT 1');
        $u->execute([$phone]);
        $uid = (int)($u->fetchColumn() ?: 0);
        $u->closeCursor();
    }
    if ($uid === 0) {
        $u = $db->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1');
        $u->execute([$name]);
        $uid = (int)($u->fetchColumn() ?: 0);
        $u->closeCursor();
    }

    // Pending-contact rows need email or phone to dedup and to claim on signup.
    if ($uid === 0 && $email === '' && $phone === '') return;
    if ($uid > 0) {
        // A registered account is INVITED (accept link), never enrolled by the host's act.
        league_invite_account_quiet($db, $league_id, $uid, $email, $phone, $invited_by, true);
        return;
    }

    // Pending-contact path: dedup by email then phone.
    if ($email !== '') {
        $dup = $db->prepare("SELECT 1 FROM league_members
                              WHERE league_id = ? AND user_id IS NULL AND LOWER(contact_email) = ? LIMIT 1");
        $dup->execute([$league_id, $email]);
        if (db_val($dup)) return;
    }
    if ($phone !== '') {
        $dup = $db->prepare("SELECT 1 FROM league_members
                              WHERE league_id = ? AND user_id IS NULL AND contact_phone = ? LIMIT 1");
        $dup->execute([$league_id, $phone]);
        if (db_val($dup)) return;
    }

    $token = bin2hex(random_bytes(16));
    try {
        $db->prepare("INSERT INTO league_members
                        (league_id, user_id, role, contact_name, contact_email, contact_phone,
                         invited_by, invited_at, invite_token)
                      VALUES (?, NULL, 'member', ?, ?, ?, ?, CURRENT_TIMESTAMP, ?)")
           ->execute([$league_id, $name, $email ?: null, $phone ?: null, $invited_by, $token]);
    } catch (Exception $e) { /* unique-index dupe — fine */ }
}

function league_role(int $league_id, int $user_id): ?string {
    $stmt = get_db()->prepare('SELECT role FROM league_members WHERE league_id = ? AND user_id = ?');
    $stmt->execute([$league_id, $user_id]);
    $r = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $r !== false ? $r : null;
}

// ── Subscription tier helpers ─────────────────────────────────────
const TIER_RANK = ['Free' => 0, 'Personal' => 1, 'League' => 2, 'OriginalSupporters' => 3];
const TIER_VALID = ['Free', 'Personal', 'League', 'OriginalSupporters'];
const TIER_LABELS = [
    'Free'               => 'Free',
    'Personal'           => 'Personal',
    'League'             => 'League',
    'OriginalSupporters' => 'Original Supporters',
];

function tier_rank(?string $tier): int {
    return TIER_RANK[$tier ?? 'Free'] ?? 0;
}

function tier_at_least($user_or_tier, string $required): bool {
    $tier = is_array($user_or_tier) ? ($user_or_tier['tier'] ?? 'Free') : ($user_or_tier ?? 'Free');
    // OriginalSupporters is honorary — normalized to League for gating, so OS users
    // pass every Personal/League gate. To gate something to OS-ONLY, compare the raw
    // tier directly (e.g. $user['tier'] === 'OriginalSupporters'); tier_at_least with
    // 'OriginalSupporters' as $required will return false even for OS users.
    if ($tier === 'OriginalSupporters') $tier = 'League';
    return tier_rank($tier) >= tier_rank($required);
}

/**
 * The people who run an event without being on its guest list (issue 190):
 * its co-hosts who are not playing (event_cohosts) and the league owner and
 * managers the owner switched Game notices on for (league_members.
 * game_notices). They get the host notices (event_host_recipients()) and
 * comment alerts, and they are in the event chat. Nothing meant for guests
 * reaches them: they have no event_invites row, so no seat count, roster,
 * waiting list, invitation, nudge or reminder can find them.
 * [user_id => username].
 */
function event_offlist_hosts(PDO $db, int $event_id): array {
    if ($event_id <= 0) return [];
    $q = $db->prepare("SELECT u.id, u.username FROM event_cohosts c JOIN users u ON u.id = c.user_id
                       WHERE c.event_id = ? AND " . event_rights_sql('c.rights') . "
                       UNION
                       SELECT u.id, u.username FROM events e
                       JOIN league_members lm ON lm.league_id = e.league_id
                        AND lm.role IN ('owner', 'manager') AND COALESCE(lm.game_notices, 0) = 1
                       JOIN users u ON u.id = lm.user_id
                       WHERE e.id = ? AND e.league_id IS NOT NULL");
    $q->execute([$event_id, $event_id]);
    $out = [];
    foreach ($q->fetchAll() as $r) {
        if ((string)$r['username'] !== '') $out[(int)$r['id']] = (string)$r['username'];
    }
    return $out;
}

/** An event's co-hosts who are not playing, by name: [['user_id' => int, 'username' => string]]. */
function event_cohosts_list(PDO $db, int $event_id): array {
    $q = $db->prepare('SELECT u.id, u.username, c.rights FROM event_cohosts c JOIN users u ON u.id = c.user_id
                       WHERE c.event_id = ? ORDER BY LOWER(u.username)');
    $q->execute([$event_id]);
    return array_map(fn($r) => ['user_id' => (int)$r['id'], 'username' => (string)$r['username'],
                                'rights' => event_rights_parse($r['rights'])], $q->fetchAll());
}

/** The most co-hosts who are not playing one event can have. */
const EVENT_COHOSTS_MAX = 10;

/**
 * May $host name this account as a co-host who is not playing? Someone they
 * know: one of their contacts, someone in a league with them, someone on one
 * of their events, or anyone for a site admin. A co-host sees the guest list
 * and gets its notices, so a stranger is never put there by name alone.
 */
function event_cohost_may_name(PDO $db, int $host_id, int $user_id, bool $is_admin): bool {
    if ($user_id <= 0) return false;
    $q = $db->prepare('SELECT 1 FROM users WHERE id = ?');
    $q->execute([$user_id]);
    if (!db_val($q)) return false;
    if ($is_admin) return true;
    $q = $db->prepare("SELECT 1 WHERE
            EXISTS (SELECT 1 FROM user_contacts WHERE owner_user_id = :h AND linked_user_id = :u)
         OR EXISTS (SELECT 1 FROM league_members a JOIN league_members b ON b.league_id = a.league_id
                    WHERE a.user_id = :h AND b.user_id = :u)
         OR EXISTS (SELECT 1 FROM event_invites ei JOIN events e ON e.id = ei.event_id
                    WHERE e.created_by = :h AND ei.user_id = :u)");
    $q->execute([':h' => $host_id, ':u' => $user_id]);
    return (bool)db_val($q);
}

/**
 * Store an event's co-hosts who are not playing as exactly $names (account
 * names, case ignored). The event's creator is left out (they run it
 * anyway), and so is anyone $actor may not name. Returns ['ok' => true,
 * 'added' => [names], 'removed' => [names], 'refused' => [names as given]].
 * Runs inside the caller's transaction when there is one.
 */
function event_cohosts_set(PDO $db, int $event_id, array $names, int $actor_id, bool $is_admin, ?array $rights = null): array {
    $cb = $db->prepare('SELECT created_by FROM events WHERE id = ?');
    $cb->execute([$event_id]);
    $creator = (int)db_val($cb);
    $want = []; $refused = [];
    $look = $db->prepare('SELECT id, username FROM users WHERE LOWER(username) = LOWER(?)');
    foreach ($names as $n) {
        $n = trim((string)$n);
        if ($n === '') continue;
        $look->execute([$n]);
        $u = db_one($look);
        if (!$u) { $refused[] = $n; continue; }
        $uid = (int)$u['id'];
        if ($uid === $creator || isset($want[$uid])) continue;
        if (!event_cohost_may_name($db, $actor_id, $uid, $is_admin)) { $refused[] = $n; continue; }
        if (count($want) >= EVENT_COHOSTS_MAX) { $refused[] = $n; continue; }
        $want[$uid] = (string)$u['username'];
    }
    $have = [];
    foreach (event_cohosts_list($db, $event_id) as $c) $have[$c['user_id']] = $c['username'];
    $added = []; $removed = [];
    $del = $db->prepare('DELETE FROM event_cohosts WHERE event_id = ? AND user_id = ?');
    foreach ($have as $uid => $name) {
        if (!isset($want[$uid])) { $del->execute([$event_id, $uid]); $removed[] = $name; }
    }
    // $rights: [lower-cased name => ticked abilities]. NULL leaves every stored
    // value alone and gives a new co-host everything (a caller from before
    // issue 206); given, a name it does not hold gets everything too.
    $ins = $db->prepare('INSERT OR IGNORE INTO event_cohosts (event_id, user_id, added_by, rights) VALUES (?, ?, ?, ?)');
    $upd = $db->prepare('UPDATE event_cohosts SET rights = ? WHERE event_id = ? AND user_id = ? AND rights IS NOT ?');
    $changed = [];
    foreach ($want as $uid => $name) {
        $k = strtolower($name);
        $r = $rights !== null && array_key_exists($k, $rights) ? event_rights_clean($rights[$k]) : null;
        if (!isset($have[$uid])) { $ins->execute([$event_id, $uid, $actor_id ?: null, $r]); $added[] = $name; }
        elseif ($rights !== null) { $upd->execute([$r, $event_id, $uid, $r]); if ($upd->rowCount() > 0) $changed[] = $name; }
    }
    if ($added || $removed || $changed) {
        db_log_activity($actor_id, "co-hosts not playing on event id: $event_id"
            . ($added ? ' added ' . implode(', ', $added) : '') . ($removed ? ' removed ' . implode(', ', $removed) : '')
            . ($changed ? ' rights changed for ' . implode(', ', $changed) : ''));
    }
    return ['ok' => true, 'added' => $added, 'removed' => $removed, 'refused' => $refused];
}

/**
 * Tell the people just named co-hosts who are not playing, on their bell
 * and pushed devices only (no email or text: it is no guest message, and
 * they will hear the event's notices from now on). In a shutdown function,
 * so the save is finished before a push goes out.
 */
function event_tell_new_cohosts(PDO $db, int $event_id, array $names, string $by): void {
    if (!$names) return;
    register_shutdown_function(function () use ($event_id, $names, $by) {
        try {
            $db = get_db();
            require_once __DIR__ . '/_notifications.php';
            $t = $db->prepare('SELECT title FROM events WHERE id = ?');
            $t->execute([$event_id]);
            $title = (string)(db_val($t) ?: 'an event');
            $by = event_guest_name_text((string)$by, event_league_names($db, $event_id), true);   // the league's name for the host (issue 210)
            $look = $db->prepare('SELECT u.id FROM users u JOIN event_cohosts c ON c.user_id = u.id
                                  WHERE c.event_id = ? AND LOWER(u.username) = LOWER(?)');
            foreach ($names as $n) {
                $look->execute([$event_id, $n]);
                $uid = (int)db_val($look);
                if ($uid <= 0) continue;
                notify_user_direct($db, $uid, 'cohost_added', "You're a co-host of $title",
                    event_rights($db, $event_id, $uid)['any']
                        ? "$by made you a co-host of $title. You are not on the guest list and do not take a seat; you will get the host's notices (RSVP replies and comments) and be in the event chat."
                        : "$by added you to $title to watch. You can open the game and see who is coming. You are not on the guest list and do not take a seat.",
                    '/event.php?id=' . $event_id, null, null, false);
            }
        } catch (Throwable $e) {
            error_log("event_tell_new_cohosts: event $event_id: " . $e->getMessage());
        }
    });
}

/** What a co-host can be allowed to do on one event (issue 206). */
const EVENT_ABILITIES = ['guests', 'send', 'edit', 'game'];

/** A stored rights value as the abilities it names. NULL (never set) is all of them. */
function event_rights_parse(?string $stored): array {
    if ($stored === null) return EVENT_ABILITIES;
    return array_values(array_intersect(EVENT_ABILITIES, array_map('trim', explode(',', $stored))));
}

/** Ticked abilities (a list, or a comma string) as the value to store: NULL when all, '' when none. */
function event_rights_clean($ticked): ?string {
    if ($ticked === null) return null;
    $have = array_values(array_intersect(EVENT_ABILITIES, array_map('trim', is_array($ticked) ? array_map('strval', $ticked) : explode(',', (string)$ticked))));
    return count($have) === count(EVENT_ABILITIES) ? null : implode(',', $have);
}

/** SQL: this co-host row carries at least one ability, or the one named. $col is trusted source text. */
function event_rights_sql(string $col, ?string $ability = null): string {
    if ($ability !== null && in_array($ability, EVENT_ABILITIES, true)) return "($col IS NULL OR (',' || $col || ',') LIKE '%,$ability,%')";
    return "($col IS NULL OR $col <> '')";
}

/**
 * What $user_id may do on an event. ['owner' => bool, 'any' => bool, 'full' =>
 * bool, 'guests' => bool, 'send' => bool, 'edit' => bool, 'game' => bool].
 *
 * A site admin, the event's creator and an owner or manager of its league
 * have every ability and are 'owner'. A co-host has the abilities the creator
 * ticked: a guest marked co-host (event_invites.event_role = 'manager',
 * host_rights) or a co-host who is not playing (event_cohosts.rights); someone
 * who is both has the two sets together. 'any' is at least one ability, 'full'
 * all four. A co-host with none ("On the Rail") can open the event and sees
 * what a guest sees.
 */
function event_rights(PDO $db, int $event_id, int $user_id, bool $is_admin = false): array {
    $out = ['owner' => false, 'any' => false, 'full' => false] + array_fill_keys(EVENT_ABILITIES, false);
    $all = function () use (&$out) { foreach (EVENT_ABILITIES as $a) $out[$a] = true; $out['owner'] = $out['any'] = $out['full'] = true; return $out; };
    if ($is_admin) return $all();
    if ($user_id <= 0 || $event_id <= 0) return $out;

    $stmt = $db->prepare("
        SELECT e.created_by, e.league_id,
               (SELECT COALESCE(ei.host_rights, '*') FROM event_invites ei
                 WHERE ei.event_id = e.id AND ei.user_id = ? AND ei.event_role = 'manager'
                 ORDER BY (ei.occurrence_date IS NOT NULL) LIMIT 1) AS mgr_rights,
               (SELECT COALESCE(ec.rights, '*') FROM event_cohosts ec WHERE ec.event_id = e.id AND ec.user_id = ?) AS co_rights,
               (SELECT lm.role FROM league_members lm
                 WHERE lm.league_id = e.league_id AND lm.user_id = ? LIMIT 1) AS league_role
        FROM events e WHERE e.id = ?
    ");
    $stmt->execute([$user_id, $user_id, $user_id, $event_id]);
    $row = $stmt->fetch();
    $stmt->closeCursor();
    if (!$row) return $out;

    if ((int)$row['created_by'] === $user_id) return $all();
    if (in_array($row['league_role'] ?? '', ['owner', 'manager'], true)) return $all();
    foreach (['mgr_rights', 'co_rights'] as $k) {
        if ($row[$k] === null) continue;                      // not that kind of co-host
        foreach (event_rights_parse($row[$k] === '*' ? null : (string)$row[$k]) as $a) $out[$a] = true;
    }
    $n = 0;
    foreach (EVENT_ABILITIES as $a) if ($out[$a]) $n++;
    $out['any']  = $n > 0;
    $out['full'] = $n === count(EVENT_ABILITIES);
    return $out;
}

/**
 * Single authoritative check for "can this user manage this event?"
 *
 * With no $need it asks for EVERYTHING: a site admin, the event's creator, an
 * owner or manager of its league, or a co-host with all four abilities. That
 * is the default on purpose: a place that has not said which ability it needs
 * stays closed to a co-host who was given only some (issue 206).
 *
 * $need names what the place does: 'guests' (change the guest list, answer for
 * a guest, approve, give a seat), 'send' (invitations, reminders, messages),
 * 'edit' (the event's details and design), 'game' (check-in, tables, timer,
 * money), or 'any' (at least one of them: the host's view of the event).
 */
function can_manage_event(PDO $db, int $event_id, int $user_id, bool $is_admin = false, ?string $need = null): bool {
    if ($is_admin) return true;
    $r = event_rights($db, $event_id, $user_id, false);
    if ($need === null) return $r['full'];
    if ($need === 'any') return $r['any'];
    return in_array($need, EVENT_ABILITIES, true) && $r[$need];
}

// Returns the event id of the user's most recent in-progress (status='active')
// poker game they can manage, or 0. Used to point the nav "Timer" link at the
// live game so its prize pool / players sync, instead of an unlinked timer.
// Live "is the site being used right now" snapshot for the admin Activity tab.
// All cheap indexed COUNTs; each query is guarded so a missing table never 500s.
// Shared by admin_settings.php (initial render) and admin_settings_dl.php (poll).
function admin_activity_snapshot(PDO $db): array {
    $out = [
        'timers_running' => 0, 'timers' => [],
        'active_games' => 0, 'still_playing' => 0,
        'active_users_1h' => 0, 'api_calls_1h' => 0, 'notif_queue' => 0,
        'events_today' => 0, 'rsvps_2h' => 0, 'sms_1h' => 0,
        'recent' => [], 'as_of' => '',
    ];
    $q = function (string $sql) use ($db) {
        try { return (int)$db->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; }
    };
    $out['timers_running']  = $q("SELECT COUNT(*) FROM timer_state WHERE is_running=1 AND updated_at > datetime('now','-2 minutes')");
    $out['active_games']    = $q("SELECT COUNT(*) FROM poker_sessions WHERE status='active'");
    $out['still_playing']   = $q("SELECT COUNT(*) FROM poker_players WHERE eliminated=0 AND bought_in=1 AND removed=0 AND session_id IN (SELECT id FROM poker_sessions WHERE status='active')");
    $out['active_users_1h'] = $q("SELECT COUNT(DISTINCT user_id) FROM activity_log WHERE user_id>0 AND created_at > datetime('now','-1 hour')");
    $out['api_calls_1h']    = $q("SELECT COUNT(*) FROM api_request_log WHERE created_at > datetime('now','-1 hour')");
    $out['notif_queue']     = $q("SELECT COUNT(*) FROM pending_notifications WHERE attempted_at IS NULL");
    // Delivery health: provider failures in the last 24h, dead queue rows
    // (retries exhausted), and whether the drain is rate-limit paused.
    $out['notif_failed_24h'] = $q("SELECT COUNT(*) FROM sms_log WHERE status='failed' AND created_at > datetime('now','-1 day')");
    $out['notif_dead']       = $q("SELECT COUNT(*) FROM pending_notifications WHERE attempted_at IS NULL AND attempts >= 3");
    // WhatsApp session health, as last recorded by the cron watchdog (no live
    // probe here — the 30s snapshot poll must stay fast). Empty = never probed.
    $out['waha_status'] = '';
    $out['waha_status_age'] = -1;
    try {
        $out['waha_status'] = get_setting('waha_last_status', '');
        $wts = (int)get_setting('waha_last_status_ts', '0');
        if ($wts > 0) $out['waha_status_age'] = max(0, time() - $wts);
    } catch (Throwable $e) {}
    $out['drain_paused_until'] = '';
    try {
        $until = get_setting('notification_drain_paused_until', '');
        if ($until !== '' && strtotime($until) > time()) $out['drain_paused_until'] = $until;
    } catch (Throwable $e) {}
    $out['events_today']    = $q("SELECT COUNT(*) FROM events WHERE created_at > datetime('now','-1 day')");
    $out['rsvps_2h']        = $q("SELECT COUNT(*) FROM event_invites WHERE created_at > datetime('now','-2 hours')");
    $out['sms_1h']          = $q("SELECT COUNT(*) FROM sms_log WHERE created_at > datetime('now','-1 hour')");

    try {
        $st = $db->query("SELECT ts.current_level, e.title FROM timer_state ts
                          LEFT JOIN poker_sessions ps ON ps.id = ts.session_id
                          LEFT JOIN events e ON e.id = ps.event_id
                          WHERE ts.is_running=1 AND ts.updated_at > datetime('now','-2 minutes')
                          ORDER BY ts.updated_at DESC LIMIT 10");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out['timers'][] = ['title' => ($r['title'] ?: 'Standalone timer'), 'level' => (int)$r['current_level']];
        }
    } catch (Throwable $e) {}

    try {
        $tz  = new DateTimeZone(display_timezone());
        $utc = new DateTimeZone('UTC');
        $st = $db->query("SELECT al.created_at, al.action, u.username FROM activity_log al
                          LEFT JOIN users u ON u.id = al.user_id AND al.user_id > 0
                          ORDER BY al.id DESC LIMIT 15");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            try { $t = (new DateTime((string)$r['created_at'], $utc))->setTimezone($tz)->format('g:i A'); }
            catch (Throwable $e) { $t = (string)$r['created_at']; }
            $out['recent'][] = ['time' => $t, 'user' => ($r['username'] ?: 'system'), 'action' => (string)$r['action']];
        }
    } catch (Throwable $e) {}

    try { $out['as_of'] = (new DateTime('now', new DateTimeZone(display_timezone())))->format('g:i:s A'); } catch (Throwable $e) {}
    return $out;
}

function user_active_poker_event_id(PDO $db, int $user_id, bool $is_admin = false): int {
    if ($user_id <= 0 && !$is_admin) return 0;
    if ($is_admin) {
        $stmt = $db->prepare("SELECT e.id FROM events e JOIN poker_sessions ps ON ps.event_id = e.id
                              WHERE ps.status = 'active' AND e.cancelled_at IS NULL ORDER BY e.start_date DESC, e.id DESC LIMIT 1");
        $stmt->execute();
    } else {
        $stmt = $db->prepare("SELECT e.id FROM events e JOIN poker_sessions ps ON ps.event_id = e.id
            WHERE ps.status = 'active' AND e.cancelled_at IS NULL AND (
                e.created_by = ?
                OR EXISTS (SELECT 1 FROM event_invites ei
                           WHERE ei.event_id = e.id AND ei.user_id = ? AND ei.event_role = 'manager'
                             AND (ei.host_rights IS NULL OR (',' || ei.host_rights || ',') LIKE '%,game,%'))
                OR EXISTS (SELECT 1 FROM event_cohosts ec WHERE ec.event_id = e.id AND ec.user_id = ?
                             AND (ec.rights IS NULL OR (',' || ec.rights || ',') LIKE '%,game,%'))
                OR EXISTS (SELECT 1 FROM league_members lm
                           WHERE lm.league_id = e.league_id AND lm.user_id = ? AND lm.role IN ('owner','manager'))
            ) ORDER BY e.start_date DESC, e.id DESC LIMIT 1");
        $stmt->execute([$user_id, $user_id, $user_id, $user_id]);
    }
    $r = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $r ? (int)$r : 0;
}

// The last statement of this file, on purpose: every web entry point includes
// db.php, and everything above is defined by now. A banned address is refused
// here, before a session or the database is touched ("Banned addresses" above).
ip_ban_enforce();
