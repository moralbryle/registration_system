<?php
session_start();
date_default_timezone_set('Asia/Manila');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    // Database settings: config.php (not committed) > environment variables > local XAMPP defaults.
    // Railway's MYSQLHOST / MYSQLPORT / MYSQLUSER / MYSQLPASSWORD / MYSQLDATABASE are read automatically.
    $cfg  = file_exists(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
    $env  = function (array $names, $default) {
        foreach ($names as $n) {
            if (getenv($n) !== false && getenv($n) !== '') {
                return getenv($n);
            }
        }
        return $default;
    };
    $conn = new mysqli(
        $cfg['host'] ?? $env(['DB_HOST', 'MYSQLHOST'], 'localhost'),
        $cfg['user'] ?? $env(['DB_USER', 'MYSQLUSER'], 'root'),
        $cfg['pass'] ?? $env(['DB_PASS', 'MYSQLPASSWORD'], ''),
        $cfg['name'] ?? $env(['DB_NAME', 'MYSQLDATABASE'], 'regist_db'),
        (int) ($cfg['port'] ?? $env(['DB_PORT', 'MYSQLPORT'], 3306))
    );
    $conn->set_charset("utf8mb4");
} catch (mysqli_sql_exception $e) {
    die("Database connection failed.");
}

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function q($sql, $params = [])
{
    global $conn;
    $stmt = $conn->prepare($sql);
    if ($params) {
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
    }
    $stmt->execute();
    return $stmt;
}

function rows($sql, $params = [])
{
    return q($sql, $params)->get_result()->fetch_all(MYSQLI_ASSOC);
}

function row($sql, $params = [])
{
    return rows($sql, $params)[0] ?? null;
}

function redirect($url, $msg = "", $type = "success")
{
    if ($msg !== "") {
        $_SESSION['flash'] = [$type, $msg];
    }
    header("Location: $url");
    exit;
}

function flash()
{
    if (empty($_SESSION['flash'])) {
        return "";
    }
    [$type, $msg] = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return '<div class="msg-' . e($type) . '">' . e($msg) . '</div>';
}

function require_role($role)
{
    if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== $role) {
        redirect("login.php");
    }
}

function csrf_field()
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}

function csrf_check()
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST'
        && !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        die("Invalid request.");
    }
}

// A name part (first / middle / last) may contain letters (incl. ñ, é...), spaces,
// hyphens, apostrophes and periods, and must start with a letter. Max 50 chars.
function valid_name_part($value)
{
    return $value !== '' && mb_strlen($value) <= 50
        && preg_match('/^\p{L}[\p{L}\s.\'\-]*$/u', $value) === 1;
}

// "Juan", "Santos", "Dela Cruz" -> "Juan Santos Dela Cruz"; skips an empty middle name.
function full_name($first, $middle, $last)
{
    return trim(preg_replace('/\s+/', ' ', $first . ' ' . $middle . ' ' . $last));
}

// Validates the three name parts. Returns an error message, or null if all good.
// $middle is optional (may be empty).
function check_name_parts($first, $middle, $last)
{
    if (!valid_name_part($first)) {
        return "Enter a valid first name (letters only, max 50 characters).";
    }
    if ($middle !== '' && !valid_name_part($middle)) {
        return "Enter a valid middle name (letters only, max 50 characters) or leave it blank.";
    }
    if (!valid_name_part($last)) {
        return "Enter a valid last name (letters only, max 50 characters).";
    }
    return null;
}

// Creates a participant account (shared by the sign-up page and the admin panel).
// Returns the new user's id.
function create_participant($username, $password, $first, $middle, $last, $email, $phone)
{
    global $conn;
    q("INSERT INTO users (username, password, role, first_name, middle_name, last_name, email, phone)
       VALUES (?, ?, 'participant', ?, ?, ?, ?, ?)",
      [$username, password_hash($password, PASSWORD_DEFAULT), $first, $middle === '' ? null : $middle, $last, $email, $phone]);
    return $conn->insert_id;
}

// Checks that a workshop is open for registration. Returns [workshop row, error message or null].
function open_workshop($workshop_id)
{
    $ws = row("SELECT id, title, fee, max_slots, status, event_date FROM workshops WHERE id = ?", [$workshop_id]);
    if (!$ws) {
        return [null, "Please choose a workshop."];
    }
    if ($ws['status'] === 'Cancelled') {
        return [null, "This workshop has been cancelled and is no longer open for registration."];
    }
    if ($ws['status'] === 'Done' || $ws['event_date'] < date('Y-m-d')) {
        return [null, "This workshop has already been held and is closed for registration."];
    }
    return [$ws, null];
}

// Registers a user for an open workshop: Confirmed if a slot is free, otherwise Waitlisted.
// Free workshops are marked Paid right away. Returns [registration id, status].
function register_for_workshop($user_id, $ws, $note)
{
    global $conn;
    $taken  = (int) row("SELECT COUNT(*) AS total FROM registrations WHERE workshop_id = ? AND status IN " . ACTIVE_SQL, [$ws['id']])['total'];
    $status = ($taken < (int) $ws['max_slots']) ? 'Confirmed' : 'Waitlisted';

    q("INSERT INTO registrations (user_id, workshop_id, status) VALUES (?, ?, ?)", [$user_id, $ws['id'], $status]);
    $reg_id = $conn->insert_id;
    log_status($reg_id, null, $status, $status === 'Waitlisted' ? 'Workshop was full when registering.' : $note);

    if ((float) $ws['fee'] == 0) {
        q("INSERT INTO payments (registration_id, amount, payment_method, payment_status, reference_number, payment_date)
           VALUES (?, 0, 'Free', 'Paid', ?, NOW())", [$reg_id, "FREE-$reg_id"]);
    } else {
        q("INSERT INTO payments (registration_id, amount, payment_status) VALUES (?, ?, 'Unpaid')", [$reg_id, $ws['fee']]);
    }
    return [$reg_id, $status];
}

// Email must be well-formed AND its domain must really exist
// (well-known providers like Gmail/Yahoo pass directly; any other domain,
// e.g. an institutional one, must have a DNS mail record).
function valid_email($email)
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $domain = strtolower(substr(strrchr($email, '@'), 1));
    $known  = ['gmail.com', 'yahoo.com', 'yahoo.com.ph', 'outlook.com', 'hotmail.com', 'live.com', 'icloud.com'];
    if (in_array($domain, $known, true)) {
        return true;
    }
    return function_exists('checkdnsrr')
        && (checkdnsrr($domain . '.', 'MX') || checkdnsrr($domain . '.', 'A'));
}

// Philippine mobile numbers only: 09XXXXXXXXX or +639XXXXXXXXX.
// Returns the number in 09XXXXXXXXX form, or null if invalid.
function normalize_ph_phone($phone)
{
    $p = preg_replace('/[\s\-()]/', '', $phone);
    if (preg_match('/^\+639\d{9}$/', $p)) {
        return '0' . substr($p, 3);
    }
    if (preg_match('/^09\d{9}$/', $p)) {
        return $p;
    }
    return null;
}

// ---------- Registration statuses ----------
// Confirmed   - the registration is approved and holds a slot.
// Rescheduled - still holds a slot, but the participant's schedule was moved (see rescheduled_date).
// Waitlisted  - the workshop was full; moves to Confirmed automatically when a slot opens.
// Cancelled   - no longer participating. The record is KEPT for documentation; nothing is deleted.
const ACTIVE_STATUSES = ['Confirmed', 'Rescheduled'];
const ACTIVE_SQL      = "('Confirmed', 'Rescheduled')";
const ADMIN_STATUSES  = ['Confirmed', 'Rescheduled', 'Cancelled'];

function is_active($status)
{
    return in_array($status, ACTIVE_STATUSES, true);
}

// CSS class for a status badge, e.g. "status-confirmed".
function status_class($status)
{
    return 'status-' . strtolower((string) $status);
}

// Writes one line to the status history, so every change can be traced later.
function log_status($reg_id, $old, $new, $note = null)
{
    q("INSERT INTO registration_status_log (registration_id, old_status, new_status, note, changed_by)
       VALUES (?, ?, ?, ?, ?)",
      [$reg_id, $old, $new, ($note === '' ? null : $note), $_SESSION['user_id'] ?? null]);
}

// A certificate is only released when the registration is active, paid,
// the workshop date (or the rescheduled date) has arrived, and the admin verified attendance.
function certificate_ready($status, $payment_status, $event_date, $attended)
{
    return is_active($status)
        && $payment_status === 'Paid'
        && $event_date <= date('Y-m-d')
        && (int) $attended === 1;
}

// Marks a registration as Cancelled (the row stays in the database) and,
// if it was holding a slot, moves the next waitlisted person up.
function cancel_registration($id, $note = null)
{
    $reg = row("SELECT workshop_id, status FROM registrations WHERE id = ?", [$id]);
    if (!$reg || $reg['status'] === 'Cancelled') {
        return;
    }

    q("UPDATE registrations SET status = 'Cancelled' WHERE id = ?", [$id]);
    log_status($id, $reg['status'], 'Cancelled', $note);

    if (is_active($reg['status'])) {
        fill_open_slots($reg['workshop_id']);
    }
}

// Moves waitlisted people (oldest first) into any open slots of a workshop.
function fill_open_slots($workshop_id)
{
    $ws = row("SELECT max_slots FROM workshops WHERE id = ?", [$workshop_id]);
    if (!$ws) {
        return;
    }
    $taken = (int) row("SELECT COUNT(*) AS total FROM registrations WHERE workshop_id = ? AND status IN " . ACTIVE_SQL, [$workshop_id])['total'];
    $open  = (int) $ws['max_slots'] - $taken;
    if ($open <= 0) {
        return;
    }
    $waiting = rows("SELECT id FROM registrations WHERE workshop_id = ? AND status = 'Waitlisted' ORDER BY id LIMIT " . $open, [$workshop_id]);
    foreach ($waiting as $w) {
        q("UPDATE registrations SET status = 'Confirmed' WHERE id = ?", [$w['id']]);
        log_status($w['id'], 'Waitlisted', 'Confirmed', 'Moved up from the waitlist (a slot opened).');
        notify_registration($w['id'], "Good news! A slot opened up and you have been moved from the waitlist. Your registration is now Confirmed.");
    }
}

// "December 20, 2026, 1:00 PM" (time is optional).
function fmt_schedule($date, $time = null)
{
    $s = date("F d, Y", strtotime($date));
    if ($time) {
        $s .= ', ' . date("g:i A", strtotime($time));
    }
    return $s;
}

require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/paymongo.php';
