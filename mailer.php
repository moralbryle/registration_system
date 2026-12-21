<?php
// Sends plain-text emails. Two ways to send (set in config.php or environment variables):
//   driver "smtp"  - any SMTP server, e.g. Gmail with an App Password (works on XAMPP).
//   driver "brevo" - Brevo's HTTPS email API. Use this on Railway: Railway blocks SMTP
//                    ports on the Free / Trial / Hobby plans, but HTTPS is allowed.
// If no driver is set, emails are marked Failed ("Email is not set up") and can be retried later.

function mail_config()
{
    static $c = null;
    if ($c !== null) {
        return $c;
    }
    $file = file_exists(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
    $m    = (is_array($file) && isset($file['mail']) && is_array($file['mail'])) ? $file['mail'] : [];
    $env  = function ($name, $default = '') {
        $v = getenv($name);
        return ($v !== false && $v !== '') ? $v : $default;
    };
    $c = [
        'driver'    => strtolower($m['driver']    ?? $env('MAIL_DRIVER')),
        'from'      => $m['from']                 ?? $env('MAIL_FROM'),
        'from_name' => $m['from_name']            ?? $env('MAIL_FROM_NAME', 'Workshop Secretariat'),
        'host'      => $m['host']                 ?? $env('SMTP_HOST'),
        'port'      => (int) ($m['port']          ?? $env('SMTP_PORT', 587)),
        'user'      => $m['user']                 ?? $env('SMTP_USER'),
        'pass'      => $m['pass']                 ?? $env('SMTP_PASS'),
        'secure'    => strtolower($m['secure']    ?? $env('SMTP_SECURE', 'tls')), // tls, ssl or none
        'api_key'   => $m['api_key']              ?? $env('BREVO_API_KEY'),
    ];
    return $c;
}

// $messages: list of ['to' => email, 'name' => name, 'subject' => ..., 'body' => ...]
// Returns one result per message, same keys: ['ok' => bool, 'error' => string|null]
function mail_send_batch(array $messages)
{
    $c = mail_config();
    $results = [];

    if ($c['driver'] === '' || $c['from'] === '') {
        foreach ($messages as $k => $msg) {
            $results[$k] = ['ok' => false, 'error' => 'Email is not set up yet (no MAIL_DRIVER / MAIL_FROM). See README > Email.'];
        }
        return $results;
    }

    if ($c['driver'] === 'brevo') {
        foreach ($messages as $k => $msg) {
            $err = null;
            $ok  = brevo_send($c, $msg, $err);
            $results[$k] = ['ok' => $ok, 'error' => $err];
        }
        return $results;
    }

    if ($c['driver'] === 'smtp') {
        $err = null;
        $fp  = smtp_open($c, $err);
        foreach ($messages as $k => $msg) {
            if (!$fp) {
                $results[$k] = ['ok' => false, 'error' => $err];
                continue;
            }
            $one = null;
            $ok  = smtp_send_one($fp, $c, $msg, $one);
            $results[$k] = ['ok' => $ok, 'error' => $one];
        }
        if ($fp) {
            @fwrite($fp, "QUIT\r\n");
            @fclose($fp);
        }
        return $results;
    }

    foreach ($messages as $k => $msg) {
        $results[$k] = ['ok' => false, 'error' => "Unknown MAIL_DRIVER \"{$c['driver']}\" (use smtp or brevo)."];
    }
    return $results;
}

// ---------- Brevo HTTPS API ----------
function brevo_send($c, $msg, &$err)
{
    if ($c['api_key'] === '') {
        $err = 'BREVO_API_KEY is not set.';
        return false;
    }
    $payload = json_encode([
        'sender'      => ['name' => $c['from_name'], 'email' => $c['from']],
        'to'          => [['email' => $msg['to'], 'name' => $msg['name']]],
        'subject'     => $msg['subject'],
        'textContent' => $msg['body'],
    ]);
    $headers = ['api-key: ' . $c['api_key'], 'Content-Type: application/json', 'Accept: application/json'];
    $url     = 'https://api.brevo.com/v3/smtp/email';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            $err = 'Could not reach Brevo: ' . $cerr;
            return false;
        }
    } else {
        $ctx  = stream_context_create(['http' => [
            'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $payload,
            'timeout' => 15, 'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $mm)) {
            $code = (int) $mm[1];
        }
        if ($resp === false) {
            $err = 'Could not reach Brevo.';
            return false;
        }
    }
    if ($code >= 200 && $code < 300) {
        return true;
    }
    $data = json_decode((string) $resp, true);
    $err  = "Brevo error $code: " . ($data['message'] ?? substr((string) $resp, 0, 150));
    return false;
}

// ---------- SMTP ----------
function smtp_read($fp)
{
    $data = '';
    while (($line = fgets($fp, 515)) !== false) {
        $data .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') {
            break;
        }
    }
    return $data;
}

function smtp_expect($fp, array $codes, &$err)
{
    $resp = smtp_read($fp);
    if (!in_array((int) substr($resp, 0, 3), $codes, true)) {
        $err = 'Mail server: ' . (trim($resp) !== '' ? trim($resp) : 'no response (timeout)');
        return false;
    }
    return true;
}

function smtp_cmd($fp, $cmd, array $codes, &$err)
{
    fwrite($fp, $cmd . "\r\n");
    return smtp_expect($fp, $codes, $err);
}

function smtp_open($c, &$err)
{
    if ($c['host'] === '') {
        $err = 'SMTP_HOST is not set.';
        return null;
    }
    $remote = ($c['secure'] === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $c['port'];
    $fp = @stream_socket_client($remote, $errno, $errstr, 10);
    if (!$fp) {
        $err = "Cannot connect to {$c['host']}:{$c['port']} ($errstr). On Railway Hobby, SMTP is blocked - use MAIL_DRIVER=brevo.";
        return null;
    }
    stream_set_timeout($fp, 20);
    $ehlo = 'EHLO ' . (gethostname() ?: 'localhost');
    if (!smtp_expect($fp, [220], $err) || !smtp_cmd($fp, $ehlo, [250], $err)) {
        fclose($fp);
        return null;
    }
    if ($c['secure'] === 'tls') {
        if (!smtp_cmd($fp, 'STARTTLS', [220], $err)) {
            fclose($fp);
            return null;
        }
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            $err = 'Could not start a secure (TLS) connection with the mail server.';
            fclose($fp);
            return null;
        }
        if (!smtp_cmd($fp, $ehlo, [250], $err)) {
            fclose($fp);
            return null;
        }
    }
    if ($c['user'] !== '') {
        if (!smtp_cmd($fp, 'AUTH LOGIN', [334], $err)
            || !smtp_cmd($fp, base64_encode($c['user']), [334], $err)
            || !smtp_cmd($fp, base64_encode($c['pass']), [235], $err)) {
            $err = 'Login to the mail server failed. ' . $err;
            fclose($fp);
            return null;
        }
    }
    return $fp;
}

function mime_header($text)
{
    return '=?UTF-8?B?' . base64_encode($text) . '?=';
}

function smtp_send_one($fp, $c, $msg, &$err)
{
    $to = str_replace(["\r", "\n", '<', '>'], '', $msg['to']);
    if (!smtp_cmd($fp, 'MAIL FROM:<' . $c['from'] . '>', [250], $err)
        || !smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251], $err)
        || !smtp_cmd($fp, 'DATA', [354], $err)) {
        smtp_cmd($fp, 'RSET', [250], $ignore);
        return false;
    }
    $headers = [
        'Date: ' . date('r'),
        'From: ' . mime_header($c['from_name']) . ' <' . $c['from'] . '>',
        'To: ' . mime_header($msg['name']) . ' <' . $to . '>',
        'Subject: ' . mime_header($msg['subject']),
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
    ];
    $data = implode("\r\n", $headers) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($msg['body']), 76, "\r\n")) . "\r\n.";
    if (!smtp_cmd($fp, $data, [250], $err)) {
        smtp_cmd($fp, 'RSET', [250], $ignore);
        return false;
    }
    return true;
}
