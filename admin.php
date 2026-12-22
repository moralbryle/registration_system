<?php
include 'db.php';
require_role('admin');
csrf_check();
include 'portal_logic.php';

if (isset($_POST['add_participant'])) {
    $first    = trim($_POST['first_name']);
    $middle   = trim($_POST['middle_name']);
    $last     = trim($_POST['last_name']);
    $username = trim($_POST['username']);
    $email    = trim($_POST['email']);
    $phone    = trim($_POST['phone']);
    $password = $_POST['password'];

    if ($name_error = check_name_parts($first, $middle, $last)) {
        redirect("admin.php", $name_error, "error");
    }
    if ($username === "" || $phone === "") {
        redirect("admin.php", "Please fill in all participant fields.", "error");
    }
    if (!valid_email($email)) {
        redirect("admin.php", "Please enter a real email address (Gmail, Yahoo or an institutional domain).", "error");
    }
    $phone = normalize_ph_phone($phone);
    if ($phone === null) {
        redirect("admin.php", "Phone must be a Philippine mobile number starting with 09 or +63.", "error");
    }
    if (strlen($password) < 6) {
        redirect("admin.php", "Password must be at least 6 characters.", "error");
    }
    if (row("SELECT id FROM users WHERE username = ? OR email = ?", [$username, $email])) {
        redirect("admin.php", "Username or Email is already taken.", "error");
    }
    // The admin also picks the workshop: the participant is added and registered in one step.
    [$ws, $ws_error] = open_workshop((int) ($_POST['workshop_id'] ?? 0));
    if ($ws_error) {
        redirect("admin.php", $ws_error, "error");
    }

    $conn->begin_transaction();
    try {
        $new_id = create_participant($username, $password, $first, $middle, $last, $email, $phone);
        [$reg_id, $status] = register_for_workshop($new_id, $ws, 'Added and registered by admin.');
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        redirect("admin.php", "The participant could not be saved. Nothing was changed.", "error");
    }

    $name = full_name($first, $middle, $last);
    if ($status === 'Waitlisted') {
        $msg = "Participant \"$name\" added. \"{$ws['title']}\" is full, so they were put on the waitlist.";
    } elseif ((float) $ws['fee'] == 0) {
        $msg = "Participant \"$name\" added and registered for \"{$ws['title']}\" (free workshop, marked Paid).";
    } else {
        $msg = "Participant \"$name\" added and registered for \"{$ws['title']}\". Fee: ₱" . number_format($ws['fee'], 2) . " (Unpaid).";
    }
    redirect("admin.php", $msg);
}

if (isset($_POST['toggle_attend'])) {
    $reg_id = (int) $_POST['toggle_attend'];
    $reg = row("SELECT r.status, r.attended, COALESCE(r.rescheduled_date, w.event_date) AS event_date
                FROM registrations r JOIN workshops w ON w.id = r.workshop_id
                WHERE r.id = ?", [$reg_id]);

    if (!$reg || !is_active($reg['status'])) {
        redirect("admin.php", "Only active registrations can be verified.", "error");
    }
    if ($reg['event_date'] > date('Y-m-d')) {
        redirect("admin.php", "Attendance can only be verified on or after the workshop date (" . $reg['event_date'] . ").", "error");
    }

    q("UPDATE registrations SET attended = ? WHERE id = ?", [$reg['attended'] ? 0 : 1, $reg_id]);
    redirect("admin.php", $reg['attended'] ? "Attendance verification removed." : "Attendance verified. Certificate is now available.");
}

if (isset($_POST['add_venue'])) {
    $venue_name = trim($_POST['venue_name']);
    $building   = trim($_POST['building']);
    $floor      = trim($_POST['floor']);
    $room       = trim($_POST['room']);

    if ($venue_name === "" || $building === "" || $floor === "" || $room === "") {
        redirect("admin.php", "Please fill in the venue name, building, floor and room.", "error");
    }

    q("INSERT INTO venues (venue_name, building, floor, room, capacity) VALUES (?, ?, ?, ?, ?)",
      [$venue_name, $building, $floor, $room, max(1, (int) $_POST['capacity'])]);
    redirect("admin.php", "Venue added successfully.");
}

if (isset($_POST['add_workshop'])) {
    $time = trim($_POST['event_time'] ?? '');
    q("INSERT INTO workshops (venue_id, title, category, instructor, description, event_date, event_time, fee, max_slots)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
      [(int) $_POST['venue_id'], trim($_POST['title']), trim($_POST['category']), trim($_POST['instructor']),
       trim($_POST['description']), $_POST['event_date'], $time === '' ? null : $time,
       max(0, (float) $_POST['fee']), max(1, (int) $_POST['max_slots'])]);
    redirect("admin.php", "Workshop added successfully.");
}

// Admin recorded a payment directly (e.g. cash at the window) or reverts one back to Unpaid.
if (isset($_POST['toggle_pay'])) {
    $reg_id  = (int) $_POST['toggle_pay'];
    $payment = row("SELECT payment_status FROM payments WHERE registration_id = ?", [$reg_id]);

    if ($payment && $payment['payment_status'] === 'Unpaid') {
        q("UPDATE payments SET payment_status = 'Paid', payment_method = 'Cash', reference_number = ?, payment_date = NOW()
           WHERE registration_id = ?", ["OR-" . random_int(10000, 99999), $reg_id]);
    } elseif ($payment && $payment['payment_status'] === 'Paid') {
        q("UPDATE payments SET payment_status = 'Unpaid', payment_method = 'Pending', reference_number = NULL, payment_date = NULL
           WHERE registration_id = ?", [$reg_id]);
    }
    redirect("admin.php", "Payment status updated.");
}

// Participant submitted a payment -> admin checks the reference/receipt, then verifies it.
if (isset($_POST['verify_pay'])) {
    $reg_id = (int) $_POST['verify_pay'];
    $done = q("UPDATE payments SET payment_status = 'Paid' WHERE registration_id = ? AND payment_status = 'Pending'", [$reg_id])->affected_rows;
    redirect("admin.php", $done ? "Payment verified. It is now marked as Paid." : "This payment is not waiting for verification.", $done ? "success" : "error");
}

if (isset($_POST['reject_pay'])) {
    $reg_id = (int) $_POST['reject_pay'];
    $done = q("UPDATE payments SET payment_status = 'Unpaid', payment_method = 'Pending', reference_number = NULL, payment_date = NULL
               WHERE registration_id = ? AND payment_status = 'Pending'", [$reg_id])->affected_rows;
    redirect("admin.php", $done ? "Payment rejected. The participant can submit a new payment." : "This payment is not waiting for verification.", $done ? "success" : "error");
}

if (isset($_POST['edit_participant'])) {
    $uid      = (int) $_POST['user_id'];
    $first    = trim($_POST['first_name']);
    $middle   = trim($_POST['middle_name']);
    $last     = trim($_POST['last_name']);
    $username = trim($_POST['username']);
    $email    = trim($_POST['email']);
    $phone    = trim($_POST['phone']);
    $password = $_POST['password'] ?? '';

    if (!row("SELECT id FROM users WHERE id = ? AND role = 'participant'", [$uid])) {
        redirect("admin.php", "Participant not found.", "error");
    }
    if ($name_error = check_name_parts($first, $middle, $last)) {
        redirect("admin.php", $name_error, "error");
    }
    if ($username === "") {
        redirect("admin.php", "Username cannot be empty.", "error");
    }
    if (!valid_email($email)) {
        redirect("admin.php", "Please enter a real email address (Gmail, Yahoo or an institutional domain).", "error");
    }
    $phone = normalize_ph_phone($phone);
    if ($phone === null) {
        redirect("admin.php", "Phone must be a Philippine mobile number starting with 09 or +63.", "error");
    }
    if ($password !== '' && strlen($password) < 6) {
        redirect("admin.php", "New password must be at least 6 characters (or leave it blank to keep the current one).", "error");
    }
    if (row("SELECT id FROM users WHERE (username = ? OR email = ?) AND id != ?", [$username, $email, $uid])) {
        redirect("admin.php", "Username or Email is already used by another account.", "error");
    }

    q("UPDATE users SET first_name = ?, middle_name = ?, last_name = ?, username = ?, email = ?, phone = ? WHERE id = ?",
      [$first, $middle === '' ? null : $middle, $last, $username, $email, $phone, $uid]);
    if ($password !== '') {
        q("UPDATE users SET password = ? WHERE id = ?", [password_hash($password, PASSWORD_DEFAULT), $uid]);
    }
    redirect("admin.php", "Participant \"" . full_name($first, $middle, $last) . "\" updated.");
}

if (isset($_POST['edit_workshop'])) {
    $id          = (int) $_POST['workshop_id'];
    $title       = trim($_POST['title']);
    $category    = trim($_POST['category']);
    $instructor  = trim($_POST['instructor']);
    $description = trim($_POST['description']);
    $fee         = max(0, (float) $_POST['fee']);
    $slots       = max(1, (int) $_POST['max_slots']);

    $current = row("SELECT status FROM workshops WHERE id = ?", [$id]);
    if (!$current) {
        redirect("admin.php", "Workshop not found.", "error");
    }
    if ($title === "" || $category === "" || $instructor === "") {
        redirect("admin.php", "Please fill in the title, category and instructor.", "error");
    }

    // Editing a Done or Cancelled workshop = running it again. A new workshop is created with the new
    // schedule, so the old run keeps its own participants, attendance, certificates and notices.
    if (in_array($current['status'], ['Done', 'Cancelled'], true)) {
        $date     = trim($_POST['event_date'] ?? '');
        $time     = trim($_POST['event_time'] ?? '');
        $venue_id = (int) ($_POST['venue_id'] ?? 0);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || $date < date('Y-m-d')) {
            redirect("admin.php", "Please choose a new date (today or later) to run the workshop again.", "error");
        }
        if ($time !== '' && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time) !== 1) {
            redirect("admin.php", "Please enter a valid start time.", "error");
        }
        if (!row("SELECT id FROM venues WHERE id = ?", [$venue_id])) {
            redirect("admin.php", "Please choose a valid venue.", "error");
        }
        q("INSERT INTO workshops (venue_id, title, category, instructor, description, event_date, event_time, fee, max_slots, status)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Confirmed')",
          [$venue_id, $title, $category, $instructor, $description, $date, $time === '' ? null : $time, $fee, $slots]);
        redirect("admin.php", "\"$title\" is open for registration again on " . fmt_schedule($date, $time === '' ? null : $time)
                 . ". The previous run stays in the list as {$current['status']} with its records.");
    }

    $taken = (int) row("SELECT COUNT(*) AS total FROM registrations WHERE workshop_id = ? AND status IN " . ACTIVE_SQL, [$id])['total'];
    if ($slots < $taken) {
        redirect("admin.php", "Max slots cannot be lower than the $taken participants already registered. Cancel some registrations first.", "error");
    }

    // Date, time and venue are NOT changed here: use Reschedule so participants are notified.
    q("UPDATE workshops SET title = ?, category = ?, instructor = ?, description = ?, fee = ?, max_slots = ?
       WHERE id = ?", [$title, $category, $instructor, $description, $fee, $slots, $id]);

    // Fee change applies to payments that are still unpaid; paid / pending ones keep their amount.
    if ($fee == 0) {
        q("UPDATE payments p JOIN registrations r ON r.id = p.registration_id
           SET p.amount = 0, p.payment_status = 'Paid', p.payment_method = 'Free',
               p.reference_number = CONCAT('FREE-', p.registration_id), p.payment_date = NOW()
           WHERE r.workshop_id = ? AND p.payment_status = 'Unpaid'", [$id]);
    } else {
        q("UPDATE payments p JOIN registrations r ON r.id = p.registration_id
           SET p.amount = ? WHERE r.workshop_id = ? AND p.payment_status = 'Unpaid'", [$fee, $id]);
    }

    fill_open_slots($id); // raised max slots -> waitlisted people move up
    redirect("admin.php", "Workshop \"$title\" updated.");
}

// ---------- Workshop cancellation / rescheduling (notifies participants automatically) ----------
// Admin changes a workshop's status. Rescheduled / Cancelled notify the registered participants
// automatically, but only after the admin confirms in the Update Workshop Status window.
if (isset($_POST['update_workshop_status'])) {
    $wid = (int) $_POST['update_workshop_status'];
    $new = $_POST['new_status'] ?? '';
    $ws  = row("SELECT title, status, event_date FROM workshops WHERE id = ?", [$wid]);

    if (!$ws) {
        redirect("admin.php", "Workshop not found.", "error");
    }
    if ($new === 'Cancelled') {
        [$ok, $msg] = cancel_workshop($wid, trim($_POST['reason'] ?? ''));
    } elseif ($new === 'Rescheduled') {
        [$ok, $msg] = reschedule_workshop($wid, trim($_POST['new_date'] ?? ''), trim($_POST['new_time'] ?? ''),
                                          (int) ($_POST['new_venue_id'] ?? 0), trim($_POST['details'] ?? ''));
    } elseif ($new === 'Done') {
        if ($ws['status'] === 'Cancelled') {
            [$ok, $msg] = [false, "A cancelled workshop cannot be marked as Done."];
        } elseif ($ws['status'] === 'Done') {
            [$ok, $msg] = [false, "The workshop is already Done."];
        } elseif ($ws['event_date'] > date('Y-m-d')) {
            [$ok, $msg] = [false, "A workshop can only be marked as Done on or after its date (" . fmt_schedule($ws['event_date']) . ")."];
        } else {
            q("UPDATE workshops SET status = 'Done' WHERE id = ?", [$wid]);
            [$ok, $msg] = [true, "\"{$ws['title']}\" is marked as Done and is closed for registration. You can still verify attendance on the Registrations page."];
        }
    } elseif ($new === 'Confirmed') {
        if ($ws['status'] === 'Cancelled') {
            [$ok, $msg] = [false, "A cancelled workshop cannot be confirmed again. Add it as a new workshop instead."];
        } elseif ($ws['status'] === 'Confirmed') {
            [$ok, $msg] = [false, "The workshop is already Confirmed."];
        } else {
            q("UPDATE workshops SET status = 'Confirmed' WHERE id = ?", [$wid]);
            // Registrations follow the workshop: Rescheduled -> Confirmed (individual new dates are kept).
            foreach (rows("SELECT id FROM registrations WHERE workshop_id = ? AND status = 'Rescheduled' AND rescheduled_date IS NULL", [$wid]) as $r) {
                q("UPDATE registrations SET status = 'Confirmed' WHERE id = ?", [$r['id']]);
                log_status($r['id'], 'Rescheduled', 'Confirmed', 'Workshop status set to Confirmed.');
            }
            [$ok, $msg] = [true, "\"{$ws['title']}\" is now Confirmed. The schedule did not change, so no notifications were sent."];
        }
    } else {
        [$ok, $msg] = [false, "Please choose a valid status."];
    }
    redirect("admin.php", $msg, $ok ? "success" : "error");
}

// Checks the PayMongo settings and connection and shows the result (no one is charged).
if (isset($_POST['test_paymongo'])) {
    $lines = [];
    foreach (paymongo_self_test() as [$ok, $text]) {
        $lines[] = ($ok === true ? '[OK] ' : ($ok === false ? '[PROBLEM] ' : '')) . $text;
    }
    $has_problem = (bool) array_filter($lines, fn($l) => strpos($l, '[PROBLEM]') === 0);
    redirect("admin.php", "PayMongo test:
" . implode("
", $lines), $has_problem ? "error" : "success");
}

// Asks PayMongo about online checkouts that are still Unpaid (in case a webhook did not arrive).
if (isset($_POST['sync_online'])) {
    if (!paymongo_enabled()) {
        redirect("admin.php", "Online payment (PayMongo) is not set up.", "error");
    }
    $list = rows("SELECT p.registration_id FROM payments p JOIN registrations r ON r.id = p.registration_id
                  WHERE p.payment_status = 'Unpaid' AND p.checkout_session_id IS NOT NULL AND r.status != 'Cancelled'
                  ORDER BY p.registration_id LIMIT 100");
    $paid = $errors = 0;
    foreach ($list as $l) {
        $res = paymongo_sync_registration($l['registration_id']);
        $paid   += $res === 'paid' ? 1 : 0;
        $errors += $res === 'error' ? 1 : 0;
    }
    redirect("admin.php", "Checked " . count($list) . " online checkout(s) with PayMongo: $paid newly paid"
             . ($errors ? ", $errors could not be checked" : "") . ".", $errors ? "error" : "success");
}

if (isset($_POST['retry_emails'])) {
    $cid = $_POST['retry_emails'] === 'registration' ? null : (int) $_POST['retry_emails'];
    $n   = retry_failed_emails($cid);
    $left = (int) row("SELECT COUNT(*) AS total FROM notifications WHERE email_status = 'Failed' AND "
                      . ($cid === null ? "change_id IS NULL" : "change_id = " . $cid))['total'];
    redirect("admin.php", $n ? "Retried $n email(s): " . ($n - $left) . " sent, $left still failed." : "There are no failed emails to retry.",
             $left ? "error" : "success");
}

$revenue = row("SELECT SUM(p.amount) AS total FROM payments p
                JOIN registrations r ON r.id = p.registration_id
                WHERE p.payment_status = 'Paid' AND r.status IN " . ACTIVE_SQL)['total'] ?? 0;
$paid_count = row("SELECT COUNT(*) AS total FROM payments p
                   JOIN registrations r ON r.id = p.registration_id
                   WHERE p.payment_status = 'Paid' AND r.status IN " . ACTIVE_SQL)['total'];

$pending_count = row("SELECT COUNT(*) AS total FROM payments p
                      JOIN registrations r ON r.id = p.registration_id
                      WHERE p.payment_status = 'Pending' AND r.status IN " . ACTIVE_SQL)['total'];

// How many registrations are in each status (for the dashboard cards and the filter).
$status_counts = ['Confirmed' => 0, 'Rescheduled' => 0, 'Waitlisted' => 0, 'Cancelled' => 0];
foreach (rows("SELECT status, COUNT(*) AS total FROM registrations GROUP BY status") as $sc) {
    $status_counts[$sc['status']] = (int) $sc['total'];
}

$participants = rows("
    SELECT u.id, u.first_name, u.middle_name, u.last_name, u.username, u.email, u.phone,
           (SELECT COUNT(*) FROM registrations r WHERE r.user_id = u.id AND r.status != 'Cancelled') AS reg_total
    FROM users u
    WHERE u.role = 'participant'
    ORDER BY u.last_name, u.first_name");

$venues = rows("SELECT id, venue_name, building, floor, room, capacity FROM venues ORDER BY venue_name");
$workshops = rows("SELECT w.*, v.venue_name, v.building, v.floor, v.room,
                          (SELECT COUNT(*) FROM registrations r WHERE r.workshop_id = w.id AND r.status != 'Cancelled') AS notify_count
                   FROM workshops w JOIN venues v ON v.id = w.venue_id
                   ORDER BY w.event_date DESC");

// Notification history: every workshop cancellation / reschedule, with delivery counts.
$changes = rows("
    SELECT c.*, w.title, c.created_at,
           ov.venue_name AS old_venue, nv.venue_name AS new_venue, a.username AS admin_name,
           (SELECT COUNT(*) FROM notifications n WHERE n.change_id = c.id) AS total,
           (SELECT COUNT(*) FROM notifications n WHERE n.change_id = c.id AND n.is_read = 1) AS read_n,
           (SELECT COUNT(*) FROM notifications n WHERE n.change_id = c.id AND n.email_status = 'Sent') AS sent_n,
           (SELECT COUNT(*) FROM notifications n WHERE n.change_id = c.id AND n.email_status = 'Pending') AS pending_n,
           (SELECT COUNT(*) FROM notifications n WHERE n.change_id = c.id AND n.email_status = 'Failed') AS failed_n
    FROM workshop_changes c
    JOIN workshops w ON w.id = c.workshop_id
    LEFT JOIN venues ov ON ov.id = c.old_venue_id
    LEFT JOIN venues nv ON nv.id = c.new_venue_id
    LEFT JOIN users a ON a.id = c.changed_by
    ORDER BY c.id DESC");
$change_recipients = [];
foreach (rows("SELECT n.change_id, n.email_to, n.email_status, n.email_error, n.is_read, n.email_sent_at,
                      u.first_name, u.middle_name, u.last_name
               FROM notifications n JOIN users u ON u.id = n.user_id
               WHERE n.change_id IS NOT NULL ORDER BY u.last_name, u.first_name") as $cr) {
    $change_recipients[$cr['change_id']][] = $cr;
}
$reg_notifs = rows("
    SELECT n.*, w.title, u.first_name, u.middle_name, u.last_name
    FROM notifications n JOIN workshops w ON w.id = n.workshop_id JOIN users u ON u.id = n.user_id
    WHERE n.change_id IS NULL ORDER BY n.id DESC LIMIT 50");
$reg_failed = count(array_filter($reg_notifs, fn($x) => $x['email_status'] === 'Failed'));
$email_failed_total = (int) row("SELECT COUNT(*) AS total FROM notifications WHERE email_status = 'Failed'")['total'];

// Everyone registered or waitlisted, grouped per workshop (for the instructor's list).
$roster = [];
$roster_rows = rows("
    SELECT r.id AS reg_id, r.workshop_id, r.status, r.attended, r.rescheduled_date,
           COALESCE(r.rescheduled_date, w.event_date) AS event_date,
           u.first_name, u.middle_name, u.last_name, u.email, u.phone, p.payment_status
    FROM registrations r
    JOIN users u ON r.user_id = u.id
    JOIN workshops w ON w.id = r.workshop_id
    LEFT JOIN payments p ON r.id = p.registration_id
    WHERE r.status != 'Cancelled'
    ORDER BY FIELD(r.status, 'Confirmed', 'Rescheduled', 'Waitlisted'), u.last_name, u.first_name");
foreach ($roster_rows as $rr) {
    $roster[$rr['workshop_id']][] = $rr;
}
$records = rows("
    SELECT r.id AS reg_id, r.workshop_id, r.status, r.attended, r.rescheduled_date, r.registered_at,
           COALESCE(r.rescheduled_date, w.event_date) AS event_date, w.event_date AS original_date,
           u.first_name, u.middle_name, u.last_name, u.email, w.title,
           p.payment_status, p.payment_method, p.reference_number
    FROM registrations r
    JOIN users u ON r.user_id = u.id
    JOIN workshops w ON r.workshop_id = w.id
    LEFT JOIN payments p ON r.id = p.registration_id
    ORDER BY r.id DESC");

// Workshop dropdowns: grouped as Upcoming (soonest on top), Past, then Cancelled.
$ws_pick = [];
foreach ($workshops as $ws) {
    if ($ws['status'] === 'Cancelled') {
        $group = 'Cancelled';
    } elseif ($ws['status'] === 'Done' || $ws['event_date'] < date('Y-m-d')) {
        $group = 'Past';
    } else {
        $group = 'Upcoming';
    }
    $ws_pick[] = [
        'id'    => $ws['id'],
        'title' => $ws['title'],
        'group' => $group,
        'date'  => $ws['event_date'],
        'sub'   => date("M d, Y", strtotime($ws['event_date'])) . ' (' . (int) $ws['notify_count'] . ' registered)',
    ];
}
$group_rank = ['Upcoming' => 0, 'Past' => 1, 'Cancelled' => 2];
usort($ws_pick, function ($a, $b) use ($group_rank) {
    if ($group_rank[$a['group']] !== $group_rank[$b['group']]) {
        return $group_rank[$a['group']] - $group_rank[$b['group']];
    }
    // Upcoming: soonest first. Past / cancelled: most recent first.
    return $a['group'] === 'Upcoming' ? strcmp($a['date'], $b['date']) : strcmp($b['date'], $a['date']);
});
function ws_pick_options($ws_pick)
{
    $html  = '';
    $group = null;
    foreach ($ws_pick as $o) {
        if ($o['group'] !== $group) {
            $html .= ($group === null ? '' : '</optgroup>') . '<optgroup label="' . e($o['group']) . ' workshops">';
            $group = $o['group'];
        }
        $html .= '<option value="' . $o['id'] . '">' . e($o['title'] . ' - ' . $o['sub']) . '</option>';
    }
    return $html . ($group === null ? '' : '</optgroup>');
}

// Open workshops for the Add New Participant form (soonest first, with fee and slots left).
$open_workshops = rows("
    SELECT w.id, w.title, w.event_date, w.event_time, w.fee, w.max_slots,
           (SELECT COUNT(*) FROM registrations r WHERE r.workshop_id = w.id AND r.status IN " . ACTIVE_SQL . ") AS taken
    FROM workshops w
    WHERE w.status NOT IN ('Cancelled', 'Done') AND w.event_date >= CURDATE()
    ORDER BY w.event_date, w.event_time, w.title");

// Registrations page: attendance state of each row and the "needs action" counts.
$reg_quick = ['verify_pay' => 0, 'verify_attend' => 0, 'unpaid' => 0];
foreach ($records as $i => $rec) {
    if (!is_active($rec['status'])) {
        $att = 'na';
    } elseif ($rec['event_date'] > date('Y-m-d')) {
        $att = 'upcoming';
    } else {
        $att = $rec['attended'] ? 'verified' : 'unverified';
    }
    $records[$i]['att_state'] = $att;
    if ($rec['status'] !== 'Cancelled' && $rec['payment_status'] === 'Pending') {
        $reg_quick['verify_pay']++;
    }
    if ($att === 'unverified') {
        $reg_quick['verify_attend']++;
    }
    if (is_active($rec['status']) && $rec['payment_status'] === 'Unpaid') {
        $reg_quick['unpaid']++;
    }
}

// Status history (most recent first) - every status change is recorded here.
// ---------- Reports: registered / attended / did not attend ----------
$report_rows = rows("
    SELECT r.id AS reg_id, r.workshop_id, r.status, r.attended, r.registered_at,
           COALESCE(r.rescheduled_date, w.event_date) AS event_date, w.event_time, w.title, w.status AS ws_status,
           u.first_name, u.middle_name, u.last_name, u.email, u.phone, p.payment_status
    FROM registrations r
    JOIN users u ON u.id = r.user_id
    JOIN workshops w ON w.id = r.workshop_id
    LEFT JOIN payments p ON p.registration_id = r.id
    ORDER BY w.event_date DESC, w.title, u.last_name, u.first_name");
$report_registered = $report_attended = $report_absent = [];
foreach ($report_rows as $rr) {
    $report_registered[] = $rr;
    if (is_active($rr['status'])) {
        if ((int) $rr['attended'] === 1) {
            $report_attended[] = $rr;
        } elseif ($rr['event_date'] <= date('Y-m-d') && $rr['ws_status'] !== 'Cancelled') {
            // The workshop has been held, but attendance was not verified.
            $report_absent[] = $rr;
        }
    }
}

$history = rows("
    SELECT l.old_status, l.new_status, l.note, l.changed_at,
           u.first_name, u.middle_name, u.last_name, w.title,
           c.username AS changed_by, c.role AS changed_role
    FROM registration_status_log l
    JOIN registrations r ON r.id = l.registration_id
    JOIN users u ON u.id = r.user_id
    JOIN workshops w ON w.id = r.workshop_id
    LEFT JOIN users c ON c.id = l.changed_by
    ORDER BY l.id DESC
    LIMIT 50");
?>
<!DOCTYPE html>
<html>
<head>
    <title>Admin Dashboard - Workshop System</title>
    <link rel="stylesheet" href="style.css">
</head>
<body class="has-sidebar">
<aside class="sidebar">
    <div class="sidebar-brand">Workshop Admin</div>
    <nav class="side-nav">
        <button type="button" class="nav-btn" data-tab="dashboard" onclick="showTab('dashboard')">
            <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
            Dashboard Overview
        </button>
        <button type="button" class="nav-btn" data-tab="workshops" onclick="showTab('workshops')">
            <svg viewBox="0 0 24 24"><path d="M2 4h6a4 4 0 0 1 4 4v13a3 3 0 0 0-3-3H2z"/><path d="M22 4h-6a4 4 0 0 0-4 4v13a3 3 0 0 1 3-3h7z"/></svg>
            Workshop
            <?php if ($email_failed_total): ?><span class="nav-count nav-count-red" title="Failed emails"><?= $email_failed_total ?></span><?php endif; ?>
        </button>
        <button type="button" class="nav-btn" data-tab="participants" onclick="showTab('participants')">
            <svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="4"/><path d="M2 21v-1a6 6 0 0 1 12 0v1"/><path d="M16 4a4 4 0 0 1 0 8"/><path d="M22 21v-1a6 6 0 0 0-4-5.6"/></svg>
            Participants
        </button>
        <button type="button" class="nav-btn" data-tab="registrations" onclick="showTab('registrations')">
            <svg viewBox="0 0 24 24"><rect x="5" y="4" width="14" height="18" rx="2"/><rect x="9" y="2" width="6" height="4" rx="1"/></svg>
            Registrations
            <?php if ($pending_count): ?><span class="nav-count"><?= $pending_count ?></span><?php endif; ?>
        </button>
        <button type="button" class="nav-btn" data-tab="reports" onclick="showTab('reports')">
            <svg viewBox="0 0 24 24"><path d="M3 3v18h18"/><path d="M8 17v-5"/><path d="M13 17V8"/><path d="M18 17v-9"/></svg>
            Reports
        </button>
    </nav>
    <a href="logout.php" class="btn-red sidebar-logout">Logout</a>
</aside>

<main class="main">
    <div class="topbar">
        <div>Admin Panel: <strong><?= e($_SESSION['fullname']) ?></strong></div>
        <a href="logout.php" class="btn-red">Logout</a>
    </div>

    <?= flash() ?>

    <section class="tab-panel" id="tab-dashboard">
    <h1>Admin Dashboard</h1>
    <p class="subtitle">Manage workshops, venues, participants and payments. Use the menu on the left to switch sections.</p>

    <div class="ov-card ov-hero">
        <div class="ov-hero-main">
            <div class="ov-top">
                <span class="ov-icon ov-green"><svg viewBox="0 0 24 24"><rect x="2" y="6" width="20" height="14" rx="2"/><path d="M2 10h20"/><path d="M16 15h2"/></svg></span>
                <span class="ov-label">Payments</span>
            </div>
            <div class="ov-num ov-num-big">&#8369;<?= number_format($revenue, 2) ?></div>
            <div class="ov-name">Total Revenue</div>
        </div>
        <div class="ov-hero-side">
            <div class="ov-mini">
                <span class="ov-icon ov-teal"><svg viewBox="0 0 24 24"><path d="M5 2v20l3-2 2 2 2-2 2 2 2-2 3 2V2l-3 2-2-2-2 2-2-2-2 2z"/><path d="M9 8h6M9 12h6"/></svg></span>
                <div><div class="ov-mini-num"><?= $paid_count ?></div><div class="ov-mini-name">Paid Registrations</div></div>
            </div>
            <div class="ov-mini ov-link" onclick="showTab('registrations'); filterByStatus('all');" title="Go to Registrations to verify payments">
                <span class="ov-icon ov-amber"><svg viewBox="0 0 24 24"><path d="M6 2h12M6 22h12"/><path d="M7 2v4a5 5 0 0 0 10 0V2M7 22v-4a5 5 0 0 1 10 0v4"/></svg></span>
                <div><div class="ov-mini-num"><?= $pending_count ?></div><div class="ov-mini-name">Payments to Verify</div></div>
            </div>
        </div>
    </div>

    <div class="box">
        <h3>Dashboard Overview</h3>
        <div class="ov-grid">
            <div class="ov-card ov-link" onclick="showTab('workshops')">
                <div class="ov-top">
                    <span class="ov-icon ov-blue"><svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/><path d="M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01M16 18h.01"/></svg></span>
                    <span class="ov-label">Overview</span>
                </div>
                <div class="ov-num"><?= count($workshops) ?></div>
                <div class="ov-name">Total Workshops</div>
            </div>
            <div class="ov-card ov-link" onclick="showTab('participants')">
                <div class="ov-top">
                    <span class="ov-icon ov-purple"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="4"/><path d="M2 21v-1a6 6 0 0 1 12 0v1"/><path d="M16 4a4 4 0 0 1 0 8"/><path d="M22 21v-1a6 6 0 0 0-4-5.6"/></svg></span>
                    <span class="ov-label">Overview</span>
                </div>
                <div class="ov-num"><?= count($participants) ?></div>
                <div class="ov-name">Participants</div>
            </div>
            <div class="ov-card ov-link" onclick="showTab('registrations'); filterByStatus('all');">
                <div class="ov-top">
                    <span class="ov-icon ov-teal"><svg viewBox="0 0 24 24"><rect x="5" y="4" width="14" height="18" rx="2"/><rect x="9" y="2" width="6" height="4" rx="1"/><path d="M9 11h.01M9 16h.01M12 11h4M12 16h4"/></svg></span>
                    <span class="ov-label">Overview</span>
                </div>
                <div class="ov-num"><?= array_sum($status_counts) ?></div>
                <div class="ov-name">Registrations</div>
            </div>
            <div class="ov-card ov-link" onclick="showTab('registrations'); filterByStatus('Confirmed');">
                <div class="ov-top">
                    <span class="ov-icon ov-green"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="m8 12 3 3 5-6"/></svg></span>
                    <span class="ov-label">Overview</span>
                </div>
                <div class="ov-num"><?= $status_counts['Confirmed'] ?></div>
                <div class="ov-name">Confirmed</div>
            </div>
        </div>
    </div>

    <div class="box">
        <h3>Registration Status</h3>
        <div class="ov-grid ov-grid-3">
            <div class="ov-card ov-link" onclick="showTab('registrations'); filterByStatus('Rescheduled');">
                <div class="ov-top">
                    <span class="ov-icon ov-blue"><svg viewBox="0 0 24 24"><path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/></svg></span>
                    <span class="ov-label">Status</span>
                </div>
                <div class="ov-num"><?= $status_counts['Rescheduled'] ?></div>
                <div class="ov-name">Rescheduled</div>
            </div>
            <div class="ov-card ov-link" onclick="showTab('registrations'); filterByStatus('Waitlisted');">
                <div class="ov-top">
                    <span class="ov-icon ov-amber"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg></span>
                    <span class="ov-label">Status</span>
                </div>
                <div class="ov-num"><?= $status_counts['Waitlisted'] ?></div>
                <div class="ov-name">Waitlisted</div>
            </div>
            <div class="ov-card ov-link" onclick="showTab('registrations'); filterByStatus('Cancelled');">
                <div class="ov-top">
                    <span class="ov-icon ov-gray"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="m15 9-6 6M9 9l6 6"/></svg></span>
                    <span class="ov-label">Status</span>
                </div>
                <div class="ov-num"><?= $status_counts['Cancelled'] ?></div>
                <div class="ov-name">Cancelled</div>
            </div>
        </div>
    </div>
    </section>

    <section class="tab-panel" id="tab-participants">
    <h1>Participants</h1>
    <p class="subtitle">Add a participant and register them for a workshop in one step, and see who is registered.</p>

    <div class="box">
        <h3>Add New Participant</h3>
        <form method="POST">
            <?= csrf_field() ?>
            <div class="form-grid-3">
                <div>
                    <label>First Name</label>
                    <input type="text" name="first_name" maxlength="50" required>
                </div>
                <div>
                    <label>Middle Name <small>(optional)</small></label>
                    <input type="text" name="middle_name" maxlength="50">
                </div>
                <div>
                    <label>Last Name</label>
                    <input type="text" name="last_name" maxlength="50" required>
                </div>
            </div>

            <div class="two-col form-pair">
                <div>
                    <label>Email</label>
                    <input type="email" name="email" required>
                </div>
                <div>
                    <label>Phone Number</label>
                    <input type="text" name="phone" placeholder="09171234567 or +639171234567"
                           pattern="(09|\+639)[0-9]{9}" title="Philippine mobile number starting with 09 or +63" required>
                </div>
            </div>

            <div class="two-col form-pair">
                <div>
                    <label>Username</label>
                    <input type="text" name="username" required>
                </div>
                <div>
                    <label>Password <small>(min. 6 characters)</small></label>
                    <input type="password" name="password" minlength="6" required>
                </div>
            </div>

            <label>Workshop</label>
            <select name="workshop_id" required>
                <option value="">-- Select a Workshop --</option>
                <?php foreach ($open_workshops as $ow):
                    $left = (int) $ow['max_slots'] - (int) $ow['taken'];
                ?>
                    <option value="<?= $ow['id'] ?>"><?= e($ow['title']) ?> - <?= e(fmt_schedule($ow['event_date'], $ow['event_time'])) ?> - <?= $ow['fee'] > 0 ? '₱' . number_format($ow['fee'], 2) : 'FREE' ?> - <?= $left > 0 ? "$left slots left" : 'Full (waitlist)' ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (!$open_workshops): ?>
                <p class="subtitle" style="margin:-10px 0 16px; font-size:13px;">There are no open workshops right now. Add one on the Workshop page first.</p>
            <?php endif; ?>

            <button type="submit" name="add_participant" class="btn-green">Save Participant &amp; Register</button>
        </form>
    </div>

    <div class="box">
        <h3>Participants (<?= count($participants) ?>)</h3>
        <input type="text" id="searchParticipant" placeholder="Search first, middle or last name, username, email or phone..." onkeyup="filterParticipants()">
        <div class="scroll">
            <table id="participantTable">
                <tr>
                    <th>First Name</th>
                    <th>Middle Name</th>
                    <th>Last Name</th>
                    <th>Username</th>
                    <th>Email</th>
                    <th>Phone</th>
                    <th>Registrations</th>
                    <th>Action</th>
                </tr>
                <?php foreach ($participants as $p): ?>
                <tr>
                    <td><strong><?= e($p['first_name']) ?></strong></td>
                    <td><?= e($p['middle_name']) ?></td>
                    <td><strong><?= e($p['last_name']) ?></strong></td>
                    <td><?= e($p['username']) ?></td>
                    <td><?= e($p['email']) ?></td>
                    <td><?= e($p['phone']) ?></td>
                    <td><?= $p['reg_total'] ?></td>
                    <td><button type="button" class="btn-blue btn-sm" data-info="<?= e(json_encode($p)) ?>" onclick="openEditParticipant(this)">Edit</button></td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
    </div>

    <div class="box" id="rosterBox">
        <div class="roster-head">
            <h3 style="margin:0;">Participants per Workshop</h3>
            <div style="display:flex; gap:8px; align-items:center;">
                <select id="rosterSelect" onchange="filterRoster()">
                    <option value="all">All workshops</option>
                <?= ws_pick_options($ws_pick) ?>
            </select>
            </div>
        </div>

        <?php if (!$workshops): ?>
            <p class="center">No workshops yet.</p>
        <?php endif; ?>
        <?php foreach ($workshops as $ws):
            $list = $roster[$ws['id']] ?? [];
            $reg_n  = count(array_filter($list, fn($x) => is_active($x['status'])));
            $wait_n = count($list) - $reg_n;
            $n = 0;
        ?>
        <div class="roster-item" data-ws="<?= $ws['id'] ?>">
            <h4><?= e($ws['title']) ?></h4>
            <div class="roster-meta">
                <?= e(fmt_schedule($ws['event_date'], $ws['event_time'])) ?><?= ' (' . e($ws['status']) . ')' ?> &middot;
                Instructor: <?= e($ws['instructor']) ?> &middot;
                <?= e($ws['venue_name']) ?> (<?= e($ws['building']) ?>, <?= e($ws['floor']) ?>, <?= e($ws['room']) ?>) &middot;
                Registered: <strong><?= $reg_n ?> / <?= (int) $ws['max_slots'] ?></strong>
                <?php if ($wait_n): ?> &middot; Waitlisted: <strong><?= $wait_n ?></strong><?php endif; ?>
            </div>
            <table>
                <tr>
                    <th>#</th>
                    <th>Participant</th>
                    <th>Email</th>
                    <th>Phone</th>
                    <th>Status</th>
                    <th>Payment</th>
                    <th>Attendance</th>
                </tr>
                <?php if (!$list): ?>
                    <tr><td colspan="7" class="center">No participants registered yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($list as $x): $n++; ?>
                <tr>
                    <td><?= $n ?></td>
                    <td><strong><?= e(full_name($x['first_name'], $x['middle_name'], $x['last_name'])) ?></strong></td>
                    <td><?= e($x['email']) ?></td>
                    <td><?= e($x['phone']) ?></td>
                    <td>
                        <span class="badge <?= status_class($x['status']) ?>"><?= e($x['status']) ?></span>
                        <?php if ($x['rescheduled_date']): ?><br><small>New date: <?= e($x['rescheduled_date']) ?></small><?php endif; ?>
                    </td>
                    <td>
                        <span class="badge <?= $x['payment_status'] === 'Paid' ? 'badge-paid' : ($x['payment_status'] === 'Pending' ? 'badge-pending' : 'badge-unpaid') ?>">
                            <?= e($x['payment_status']) ?>
                        </span>
                    </td>
                    <td>
                        <?php if (!is_active($x['status'])): ?>
                            —
                        <?php elseif ($x['event_date'] > date('Y-m-d')): ?>
                            <small>Not yet held</small>
                        <?php else: ?>
                            <?= $x['attended'] ? 'Attended' : 'Not verified' ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <?php endforeach; ?>
    </div>
    </section>

    <section class="tab-panel" id="tab-registrations">
    <div class="box">
        <h3>Participant Registrations</h3>

        <div class="quick-filters">
            <button type="button" class="chip" data-quick="" onclick="quickFilter('')">All <span><?= count($records) ?></span></button>
            <button type="button" class="chip chip-amber" data-quick="verify_pay" onclick="quickFilter('verify_pay')">Payments to verify <span><?= $reg_quick['verify_pay'] ?></span></button>
            <button type="button" class="chip chip-blue" data-quick="verify_attend" onclick="quickFilter('verify_attend')">Attendance to verify <span><?= $reg_quick['verify_attend'] ?></span></button>
            <button type="button" class="chip chip-red" data-quick="unpaid" onclick="quickFilter('unpaid')">Unpaid <span><?= $reg_quick['unpaid'] ?></span></button>
            <form method="POST" class="inline online-sync">
                <?= csrf_field() ?>
                <?php if (paymongo_enabled()): ?>
                    <span class="online-on">Online payments: ON (PayMongo)</span>
                    <button type="submit" name="sync_online" value="1" class="btn-sm btn-blue">Check online payments</button>
                <?php elseif (payment_demo_enabled()): ?>
                    <span class="online-on">Online payments: ON</span>
                <?php else: ?>
                    <span class="online-off">Online payments: OFF (no PayMongo key)</span>
                <?php endif; ?>
                <button type="submit" name="test_paymongo" value="1" class="btn-sm reg-clear">Test PayMongo</button>
            </form>
        </div>

        <div class="reg-toolbar">
            <select id="regWorkshop" onchange="regFiltersChanged()">
                <option value="all">All workshops</option>
                <?= ws_pick_options($ws_pick) ?>
            </select>
            <input type="search" id="regSearch" placeholder="Search name, email or workshop..." oninput="regFiltersChanged()">
            <select id="statusFilter" onchange="regFiltersChanged()">
                <option value="all">All statuses</option>
                <?php foreach ($status_counts as $st => $cnt): ?>
                    <option value="<?= $st ?>"><?= $st ?> (<?= $cnt ?>)</option>
                <?php endforeach; ?>
            </select>
            <select id="regPayment" onchange="regFiltersChanged()">
                <option value="all">All payments</option>
                <option value="Unpaid">Unpaid</option>
                <option value="Pending">Pending verification</option>
                <option value="Paid">Paid</option>
            </select>
            <select id="regAttend" onchange="regFiltersChanged()">
                <option value="all">All attendance</option>
                <option value="unverified">Not verified (held)</option>
                <option value="verified">Attended</option>
                <option value="upcoming">Not yet held</option>
            </select>
            <button type="button" class="btn-sm reg-clear" onclick="clearRegFilters()">Clear filters</button>
        </div>
        <p class="subtitle reg-note">Records are never deleted. A registration's status follows its workshop: change it on the <strong>Workshop</strong> page.</p>
        <div class="scroll-x">
        <table id="regTable">
            <tr>
                <th>Participant</th>
                <th>Workshop</th>
                <th>Status</th>
                <th>Payment</th>
                <th>Attendance</th>
                <th>Certificate</th>
            </tr>
            <?php if (!$records): ?>
                <tr><td colspan="6" class="center">No registrations yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($records as $row): ?>
            <tr data-status="<?= e($row['status']) ?>" data-ws="<?= $row['workshop_id'] ?>" data-pay="<?= e($row['payment_status']) ?>"
                data-att="<?= $row['att_state'] ?>" data-search="<?= e(strtolower(full_name($row['first_name'], $row['middle_name'], $row['last_name']) . ' ' . $row['email'] . ' ' . $row['title'])) ?>">
                <td>
                    <strong><?= e(full_name($row['first_name'], $row['middle_name'], $row['last_name'])) ?></strong><br>
                    <small><?= e($row['email']) ?></small>
                </td>
                <td>
                    <?= e($row['title']) ?><br>
                    <?php if ($row['rescheduled_date']): ?>
                        <small><s><?= e($row['original_date']) ?></s> &rarr; <strong><?= e($row['rescheduled_date']) ?></strong></small>
                    <?php else: ?>
                        <small><?= e($row['event_date']) ?></small>
                    <?php endif; ?>
                </td>
                <td>
                    <span class="badge <?= status_class($row['status']) ?>"><?= e($row['status']) ?></span>
                </td>
                <td>
                    <?php if ($row['status'] === 'Cancelled'): ?>
                        <span class="badge <?= $row['payment_status'] === 'Paid' ? 'badge-paid' : 'badge-unpaid' ?>"><?= e($row['payment_status']) ?></span>
                        <?php if ($row['reference_number']): ?>
                            <br><small><?= e($row['payment_method']) ?> - <?= e($row['reference_number']) ?></small>
                        <?php endif; ?>
                    <?php elseif ($row['payment_status'] === 'Pending'): ?>
                        <span class="badge badge-pending">Pending verification</span><br>
                        <small><?= e($row['payment_method']) ?> - <?= e($row['reference_number']) ?></small><br>
                        <form method="POST" class="inline" onsubmit="return confirm('Verify this payment? It will be marked as Paid.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="verify_pay" value="<?= $row['reg_id'] ?>">
                            <button type="submit" class="btn-green btn-sm">Verify</button>
                        </form>
                        <form method="POST" class="inline" onsubmit="return confirm('Reject this payment? The participant will have to submit it again.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="reject_pay" value="<?= $row['reg_id'] ?>">
                            <button type="submit" class="btn-red btn-sm">Reject</button>
                        </form>
                    <?php else: ?>
                        <form method="POST" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="toggle_pay" value="<?= $row['reg_id'] ?>">
                            <button type="submit" class="badge <?= $row['payment_status'] === 'Paid' ? 'badge-paid' : 'badge-unpaid' ?>">
                                <?= e($row['payment_status']) ?> (Click to change)
                            </button>
                        </form>
                        <?php if ($row['reference_number']): ?>
                            <br><small><?= e($row['payment_method']) ?> - <?= e($row['reference_number']) ?></small>
                        <?php endif; ?>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if (!is_active($row['status'])): ?>
                        —
                    <?php elseif ($row['event_date'] > date('Y-m-d')): ?>
                        <small>Not yet held<br>(<?= e($row['event_date']) ?>)</small>
                    <?php else: ?>
                        <form method="POST" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="toggle_attend" value="<?= $row['reg_id'] ?>">
                            <button type="submit" class="badge <?= $row['attended'] ? 'badge-paid' : 'badge-unpaid' ?>">
                                <?= $row['attended'] ? 'Attended' : 'Not verified' ?> (Click to change)
                            </button>
                        </form>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if (certificate_ready($row['status'], $row['payment_status'], $row['event_date'], $row['attended'])): ?>
                        <a href="certificate.php?id=<?= $row['reg_id'] ?>" target="_blank" class="badge badge-paid" style="cursor:pointer; text-decoration:underline;" title="Open certificate">Ready</a>
                    <?php else: ?>
                        <small>Locked</small>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            <tr id="regEmpty" style="display:none;"><td colspan="6" class="center muted">No registrations match these filters.</td></tr>
        </table>
        </div>

        <div class="pager">
            <div class="pager-info" id="regInfo"></div>
            <div class="pager-controls">
                <select id="regPageSize" onchange="regFiltersChanged()">
                    <option value="25">25 per page</option>
                    <option value="50">50 per page</option>
                    <option value="100">100 per page</option>
                </select>
                <button type="button" class="btn-sm pager-btn" id="regPrev" onclick="regGoPage(regPage - 1)">&lsaquo; Prev</button>
                <span id="regPages"></span>
                <button type="button" class="btn-sm pager-btn" id="regNext" onclick="regGoPage(regPage + 1)">Next &rsaquo;</button>
            </div>
        </div>
    </div>

    <div class="box">
        <h3>Status History</h3>
        <p class="subtitle" style="margin-bottom:10px;">The latest 50 status changes, kept for documentation and tracking.</p>
        <div class="scroll">
        <table>
            <tr>
                <th>When</th>
                <th>Participant</th>
                <th>Workshop</th>
                <th>Change</th>
                <th>Note</th>
                <th>By</th>
            </tr>
            <?php if (!$history): ?>
                <tr><td colspan="6" class="center">No status changes yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($history as $h): ?>
            <tr>
                <td><small><?= e(date("M d, Y g:i A", strtotime($h['changed_at']))) ?></small></td>
                <td><?= e(full_name($h['first_name'], $h['middle_name'], $h['last_name'])) ?></td>
                <td><small><?= e($h['title']) ?></small></td>
                <td>
                    <?php if ($h['old_status']): ?><span class="badge <?= status_class($h['old_status']) ?>"><?= e($h['old_status']) ?></span> &rarr;<?php endif; ?>
                    <span class="badge <?= status_class($h['new_status']) ?>"><?= e($h['new_status']) ?></span>
                </td>
                <td><small><?= e($h['note']) ?></small></td>
                <td><small><?= $h['changed_by'] ? e($h['changed_by']) . ($h['changed_role'] === 'admin' ? ' (admin)' : '') : 'System' ?></small></td>
            </tr>
            <?php endforeach; ?>
        </table>
        </div>
    </div>
    </section>

    <section class="tab-panel" id="tab-workshops">
    <div class="box">
        <h3>Workshop List (<?= count($workshops) ?>)</h3>
        <div>
        <table>
            <tr>
                <th>Workshop</th>
                <th>Schedule</th>
                <th>Action</th>
            </tr>
            <?php if (!$workshops): ?>
                <tr><td colspan="3" class="center">No workshops yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($workshops as $ws):
                $ws_info = e(json_encode([
                    'id' => $ws['id'], 'title' => $ws['title'], 'count' => (int) $ws['notify_count'],
                    'date' => $ws['event_date'], 'time' => $ws['event_time'] ? substr($ws['event_time'], 0, 5) : '',
                    'venue_id' => $ws['venue_id'], 'status' => $ws['status'],
                    'schedule' => fmt_schedule($ws['event_date'], $ws['event_time']),
                    'venue' => $ws['venue_name'] . " ({$ws['building']}, {$ws['floor']}, {$ws['room']})",
                ]));
            ?>
            <tr<?= in_array($ws['status'], ['Cancelled', 'Done'], true) ? ' class="row-muted"' : '' ?>>
                <td>
                    <strong><?= e($ws['title']) ?></strong>
                    <span class="badge <?= status_class($ws['status']) ?>"><?= e($ws['status']) ?></span><br>
                    <small><?= e($ws['venue_name']) ?> &middot; <?= $ws['fee'] > 0 ? "₱" . number_format($ws['fee'], 2) : "FREE" ?> &middot; <?= (int) $ws['notify_count'] ?> registered</small>
                </td>
                <td><small><?= e(fmt_schedule($ws['event_date'], $ws['event_time'])) ?></small></td>
                <td class="actions">
                    <?php if ($ws['status'] === 'Cancelled'): ?>
                        <button type="button" class="btn-blue btn-sm" data-info="<?= e(json_encode($ws)) ?>" onclick="openEditWorkshop(this)">Edit</button>
                    <?php elseif ($ws['status'] === 'Done'): ?>
                        <button type="button" class="btn-blue btn-sm" data-info="<?= e(json_encode($ws)) ?>" onclick="openEditWorkshop(this)">Edit</button>
                        <button type="button" class="btn-amber btn-sm" data-info="<?= $ws_info ?>" onclick="openWorkshopStatus(this)">Change Status</button>
                    <?php else: ?>
                        <button type="button" class="btn-blue btn-sm" data-info="<?= e(json_encode($ws)) ?>" onclick="openEditWorkshop(this)">Edit</button>
                        <button type="button" class="btn-amber btn-sm" data-info="<?= $ws_info ?>" onclick="openWorkshopStatus(this)">Change Status</button>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
        </div>
    </div>

    <div class="two-col">
        <div class="box">
            <h3>Add New Workshop</h3>
            <form method="POST">
                <?= csrf_field() ?>
                <label>Workshop Title</label>
                <input type="text" name="title" required>

                <label>Category</label>
                <input type="text" name="category" placeholder="e.g. Culinary Arts" required>

                <label>Instructor</label>
                <input type="text" name="instructor" required>

                <label>Venue</label>
                <select name="venue_id" required>
                    <?php foreach ($venues as $v): ?>
                        <option value="<?= $v['id'] ?>"><?= e($v['venue_name']) ?> (<?= e($v['building']) ?>, <?= e($v['floor']) ?>, <?= e($v['room']) ?>)</option>
                    <?php endforeach; ?>
                </select>

                <label>Event Date</label>
                <input type="date" name="event_date" required>

                <label>Start Time <small>(optional)</small></label>
                <input type="time" name="event_time">

                <label>Fee (0 for Free)</label>
                <input type="number" step="0.01" min="0" name="fee" value="0" required>

                <label>Max Slots</label>
                <input type="number" min="1" name="max_slots" value="30" required>

                <label>Description</label>
                <textarea name="description" rows="2"></textarea>

                <button type="submit" name="add_workshop" class="btn-green">Save Workshop</button>
            </form>
        </div>

        <div class="box">
            <h3>Add New Venue</h3>
            <form method="POST">
                <?= csrf_field() ?>
                <label>Venue Name</label>
                <input type="text" name="venue_name" required>

                <label>Building</label>
                <input type="text" name="building" placeholder="e.g. Building A" required>

                <label>Floor</label>
                <input type="text" name="floor" placeholder="e.g. 2nd Floor" required>

                <label>Room</label>
                <input type="text" name="room" placeholder="e.g. Room 204" required>

                <label>Capacity</label>
                <input type="number" min="1" name="capacity" value="50" required>

                <button type="submit" name="add_venue" class="btn-blue btn-full">Save Venue</button>
            </form>
        </div>
    </div>

    <div class="box">
        <h3>Venue List (<?= count($venues) ?>)</h3>
        <table>
            <tr>
                <th>Venue</th>
                <th>Location</th>
                <th>Capacity</th>
            </tr>
            <?php if (!$venues): ?>
                <tr><td colspan="3" class="center">No venues yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($venues as $v): ?>
            <tr>
                <td><strong><?= e($v['venue_name']) ?></strong></td>
                <td><small><?= e($v['building']) ?>, <?= e($v['floor']) ?>, <?= e($v['room']) ?></small></td>
                <td><?= (int) $v['capacity'] ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>

    <div class="box" id="notifHistory">
        <div class="roster-head">
            <h3 style="margin:0;">Notification History</h3>
            <select id="historySelect" onchange="filterHistory()">
                <option value="all">All workshops</option>
                <?= ws_pick_options($ws_pick) ?>
            </select>
        </div>
        <p class="subtitle" style="margin-bottom:10px;">Every cancellation and reschedule, who was notified, and whether each email was delivered.
            <?php if ($email_failed_total): ?><br><strong style="color:#b91c1c;"><?= $email_failed_total ?> email(s) failed.</strong> Check the email settings (README &gt; Email), then press Retry.<?php endif; ?></p>

        <?php if (!$changes): ?>
            <p class="center subtitle">No workshop has been cancelled or rescheduled yet.</p>
        <?php endif; ?>
        <?php foreach ($changes as $c): ?>
        <div class="change-item" data-ws="<?= $c['workshop_id'] ?>">
            <div class="change-head">
                <span class="badge <?= status_class($c['change_type']) ?>"><?= e($c['change_type']) ?></span>
                <strong><?= e($c['title']) ?></strong>
                <small class="muted">&middot; <?= e(date("M d, Y g:i A", strtotime($c['created_at']))) ?><?= $c['admin_name'] ? ' by ' . e($c['admin_name']) : '' ?></small>
            </div>
            <div class="change-body">
                <?php if ($c['change_type'] === 'Rescheduled'): ?>
                    <div><small>Previous:</small> <s><?= e(fmt_schedule($c['old_date'], $c['old_time'])) ?></s> &middot; <?= e($c['old_venue']) ?></div>
                    <div><small>New:</small> <strong><?= e(fmt_schedule($c['new_date'], $c['new_time'])) ?></strong> &middot; <?= e($c['new_venue']) ?></div>
                    <div><small>Details:</small> <?= e($c['reason']) ?></div>
                <?php else: ?>
                    <div><small>Original schedule:</small> <?= e(fmt_schedule($c['old_date'], $c['old_time'])) ?> &middot; <?= e($c['old_venue']) ?></div>
                    <div><small>Reason:</small> <?= e($c['reason']) ?></div>
                <?php endif; ?>
            </div>
            <div class="change-stats">
                <span>Notified in system: <strong><?= (int) $c['total'] ?></strong> (<?= (int) $c['read_n'] ?> read)</span>
                <span class="badge badge-paid">Sent <?= (int) $c['sent_n'] ?></span>
                <span class="badge badge-pending">Pending <?= (int) $c['pending_n'] ?></span>
                <span class="badge badge-unpaid">Failed <?= (int) $c['failed_n'] ?></span>
                <?php if ($c['failed_n'] > 0): ?>
                    <form method="POST" class="inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="retry_emails" value="<?= $c['id'] ?>">
                        <button type="submit" class="btn-blue btn-sm">Retry failed emails</button>
                    </form>
                <?php endif; ?>
            </div>
            <?php if (!empty($change_recipients[$c['id']])): ?>
            <details>
                <summary>View recipients (<?= count($change_recipients[$c['id']]) ?>)</summary>
                <table>
                    <tr><th>Participant</th><th>Email</th><th>Email Status</th><th>Read</th></tr>
                    <?php foreach ($change_recipients[$c['id']] as $rc): ?>
                    <tr>
                        <td><?= e(full_name($rc['first_name'], $rc['middle_name'], $rc['last_name'])) ?></td>
                        <td><small><?= e($rc['email_to']) ?></small></td>
                        <td>
                            <span class="badge <?= $rc['email_status'] === 'Sent' ? 'badge-paid' : ($rc['email_status'] === 'Failed' ? 'badge-unpaid' : 'badge-pending') ?>"><?= e($rc['email_status']) ?></span>
                            <?php if ($rc['email_status'] === 'Failed' && $rc['email_error']): ?><br><small class="muted"><?= e($rc['email_error']) ?></small><?php endif; ?>
                        </td>
                        <td><?= $rc['is_read'] ? 'Yes' : 'No' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            </details>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>

        <h4 style="margin:22px 0 6px;">Registration Updates <small class="muted">(individual status changes, latest 50)</small></h4>
        <?php if ($reg_failed): ?>
            <form method="POST" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="retry_emails" value="registration">
                <button type="submit" class="btn-blue btn-sm" style="margin-bottom:8px;">Retry failed emails (<?= $reg_failed ?>)</button>
            </form>
        <?php endif; ?>
        <div class="scroll">
        <table>
            <tr><th>When</th><th>Participant</th><th>Workshop</th><th>Email Status</th><th>Read</th></tr>
            <?php if (!$reg_notifs): ?>
                <tr><td colspan="5" class="center">None yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($reg_notifs as $rn): ?>
            <tr class="change-item" data-ws="<?= $rn['workshop_id'] ?>">
                <td><small><?= e(date("M d, Y g:i A", strtotime($rn['created_at']))) ?></small></td>
                <td><?= e(full_name($rn['first_name'], $rn['middle_name'], $rn['last_name'])) ?></td>
                <td><small><?= e($rn['title']) ?></small></td>
                <td>
                    <span class="badge <?= $rn['email_status'] === 'Sent' ? 'badge-paid' : ($rn['email_status'] === 'Failed' ? 'badge-unpaid' : 'badge-pending') ?>"><?= e($rn['email_status']) ?></span>
                    <?php if ($rn['email_status'] === 'Failed' && $rn['email_error']): ?><br><small class="muted"><?= e($rn['email_error']) ?></small><?php endif; ?>
                </td>
                <td><?= $rn['is_read'] ? 'Yes' : 'No' ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        </div>
    </div>
    </section>

    <section class="tab-panel" id="tab-reports">
    <div class="box">
        <div class="roster-head">
            <h3 style="margin:0;">Reports</h3>
            <select id="reportWorkshop" onchange="updateReports()">
                <option value="all">All workshops</option>
                <?= ws_pick_options($ws_pick) ?>
            </select>
        </div>

        <div class="report-cards">
            <button type="button" class="report-card active" data-report="registered" onclick="showReport('registered')">
                <span class="report-num" id="cnt-registered">0</span>
                <span class="report-name">Registered</span>
                <span class="report-desc">Everyone who signed up</span>
            </button>
            <button type="button" class="report-card" data-report="attended" onclick="showReport('attended')">
                <span class="report-num ov-green" id="cnt-attended">0</span>
                <span class="report-name">Attended</span>
                <span class="report-desc">Attendance verified</span>
            </button>
            <button type="button" class="report-card" data-report="absent" onclick="showReport('absent')">
                <span class="report-num" style="color:#dc2626;" id="cnt-absent">0</span>
                <span class="report-name">Did Not Attend</span>
                <span class="report-desc">Workshop held, not verified</span>
            </button>
            <div class="report-card report-rate">
                <span class="report-num ov-blue" id="cnt-rate">&mdash;</span>
                <span class="report-name">Attendance Rate</span>
                <span class="report-desc">Attended out of held</span>
            </div>
        </div>

        <div class="report-panel" id="report-registered">
        <div class="scroll-x">
        <table class="report-table">
            <tr>
                <th>#</th>
                <th>Participant</th>
                <th>Contact</th>
                <th>Workshop</th>
                <th>Status</th>
                <th>Registered On</th>
            </tr>
            <?php foreach ($report_registered as $x): ?>
            <tr data-ws="<?= $x['workshop_id'] ?>">
                <td class="rownum"></td>
                <td><strong><?= e(full_name($x['first_name'], $x['middle_name'], $x['last_name'])) ?></strong></td>
                <td><small><?= e($x['email']) ?><br><?= e($x['phone']) ?></small></td>
                <td><?= e($x['title']) ?><br><small class="muted"><?= e(fmt_schedule($x['event_date'], $x['event_time'])) ?></small></td>
                <td><span class="badge <?= status_class($x['status']) ?>"><?= e($x['status']) ?></span></td>
                <td><small><?= e(date("M d, Y", strtotime($x['registered_at']))) ?></small></td>
            </tr>
            <?php endforeach; ?>
            <tr class="report-empty"><td colspan="6" class="center muted">No registrations.</td></tr>
        </table>
        </div>
        </div>

        <div class="report-panel" id="report-attended">
        <div class="scroll-x">
        <table class="report-table">
            <tr>
                <th>#</th>
                <th>Participant</th>
                <th>Contact</th>
                <th>Workshop</th>
                <th>Payment</th>
                <th>Certificate</th>
            </tr>
            <?php foreach ($report_attended as $x): ?>
            <tr data-ws="<?= $x['workshop_id'] ?>">
                <td class="rownum"></td>
                <td><strong><?= e(full_name($x['first_name'], $x['middle_name'], $x['last_name'])) ?></strong></td>
                <td><small><?= e($x['email']) ?><br><?= e($x['phone']) ?></small></td>
                <td><?= e($x['title']) ?><br><small class="muted"><?= e(fmt_schedule($x['event_date'], $x['event_time'])) ?></small></td>
                <td><span class="badge <?= $x['payment_status'] === 'Paid' ? 'badge-paid' : ($x['payment_status'] === 'Pending' ? 'badge-pending' : 'badge-unpaid') ?>"><?= e($x['payment_status']) ?></span></td>
                <td><?= certificate_ready($x['status'], $x['payment_status'], $x['event_date'], $x['attended']) ? '<span class="badge badge-paid">Ready</span>' : '<small class="muted">Locked (not paid)</small>' ?></td>
            </tr>
            <?php endforeach; ?>
            <tr class="report-empty"><td colspan="6" class="center muted">No verified attendance yet.</td></tr>
        </table>
        </div>
        </div>

        <div class="report-panel" id="report-absent">
        <div class="scroll-x">
        <table class="report-table">
            <tr>
                <th>#</th>
                <th>Participant</th>
                <th>Contact</th>
                <th>Workshop</th>
                <th>Status</th>
                <th>Payment</th>
            </tr>
            <?php foreach ($report_absent as $x): ?>
            <tr data-ws="<?= $x['workshop_id'] ?>">
                <td class="rownum"></td>
                <td><strong><?= e(full_name($x['first_name'], $x['middle_name'], $x['last_name'])) ?></strong></td>
                <td><small><?= e($x['email']) ?><br><?= e($x['phone']) ?></small></td>
                <td><?= e($x['title']) ?><br><small class="muted"><?= e(fmt_schedule($x['event_date'], $x['event_time'])) ?></small></td>
                <td><span class="badge <?= status_class($x['status']) ?>"><?= e($x['status']) ?></span></td>
                <td><span class="badge <?= $x['payment_status'] === 'Paid' ? 'badge-paid' : ($x['payment_status'] === 'Pending' ? 'badge-pending' : 'badge-unpaid') ?>"><?= e($x['payment_status']) ?></span></td>
            </tr>
            <?php endforeach; ?>
            <tr class="report-empty"><td colspan="6" class="center muted">Nobody is missing: everyone in held workshops was verified.</td></tr>
        </table>
        </div>
        </div>

        <p class="subtitle" style="margin:16px 0 0; font-size:13px;">"Did Not Attend" lists confirmed or rescheduled participants of workshops that have already been held whose attendance was not verified. If someone did come, verify them on the Registrations page and they move to "Attended".</p>
    </div>
    </section>

</main>
<div id="editParticipantBox" class="modal">
    <div class="modal-content modal-wide">
        <h3>Edit Participant</h3>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="user_id" id="epId">

            <label>First Name</label>
            <input type="text" name="first_name" id="epFirst" maxlength="50" required>

            <label>Middle Name <small>(optional)</small></label>
            <input type="text" name="middle_name" id="epMiddle" maxlength="50">

            <label>Last Name</label>
            <input type="text" name="last_name" id="epLast" maxlength="50" required>

            <label>Username</label>
            <input type="text" name="username" id="epUsername" required>

            <label>Email</label>
            <input type="email" name="email" id="epEmail" required>

            <label>Phone Number</label>
            <input type="text" name="phone" id="epPhone" pattern="(09|\+639)[0-9]{9}" title="Philippine mobile number starting with 09 or +63" required>

            <label>New Password <small>(leave blank to keep the current password)</small></label>
            <input type="password" name="password" id="epPassword" minlength="6" autocomplete="new-password">

            <button type="submit" name="edit_participant" class="btn-green">Save Changes</button>
            <button type="button" class="btn-red btn-full" onclick="closeBox('editParticipantBox')">Close</button>
        </form>
    </div>
</div>

<div id="workshopStatusBox" class="modal">
    <div class="modal-content modal-wide">
        <h3>Update Workshop Status</h3>
        <p style="margin:0 0 4px;"><strong id="wsTitle"></strong></p>
        <p class="subtitle" style="margin:0 0 14px;"><span id="wsCurrentSched"></span><br>Current status: <span id="wsCurrent" class="badge"></span></p>
        <form method="POST" onsubmit="return confirmWorkshopStatus();">
            <?= csrf_field() ?>
            <input type="hidden" name="update_workshop_status" id="wsId">

            <label>New Status</label>
            <select name="new_status" id="wsStatus" onchange="toggleWorkshopFields()" required>
                <option value="Confirmed">Confirmed</option>
                <option value="Rescheduled">Rescheduled</option>
                <option value="Done">Done</option>
                <option value="Cancelled">Cancelled</option>
            </select>
            <div id="wsHelp" class="subtitle" style="margin:-10px 0 18px; font-size:12px;"></div>

            <div id="wsReschedFields">
                <div class="two-col" style="gap:14px;">
                    <div>
                        <label>New Date</label>
                        <input type="date" name="new_date" id="wsDate" min="<?= date('Y-m-d') ?>">
                    </div>
                    <div>
                        <label>New Start Time <small>(optional)</small></label>
                        <input type="time" name="new_time" id="wsTime">
                    </div>
                </div>
                <label>Venue</label>
                <select name="new_venue_id" id="wsVenue">
                    <?php foreach ($venues as $v): ?>
                        <option value="<?= $v['id'] ?>"><?= e($v['venue_name']) ?> (<?= e($v['building']) ?>, <?= e($v['floor']) ?>, <?= e($v['room']) ?>)</option>
                    <?php endforeach; ?>
                </select>
                <label>Rescheduling Details <small>(sent to participants)</small></label>
                <textarea name="details" id="wsDetails" rows="3" maxlength="1000" placeholder="e.g. Moved because the venue is being used for the school assembly."></textarea>
            </div>

            <div id="wsCancelFields">
                <label>Reason for Cancellation <small>(sent to participants)</small></label>
                <textarea name="reason" id="wsReason" rows="3" maxlength="1000" placeholder="e.g. The instructor is unavailable due to an emergency."></textarea>
            </div>

            <div class="notify-count" id="wsNotify"></div>

            <button type="submit" class="btn-green" id="wsSubmit">Save Status</button>
            <button type="button" class="btn-red btn-full" onclick="closeBox('workshopStatusBox')">Close</button>
        </form>
    </div>
</div>

<div id="editWorkshopBox" class="modal">
    <div class="modal-content modal-wide">
        <h3 id="ewHeading">Edit Workshop</h3>
        <div class="notify-count" id="ewRerunNote" style="display:none;"></div>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="workshop_id" id="ewId">

            <label>Workshop Title</label>
            <input type="text" name="title" id="ewTitle" required>

            <label>Category</label>
            <input type="text" name="category" id="ewCategory" required>

            <label>Instructor</label>
            <input type="text" name="instructor" id="ewInstructor" required>

            <div id="ewScheduleWrap">
                <label>Schedule &amp; Venue</label>
                <div class="readonly-field" id="ewSchedule"></div>
                <small class="muted" style="display:block; margin:-8px 0 14px;">To change the date, time or venue, close this and use <strong>Change Status &gt; Rescheduled</strong> so participants are notified.</small>
            </div>

            <div id="ewRerunFields" style="display:none;">
                <div class="two-col" style="gap:14px;">
                    <div>
                        <label>New Date</label>
                        <input type="date" name="event_date" id="ewNewDate" min="<?= date('Y-m-d') ?>">
                    </div>
                    <div>
                        <label>Start Time <small>(optional)</small></label>
                        <input type="time" name="event_time" id="ewNewTime">
                    </div>
                </div>
                <label>Venue</label>
                <select name="venue_id" id="ewNewVenue">
                    <?php foreach ($venues as $v): ?>
                        <option value="<?= $v['id'] ?>"><?= e($v['venue_name']) ?> (<?= e($v['building']) ?>, <?= e($v['floor']) ?>, <?= e($v['room']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <label>Fee (0 for Free) <small>(applies to unpaid registrations only)</small></label>
            <input type="number" step="0.01" min="0" name="fee" id="ewFee" required>

            <label>Max Slots</label>
            <input type="number" min="1" name="max_slots" id="ewSlots" required>

            <label>Description</label>
            <textarea name="description" id="ewDescription" rows="3"></textarea>

            <button type="submit" name="edit_workshop" class="btn-green" id="ewSubmit">Save Changes</button>
            <button type="button" class="btn-red btn-full" onclick="closeBox('editWorkshopBox')">Close</button>
        </form>
    </div>
</div>

<script>
function closeBox(id) {
    document.getElementById(id).style.display = 'none';
}

function openEditParticipant(btn) {
    var d = JSON.parse(btn.dataset.info);
    document.getElementById('epId').value = d.id;
    document.getElementById('epFirst').value = d.first_name || '';
    document.getElementById('epMiddle').value = d.middle_name || '';
    document.getElementById('epLast').value = d.last_name || '';
    document.getElementById('epUsername').value = d.username || '';
    document.getElementById('epEmail').value = d.email || '';
    document.getElementById('epPhone').value = d.phone || '';
    document.getElementById('epPassword').value = '';
    document.getElementById('editParticipantBox').style.display = 'flex';
}

function openEditWorkshop(btn) {
    var d = JSON.parse(btn.dataset.info);
    document.getElementById('ewId').value = d.id;
    document.getElementById('ewTitle').value = d.title || '';
    document.getElementById('ewCategory').value = d.category || '';
    document.getElementById('ewInstructor').value = d.instructor || '';
    document.getElementById('ewSchedule').innerText = d.event_date + (d.event_time ? ' ' + d.event_time.substring(0, 5) : '')
        + ' - ' + d.venue_name + ' (' + d.building + ', ' + d.floor + ', ' + d.room + ')';
    document.getElementById('ewFee').value = d.fee;
    document.getElementById('ewSlots').value = d.max_slots;
    document.getElementById('ewDescription').value = d.description || '';

    // A Done workshop is edited to run it again with a new schedule.
    var rerun = d.status === 'Done' || d.status === 'Cancelled';
    document.getElementById('ewRerunNote').innerHTML = 'This workshop is <strong>' + d.status + '</strong>. Choose a new date to run it again: '
        + 'it will open for registration as a new schedule, and the ' + (d.status === 'Done' ? 'finished' : 'cancelled')
        + ' run stays in the list with its records.';
    document.getElementById('ewHeading').innerText = rerun ? 'Run Workshop Again' : 'Edit Workshop';
    document.getElementById('ewRerunNote').style.display = rerun ? '' : 'none';
    document.getElementById('ewScheduleWrap').style.display = rerun ? 'none' : '';
    document.getElementById('ewRerunFields').style.display = rerun ? '' : 'none';
    document.getElementById('ewNewDate').required = rerun;
    document.getElementById('ewNewDate').value = '';
    document.getElementById('ewNewTime').value = d.event_time ? d.event_time.substring(0, 5) : '';
    document.getElementById('ewNewVenue').value = d.venue_id;
    document.getElementById('ewSubmit').innerText = rerun ? 'Open for Registration Again' : 'Save Changes';
    document.getElementById('editWorkshopBox').style.display = 'flex';
}

function filterRoster() {
    var v = document.getElementById('rosterSelect').value;
    document.querySelectorAll('.roster-item').forEach(function (el) {
        el.style.display = (v === 'all' || el.dataset.ws === v) ? '' : 'none';
    });
}

</script>
<script>
// Sidebar navigation: show one section at a time and remember the last one
// (so you stay on the same section after saving a form).
function showTab(name) {
    if (name === 'portal') { name = 'participants'; }
    if (!document.getElementById('tab-' + name)) { name = 'dashboard'; }
    document.querySelectorAll('.tab-panel').forEach(function (p) {
        p.classList.toggle('active', p.id === 'tab-' + name);
    });
    document.querySelectorAll('.nav-btn').forEach(function (b) {
        b.classList.toggle('active', b.dataset.tab === name);
    });
    try { localStorage.setItem('adminTab', name); } catch (e) {}
    if (history.replaceState) { history.replaceState(null, '', '#' + name); }
    window.scrollTo(0, 0);
}

(function () {
    var saved = location.hash.replace('#', '');
    if (!saved) { try { saved = localStorage.getItem('adminTab') || ''; } catch (e) {} }
    showTab(saved || 'dashboard');
})();

// ---------- Registrations: search, filters, quick filters and pages ----------
var regPage = 1, regQuick = '';
var REG_FIELDS = ['regSearch', 'regWorkshop', 'statusFilter', 'regPayment', 'regAttend', 'regPageSize'];

function regSave() {
    var st = { page: regPage, quick: regQuick };
    REG_FIELDS.forEach(function (id) { st[id] = document.getElementById(id).value; });
    try { localStorage.setItem('regFilters', JSON.stringify(st)); } catch (e) {}
}

function regLoad() {
    try {
        var st = JSON.parse(localStorage.getItem('regFilters') || 'null');
        if (!st) { return; }
        REG_FIELDS.forEach(function (id) {
            var el = document.getElementById(id);
            if (st[id] !== undefined) { el.value = st[id]; }
            if (el.tagName === 'SELECT' && el.selectedIndex < 0) { el.selectedIndex = 0; }
        });
        regPage = st.page || 1;
        regQuick = st.quick || '';
    } catch (e) {}
}

function regMatches(tr) {
    var q = document.getElementById('regSearch').value.trim().toLowerCase();
    var ws = document.getElementById('regWorkshop').value;
    var st = document.getElementById('statusFilter').value;
    var pay = document.getElementById('regPayment').value;
    var att = document.getElementById('regAttend').value;
    var d = tr.dataset;
    if (q && d.search.indexOf(q) === -1) { return false; }
    if (ws !== 'all' && d.ws !== ws) { return false; }
    if (st !== 'all' && d.status !== st) { return false; }
    if (pay !== 'all' && d.pay !== pay) { return false; }
    if (att !== 'all' && d.att !== att) { return false; }
    if (regQuick === 'verify_pay' && !(d.pay === 'Pending' && d.status !== 'Cancelled')) { return false; }
    if (regQuick === 'verify_attend' && d.att !== 'unverified') { return false; }
    if (regQuick === 'unpaid' && !(d.pay === 'Unpaid' && (d.status === 'Confirmed' || d.status === 'Rescheduled'))) { return false; }
    return true;
}

function filterRegistrations() {
    var rows = Array.prototype.slice.call(document.querySelectorAll('#regTable tr[data-status]'));
    var matched = rows.filter(regMatches);
    var size = parseInt(document.getElementById('regPageSize').value, 10) || 25;
    var pages = Math.max(1, Math.ceil(matched.length / size));
    if (regPage > pages) { regPage = pages; }
    if (regPage < 1) { regPage = 1; }
    var from = (regPage - 1) * size, to = from + size;

    rows.forEach(function (tr) { tr.style.display = 'none'; });
    matched.slice(from, to).forEach(function (tr) { tr.style.display = ''; });

    var empty = document.getElementById('regEmpty');
    if (empty) { empty.style.display = (matched.length === 0 && rows.length) ? '' : 'none'; }
    document.getElementById('regInfo').innerText = matched.length
        ? 'Showing ' + (from + 1) + '-' + Math.min(to, matched.length) + ' of ' + matched.length
          + (matched.length !== rows.length ? ' (filtered from ' + rows.length + ')' : '')
        : 'No results';
    document.getElementById('regPrev').disabled = regPage <= 1;
    document.getElementById('regNext').disabled = regPage >= pages;

    // Page number buttons: first, last and two around the current page.
    var html = '';
    for (var p = 1; p <= pages; p++) {
        if (p === 1 || p === pages || Math.abs(p - regPage) <= 2) {
            html += '<button type="button" class="btn-sm pager-btn' + (p === regPage ? ' active' : '') + '" onclick="regGoPage(' + p + ')">' + p + '</button>';
        } else if (html.slice(-3) !== '...') {
            html += '<span class="pager-gap">...</span>';
        }
    }
    document.getElementById('regPages').innerHTML = html;

    document.querySelectorAll('.quick-filters .chip').forEach(function (c) {
        c.classList.toggle('active', c.dataset.quick === regQuick);
    });
    regSave();
}

function regFiltersChanged() {
    regPage = 1;
    filterRegistrations();
}

function regGoPage(p) {
    regPage = p;
    filterRegistrations();
    document.getElementById('regTable').scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function quickFilter(name) {
    regQuick = name;
    regPage = 1;
    filterRegistrations();
}

function clearRegFilters() {
    document.getElementById('regSearch').value = '';
    ['regWorkshop', 'statusFilter', 'regPayment', 'regAttend'].forEach(function (id) {
        document.getElementById(id).value = 'all';
    });
    regQuick = '';
    regFiltersChanged();
}

// Used by the dashboard cards: show one status (or everything).
function filterByStatus(status) {
    clearRegFilters();
    document.getElementById('statusFilter').value = status;
    regFiltersChanged();
}

if (document.getElementById('regTable')) {
    regLoad();
    filterRegistrations();
}

var TODAY = '<?= date('Y-m-d') ?>';
var wsHelp = {
    'Done': 'The workshop has been held. It closes for registration and can no longer be rescheduled or cancelled. Attendance and certificates still work.',
    'Confirmed': 'The workshop goes ahead as scheduled. No notifications are sent.',
    'Rescheduled': 'Choose the new date, time and venue. Registered participants are notified automatically.',
    'Cancelled': 'The workshop will not happen. Registrations are marked Cancelled and participants are notified. This cannot be undone.'
};
var wsData = null;

function openWorkshopStatus(btn) {
    wsData = JSON.parse(btn.dataset.info);
    document.getElementById('wsId').value = wsData.id;
    document.getElementById('wsTitle').innerText = wsData.title;
    document.getElementById('wsCurrentSched').innerText = wsData.schedule + ' - ' + wsData.venue;
    var cur = document.getElementById('wsCurrent');
    cur.innerText = wsData.status;
    cur.className = 'badge status-' + wsData.status.toLowerCase();
    // Which statuses can be chosen from the current one.
    var isDone = wsData.status === 'Done';
    var opts = document.getElementById('wsStatus').options;
    for (var i = 0; i < opts.length; i++) {
        var o = opts[i];
        if (isDone) {
            o.disabled = !(o.value === 'Confirmed' || o.value === 'Done');
        } else if (o.value === 'Done') {
            o.disabled = wsData.date > TODAY;
            o.text = wsData.date > TODAY ? 'Done (available on ' + wsData.date + ')' : 'Done';
        } else {
            o.disabled = false;
        }
    }
    document.getElementById('wsStatus').value = wsData.status;
    document.getElementById('wsDate').value = wsData.date;
    document.getElementById('wsTime').value = wsData.time;
    document.getElementById('wsVenue').value = wsData.venue_id;
    document.getElementById('wsDetails').value = '';
    document.getElementById('wsReason').value = '';
    toggleWorkshopFields();
    document.getElementById('workshopStatusBox').style.display = 'flex';
}

function toggleWorkshopFields() {
    var v = document.getElementById('wsStatus').value;
    var resched = v === 'Rescheduled', cancel = v === 'Cancelled';
    document.getElementById('wsReschedFields').style.display = resched ? '' : 'none';
    document.getElementById('wsCancelFields').style.display = cancel ? '' : 'none';
    document.getElementById('wsDate').required = resched;
    document.getElementById('wsDetails').required = resched;
    document.getElementById('wsReason').required = cancel;
    document.getElementById('wsHelp').innerText = wsHelp[v] || '';

    var note = document.getElementById('wsNotify');
    var btn = document.getElementById('wsSubmit');
    if (resched || cancel) {
        note.style.display = '';
        note.className = 'notify-count' + (cancel ? ' notify-danger' : '');
        note.innerHTML = '<strong>' + wsData.count + '</strong> participant(s) will be notified in the system and by email after you confirm.'
            + (cancel ? ' Their registrations will be marked Cancelled. No records are deleted.' : '');
        btn.innerText = cancel ? 'Confirm Cancellation & Notify' : 'Confirm & Notify Participants';
        btn.className = cancel ? 'btn-red btn-full' : 'btn-green';
    } else {
        note.style.display = 'none';
        btn.innerText = 'Save Status';
        btn.className = 'btn-green';
    }
}

function confirmWorkshopStatus() {
    var v = document.getElementById('wsStatus').value;
    if (v === 'Cancelled') {
        return confirm('Cancel "' + wsData.title + '" and notify ' + wsData.count + ' participant(s)? This cannot be undone.');
    }
    if (v === 'Rescheduled') {
        return confirm('Save the new schedule and notify ' + wsData.count + ' participant(s) now?');
    }
    return true;
}

var currentReport = 'registered';

function showReport(name) {
    currentReport = name;
    document.querySelectorAll('.report-card[data-report]').forEach(function (c) {
        c.classList.toggle('active', c.dataset.report === name);
    });
    document.querySelectorAll('.report-panel').forEach(function (p) {
        p.style.display = (p.id === 'report-' + name) ? '' : 'none';
    });
}

// Filters all three reports by workshop, renumbers the rows and updates the counts.
function updateReports() {
    var ws = document.getElementById('reportWorkshop').value;
    var counts = {};
    ['registered', 'attended', 'absent'].forEach(function (key) {
        var n = 0;
        document.querySelectorAll('#report-' + key + ' tr[data-ws]').forEach(function (tr) {
            var show = (ws === 'all' || tr.dataset.ws === ws);
            tr.style.display = show ? '' : 'none';
            if (show) { n++; tr.querySelector('.rownum').innerText = n; }
        });
        document.querySelector('#report-' + key + ' .report-empty').style.display = n ? 'none' : '';
        document.getElementById('cnt-' + key).innerText = n;
        counts[key] = n;
    });
    var held = counts.attended + counts.absent;
    document.getElementById('cnt-rate').innerText = held ? Math.round(counts.attended * 100 / held) + '%' : '\u2014';
}

if (document.getElementById('reportWorkshop')) {
    updateReports();
    showReport('registered');
}

function filterHistory() {
    var v = document.getElementById('historySelect').value;
    document.querySelectorAll('#notifHistory .change-item').forEach(function (el) {
        el.style.display = (v === 'all' || el.dataset.ws === v) ? '' : 'none';
    });
}

function filterParticipants() {
    var term = document.getElementById('searchParticipant').value.toLowerCase();
    var rows = document.querySelectorAll('#participantTable tr');
    for (var i = 1; i < rows.length; i++) {
        rows[i].style.display = rows[i].innerText.toLowerCase().indexOf(term) > -1 ? '' : 'none';
    }
}
</script>
</body>
</html>
