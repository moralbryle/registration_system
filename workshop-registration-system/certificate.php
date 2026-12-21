<?php
include 'db.php';

if (!isset($_SESSION['user_id'])) {
    redirect("login.php");
}

$id = (int) ($_GET['id'] ?? 0);

$data = row("SELECT r.user_id, r.status, r.attended, u.first_name, u.middle_name, u.last_name, w.title,
                    COALESCE(r.rescheduled_date, w.event_date) AS event_date, w.instructor, p.payment_status
             FROM registrations r
             JOIN users u ON r.user_id = u.id
             JOIN workshops w ON r.workshop_id = w.id
             LEFT JOIN payments p ON r.id = p.registration_id
             WHERE r.id = ?", [$id]);

$allowed = $data
    && ($_SESSION['role'] === 'admin' || $data['user_id'] == $_SESSION['user_id'])
    && certificate_ready($data['status'], $data['payment_status'], $data['event_date'], $data['attended']);

if (!$allowed) {
    die("Certificate is not available yet. It is released after the workshop date once the admin verifies your attendance.");
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Certificate of Completion</title>
    <style>
        body { font-family: Georgia, serif; background: #eee; text-align: center; padding: 40px; }
        .cert { background: #fff; border: 6px solid #333; padding: 50px; max-width: 750px; margin: auto; }
        h1 { font-size: 32px; letter-spacing: 2px; }
        .name { font-size: 28px; font-weight: bold; border-bottom: 2px solid #000; display: inline-block; padding: 5px 25px; margin: 15px 0; }
        .sign { display: flex; justify-content: space-around; margin-top: 60px; font-family: Arial, sans-serif; font-size: 14px; }
        .line { border-top: 1px solid #000; width: 180px; margin: auto; padding-top: 5px; }
        .print-btn { float: right; padding: 8px 14px; cursor: pointer; }
        @media print { .print-btn { display: none; } body { background: #fff; } }
    </style>
</head>
<body>
<div class="cert">
    <button class="print-btn" onclick="window.print()">Print Certificate</button>
    <h1>CERTIFICATE OF COMPLETION</h1>
    <p>This is proudly presented to</p>
    <div class="name"><?= e(full_name($data['first_name'], $data['middle_name'], $data['last_name'])) ?></div>
    <p>For successfully completing the workshop</p>
    <h2><?= e($data['title']) ?></h2>
    <p>Held on <?= date("F d, Y", strtotime($data['event_date'])) ?></p>

    <div class="sign">
        <div class="line"><strong><?= e($data['instructor']) ?></strong><br>Instructor</div>
        <div class="line"><strong>Workshop Coordinator</strong><br>Authorized Signature</div>
    </div>
</div>
</body>
</html>
