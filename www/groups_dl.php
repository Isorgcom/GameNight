<?php
/**
 * Groups of people: the endpoint behind the Groups view on /contacts.php, the
 * groups card on a league's Members tab, /group_edit.php and the tick list on
 * a contact's page. Every rule lives in svc/groups.php.
 *
 *   GET  ?action=list[&league_id=N | &all=1]   groups, with a count each
 *   GET  ?action=get&group_id=N                one group with its people
 *   POST action=save    group_id (0 = new), name, league_id (new only), people (JSON list of ids)
 *   POST action=delete  group_id
 *   POST action=set_contact_groups  contact_id, groups (JSON list of group ids)
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/svc/groups.php';
header('Content-Type: application/json');

$current = require_login();
$db      = get_db();
$actor   = gn_web_actor($current);

function gd_out(array $res): void {
    if (empty($res['ok'])) {
        http_response_code((int)($res['http'] ?? 400));
        echo json_encode(['ok' => false, 'error' => (string)$res['message'], 'code' => (string)($res['code'] ?? '')]);
    } else {
        echo json_encode($res);
    }
    exit;
}
/** A JSON list posted as a form field, or null when it is not one. */
function gd_list(string $field): ?array {
    $v = json_decode((string)($_POST[$field] ?? '[]'), true);
    return is_array($v) && array_is_list($v) ? $v : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = (string)($_GET['action'] ?? '');
    if ($action === 'list') {
        $args = [];
        if ((int)($_GET['league_id'] ?? 0) > 0) $args['league_id'] = (int)$_GET['league_id'];
        elseif (!empty($_GET['all']))           $args['all'] = true;
        gd_out(gn_groups_list($db, $actor, $args));
    }
    if ($action === 'get') gd_out(gn_group_get($db, $actor, (int)($_GET['group_id'] ?? 0)));
    gd_out(gn_err('bad_request', 'Unknown action.', 400));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') gd_out(gn_err('bad_request', 'POST required.', 405));
if (!csrf_verify()) gd_out(gn_err('forbidden', 'Invalid CSRF token', 403));

switch ((string)($_POST['action'] ?? '')) {

case 'save': {
    $gid  = (int)($_POST['group_id'] ?? 0);
    $body = ['name' => (string)($_POST['name'] ?? '')];
    if (array_key_exists('people', $_POST)) {
        $people = gd_list('people');
        if ($people === null) gd_out(gn_err('bad_field', 'people must be a list of ids.', 400));
        $body['people'] = $people;
    }
    if ($gid <= 0 && (int)($_POST['league_id'] ?? 0) > 0) $body['league_id'] = (int)$_POST['league_id'];
    gd_out(gn_group_save($db, $actor, $gid > 0 ? $gid : null, $body));
}

case 'delete':
    gd_out(gn_group_delete($db, $actor, (int)($_POST['group_id'] ?? 0)));

case 'set_contact_groups': {
    $groups = gd_list('groups');
    if ($groups === null) gd_out(gn_err('bad_field', 'groups must be a list of group ids.', 400));
    gd_out(gn_contact_groups_set($db, $actor, (int)($_POST['contact_id'] ?? 0), $groups));
}

default:
    gd_out(gn_err('bad_request', 'Unknown action.', 400));
}
