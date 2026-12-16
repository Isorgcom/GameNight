<?php
require_once __DIR__ . '/auth.php';
// require_login() carries this address to the sign-in page, so a signed-out
// visitor who follows a link here ends on their stats after signing in.
$current = require_login();
$db = get_db();
$first = $db->prepare('SELECT league_id FROM league_members WHERE user_id = ? AND user_id IS NOT NULL ORDER BY league_id LIMIT 1');
$first->execute([(int)$current['id']]);
$lid = $first->fetchColumn();
$first->closeCursor();
if ($lid) {
    header('Location: /league.php?id=' . (int)$lid . '&tab=stats');
} else {
    header('Location: /leagues.php');
}
exit;
