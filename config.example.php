<?php
// Copy this file to config.php and fill in your hosting's database details.
// config.php is ignored by git, so your password is never uploaded to GitHub.
return [
    'host' => 'localhost',
    'user' => 'your_db_user',
    'pass' => 'your_db_password',
    'name' => 'your_db_name',
    'port' => 3306,

    // Email notifications (workshop cancellations / reschedules). Pick ONE driver.
    // Leave 'driver' empty to turn email off: notifications still appear in the system,
    // and emails are marked Failed so you can retry them after setting this up.
    'mail' => [
        'driver'    => 'smtp',                       // 'smtp' (XAMPP / local) or 'brevo' (Railway)
        'from'      => 'your.address@gmail.com',     // sender address
        'from_name' => 'Workshop Secretariat',

        // driver 'smtp' - e.g. Gmail: turn on 2-Step Verification, create an App Password,
        // and paste that 16-character App Password here (not your normal Gmail password).
        'host'      => 'smtp.gmail.com',
        'port'      => 587,
        'secure'    => 'tls',                        // tls (port 587), ssl (port 465) or none
        'user'      => 'your.address@gmail.com',
        'pass'      => 'your-app-password',

        // driver 'brevo' - Brevo API key (Brevo dashboard > SMTP & API > API Keys).
        // 'from' must be a sender you verified in Brevo.
        'api_key'   => '',
    ],

    // Demo payment mode, for testing without a PayMongo account: participants pay on a built-in
    // TEST page and are marked Paid automatically (no real money). Same as PAYMENT_DEMO=1 on Railway.
    // A PayMongo secret key below always takes over from demo mode.
    'payment_demo' => false,

    // Online payments with PayMongo (GCash, Maya, cards, QR Ph). Leave 'secret_key' empty to turn it off:
    // participants then use the manual GCash / bank / cash form and the admin verifies payments by hand.
    // Keys: PayMongo Dashboard > Developers. Use the TEST keys (sk_test_...) for your demo: no real money moves.
    'paymongo' => [
        'secret_key'     => '',                        // sk_test_... or sk_live_...
        'webhook_secret' => '',                        // whsk_... from the webhook you add for paymongo_webhook.php
        'methods'        => 'gcash,card',              // add paymaya, qrph... only if enabled on your account
    ],
];
