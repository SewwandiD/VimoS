<?php
// public/update_status.php
// Approves (generates QR token + emails QR pass) or rejects a pending visit request

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';

// 1. Every host page/action must enforce login first
require_login();

// 2. Only accept POST requests — never allow state changes via a GET link
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php');
    exit;
}

$redirect = ($_POST['from'] ?? '') === 'requests' ? 'visit_requests.php' : 'dashboard.php';

// 2b. Verify CSRF token before making any status or email changes
if (!verify_csrf_token()) {
    header('Location: ' . $redirect . '?error=csrf');
    exit;
}

// 3. Cast request_id to integer and read the button action ('approve' or 'reject')
$request_id = (int) ($_POST['request_id'] ?? 0);
$action = $_POST['action'] ?? '';

// 4. Update status ONLY if the request belongs to the logged-in host AND is currently 'pending'
$query_flag = '';
if ($action === 'approve') {
    // Generate a cryptographically secure 64-character hex QR token (never guessable like request_id)
    $qr_token = bin2hex(random_bytes(32));

    $stmt = $pdo->prepare("
        UPDATE visit_requests
        SET status = 'approved', qr_token = ?
        WHERE request_id = ? AND host_id = ? AND status = 'pending' AND expected_visit_at >= NOW()
    ");
    $stmt->execute([$qr_token, $request_id, $_SESSION['host_id']]);

    // Only email the visitor if an actual pending row owned by this host was updated
    if ($stmt->rowCount() === 1) {
        // Fetch visitor + host details for the QR Pass email
        $infoStmt = $pdo->prepare("
            SELECT v.name AS visitor_name, v.email AS visitor_email,
                   h.name AS host_name,
                   vr.purpose, vr.expected_visit_at
            FROM visit_requests vr
            JOIN visitors v ON vr.visitor_id = v.visitor_id
            JOIN hosts h ON vr.host_id = h.host_id
            WHERE vr.request_id = ?
        ");
        $infoStmt->execute([$request_id]);
        $visit = $infoStmt->fetch();

        if ($visit) {
            // Build the scan URL encoded inside the QR code
            $scan_url = BASE_URL . '/scan.php?token=' . urlencode($qr_token);

            // Fetch QR code PNG bytes over HTTPS (5-second timeout so approval never hangs)
            $qr_api_url = 'https://api.qrserver.com/v1/create-qr-code/?size=250x250&data=' . urlencode($scan_url);
            $context = stream_context_create(['http' => ['timeout' => 5]]);
            $qr_png_bytes = @file_get_contents($qr_api_url, false, $context);

            // Escape all dynamic fields before building the HTML email
            $safe_visitor = htmlspecialchars($visit['visitor_name']);
            $safe_host = htmlspecialchars($visit['host_name']);
            $safe_purpose = htmlspecialchars($visit['purpose']);
            $safe_time = htmlspecialchars($visit['expected_visit_at']);
            $safe_url = htmlspecialchars($scan_url);

            // Show embedded inline QR image if PNG fetch succeeded
            $qr_img_html = ($qr_png_bytes !== false)
                ? "<p style='text-align:center; margin: 20px 0;'><img src='cid:vimos_qr' alt='Visitor QR Pass' width='220' height='220' style='border: 1px solid #ddd; padding: 8px; border-radius: 6px;'></p>"
                : '';

            $html_body = "
                <div style='font-family: sans-serif; color: #333; line-height: 1.6; max-width: 520px;'>
                    <h2 style='color: #28a745;'>✅ Visit Request Approved — VimoS</h2>
                    <p>Hello <strong>{$safe_visitor}</strong>,</p>
                    <p>Your visit request with <strong>{$safe_host}</strong> has been <strong>approved</strong>.</p>
                    <table style='width: 100%; border-collapse: collapse; margin: 14px 0; font-size: 0.95rem;'>
                        <tr><td style='padding: 6px 0; color: #666;'><strong>Host:</strong></td><td>{$safe_host}</td></tr>
                        <tr><td style='padding: 6px 0; color: #666;'><strong>Purpose:</strong></td><td>{$safe_purpose}</td></tr>
                        <tr><td style='padding: 6px 0; color: #666;'><strong>Expected Visit:</strong></td><td>{$safe_time}</td></tr>
                    </table>
                    <p>Please present this QR code at the reception/security desk upon arrival (check-in) and departure (check-out):</p>
                    {$qr_img_html}
                    <p style='font-size: 0.88rem; color: #555; text-align: center;'>
                        Direct check-in/out link (for demo/testing):<br>
                        <a href='{$safe_url}' style='color: #0066cc;'>{$safe_url}</a>
                    </p>
                </div>
            ";

            // Send the approval email with the QR PNG embedded inline via CID 'vimos_qr'
            $mailResult = send_vimos_email(
                $visit['visitor_email'],
                $visit['visitor_name'],
                'Your VimoS Visitor QR Pass (Approved)',
                $html_body,
                ($qr_png_bytes !== false) ? $qr_png_bytes : null,
                'vimos_qr'
            );
            $query_flag = $mailResult['ok'] ? '?msg=approved_ok' : '?msg=approved_mail_fail';
        }
    } else {
        $query_flag = '?error=expired';
    }
} elseif ($action === 'reject') {
    $stmt = $pdo->prepare("
        UPDATE visit_requests
        SET status = 'rejected'
        WHERE request_id = ? AND host_id = ? AND status = 'pending'
    ");
    $stmt->execute([$request_id, $_SESSION['host_id']]);

    if ($stmt->rowCount() === 1) {
        $infoStmt = $pdo->prepare("
            SELECT v.name AS visitor_name, v.email AS visitor_email,
                   h.name AS host_name,
                   vr.purpose, vr.expected_visit_at
            FROM visit_requests vr
            JOIN visitors v ON vr.visitor_id = v.visitor_id
            JOIN hosts h ON vr.host_id = h.host_id
            WHERE vr.request_id = ?
        ");
        $infoStmt->execute([$request_id]);
        $visit = $infoStmt->fetch();

        if ($visit) {
            $safe_visitor = htmlspecialchars($visit['visitor_name']);
            $safe_host = htmlspecialchars($visit['host_name']);
            $safe_purpose = htmlspecialchars($visit['purpose']);
            $safe_time = htmlspecialchars($visit['expected_visit_at']);
            $safe_book_url = htmlspecialchars(BASE_URL . '/request.php');

            $html_body = "
                <div style='font-family: sans-serif; color: #333; line-height: 1.6; max-width: 520px;'>
                    <h2 style='color: #dc3545;'>Visit Request Update — VimoS</h2>
                    <p>Hello <strong>{$safe_visitor}</strong>,</p>
                    <p>Unfortunately, your visit request with <strong>{$safe_host}</strong> could not be approved at this time.</p>
                    <table style='width: 100%; border-collapse: collapse; margin: 14px 0; font-size: 0.95rem;'>
                        <tr><td style='padding: 6px 0; color: #666;'><strong>Host:</strong></td><td>{$safe_host}</td></tr>
                        <tr><td style='padding: 6px 0; color: #666;'><strong>Purpose:</strong></td><td>{$safe_purpose}</td></tr>
                        <tr><td style='padding: 6px 0; color: #666;'><strong>Requested Slot:</strong></td><td>{$safe_time}</td></tr>
                    </table>
                    <p>You may submit a new visit request for another available time slot here:<br>
                        <a href='{$safe_book_url}' style='color: #0066cc;'>{$safe_book_url}</a>
                    </p>
                </div>
            ";

            $mailResult = send_vimos_email(
                $visit['visitor_email'],
                $visit['visitor_name'],
                'Update on Your VimoS Visit Request',
                $html_body
            );
            $query_flag = $mailResult['ok'] ? '?msg=rejected_ok' : '?msg=rejected_mail_fail';
        }
    }
}

header('Location: ' . $redirect . $query_flag);
exit;