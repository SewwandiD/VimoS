<?php
// public/availability.php
// Lets a logged-in host manage their weekly available visiting hours

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

// 1. Only logged-in regular hosts manage availability (Admins don't receive visitors)
require_login();
if (is_admin()) {
    header('Location: dashboard.php');
    exit;
}

$host_id = (int) $_SESSION['host_id'];
$allowed_days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

$success_message = '';
$error_message = '';

// Show confirmation banner after Post-Redirect-Get
if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'added') {
        $success_message = 'Availability time slot added to your calendar.';
    } elseif ($_GET['msg'] === 'deleted') {
        $success_message = 'Availability time slot removed.';
    } elseif ($_GET['msg'] === 'blocked') {
        $success_message = 'Date marked as unavailable (holiday / leave).';
    } elseif ($_GET['msg'] === 'unblocked') {
        $success_message = 'Blocked date removed.';
    }
}

// 2. Handle POST actions (Add Slot or Delete Slot)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form_action = $_POST['form_action'] ?? '';

    if (!verify_csrf_token()) {
        $error_message = 'Invalid or expired security token. Please refresh the page and try again.';
    } elseif ($form_action === 'add_slot') {
        $day_of_week = trim($_POST['day_of_week'] ?? '');
        $start_time = trim($_POST['start_time'] ?? '');
        $end_time = trim($_POST['end_time'] ?? '');

        if (!in_array($day_of_week, $allowed_days, true)) {
            $error_message = 'Please select a valid day of the week.';
        } elseif (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $start_time) || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $end_time)) {
            $error_message = 'Please enter valid start and end times (HH:MM).';
        } elseif ($end_time <= $start_time) {
            $error_message = 'End time must be after start time.';
        } else {
            try {
                // Convert HH:MM to HH:MM:SS for MySQL TIME comparison
                $start_sql = $start_time . ':00';
                $end_sql = $end_time . ':00';

                // Check for overlapping slots on the same day for this host
                // Two time intervals overlap when: existing.start < new.end AND existing.end > new.start
                $overlapStmt = $pdo->prepare("
                    SELECT availability_id
                    FROM host_availability
                    WHERE host_id = ?
                      AND day_of_week = ?
                      AND start_time < ?
                      AND end_time > ?
                ");
                $overlapStmt->execute([$host_id, $day_of_week, $end_sql, $start_sql]);

                if ($overlapStmt->fetch()) {
                    $error_message = "This time slot overlaps an existing window on {$day_of_week}.";
                } else {
                    $insertStmt = $pdo->prepare("
                        INSERT INTO host_availability (host_id, day_of_week, start_time, end_time)
                        VALUES (?, ?, ?, ?)
                    ");
                    $insertStmt->execute([$host_id, $day_of_week, $start_sql, $end_sql]);

                    // Post-Redirect-Get prevents duplicate inserts on F5 refresh
                    header('Location: availability.php?msg=added');
                    exit;
                }
            } catch (PDOException $e) {
                $error_message = 'Could not save availability slot. Please try again.';
            }
        }

    } elseif ($form_action === 'delete_slot') {
        $availability_id = (int) ($_POST['availability_id'] ?? 0);

        if ($availability_id > 0) {
            try {
                // Enforce ownership (AND host_id = ?) so one host can NEVER delete another host's schedule
                $delStmt = $pdo->prepare("
                    DELETE FROM host_availability
                    WHERE availability_id = ? AND host_id = ?
                ");
                $delStmt->execute([$availability_id, $host_id]);

                header('Location: availability.php?msg=deleted');
                exit;
            } catch (PDOException $e) {
                $error_message = 'Could not remove availability slot.';
            }
        }

    } elseif ($form_action === 'add_block') {
        $blocked_date = trim($_POST['blocked_date'] ?? '');
        $block_reason = trim($_POST['reason'] ?? '');

        $date_parts = explode('-', $blocked_date);
        $valid_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $blocked_date) === 1
            && count($date_parts) === 3
            && checkdate((int) $date_parts[1], (int) $date_parts[2], (int) $date_parts[0]);

        if (!$valid_date) {
            $error_message = 'Please select a valid calendar date to block.';
        } elseif ($blocked_date < date('Y-m-d')) {
            $error_message = 'Blocked date cannot be in the past.';
        } elseif (strlen($block_reason) > 150) {
            $error_message = 'Reason must be 150 characters or fewer.';
        } else {
            try {
                $dupStmt = $pdo->prepare("SELECT block_id FROM host_blocked_dates WHERE host_id = ? AND blocked_date = ?");
                $dupStmt->execute([$host_id, $blocked_date]);

                if ($dupStmt->fetch()) {
                    $error_message = "You have already blocked {$blocked_date}.";
                } else {
                    $insBlock = $pdo->prepare("
                        INSERT INTO host_blocked_dates (host_id, blocked_date, reason)
                        VALUES (?, ?, ?)
                    ");
                    $insBlock->execute([$host_id, $blocked_date, $block_reason !== '' ? $block_reason : null]);

                    header('Location: availability.php?msg=blocked');
                    exit;
                }
            } catch (PDOException $e) {
                $error_message = 'Could not save blocked date. Please try again.';
            }
        }

    } elseif ($form_action === 'delete_block') {
        $block_id = (int) ($_POST['block_id'] ?? 0);

        if ($block_id > 0) {
            try {
                // Enforce ownership (AND host_id = ?) so one host can NEVER delete another host's blocked dates
                $delBlock = $pdo->prepare("
                    DELETE FROM host_blocked_dates
                    WHERE block_id = ? AND host_id = ?
                ");
                $delBlock->execute([$block_id, $host_id]);

                header('Location: availability.php?msg=unblocked');
                exit;
            } catch (PDOException $e) {
                $error_message = 'Could not remove blocked date.';
            }
        }
    }
}

// 3. Fetch this host's current weekly schedule (ENUM sorts Monday -> Sunday automatically)
$stmt = $pdo->prepare("
    SELECT availability_id, day_of_week, start_time, end_time
    FROM host_availability
    WHERE host_id = ?
    ORDER BY day_of_week ASC, start_time ASC
");
$stmt->execute([$host_id]);
$slots = $stmt->fetchAll();

// 4. Fetch this host's specific blocked dates / holidays
$blocked_dates = [];
try {
    $blockStmt = $pdo->prepare("
        SELECT block_id, blocked_date, reason
        FROM host_blocked_dates
        WHERE host_id = ?
        ORDER BY blocked_date ASC
    ");
    $blockStmt->execute([$host_id]);
    $blocked_dates = $blockStmt->fetchAll();
} catch (PDOException $e) {
    $blocked_dates = [];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Availability - VimoS</title>
    <style>
        body {
            font-family: sans-serif;
            background-color: #f4f6f9;
            margin: 0;
            color: #333;
        }

        .container {
            max-width: 960px;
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

        .alert-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
            padding: 10px 14px;
            border-radius: 4px;
            margin-bottom: 16px;
            font-size: 0.92rem;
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

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 14px;
            align-items: end;
        }

        .form-group label {
            display: block;
            margin-bottom: 5px;
            font-weight: 600;
            font-size: 0.88rem;
            color: #444;
        }

        .form-group select,
        .form-group input {
            width: 100%;
            padding: 8px 10px;
            border: 1px solid #ccc;
            border-radius: 4px;
            box-sizing: border-box;
            font-size: 0.92rem;
            background: #fff;
        }

        .btn-primary {
            background: #0066cc;
            color: #fff;
            border: none;
            padding: 9px 16px;
            border-radius: 4px;
            cursor: pointer;
            font-weight: bold;
            font-size: 0.92rem;
        }

        .btn-primary:hover {
            background: #0052a3;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.92rem;
        }

        th,
        td {
            text-align: left;
            padding: 10px 12px;
            border-bottom: 1px solid #eee;
        }

        th {
            background: #f4f6f9;
            color: #444;
        }

        .btn-delete {
            background: #dc3545;
            color: #fff;
            border: none;
            padding: 5px 10px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 0.82rem;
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

        <?php if ($success_message): ?>
            <div class="alert-success">
                <?= htmlspecialchars($success_message) ?>
            </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
            <div class="alert-error">
                <?= htmlspecialchars($error_message) ?>
            </div>
        <?php endif; ?>

        <!-- CREATE: Add Weekly Visiting Time Slot -->
        <section class="card">
            <h2>📅 Add Available Visiting Hours</h2>
            <p style="font-size: 0.9rem; color: #555; margin-top: 0;">
                Visitors will see these available days and time windows when requesting to meet you.
            </p>

            <form action="availability.php" method="POST" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="add_slot">

                <div class="form-group">
                    <label for="day_of_week">Day of Week *</label>
                    <select id="day_of_week" name="day_of_week" required>
                        <option value="">-- Select Day --</option>
                        <?php foreach ($allowed_days as $day): ?>
                            <option value="<?= $day ?>" <?= (($_POST['day_of_week'] ?? '') === $day) ? 'selected' : '' ?>>
                                <?= $day ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="start_time">Start Time *</label>
                    <input type="time" id="start_time" name="start_time" required
                        value="<?= htmlspecialchars($_POST['start_time'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label for="end_time">End Time *</label>
                    <input type="time" id="end_time" name="end_time" required
                        value="<?= htmlspecialchars($_POST['end_time'] ?? '') ?>">
                </div>

                <div>
                    <button type="submit" class="btn-primary">Add Time Slot</button>
                </div>
            </form>
        </section>

        <!-- READ & DELETE: Weekly Schedule Table -->
        <section class="card">
            <h2>🕒 Weekly Visiting Schedule for
                <?= htmlspecialchars($_SESSION['host_name']) ?> (
                <?= count($slots) ?>)
            </h2>

            <?php if (empty($slots)): ?>
                <p class="empty">You have not added any available visiting hours yet. Add a slot above so visitors can book
                    with you.</p>
            <?php else: ?>
                <table>
                    <tr>
                        <th>Day</th>
                        <th>From</th>
                        <th>To</th>
                        <th>Actions</th>
                    </tr>
                    <?php foreach ($slots as $slot): ?>
                        <tr>
                            <td><strong>
                                    <?= htmlspecialchars($slot['day_of_week']) ?>
                                </strong></td>
                            <td>
                                <?= date('h:i A', strtotime($slot['start_time'])) ?>
                            </td>
                            <td>
                                <?= date('h:i A', strtotime($slot['end_time'])) ?>
                            </td>
                            <td>
                                <form action="availability.php" method="POST" style="display:inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="form_action" value="delete_slot">
                                    <input type="hidden" name="availability_id" value="<?= (int) $slot['availability_id'] ?>">
                                    <button type="submit" class="btn-delete"
                                        onclick="return confirm('Remove this availability time slot?')">Remove</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </section>

        <!-- CREATE: Block a Specific Holiday / Unavailable Date -->
        <section class="card">
            <h2>🚫 Block Holiday / Unavailable Date</h2>
            <p style="font-size: 0.9rem; color: #555; margin-top: 0;">
                Block specific dates (such as annual leave or holidays) so visitors cannot submit bookings for that day even during normal weekly hours.
            </p>

            <form action="availability.php" method="POST" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="add_block">

                <div class="form-group">
                    <label for="blocked_date">Unavailable Date *</label>
                    <input type="date" id="blocked_date" name="blocked_date" required min="<?= date('Y-m-d') ?>"
                        value="<?= htmlspecialchars($_POST['blocked_date'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label for="reason">Reason (Optional)</label>
                    <input type="text" id="reason" name="reason" maxlength="150"
                        placeholder="e.g. Annual Leave / Public Holiday"
                        value="<?= htmlspecialchars($_POST['reason'] ?? '') ?>">
                </div>

                <div>
                    <button type="submit" class="btn-primary">Block Date</button>
                </div>
            </form>
        </section>

        <!-- READ & DELETE: Blocked Dates & Holidays Table -->
        <section class="card">
            <h2>🗓️ Blocked Dates &amp; Holidays (
                <?= count($blocked_dates) ?>)
            </h2>

            <?php if (empty($blocked_dates)): ?>
                <p class="empty">No specific dates are blocked.</p>
            <?php else: ?>
                <table>
                    <tr>
                        <th>Date</th>
                        <th>Day</th>
                        <th>Reason</th>
                        <th>Actions</th>
                    </tr>
                    <?php foreach ($blocked_dates as $bd): ?>
                        <tr>
                            <td><strong>
                                    <?= htmlspecialchars(date('M d, Y', strtotime($bd['blocked_date']))) ?>
                                </strong></td>
                            <td>
                                <?= htmlspecialchars(date('l', strtotime($bd['blocked_date']))) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars($bd['reason'] ?? '—') ?>
                            </td>
                            <td>
                                <form action="availability.php" method="POST" style="display:inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="form_action" value="delete_block">
                                    <input type="hidden" name="block_id" value="<?= (int) $bd['block_id'] ?>">
                                    <button type="submit" class="btn-delete"
                                        onclick="return confirm('Unblock this date?')">Remove</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </section>

    </main>

</body>

</html>