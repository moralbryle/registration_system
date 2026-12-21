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

-- This version uses NO temporary tables, so every statement is independent. If your console
-- accepts only one statement at a time, run them one by one in order (1, 1b-i, 1b-ii, 2, 3, 3b, 4, result).
-- Needs MySQL 8+.

-- MySQL Workbench blocks some UPDATE statements by default (safe update mode, Error 1175).
-- Run this first; the last line of the file turns it back on. Select your database first
-- (usually "railway"), otherwise you get "Error 1046: No database selected".
SET SQL_SAFE_UPDATES = 0;

-- ---------- 1. Participants ----------
INSERT INTO users (username, password, role, first_name, middle_name, last_name, email, phone)
WITH RECURSIVE seq20(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM seq20 WHERE n < 20)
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

-- ---------- 1b-i. Emails: park all sample emails on unique placeholders ----------
UPDATE users SET email = CONCAT('tmp-', id, '@sample.invalid')
WHERE role = 'participant' AND username REGEXP '^w[0-9]+-p[0-9]+$';

-- ---------- 1b-ii. Emails: firstname@gmail.com (number added when the name is already used) ----------
-- Emails used by real (non-sample) accounts are never reused.
UPDATE users u
JOIN (
    WITH real_emails AS (
        SELECT LOWER(email) AS email FROM users
        WHERE NOT (role = 'participant' AND username REGEXP '^w[0-9]+-p[0-9]+$')
    ),
    sample_names AS (
        SELECT id, LOWER(REPLACE(first_name, ' ', '')) AS base,
               ROW_NUMBER() OVER (PARTITION BY LOWER(REPLACE(first_name, ' ', '')) ORDER BY id) AS rn
        FROM users WHERE role = 'participant' AND username REGEXP '^w[0-9]+-p[0-9]+$'
    ),
    sample_nums AS (
        SELECT n.id, n.base,
               n.rn + IF(EXISTS (SELECT 1 FROM real_emails r WHERE r.email = CONCAT(n.base, '@gmail.com')), 1, 0) AS num
        FROM sample_names n
    )
    SELECT p.id,
           IF(EXISTS (SELECT 1 FROM real_emails r WHERE r.email = CONCAT(p.base, IF(p.num = 1, '', p.num), '@gmail.com')),
              CONCAT(p.base, '-', p.id, '@gmail.com'),
              CONCAT(p.base, IF(p.num = 1, '', p.num), '@gmail.com')) AS email
    FROM sample_nums p
) m ON m.id = u.id
SET u.email = m.email;

-- ---------- 2. Registrations (Confirmed while slots last, then Waitlisted) ----------
INSERT INTO registrations (user_id, workshop_id, status, attended)
WITH RECURSIVE seq20(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM seq20 WHERE n < 20)
SELECT u.id, w.id,
       IF(t.taken + s.n <= w.max_slots, 'Confirmed', 'Waitlisted'),
       IF((w.status = 'Done' OR w.event_date < CURDATE()) AND t.taken + s.n <= w.max_slots AND MOD(s.n, 5) != 0, 1, 0)
FROM workshops w
JOIN (SELECT w2.id AS workshop_id,
             (SELECT COUNT(*) FROM registrations r WHERE r.workshop_id = w2.id AND r.status IN ('Confirmed', 'Rescheduled')) AS taken
      FROM workshops w2) t ON t.workshop_id = w.id
CROSS JOIN seq20 s
JOIN users u ON u.username = CONCAT('w', w.id, '-p', s.n)
WHERE w.status != 'Cancelled'
  AND NOT EXISTS (SELECT 1 FROM registrations r WHERE r.user_id = u.id AND r.workshop_id = w.id);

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
