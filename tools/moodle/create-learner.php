<?php
/**
 * NOVA LMS — create an approved learner account.
 *
 * Self-registration is OFF by policy. A learner account exists only because an
 * administrator approved the request and ran this (or used the Moodle UI).
 * The learner receives their username and a one-time password by email and is
 * forced to change it at first login, so no one but the learner knows it.
 *
 * Usage (on the Hostinger shell):
 *   php create-learner.php --firstname="Ali" --lastname="Khan" \
 *       --email="ali@example.com" --username="ali.khan" --courses="3,5"
 *
 *   --courses is optional; comma-separated course IDs to enrol the learner on
 *             as a student. Omit to create the account without any enrolment.
 *   --moodle  overrides the Moodle root if it ever moves.
 *   --dry-run validates everything and reports, but writes nothing.
 */

define('CLI_SCRIPT', true);

$defaults = [
    'moodle'    => '/home/u249715049/domains/novaenvironmentaldoha.com/public_html/lms',
    'firstname' => null, 'lastname' => null, 'email' => null,
    'username'  => null, 'courses'  => '',   'dry-run' => false, 'help' => false,
];
$opts = $defaults;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z\-]+)(?:=(.*))?$/', $arg, $m)) {
        $opts[$m[1]] = $m[2] ?? true;
    }
}

if ($opts['help'] || !$opts['firstname'] || !$opts['lastname'] || !$opts['email'] || !$opts['username']) {
    fwrite(STDERR, "Usage: php create-learner.php --firstname=.. --lastname=.. --email=.. --username=.. [--courses=3,5] [--dry-run]\n");
    exit(1);
}

require($opts['moodle'] . '/config.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/lib/enrollib.php');

$username = core_text::strtolower(trim($opts['username']));
$email    = trim($opts['email']);

// --- validate before touching anything -------------------------------------
if (!validate_email($email)) {
    fwrite(STDERR, "ERROR: '{$email}' is not a valid email address.\n"); exit(1);
}
if ($DB->record_exists('user', ['username' => $username, 'mnethostid' => $CFG->mnet_localhost_id, 'deleted' => 0])) {
    fwrite(STDERR, "ERROR: username '{$username}' already exists.\n"); exit(1);
}
if (empty($CFG->allowaccountssameemail)
        && $DB->record_exists_select('user', 'LOWER(email) = LOWER(?) AND deleted = 0', [$email])) {
    fwrite(STDERR, "ERROR: an account already uses '{$email}'.\n"); exit(1);
}

$courseids = array_filter(array_map('trim', explode(',', (string)$opts['courses'])), 'strlen');
$courses = [];
foreach ($courseids as $cid) {
    $c = $DB->get_record('course', ['id' => (int)$cid], 'id, fullname');
    if (!$c) { fwrite(STDERR, "ERROR: course id {$cid} does not exist.\n"); exit(1); }
    $courses[] = $c;
}

echo "About to create:\n";
echo "  username : {$username}\n";
echo "  name     : {$opts['firstname']} {$opts['lastname']}\n";
echo "  email    : {$email}\n";
echo "  courses  : " . ($courses ? implode(', ', array_map(fn($c) => "{$c->id} ({$c->fullname})", $courses)) : '(none)') . "\n";

if ($opts['dry-run']) { echo "\n--dry-run: nothing written.\n"; exit(0); }

// --- create ----------------------------------------------------------------
$u = (object)[
    'username'     => $username,
    'email'        => $email,
    'firstname'    => trim($opts['firstname']),
    'lastname'     => trim($opts['lastname']),
    'auth'         => 'manual',
    'confirmed'    => 1,
    'mnethostid'   => $CFG->mnet_localhost_id,
    'policyagreed' => 1,
    'password'     => '',
];
$u->id = user_create_user($u, false, true);
echo "\nCREATED user id={$u->id}\n";

// Learner must set their own password on first login.
set_user_preference('auth_forcepasswordchange', 1, $u->id);

$user = $DB->get_record('user', ['id' => $u->id], '*', MUST_EXIST);
echo setnew_password_and_mail($user)
    ? "EMAILED username + one-time password to {$user->email}\n"
    : "WARNING: the login-details email FAILED to send — check SMTP settings.\n";

// --- enrol -----------------------------------------------------------------
if ($courses) {
    $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
    foreach ($courses as $c) {
        enrol_try_internal_enrol($c->id, $user->id, $studentrole->id);
        $ok = is_enrolled(context_course::instance($c->id), $user->id);
        echo "ENROLLED on {$c->id} '{$c->fullname}': " . ($ok ? 'OK' : 'FAILED') . "\n";
    }
}
echo "Done.\n";
