<?php
// ============================================================
// EXAMPLE configuration — copy to config.php and fill in values.
// config.php is gitignored; this file is safe to commit.
// ============================================================

// ── Database ─────────────────────────────────────────────────
define('DB_PATH', '/var/db/app.db');

// ── Email ─────────────────────────────────────────────────────
// SMTP settings are managed through the admin UI: Site Settings → Email.

// ── Banned addresses ─────────────────────────────────────────
// Site Settings → Banned Addresses turns away the addresses an admin lists.
// If a ban ever locks you out of your own site, uncomment the line below,
// fix the list, then comment it out again. It takes a few seconds to register.
// define('IP_BANS_DISABLED', true);
