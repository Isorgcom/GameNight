<?php
/**
 * Retired: the two-factor code step is part of the sign-in page.
 *
 * After a correct password on an account with a second factor, login.php
 * shows the code field itself (so a password manager can fill it) and keeps
 * the pending sign-in, with the page to return to, in the session. This
 * address is kept only so an old bookmark or a saved form still arrives
 * somewhere useful. The stand-alone screen that lived here can be recovered
 * from the v1.49.0 tree.
 */
require_once __DIR__ . '/auth.php';

header('Location: /login.php');
exit;
