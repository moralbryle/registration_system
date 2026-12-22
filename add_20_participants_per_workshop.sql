-- ============================================================================
-- Adds 20 sample participants to EVERY workshop (cancelled workshops are skipped),
-- each one already registered for that workshop and PAID.
--
-- * Works in MySQL Workbench AND in Railway's own query box: every statement works on its
--   own (no temporary tables, no session settings), so it does not matter how they are run.
-- * Safe to run again: nobody is added or registered twice.
-- * Usernames: w<workshop id>-p1 ... w<workshop id>-p20     Password: password123
-- * Emails: first name + @gmail.com (maria@gmail.com, maria2@gmail.com ...). Real accounts'
--   emails are never reused. The system never emails these sample accounts.
-- * Confirmed while the workshop has slots, then Waitlisted.
-- * Everyone is PAID: free workshops as "Free", others the full fee by GCash or Cash, with a
--   reference number and payment date. Workshops already held: most marked as attended.
-- * update_database.sql removes them later (recognised by the w<id>-p<n> usernames).
-- ============================================================================


-- ---------- 1. Participants (20 per workshop) ----------
INSERT INTO users (username, password, role, first_name, middle_name, last_name, email, phone)
SELECT CONCAT('w', w.id, '-p', s.n),
       '$2y$10$393b5ewQFS/LRIkauXOpH.BRWKptpL1F615IUiabnHkuCLF6u8kiK',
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
CROSS JOIN (SELECT 1 AS n UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5
            UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9 UNION ALL SELECT 10
            UNION ALL SELECT 11 UNION ALL SELECT 12 UNION ALL SELECT 13 UNION ALL SELECT 14 UNION ALL SELECT 15
            UNION ALL SELECT 16 UNION ALL SELECT 17 UNION ALL SELECT 18 UNION ALL SELECT 19 UNION ALL SELECT 20) s
WHERE w.status != 'Cancelled'
  AND NOT EXISTS (SELECT 1 FROM users u WHERE u.username = CONCAT('w', w.id, '-p', s.n));


-- ---------- 2. Emails: firstname@gmail.com (number added when the name is already used) ----------
-- 2a. Park every sample email on a temporary unique value first, so no email is ever used twice
--     while they change. ("LIMIT" keeps MySQL Workbench's safe update mode happy.)
UPDATE users
SET email = CONCAT('tmp-', id, '@sample.invalid')
WHERE id > 0 AND role = 'participant' AND username REGEXP '^w[0-9]+-p[0-9]+$'
LIMIT 1000000;

-- 2b. Work out firstname@gmail.com, firstname2@gmail.com ... in a small helper table
--     (skipping emails that real accounts already use), then copy them over.
DROP TABLE IF EXISTS sample_email_map;

CREATE TABLE sample_email_map (id INT PRIMARY KEY, new_email VARCHAR(100) NOT NULL);

INSERT INTO sample_email_map (id, new_email)
SELECT x.id,
       CASE WHEN EXISTS (SELECT 1 FROM users r
                         WHERE LOWER(r.email) = CONCAT(x.base, IF(x.num = 1, '', x.num), '@gmail.com')
                           AND NOT (r.role = 'participant' AND r.username REGEXP '^w[0-9]+-p[0-9]+$'))
            THEN CONCAT(x.base, x.num, '-', x.id, '@gmail.com')
            ELSE CONCAT(x.base, IF(x.num = 1, '', x.num), '@gmail.com') END
FROM (
    SELECT n.id, n.base,
           n.rn + IF(EXISTS (SELECT 1 FROM users r
                             WHERE LOWER(r.email) = CONCAT(n.base, '@gmail.com')
                               AND NOT (r.role = 'participant' AND r.username REGEXP '^w[0-9]+-p[0-9]+$')), 1, 0) AS num
    FROM (
        SELECT id, LOWER(REPLACE(first_name, ' ', '')) AS base,
               ROW_NUMBER() OVER (PARTITION BY LOWER(REPLACE(first_name, ' ', '')) ORDER BY id) AS rn
        FROM users
        WHERE role = 'participant' AND username REGEXP '^w[0-9]+-p[0-9]+$'
    ) n
) x;

UPDATE users
SET email = (SELECT m.new_email FROM sample_email_map m WHERE m.id = users.id)
WHERE id > 0 AND id IN (SELECT id FROM sample_email_map)
LIMIT 1000000;

DROP TABLE IF EXISTS sample_email_map;


-- ---------- 3. Registrations (Confirmed while slots last, then Waitlisted) ----------
INSERT INTO registrations (user_id, workshop_id, status, attended)
SELECT u.id, w.id,
       IF((SELECT COUNT(*) FROM registrations r
           JOIN users ru ON ru.id = r.user_id
           WHERE r.workshop_id = w.id AND r.status IN ('Confirmed', 'Rescheduled')
             AND NOT ru.username REGEXP '^w[0-9]+-p[0-9]+$') + s.n <= w.max_slots, 'Confirmed', 'Waitlisted'),
       IF((w.status = 'Done' OR w.event_date < CURDATE()) AND MOD(s.n, 5) != 0, 1, 0)
FROM workshops w
CROSS JOIN (SELECT 1 AS n UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5
            UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9 UNION ALL SELECT 10
            UNION ALL SELECT 11 UNION ALL SELECT 12 UNION ALL SELECT 13 UNION ALL SELECT 14 UNION ALL SELECT 15
            UNION ALL SELECT 16 UNION ALL SELECT 17 UNION ALL SELECT 18 UNION ALL SELECT 19 UNION ALL SELECT 20) s
JOIN users u ON u.username = CONCAT('w', w.id, '-p', s.n)
WHERE w.status != 'Cancelled'
  AND NOT EXISTS (SELECT 1 FROM registrations r WHERE r.user_id = u.id AND r.workshop_id = w.id);

-- Waitlisted people did not attend.
UPDATE registrations
SET attended = 0
WHERE id > 0 AND status = 'Waitlisted' AND attended = 1
  AND user_id IN (SELECT id FROM users WHERE role = 'participant' AND username REGEXP '^w[0-9]+-p[0-9]+$')
LIMIT 1000000;


-- ---------- 4. Payments: all Paid ----------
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
UPDATE payments
SET amount = (SELECT w.fee FROM registrations r JOIN workshops w ON w.id = r.workshop_id WHERE r.id = payments.registration_id),
    payment_method = IF((SELECT w.fee FROM registrations r JOIN workshops w ON w.id = r.workshop_id WHERE r.id = payments.registration_id) = 0,
                        'Free', IF(MOD(registration_id, 3) = 0, 'Cash', 'GCash')),
    reference_number = IF((SELECT w.fee FROM registrations r JOIN workshops w ON w.id = r.workshop_id WHERE r.id = payments.registration_id) = 0,
                          CONCAT('FREE-', registration_id),
                          IF(MOD(registration_id, 3) = 0, CONCAT('OR-', LPAD(registration_id, 6, '0')),
                             CONCAT('GC-', LPAD(MOD(registration_id * 7919, 100000000), 8, '0')))),
    payment_date = COALESCE(payment_date, NOW()),
    payment_status = 'Paid'
WHERE id > 0 AND payment_status != 'Paid'
  AND registration_id IN (SELECT r.id FROM registrations r JOIN users u ON u.id = r.user_id
                          WHERE u.role = 'participant' AND u.username REGEXP '^w[0-9]+-p[0-9]+$')
LIMIT 1000000;


-- ---------- 5. Status history ----------
INSERT INTO registration_status_log (registration_id, old_status, new_status, note, changed_by)
SELECT r.id, NULL, r.status, IF(r.status = 'Waitlisted', 'Workshop was full when registering.', 'Sample data.'), NULL
FROM registrations r
JOIN users u ON u.id = r.user_id
WHERE u.role = 'participant' AND u.username REGEXP '^w[0-9]+-p[0-9]+$'
  AND NOT EXISTS (SELECT 1 FROM registration_status_log l WHERE l.registration_id = r.id);


-- ---------- Result: one row per workshop ----------
SELECT w.title, w.event_date, w.fee, w.max_slots,
       COUNT(r.id)                        AS sample_participants,
       SUM(r.status = 'Confirmed')        AS confirmed,
       SUM(r.status = 'Waitlisted')       AS waitlisted,
       SUM(p.payment_status = 'Paid')     AS paid,
       SUM(r.attended = 1)                AS attended
FROM workshops w
JOIN registrations r ON r.workshop_id = w.id
JOIN users u ON u.id = r.user_id AND u.username LIKE CONCAT('w', w.id, '-p%')
LEFT JOIN payments p ON p.registration_id = r.id
GROUP BY w.id, w.title, w.event_date, w.fee, w.max_slots
ORDER BY w.event_date;
