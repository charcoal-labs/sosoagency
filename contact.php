<?php
/**
 * Contact form handler for sosocreativeagency.co.za
 * Receives the form as JSON from js/main.js, emails the enquiry to the studio
 * and sends the visitor a confirmation. Runs on the cPanel host (PHP mail()).
 */

declare(strict_types=1);

const MAIL_TO   = 'info@sosocreativeagency.co.za';
const MAIL_FROM = 'info@sosocreativeagency.co.za';
const FROM_NAME = 'Soso Creative Agency';
const MAX_PER_HOUR = 5; // per IP, stops the confirmation email being abused as a spam relay

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(int $code, bool $ok, string $message = ''): void {
    http_response_code($code);
    echo json_encode(['success' => $ok, 'message' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(405, false, 'Method not allowed');

$in = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($in)) $in = $_POST; // plain form post (no JavaScript)

// Honeypot: bots fill hidden fields. Pretend it worked.
if (!empty($in['_honey'])) reply(200, true);

// Single-line fields: trim, strip control chars (blocks header injection), cap length
$line = fn($v, int $max) => mb_substr(trim(preg_replace('/[\r\n\t\x00-\x1F\x7F]+/u', ' ', (string)($v ?? ''))), 0, $max);

$name      = $line($in['name'] ?? '', 100);
$email     = $line($in['email'] ?? '', 200);
$company   = $line($in['company'] ?? '', 150);
$interests = $line(is_array($in['interest'] ?? null) ? implode(', ', $in['interest']) : ($in['interests'] ?? ''), 300);
$budget    = $line($in['budget'] ?? '', 50);
$message   = mb_substr(trim((string)($in['message'] ?? '')), 0, 5000);

if ($name === '' || $message === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    reply(422, false, 'Please add your name, a valid email and your project details.');
}

// Simple per-IP rate limit, stored in the system temp folder
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rlFile = sys_get_temp_dir() . '/soso_contact_' . hash('sha256', $ip);
$now = time();
$hits = array_filter(
    is_file($rlFile) ? (json_decode((string)file_get_contents($rlFile), true) ?: []) : [],
    fn($t) => is_int($t) && $t > $now - 3600
);
if (count($hits) >= MAX_PER_HOUR) reply(429, false, 'Too many messages. Please try again later or email us directly.');
$hits[] = $now;
@file_put_contents($rlFile, json_encode(array_values($hits)), LOCK_EX);

$company   = $company   ?: '—';
$interests = $interests ?: '—';
$budget    = $budget    ?: '—';
$first     = explode(' ', $name)[0];

$encode = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
$headers = fn(string $replyTo) => implode("\r\n", [
    'From: ' . $encode(FROM_NAME) . ' <' . MAIL_FROM . '>',
    'Reply-To: ' . $replyTo,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'X-Mailer: PHP',
]);
$envelope = '-f' . MAIL_FROM;

// 1) Enquiry to the studio (reply goes straight to the visitor)
$body = "New project enquiry from the website\n\n"
      . "Name: $name\nEmail: $email\nCompany: $company\nInterested in: $interests\nBudget: $budget\n\n"
      . "Message:\n$message\n";
$sent = mail(MAIL_TO, $encode("New project enquiry — $name"), $body, $headers($email), $envelope);

if (!$sent) reply(500, false, 'Mail could not be sent.');

// 2) Confirmation to the visitor (failure here doesn't fail the request)
$confirm = "Hi $first,\n\n"
         . "Thanks for reaching out to Soso Creative Agency. We've received your project enquiry and will be in touch within 24 hours.\n\n"
         . "Here's what you sent us:\n"
         . "Company: $company\nInterested in: $interests\nBudget: $budget\n\n"
         . "$message\n\n"
         . "Talk soon,\nThe Soso team\n" . MAIL_TO . "\n";
@mail($email, $encode('Thanks — we received your enquiry'), $confirm, $headers(MAIL_TO), $envelope);

reply(200, true);
