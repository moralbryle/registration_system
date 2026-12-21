<?php
include 'db.php';

if (isset($_SESSION['user_id'])) {
    redirect($_SESSION['role'] === 'admin' ? "admin.php" : "index.php");
}

$error = "";

if (isset($_POST['signup'])) {
    $first    = trim($_POST['first_name']);
    $middle   = trim($_POST['middle_name']);
    $last     = trim($_POST['last_name']);
    $username = trim($_POST['username']);
    $email    = trim($_POST['email']);
    $phone    = trim($_POST['phone']);
    $password = $_POST['password'];

    $clean_phone = normalize_ph_phone($phone);

    if ($name_error = check_name_parts($first, $middle, $last)) {
        $error = $name_error;
    } elseif (!valid_email($email)) {
        $error = "Please enter a real email address (e.g. name@gmail.com, name@yahoo.com or your school/institution email).";
    } elseif ($clean_phone === null) {
        $error = "Enter a valid Philippine mobile number starting with 09 or +63 (e.g. 09171234567 or +639171234567).";
    } elseif (strlen($password) < 6) {
        $error = "Password must be at least 6 characters.";
    } elseif (row("SELECT id FROM users WHERE username = ? OR email = ?", [$username, $email])) {
        $error = "Username or Email is already taken.";
    } else {
        create_participant($username, $password, $first, $middle, $last, $email, $clean_phone);
        redirect("login.php", "Account created! Please login.");
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Sign Up - Workshop Registration</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="login-box">
    <h2>Participant Sign Up</h2>
    <p class="subtitle">Create an account to join workshops</p>

    <?php if ($error): ?><div class="msg-error"><?= e($error) ?></div><?php endif; ?>

    <form method="POST">
        <label>First Name</label>
        <input type="text" name="first_name" maxlength="50" value="<?= e($_POST['first_name'] ?? '') ?>" required>

        <label>Middle Name <small>(optional)</small></label>
        <input type="text" name="middle_name" maxlength="50" value="<?= e($_POST['middle_name'] ?? '') ?>">

        <label>Last Name</label>
        <input type="text" name="last_name" maxlength="50" value="<?= e($_POST['last_name'] ?? '') ?>" required>

        <label>Username</label>
        <input type="text" name="username" value="<?= e($_POST['username'] ?? '') ?>" required>

        <label>Email</label>
        <input type="email" name="email" value="<?= e($_POST['email'] ?? '') ?>" placeholder="name@gmail.com" required>

        <label>Phone Number</label>
        <input type="text" name="phone" value="<?= e($_POST['phone'] ?? '') ?>"
               placeholder="09171234567 or +639171234567"
               pattern="(09|\+639)[0-9]{9}" title="Philippine mobile number starting with 09 or +63" required>

        <label>Password (min. 6 characters)</label>
        <input type="password" name="password" minlength="6" required>

        <button type="submit" name="signup" class="btn-green">Create Account</button>
    </form>

    <p class="bottom-link">Already have an account? <a href="login.php">Login here</a></p>
</div>
</body>
</html>
