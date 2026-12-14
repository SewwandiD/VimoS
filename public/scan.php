<?php
// public/scan.php
// Public security gate page opened by scanning a visitor's QR pass (Check-In & Check-Out)

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

$token = trim($_POST['token'] ?? $_GET['token'] ?? '');
$action_banner = '';
$error_message = '';

// Show confirmation banner after Post-Redirect-Get
if (isset($_GET['done']) && $_GET['done'] === 'in') {
    $action_banner = 'Visitor successfully CHECKED IN!';
} elseif (isset($_GET['done']) && $_GET['done'] === 'out') {
    $action_banner = 'Visitor successfully CHECKED OUT! Visit is now complete.';
}

// 1. Handle POST check-in / check-out actions (never mutate database state on GET!)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $token !== '') {
    $scan_action = $_POST['scan_action'] ?? '';

    try {
        if (!verify_csrf_token()) {
            $error_message = 'Invalid or expired security token. Please refresh the page and try again.';
        } elseif ($scan_action === 'checkin') {
            // Only transition approved -> checked_in and record MySQL NOW() timestamp
            $stmt = $pdo->prepare("
                UPDATE visit_requests
                SET status = 'checked_in', checked_in_at = NOW()
                WHERE qr_token = ? AND status = 'approved'
            ");
            $stmt->execute([$token]);

            if ($stmt->rowCount() === 1) {
                header('Location: scan.php?token=' . urlencode($token) . '&done=in');
                exit;
            } else {
                $error_message = 'Could not check in. This pass may already be checked in or closed.';
            }

        } elseif ($scan_action === 'checkout') {
            // Only transition checked_in -> checked_out and record MySQL NOW() timestamp
            $stmt = $pdo->prepare("
                UPDATE visit_requests
                SET status = 'checked_out', checked_out_at = NOW()
                WHERE qr_token = ? AND status = 'checked_in'
            ");
            $stmt->execute([$token]);

            if ($stmt->rowCount() === 1) {
                header('Location: scan.php?token=' . urlencode($token) . '&done=out');
                exit;
            } else {
                $error_message = 'Could not check out. This pass may already be checked out.';
            }
        }
    } catch (PDOException $e) {
        $error_message = 'A system error occurred while updating visit status.';
    }
}

// 2. READ: Look up the visit pass by qr_token (JOIN visitors + hosts for guard verification)
$visit = null;
if ($token !== '') {
    try {
        $stmt = $pdo->prepare("
            SELECT vr.request_id, vr.status, vr.purpose, vr.expected_visit_at,
                   vr.checked_in_at, vr.checked_out_at,
                   v.name AS visitor_name, v.nic AS visitor_nic, v.phone AS visitor_phone,
                   h.name AS host_name
            FROM visit_requests vr
            JOIN visitors v ON vr.visitor_id = v.visitor_id
            JOIN hosts h ON vr.host_id = h.host_id
            WHERE vr.qr_token = ?
        ");
        $stmt->execute([$token]);
        $visit = $stmt->fetch();
    } catch (PDOException $e) {
        $error_message = 'Could not verify visitor pass right now.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Visitor Pass Verification - VimoS</title>
    <style>
        body {
            font-family: sans-serif;
            background-color: #f4f6f9;
            margin: 0;
            padding: 20px;
        }

        .pass-card {
            max-width: 480px;
            margin: 30px auto;
            background: #fff;
            border-radius: 10px;
            padding: 26px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.12);
        }

        h1 {
            margin-top: 0;
            font-size: 1.4rem;
            color: #222;
            text-align: center;
        }

        .status-box {
            text-align: center;
            padding: 12px;
            border-radius: 6px;
            font-weight: bold;
            font-size: 1rem;
            margin-bottom: 18px;
        }

        .status-approved {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }

        .status-checked_in {
            background: #cce5ff;
            color: #004085;
            border: 1px solid #b8daff;
        }

        .status-checked_out {
            background: #e2e3e5;
            color: #383d41;
            border: 1px solid #d6d8db;
        }

        .status-invalid {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }

        .banner-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
            padding: 10px 14px;
            border-radius: 6px;
            margin-bottom: 16px;
            text-align: center;
            font-weight: bold;
        }

        .details-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }

        .details-table th,
        .details-table td {
            padding: 9px 6px;
            border-bottom: 1px solid #eee;
            text-align: left;
            font-size: 0.95rem;
        }

        .details-table th {
            color: #666;
            width: 40%;
            font-weight: 600;
        }

        .btn {
            width: 100%;
            border: none;
            padding: 13px;
            font-size: 1.05rem;
            font-weight: bold;
            border-radius: 6px;
            cursor: pointer;
            color: #fff;
        }

        .btn-checkin {
            background: #28a745;
        }

        .btn-checkin:hover {
            background: #218838;
        }

        .btn-checkout {
            background: #0066cc;
        }

        .btn-checkout:hover {
            background: #0052a3;
        }

        .closed-note {
            text-align: center;
            color: #555;
            font-size: 0.92rem;
            background: #f8f9fa;
            padding: 12px;
            border-radius: 6px;
        }

        .back-link-wrap {
            margin-top: 18px;
            text-align: center;
        }

        .btn-back {
            display: inline-block;
            width: 100%;
            box-sizing: border-box;
            padding: 11px;
            background: #e2e6ea;
            color: #333;
            text-decoration: none;
            border-radius: 6px;
            font-size: 0.95rem;
            font-weight: 600;
        }

        .btn-back:hover {
            background: #d3d8de;
        }
    </style>
    <link rel="stylesheet" href="css/style.css">
</head>

<body>

    <div class="pass-card">
        <h1>🛡️ VimoS Gate Verification</h1>

        <?php if ($action_banner): ?>
            <div class="banner-success">✅
                <?= htmlspecialchars($action_banner) ?>
            </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
            <div class="status-box status-invalid">
                <?= htmlspecialchars($error_message) ?>
            </div>
        <?php endif; ?>

        <?php if (!$visit || in_array($visit['status'], ['pending', 'rejected'], true)): ?>
            <div class="status-box status-invalid">
                ❌ Invalid or Unapproved Visitor Pass
            </div>
            <p style="text-align: center; color: #555; font-size: 0.92rem;">
                This QR code does not match an approved visit request. Please contact reception.
            </p>
        <?php else: ?>

            <!-- Current Status Badge -->
            <?php if ($visit['status'] === 'approved'): ?>
                <div class="status-box status-approved">🟢 APPROVED — Ready for Check-In</div>
            <?php elseif ($visit['status'] === 'checked_in'): ?>
                <div class="status-box status-checked_in">🔵 ON PREMISES — Currently Checked In</div>
            <?php elseif ($visit['status'] === 'checked_out'): ?>
                <div class="status-box status-checked_out">✔️ VISIT COMPLETED — Checked Out</div>
            <?php endif; ?>

            <!-- Visitor & Host Details for Visual NIC Check -->
            <table class="details-table">
                <tr>
                    <th>Visitor Name</th>
                    <td><strong>
                            <?= htmlspecialchars($visit['visitor_name']) ?>
                        </strong></td>
                </tr>
                <tr>
                    <th>NIC Number</th>
                    <td><strong>
                            <?= htmlspecialchars($visit['visitor_nic']) ?>
                        </strong></td>
                </tr>
                <tr>
                    <th>Host to Visit</th>
                    <td>
                        <?= htmlspecialchars($visit['host_name']) ?>
                    </td>
                </tr>
                <tr>
                    <th>Purpose</th>
                    <td>
                        <?= htmlspecialchars($visit['purpose']) ?>
                    </td>
                </tr>
                <tr>
                    <th>Expected Visit</th>
                    <td>
                        <?= htmlspecialchars($visit['expected_visit_at']) ?>
                    </td>
                </tr>
                <?php if ($visit['checked_in_at']): ?>
                    <tr>
                        <th>Checked In At</th>
                        <td>
                            <?= htmlspecialchars($visit['checked_in_at']) ?>
                        </td>
                    </tr>
                <?php endif; ?>
                <?php if ($visit['checked_out_at']): ?>
                    <tr>
                        <th>Checked Out At</th>
                        <td>
                            <?= htmlspecialchars($visit['checked_out_at']) ?>
                        </td>
                    </tr>
                <?php endif; ?>
                <div class="back-link-wrap">
                    <a href="request.php" class="btn-back">← Make a New Visit Request</a>
                </div>
            </table>

            <!-- Action Button based on Current State Machine Status -->
            <?php if ($visit['status'] === 'approved'): ?>
                <form action="scan.php" method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="scan_action" value="checkin">
                    <button type="submit" class="btn btn-checkin">✅ Confirm Check-In</button>
                </form>
            <?php elseif ($visit['status'] === 'checked_in'): ?>
                <form action="scan.php" method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
                    <input type="hidden" name="scan_action" value="checkout">
                    <button type="submit" class="btn btn-checkout">🚪 Confirm Check-Out</button>
                </form>
            <?php else: ?>
                <div class="closed-note">
                    This visitor pass has already been used for both check-in and check-out and cannot be reused.
                </div>
            <?php endif; ?>

        <?php endif; ?>
    </div>

</body>

</html>