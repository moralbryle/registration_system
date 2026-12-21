<?php
// Participants land here after PayMongo's checkout page (paid or cancelled).
// We ask PayMongo for the result, so the payment is confirmed even where webhooks can't reach (e.g. XAMPP).
include 'db.php';
require_once __DIR__ . '/paymongo.php';

if (!isset($_SESSION['user_id'])) {
    redirect("login.php");
}
$home   = $_SESSION['role'] === 'admin' ? "admin.php" : "index.php";
$reg_id = (int) ($_GET['reg'] ?? 0);

$own = row("SELECT r.id, p.payment_status FROM registrations r JOIN payments p ON p.registration_id = r.id
            WHERE r.id = ? AND r.user_id = ?", [$reg_id, $_SESSION['user_id']]);
if (!$own) {
    redirect($home, "Registration not found.", "error");
}
if ($own['payment_status'] === 'Paid') {
    redirect($home, "Payment received. Thank you! Your registration is paid.");
}
if (isset($_GET['cancelled'])) {
    redirect($home, "Payment was not completed. You can click Pay Now again anytime.", "error");
}

$result = paymongo_sync_registration($reg_id);
if ($result === 'paid' || $result === 'already') {
    redirect($home, "Payment received. Thank you! Your registration is now Paid.");
}
if ($result === 'amount_mismatch') {
    redirect($home, "Your payment was received but the amount does not match the fee. Please contact the Workshop Secretariat.", "error");
}
redirect($home, "We are still waiting for PayMongo to confirm your payment. It will show as Paid automatically once confirmed.", "error");
