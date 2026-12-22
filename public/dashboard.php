<?php
// public/dashboard.php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

// Both hosts and Admin may view this page (role-based scoping below)
require_login();

$is_admin = is_admin();
$host_id = (int) $_SESSION['host_id'];

// Read which summary card was clicked (?view=pending|approved|checked_in|checked_out)
$allowed_views = [
    'pending' => 'Pending Visit Requests',
    'approved' => 'Approved Visit Requests',
    'checked_in' => 'Currently Checked-In Requests',
    'checked_out' => 'Checked-Out Visit History',
];
$view_status = $_GET['view'] ?? 'pending';
if (!array_key_exists($view_status, $allowed_views)) {
    $view_status = 'pending';
}

if ($is_admin) {
    // Admin sees organization-wide summary cards and requests across all hosts
    $stmt = $pdo->prepare("
        SELECT vr.request_id, v.name, v.nic, v.email, h.name AS host_name, vr.purpose,
               vr.expected_visit_at, vr.checked_in_at, vr.checked_out_at, vr.status
        FROM visit_requests vr
        JOIN visitors v ON v.visitor_id = vr.visitor_id
        JOIN hosts h ON h.host_id = vr.host_id
        WHERE vr.status = ?
        ORDER BY vr.expected_visit_at DESC
    ");
    $stmt->execute([$view_status]);
    $panel_requests = $stmt->fetchAll();

    $checkedInStmt = $pdo->query("
        SELECT vr.request_id, v.name, v.nic, v.phone, h.name AS host_name, vr.purpose, vr.checked_in_at
        FROM visit_requests vr
        JOIN visitors v ON v.visitor_id = vr.visitor_id
        JOIN hosts h ON h.host_id = vr.host_id
        WHERE vr.status = 'checked_in'
        ORDER BY vr.checked_in_at DESC
    ");
    $checked_in_visitors = $checkedInStmt->fetchAll();

    $counts = array_column(
        $pdo->query("SELECT status, COUNT(*) AS total FROM visit_requests GROUP BY status")->fetchAll(),
        'total',
        'status'
    );
} else {
    // Fetch ONLY this host's requests matching the clicked summary card
    $stmt = $pdo->prepare("
        SELECT vr.request_id, v.name, v.nic, v.email, vr.purpose,
               vr.expected_visit_at, vr.checked_in_at, vr.checked_out_at, vr.status
        FROM visit_requests vr
        JOIN visitors v ON v.visitor_id = vr.visitor_id
        WHERE vr.host_id = ? AND vr.status = ?
        ORDER BY vr.expected_visit_at DESC
    ");
    $stmt->execute([$host_id, $view_status]);
    $panel_requests = $stmt->fetchAll();

    // Fetch ONLY visitors who are physically on premises right now for this host
    $checkedInStmt = $pdo->prepare("
        SELECT vr.request_id, v.name, v.nic, v.phone, vr.purpose, vr.checked_in_at
        FROM visit_requests vr
        JOIN visitors v ON v.visitor_id = vr.visitor_id
        WHERE vr.host_id = ? AND vr.status = 'checked_in'
        ORDER BY vr.checked_in_at DESC
    ");
    $checkedInStmt->execute([$host_id]);
    $checked_in_visitors = $checkedInStmt->fetchAll();

    // Count this host's requests per status for the summary cards
    $stmt = $pdo->prepare("SELECT status, COUNT(*) AS total FROM visit_requests WHERE host_id = ? GROUP BY status");
    $stmt->execute([$host_id]);
    $counts = array_column($stmt->fetchAll(), 'total', 'status'); // e.g. ['pending' => 2, 'approved' => 1]
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Host Dashboard - VimoS</title>
    <style>
        body {
            font-family: sans-serif;
            background-color: #f4f6f9;
            margin: 0;
            color: #333;
        }

        .container {
            max-width: 1100px;
            margin: 24px auto;
            padding: 0 20px;
        }

        .welcome {
            font-size: 1.1rem;
            margin-bottom: 20px;
        }

        /* Clickable summary cards */
        .stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }

        .stat {
            display: block;
            text-decoration: none;
            background: #fff;
            padding: 18px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12);
            border-left: 4px solid #0066cc;
            transition: transform 0.15s ease, box-shadow 0.15s ease, background-color 0.15s ease;
            cursor: pointer;
        }

        .stat:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0, 102, 204, 0.2);
        }

        /* Highlight the currently selected summary card */
        .stat.active {
            background: #eef6ff;
            border: 2px solid #0066cc;
            border-left: 6px solid #0066cc;
        }

        .stat .num {
            font-size: 1.8rem;
            font-weight: bold;
            color: #0066cc;
        }

        .stat .label {
            font-size: 0.85rem;
            color: #666;
        }

        /* Main card */
        .card {
            background: #fff;
            padding: 24px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12);
            margin-bottom: 24px;
        }

        .card h2 {
            margin-top: 0;
            font-size: 1.1rem;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.9rem;
        }

        th,
        td {
            text-align: left;
            padding: 10px;
            border-bottom: 1px solid #eee;
        }

        th {
            background: #f4f6f9;
            color: #444;
        }

        tr:hover td {
            background: #fafbfd;
        }

        .empty {
            color: #888;
            font-style: italic;
        }

        .btn-approve,
        .btn-reject {
            border: none;
            color: #fff;
            padding: 6px 12px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 0.85rem;
        }

        .btn-approve {
            background: #28a745;
        }

        .btn-reject {
            background: #dc3545;
        }

        .btn-delete {
            border: none;
            background: #6c757d;
            color: #fff;
            padding: 6px 12px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 0.85rem;
        }

        .locked {
            color: #888;
            font-size: 0.82rem;
            font-style: italic;
        }
    </style>
    <link rel="stylesheet" href="css/style.css">
</head>

<body>

    <?php require_once __DIR__ . '/../includes/nav.php'; ?>

    <main class="container">
        <p class="welcome">Welcome, <strong>
                <?= htmlspecialchars($_SESSION['host_name']) ?>
            </strong></p>

        <?php if (($_GET['error'] ?? '') === 'expired'): ?>
            <div style="background:#f8d7da; color:#721c24; border:1px solid #f5c6cb; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                Cannot approve a visit request whose expected date/time has already passed. You may reject or delete it.
            </div>
        <?php elseif (($_GET['error'] ?? '') === 'csrf'): ?>
            <div style="background:#f8d7da; color:#721c24; border:1px solid #f5c6cb; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                Security token validation failed. Please refresh and try again.
            </div>
        <?php endif; ?>

        <?php if (($_GET['msg'] ?? '') === 'approved_ok'): ?>
            <div style="background:#d4edda; color:#155724; border:1px solid #c3e6cb; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                Visit request approved and QR pass emailed to the visitor.
            </div>
        <?php elseif (($_GET['msg'] ?? '') === 'approved_mail_fail'): ?>
            <div style="background:#fff3cd; color:#856404; border:1px solid #ffeeba; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                Visit request approved, but the QR email could not be sent (check SMTP/internet connection).
            </div>
        <?php elseif (($_GET['msg'] ?? '') === 'rejected_ok'): ?>
            <div style="background:#d4edda; color:#155724; border:1px solid #c3e6cb; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                Visit request rejected and visitor notified by email.
            </div>
        <?php elseif (($_GET['msg'] ?? '') === 'rejected_mail_fail'): ?>
            <div style="background:#fff3cd; color:#856404; border:1px solid #ffeeba; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                Visit request rejected, but the notification email could not be sent.
            </div>
        <?php endif; ?>

        <!-- Clickable summary cards: clicking any card loads its records in the panel below -->
        <section class="stats">
            <a href="dashboard.php?view=pending" class="stat <?= $view_status === 'pending' ? 'active' : '' ?>">
                <div class="num">
                    <?= (int) ($counts['pending'] ?? 0) ?>
                </div>
                <div class="label">Pending</div>
            </a>
            <a href="dashboard.php?view=approved" class="stat <?= $view_status === 'approved' ? 'active' : '' ?>">
                <div class="num">
                    <?= (int) ($counts['approved'] ?? 0) ?>
                </div>
                <div class="label">Approved</div>
            </a>
            <a href="dashboard.php?view=checked_in" class="stat <?= $view_status === 'checked_in' ? 'active' : '' ?>">
                <div class="num">
                    <?= (int) ($counts['checked_in'] ?? 0) ?>
                </div>
                <div class="label">Checked In</div>
            </a>
            <a href="dashboard.php?view=checked_out" class="stat <?= $view_status === 'checked_out' ? 'active' : '' ?>">
                <div class="num">
                    <?= (int) ($counts['checked_out'] ?? 0) ?>
                </div>
                <div class="label">Checked Out</div>
            </a>
        </section>

        <!-- Dynamic bottom panel displaying records for the selected card -->
        <section class="card">
            <h2>
                <?= htmlspecialchars($allowed_views[$view_status]) ?> (
                <?= count($panel_requests) ?>)
            </h2>

            <?php if (empty($panel_requests)): ?>
                <p class="empty">No
                    <?= htmlspecialchars(str_replace('_', ' ', $view_status)) ?> records found.
                </p>
            <?php else: ?>
                <table>
                    <tr>
                        <th>Visitor</th>
                        <th>NIC</th>
                        <?php if ($is_admin): ?>
                            <th>Host</th>
                        <?php endif; ?>
                        <th>Purpose</th>
                        <th>Expected</th>
                        <?php if ($view_status === 'checked_in' || $view_status === 'checked_out'): ?>
                            <th>Checked In</th>
                        <?php endif; ?>
                        <?php if ($view_status === 'checked_out'): ?>
                            <th>Checked Out</th>
                        <?php endif; ?>
                        <th>Action</th>
                    </tr>
                    <?php foreach ($panel_requests as $r): ?>
                        <tr>
                            <td>
                                <?= htmlspecialchars($r['name']) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars($r['nic']) ?>
                            </td>
                            <?php if ($is_admin): ?>
                                <td>
                                    <?= htmlspecialchars($r['host_name']) ?>
                                </td>
                            <?php endif; ?>
                            <td>
                                <?= htmlspecialchars($r['purpose']) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars($r['expected_visit_at']) ?>
                            </td>
                            <?php if ($view_status === 'checked_in' || $view_status === 'checked_out'): ?>
                                <td>
                                    <?= htmlspecialchars($r['checked_in_at'] ?? '—') ?>
                                </td>
                            <?php endif; ?>
                            <?php if ($view_status === 'checked_out'): ?>
                                <td>
                                    <?= htmlspecialchars($r['checked_out_at'] ?? '—') ?>
                                </td>
                            <?php endif; ?>
                            <td>
                                <?php if ($view_status === 'pending' && !$is_admin): ?>
                                    <form action="update_status.php" method="POST" style="display:inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="request_id" value="<?= (int) $r['request_id'] ?>">
                                        <button name="action" value="approve" class="btn-approve">Approve</button>
                                        <button name="action" value="reject" class="btn-reject"
                                            onclick="return confirm('Reject this request?')">Reject</button>
                                    </form>
                                    <form action="delete_request.php" method="POST" style="display:inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="request_id" value="<?= (int) $r['request_id'] ?>">
                                        <button type="submit" class="btn-delete"
                                            onclick="return confirm('Permanently delete this request?')">Delete</button>
                                    </form>
                                <?php elseif ($view_status === 'pending' && $is_admin): ?>
                                    <span class="locked">Host review only</span>
                                <?php else: ?>
                                    <span class="locked">Audit trail (locked)</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </section>

        <section class="card">
            <h2>🔵 Currently Checked-In Visitors (
                <?= count($checked_in_visitors) ?>)
            </h2>

            <?php if (empty($checked_in_visitors)): ?>
                <p class="empty">No visitors are currently checked in.</p>
            <?php else: ?>
                <table>
                    <tr>
                        <th>Visitor</th>
                        <th>NIC</th>
                        <?php if ($is_admin): ?>
                            <th>Host</th>
                        <?php endif; ?>
                        <th>Phone</th>
                        <th>Purpose</th>
                        <th>Checked In At</th>
                    </tr>
                    <?php foreach ($checked_in_visitors as $ci): ?>
                        <tr>
                            <td><strong>
                                    <?= htmlspecialchars($ci['name']) ?>
                                </strong></td>
                            <td>
                                <?= htmlspecialchars($ci['nic']) ?>
                            </td>
                            <?php if ($is_admin): ?>
                                <td>
                                    <?= htmlspecialchars($ci['host_name']) ?>
                                </td>
                            <?php endif; ?>
                            <td>
                                <?= htmlspecialchars($ci['phone'] ?? '—') ?>
                            </td>
                            <td>
                                <?= htmlspecialchars($ci['purpose']) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars($ci['checked_in_at']) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </section>
    </main>

</body>

</html>