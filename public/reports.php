<?php
// public/reports.php
// Generates date-range visitor reports with status/purpose summaries, Print/PDF, and CSV export

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

// Both Hosts and Admin can access reports (with role-based data scoping below)
require_login();

$is_admin = is_admin();
$session_host_id = (int) $_SESSION['host_id'];

// 1. Read & validate date range (defaults to current calendar month)
$from_date = trim($_GET['from_date'] ?? date('Y-m-01'));
$to_date = trim($_GET['to_date'] ?? date('Y-m-t'));
$status_filter = trim($_GET['status'] ?? '');
$host_filter = $is_admin ? (int) ($_GET['host_id'] ?? 0) : $session_host_id;

$error_message = '';

// Validate YYYY-MM-DD format cleanly
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from_date) || !strtotime($from_date)) {
    $from_date = date('Y-m-01');
    $error_message = 'Invalid From Date supplied; defaulted to start of month.';
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to_date) || !strtotime($to_date)) {
    $to_date = date('Y-m-t');
    $error_message = 'Invalid To Date supplied; defaulted to end of month.';
}
if ($from_date > $to_date) {
    $error_message = 'From Date cannot be later than To Date. Please adjust the range.';
}

// Whitelist allowed status filter values
$allowed_statuses = ['pending', 'approved', 'rejected', 'checked_in', 'checked_out'];
if (!in_array($status_filter, $allowed_statuses, true)) {
    $status_filter = '';
}

// Load regular hosts list for Admin's Host filter dropdown
$host_list = [];
if ($is_admin) {
    $host_list = $pdo->query("SELECT host_id, name FROM hosts WHERE role = 'host' ORDER BY name ASC")->fetchAll();
}

// 2. Build parameterized WHERE clauses covering the chosen time period (inclusive 00:00:00 to 23:59:59)
$rows = [];
$status_counts = [];
$purpose_counts = [];
$total_visits = 0;

if ($from_date <= $to_date) {
    $base_where_sql = " WHERE vr.expected_visit_at >= ? AND vr.expected_visit_at <= ? ";
    $base_params = [$from_date . ' 00:00:00', $to_date . ' 23:59:59'];

    // Role-based scoping: regular hosts are strictly locked to their own host_id (stops IDOR)
    if (!$is_admin) {
        $base_where_sql .= " AND vr.host_id = ? ";
        $base_params[] = $session_host_id;
    } elseif ($host_filter > 0) {
        $base_where_sql .= " AND vr.host_id = ? ";
        $base_params[] = $host_filter;
    }

    $where_sql = $base_where_sql;
    $params = $base_params;

    if ($status_filter !== '') {
        $where_sql .= " AND vr.status = ? ";
        $params[] = $status_filter;
    }

    // Fetch matching visit records for the report table & CSV
    $detailStmt = $pdo->prepare("
        SELECT vr.request_id, v.name AS visitor_name, v.nic, v.phone, v.email,
               h.name AS host_name, vr.purpose, vr.expected_visit_at,
               vr.status, vr.checked_in_at, vr.checked_out_at
        FROM visit_requests vr
        JOIN visitors v ON v.visitor_id = vr.visitor_id
        JOIN hosts h ON h.host_id = vr.host_id
        {$where_sql}
        ORDER BY vr.expected_visit_at ASC
    ");
    $detailStmt->execute($params);
    $rows = $detailStmt->fetchAll();

    // Summary 1: Counts grouped by status across the full period/host selection (cards stay clickable)
    $statusStmt = $pdo->prepare("
        SELECT vr.status, COUNT(*) AS total
        FROM visit_requests vr
        {$base_where_sql}
        GROUP BY vr.status
    ");
    $statusStmt->execute($base_params);
    $status_counts = array_column($statusStmt->fetchAll(), 'total', 'status');
    $total_visits = (int) array_sum($status_counts);

    // Summary 2: Counts grouped by predefined visit reason / purpose
    $purposeStmt = $pdo->prepare("
        SELECT vr.purpose, COUNT(*) AS total
        FROM visit_requests vr
        {$where_sql}
        GROUP BY vr.purpose
        ORDER BY total DESC, vr.purpose ASC
    ");
    $purposeStmt->execute($params);
    $purpose_counts = $purposeStmt->fetchAll();
}

// 3. Handle CSV Export BEFORE outputting any HTML (prevents HTML corrupting the .csv file)
if (($_GET['export'] ?? '') === 'csv' && $from_date <= $to_date) {
    $filename = "vimos_report_{$from_date}_to_{$to_date}.csv";

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    // Write CSV column headers
    fputcsv($out, [
        'Request ID',
        'Visitor Name',
        'NIC',
        'Phone',
        'Email',
        'Host',
        'Purpose',
        'Expected Visit',
        'Status',
        'Checked In At',
        'Checked Out At',
    ]);

    foreach ($rows as $r) {
        fputcsv($out, [
            $r['request_id'],
            $r['visitor_name'],
            $r['nic'],
            $r['phone'] ?? '',
            $r['email'],
            $r['host_name'],
            $r['purpose'],
            $r['expected_visit_at'],
            $r['status'],
            $r['checked_in_at'] ?? '',
            $r['checked_out_at'] ?? '',
        ]);
    }

    fclose($out);
    exit;
}

// Helper function to build clean CSV & card filter URLs keeping current period/host filters
$csv_query = http_build_query([
    'from_date' => $from_date,
    'to_date' => $to_date,
    'status' => $status_filter,
    'host_id' => $is_admin ? $host_filter : '',
    'export' => 'csv',
]);

$build_card_url = static function (string $target_status) use ($from_date, $to_date, $is_admin, $host_filter): string {
    $query = [
        'from_date' => $from_date,
        'to_date' => $to_date,
        'status' => $target_status,
    ];
    if ($is_admin && $host_filter > 0) {
        $query['host_id'] = $host_filter;
    }
    return 'reports.php?' . http_build_query($query);
};

$summary_cards = [
    ['status' => '',            'count' => $total_visits,                                'label' => 'Total Visits'],
    ['status' => 'checked_out', 'count' => (int) ($status_counts['checked_out'] ?? 0),   'label' => 'Completed (Checked Out)'],
    ['status' => 'checked_in',  'count' => (int) ($status_counts['checked_in'] ?? 0),    'label' => 'Currently Checked In'],
    ['status' => 'approved',    'count' => (int) ($status_counts['approved'] ?? 0),      'label' => 'Approved'],
    ['status' => 'pending',     'count' => (int) ($status_counts['pending'] ?? 0),       'label' => 'Pending'],
    ['status' => 'rejected',    'count' => (int) ($status_counts['rejected'] ?? 0),      'label' => 'Rejected'],
];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Visit Reports - VimoS</title>
    <style>
        body {
            font-family: sans-serif;
            background-color: #f4f6f9;
            margin: 0;
            color: #333;
        }

        .container {
            max-width: 1150px;
            margin: 24px auto;
            padding: 0 20px;
        }

        .card {
            background: #fff;
            padding: 24px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12);
            margin-bottom: 24px;
        }

        .card h2 {
            margin-top: 0;
            font-size: 1.15rem;
        }

        .alert-error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
            padding: 10px 14px;
            border-radius: 4px;
            margin-bottom: 16px;
            font-size: 0.92rem;
        }

        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
            gap: 12px;
            align-items: end;
        }

        .form-group label {
            display: block;
            margin-bottom: 5px;
            font-weight: 600;
            font-size: 0.85rem;
            color: #444;
        }

        .form-group input,
        .form-group select {
            width: 100%;
            padding: 8px 10px;
            border: 1px solid #ccc;
            border-radius: 4px;
            box-sizing: border-box;
            font-size: 0.9rem;
            background: #fff;
        }

        .btn {
            padding: 9px 14px;
            border-radius: 4px;
            border: none;
            cursor: pointer;
            font-weight: bold;
            font-size: 0.9rem;
            text-decoration: none;
            display: inline-block;
            text-align: center;
        }

        .btn-primary {
            background: #0066cc;
            color: #fff;
        }

        .btn-primary:hover {
            background: #0052a3;
        }

        .btn-success {
            background: #28a745;
            color: #fff;
        }

        .btn-success:hover {
            background: #218838;
        }

        .btn-dark {
            background: #343a40;
            color: #fff;
        }

        .btn-dark:hover {
            background: #23272b;
        }

        .export-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 16px;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
            gap: 12px;
            margin-bottom: 20px;
        }

        .stat {
            display: block;
            text-decoration: none;
            background: #f8f9fa;
            padding: 14px;
            border-radius: 6px;
            border-left: 4px solid #0066cc;
            transition: transform 0.15s ease, box-shadow 0.15s ease, background-color 0.15s ease;
            cursor: pointer;
        }

        .stat:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0, 102, 204, 0.18);
        }

        .stat.active {
            background: #eef6ff;
            border: 2px solid #0066cc;
            border-left: 6px solid #0066cc;
        }

        .stat .num {
            font-size: 1.5rem;
            font-weight: bold;
            color: #0066cc;
        }

        .stat .label {
            font-size: 0.82rem;
            color: #666;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.88rem;
        }

        th,
        td {
            text-align: left;
            padding: 9px 10px;
            border-bottom: 1px solid #eee;
        }

        th {
            background: #f4f6f9;
            color: #444;
        }

        .badge {
            padding: 3px 8px;
            border-radius: 12px;
            font-size: 0.75rem;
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

        .print-only-header {
            display: none;
        }

        @media print {
            body {
                background: #fff;
            }

            .no-print {
                display: none !important;
            }

            .print-only-header {
                display: block;
                margin-bottom: 14px;
            }

            .card {
                box-shadow: none;
                padding: 0;
                border: none;
            }
        }
    </style>
    <link rel="stylesheet" href="css/style.css">
</head>

<body>

    <?php require_once __DIR__ . '/../includes/nav.php'; ?>

    <main class="container">

        <!-- Printable Report Title (visible only when printing / saving PDF) -->
        <div class="print-only-header">
            <h1 style="margin: 0;">VimoS Visitor Activity Report</h1>
            <p style="margin: 4px 0 0; color: #555;">
                Period: <?= htmlspecialchars($from_date) ?> to <?= htmlspecialchars($to_date) ?> |
                Generated by: <?= htmlspecialchars($_SESSION['host_name']) ?> (<?= $is_admin ? 'Admin' : 'Host' ?>)
            </p>
        </div>

        <?php if ($error_message): ?>
            <div class="alert-error no-print"><?= htmlspecialchars($error_message) ?></div>
        <?php endif; ?>

        <!-- Filter Controls Card (hidden on Print/PDF) -->
        <section class="card no-print">
            <h2>📊 Generate Visitor Report</h2>

            <form action="reports.php" method="GET" class="filter-grid">
                <div class="form-group">
                    <label for="from_date">From Date *</label>
                    <input type="date" id="from_date" name="from_date" required
                        value="<?= htmlspecialchars($from_date) ?>">
                </div>

                <div class="form-group">
                    <label for="to_date">To Date *</label>
                    <input type="date" id="to_date" name="to_date" required value="<?= htmlspecialchars($to_date) ?>">
                </div>

                <div class="form-group">
                    <label for="status">Status</label>
                    <select id="status" name="status" onchange="this.form.submit()">
                        <option value="">All Statuses</option>
                        <?php foreach ($allowed_statuses as $st): ?>
                            <option value="<?= $st ?>" <?= $status_filter === $st ? 'selected' : '' ?>>
                                <?= ucfirst(str_replace('_', ' ', $st)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php if ($is_admin): ?>
                    <div class="form-group">
                        <label for="host_id">Host (Admin Filter)</label>
                        <select id="host_id" name="host_id" onchange="this.form.submit()">
                            <option value="0">All Hosts</option>
                            <?php foreach ($host_list as $hl): ?>
                                <option value="<?= (int) $hl['host_id'] ?>" <?= $host_filter === (int) $hl['host_id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($hl['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>

                <div>
                    <button type="submit" class="btn btn-primary" style="width: 100%;">Generate Report</button>
                </div>
            </form>
        </section>

        <!-- Report Summary + Export Buttons + Breakdown -->
        <section class="card">
            <div class="export-bar">
                <h2 style="margin: 0;">
                    Report Summary (<?= htmlspecialchars($from_date) ?> to <?= htmlspecialchars($to_date) ?>)
                </h2>
                <div class="no-print" style="display: flex; gap: 8px; flex-wrap: wrap;">
                    <button type="button" onclick="window.print()" class="btn btn-dark">🖨️ Print / Save PDF</button>
                    <a href="reports.php?<?= htmlspecialchars($csv_query) ?>" class="btn btn-success">⬇️ Download
                        CSV</a>
                </div>
            </div>

            <div class="stats">
                <?php foreach ($summary_cards as $card): ?>
                    <a href="<?= htmlspecialchars($build_card_url($card['status'])) ?>"
                        class="stat <?= $status_filter === $card['status'] ? 'active' : '' ?>">
                        <div class="num"><?= $card['count'] ?></div>
                        <div class="label"><?= htmlspecialchars($card['label']) ?></div>
                    </a>
                <?php endforeach; ?>
            </div>

            <?php if (!empty($purpose_counts)): ?>
                <h3 style="font-size: 1rem; margin-bottom: 10px;">Visits by Purpose</h3>
                <table style="margin-bottom: 24px; max-width: 520px;">
                    <tr>
                        <th>Purpose / Reason</th>
                        <th>Count</th>
                    </tr>
                    <?php foreach ($purpose_counts as $pc): ?>
                        <tr>
                            <td><?= htmlspecialchars($pc['purpose']) ?></td>
                            <td><strong><?= (int) $pc['total'] ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>

            <?php $status_heading = $status_filter !== '' ? ' — ' . ucfirst(str_replace('_', ' ', $status_filter)) : ''; ?>
            <h3 id="records-grid" style="font-size: 1rem; margin-bottom: 10px;">Detailed Visit Records<?= htmlspecialchars($status_heading) ?> (<?= count($rows) ?>)</h3>

            <?php if (empty($rows)): ?>
                <p style="color: #888; font-style: italic;">No visit records found for the selected time period.</p>
            <?php else: ?>
                <table>
                    <tr>
                        <th>ID</th>
                        <th>Visitor</th>
                        <th>NIC</th>
                        <?php if ($is_admin): ?>
                            <th>Host</th>
                        <?php endif; ?>
                        <th>Purpose</th>
                        <th>Expected Visit</th>
                        <th>Checked In</th>
                        <th>Checked Out</th>
                        <th>Status</th>
                    </tr>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td>#<?= (int) $r['request_id'] ?></td>
                            <td><?= htmlspecialchars($r['visitor_name']) ?></td>
                            <td><?= htmlspecialchars($r['nic']) ?></td>
                            <?php if ($is_admin): ?>
                                <td><?= htmlspecialchars($r['host_name']) ?></td>
                            <?php endif; ?>
                            <td><?= htmlspecialchars($r['purpose']) ?></td>
                            <td><?= htmlspecialchars($r['expected_visit_at']) ?></td>
                            <td><?= htmlspecialchars($r['checked_in_at'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($r['checked_out_at'] ?? '—') ?></td>
                            <td>
                                <span class="badge badge-<?= htmlspecialchars($r['status']) ?>">
                                    <?= htmlspecialchars($r['status']) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </section>

    </main>

</body>

</html>