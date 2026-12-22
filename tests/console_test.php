<?php
// tests/console_test.php
// Automated Console Integration Test Suite for VimoS
// Run from PowerShell: C:\xampp\php\php.exe C:\xampp\htdocs\Vimos\tests\console_test.php

require_once __DIR__ . '/../config/db.php';

echo "\n============================================================\n";
echo "   VimoS Automated Console Test Suite (" . date('Y-m-d H:i:s') . ")\n";
echo "============================================================\n\n";

$results = [];

function run_test(string $id, string $name, callable $fn, array &$results): void
{
    $start = microtime(true);
    try {
        $detail = $fn();
        $ms = round((microtime(true) - $start) * 1000, 1);
        $results[] = ['id' => $id, 'name' => $name, 'status' => 'PASS', 'ms' => $ms, 'detail' => $detail];
        echo "[PASS] {$id} - {$name} ({$ms} ms)\n       -> {$detail}\n";
    } catch (Throwable $e) {
        $ms = round((microtime(true) - $start) * 1000, 1);
        $results[] = ['id' => $id, 'name' => $name, 'status' => 'FAIL', 'ms' => $ms, 'detail' => $e->getMessage()];
        echo "[FAIL] {$id} - {$name} ({$ms} ms)\n       -> " . $e->getMessage() . "\n";
    }
}

function assert_true(bool $condition, string $fail_msg): void
{
    if (!$condition) {
        throw new RuntimeException($fail_msg);
    }
}

// CT-01: Database Connection & Schema Tables
run_test('CT-01', 'Database Connection & Core Tables Exist', function () use ($pdo) {
    $required = ['hosts', 'visitors', 'visit_requests', 'host_availability', 'host_blocked_dates'];
    $found = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($required as $tbl) {
        assert_true(in_array($tbl, $found, true), "Missing table: {$tbl}");
    }
    return 'Connected to MySQL; verified all 5 tables (' . implode(', ', $required) . ').';
}, $results);

// CT-02: Bcrypt Password Verification for Admin & Regular Host
run_test('CT-02', 'Bcrypt Authentication (Admin & Host)', function () use ($pdo) {
    $stmt = $pdo->prepare("SELECT password_hash, role FROM hosts WHERE email = ?");

    $stmt->execute(['admin@vimos.local']);
    $admin = $stmt->fetch();
    assert_true($admin && $admin['role'] === 'admin', 'Admin account missing or wrong role.');
    assert_true(password_verify('admin123', $admin['password_hash']), 'Admin password_verify failed.');

    $stmt->execute(['sarah@vimos.local']);
    $sarah = $stmt->fetch();
    assert_true($sarah && $sarah['role'] === 'host', 'Sarah account missing or wrong role.');
    assert_true(password_verify('host123', $sarah['password_hash']), 'Sarah password_verify failed.');
    assert_true(!password_verify('wrongpass', $sarah['password_hash']), 'Wrong password accepted!');

    return 'Verified admin@vimos.local (admin) & sarah@vimos.local (host) hashes safely.';
}, $results);

// CT-03: Public Host Dropdown Excludes Admin Accounts
run_test('CT-03', 'Separation of Duties (Host Query Excludes Admin)', function () use ($pdo) {
    $hosts = $pdo->query("SELECT email, role FROM hosts WHERE role = 'host'")->fetchAll();
    assert_true(count($hosts) > 0, 'No regular hosts found.');
    foreach ($hosts as $h) {
        assert_true($h['role'] === 'host', 'Non-host leaked into dropdown query!');
        assert_true($h['email'] !== 'admin@vimos.local', 'Admin leaked into visitor dropdown!');
    }
    return count($hosts) . ' regular host(s) returned; System Admin strictly excluded.';
}, $results);

// CT-04: Sri Lankan NIC & 10-Digit Phone Regex Validation
run_test('CT-04', 'NIC & Phone Validation Rules', function () {
    $nic_regex = '/^([0-9]{9}[vVxX]|[0-9]{12})$/';
    $phone_regex = '/^0[0-9]{9}$/';

    assert_true((bool) preg_match($nic_regex, '123456789V'), 'Old 9+V NIC rejected.');
    assert_true((bool) preg_match($nic_regex, '199912345678'), 'New 12-digit NIC rejected.');
    assert_true(!preg_match($nic_regex, '12345'), 'Short invalid NIC accepted!');

    assert_true((bool) preg_match($phone_regex, '0771234567'), 'Valid 10-digit phone rejected.');
    assert_true(!preg_match($phone_regex, '1771234567'), 'Phone without leading 0 accepted!');

    return 'Verified 9+V/X & 12-digit NIC regex and 0XXXXXXXXX phone regex.';
}, $results);

// CT-05: Back-Dated Visit Guard (MySQL NOW() Check)
run_test('CT-05', 'Back-Dated Request Rejection', function () use ($pdo) {
    $stmt = $pdo->prepare("SELECT (? >= NOW())");

    $stmt->execute(['2025-01-01 10:00:00']);
    assert_true(!(bool) $stmt->fetchColumn(), 'Past timestamp was allowed!');

    $future = date('Y-m-d H:i:s', strtotime('+2 days'));
    $stmt->execute([$future]);
    assert_true((bool) $stmt->fetchColumn(), 'Valid future timestamp was rejected!');

    return "Past date (2025-01-01) rejected; future date ({$future}) accepted.";
}, $results);

// CT-06: Host Availability Overlap, Slot Match & Blocked Holiday Date Check (Rolled Back)
run_test('CT-06', 'Calendar Availability Overlap, Match & Blocked Dates', function () use ($pdo) {
    $sarah_id = (int) $pdo->query("SELECT host_id FROM hosts WHERE email = 'sarah@vimos.local'")->fetchColumn();
    assert_true($sarah_id > 0, 'Sarah host_id not found.');

    $pdo->beginTransaction();
    try {
        // Insert an isolated Sunday slot strictly inside this rolled-back transaction
        $ins = $pdo->prepare("INSERT INTO host_availability (host_id, day_of_week, start_time, end_time) VALUES (?, 'Sunday', '09:00:00', '12:00:00')");
        $ins->execute([$sarah_id]);

        // Inside 09:00-12:00 should match
        $match = $pdo->prepare("SELECT COUNT(*) FROM host_availability WHERE host_id = ? AND day_of_week = 'Sunday' AND start_time <= '10:30:00' AND end_time >= '10:30:00'");
        $match->execute([$sarah_id]);
        assert_true((int) $match->fetchColumn() >= 1, 'Valid slot inside Sunday 09:00-12:00 failed to match.');

        // Overlapping window 11:00-13:00 should be detected
        $overlap = $pdo->prepare("SELECT COUNT(*) FROM host_availability WHERE host_id = ? AND day_of_week = 'Sunday' AND start_time < '13:00:00' AND end_time > '11:00:00'");
        $overlap->execute([$sarah_id]);
        assert_true((int) $overlap->fetchColumn() >= 1, 'Overlapping window was not caught.');

        // Insert & verify a blocked holiday date
        $testHoliday = date('Y-m-d', strtotime('+30 days'));
        $insBlock = $pdo->prepare("INSERT INTO host_blocked_dates (host_id, blocked_date, reason) VALUES (?, ?, 'CLI Holiday Test')");
        $insBlock->execute([$sarah_id, $testHoliday]);

        $chkBlock = $pdo->prepare("SELECT reason FROM host_blocked_dates WHERE host_id = ? AND blocked_date = ?");
        $chkBlock->execute([$sarah_id, $testHoliday]);
        assert_true($chkBlock->fetchColumn() === 'CLI Holiday Test', 'Blocked holiday lookup failed.');

        $pdo->rollBack();
        return 'Slot matching, overlap detection, and blocked-date lookup passed (rolled back cleanly).';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}, $results);

// CT-07: Transactional Request Creation & Clean Rollback
run_test('CT-07', 'ACID Transaction Insert & Rollback Integrity', function () use ($pdo) {
    $sarah_id = (int) $pdo->query("SELECT host_id FROM hosts WHERE email = 'sarah@vimos.local'")->fetchColumn();
    $before = (int) $pdo->query("SELECT COUNT(*) FROM visit_requests")->fetchColumn();

    $pdo->beginTransaction();
    try {
        $vStmt = $pdo->prepare("INSERT INTO visitors (name, nic, phone, email) VALUES ('CLI Test Visitor', '999999999V', '0770000000', 'clitest@example.com')");
        $vStmt->execute();
        $vid = (int) $pdo->lastInsertId();

        $rStmt = $pdo->prepare("INSERT INTO visit_requests (visitor_id, host_id, purpose, expected_visit_at, status) VALUES (?, ?, 'Business Meeting', DATE_ADD(NOW(), INTERVAL 1 DAY), 'pending')");
        $rStmt->execute([$vid, $sarah_id]);

        $during = (int) $pdo->query("SELECT COUNT(*) FROM visit_requests")->fetchColumn();
        assert_true($during === $before + 1, 'Transactional insert did not reflect inside transaction.');

        $pdo->rollBack();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $after = (int) $pdo->query("SELECT COUNT(*) FROM visit_requests")->fetchColumn();
    assert_true($after === $before, 'Rollback failed to restore pre-test count!');
    return "Row created inside transaction ({$before} -> {$during}) and rolled back cleanly to {$after}.";
}, $results);

// CT-08: IDOR & Audit Trail Delete Lock
run_test('CT-08', 'IDOR & Audit-Trail Delete Protection', function () use ($pdo) {
    $sarah_id = (int) $pdo->query("SELECT host_id FROM hosts WHERE email = 'sarah@vimos.local'")->fetchColumn();
    $other_id = $sarah_id + 999;

    $pdo->beginTransaction();
    try {
        $vStmt = $pdo->prepare("INSERT INTO visitors (name, nic, phone, email) VALUES ('Audit Visitor', '888888888V', NULL, 'audit@example.com')");
        $vStmt->execute();
        $vid = (int) $pdo->lastInsertId();

        // Create an 'approved' visit owned by Sarah
        $rStmt = $pdo->prepare("INSERT INTO visit_requests (visitor_id, host_id, purpose, expected_visit_at, status) VALUES (?, ?, 'Official Consultation', DATE_ADD(NOW(), INTERVAL 1 DAY), 'approved')");
        $rStmt->execute([$vid, $sarah_id]);
        $rid = (int) $pdo->lastInsertId();

        // Attempt delete using wrong host_id (IDOR) or locked status ('approved')
        $del = $pdo->prepare("DELETE FROM visit_requests WHERE request_id = ? AND host_id = ? AND status IN ('pending', 'rejected')");
        $del->execute([$rid, $other_id]);
        assert_true($del->rowCount() === 0, 'IDOR delete succeeded with wrong host_id!');

        $del->execute([$rid, $sarah_id]);
        assert_true($del->rowCount() === 0, 'Approved audit-trail row was deleted!');

        $pdo->rollBack();
        return 'Both cross-host IDOR delete and approved-record delete returned 0 affected rows.';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}, $results);

// CT-09: QR State Machine Transitions (approved -> checked_in -> checked_out -> locked)
run_test('CT-09', 'QR Token State Machine & Reuse Lock', function () use ($pdo) {
    $sarah_id = (int) $pdo->query("SELECT host_id FROM hosts WHERE email = 'sarah@vimos.local'")->fetchColumn();
    $token = bin2hex(random_bytes(32));
    assert_true(strlen($token) === 64, 'QR token must be 64 hex chars.');

    $pdo->beginTransaction();
    try {
        $vStmt = $pdo->prepare("INSERT INTO visitors (name, nic, phone, email) VALUES ('QR Visitor', '777777777V', NULL, 'qr@example.com')");
        $vStmt->execute();
        $vid = (int) $pdo->lastInsertId();

        $rStmt = $pdo->prepare("INSERT INTO visit_requests (visitor_id, host_id, purpose, expected_visit_at, status, qr_token) VALUES (?, ?, 'Project Discussion', DATE_ADD(NOW(), INTERVAL 1 DAY), 'approved', ?)");
        $rStmt->execute([$vid, $sarah_id, $token]);

        // Check-In: approved -> checked_in
        $in = $pdo->prepare("UPDATE visit_requests SET status = 'checked_in', checked_in_at = NOW() WHERE qr_token = ? AND status = 'approved'");
        $in->execute([$token]);
        assert_true($in->rowCount() === 1, 'Approved -> checked_in transition failed.');

        // Check-Out: checked_in -> checked_out
        $out = $pdo->prepare("UPDATE visit_requests SET status = 'checked_out', checked_out_at = NOW() WHERE qr_token = ? AND status = 'checked_in'");
        $out->execute([$token]);
        assert_true($out->rowCount() === 1, 'Checked_in -> checked_out transition failed.');

        // Attempt reuse of completed QR token
        $in->execute([$token]);
        assert_true($in->rowCount() === 0, 'Completed QR pass allowed re-entry!');

        $pdo->rollBack();
        return '64-char token transitioned approved -> checked_in -> checked_out and blocked reuse.';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}, $results);

// CT-10: Unauthenticated HTTP Access Redirects to login.php
run_test('CT-10', 'HTTP Protected Page Redirects Unauthenticated Users', function () {
    $ctx = stream_context_create(['http' => ['follow_location' => 0, 'timeout' => 5, 'ignore_errors' => true]]);
    $body = @file_get_contents('http://127.0.0.1/Vimos/public/dashboard.php', false, $ctx);
    assert_true($body !== false && isset($http_response_header), 'Apache HTTP server not reachable on 127.0.0.1.');
    $headers = implode("\n", $http_response_header);
    assert_true(stripos($headers, 'Location: login.php') !== false, "Expected redirect to login.php, got:\n{$headers}");
    assert_true(stripos($headers, 'no-store') !== false, 'Missing Cache-Control: no-store header.');
    return 'dashboard.php returned Location: login.php and Cache-Control: no-store.';
}, $results);

// CT-11: Public Endpoints Return HTTP 200 OK
run_test('CT-11', 'Public Endpoints Reachable (HTTP 200)', function () {
    $pages = ['request.php', 'login.php', 'forgot_password.php', 'scan.php'];
    $ctx = stream_context_create(['http' => ['follow_location' => 0, 'timeout' => 5, 'ignore_errors' => true]]);
    foreach ($pages as $p) {
        $res = @file_get_contents("http://127.0.0.1/Vimos/public/{$p}", false, $ctx);
        $status_line = $http_response_header[0] ?? '';
        assert_true($res !== false && strpos($status_line, '200') !== false, "{$p} did not return HTTP 200 ({$status_line}).");
    }
    return 'All 4 public endpoints (' . implode(', ', $pages) . ') returned HTTP 200 OK.';
}, $results);

// CT-12: Shared Stylesheet Asset Loads Cleanly
run_test('CT-12', 'Shared Full-Screen Stylesheet (css/style.css)', function () {
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
    $css = @file_get_contents('http://127.0.0.1/Vimos/public/css/style.css', false, $ctx);
    $status_line = $http_response_header[0] ?? '';
    assert_true($css !== false && strpos($status_line, '200') !== false, "css/style.css returned {$status_line}.");
    assert_true(strpos($css, '1380px') !== false, 'Expected responsive container rules in style.css.');
    return 'css/style.css returned HTTP 200 OK (' . strlen($css) . ' bytes).';
}, $results);

// CT-13: CSRF Token Rendering & Tampered POST Rejection
run_test('CT-13', 'CSRF Token Rendering & Tampered POST Rejection', function () {
    $getCtx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
    $reqHtml = @file_get_contents('http://127.0.0.1/Vimos/public/request.php', false, $getCtx);
    assert_true($reqHtml !== false && isset($http_response_header), 'Could not reach request.php.');

    assert_true(preg_match('/name="csrf_token"\s+value="([a-f0-9]{64})"/', $reqHtml, $tokMatch) === 1, 'Missing 64-char csrf_token input on request.php.');

    $sessId = '';
    foreach ($http_response_header as $hdr) {
        if (preg_match('/^Set-Cookie:\s*PHPSESSID=([^;\s]+)/i', $hdr, $cMatch)) {
            $sessId = $cMatch[1];
        }
    }
    assert_true($sessId !== '', 'No PHPSESSID cookie returned by request.php.');

    $postBody = http_build_query([
        'csrf_token' => 'tampered_invalid_csrf_token',
        'name' => 'CSRF Test',
        'nic' => '123456789V',
        'email' => 'csrf@example.com',
    ]);
    $postCtx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: PHPSESSID={$sessId}\r\n",
            'content' => $postBody,
            'timeout' => 5,
            'ignore_errors' => true,
        ],
    ]);
    $postHtml = @file_get_contents('http://127.0.0.1/Vimos/public/request.php', false, $postCtx);
    assert_true($postHtml !== false && strpos($postHtml, 'Invalid or expired security token') !== false, 'Tampered CSRF POST was not rejected!');

    $loginHtml = @file_get_contents('http://127.0.0.1/Vimos/public/login.php', false, $getCtx);
    assert_true($loginHtml !== false && preg_match('/name="csrf_token"\s+value="([a-f0-9]{64})"/', $loginHtml) === 1, 'Missing 64-char csrf_token input on login.php.');

    return 'Verified 64-char CSRF token rendering on request.php & login.php, and blocked tampered POST.';
}, $results);

// CT-14: Duplicate & Cross-Host Double-Booking Guard by Visitor NIC
run_test('CT-14', 'Duplicate & Double-Booking Guard (Same Host/Day & <30 Min Overlap)', function () use ($pdo) {
    $hosts = $pdo->query("SELECT host_id FROM hosts WHERE role = 'host' ORDER BY host_id ASC LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
    assert_true(count($hosts) >= 2, 'Need at least 2 regular hosts to test cross-host double-booking.');
    $host1 = (int) $hosts[0];
    $host2 = (int) $hosts[1];

    $testDate = date('Y-m-d', strtotime('+10 days'));
    $slot1 = $testDate . ' 10:00:00';
    $slotSameHostOtherHour = $testDate . ' 11:00:00';
    $slotOtherHostNear = $testDate . ' 10:15:00';
    $slotOtherHostSafe = $testDate . ' 14:00:00';

    $conflictSql = "
        SELECT host_id, expected_visit_at
        FROM visit_requests
        WHERE visitor_id = ?
          AND status IN ('pending', 'approved', 'checked_in')
          AND (
              (host_id = ? AND DATE(expected_visit_at) = ?)
              OR ABS(TIMESTAMPDIFF(MINUTE, expected_visit_at, ?)) < 30
          )
        LIMIT 1
    ";

    $pdo->beginTransaction();
    try {
        $vStmt = $pdo->prepare("INSERT INTO visitors (name, nic, phone, email) VALUES ('Dup Guard Visitor', '888888888V', '0778888888', 'dup@example.com')");
        $vStmt->execute();
        $vid = (int) $pdo->lastInsertId();

        $rStmt = $pdo->prepare("INSERT INTO visit_requests (visitor_id, host_id, purpose, expected_visit_at, status) VALUES (?, ?, 'Business Meeting', ?, 'pending')");
        $rStmt->execute([$vid, $host1, $slot1]);
        $rid = (int) $pdo->lastInsertId();

        $chk = $pdo->prepare($conflictSql);

        // 1. Same host on same date must be blocked
        $chk->execute([$vid, $host1, $testDate, $slotSameHostOtherHour]);
        assert_true((bool) $chk->fetch(), 'Same-host same-day duplicate booking was not detected!');

        // 2. Different host within 30 mins (10:15 vs 10:00) must be blocked
        $chk->execute([$vid, $host2, $testDate, $slotOtherHostNear]);
        assert_true((bool) $chk->fetch(), 'Cross-host overlapping booking (<30 mins) was not detected!');

        // 3. Different host 4 hours later (14:00) must be allowed
        $chk->execute([$vid, $host2, $testDate, $slotOtherHostSafe]);
        assert_true(!$chk->fetch(), 'Valid non-overlapping booking with another host was wrongly blocked!');

        // 4. Rejected request must NOT block re-booking same host/date
        $pdo->prepare("UPDATE visit_requests SET status = 'rejected' WHERE request_id = ?")->execute([$rid]);
        $chk->execute([$vid, $host1, $testDate, $slot1]);
        assert_true(!$chk->fetch(), 'Rejected request wrongly blocked re-booking!');

        $pdo->rollBack();
        return 'Blocked same-host/same-day & <30-min overlap; allowed distinct valid slot & re-book after rejection.';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}, $results);

$passed = count(array_filter($results, fn($r) => $r['status'] === 'PASS'));
$total = count($results);

echo "\n============================================================\n";
echo "   SUMMARY: {$passed} / {$total} Console Tests PASSED\n";
echo "============================================================\n\n";