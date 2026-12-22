-- ============================================================================
-- UPDATE AN EXISTING DATABASE to the latest Workshop Registration System.
-- Use this on a database that already has your data (Railway or XAMPP).
-- (For a brand-new database, import regist_db.sql or railway_import.sql instead.)
--
-- * Safe to run on any older version, and safe to run more than once:
--   every step checks first and only adds what is missing.
-- * Your participants, workshops, registrations and payments are kept.
-- * The LAST part removes the sample participants (emails ending in
--   @participants.workshop.local, or usernames like w5-p12) and their records.
--
-- BACK UP FIRST (phpMyAdmin > Export, or a Railway backup).
-- Run it in phpMyAdmin (select your database > SQL tab) or Railway's MySQL console.
-- ============================================================================

-- MySQL Workbench blocks some UPDATE/DELETE statements by default ("safe update mode",
-- Error 1175). This turns it off for this script only; it is switched back on at the end.
-- Also make sure your database (usually "railway") is selected first: double-click it under
-- SCHEMAS so it is bold, otherwise you get "Error 1046: No database selected".
SET SQL_SAFE_UPDATES = 0;


-- ---------- 1. Registration statuses: Confirmed / Rescheduled / Waitlisted / Cancelled ----------
SET @sql = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE registrations ADD COLUMN rescheduled_date DATE NULL AFTER status',
    'DO 0') FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'registrations' AND column_name = 'rescheduled_date');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE registrations SET status = 'Confirmed' WHERE status = 'Registered';
ALTER TABLE registrations MODIFY status VARCHAR(20) NOT NULL DEFAULT 'Confirmed';

CREATE TABLE IF NOT EXISTS registration_status_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    registration_id INT NOT NULL,
    old_status VARCHAR(20) NULL,
    new_status VARCHAR(20) NOT NULL,
    note VARCHAR(255) NULL,
    changed_by INT NULL,
    changed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_log_reg (registration_id),
    FOREIGN KEY (registration_id) REFERENCES registrations(id),
    FOREIGN KEY (changed_by) REFERENCES users(id)
);

-- Starting point of the history for registrations that have none yet.
INSERT INTO registration_status_log (registration_id, old_status, new_status, note, changed_at)
SELECT r.id, NULL, r.status, 'Existing record when status tracking was added.', r.registered_at
FROM registrations r
WHERE NOT EXISTS (SELECT 1 FROM registration_status_log l WHERE l.registration_id = r.id);


-- ---------- 2. Workshop start time and status: Confirmed / Rescheduled / Done / Cancelled ----------
SET @sql = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE workshops ADD COLUMN event_time TIME NULL AFTER event_date',
    'DO 0') FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'workshops' AND column_name = 'event_time');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE workshops ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT ''Confirmed''',
    'DO 0') FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'workshops' AND column_name = 'status');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE workshops SET status = 'Confirmed' WHERE status = 'Scheduled';
ALTER TABLE workshops MODIFY status VARCHAR(20) NOT NULL DEFAULT 'Confirmed';


-- ---------- 3. Workshop cancellations / reschedules and participant notifications ----------
CREATE TABLE IF NOT EXISTS workshop_changes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    workshop_id INT NOT NULL,
    change_type VARCHAR(20) NOT NULL,
    reason TEXT NULL,
    old_date DATE NULL,
    old_time TIME NULL,
    old_venue_id INT NULL,
    new_date DATE NULL,
    new_time TIME NULL,
    new_venue_id INT NULL,
    changed_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_change_ws (workshop_id),
    FOREIGN KEY (workshop_id) REFERENCES workshops(id),
    FOREIGN KEY (old_venue_id) REFERENCES venues(id),
    FOREIGN KEY (new_venue_id) REFERENCES venues(id),
    FOREIGN KEY (changed_by) REFERENCES users(id)
);

CREATE TABLE IF NOT EXISTS notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    registration_id INT NULL,
    workshop_id INT NOT NULL,
    change_id INT NULL,
    type VARCHAR(30) NOT NULL,
    subject VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    read_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    email_to VARCHAR(100) NULL,
    email_status VARCHAR(10) NOT NULL DEFAULT 'Pending',
    email_error VARCHAR(255) NULL,
    email_attempts INT NOT NULL DEFAULT 0,
    email_sent_at DATETIME NULL,
    UNIQUE KEY uq_change_user (change_id, user_id),
    INDEX idx_notif_user (user_id, is_read),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (registration_id) REFERENCES registrations(id),
    FOREIGN KEY (workshop_id) REFERENCES workshops(id),
    FOREIGN KEY (change_id) REFERENCES workshop_changes(id)
);


-- ---------- 4. PayMongo online payments ----------
SET @sql = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE payments ADD COLUMN checkout_session_id VARCHAR(100) NULL AFTER payment_date',
    'DO 0') FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'payments' AND column_name = 'checkout_session_id');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE payments ADD INDEX idx_pay_checkout (checkout_session_id)',
    'DO 0') FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'payments' AND index_name = 'idx_pay_checkout');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- ---------- 5. Remove the sample participants and their records ----------
-- Sample accounts only: emails ending in @participants.workshop.local, or usernames like
-- w5-p12 (made by add_20_participants_per_workshop.sql). Real participants, the admin,
-- workshops and venues are kept.
START TRANSACTION;

CREATE TEMPORARY TABLE cleanup_users AS
    SELECT id FROM users WHERE role = 'participant'
      AND (email LIKE '%@participants.workshop.local' OR username REGEXP '^w[0-9]+-p[0-9]+$');
CREATE TEMPORARY TABLE cleanup_regs AS
    SELECT r.id FROM registrations r JOIN cleanup_users c ON c.id = r.user_id;

DELETE n FROM notifications n JOIN cleanup_users c ON c.id = n.user_id;
DELETE n FROM notifications n JOIN cleanup_regs c ON c.id = n.registration_id;
DELETE l FROM registration_status_log l JOIN cleanup_regs c ON c.id = l.registration_id;
UPDATE registration_status_log l JOIN cleanup_users c ON c.id = l.changed_by SET l.changed_by = NULL;
DELETE p FROM payments p JOIN cleanup_regs c ON c.id = p.registration_id;
DELETE r FROM registrations r JOIN cleanup_regs c ON c.id = r.id;
DELETE u FROM users u JOIN cleanup_users c ON c.id = u.id;

DROP TEMPORARY TABLE cleanup_regs;
DROP TEMPORARY TABLE cleanup_users;

COMMIT;


-- ---------- Done: a quick summary ----------
SELECT
    (SELECT COUNT(*) FROM users WHERE role = 'participant') AS participants,
    (SELECT COUNT(*) FROM workshops)                        AS workshops,
    (SELECT COUNT(*) FROM registrations)                    AS registrations,
    (SELECT COUNT(*) FROM payments)                         AS payments;

SET SQL_SAFE_UPDATES = 1;
