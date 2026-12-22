<?php
// public/visit_requests.php
// Displays all visit requests & searchable audit-trail history for the logged-in host

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

// 1. Both regular hosts and Admin can view this page (role-based scoping below)
require_login();

$is_admin = is_admin();
$host_id = (int) $_SESSION['host_id'];

// 2. Read optional search keyword (?q=...), status filter (?status=...), and (Admin-only) host filter (?host_id=...)
$search = trim($_GET['q'] ?? '');
$status_filter = trim($_GET['status'] ?? '');
$host_filter = $is_admin ? (int) ($_GET['host_id'] ?? 0) : 0;

// Fetch regular hosts for the Admin host-filter dropdown
$hosts_list = [];
if ($is_admin) {
    $hosts_list = $pdo->query("SELECT host_id, name FROM hosts WHERE role = 'host' ORDER BY name ASC")->fetchAll();
}

// Whitelist allowed statuses so tampered ?status= values in the URL are safely ignored
$allowed_statuses = ['pending', 'approved', 'rejected', 'checked_in', 'checked_out'];
if (!in_array($status_filter, $allowed_statuses, true)) {
    $status_filter = '';
}

// 3. Build a single parameterized query (Admin sees all hosts; regular host sees ONLY their own)
$sql = "
    SELECT vr.request_id, v.name, v.nic, v.email, h.name AS host_name, vr.purpose,
           vr.expected_visit_at, vr.status, vr.checked_in_at, vr.checked_out_at
    FROM visit_requests vr
    JOIN visitors v ON v.visitor_id = vr.visitor_id
    JOIN hosts h ON h.host_id = vr.host_id
";
$params = [];

if ($is_admin) {
    $sql .= " WHERE 1=1";
    if ($host_filter > 0) {
        $sql .= " AND vr.host_id = ?";
        $params[] = $host_filter;
    }
} else {
    $sql .= " WHERE vr.host_id = ?";
    $params[] = $host_id;
}

if ($status_filter !== '') {
    $sql .= " AND vr.status = ?";
    $params[] = $status_filter;
}

if ($search !== '') {
    $like = '%' . $search . '%';
    if ($is_admin) {
        $sql .= " AND (v.name LIKE ? OR v.nic LIKE ? OR vr.purpose LIKE ? OR h.name LIKE ?)";
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    } else {
        $sql .= " AND (v.name LIKE ? OR v.nic LIKE ? OR vr.purpose LIKE ?)";
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
}

$sql .= " ORDER BY vr.requested_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$requests = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Visit Requests &amp; History - VimoS</title>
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

        .card {
            background: #fff;
            padding: 24px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12);
        }

        .card h2 {
            margin-top: 0;
            font-size: 1.15rem;
        }

        .search-bar {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        .search-bar input {
            flex: 1;
            min-width: 220px;
            padding: 8px 10px;
            border: 1px solid #ccc;
            border-radius: 4px;
            font-size: 0.9rem;
        }

        .search-bar select {
            padding: 8px 10px;
            border: 1px solid #ccc;
            border-radius: 4px;
            font-size: 0.9rem;
            background: #fff;
        }

        .search-bar button,
        .search-bar a {
            padding: 8px 14px;
            border-radius: 4px;
            font-size: 0.9rem;
            text-decoration: none;
            cursor: pointer;
            border: none;
        }

        .btn-search {
            background: #0066cc;
            color: #fff;
            font-weight: bold;
        }

        .btn-clear {
            background: #e2e6ea;
            color: #333;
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

        .badge {
            padding: 3px 8px;
            border-radius: 12px;
            font-size: 0.78rem;
            font-weight: bold;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .badge-pending {
            background: #fff3cd;
            color: #856404;
        }

        .badge-approved {
            background: #d4edda;
            color: #155724;
        }

        .badge-rejected {
            background: #f8d7da;
            color: #721c24;
        }

        .badge-checked_in {
            background: #cce5ff;
            color: #004085;
        }

        .badge-checked_out {
            background: #e2e3e5;
            color: #383d41;
        }

        .btn-approve,
        .btn-reject,
        .btn-delete {
            border: none;
            color: #fff;
            padding: 5px 10px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 0.82rem;
        }

        .btn-approve {
            background: #28a745;
        }

        .btn-reject {
            background: #dc3545;
        }

        .btn-delete {
            background: #6c757d;
        }

        .locked {
            color: #888;
            font-size: 0.82rem;
            font-style: italic;
        }

        .empty {
            color: #888;
            font-style: italic;
        }
    </style>
    <link rel="stylesheet" href="css/style.css">
</head>

<body>

    <?php require_once __DIR__ . '/../includes/nav.php'; ?>

    <main class="container">
        <section class="card">
            <h2>
                <?php if ($is_admin): ?>
                    All Organization Visit Requests &amp; History (<?= count($requests) ?>)
                <?php else: ?>
                    Visit Requests &amp; History for <?= htmlspecialchars($_SESSION['host_name']) ?> (<?= count($requests) ?>)
                <?php endif; ?>
            </h2>

            <?php if (($_GET['error'] ?? '') === 'expired'): ?>
                <div
                    style="background:#f8d7da; color:#721c24; border:1px solid #f5c6cb; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                    Cannot approve a visit request whose expected date/time has already passed. You may reject or delete it.
                </div>
            <?php elseif (($_GET['error'] ?? '') === 'csrf'): ?>
                <div
                    style="background:#f8d7da; color:#721c24; border:1px solid #f5c6cb; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                    Security token validation failed. Please refresh and try again.
                </div>
            <?php endif; ?>

            <?php if (($_GET['msg'] ?? '') === 'approved_ok'): ?>
                <div
                    style="background:#d4edda; color:#155724; border:1px solid #c3e6cb; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                    Visit request approved and QR pass emailed to the visitor.
                </div>
            <?php elseif (($_GET['msg'] ?? '') === 'approved_mail_fail'): ?>
                <div
                    style="background:#fff3cd; color:#856404; border:1px solid #ffeeba; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                    Visit request approved, but the QR email could not be sent (check SMTP/internet connection).
                </div>
            <?php elseif (($_GET['msg'] ?? '') === 'rejected_ok'): ?>
                <div
                    style="background:#d4edda; color:#155724; border:1px solid #c3e6cb; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                    Visit request rejected and visitor notified by email.
                </div>
            <?php elseif (($_GET['msg'] ?? '') === 'rejected_mail_fail'): ?>
                <div
                    style="background:#fff3cd; color:#856404; border:1px solid #ffeeba; padding:10px 14px; border-radius:4px; margin-bottom:16px; font-size:0.92rem;">
                    Visit request rejected, but the notification email could not be sent.
                </div>
            <?php endif; ?>

            <!-- Search + Status (+ Admin Host) Filter form uses GET so filters stay in the URL -->
            <form action="visit_requests.php" method="GET" class="search-bar">
                <input type="text" name="q" placeholder="<?= $is_admin ? 'Search by visitor, host, NIC, or purpose...' : 'Search by visitor name, NIC, or purpose...' ?>"
                    value="<?= htmlspecialchars($search) ?>">

                <select name="status">
                    <option value="">All Statuses</option>
                    <option value="pending" <?= $status_filter === 'pending' ? 'selected' : '' ?>>Pending</option>
                    <option value="approved" <?= $status_filter === 'approved' ? 'selected' : '' ?>>Approved</option>
                    <option value="checked_in" <?= $status_filter === 'checked_in' ? 'selected' : '' ?>>Checked In (On
                        Premises)</option>
                    <option value="checked_out" <?= $status_filter === 'checked_out' ? 'selected' : '' ?>>Checked Out
                        (History)</option>
                    <option value="rejected" <?= $status_filter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                </select>

                <?php if ($is_admin): ?>
                    <select name="host_id">
                        <option value="0">All Hosts</option>
                        <?php foreach ($hosts_list as $h): ?>
                            <option value="<?= (int) $h['host_id'] ?>" <?= $host_filter === (int) $h['host_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($h['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>

                <button type="submit" class="btn-search">Filter</button>
                <?php if ($search !== '' || $status_filter !== '' || $host_filter > 0): ?>
                    <a href="visit_requests.php" class="btn-clear">Clear</a>
                <?php endif; ?>
            </form>

            <?php if (empty($requests)): ?>
                <p class="empty">No matching visit requests found.</p>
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
                        <th>Checked In</th>
                        <th>Checked Out</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                    <?php foreach ($requests as $r): ?>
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
                            <td>
                                <?= htmlspecialchars($r['checked_in_at'] ?? '—') ?>
                            </td>
                            <td>
                                <?= htmlspecialchars($r['checked_out_at'] ?? '—') ?>
                            </td>
                            <td>
                                <span class="badge badge-<?= htmlspecialchars($r['status']) ?>">
                                    <?= htmlspecialchars($r['status']) ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($is_admin): ?>
                                    <span class="locked">
                                        <?= ($r['status'] === 'pending' || $r['status'] === 'rejected') ? 'Host review only' : 'Audit trail (locked)' ?>
                                    </span>
                                <?php else: ?>
                                    <?php if ($r['status'] === 'pending'): ?>
                                        <form action="update_status.php" method="POST" style="display:inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="request_id" value="<?= (int) $r['request_id'] ?>">
                                            <input type="hidden" name="from" value="requests">
                                            <button name="action" value="approve" class="btn-approve">Approve</button>
                                            <button name="action" value="reject" class="btn-reject"
                                                onclick="return confirm('Reject this request?')">Reject</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($r['status'] === 'pending' || $r['status'] === 'rejected'): ?>
                                        <form action="delete_request.php" method="POST" style="display:inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="request_id" value="<?= (int) $r['request_id'] ?>">
                                            <input type="hidden" name="from" value="requests">
                                            <button type="submit" class="btn-delete"
                                                onclick="return confirm('Permanently delete this request?')">Delete</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="locked">Audit trail (locked)</span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </section>
    </main>

</body>

</html>