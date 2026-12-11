<?php
/**
 * Contact form handler for sosocreativeagency.co.za
 * Receives the form as JSON from js/main.js, emails the enquiry to the studio
 * and sends the visitor a confirmation, both as branded HTML emails with a
 * plain-text alternative. Runs on the cPanel host (PHP mail()).
 */

declare(strict_types=1);

date_default_timezone_set('Africa/Johannesburg');

const MAIL_TO   = 'info@sosocreativeagency.co.za';
const MAIL_FROM = 'info@sosocreativeagency.co.za';
const FROM_NAME = 'Soso Creative Agency';
const MAX_PER_HOUR = 5; // per IP, stops the confirmation email being abused as a spam relay
const SITE_URL  = 'https://sosocreativeagency.co.za';

// The form's own options (index.html). Anything else is dropped.
const INTERESTS = ['Branding', 'Website', 'Mobile app', 'UI/UX', 'Marketing', 'Strategy', 'Something weird'];
const BUDGETS   = ['R3k – R10k', 'R10k – R20k', 'R20k – R45k', 'R45k+'];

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

$company   = $company ?: '—';
$first     = explode(' ', $name)[0];

// Interests and budget are echoed back to the visitor, so only the form's own
// options are kept: the confirmation can never carry arbitrary text.
$interestList = array_values(array_intersect(INTERESTS, array_map('trim', explode(',', $interests))));
$interests = $interestList ? implode(', ', $interestList) : '—';
$budget    = in_array($budget, BUDGETS, true) ? $budget : '—';

$encode = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
$e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');

/**
 * Sends a branded HTML email with a plain-text alternative. The logo travels
 * inside the email (inline attachment), so it shows even where remote images
 * are blocked. Falls back to the hosted logo if the file is missing.
 */
function sendMail(string $to, string $subject, string $html, string $text, string $replyTo): bool
{
    $logoPath = __DIR__ . '/assets/email-logo.png';
    $hasLogo = is_readable($logoPath);
    if (!$hasLogo) {
        $html = str_replace('cid:soso-logo', SITE_URL . '/assets/email-logo.png', $html);
    }

    $related = 'rel_' . bin2hex(random_bytes(8));
    $alt     = 'alt_' . bin2hex(random_bytes(8));
    $eol     = "\r\n";

    $body  = "--{$related}{$eol}";
    $body .= "Content-Type: multipart/alternative; boundary=\"{$alt}\"{$eol}{$eol}";
    $body .= "--{$alt}{$eol}";
    $body .= "Content-Type: text/plain; charset=UTF-8{$eol}";
    $body .= "Content-Transfer-Encoding: base64{$eol}{$eol}";
    $body .= chunk_split(base64_encode($text)) . $eol;
    $body .= "--{$alt}{$eol}";
    $body .= "Content-Type: text/html; charset=UTF-8{$eol}";
    $body .= "Content-Transfer-Encoding: base64{$eol}{$eol}";
    $body .= chunk_split(base64_encode($html)) . $eol;
    $body .= "--{$alt}--{$eol}";
    if ($hasLogo) {
        $body .= "--{$related}{$eol}";
        $body .= "Content-Type: image/png; name=\"soso-logo.png\"{$eol}";
        $body .= "Content-Transfer-Encoding: base64{$eol}";
        $body .= "Content-ID: <soso-logo>{$eol}";
        $body .= "Content-Disposition: inline; filename=\"soso-logo.png\"{$eol}{$eol}";
        $body .= chunk_split(base64_encode((string)file_get_contents($logoPath))) . $eol;
    }
    $body .= "--{$related}--{$eol}";

    $headers = implode($eol, [
        'From: =?UTF-8?B?' . base64_encode(FROM_NAME) . '?= <' . MAIL_FROM . '>',
        'Reply-To: ' . $replyTo,
        'MIME-Version: 1.0',
        "Content-Type: multipart/related; boundary=\"{$related}\"; type=\"multipart/alternative\"",
        'X-Mailer: Soso website',
    ]);
    // -f sets the envelope sender to our own mailbox so SPF checks pass.
    return mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . MAIL_FROM);
}

const MONO = "'SFMono-Regular',Menlo,Consolas,'Courier New',monospace";
const SANS = "'Helvetica Neue',Helvetica,Arial,sans-serif";

/** One label/value row for a details table. $valueHtml must already be escaped. */
function row(string $label, string $valueHtml, bool $last = false): string
{
    $border = $last ? '' : 'border-bottom:1px solid #E8E8E8;';
    return '<tr>'
        . '<td style="padding:13px 0;' . $border . 'font:500 11px/1.5 ' . MONO . ';letter-spacing:.1em;text-transform:uppercase;color:#8A8A86;width:140px;vertical-align:top;">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</td>'
        . '<td style="padding:13px 0;' . $border . 'font:15px/1.5 ' . SANS . ';color:#0A0A0A;vertical-align:top;">' . $valueHtml . '</td>'
        . '</tr>';
}

function button(string $href, string $label): string
{
    return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" style="display:inline-block;background:#0A0A0A;color:#FFFFFF;font:600 15px/1 ' . SANS . ';text-decoration:none;padding:16px 28px;border-radius:999px;">'
        . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ' <span style="color:#F4C232;">&rarr;</span></a>';
}

/** Shared branded layout. All arguments must already be escaped. */
function layout(string $preheader, string $eyebrow, string $heading, string $contentHtml): string
{
    $year = date('Y');
    $site = SITE_URL;
    $mono = MONO;
    $sans = SANS;
    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>{$heading}</title>
</head>
<body style="margin:0;padding:0;background:#F5F5F2;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#F5F5F2;">{$preheader}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F5F5F2;">
  <tr><td align="center" style="padding:32px 16px;">
    <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;">

      <tr><td style="background:#FFFFFF;border-radius:16px 16px 0 0;padding:30px 40px 26px;border-bottom:4px solid #DCA800;">
        <a href="{$site}" style="text-decoration:none;"><img src="cid:soso-logo" width="150" height="81" alt="Soso Creative Agency" style="display:block;border:0;width:150px;height:auto;"></a>
      </td></tr>

      <tr><td style="background:#FFFFFF;padding:36px 40px 40px;">
        <p style="margin:0 0 12px;font:500 11px/1.5 {$mono};letter-spacing:.16em;text-transform:uppercase;color:#B38900;">{$eyebrow}</p>
        <h1 style="margin:0 0 20px;font:700 30px/1.15 {$sans};letter-spacing:-.02em;color:#0A0A0A;">{$heading}</h1>
        {$contentHtml}
      </td></tr>

      <tr><td style="background:#0A0A0A;border-radius:0 0 16px 16px;padding:30px 40px;">
        <p style="margin:0 0 6px;font:700 16px/1.4 {$sans};color:#FFFFFF;">Soso Creative Agency</p>
        <p style="margin:0 0 16px;font:14px/1.6 {$sans};color:#8A8A86;">We make brands impossible to ignore. Johannesburg, South Africa.</p>
        <p style="margin:0;font:13px/1.7 {$mono};">
          <a href="tel:+27763101288" style="color:#F4C232;text-decoration:none;">076 310 1288</a>
          <span style="color:#4A4A48;">&nbsp;/&nbsp;</span>
          <a href="mailto:info@sosocreativeagency.co.za" style="color:#F4C232;text-decoration:none;">info@sosocreativeagency.co.za</a>
          <span style="color:#4A4A48;">&nbsp;/&nbsp;</span>
          <a href="{$site}" style="color:#F4C232;text-decoration:none;">sosocreativeagency.co.za</a>
        </p>
      </td></tr>

      <tr><td align="center" style="padding:18px 16px 0;font:11px/1.5 {$mono};letter-spacing:.06em;color:#8A8A86;">&copy; {$year} SOSO CREATIVE AGENCY</td></tr>
    </table>
  </td></tr>
</table>
</body>
</html>
HTML;
}

$sentAt = date('j F Y, H:i');

// 1) Enquiry to the studio (Reply goes straight to the visitor)
$body = "New project enquiry from the website\n\n"
      . "Name: $name\nEmail: $email\nCompany: $company\nInterested in: $interests\nBudget: $budget\n\n"
      . "Message:\n$message\n\nReceived: $sentAt\n";

$studioHtml = layout(
    $e("$name · $interests · $budget"),
    'New project enquiry',
    $e($name) . ' wants to work with you.',
    '<p style="margin:0 0 24px;font:15px/1.6 ' . SANS . ';color:#4A4A48;">Received ' . $e($sentAt) . '. Reply to this email to answer ' . $e($first) . ' directly.</p>'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-top:1px solid #E8E8E8;margin:0 0 28px;">'
    . row('Name', $e($name))
    . row('Email', '<a href="mailto:' . $e($email) . '" style="color:#0A0A0A;">' . $e($email) . '</a>')
    . row('Company', $e($company))
    . row('Interested in', $e($interests))
    . row('Budget', '<span style="display:inline-block;background:#FFF6D6;color:#7A5D00;font:600 13px/1 ' . SANS . ';padding:6px 10px;border-radius:999px;">' . $e($budget) . '</span>', true)
    . '</table>'
    . '<p style="margin:0 0 10px;font:500 11px/1.5 ' . MONO . ';letter-spacing:.1em;text-transform:uppercase;color:#8A8A86;">Project details</p>'
    . '<div style="margin:0 0 32px;padding:20px 22px;background:#F5F5F2;border-left:4px solid #DCA800;border-radius:10px;font:15px/1.65 ' . SANS . ';color:#0A0A0A;">' . nl2br($e($message)) . '</div>'
    . button('mailto:' . $email . '?subject=' . rawurlencode('Re: Your project enquiry'), 'Reply to ' . $first)
);

$sent = sendMail(MAIL_TO, "New project enquiry — $name", $studioHtml, $body, $encode($name) . " <$email>");

if (!$sent) reply(500, false, 'Mail could not be sent.');

// 2) Confirmation to the visitor (failure here doesn't fail the request).
//    Only their own name and values from the form's fixed options are repeated.
$confirm = "Hi $first,\n\n"
         . "Thanks for reaching out to Soso Creative Agency. We've received your project enquiry and will be in touch within 24 hours.\n\n"
         . "Here's what you sent us:\n"
         . "Company: $company\nInterested in: $interests\nBudget: $budget\n\n"
         . "Talk soon,\nThe Soso team\n" . MAIL_TO . "\n";

$steps = [
    ['01', 'We read your brief', 'Someone from the studio goes through your enquiry personally.'],
    ['02', 'A quick discovery call', 'A short chat about your goals, timeline and budget.'],
    ['03', 'Your proposal', 'A clear scope, timeline and quote, so you know exactly what you get.'],
];
$stepsHtml = '';
foreach ($steps as [$n, $title, $desc]) {
    $stepsHtml .= '<tr>'
        . '<td style="width:46px;padding:0 0 18px;vertical-align:top;font:500 13px/1.6 ' . MONO . ';color:#B38900;">' . $n . '</td>'
        . '<td style="padding:0 0 18px;vertical-align:top;font:15px/1.55 ' . SANS . ';color:#0A0A0A;"><strong>' . $e($title) . '</strong><br><span style="color:#6A6A66;font-size:14px;">' . $e($desc) . '</span></td>'
        . '</tr>';
}

$visitorHtml = layout(
    'Thanks, ' . $e($first) . '. We will be in touch within 24 hours.',
    'Enquiry received',
    'Thanks, ' . $e($first) . '.<br><span style="color:#B38900;">Let&rsquo;s make something great.</span>',
    '<p style="margin:0 0 28px;font:16px/1.65 ' . SANS . ';color:#4A4A48;">We&rsquo;ve received your project enquiry and will be in touch within <strong style="color:#0A0A0A;">24 hours</strong>.</p>'
    . '<div style="background:#F5F5F2;border-radius:12px;padding:6px 22px;margin:0 0 32px;">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'
    . row('Company', $e($company))
    . row('Interested in', $e($interests))
    . row('Budget', $e($budget), true)
    . '</table></div>'
    . '<p style="margin:0 0 18px;font:500 11px/1.5 ' . MONO . ';letter-spacing:.16em;text-transform:uppercase;color:#B38900;">What happens next</p>'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 14px;border-top:1px solid #E8E8E8;padding-top:18px;">' . $stepsHtml . '</table>'
    . '<p style="margin:0 0 26px;font:15px/1.6 ' . SANS . ';color:#4A4A48;">In the meantime, take a look at some of our recent work.</p>'
    . button(SITE_URL . '/#work', 'See our work')
);

sendMail($email, 'Thanks — we received your enquiry', $visitorHtml, $confirm, MAIL_TO);

reply(200, true);
