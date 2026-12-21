<?php
// Participant notifications: in-system (bell) + email.
// A notification is only created AFTER the admin confirms a change, and only for
// participants registered for the affected workshop. Nothing here deletes records.
require_once __DIR__ . '/mailer.php';

function venue_text($venue_id)
{
    $v = row("SELECT venue_name, building, floor, room FROM venues WHERE id = ?", [$venue_id]);
    return $v ? "{$v['venue_name']} ({$v['building']}, {$v['floor']}, {$v['room']})" : 'To be announced';
}

// Everyone with a registration that is not already Cancelled (Confirmed, Rescheduled, Waitlisted).
function workshop_recipients($workshop_id)
{
    return rows("
        SELECT r.id AS reg_id, r.status, u.id AS user_id, u.email, u.first_name, u.middle_name, u.last_name,
               p.payment_status, p.amount
        FROM registrations r
        JOIN users u ON u.id = r.user_id
        LEFT JOIN payments p ON p.registration_id = r.id
        WHERE r.workshop_id = ? AND r.status != 'Cancelled'
        ORDER BY r.id", [$workshop_id]);
}

// Creates one notification. INSERT IGNORE + the unique (change_id, user_id) key means
// the same person can never get two notifications for the same workshop change.
function add_notification($user_id, $reg_id, $workshop_id, $change_id, $type, $subject, $message, $email)
{
    $done = q("INSERT IGNORE INTO notifications (user_id, registration_id, workshop_id, change_id, type, subject, message, email_to)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
              [$user_id, $reg_id, $workshop_id, $change_id, $type, $subject, $message, $email])->affected_rows;
    global $conn;
    return $done ? $conn->insert_id : null;
}

// Sends the email for every notification in $ids that is still Pending, then records Sent / Failed.
function deliver_emails(array $ids)
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) {
        return;
    }
    $list = rows("SELECT n.id, n.subject, n.message, n.email_to, u.username, u.first_name, u.middle_name, u.last_name
                  FROM notifications n JOIN users u ON u.id = n.user_id
                  WHERE n.email_status = 'Pending' AND n.id IN (" . implode(',', $ids) . ")");
    if (!$list) {
        return;
    }
    $messages = [];
    foreach ($list as $n) {
        // Sample/test accounts (usernames like w5-p12, or @participants.workshop.local emails) get the
        // in-system notification only: their gmail-style addresses belong to real people.
        if (is_sample_account($n['username'], $n['email_to'])) {
            q("UPDATE notifications SET email_status = 'Skipped', email_error = 'Sample account - email not sent.' WHERE id = ?", [$n['id']]);
            continue;
        }
        $messages[$n['id']] = [
            'to'      => $n['email_to'],
            'name'    => full_name($n['first_name'], $n['middle_name'], $n['last_name']),
            'subject' => $n['subject'],
            'body'    => $n['message'],
        ];
    }
    foreach (mail_send_batch($messages) as $id => $res) {
        if ($res['ok']) {
            q("UPDATE notifications SET email_status = 'Sent', email_error = NULL, email_sent_at = NOW(),
               email_attempts = email_attempts + 1 WHERE id = ?", [$id]);
        } else {
            q("UPDATE notifications SET email_status = 'Failed', email_error = ?, email_attempts = email_attempts + 1
               WHERE id = ?", [mb_substr((string) $res['error'], 0, 250), $id]);
        }
    }
}

function is_sample_account($username, $email)
{
    return preg_match('/^w\d+-p\d+$/', (string) $username) === 1
        || substr(strtolower((string) $email), -28) === '@participants.workshop.local';
}

// Puts Failed emails back to Pending and tries again. $change_id = null retries registration updates.
function retry_failed_emails($change_id)
{
    $where = $change_id === null ? "change_id IS NULL" : "change_id = " . (int) $change_id;
    $ids = array_column(rows("SELECT id FROM notifications WHERE email_status = 'Failed' AND $where"), 'id');
    if ($ids) {
        q("UPDATE notifications SET email_status = 'Pending' WHERE id IN (" . implode(',', array_map('intval', $ids)) . ")");
        deliver_emails($ids);
    }
    return count($ids);
}

function email_footer()
{
    return "\n\nYou can also see this notice in the Workshop Registration Portal (bell icon).\n\nWorkshop Coordinator\nWorkshop Secretariat";
}

// ---------- A. Workshop cancellation ----------
// Returns [ok(bool), message]
function cancel_workshop($workshop_id, $reason)
{
    global $conn;
    $ws = row("SELECT * FROM workshops WHERE id = ?", [$workshop_id]);
    if (!$ws) {
        return [false, "Workshop not found."];
    }
    if ($ws['status'] === 'Cancelled') {
        return [false, "This workshop is already cancelled. No new notifications were sent."];
    }
    if ($ws['status'] === 'Done') {
        return [false, "This workshop is already Done and can no longer be cancelled."];
    }
    if (trim($reason) === '') {
        return [false, "Please enter the reason for the cancellation."];
    }

    $recipients = workshop_recipients($workshop_id);
    $ids = [];
    $conn->begin_transaction();
    try {
        // The status check in the WHERE stops a double-click from creating a second cancellation.
        if (!q("UPDATE workshops SET status = 'Cancelled' WHERE id = ? AND status != 'Cancelled'", [$workshop_id])->affected_rows) {
            $conn->rollback();
            return [false, "This workshop is already cancelled. No new notifications were sent."];
        }
        q("INSERT INTO workshop_changes (workshop_id, change_type, reason, old_date, old_time, old_venue_id, changed_by)
           VALUES (?, 'Cancelled', ?, ?, ?, ?, ?)",
          [$workshop_id, $reason, $ws['event_date'], $ws['event_time'], $ws['venue_id'], $_SESSION['user_id'] ?? null]);
        $change_id = $conn->insert_id;

        $schedule = fmt_schedule($ws['event_date'], $ws['event_time']);
        $venue    = venue_text($ws['venue_id']);
        foreach ($recipients as $p) {
            q("UPDATE registrations SET status = 'Cancelled' WHERE id = ?", [$p['reg_id']]);
            log_status($p['reg_id'], $p['status'], 'Cancelled', 'Workshop cancelled: ' . $reason);

            $paid = in_array($p['payment_status'], ['Paid', 'Pending'], true) && (float) $p['amount'] > 0;
            $msg  = "Dear " . full_name($p['first_name'], $p['middle_name'], $p['last_name']) . ",\n\n"
                  . "We regret to inform you that the workshop \"{$ws['title']}\" has been CANCELLED.\n\n"
                  . "Original schedule: $schedule\n"
                  . "Venue: $venue\n"
                  . "Reason for cancellation: $reason\n\n"
                  . "Your registration has been marked as Cancelled."
                  . ($paid ? " Since you already submitted a payment, please contact the Workshop Secretariat about your refund." : "")
                  . "\nWe apologize for the inconvenience and thank you for your understanding."
                  . email_footer();
            $id = add_notification($p['user_id'], $p['reg_id'], $workshop_id, $change_id,
                                   'Workshop Cancelled', 'Workshop Cancellation Notice', $msg, $p['email']);
            if ($id) {
                $ids[] = $id;
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        return [false, "The workshop could not be cancelled. Nothing was changed."];
    }

    deliver_emails($ids);
    return [true, "Workshop \"{$ws['title']}\" cancelled. " . count($ids) . " participant(s) notified." . email_summary($change_id)];
}

// ---------- B. Workshop rescheduling ----------
function reschedule_workshop($workshop_id, $new_date, $new_time, $new_venue_id, $details)
{
    global $conn;
    $ws = row("SELECT * FROM workshops WHERE id = ?", [$workshop_id]);
    if (!$ws) {
        return [false, "Workshop not found."];
    }
    if ($ws['status'] === 'Cancelled') {
        return [false, "A cancelled workshop cannot be rescheduled."];
    }
    if ($ws['status'] === 'Done') {
        return [false, "This workshop is already Done and can no longer be rescheduled."];
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $new_date) !== 1) {
        return [false, "Please choose the new date."];
    }
    if ($new_date < date('Y-m-d')) {
        return [false, "The new date cannot be in the past."];
    }
    if ($new_time !== '' && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $new_time) !== 1) {
        return [false, "Please enter a valid time."];
    }
    $new_time = $new_time === '' ? null : substr($new_time, 0, 5) . ':00';
    if (!row("SELECT id FROM venues WHERE id = ?", [$new_venue_id])) {
        return [false, "Please choose a valid venue."];
    }
    if (trim($details) === '') {
        return [false, "Please enter the rescheduling details for the participants."];
    }
    $same_time = (string) $ws['event_time'] === (string) $new_time;
    if ($ws['event_date'] === $new_date && $same_time && (int) $ws['venue_id'] === (int) $new_venue_id) {
        return [false, "Nothing changed: the date, time and venue are the same as before."];
    }

    $recipients = workshop_recipients($workshop_id);
    $ids = [];
    $conn->begin_transaction();
    try {
        // Only update if the schedule is still what the admin saw (prevents a double submit from notifying twice).
        $changed = q("UPDATE workshops SET event_date = ?, event_time = ?, venue_id = ?, status = 'Rescheduled'
                      WHERE id = ? AND event_date = ? AND (event_time <=> ?) AND venue_id = ?",
                     [$new_date, $new_time, $new_venue_id, $workshop_id, $ws['event_date'], $ws['event_time'], $ws['venue_id']])->affected_rows;
        if (!$changed) {
            $conn->rollback();
            return [false, "The workshop was already updated. No new notifications were sent."];
        }
        q("INSERT INTO workshop_changes (workshop_id, change_type, reason, old_date, old_time, old_venue_id,
                                         new_date, new_time, new_venue_id, changed_by)
           VALUES (?, 'Rescheduled', ?, ?, ?, ?, ?, ?, ?, ?)",
          [$workshop_id, $details, $ws['event_date'], $ws['event_time'], $ws['venue_id'],
           $new_date, $new_time, $new_venue_id, $_SESSION['user_id'] ?? null]);
        $change_id = $conn->insert_id;

        $old_sched = fmt_schedule($ws['event_date'], $ws['event_time']);
        $new_sched = fmt_schedule($new_date, $new_time);
        $old_venue = venue_text($ws['venue_id']);
        $new_venue = venue_text($new_venue_id);
        $venue_txt = ((int) $ws['venue_id'] === (int) $new_venue_id)
            ? "Venue: $new_venue (no change)\n"
            : "Previous venue: $old_venue\nNew venue: $new_venue\n";

        foreach ($recipients as $p) {
            if (is_active($p['status'])) {
                // The registration follows the workshop's new schedule.
                q("UPDATE registrations SET status = 'Rescheduled', rescheduled_date = NULL WHERE id = ?", [$p['reg_id']]);
                log_status($p['reg_id'], $p['status'], 'Rescheduled', "Workshop rescheduled to $new_sched.");
                $tail = "Your registration stays active for the new schedule. If you can no longer attend, you may cancel your registration in the portal.";
            } else {
                $tail = "You are still on the waitlist for this workshop.";
            }
            $msg = "Dear " . full_name($p['first_name'], $p['middle_name'], $p['last_name']) . ",\n\n"
                 . "Please be informed that the schedule of the workshop \"{$ws['title']}\" has been changed.\n\n"
                 . "Previous schedule: $old_sched\n"
                 . "New schedule: $new_sched\n"
                 . $venue_txt
                 . "Details: $details\n\n"
                 . $tail
                 . email_footer();
            $id = add_notification($p['user_id'], $p['reg_id'], $workshop_id, $change_id,
                                   'Workshop Rescheduled', 'Workshop Schedule Update', $msg, $p['email']);
            if ($id) {
                $ids[] = $id;
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        return [false, "The workshop could not be rescheduled. Nothing was changed."];
    }

    deliver_emails($ids);
    return [true, "Workshop \"{$ws['title']}\" rescheduled to $new_sched. " . count($ids) . " participant(s) notified." . email_summary($change_id)];
}

function email_summary($change_id)
{
    $r = row("SELECT SUM(email_status = 'Sent') AS sent, SUM(email_status = 'Failed') AS failed
              FROM notifications WHERE change_id = ?", [$change_id]);
    if (!$r || ((int) $r['sent'] + (int) $r['failed']) === 0) {
        return "";
    }
    return " Emails: " . (int) $r['sent'] . " sent, " . (int) $r['failed'] . " failed"
         . ((int) $r['failed'] ? " (see Notification History to retry)." : ".");
}

// ---------- Single registration updates (admin status change, moved up from waitlist) ----------
function notify_registration($reg_id, $headline)
{
    $r = row("SELECT r.id, r.status, r.user_id, r.workshop_id, COALESCE(r.rescheduled_date, w.event_date) AS event_date,
                     w.event_time, w.title, w.venue_id, u.email, u.first_name, u.middle_name, u.last_name
              FROM registrations r JOIN workshops w ON w.id = r.workshop_id JOIN users u ON u.id = r.user_id
              WHERE r.id = ?", [$reg_id]);
    if (!$r) {
        return;
    }
    $msg = "Dear " . full_name($r['first_name'], $r['middle_name'], $r['last_name']) . ",\n\n"
         . "$headline\n\n"
         . "Workshop: {$r['title']}\n"
         . "Schedule: " . fmt_schedule($r['event_date'], $r['event_time']) . "\n"
         . "Venue: " . venue_text($r['venue_id']) . "\n"
         . "Registration status: {$r['status']}"
         . email_footer();
    $id = add_notification($r['user_id'], $r['id'], $r['workshop_id'], null,
                           'Registration Update', 'Registration Status Update', $msg, $r['email']);
    if ($id) {
        deliver_emails([$id]);
    }
}
