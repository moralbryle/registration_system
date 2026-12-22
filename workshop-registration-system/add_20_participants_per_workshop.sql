-- ============================================================================
-- Adds 20 sample participants to EVERY workshop (cancelled workshops are skipped),
-- each one already registered for that workshop.
--
-- * Works with whatever workshops you have (no IDs needed) and is safe to run again:
--   participants that already exist are not added twice.
-- * Usernames: w<workshop id>-p1 ... w<workshop id>-p20     Password: password123
-- * Emails are first name + @gmail.com (maria@gmail.com). Emails must be unique, so a number is
--   added when the name is taken (maria2@gmail.com, maria3@gmail.com ...).
--   The system never sends emails to these sample accounts (only in-system notifications),
--   because those gmail addresses belong to real people.
-- * update_database.sql removes them (they are recognised by their w<id>-p<n> usernames).
-- * Confirmed while the workshop has slots left, then Waitlisted.
-- * Everyone is PAID: free workshops as "Free", paid workshops the full fee by GCash or Cash,
--   with a reference number and payment date (like a payment the admin already verified).
--   If you ran an older version of this file, its sample payments are turned into Paid too.
-- * Workshops already held: most participants are marked as attended.
--
-- Run it in MySQL Workbench (select your database first) or Railway's MySQL console.
-- ============================================================================

-- MySQL Workbench blocks some UPDATE/DELETE statements by default ("safe update mode",
-- Error 1175). This turns it off for this script only; it is switched back on at the end.
-- Also make sure your database (usually "railway") is selected first: double-click it under
-- SCHEMAS so it is bold, otherwise you get "Error 1046: No database selected".
SET SQL_SAFE_UPDATES = 0;

-- Numbers 1 to 20 (one per participant).
DROP TEMPORARY TABLE IF EXISTS seq20;
CREATE TEMPORARY TABLE seq20 (n INT PRIMARY KEY);
INSERT INTO seq20 VALUES (1),(2),(3),(4),(5),(6),(7),(8),(9),(10),(11),(12),(13),(14),(15),(16),(17),(18),(19),(20);

-- How many people each workshop already has holding a slot (before this script).
DROP TEMPORARY TABLE IF EXISTS ws_taken;
CREATE TEMPORARY TABLE ws_taken AS
    SELECT w.id AS workshop_id,
           (SELECT COUNT(*) FROM registrations r WHERE r.workshop_id = w.id AND r.status IN ('Confirmed', 'Rescheduled')) AS taken
    FROM workshops w;

-- ---------- 1. Participants ----------
INSERT INTO users (username, password, role, first_name, middle_name, last_name, email, phone)
SELECT CONCAT('w', w.id, '-p', s.n),
       '$2y$10$393b5ewQFS/LRIkauXOpH.BRWKptpL1F615IUiabnHkuCLF6u8kiK',  -- password123
       'participant',
       ELT(1 + MOD(w.id * 7 + s.n * 3, 24), 'Juan', 'Maria', 'Jose', 'Ana', 'Mark', 'Grace', 'Paolo', 'Jasmine',
           'Adrian', 'Christine', 'Rafael', 'Bea', 'Carlo', 'Dina', 'Ella', 'Miguel', 'Sofia', 'Luis', 'Camille',
           'Nico', 'Joy', 'Ramon', 'Liza', 'Kevin'),
       NULL,
       ELT(1 + MOD(w.id * 5 + s.n * 7, 18), 'Dela Cruz', 'Santos', 'Reyes', 'Garcia', 'Mendoza', 'Torres', 'Navarro',
           'Rivera', 'Mercado', 'Ramos', 'Aquino', 'Bautista', 'Villanueva', 'Castillo', 'Lim', 'Tan', 'Flores', 'Gonzales'),
       CONCAT('w', w.id, '-p', s.n, '@sample.invalid'),
       CONCAT('09', LPAD(MOD(w.id * 1000 + s.n, 1000000000), 9, '0'))
FROM workshops w
CROSS JOIN seq20 s
WHERE w.status != 'Cancelled'
  AND NOT EXISTS (SELECT 1 FROM users u WHERE u.username = CONCAT('w', w.id, '-p', s.n));

-- ---------- 1b. Emails: firstname@gmail.com (number added when the name is already used) ----------
-- Emails already used by real (non-sample) accounts are never reused.
DROP TEMPORARY TABLE IF EXISTS real_emails;
CREATE TEMPORARY TABLE real_emails AS
    SELECT LOWER(email) AS email FROM users WHERE NOT (role = 'participant' AND username REGEXP '^w[0-9]+-p[0-9]+$');

DROP TEMPORARY TABLE IF EXISTS sample_names;
CREATE TEMPORARY TABLE sample_names AS
    SELECT id, LOWER(REPLACE(first_name, ' ', '')) AS base,
           ROW_NUMBER() OVER (PARTITION BY LOWER(REPLACE(first_name, ' ', '')) ORDER BY id) AS rn
    FROM users WHERE role = 'participant' AND username REGEXP '^w[0-9]+-p[0-9]+$';

-- If a real account already owns firstname@gmail.com, the sample ones start at firstname2.
DROP TEMPORARY TABLE IF EXISTS sample_nums;
CREATE TEMPORARY TABLE sample_nums AS
    SELECT n.id, n.base,
           n.rn + IF(EXISTS (SELECT 1 FROM real_emails r WHERE r.email = CONCAT(n.base, '@gmail.com')), 1, 0) AS num
    FROM sample_names n;

DROP TEMPORARY TABLE IF EXISTS sample_emails;
CREATE TEMPORARY TABLE sample_emails AS
    SELECT id, CONCAT(base, IF(num = 1, '', num), '@gmail.com') AS email FROM sample_nums;
DROP TEMPORARY TABLE IF EXISTS sample_nums;

-- Two steps so no email is ever used twice while they change.
UPDATE users u JOIN sample_emails m ON m.id = u.id SET u.email = CONCAT('tmp-', u.id, '@sample.invalid');
UPDATE users u JOIN sample_emails m ON m.id = u.id
SET u.email = IF(EXISTS (SELECT 1 FROM real_emails r WHERE r.email = m.email),
                 CONCAT(SUBSTRING_INDEX(m.email, '@', 1), '-', u.id, '@gmail.com'), m.email);

DROP TEMPORARY TABLE IF EXISTS sample_emails;
DROP TEMPORARY TABLE IF EXISTS sample_names;
DROP TEMPORARY TABLE IF EXISTS real_emails;

-- ---------- 2. Registrations (Confirmed while slots last, then Waitlisted) ----------
INSERT INTO registrations (user_id, workshop_id, status, attended)
SELECT u.id, w.id,
       IF(t.taken + s.n <= w.max_slots, 'Confirmed', 'Waitlisted'),
       IF((w.status = 'Done' OR w.event_date < CURDATE()) AND t.taken + s.n <= w.max_slots AND MOD(s.n, 5) != 0, 1, 0)
FROM workshops w
JOIN ws_taken t ON t.workshop_id = w.id
CROSS JOIN seq20 s
JOIN users u ON u.username = CONCAT('w', w.id, '-p', s.n)
WHERE w.status != 'Cancelled'
  AND NOT EXISTS (SELECT 1 FROM registrations r WHERE r.user_id = u.id AND r.workshop_id = w.id);

-- ---------- 3. Payments: all Paid ----------
INSERT INTO payments (registration_id, amount, payment_method, payment_status, reference_number, payment_date)
SELECT r.id, w.fee,
       CASE WHEN w.fee = 0 THEN 'Free' WHEN MOD(r.id, 3) = 0 THEN 'Cash' ELSE 'GCash' END,
       'Paid',
       CASE WHEN w.fee = 0 THEN CONCAT('FREE-', r.id)
            WHEN MOD(r.id, 3) = 0 THEN CONCAT('OR-', LPAD(r.id, 6, '0'))
            ELSE CONCAT('GC-', LPAD(MOD(r.id * 7919, 100000000), 8, '0')) END,
       NOW()
FROM registrations r
JOIN users u ON u.id = r.user_id
JOIN workshops w ON w.id = r.workshop_id
WHERE u.role = 'participant' AND u.username REGEXP '^w[0-9]+-p[0-9]+$'
  AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.registration_id = r.id);

-- Sample payments from an older run (Unpaid / Pending) become Paid, with the current fee.
UPDATE payments p
JOIN registrations r ON r.id = p.registration_id
JOIN users u ON u.id = r.user_id
JOIN workshops w ON w.id = r.workshop_id
SET p.amount = w.fee,
    p.payment_status = 'Paid',
    p.payment_method = CASE WHEN w.fee = 0 THEN 'Free' WHEN MOD(r.id, 3) = 0 THEN 'Cash' ELSE 'GCash' END,
    p.reference_number = CASE WHEN w.fee = 0 THEN CONCAT('FREE-', r.id)
                              WHEN MOD(r.id, 3) = 0 THEN CONCAT('OR-', LPAD(r.id, 6, '0'))
                              ELSE CONCAT('GC-', LPAD(MOD(r.id * 7919, 100000000), 8, '0')) END,
    p.payment_date = COALESCE(p.payment_date, NOW())
WHERE u.role = 'participant' AND u.username REGEXP '^w[0-9]+-p[0-9]+$'
  AND p.payment_status != 'Paid';

-- ---------- 4. Status history ----------
INSERT INTO registration_status_log (registration_id, old_status, new_status, note, changed_by)
SELECT r.id, NULL, r.status, IF(r.status = 'Waitlisted', 'Workshop was full when registering.', 'Sample data.'), NULL
FROM registrations r
JOIN users u ON u.id = r.user_id
WHERE u.role = 'participant' AND u.username REGEXP '^w[0-9]+-p[0-9]+$'
  AND NOT EXISTS (SELECT 1 FROM registration_status_log l WHERE l.registration_id = r.id);

DROP TEMPORARY TABLE IF EXISTS ws_taken;
DROP TEMPORARY TABLE IF EXISTS seq20;

-- ---------- Result: one row per workshop ----------
SELECT w.title, w.event_date, w.fee, w.max_slots,
       COUNT(r.id)                        AS sample_participants,
       SUM(r.status = 'Confirmed')        AS confirmed,
       SUM(r.status = 'Waitlisted')       AS waitlisted,
       SUM(p.payment_status = 'Paid')     AS paid,
       SUM(r.attended = 1)                AS attended,
       SUM(CASE WHEN p.payment_status = 'Paid' AND r.status = 'Confirmed' THEN p.amount ELSE 0 END) AS revenue
FROM workshops w
JOIN registrations r ON r.workshop_id = w.id
JOIN users u ON u.id = r.user_id AND u.username LIKE CONCAT('w', w.id, '-p%')
LEFT JOIN payments p ON p.registration_id = r.id
GROUP BY w.id, w.title, w.event_date, w.fee, w.max_slots
ORDER BY w.event_date;

SET SQL_SAFE_UPDATES = 1;
