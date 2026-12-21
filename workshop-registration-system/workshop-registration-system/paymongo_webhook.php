<?php
// PayMongo calls this page when a checkout is paid (event: checkout_session.payment.paid).
// Register it in the PayMongo Dashboard > Developers > Webhooks as:  https://<your-site>/paymongo_webhook.php
// Every request is checked with the Paymongo-Signature header, so nobody else can mark a payment as Paid.
include 'db.php';
require_once __DIR__ . '/paymongo.php';

header('Content-Type: application/json');

function webhook_reply($code, $msg)
{
    http_response_code($code);
    echo json_encode(['message' => $msg]);
    exit;
}

$raw    = file_get_contents('php://input');
$secret = paymongo_config()['webhook_secret'];
if ($secret === '') {
    webhook_reply(500, 'PAYMONGO_WEBHOOK_SECRET is not set.');
}

// Paymongo-Signature: t=<timestamp>,te=<test signature>,li=<live signature>
$parts = [];
foreach (explode(',', $_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? '') as $piece) {
    $kv = explode('=', trim($piece), 2);
    if (count($kv) === 2) {
        $parts[$kv[0]] = $kv[1];
    }
}
$event = json_decode($raw, true);
$attr  = $event['data']['attributes'] ?? [];
$live  = !empty($attr['livemode']);
$given = $live ? ($parts['li'] ?? '') : ($parts['te'] ?? '');
$expected = hash_hmac('sha256', ($parts['t'] ?? '') . '.' . $raw, $secret);

if (!isset($parts['t']) || $given === '' || !hash_equals($expected, $given)) {
    webhook_reply(401, 'Invalid signature.');
}
// Ignore very old deliveries (replays).
if (abs(time() - (int) $parts['t']) > 60 * 60 * 24) {
    webhook_reply(400, 'Old event.');
}

if (($attr['type'] ?? '') !== 'checkout_session.payment.paid') {
    webhook_reply(200, 'Ignored event.');
}

$result = paymongo_apply_session($attr['data'] ?? []);
// 200 for everything we handled (even "already paid"), so PayMongo stops retrying.
webhook_reply(200, 'Result: ' . $result);
