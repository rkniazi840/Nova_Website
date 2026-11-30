<?php
/**
 * NOVA Environmental Consulting — form endpoint.
 *
 * Handles two kinds of submission from the public site:
 *
 *   type=enrolment  — a learner asking for access to a qualification / ELP
 *                     programme. This is an APPLICATION, not an account:
 *                     nothing is created on the LMS. NOVA reviews it and, if
 *                     approved, an administrator creates the Moodle account,
 *                     which then emails the login details to the learner.
 *
 *   type=contact    — a general business/service enquiry. No LMS involvement.
 *
 * Both are emailed to NOVA; the sender gets an acknowledgement so they know it
 * arrived. Replies go straight to the sender via Reply-To.
 *
 * Responds with JSON: {"ok":true} or {"ok":false,"error":"..."}.
 */

declare(strict_types=1);

// ---------------------------------------------------------------- settings --
const RECIPIENT   = 'novaconsultingdoha@gmail.com';
const FROM_ADDR   = 'noreply@novaenvironmentaldoha.com';
const FROM_NAME   = 'NOVA Environmental Consulting';
const SITE_NAME   = 'NOVA Environmental Consulting';
const LOG_DIR     = '/home/u249715049/nova-logs';   // outside public_html
const RATE_MAX    = 15;                             // POSTs ...
const RATE_WINDOW = 3600;                           // ... per IP per hour

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function fail(string $msg, int $code = 400): never {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    fail('Method not allowed.', 405);
}

// --------------------------------------------------------------- read body --
$raw = file_get_contents('php://input') ?: '';
$data = [];
if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) { $data = $decoded; }
} else {
    $data = $_POST;
}

/**
 * Read one field, stripped of control characters.
 *
 * Single-line fields lose CR and LF as well. That matters: the name, the
 * programme and the service all end up in the mail SUBJECT, which is a header,
 * so a newline there would let a caller append their own headers (Bcc, and so
 * on) and send mail through this server. Only the message body keeps its line
 * breaks, and it is never used in a header.
 */
function field(array $d, string $k, int $max = 500, bool $multiline = false): string {
    $v = is_string($d[$k] ?? null) ? trim($d[$k]) : '';
    $pattern = $multiline
        ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u'   // keep \t \n \r
        : '/[\x00-\x1F\x7F]/u';                   // strip every control char
    $v = preg_replace($pattern, '', $v) ?? '';
    return mb_substr($v, 0, $max);
}

// Honeypot: a real person never fills a hidden field. Pretend success so bots
// do not learn anything, but send nothing.
if (field($data, 'website') !== '') {
    echo json_encode(['ok' => true]);
    exit;
}

// ------------------------------------------------------------- rate limit ---
// Counted before validation, so a flood of malformed POSTs is throttled too.
// The ceiling is high enough that a real person correcting typos never sees it.
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
if (!is_dir(LOG_DIR)) { @mkdir(LOG_DIR, 0700, true); }
$bucket = LOG_DIR . '/rate-' . md5($ip) . '.json';
$now = time();
$hits = [];
if (is_readable($bucket)) {
    $hits = json_decode((string)file_get_contents($bucket), true) ?: [];
}
$hits = array_values(array_filter($hits, fn($t) => ($now - (int)$t) < RATE_WINDOW));
if (count($hits) >= RATE_MAX) {
    fail('Too many submissions from this connection. Please try again later, or email us directly.', 429);
}
$hits[] = $now;
@file_put_contents($bucket, json_encode($hits), LOCK_EX);

$type      = field($data, 'type', 20) === 'enrolment' ? 'enrolment' : 'contact';
$firstname = field($data, 'firstName', 80);
$lastname  = field($data, 'lastName', 80);
$email     = field($data, 'email', 150);
$phone     = field($data, 'phone', 50);
$country   = field($data, 'country', 80);
$programme = field($data, 'programme', 200);
$service   = field($data, 'service', 100);
$message   = field($data, 'message', 4000, true);   // the only field that keeps line breaks

// --------------------------------------------------------------- validate ---
if ($firstname === '' || $lastname === '') { fail('Please enter your first and last name.'); }
if (!filter_var($email, FILTER_VALIDATE_EMAIL))  { fail('Please enter a valid email address.'); }
if (strlen($email) > 150 || preg_match('/[\r\n]/', $email)) { fail('Invalid email address.'); }
if ($type === 'enrolment' && $programme === '') { fail('Please choose the programme you are applying for.'); }
if ($type === 'contact' && $message === '')     { fail('Please enter a message.'); }

// ------------------------------------------------------------- compose -----
$name = $firstname . ' ' . $lastname;
$when = date('Y-m-d H:i:s T');

if ($type === 'enrolment') {
    $subject = "Enrolment request — {$programme} — {$name}";
    $body  = "NEW ENROLMENT REQUEST (learner applying for LMS access)\n";
    $body .= str_repeat('=', 55) . "\n\n";
    $body .= "Programme : {$programme}\n";
    $body .= "Name      : {$name}\n";
    $body .= "Email     : {$email}\n";
    $body .= "Phone     : " . ($phone !== '' ? $phone : '(not given)') . "\n";
    $body .= "Country   : " . ($country !== '' ? $country : '(not given)') . "\n";
    $body .= "Received  : {$when}\n\n";
    if ($message !== '') { $body .= "Background / notes:\n{$message}\n\n"; }
    $body .= str_repeat('-', 55) . "\n";
    $body .= "NEXT STEP: no account exists yet. If this applicant is approved,\n";
    $body .= "create the Moodle account — Site administration -> Users -> Add a\n";
    $body .= "new user (tick 'Generate password and notify user'), or run:\n\n";
    $body .= "  php ~/nova-tools/create-learner.php \\\n";
    $body .= "      --firstname=\"{$firstname}\" --lastname=\"{$lastname}\" \\\n";
    $body .= "      --email=\"{$email}\" --username=\"\" --courses=\"\"\n";
} else {
    $subject = "Website enquiry — {$name}" . ($service !== '' ? " — {$service}" : '');
    $body  = "NEW WEBSITE ENQUIRY (service / general — no LMS account involved)\n";
    $body .= str_repeat('=', 55) . "\n\n";
    $body .= "Name     : {$name}\n";
    $body .= "Email    : {$email}\n";
    $body .= "Phone    : " . ($phone !== '' ? $phone : '(not given)') . "\n";
    if ($country !== '') { $body .= "Country  : {$country}\n"; }
    if ($service !== '') { $body .= "Interest : {$service}\n"; }
    $body .= "Received : {$when}\n\n";
    $body .= "Message:\n{$message}\n";
}

$fromheader = FROM_NAME . ' <' . FROM_ADDR . '>';
$headers  = "From: {$fromheader}\r\n";
$headers .= 'Reply-To: ' . str_replace(["\r", "\n"], '', $name) . " <{$email}>\r\n";
$headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
$headers .= "X-Mailer: NOVA-site\r\n";

$sent = @mail(RECIPIENT, $subject, $body, $headers, '-f' . FROM_ADDR);

if (!$sent) {
    @file_put_contents(LOG_DIR . '/failed-' . date('Ymd') . '.log',
        "[{$when}] {$type} {$email} — mail() returned false\n" . $body . "\n\n",
        FILE_APPEND | LOCK_EX);
    fail('We could not send your request right now. Please email ' . RECIPIENT . ' directly.', 500);
}

// --------------------------------------------- acknowledgement to the sender -
$acksubject = $type === 'enrolment'
    ? 'We have received your enrolment request — ' . SITE_NAME
    : 'We have received your enquiry — ' . SITE_NAME;

$ackbody  = "Dear {$firstname},\n\n";
if ($type === 'enrolment') {
    $ackbody .= "Thank you for your interest in the following programme:\n\n";
    $ackbody .= "    {$programme}\n\n";
    $ackbody .= "Your request has reached our academic team and is being reviewed.\n";
    $ackbody .= "Please note that no learning account has been created yet.\n\n";
    $ackbody .= "If your application is approved, we will create your account on the\n";
    $ackbody .= "NOVA learning platform and email your username and a one-time\n";
    $ackbody .= "password to this address. You will be asked to choose your own\n";
    $ackbody .= "password the first time you sign in.\n\n";
} else {
    $ackbody .= "Thank you for contacting " . SITE_NAME . ". Your message has reached\n";
    $ackbody .= "our team and we will get back to you shortly.\n\n";
}
$ackbody .= "If you need to reach us in the meantime, write to " . RECIPIENT . ".\n\n";
$ackbody .= "Kind regards,\n" . SITE_NAME . "\n";

$ackheaders  = "From: {$fromheader}\r\n";
$ackheaders .= 'Reply-To: ' . FROM_NAME . ' <' . RECIPIENT . ">\r\n";
$ackheaders .= "Content-Type: text/plain; charset=UTF-8\r\n";
@mail($email, $acksubject, $ackbody, $ackheaders, '-f' . FROM_ADDR);

// Keep a local copy so nothing is ever lost if an inbox filter eats the mail.
@file_put_contents(LOG_DIR . '/submissions-' . date('Ym') . '.log',
    "[{$when}] {$type} | {$name} | {$email} | {$phone} | {$country} | {$programme}{$service}\n",
    FILE_APPEND | LOCK_EX);

echo json_encode(['ok' => true]);
