<?php
// public/request.php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

// Predefined visit reasons (server-side whitelist keeps reports and host reviews standardized)
$predefined_reasons = [
    'Business Meeting',
    'Job Interview',
    'Project Discussion',
    'Delivery / Courier',
    'Maintenance / Technical Support',
    'Official Consultation',
    'Other',
];

// Variables to store feedback messages for the visitor
$success_message = '';
$error_message = '';

// 1. Process form submission when HTTP method is POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Collect and trim user input
    $name = trim($_POST['name'] ?? '');
    $nic = strtoupper(trim($_POST['nic'] ?? ''));
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $host_id = (int) ($_POST['host_id'] ?? 0);
    $purpose_type = trim($_POST['purpose_type'] ?? '');
    $other_purpose = trim($_POST['other_purpose'] ?? '');
    $expected_date = trim($_POST['expected_date'] ?? '');
    $expected_time = trim($_POST['expected_time'] ?? '');

    // Build the final $purpose string from the predefined dropdown (or "Other: ...")
    if ($purpose_type === 'Other') {
        $purpose = $other_purpose !== '' ? 'Other: ' . $other_purpose : '';
    } else {
        $purpose = $purpose_type;
    }

    // Basic server-side validation (never trust client-side validation alone)
    if (!verify_csrf_token()) {
        $error_message = 'Invalid or expired security token. Please refresh the page and try again.';
    } elseif (empty($name) || empty($nic) || empty($email) || $host_id <= 0 || empty($purpose_type) || empty($expected_date) || empty($expected_time)) {
        $error_message = 'Please fill in all required fields.';
    } elseif (!in_array($purpose_type, $predefined_reasons, true)) {
        // Reject tampered values not in our predefined list
        $error_message = 'Please select a valid purpose of visit.';
    } elseif ($purpose_type === 'Other' && empty($other_purpose)) {
        $error_message = 'Please specify your purpose when selecting "Other".';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_message = 'Please enter a valid email address.';
    } elseif (!preg_match('/^([0-9]{9}[vVxX]|[0-9]{12})$/', $nic)) {
        // Enforces: 9 digits ending in V/v (or X/x), OR exactly 12 digits (Max 12 chars)
        $error_message = 'Invalid NIC format. Enter 9 digits followed by V (e.g., 123456789V) or 12 digits.';
    } elseif ($phone !== '' && !preg_match('/^0[0-9]{9}$/', $phone)) {
        // Enforces: Starts with 0 followed by exactly 9 digits (10 digits total)
        $error_message = 'Phone number must be exactly 10 digits starting with 0 (e.g., 0771234567).';
    } else {
        // Combine date and time into standard SQL DATETIME format (YYYY-MM-DD HH:MM:SS)
        $expected_visit_at = $expected_date . ' ' . $expected_time . ':00';
        $isFuture = $pdo->prepare("SELECT (? >= NOW())");
        $isFuture->execute([$expected_visit_at]);
        if (!(bool) $isFuture->fetchColumn()) {
            $error_message = 'Expected visit date and time cannot be in the past.';
        } else {

            try {
                // Verify the selected host exists AND is a regular 'host' (not 'admin')
                $checkHostStmt = $pdo->prepare("SELECT host_id FROM hosts WHERE host_id = ? AND role = 'host'");
                $checkHostStmt->execute([$host_id]);

                if (!$checkHostStmt->fetch()) {
                    $error_message = 'Please select a valid host to visit.';
                } else {
                    // Check first if the host explicitly blocked this specific calendar date (holiday / leave)
                    $blockStmt = $pdo->prepare("
                        SELECT reason
                        FROM host_blocked_dates
                        WHERE host_id = ? AND blocked_date = ?
                    ");
                    $blockStmt->execute([$host_id, $expected_date]);
                    $blocked_row = $blockStmt->fetch();

                    if ($blocked_row) {
                        $formatted_date = date('M d, Y', strtotime($expected_date));
                        $reason_note = !empty($blocked_row['reason']) ? ' (' . $blocked_row['reason'] . ')' : '';
                        $error_message = "Selected host is unavailable on {$formatted_date}{$reason_note}. Please choose another date.";
                    } else {
                    // Check the selected host's weekly availability in host_availability
                    $visit_day = date('l', strtotime($expected_date)); // e.g. 'Monday'
                    $visit_time_sql = $expected_time . ':00';           // e.g. '14:30:00'

                    $hasAnyStmt = $pdo->prepare("SELECT COUNT(*) FROM host_availability WHERE host_id = ?");
                    $hasAnyStmt->execute([$host_id]);
                    $has_slots = (int) $hasAnyStmt->fetchColumn();

                    $slotCheckStmt = $pdo->prepare("
                        SELECT availability_id
                        FROM host_availability
                        WHERE host_id = ?
                          AND day_of_week = ?
                          AND start_time <= ?
                          AND end_time >= ?
                    ");
                    $slotCheckStmt->execute([$host_id, $visit_day, $visit_time_sql, $visit_time_sql]);

                    if ($has_slots === 0) {
                        $error_message = 'The selected host has not published any available visiting hours yet.';
                    } elseif (!$slotCheckStmt->fetch()) {
                        $formatted_time = date('h:i A', strtotime($visit_time_sql));
                        $error_message = "Selected host is not available on {$visit_day} at {$formatted_time}. Please choose a time within their listed hours.";
                    } else {
                        // Start a transaction: both visitor and request must succeed together
                        $pdo->beginTransaction();

                        // STEP A: Check if this visitor already exists by NIC (Option 1)
                        $checkVisitorStmt = $pdo->prepare("SELECT visitor_id FROM visitors WHERE nic = ?");
                        $checkVisitorStmt->execute([$nic]);
                        $existingVisitor = $checkVisitorStmt->fetch();

                        $conflict = null;
                        if ($existingVisitor) {
                            // Reuse existing visitor ID
                            $visitor_id = $existingVisitor['visitor_id'];

                            // Prevent duplicate same-host/same-day requests AND overlapping bookings (<30 mins apart) for active visits
                            $dupReqStmt = $pdo->prepare("
                                SELECT host_id, expected_visit_at
                                FROM visit_requests
                                WHERE visitor_id = ?
                                  AND status IN ('pending', 'approved', 'checked_in')
                                  AND (
                                      (host_id = ? AND DATE(expected_visit_at) = ?)
                                      OR ABS(TIMESTAMPDIFF(MINUTE, expected_visit_at, ?)) < 30
                                  )
                                LIMIT 1
                            ");
                            $dupReqStmt->execute([$visitor_id, $host_id, $expected_date, $expected_visit_at]);
                            $conflict = $dupReqStmt->fetch();
                        }

                        if ($conflict) {
                            $pdo->rollBack();
                            if ((int) $conflict['host_id'] === $host_id && date('Y-m-d', strtotime($conflict['expected_visit_at'])) === $expected_date) {
                                $error_message = 'You already have an active visit request with this host on ' . date('M d, Y', strtotime($expected_date)) . '. Please wait for a decision or choose another date.';
                            } else {
                                $error_message = 'You already have another active visit scheduled around ' . date('M d, Y h:i A', strtotime($conflict['expected_visit_at'])) . '. Please choose a time at least 30 minutes apart.';
                            }
                        } else {
                            if ($existingVisitor) {
                                // Update contact details in case phone, email or name changed
                                $updateVisitorStmt = $pdo->prepare(
                                    "UPDATE visitors SET name = ?, phone = ?, email = ? WHERE visitor_id = ?"
                                );
                                // Convert empty phone string to NULL for database cleanliness
                                $updateVisitorStmt->execute([$name, $phone !== '' ? $phone : null, $email, $visitor_id]);
                            } else {
                                // New visitor: insert fresh row
                                $insertVisitorStmt = $pdo->prepare(
                                    "INSERT INTO visitors (name, nic, phone, email) VALUES (?, ?, ?, ?)"
                                );
                                $insertVisitorStmt->execute([$name, $nic, $phone !== '' ? $phone : null, $email]);
                                // Retrieve the auto-increment ID generated by MySQL
                                $visitor_id = $pdo->lastInsertId();
                            }

                            // STEP B: Insert the visit request linked to the visitor
                            $insertRequestStmt = $pdo->prepare(
                                "INSERT INTO visit_requests (visitor_id, host_id, purpose, expected_visit_at, status)
                         VALUES (?, ?, ?, ?, 'pending')"
                            );
                            $insertRequestStmt->execute([$visitor_id, $host_id, $purpose, $expected_visit_at]);

                            // If we reached here without errors, permanently commit the transaction
                            $pdo->commit();

                            $success_message = 'Your visit request has been submitted successfully! The host will review it shortly.';
                            // Clear $_POST so the form resets cleanly after a successful submission
                            $_POST = [];
                        }
                        }
                    }
                }
            } catch (Exception $e) {
                // If any query failed, undo all changes made during this transaction
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error_message = 'An error occurred while submitting your request. Please try again.';
            }
        }
    }
}

// 2. Fetch ONLY regular hosts (exclude 'admin' accounts) to populate the dropdown
try {
    $stmt = $pdo->query("SELECT host_id, name FROM hosts WHERE role = 'host' ORDER BY name ASC");
    $hosts = $stmt->fetchAll();
} catch (PDOException $e) {
    exit('Could not load host directory. Please try again later.');
}

// 3. Fetch weekly availability windows for all regular hosts to display live on the form
$availability_map = [];
try {
    $availStmt = $pdo->query("
        SELECT ha.host_id, ha.day_of_week, ha.start_time, ha.end_time
        FROM host_availability ha
        JOIN hosts h ON h.host_id = ha.host_id
        WHERE h.role = 'host'
        ORDER BY ha.day_of_week ASC, ha.start_time ASC
    ");
    foreach ($availStmt->fetchAll() as $slot) {
        $hid = (int) $slot['host_id'];
        $availability_map[$hid][] = [
            'day' => $slot['day_of_week'],
            'start' => date('h:i A', strtotime($slot['start_time'])),
            'end' => date('h:i A', strtotime($slot['end_time'])),
        ];
    }
} catch (PDOException $e) {
    // Keep empty array cleanly if schedule fails to load
}

// 4. Fetch upcoming blocked dates (holidays / leave) per regular host for live form preview
$blocked_map = [];
try {
    $blockMapStmt = $pdo->query("
        SELECT hb.host_id, hb.blocked_date, hb.reason
        FROM host_blocked_dates hb
        JOIN hosts h ON h.host_id = hb.host_id
        WHERE h.role = 'host' AND hb.blocked_date >= CURDATE()
        ORDER BY hb.blocked_date ASC
    ");
    foreach ($blockMapStmt->fetchAll() as $b) {
        $hid = (int) $b['host_id'];
        $blocked_map[$hid][] = [
            'date' => date('M d, Y', strtotime($b['blocked_date'])),
            'reason' => $b['reason'] ?? '',
        ];
    }
} catch (PDOException $e) {
    // Keep empty array cleanly if blocked dates table does not exist yet
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request a Visit - VimoS</title>
    <style>
        body {
            font-family: sans-serif;
            background-color: #f4f6f9;
            margin: 0;
            padding: 20px;
        }

        .form-card {
            max-width: 520px;
            margin: 20px auto;
            background: #fff;
            padding: 24px;
            border-radius: 8px;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.1);
        }

        h1 {
            margin-top: 0;
            font-size: 1.5rem;
            color: #333;
        }

        .alert {
            padding: 12px 15px;
            border-radius: 4px;
            margin-bottom: 20px;
            font-size: 0.95rem;
        }

        .alert-success {
            background-color: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }

        .alert-error {
            background-color: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }

        .form-group {
            margin-bottom: 15px;
        }

        label {
            display: block;
            margin-bottom: 5px;
            font-weight: 600;
            font-size: 0.9rem;
            color: #444;
        }

        input,
        select {
            width: 100%;
            padding: 8px 10px;
            border: 1px solid #ccc;
            border-radius: 4px;
            box-sizing: border-box;
            font-size: 0.95rem;
            background: #fff;
        }

        .row {
            display: flex;
            gap: 10px;
        }

        .row .form-group {
            flex: 1;
        }

        button {
            width: 100%;
            background: #0066cc;
            color: #fff;
            border: none;
            padding: 10px;
            font-size: 1rem;
            border-radius: 4px;
            cursor: pointer;
            font-weight: bold;
        }

        button:hover {
            background: #0052a3;
        }

        .avail-box {
            background: #eef6ff;
            border: 1px solid #b8daff;
            border-radius: 4px;
            padding: 10px 12px;
            margin-top: 8px;
            font-size: 0.88rem;
            color: #004085;
            line-height: 1.5;
        }

        .avail-box ul {
            margin: 6px 0 0 18px;
            padding: 0;
        }
    </style>
    <link rel="stylesheet" href="css/style.css">
</head>

<body>

    <div class="form-card">
        <h1>Visit Request Form</h1>

        <!-- Display user feedback banners -->
        <?php if ($success_message): ?>
            <div class="alert alert-success">
                <?= htmlspecialchars($success_message) ?>
            </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
            <div class="alert alert-error">
                <?= htmlspecialchars($error_message) ?>
            </div>
        <?php endif; ?>

        <form action="request.php" method="POST">
            <?= csrf_field() ?>
            <div class="form-group">
                <label for="name">Full Name *</label>
                <input type="text" id="name" name="name" required placeholder="e.g. Jane Doe"
                    value="<?= htmlspecialchars($_POST['name'] ?? '') ?>">
            </div>

            <div class="form-group">
                <label for="nic">Identification Number (NIC) *</label>
                <!-- pattern ensures 9 digits + V/X OR 12 digits; maxlength prevents typing more than 12 characters -->
                <input type="text" id="nic" name="nic" required maxlength="12" pattern="([0-9]{9}[vVxX]|[0-9]{12})"
                    title="Enter 9 digits followed by V/X (e.g. 123456789V) or 12 digits"
                    placeholder="e.g. 123456789V or 199012345678" value="<?= htmlspecialchars($_POST['nic'] ?? '') ?>">
            </div>

            <div class="row">
                <div class="form-group">
                    <label for="phone">Phone Number</label>
                    <!-- pattern ensures leading 0 and 9 digits; maxlength limits to 10 digits -->
                    <input type="tel" id="phone" name="phone" maxlength="10" pattern="0[0-9]{9}"
                        title="10 digits starting with 0 (e.g. 0771234567)" placeholder="e.g. 0771234567"
                        value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label for="email">Email Address *</label>
                    <input type="email" id="email" name="email" required placeholder="jane@example.com"
                        value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                </div>
            </div>

            <div class="form-group">
                <label for="host_id">Host to Visit *</label>
                <select id="host_id" name="host_id" required onchange="showHostAvailability()">
                    <option value="">-- Select Host --</option>
                    <?php foreach ($hosts as $host): ?>
                        <option value="<?= (int) $host['host_id'] ?>" <?= ((string) ($_POST['host_id'] ?? '') === (string) $host['host_id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($host['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <!-- Live availability preview populated when a host is selected -->
                <div id="availability_box" class="avail-box" style="display: none;"></div>
            </div>

            <!-- Predefined Visit Reasons dropdown -->
            <div class="form-group">
                <label for="purpose_type">Purpose of Visit *</label>
                <select id="purpose_type" name="purpose_type" required onchange="toggleOtherPurpose()">
                    <option value="">-- Select Purpose --</option>
                    <?php foreach ($predefined_reasons as $reason): ?>
                        <option value="<?= htmlspecialchars($reason) ?>" <?= (($_POST['purpose_type'] ?? '') === $reason) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($reason) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Hidden box that appears ONLY when the visitor selects "Other" -->
            <div class="form-group" id="other_purpose_group" style="display: none;">
                <label for="other_purpose">Please Specify Purpose *</label>
                <input type="text" id="other_purpose" name="other_purpose" maxlength="200"
                    placeholder="e.g. Guest lecture / Audit review"
                    value="<?= htmlspecialchars($_POST['other_purpose'] ?? '') ?>">
            </div>

            <div class="row">
                <div class="form-group">
                    <label for="expected_date">Expected Date *</label>
                    <input type="date" id="expected_date" name="expected_date" required min="<?= date('Y-m-d') ?>"
                        value="<?= htmlspecialchars($_POST['expected_date'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label for="expected_time">Expected Time *</label>
                    <input type="time" id="expected_time" name="expected_time" required
                        value="<?= htmlspecialchars($_POST['expected_time'] ?? '') ?>">
                </div>
            </div>

            <button type="submit">Submit Visit Request</button>
        </form>

        <p style="margin-top: 18px; font-size: 0.88rem; color: #555; text-align: center;">
            Are you a staff member? <a href="login.php"
                style="color: #0066cc; text-decoration: none; font-weight: 600;">Host &amp; Admin login</a>
        </p>
    </div>

    <script>
        // Show the custom text input only when "Other" is chosen in the dropdown
        function toggleOtherPurpose() {
            const select = document.getElementById('purpose_type');
            const otherGroup = document.getElementById('other_purpose_group');
            const otherInput = document.getElementById('other_purpose');

            if (select.value === 'Other') {
                otherGroup.style.display = 'block';
                otherInput.required = true;
            } else {
                otherGroup.style.display = 'none';
                otherInput.required = false;
                otherInput.value = '';
            }
        }

        // Run once on page load in case "Other" was already selected before a validation error
        toggleOtherPurpose();

        // Weekly schedules and upcoming blocked dates passed safely from PHP as JSON
        const hostSchedules = <?= json_encode($availability_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const hostBlockedDates = <?= json_encode($blocked_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        // Show the selected host's available days and times immediately underneath the Host dropdown
        function showHostAvailability() {
            const hostSelect = document.getElementById('host_id');
            const box = document.getElementById('availability_box');
            const hostId = hostSelect.value;

            if (!hostId) {
                box.style.display = 'none';
                box.innerHTML = '';
                return;
            }

            const slots = hostSchedules[hostId] || [];
            const blocked = hostBlockedDates[hostId] || [];
            box.innerHTML = '';

            const title = document.createElement('strong');
            if (slots.length === 0) {
                title.textContent = '⚠️ This host has not published any available visiting hours yet.';
                box.appendChild(title);
            } else {
                title.textContent = '📅 Available Visiting Hours:';
                box.appendChild(title);

                const ul = document.createElement('ul');
                slots.forEach(function (slot) {
                    const li = document.createElement('li');
                    li.textContent = slot.day + ': ' + slot.start + ' – ' + slot.end;
                    ul.appendChild(li);
                });
                box.appendChild(ul);
            }

            if (blocked.length > 0) {
                const blockTitle = document.createElement('strong');
                blockTitle.style.display = 'block';
                blockTitle.style.marginTop = '8px';
                blockTitle.style.color = '#856404';
                blockTitle.textContent = '🚫 Blocked / Holiday Dates:';
                box.appendChild(blockTitle);

                const blockUl = document.createElement('ul');
                blockUl.style.color = '#856404';
                blocked.forEach(function (item) {
                    const li = document.createElement('li');
                    li.textContent = item.date + (item.reason ? ' — ' + item.reason : '');
                    blockUl.appendChild(li);
                });
                box.appendChild(blockUl);
            }

            box.style.display = 'block';
        }

        // Run once on load in case a host was already selected after a validation error
        showHostAvailability();
    </script>

</body>

</html>