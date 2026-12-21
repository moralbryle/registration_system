<?php
include 'db.php';

if (isset($_SESSION['user_id'])) {
    redirect($_SESSION['role'] === 'admin' ? "admin.php" : "index.php");
}

$error = "";

if (isset($_POST['login'])) {
    $user = row("SELECT * FROM users WHERE username = ?", [trim($_POST['username'])]);

    if ($user && password_verify($_POST['password'], $user['password'])) {
        session_regenerate_id(true);
        $_SESSION['user_id']  = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role']     = $user['role'];
        $_SESSION['fullname'] = full_name($user['first_name'], $user['middle_name'], $user['last_name']);
        $_SESSION['notif_popup'] = true; // show unread notifications once, right after logging in
        redirect($user['role'] === 'admin' ? "admin.php" : "index.php");
    }

    $error = "Invalid username or password.";
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Login - Workshop Registration</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="login-box">
    <h2>Workshop System Login</h2>
    <p class="subtitle">Please sign in to continue</p>

    <?= flash() ?>
    <?php if ($error): ?><div class="msg-error"><?= e($error) ?></div><?php endif; ?>

    <form method="POST">
        <label>Username</label>
        <input type="text" name="username" required>

        <label>Password</label>
        <input type="password" name="password" required>

        <button type="submit" name="login" class="btn-green">Sign In</button>
    </form>

    <p class="bottom-link">No account yet? <a href="signup.php">Sign Up here</a></p>
</div>
</body>
</html>
