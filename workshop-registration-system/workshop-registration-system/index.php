<?php
include 'db.php';
require_role('participant');
csrf_check();
include 'portal_logic.php';
?>
<!DOCTYPE html>
<html>
<head>
    <title>Participant Portal - Workshop System</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container">
    <?php include 'notifications_view.php'; ?>
    <div class="topbar">
        <div>Welcome, <strong><?= e($_SESSION['fullname']) ?></strong></div>
        <div class="topbar-right">
            <?= $bell_html ?>
            <a href="logout.php" class="btn-red">Logout</a>
        </div>
    </div>

    <h1>Workshop Registration Portal</h1>
    <p class="subtitle">Register for workshops, submit payment, and print your certificate.</p>

    <?= flash() ?>

    <?= $announcements_html ?>

    <?php include 'portal_view.php'; ?>
</div>
<?= $popup_html ?>
</body>
</html>
