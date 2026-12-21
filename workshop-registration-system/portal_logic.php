<?php
$self = basename($_SERVER['PHP_SELF']);
$user_id = $_SESSION['user_id'];

if (isset($_POST['register_workshop'])) {
    $workshop_id = (int) $_POST['workshop_id'];
    $ws = row("SELECT fee, max_slots, status, event_date FROM workshops WHERE id = ?", [$workshop_id]);

    if (!$ws) {
        redirect($self, "Workshop not found.", "error");
    }
    if ($ws['status'] === 'Cancelled') {
        redirect($self, "This workshop has been cancelled and is no longer open for registration.", "error");
    }
    if ($ws['status'] === 'Done' || $ws['event_date'] < date('Y-m-d')) {
        redirect($self, "This workshop has already been held and is closed for registration.", "error");
    }
    if (row("SELECT id FROM registrations WHERE user_id = ? AND workshop_id = ? AND status != 'Cancelled'", [$user_id, $workshop_id])) {
        redirect($self, "You are already registered for this workshop.", "error");
    }

    $taken  = row("SELECT COUNT(*) AS total FROM registrations WHERE workshop_id = ? AND status IN " . ACTIVE_SQL, [$workshop_id])['total'];
    $status = ($taken < $ws['max_slots']) ? 'Confirmed' : 'Waitlisted';

    q("INSERT INTO registrations (user_id, workshop_id, status) VALUES (?, ?, ?)", [$user_id, $workshop_id, $status]);
    $reg_id = $conn->insert_id;
    log_status($reg_id, null, $status, $status === 'Waitlisted' ? 'Workshop was full when registering.' : 'Registered by participant.');

    if ($ws['fee'] == 0) {
        q("INSERT INTO payments (registration_id, amount, payment_method, payment_status, reference_number, payment_date)
           VALUES (?, 0, 'Free', 'Paid', ?, NOW())", [$reg_id, "FREE-$reg_id"]);
        $msg = "Registration successful! Free workshop automatically marked as Paid.";
    } else {
        q("INSERT INTO payments (registration_id, amount, payment_status) VALUES (?, ?, 'Unpaid')", [$reg_id, $ws['fee']]);
        $msg = "Registration successful! Please click Pay Now to pay the workshop fee.";
    }

    if ($status === 'Waitlisted') {
        $msg = "The workshop is full. You have been added to the waitlist.";
    }
    redirect($self, $msg);
}

// Online payment: send the participant to PayMongo's checkout page. The payment becomes Paid automatically.
if (isset($_POST['pay_online'])) {
    if (!paymongo_enabled()) {
        redirect($self, "Online payment is not set up yet. Please pay in cash at the registrar window.", "error");
    }
    [$checkout_url, $pay_err] = paymongo_create_checkout((int) $_POST['reg_id'], $user_id);
    if ($pay_err) {
        redirect($self, $pay_err, "error");
    }
    header("Location: " . $checkout_url);
    exit;
}

if (isset($_POST['submit_payment'])) {
    $reg_id = (int) $_POST['reg_id'];
    $method = $_POST['payment_method'];
    // With online payment turned on, only cash at the window is entered by hand.
    if (paymongo_enabled() && $method !== 'Cash') {
        redirect($self, "Please use Pay Online for GCash, Maya or card payments.", "error");
    }
    $ref    = trim($_POST['reference_number']);

    $payable = row("SELECT p.id FROM payments p
                    JOIN registrations r ON r.id = p.registration_id
                    WHERE r.id = ? AND r.user_id = ? AND r.status IN " . ACTIVE_SQL . " AND p.payment_status = 'Unpaid'",
                   [$reg_id, $user_id]);

    if (!$payable || $ref === "" || !in_array($method, ['GCash', 'Bank Transfer', 'Cash'], true)) {
        redirect($self, "Unable to process payment.", "error");
    }

    // Not "Paid" yet: the admin must verify the payment first.
    q("UPDATE payments SET payment_status = 'Pending', payment_method = ?, reference_number = ?, payment_date = NOW()
       WHERE registration_id = ? AND payment_status = 'Unpaid'", [$method, $ref, $reg_id]);
    redirect($self, "Payment submitted! Reference: $ref. Please wait for the admin to verify your payment.");
}

// Notifications: mark one / all as read (they are never deleted, so the history stays).
if (isset($_POST['mark_read'])) {
    q("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ? AND user_id = ? AND is_read = 0",
      [(int) $_POST['mark_read'], $user_id]);
    redirect($self);
}
if (isset($_POST['mark_all_read'])) {
    q("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0", [$user_id]);
    redirect($self, "All notifications marked as read.");
}

if (isset($_POST['cancel_id'])) {
    $cancel_id = (int) $_POST['cancel_id'];
    $own = row("SELECT r.id, w.status AS ws_status FROM registrations r JOIN workshops w ON w.id = r.workshop_id
                WHERE r.id = ? AND r.user_id = ?", [$cancel_id, $user_id]);
    if ($own && $own['ws_status'] === 'Done') {
        redirect($self, "This workshop is already done, so the registration can no longer be cancelled.", "error");
    }
    if ($own) {
        cancel_registration($cancel_id, 'Cancelled by participant.');
    }
    redirect($self, "Registration cancelled.");
}

$catalog = rows("
    SELECT w.*, v.venue_name, v.building, v.floor, v.room,
           (SELECT COUNT(*) FROM registrations r WHERE r.workshop_id = w.id AND r.status IN " . ACTIVE_SQL . ") AS taken
    FROM workshops w
    JOIN venues v ON w.venue_id = v.id
    ORDER BY w.event_date ASC");

$my_regs = rows("
    SELECT r.id AS reg_id, r.status, r.attended, r.rescheduled_date, w.title, w.fee, w.event_time, w.status AS ws_status,
           COALESCE(r.rescheduled_date, w.event_date) AS event_date, w.event_date AS original_date,
           v.venue_name, v.building, v.floor, v.room,
           p.payment_status, p.payment_method, p.reference_number
    FROM registrations r
    JOIN workshops w ON r.workshop_id = w.id
    JOIN venues v ON w.venue_id = v.id
    LEFT JOIN payments p ON r.id = p.registration_id
    WHERE r.user_id = ?
    ORDER BY r.id DESC", [$user_id]);
