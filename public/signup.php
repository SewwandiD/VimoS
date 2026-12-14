<?php
// public/signup.php
// Admin-only Host Management page: register new hosts, view all staff, and delete unused hosts

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

// Server-side authorization lock: guests go to login.php; regular hosts go to dashboard.php
require_admin();

$success_message = '';
$error_message = '';

// Show friendly banners after Post-Redirect-Get redirects
if (isset($_GET['added']) && $_GET['added'] === '1') {
    $success_message = 'New staff account created successfully!';
} elseif (isset($_GET['deleted']) && $_GET['deleted'] === '1') {
    $success_message = 'Staff account deleted successfully.';
}

// 1. Handle POST actions (Add Host or Delete Host)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form_action = $_POST['form_action'] ?? '';

    if (!verify_csrf_token()) {
        $error_message = 'Invalid or expired security token. Please refresh the page and try again.';
    // --- CREATE: Register a new host or admin account ---
    } elseif ($form_action === 'add_host') {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';          // Do NOT trim passwords
        $confirm_password = $_POST['confirm_password'] ?? '';
        $role = $_POST['role'] ?? 'host';

        if (empty($name) || empty($email) || empty($password) || empty($confirm_password)) {
            $error_message = 'Please fill in all required fields.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error_message = 'Please enter a valid email address.';
        } elseif (strlen($password) < 6) {
            $error_message = 'Password must be at least 6 characters long.';
        } elseif ($password !== $confirm_password) {
            $error_message = 'Passwords do not match.';
        } elseif (!in_array($role, ['host', 'admin'], true)) {
            // Strict server-side whitelist prevents tampered POST values
            $error_message = 'Invalid role selected.';
        } else {
            try {
                // Check if email is already taken before inserting
                $checkStmt = $pdo->prepare("SELECT host_id FROM hosts WHERE email = ?");
                $checkStmt->execute([$email]);

                if ($checkStmt->fetch()) {
                    $error_message = 'An account with this email already exists.';
                } else {
                    // Hash password with bcrypt (never store plain text)
                    $password_hash = password_hash($password, PASSWORD_DEFAULT);

                    $insertStmt = $pdo->prepare(
                        "INSERT INTO hosts (name, email, password_hash, role) VALUES (?, ?, ?, ?)"
                    );
                    $insertStmt->execute([$name, $email, $password_hash, $role]);

                    // Post-Redirect-Get prevents duplicate inserts on browser refresh (F5)
                    header('Location: signup.php?added=1');
                    exit;
                }
            } catch (PDOException $e) {
                $error_message = 'A system error occurred while creating the account.';
            }
        }

        // --- DELETE: Remove a host ONLY if not self AND has 0 visit requests ---
    } elseif ($form_action === 'delete_host') {
        $host_id = (int) ($_POST['host_id'] ?? 0);

        if ($host_id <= 0) {
            $error_message = 'Invalid staff account selected.';
        } elseif ($host_id === (int) $_SESSION['host_id']) {
            // Prevent the logged-in Admin from deleting their own account
            $error_message = 'You cannot delete your own logged-in admin account.';
        } else {
            try {
                // Check if this host has any visit requests (preserves audit trail)
                $countStmt = $pdo->prepare("SELECT COUNT(*) FROM visit_requests WHERE host_id = ?");
                $countStmt->execute([$host_id]);
                $visit_count = (int) $countStmt->fetchColumn();

                if ($visit_count > 0) {
                    $error_message = 'Cannot delete this host because they have existing visit requests.';
                } else {
                    $deleteStmt = $pdo->prepare("DELETE FROM hosts WHERE host_id = ?");
                    $deleteStmt->execute([$host_id]);

                    header('Location: signup.php?deleted=1');
                    exit;
                }
            } catch (PDOException $e) {
                $error_message = 'A system error occurred while deleting the account.';
            }
        }
    }
}

// 2. READ: Fetch all hosts with their total visit request count (LEFT JOIN includes hosts with 0 visits)
try {
    $stmt = $pdo->query(
        "SELECT h.host_id, h.name, h.email, h.role, h.created_at,
                COUNT(vr.request_id) AS request_count
         FROM hosts h
         LEFT JOIN visit_requests vr ON h.host_id = vr.host_id
         GROUP BY h.host_id, h.name, h.email, h.role, h.created_at
         ORDER BY h.role DESC, h.name ASC"
    );
    $hosts = $stmt->fetchAll();
} catch (PDOException $e) {
    exit('Could not load staff accounts.');
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Hosts - VimoS</title>
    <style>
        body {
            font-family: sans-serif;
            background-color: #f4f6f9;
            margin: 0;
        }

        .container {
            max-width: 1000px;
            margin: 28px auto;
            padding: 0 20px;
        }

        .card {
            background: #fff;
            border-radius: 8px;
            padding: 22px;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.08);
            margin-bottom: 24px;
        }

        .card h2 {
            margin-top: 0;
            font-size: 1.15rem;
            color: #333;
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
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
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

        .form-group input,
        .form-group select {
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
        }

        th,
        td {
            text-align: left;
            padding: 10px 12px;
            border-bottom: 1px solid #eee;
            font-size: 0.92rem;
        }

        th {
            background: #f8f9fa;
            color: #555;
        }

        .badge {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 12px;
            font-size: 0.78rem;
            font-weight: bold;
            text-transform: uppercase;
        }

        .badge-admin {
            background: #e2d9f3;
            color: #4a1d96;
        }

        .badge-host {
            background: #d1ecf1;
            color: #0c5460;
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

        <!-- CREATE: Register a New Host / Admin Account -->
        <section class="card">
            <h2>➕ Register New Staff Account</h2>
            <form action="signup.php" method="POST" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="add_host">

                <div class="form-group">
                    <label for="name">Full Name *</label>
                    <input type="text" id="name" name="name" required placeholder="e.g. Kamal Perera"
                        value="<?= htmlspecialchars($_POST['name'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label for="email">Email Address *</label>
                    <input type="email" id="email" name="email" required placeholder="kamal@vimos.local"
                        value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label for="password">Password * (min 6 chars)</label>
                    <input type="password" id="password" name="password" required minlength="6"
                        placeholder="Initial password">
                </div>

                <div class="form-group">
                    <label for="confirm_password">Confirm Password *</label>
                    <input type="password" id="confirm_password" name="confirm_password" required minlength="6"
                        placeholder="Re-enter password">
                </div>

                <div class="form-group">
                    <label for="role">Role *</label>
                    <select id="role" name="role">
                        <option value="host" <?= (($_POST['role'] ?? 'host') === 'host') ? 'selected' : '' ?>>Host
                        </option>
                        <option value="admin" <?= (($_POST['role'] ?? '') === 'admin') ? 'selected' : '' ?>>Admin
                        </option>
                    </select>
                </div>

                <div>
                    <button type="submit" class="btn-primary">Register Staff</button>
                </div>
            </form>
        </section>

        <!-- READ & DELETE: Registered Staff Accounts Table -->
        <section class="card">
            <h2>👥 Registered Staff Accounts (
                <?= count($hosts) ?>)
            </h2>

            <table>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Visit Requests</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
                <?php foreach ($hosts as $h): ?>
                    <tr>
                        <td>
                            <?= htmlspecialchars($h['name']) ?>
                        </td>
                        <td>
                            <?= htmlspecialchars($h['email']) ?>
                        </td>
                        <td>
                            <span class="badge badge-<?= htmlspecialchars($h['role']) ?>">
                                <?= htmlspecialchars($h['role']) ?>
                            </span>
                        </td>
                        <td>
                            <?= (int) $h['request_count'] ?>
                        </td>
                        <td>
                            <?= htmlspecialchars($h['created_at']) ?>
                        </td>
                        <td>
                            <?php if ((int) $h['host_id'] === (int) $_SESSION['host_id']): ?>
                                <span class="locked">Current account</span>
                            <?php elseif ((int) $h['request_count'] > 0): ?>
                                <span class="locked">Has visits (locked)</span>
                            <?php else: ?>
                                <form action="signup.php" method="POST" style="display:inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="form_action" value="delete_host">
                                    <input type="hidden" name="host_id" value="<?= (int) $h['host_id'] ?>">
                                    <button type="submit" class="btn-delete"
                                        onclick="return confirm('Permanently delete this staff account?')">Delete</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </section>

    </main>

</body>

</html>