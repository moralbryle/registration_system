<?php
// One-time page: adds 20 paid sample participants per workshop by running
// add_20_participants_per_workshop.sql on the website's own database.
// Admin only. DELETE THIS FILE (and the .sql file) from GitHub after using it.
include 'db.php';
require_role('admin');

$file = __DIR__ . '/add_20_participants_per_workshop.sql';
$log = [];
$result = [];
$failed = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!is_file($file)) {
        $failed = true;
        $log[] = 'add_20_participants_per_workshop.sql was not found. Upload it to GitHub next to this file.';
    } else {
        // Remove comment lines, then split into single statements.
        $sql = preg_replace('/^\s*--.*$/m', '', file_get_contents($file));
        $statements = array_filter(array_map('trim', explode(';', $sql)), 'strlen');
        $n = 0;
        foreach ($statements as $stmt) {
            $n++;
            try {
                $res = $conn->query($stmt);
                if ($res instanceof mysqli_result) {
                    $result = $res->fetch_all(MYSQLI_ASSOC);
                    $res->free();
                } else {
                    $log[] = "Step $n done (" . $conn->affected_rows . " rows).";
                }
            } catch (mysqli_sql_exception $ex) {
                $failed = true;
                $log[] = "Step $n FAILED: " . $ex->getMessage();
                break;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Add Sample Participants</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .runbox { max-width: 900px; margin: 40px auto; background: #fff; padding: 28px; border-radius: 12px; }
        .runbox table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        .runbox th, .runbox td { border: 1px solid #ddd; padding: 6px 8px; text-align: left; font-size: 14px; }
        .ok { color: #15803d; } .bad { color: #b91c1c; }
    </style>
</head>
<body>
<div class="runbox">
    <h2>Add 20 Paid Participants per Workshop</h2>

    <?php if ($_SERVER['REQUEST_METHOD'] !== 'POST'): ?>
        <p>This adds 20 sample participants to every workshop, all registered and paid.
           Running it again will not create duplicates.</p>
        <form method="post">
            <?= csrf_field() ?>
            <button type="submit" class="btn">Run now</button>
        </form>
    <?php else: ?>
        <h3 class="<?= $failed ? 'bad' : 'ok' ?>"><?= $failed ? 'Something went wrong' : 'Done! Participants added.' ?></h3>
        <ul><?php foreach ($log as $l): ?><li><?= e($l) ?></li><?php endforeach; ?></ul>

        <?php if ($result): ?>
            <table>
                <tr><?php foreach (array_keys($result[0]) as $k): ?><th><?= e($k) ?></th><?php endforeach; ?></tr>
                <?php foreach ($result as $r): ?>
                    <tr><?php foreach ($r as $v): ?><td><?= e((string)$v) ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>

        <p style="margin-top:20px"><a href="admin.php">Go to Admin</a></p>
        <p><strong>Now delete <code>run_sample_sql.php</code> from GitHub.</strong></p>
    <?php endif; ?>
</div>
</body>
</html>
