-- Fresh database for the Workshop Registration System (code-based schema).
-- Import in phpMyAdmin (Import tab). Safe to re-run: it rebuilds regist_db from scratch.
-- Result: 0 participants, 1 admin account, 3 venues, 4 workshops.
-- Includes registration statuses, status history and participant notifications.

DROP DATABASE IF EXISTS regist_db;
CREATE DATABASE regist_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE regist_db;

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'participant',      -- 'admin' or 'participant'
    first_name VARCHAR(50) NOT NULL,
    middle_name VARCHAR(50) NULL,
    last_name VARCHAR(50) NOT NULL,
    email VARCHAR(100) NOT NULL UNIQUE,
    phone VARCHAR(20) NOT NULL
);

CREATE TABLE venues (
    id INT AUTO_INCREMENT PRIMARY KEY,
    venue_name VARCHAR(100) NOT NULL,
    building VARCHAR(100) NOT NULL,
    floor VARCHAR(20) NOT NULL,
    room VARCHAR(50) NOT NULL,
    capacity INT NOT NULL
);

CREATE TABLE workshops (
    id INT AUTO_INCREMENT PRIMARY KEY,
    venue_id INT NOT NULL,
    title VARCHAR(150) NOT NULL,
    category VARCHAR(80) NOT NULL,
    instructor VARCHAR(100) NOT NULL,
    description TEXT,
    event_date DATE NOT NULL,
    event_time TIME NULL,
    fee DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    max_slots INT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Confirmed',      -- Confirmed, Rescheduled, Done, Cancelled (never deleted)
    FOREIGN KEY (venue_id) REFERENCES venues(id)
);

CREATE TABLE registrations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    workshop_id INT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Confirmed',      -- Confirmed, Rescheduled, Waitlisted, Cancelled (rows are never deleted)
    rescheduled_date DATE NULL,                           -- new schedule when status = Rescheduled
    attended TINYINT(1) NOT NULL DEFAULT 0,
    registered_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_reg_workshop (workshop_id, status),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (workshop_id) REFERENCES workshops(id)
);

CREATE TABLE payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    registration_id INT NOT NULL UNIQUE,
    amount DECIMAL(10, 2) NOT NULL,
    payment_method VARCHAR(30) NOT NULL DEFAULT 'Pending',
    payment_status VARCHAR(20) NOT NULL DEFAULT 'Unpaid', -- Unpaid, Pending (waiting for admin verification), Paid
    reference_number VARCHAR(50) NULL,
    payment_date DATETIME NULL,
    checkout_session_id VARCHAR(100) NULL,                -- PayMongo checkout session (online payments)
    INDEX idx_pay_checkout (checkout_session_id),
    FOREIGN KEY (registration_id) REFERENCES registrations(id)
);

-- Every status change is recorded here for documentation and tracking.
CREATE TABLE registration_status_log (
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

-- One row per workshop cancellation or reschedule, with the previous schedule kept for reference.
CREATE TABLE workshop_changes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    workshop_id INT NOT NULL,
    change_type VARCHAR(20) NOT NULL,                     -- Cancelled, Rescheduled
    reason TEXT NULL,                                     -- cancellation reason / rescheduling details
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

-- Participant notifications (in-system bell + email delivery status). Never deleted.
CREATE TABLE notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    registration_id INT NULL,
    workshop_id INT NOT NULL,
    change_id INT NULL,                                   -- set for workshop cancellations / reschedules
    type VARCHAR(30) NOT NULL,                            -- Workshop Cancelled, Workshop Rescheduled, Registration Update
    subject VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    read_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    email_to VARCHAR(100) NULL,
    email_status VARCHAR(10) NOT NULL DEFAULT 'Pending',  -- Pending, Sent, Failed
    email_error VARCHAR(255) NULL,
    email_attempts INT NOT NULL DEFAULT 0,
    email_sent_at DATETIME NULL,
    UNIQUE KEY uq_change_user (change_id, user_id),       -- one notification per person per change (no duplicates)
    INDEX idx_notif_user (user_id, is_read),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (registration_id) REFERENCES registrations(id),
    FOREIGN KEY (workshop_id) REFERENCES workshops(id),
    FOREIGN KEY (change_id) REFERENCES workshop_changes(id)
);

-- Admin account (same login as your current database).
INSERT INTO users (username, password, role, first_name, middle_name, last_name, email, phone) VALUES
('admin', '$2y$10$PKidkJqIvdHC/bTk614XUuLCRMeuAcou4f0cYCL0lhWzGbWC4LV4S', 'admin', 'System', NULL, 'Administrator', 'admin@school.edu.ph', '09170000001');

INSERT INTO venues (venue_name, building, floor, room, capacity) VALUES
('Main Audio-Visual Auditorium', 'Building A', '2nd Floor', 'Auditorium', 80),
('Culinary & Baking Studio', 'Hospitality Wing', '1st Floor', 'Room 104', 25),
('Community Function Hall', 'Social Center', 'Ground Floor', 'Function Hall', 60);

INSERT INTO workshops (venue_id, title, category, instructor, description, event_date, event_time, fee, max_slots) VALUES
(1, 'Teenage Pregnancy Awareness Workshop', 'Health & Youth Advocacy', 'Dr. Elena Mendoza, MD', 'Interactive seminar on reproductive health and youth support.', '2026-12-18', '09:00:00', 0.00, 50),
(2, 'Pastries & Baking Workshop', 'Culinary Arts', 'Chef Marco Villanueva', 'Hands-on baking session for croissants, tarts, and artisan bread.', '2026-12-20', '13:00:00', 950.00, 20),
(3, 'Basic First Aid & Emergency Response', 'Health & Safety', 'Nurse Patricia Gomez, RN', 'Practical training in CPR, wound care, and emergency response.', '2026-12-23', '08:30:00', 300.00, 35),
(3, 'Personal Financial Literacy & Budgeting', 'Life Skills', 'Prof. Ramon Castillo, CPA', 'Learn practical saving habits and starter budgeting.', '2026-12-28', '14:00:00', 250.00, 40);
