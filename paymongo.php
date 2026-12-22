<?php
// PayMongo online payments (GCash, Maya, cards, QR Ph...).
// Participants pay on PayMongo's hosted checkout page; the registration becomes Paid automatically:
//   1. PayMongo's webhook calls paymongo_webhook.php (works on a public site such as Railway), and
//   2. when the participant comes back, payment_return.php asks PayMongo for the result (also works on XAMPP).
// Settings (config.php 'paymongo' => [...] or environment variables):
//   PAYMONGO_SECRET_KEY      sk_test_... (test mode) or sk_live_...
//   PAYMONGO_WEBHOOK_SECRET  whsk_... secret of the webhook endpoint (for paymongo_webhook.php)
//   PAYMONGO_METHODS         optional, default "gcash,card" (add paymaya, qrph, grab_pay... if enabled on your account)
//   APP_URL                  optional, e.g. https://your-app.up.railway.app (detected automatically)

function paymongo_config()
{
    static $c = null;
    if ($c !== null) {
        return $c;
    }
    $file = file_exists(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
    $p    = (is_array($file) && isset($file['paymongo']) && is_array($file['paymongo'])) ? $file['paymongo'] : [];
    $env  = function ($name, $default = '') {
        $v = getenv($name);
        return ($v !== false && $v !== '') ? $v : $default;
    };
    $methods = $p['methods'] ?? $env('PAYMONGO_METHODS', 'gcash,card');
    $c = [
        'secret_key'     => trim($p['secret_key']     ?? $env('PAYMONGO_SECRET_KEY')),
        'webhook_secret' => trim($p['webhook_secret'] ?? $env('PAYMONGO_WEBHOOK_SECRET')),
        'methods'        => array_values(array_filter(array_map('trim', is_array($methods) ? $methods : explode(',', $methods)))),
        'api_base'       => rtrim($p['api_base'] ?? $env('PAYMONGO_API_BASE', 'https://api.paymongo.com'), '/'),
        'app_url'        => rtrim($p['app_url'] ?? $env('APP_URL'), '/'),
        // Demo payment mode: a built-in TEST checkout page, no PayMongo account needed.
        'demo'           => in_array(strtolower((string) ($file['payment_demo'] ?? $env('PAYMENT_DEMO', ''))),
                                     ['1', 'true', 'yes', 'on'], true),
    ];
    return $c;
}

function paymongo_enabled()
{
    return paymongo_config()['secret_key'] !== '';
}

// Demo payment mode (PAYMENT_DEMO=1): participants pay on a built-in TEST page and the registration
// becomes Paid automatically. A real PayMongo key always takes over from demo mode.
function payment_demo_enabled()
{
    return !paymongo_enabled() && paymongo_config()['demo'];
}

// Online payment of either kind (PayMongo or demo) is available.
function online_payments_enabled()
{
    return paymongo_enabled() || payment_demo_enabled();
}

// Base address of this app, used for the success / cancel links.
function app_base_url()
{
    $c = paymongo_config();
    if ($c['app_url'] !== '') {
        return $c['app_url'];
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}

// Calls the PayMongo API. Returns [http_code, decoded_json_or_null, error_text].
function paymongo_request($method, $path, $body = null)
{
    $c   = paymongo_config();
    $url = $c['api_base'] . $path;
    $headers = ['Authorization: Basic ' . base64_encode($c['secret_key'] . ':'), 'Accept: application/json'];
    $payload = $body === null ? null : json_encode($body);
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            return [0, null, 'Could not reach PayMongo: ' . $err];
        }
    } else {
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $payload ?? '',
            'timeout' => 20, 'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
        if ($resp === false) {
            return [0, null, 'Could not reach PayMongo.'];
        }
    }
    $json = json_decode((string) $resp, true);
    $err  = null;
    if ($code < 200 || $code >= 300) {
        $err = 'PayMongo error ' . $code . ': ' . ($json['errors'][0]['detail'] ?? substr((string) $resp, 0, 150));
    }
    return [$code, $json, $err];
}

// Creates a hosted checkout for one registration. Returns [checkout_url, error].
function paymongo_create_checkout($reg_id, $user_id)
{
    $r = row("SELECT r.id, r.status, w.title, p.amount, p.payment_status, u.email, u.first_name, u.middle_name, u.last_name, u.phone
              FROM registrations r
              JOIN workshops w ON w.id = r.workshop_id
              JOIN payments p ON p.registration_id = r.id
              JOIN users u ON u.id = r.user_id
              WHERE r.id = ? AND r.user_id = ?", [$reg_id, $user_id]);
    if (!$r || !is_active($r['status']) || $r['payment_status'] !== 'Unpaid' || (float) $r['amount'] <= 0) {
        return [null, "This registration cannot be paid online right now."];
    }

    $base  = app_base_url();
    $attrs = [
        'line_items'           => [[
            'name'     => mb_substr($r['title'], 0, 100),
            'amount'   => (int) round($r['amount'] * 100), // centavos
            'currency' => 'PHP',
            'quantity' => 1,
        ]],
        'success_url'          => $base . '/payment_return.php?reg=' . $r['id'],
        'cancel_url'           => $base . '/payment_return.php?reg=' . $r['id'] . '&cancelled=1',
        'reference_number'     => 'REG-' . $r['id'],
        'description'          => 'Workshop registration #' . $r['id'],
        'billing'              => ['name' => full_name($r['first_name'], $r['middle_name'], $r['last_name']),
                                   'email' => $r['email']],
        'send_email_receipt'   => true,
        'metadata'             => ['registration_id' => (string) $r['id']],
    ];
    [$json, $err] = paymongo_create_session($attrs);
    if ($err || empty($json['data']['attributes']['checkout_url'])) {
        return [null, $err ?: 'PayMongo did not return a checkout page.'];
    }
    q("UPDATE payments SET checkout_session_id = ? WHERE registration_id = ?", [$json['data']['id'], $r['id']]);
    return [$json['data']['attributes']['checkout_url'], null];
}

// Creates a checkout session (POST /v1/checkout_sessions). If PayMongo refuses the list of
// payment methods (a method not enabled on the account), it retries with fewer methods.
// Returns [json, error].
function paymongo_create_session($attrs)
{
    $configured = paymongo_config()['methods'] ?: ['gcash', 'card'];
    $tries = [$configured];
    foreach ([['gcash', 'card'], ['card'], ['gcash']] as $fallback) {
        if (!in_array($fallback, $tries, true)) {
            $tries[] = $fallback;
        }
    }
    $first_err = null;
    foreach ($tries as $methods) {
        $attrs['payment_method_types'] = array_values($methods);
        [$code, $json, $err] = paymongo_request('POST', '/v1/checkout_sessions', ['data' => ['attributes' => $attrs]]);
        if (!$err) {
            return [$json, null];
        }
        $first_err = $first_err ?? $err;
        // Only a 400 (bad request) can be fixed by trying other methods; a wrong key, a network
        // problem or a PayMongo outage will not.
        if ($code !== 400) {
            break;
        }
    }
    return [null, $first_err];
}

// Admin diagnostic: checks the settings and that PayMongo accepts the key, without charging anyone.
// Returns a list of [ok(bool|null), text] lines.
function paymongo_self_test()
{
    $c = paymongo_config();
    $out = [];
    if ($c['secret_key'] === '') {
        if ($c['demo']) {
            $out[] = [true, 'Online payments are ON: participants pay on the payment page and are marked Paid automatically.'];
            return $out;
        }
        $out[] = [false, 'PAYMONGO_SECRET_KEY is not set for this website. In Railway, add it under the WEB service > Variables (not the MySQL service), then redeploy. Or, for testing without PayMongo, add PAYMENT_DEMO = 1.'];
        return $out;
    }
    $prefix = substr($c['secret_key'], 0, 8);
    if (strpos($c['secret_key'], 'sk_test_') === 0) {
        $out[] = [true, 'Secret key found (TEST mode, ' . $prefix . '...). No real money moves.'];
    } elseif (strpos($c['secret_key'], 'sk_live_') === 0) {
        $out[] = [true, 'Secret key found (LIVE mode, ' . $prefix . '...). Real payments.'];
    } else {
        $out[] = [false, 'The secret key should start with sk_test_ or sk_live_ (it starts with "' . $prefix . '"). Did you paste the PUBLIC key (pk_...) instead?'];
    }
    $out[] = [null, 'Payment methods requested: ' . implode(', ', $c['methods'] ?: ['gcash', 'card']) . '.'];
    $out[] = [null, 'Return address for participants: ' . app_base_url() . '/payment_return.php'];
    if (strpos(app_base_url(), 'https://') !== 0 && !preg_match('#^http://(localhost|127\.0\.0\.1)([:/]|$)#', app_base_url())) {
        $out[] = [false, 'The site address is not https. Set APP_URL (e.g. https://your-app.up.railway.app) in the web service Variables.'];
    }

    // A real (unpaid) P100 test checkout: proves the key, the request format and the methods.
    [$json, $err] = paymongo_create_session([
        'line_items'       => [['name' => 'Connection test', 'amount' => 10000, 'currency' => 'PHP', 'quantity' => 1]],
        'success_url'      => app_base_url() . '/admin.php',
        'cancel_url'       => app_base_url() . '/admin.php',
        'reference_number' => 'TEST-' . date('YmdHis'),
        'description'      => 'Connection test from the admin panel (not a real payment)',
    ]);
    if ($err) {
        $out[] = [false, 'PayMongo refused the test checkout: ' . $err];
        if (strpos($err, ' 401') !== false) {
            $out[] = [false, 'A 401 means the key is wrong or has extra spaces. Copy the SECRET key again from PayMongo Dashboard > Developers.'];
        }
    } else {
        $used = $json['data']['attributes']['payment_method_types'] ?? [];
        $out[] = [true, 'PayMongo accepted the key and created a test checkout' . ($used ? ' (methods: ' . implode(', ', $used) . ')' : '') . '. Online payment is working.'];
    }

    if ($c['webhook_secret'] === '') {
        $out[] = [false, 'PAYMONGO_WEBHOOK_SECRET is not set. Payments still turn Paid when participants return to the site or when you press "Check online payments", but not automatically in the background.'];
    } else {
        $out[] = [true, 'Webhook secret found. PayMongo should send events to ' . app_base_url() . '/paymongo_webhook.php'];
    }
    return $out;
}

// Looks for a successful payment inside a checkout session object. Returns [paid(bool), method, payment_id, amount_centavos].
function paymongo_session_paid($session)
{
    $attr = $session['attributes'] ?? [];
    foreach ($attr['payments'] ?? [] as $pay) {
        $pa = $pay['attributes'] ?? [];
        if (($pa['status'] ?? '') === 'paid') {
            $method = $pa['source']['type'] ?? ($pa['payment_method_type'] ?? ($attr['payment_method_used'] ?? 'online'));
            return [true, $method, $pay['id'] ?? '', (int) ($pa['amount'] ?? 0)];
        }
    }
    if (($attr['payment_intent']['attributes']['status'] ?? '') === 'succeeded') {
        return [true, $attr['payment_method_used'] ?? 'online', $attr['payment_intent']['id'] ?? '',
                (int) ($attr['payment_intent']['attributes']['amount'] ?? 0)];
    }
    return [false, null, null, 0];
}

// Marks a registration Paid from a PayMongo checkout session (used by the webhook, the return page and the admin sync).
// Returns a short result: 'paid', 'already', 'not_paid', 'amount_mismatch' or 'not_found'.
function paymongo_apply_session($session)
{
    $sid    = $session['id'] ?? '';
    $attr   = $session['attributes'] ?? [];
    $reg_id = (int) ($attr['metadata']['registration_id'] ?? 0);
    if (!$reg_id && preg_match('/^REG-(\d+)$/', (string) ($attr['reference_number'] ?? ''), $m)) {
        $reg_id = (int) $m[1];
    }
    $pay = row("SELECT registration_id, amount, payment_status, checkout_session_id FROM payments
                WHERE checkout_session_id = ? OR registration_id = ? ORDER BY checkout_session_id = ? DESC LIMIT 1",
               [$sid, $reg_id, $sid]);
    if (!$pay) {
        return 'not_found';
    }
    if ($pay['payment_status'] === 'Paid') {
        return 'already';
    }
    [$paid, $method, $payment_id, $amount] = paymongo_session_paid($session);
    if (!$paid) {
        return 'not_paid';
    }
    // The amount received must cover the fee (PayMongo may add its fee on top when pass_on_fees is used).
    if ($amount > 0 && $amount < (int) round($pay['amount'] * 100)) {
        return 'amount_mismatch';
    }
    $done = q("UPDATE payments SET payment_status = 'Paid', payment_method = ?, reference_number = ?, payment_date = NOW()
               WHERE registration_id = ? AND payment_status != 'Paid'",
              [mb_substr('PayMongo - ' . ucfirst((string) $method), 0, 30), mb_substr($payment_id ?: $sid, 0, 50),
               $pay['registration_id']])->affected_rows;
    return $done ? 'paid' : 'already';
}

// Asks PayMongo for the latest state of a registration's checkout and applies it.
function paymongo_sync_registration($reg_id)
{
    $p = row("SELECT checkout_session_id FROM payments WHERE registration_id = ?", [$reg_id]);
    if (!$p || !$p['checkout_session_id']) {
        return 'not_found';
    }
    [$code, $json, $err] = paymongo_request('GET', '/v1/checkout_sessions/' . rawurlencode($p['checkout_session_id']));
    if ($code === 404) {
        [$code, $json, $err] = paymongo_request('GET', '/v2/checkout_sessions/' . rawurlencode($p['checkout_session_id']));
    }
    if ($err || empty($json['data'])) {
        return 'error';
    }
    return paymongo_apply_session($json['data']);
}
