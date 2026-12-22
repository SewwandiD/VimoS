# VimoS — Web-Based Visitor Management System

**VimoS** is a procedural PHP 8.2 + MySQL/MariaDB Visitor Management System built for structured pre-visit requests, role-based staff approvals, email QR pass delivery, mobile security gate verification, host availability/holiday scheduling, and date-range reporting.

---

## Technology Stack & Dependencies

- **Backend:** Plain procedural PHP `8.2.12` (no application framework)
- **Database:** MySQL / MariaDB `10.4+` via **PDO** (`utf8mb4`, prepared statements, `ERRMODE_EXCEPTION`, `EMULATE_PREPARES => false`)
- **Frontend:** HTML5, custom CSS3 ([Public/css/style.css](Public/css/style.css)), minimal vanilla JavaScript
- **Email Transport:** Manually bundled **PHPMailer** inside [Includes/PHPMailer/](Includes/PHPMailer/) (`Exception.php`, `PHPMailer.php`, `SMTP.php`) using SMTP + `STARTTLS` (Port `587`)
- **QR Generation:** External PNG generation via `api.qrserver.com` embedded inline (`cid:vimos_qr`) inside approval emails (5-second HTTP timeout + direct scan URL fallback)
- **Server Environment:** Windows XAMPP (Apache `2.4+`, PHP `8.2+`, MariaDB `10.4+`)

---

## Local Setup Instructions

1. **Clone / Place Project Folder**
   - Place the repository inside `C:\xampp\htdocs\Vimos` (preserving lowercase include/table references).
   - Start **Apache** and **MySQL** in the XAMPP Control Panel.

2. **Import the Database Schema**
   - Create a database named `vimos` in phpMyAdmin (`http://localhost/phpmyadmin`).
   - Import [SQL/schema.sql](SQL/schema.sql) to create all 5 tables (`hosts`, `visitors`, `visit_requests`, `host_availability`, `host_blocked_dates`), unique keys (`uk_host_email`, `uk_visitor_nic`, `uk_host_block_date`, `qr_token`), and foreign key constraints (`fk_host`, `fk_visitor`, `fk_avail_host`, `fk_block_host`).
   - Seed an admin (`role = 'admin'`) and host (`role = 'host'`) account in `hosts` using PHP `password_hash(..., PASSWORD_DEFAULT)`.

3. **Configure Secrets (`Config/db.php`)**
   - Copy [Config/db.example.php](Config/db.example.php) to `Config/db.php` *(already ignored by `.gitignore`)*.
   - Update MySQL credentials if needed (`127.0.0.1`, `vimos`).
   - Set `SMTP_USER` and a Gmail **App Password** in `SMTP_PASS`.
   - For **phone QR scanning over LAN/Wi-Fi**, update `BASE_URL` to your laptop's IPv4 address (e.g., `http://192.168.1.4/Vimos/public`) and allow inbound TCP Port `80` in Windows Firewall.

4. **Verify Setup**
   - Visitor booking form: `http://localhost/Vimos/public/request.php`
   - Staff & Admin portal: `http://localhost/Vimos/public/login.php`

---

## Project Structure

- `Config/db.example.php` — Template for local database, `BASE_URL`, and SMTP constants (`Config/db.php` excluded via `.gitignore`).
- `Includes/` — Shared server helpers (`auth.php` session/RBAC/timeout/CSRF, `mailer.php` SMTP helper, `nav.php` shared navigation + `bfcache` guard, `PHPMailer/`).
- `Public/` — Application entry points (`request.php`, `login.php`, `logout.php`, `forgot_password.php`, `reset_password.php`, `dashboard.php`, `visit_requests.php`, `update_status.php`, `delete_request.php`, `visitors.php`, `visitor_edit.php`, `availability.php`, `signup.php`, `reports.php`, `scan.php`, and `css/style.css`).
- `SQL/schema.sql` — Complete 5-table MariaDB schema and constraints.
- `tests/` — Automated verification suites (`console_test.php` and `VimoS_Postman_Collection.json`).

---

## Automated Testing

1. **Console Integration Suite (`tests/console_test.php`):**
   ```powershell
   C:\xampp\php\php.exe C:\xampp\htdocs\Vimos\tests\console_test.php
   ```
   Verifies database tables, password hashing, regexes, back-date/availability/blocked-date rules, duplicate & cross-host double-booking conflict checks, transactional rollback integrity, IDOR/audit locks, QR state transitions, auth redirects, and CSRF token verification (`14 / 14` tests).

2. **Postman Security & Functional Suite (`tests/VimoS_Postman_Collection.json`):**
   - Import `tests/VimoS_Postman_Collection.json` into Postman Runner (targeting `http://localhost/Vimos/public/`) and run the collection to verify CSRF checks, session barriers, RBAC, IDOR guards, and invalid QR rejection.
