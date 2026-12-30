<?php
/*
 * Proanalytica — contact form handler (cPanel / PHP mail()).
 * Receives the form from contact.html and emails it to the company inbox.
 * Answers JSON for the JS submit; falls back to a redirect without JS.
 */

$TO        = 'komercijala@proanalytica.com';     // inquiries go to sales; the address shown on the site stays proanalytica@
$FROM      = 'proanalytica@proanalytica.com';   // must be a mailbox on this domain (SPF/DKIM)
$FROM_NAME = 'Proanalytica web sajt';
$MIN_SECONDS = 3;                                // faster submits are treated as bots
$MAX_AGE     = 4 * 3600;                         // a form older than this is treated as stale/replayed
$RATE_SHORT  = [3, 600];                         // max 3 messages per 10 min from one IP
$RATE_DAY    = [8, 86400];                       // max 8 messages per day from one IP
$ALLOWED_HOSTS = ['www.proanalytica.com', 'proanalytica.com'];
date_default_timezone_set('Europe/Belgrade');

$isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest';

function finish($ok, $code, $isAjax, $lang) {
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        if (!$ok) http_response_code($code === 'method' ? 405 : 400);
        echo json_encode(['ok' => $ok, 'error' => $ok ? null : $code]);
    } else {
        $q = $ok ? 'sent=1' : 'error=' . urlencode($code);
        header('Location: contact.html?lang=' . $lang . '&' . $q . '#contact-form', true, 303);
    }
    exit;
}

$lang = (isset($_POST['lang']) && $_POST['lang'] === 'sr') ? 'sr' : 'en';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') finish(false, 'method', $isAjax, $lang);

// --- Spam protection -------------------------------------------------------
// Bots that post straight to send.php (without opening the page) fail checks 2–4.
// Silent rejections answer "ok" so the bot learns nothing.
function spam_exit($isAjax, $lang) { finish(true, null, $isAjax, $lang); }

// 1) honeypot: hidden field that people never see and bots fill in
if (!empty($_POST['website'])) spam_exit($isAjax, $lang);

// 2) the request must come from our own page (browser sends Origin/Referer)
$src = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
$srcHost = strtolower((string) parse_url($src, PHP_URL_HOST));
if (!in_array($srcHost, $ALLOWED_HOSTS, true)) spam_exit($isAjax, $lang);

// 3) timing token set by the page's script: required, not too fast, not too old
$tsRaw = (string) ($_POST['ts'] ?? '');
$chk   = (string) ($_POST['chk'] ?? '');
if (!ctype_digit($tsRaw) || $chk !== strrev($tsRaw) . 'pa') spam_exit($isAjax, $lang);
$age = time() - (int) floor(((int) $tsRaw) / 1000);
if ($age < $MIN_SECONDS || $age > $MAX_AGE) spam_exit($isAjax, $lang);

// 4) rate limit per IP address (small log in the server's temp folder)
$ip = $_SERVER['REMOTE_ADDR'] ?? '0';
$rateFile = rtrim(sys_get_temp_dir(), '/\\') . '/pa_form_' . md5($ip . 'proanalytica');
$now = time();
$hits = @json_decode((string) @file_get_contents($rateFile), true);
if (!is_array($hits)) $hits = [];
$hits = array_values(array_filter($hits, function ($t) use ($now, $RATE_DAY) { return $t > $now - $RATE_DAY[1]; }));
$recent = count(array_filter($hits, function ($t) use ($now, $RATE_SHORT) { return $t > $now - $RATE_SHORT[1]; }));
if ($recent >= $RATE_SHORT[0] || count($hits) >= $RATE_DAY[0]) spam_exit($isAjax, $lang);
$hits[] = $now;
@file_put_contents($rateFile, json_encode($hits), LOCK_EX);

// --- Input -----------------------------------------------------------------
function clean_line($v, $max) {
    $v = trim((string) $v);
    $v = str_replace(["\r", "\n", "%0a", "%0d"], ' ', $v);   // no header injection
    return mb_substr($v, 0, $max, 'UTF-8');
}
$name    = clean_line($_POST['name'] ?? '', 120);
$email   = clean_line($_POST['email'] ?? '', 160);
$org     = clean_line($_POST['organisation'] ?? '', 160);
$message = trim((string) ($_POST['message'] ?? ''));
$message = mb_substr($message, 0, 5000, 'UTF-8');

if ($name === '' || $message === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    finish(false, 'invalid', $isAjax, $lang);
}
// 5) no links: real enquiries don't need them, phishing/spam always has them
$linkRe = '#(https?://|www\.|\b[a-z0-9-]+\.(com|net|org|info|xyz|top|site|online|ru|cn|io|cc|app|link|click|shop)(/|\b))#i';
if (preg_match($linkRe, $name . ' ' . $org)) spam_exit($isAjax, $lang);
if (preg_match($linkRe, preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', ' ', $message))) {
    finish(false, 'links', $isAjax, $lang);   // tell a real person why
}

// --- Compose ---------------------------------------------------------------
// Sent as multipart (HTML + plain text) so that Outlook replies in HTML
// and keeps the company signature and formatting.
$subject = 'Upit sa sajta – ' . $name;
$sentAt  = date('d.m.Y. H:i');
$orgTxt  = ($org !== '' ? $org : '—');

// plain-text part (fallback)
$text  = "Nova poruka sa kontakt forme na www.proanalytica.com\n";
$text .= "------------------------------------------------------\n\n";
$text .= "Ime i prezime: $name\n";
$text .= "E-pošta:       $email\n";
$text .= "Organizacija:  $orgTxt\n";
$text .= "Jezik sajta:   " . strtoupper($lang) . "\n";
$text .= "Vreme:         $sentAt\n\n";
$text .= "Poruka:\n$message\n\n";
$text .= "------------------------------------------------------\n";
$text .= "Odgovorom na ovaj mejl odgovarate direktno pošiljaocu.\n";

// HTML part
function h($v) { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
$row = function ($label, $value) {
    return '<tr><td style="padding:6px 16px 6px 0;color:#5b6770;white-space:nowrap;vertical-align:top;">' . $label . '</td>'
         . '<td style="padding:6px 0;color:#17242c;">' . $value . '</td></tr>';
};
$html  = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head>';
$html .= '<body style="margin:0;padding:0;font-family:Calibri,Arial,Helvetica,sans-serif;font-size:11pt;color:#17242c;">';
$html .= '<div style="max-width:640px;">';
$html .= '<p style="margin:0 0 12px 0;color:#00807F;font-weight:bold;">Nova poruka sa kontakt forme na www.proanalytica.com</p>';
$html .= '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-family:Calibri,Arial,Helvetica,sans-serif;font-size:11pt;">';
$html .= $row('Ime i prezime:', '<b>' . h($name) . '</b>');
$html .= $row('E-pošta:', '<a href="mailto:' . h($email) . '" style="color:#00807F;">' . h($email) . '</a>');
$html .= $row('Organizacija:', h($orgTxt));
$html .= $row('Jezik sajta:', strtoupper($lang));
$html .= $row('Vreme:', $sentAt);
$html .= '</table>';
$html .= '<p style="margin:16px 0 6px 0;color:#5b6770;">Poruka:</p>';
$html .= '<div style="padding:12px 14px;background:#f3f2ee;border-left:3px solid #00807F;">' . nl2br(h($message)) . '</div>';
$html .= '<p style="margin:16px 0 0 0;font-size:9pt;color:#8a949a;">Odgovorom na ovaj mejl odgovarate direktno pošiljaocu.</p>';
$html .= '</div></body></html>';

$boundary = 'pa_' . bin2hex(random_bytes(12));
$body  = "--$boundary\r\n";
$body .= "Content-Type: text/plain; charset=UTF-8\r\n";
$body .= "Content-Transfer-Encoding: base64\r\n\r\n";
$body .= chunk_split(base64_encode($text)) . "\r\n";
$body .= "--$boundary\r\n";
$body .= "Content-Type: text/html; charset=UTF-8\r\n";
$body .= "Content-Transfer-Encoding: base64\r\n\r\n";
$body .= chunk_split(base64_encode($html)) . "\r\n";
$body .= "--$boundary--\r\n";

$encSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
$encFrom    = '=?UTF-8?B?' . base64_encode($FROM_NAME) . '?=';
$headers  = "From: $encFrom <$FROM>\r\n";
$headers .= "Reply-To: $email\r\n";
$headers .= "MIME-Version: 1.0\r\n";
$headers .= "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n";
$headers .= "X-Mailer: Proanalytica contact form\r\n";

$sent = @mail($TO, $encSubject, $body, $headers, '-f' . $FROM);

finish($sent, $sent ? null : 'mail', $isAjax, $lang);
