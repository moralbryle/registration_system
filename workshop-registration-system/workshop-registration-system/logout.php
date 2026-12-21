<?php
session_start();
session_unset();
session_regenerate_id(true);
$_SESSION['flash'] = ['success', 'You have been logged out.'];
header("Location: login.php");
exit;
