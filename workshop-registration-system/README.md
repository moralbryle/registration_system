# Workshop Registration System

A PHP + MySQL web app for registering participants to workshops, with an admin panel.

## Features
- Participant sign-up / login, workshop registration with slot limits and waitlist
- Payments (GCash, bank transfer, cash) that stay **Pending until the admin verifies** them
- Admin panel: participants-per-workshop list (printable), add/edit participants and workshops, venues, attendance verification
- Workshop **Cancel** and **Reschedule** (with reason / details). Registered participants are notified automatically after the admin confirms: a bell with unread count, announcements on their dashboard, a popup after login, and an email ("Workshop Cancellation Notice" / "Workshop Schedule Update"). The admin sees the delivery status of every email (Pending / Sent / Failed) in the Notification History and can retry failed ones.
- **Online payments with PayMongo** (GCash, Maya, card, QR Ph): participants pay on PayMongo's checkout page and the registration becomes **Paid automatically** - no manual verification, so it scales to thousands of participants. Cash at the registrar window is the only manual case. Without PayMongo keys, the manual payment form is used.
- Registration statuses instead of deleting: **Confirmed**, **Rescheduled** (with a new date), **Cancelled** (plus automatic **Waitlisted** when a workshop is full). Admins change them from the Registrations page, and every change is kept in a status history. Nothing is deleted from the database.
- Printable certificate of completion (released after the workshop once payment is verified and attendance is confirmed)

## Requirements
PHP 7.4+ with mysqli, and MySQL/MariaDB.

## Run locally (XAMPP)
1. Copy this folder into `htdocs` and start Apache and MySQL.
2. In phpMyAdmin, import `regist_db.sql` (creates the `regist_db` database).
3. Open `http://localhost/<folder-name>/login.php`.

Already have a database with data (an older version)? Import **`update_database.sql`** instead. It brings the database up to date and keeps your records (see *Updating an existing database* below).

Default local DB settings are `root` with no password. To use different settings, copy `config.example.php` to `config.php` and edit it.

## Email
Notifications always appear inside the system. To also send emails, set up one of these (in `config.php` - see `config.example.php` - or as environment variables):

| Setting | `smtp` (XAMPP / local) | `brevo` (Railway) |
|---|---|---|
| `MAIL_DRIVER` | `smtp` | `brevo` |
| `MAIL_FROM`, `MAIL_FROM_NAME` | sender address and name | a sender verified in Brevo |
| other | `SMTP_HOST`, `SMTP_PORT`, `SMTP_SECURE` (tls/ssl), `SMTP_USER`, `SMTP_PASS` | `BREVO_API_KEY` |

For Gmail SMTP, use an **App Password** (Google Account > Security > 2-Step Verification > App passwords), not your normal password.

**Railway:** outbound SMTP is blocked on the Free, Trial and Hobby plans, so use `MAIL_DRIVER=brevo` there (it sends over HTTPS). Add the variables under Service > Variables.

If email is not set up, each email is marked **Failed** with the reason, and you can press **Retry failed emails** in Workshop > Notification History after fixing the settings.

## Demo payments (testing without PayMongo)
Set the variable `PAYMENT_DEMO` = `1` (Railway: web service > Variables; XAMPP: `'payment_demo' => true` in `config.php`). **Pay Online** then opens a built-in **TEST payment page** (`demo_checkout.php`): the participant picks GCash, Maya or card, clicks *Pay (test)*, and the registration becomes **Paid automatically** with a `DEMO-...` reference - no PayMongo account, no real money. Revenue, Reports and certificates update as with a real payment. When `PAYMONGO_SECRET_KEY` is set, real PayMongo takes over automatically.

## Online payments (PayMongo)
1. Create a PayMongo account and get your **test** keys (Dashboard > Developers). Test mode moves no real money.
2. Set `PAYMONGO_SECRET_KEY` (`sk_test_...`) in `config.php` or in Railway's Variables.
3. On a public site (Railway): Dashboard > Developers > Webhooks > add `https://<your-site>/paymongo_webhook.php`, event `checkout_session.payment.paid`. Copy its secret into `PAYMONGO_WEBHOOK_SECRET`.
4. Optional: `PAYMONGO_METHODS` (default `gcash,card`; add `paymaya`, `qrph`, `grab_pay`... only if they are enabled on your PayMongo account - if PayMongo refuses the list, the app retries with fewer methods). `APP_URL` if the site address is detected wrongly.
5. Log in as admin > **Registrations** > **Test PayMongo**. It checks the key, test/live mode, the site address and the webhook secret, and creates an unpaid test checkout to prove PayMongo accepts the key (no one is charged). It shows PayMongo's exact error if something is wrong.

How a payment is confirmed: PayMongo calls `paymongo_webhook.php` (signature-checked), and when the participant returns, `payment_return.php` also asks PayMongo for the result - so it works on XAMPP too, where PayMongo cannot reach your computer. The admin's **Check online payments** button re-checks any that are still Unpaid. A payment is only marked Paid if the amount covers the fee.

## Updating an existing database
`update_database.sql` updates a database from **any older version** of this system in one run, and it is safe to run again (each step checks first). It keeps your participants, workshops, registrations and payments, and at the end it removes the sample participants (emails ending in `@participants.workshop.local`) with their records. **Back up first** (phpMyAdmin > Export, or a Railway backup), then run it in phpMyAdmin's SQL tab or Railway's MySQL console.

## Admin account
The database script creates one admin account (username `admin`) and no participants. Change the admin password after deploying.

## Database
See `regist_db.sql`. Tables: users, venues, workshops, registrations, payments.

## Deploying on Railway
1. New Project > Deploy from GitHub repo (Railway builds the included `Dockerfile`).
2. In the same project: + New > Database > MySQL.
3. On the web service, add variables that reference the MySQL service: `MYSQLHOST`, `MYSQLPORT`, `MYSQLUSER`, `MYSQLPASSWORD`, `MYSQLDATABASE` (the app reads these automatically).
4. Import `railway_import.sql` into the Railway MySQL database (Railway's mysql shell, or a MySQL client using the database's connection details).
5. Service > Settings > Networking > Generate Domain, then open `/login.php`.

GitHub Pages cannot run PHP/MySQL; use a PHP host such as Railway.
