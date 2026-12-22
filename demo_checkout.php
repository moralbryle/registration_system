<?php
// DEMO payment page (only when PAYMENT_DEMO=1 and no PayMongo key is set).
// A TEST checkout for demonstrations: no real money moves. Paying here marks the registration
// Paid automatically, the same way a confirmed PayMongo payment would.
include 'db.php';

if (!isset($_SESSION['user_id'])) {
    redirect("login.php");
}
$home = $_SESSION['role'] === 'admin' ? "admin.php" : "index.php";
if (!payment_demo_enabled()) {
    redirect($home, "Online payment is not available right now.", "error");
}

$reg_id = (int) ($_GET['reg'] ?? 0);
$token  = (string) ($_GET['t'] ?? '');
$r = row("SELECT r.id, r.status, w.title, w.event_date, w.event_time, p.amount, p.payment_status, p.checkout_session_id
          FROM registrations r
          JOIN workshops w ON w.id = r.workshop_id
          JOIN payments p ON p.registration_id = r.id
          WHERE r.id = ? AND r.user_id = ?", [$reg_id, $_SESSION['user_id']]);

if (!$r || $token === '' || !hash_equals((string) $r['checkout_session_id'], $token)) {
    redirect($home, "This payment link is not valid anymore. Please click Pay Now again.", "error");
}
if ($r['payment_status'] === 'Paid') {
    redirect($home, "This registration is already paid.");
}
if (!is_active($r['status']) || $r['payment_status'] !== 'Unpaid') {
    redirect($home, "This registration cannot be paid online right now.", "error");
}

$methods = ['GCash' => 'GCash', 'Maya' => 'Maya', 'Card' => 'Credit / Debit Card'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['cancel'])) {
        redirect($home, "Payment was not completed. You can click Pay Now again anytime.", "error");
    }
    $method = $_POST['method'] ?? '';
    if (!isset($methods[$method])) {
        redirect("demo_checkout.php?reg=$reg_id&t=" . urlencode($token), "Please choose a payment method.", "error");
    }
    $ref  = 'PAY-' . strtoupper(bin2hex(random_bytes(4)));
    $done = q("UPDATE payments SET payment_status = 'Paid', payment_method = ?, reference_number = ?, payment_date = NOW()
               WHERE registration_id = ? AND payment_status = 'Unpaid' AND checkout_session_id = ?",
              ['Online - ' . $method, $ref, $reg_id, $token])->affected_rows;
    if (!$done) {
        redirect($home, "This registration could not be paid (it may have been paid already).", "error");
    }
    redirect($home, "Payment received. Reference: $ref. Your registration is now Paid.");
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Payment - Workshop System</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="demo-pay">
    <div class="demo-card">
        <p class="subtitle" style="margin:0 0 4px;">Workshop Registration System</p>
        <h2 style="margin:0 0 18px;">Payment</h2>

        <?= flash() ?>

        <div class="demo-summary">
            <div>
                <strong><?= e($r['title']) ?></strong><br>
                <small class="muted"><?= e(fmt_schedule($r['event_date'], $r['event_time'])) ?> &middot; Registration #<?= $r['id'] ?></small>
            </div>
            <div class="demo-amount">&#8369;<?= number_format($r['amount'], 2) ?></div>
        </div>

        <form method="POST">
            <?= csrf_field() ?>
            <label>Payment Method</label>
            <div class="demo-methods">
                <?php $first = true; foreach ($methods as $key => $label): ?>
                    <label class="demo-method">
                        <input type="radio" name="method" value="<?= $key ?>" <?= $first ? 'checked' : '' ?>>
                        <span><?= e($label) ?></span>
                    </label>
                <?php $first = false; endforeach; ?>
            </div>

            <button type="submit" name="pay" value="1" class="btn-green demo-pay-btn">Pay &#8369;<?= number_format($r['amount'], 2) ?></button>
            <button type="submit" name="cancel" value="1" class="btn-red btn-full" formnovalidate>Cancel</button>
        </form>

    </div>
</div>
</body>
</html>
