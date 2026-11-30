<?php
/**
 * NOVA LMS — stop, restore or remove a learner account.
 *
 *   --show       report the account's current state (default)
 *   --suspend    STOP: login blocked immediately, sessions killed.
 *                Grades, submissions and enrolments are all kept. Reversible.
 *   --unsuspend  restore access; same password, same enrolments.
 *   --delete     REMOVE: permanent. Requires --confirm. Prefer --suspend unless
 *                the record genuinely has to go.
 *
 * Usage (on the Hostinger shell):
 *   php manage-learner.php --user="ali.khan" --suspend
 *   php manage-learner.php --user="ali.khan" --delete --confirm
 *
 * --user accepts a username, an email address, or a numeric user id.
 */

define('CLI_SCRIPT', true);

$opts = [
    'moodle' => '/home/u249715049/domains/novaenvironmentaldoha.com/public_html/lms',
    'user' => null, 'show' => false, 'suspend' => false,
    'unsuspend' => false, 'delete' => false, 'confirm' => false,
];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z\-]+)(?:=(.*))?$/', $arg, $m)) {
        $opts[$m[1]] = $m[2] ?? true;
    }
}

if (!$opts['user']) {
    fwrite(STDERR, "Usage: php manage-learner.php --user=\"<username|email|id>\" [--show|--suspend|--unsuspend|--delete --confirm]\n");
    exit(1);
}

require($opts['moodle'] . '/config.php');
require_once($CFG->dirroot . '/user/lib.php');

$needle = trim($opts['user']);
$user = ctype_digit($needle)
    ? $DB->get_record('user', ['id' => (int)$needle, 'deleted' => 0])
    : ($DB->get_record('user', ['username' => core_text::strtolower($needle), 'deleted' => 0])
       ?: $DB->get_record_select('user', 'LOWER(email) = LOWER(?) AND deleted = 0', [$needle]));

if (!$user) { fwrite(STDERR, "ERROR: no active account matches '{$needle}'.\n"); exit(1); }

$admins = explode(',', (string)$CFG->siteadmins);
if (in_array((string)$user->id, $admins, true) && ($opts['suspend'] || $opts['delete'])) {
    fwrite(STDERR, "REFUSED: id={$user->id} is a site administrator. Remove admin rights first.\n");
    exit(1);
}

function state($u) {
    return "id={$u->id} username='{$u->username}' name='{$u->firstname} {$u->lastname}'"
         . " email='{$u->email}' suspended={$u->suspended} confirmed={$u->confirmed}";
}
echo "BEFORE: " . state($user) . "\n";

if ($opts['suspend']) {
    user_update_user((object)['id' => $user->id, 'suspended' => 1], false, true);
    \core\session\manager::kill_user_sessions($user->id);
    echo "SUSPENDED — login blocked, data kept.\n";

} else if ($opts['unsuspend']) {
    user_update_user((object)['id' => $user->id, 'suspended' => 0], false, true);
    echo "UNSUSPENDED — access restored.\n";

} else if ($opts['delete']) {
    if (!$opts['confirm']) {
        fwrite(STDERR, "REFUSED: --delete is permanent. Re-run with --confirm if that is really intended.\n");
        exit(1);
    }
    user_delete_user($DB->get_record('user', ['id' => $user->id], '*', MUST_EXIST));
    echo "DELETED — permanent.\n";

} else {
    $courses = enrol_get_all_users_courses($user->id, true);
    echo "enrolments: " . (count($courses) ?: 0) . "\n";
    foreach ($courses as $c) { echo "  {$c->id} {$c->fullname}\n"; }
    exit(0);
}

$after = $DB->get_record('user', ['id' => $user->id], '*');
echo "AFTER:  " . ($after ? state($after) . " deleted={$after->deleted}" : '(record gone)') . "\n";
