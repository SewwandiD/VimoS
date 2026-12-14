<?php
// public/reset_password.php
// Verifies the 30-minute reset token, saves the new bcrypt password, and invalidates the token

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

// If already logged in, skip password reset
if (is_host_logged_in()) {
    header('Location: dashboard.php');
    exit;
}

$error_message = '';
$token_invalid = false;
$host = null;

// Read token from POST (on form submit) or GET (when clicking the email link)
$token = trim($_POST['token'] ?? $_GET['token'] ?? '');

if ($token === '') {
    $token_invalid = true;
} else {
    try {
        // Verify BOTH that the token matches AND that it has not expired (using MySQL's NOW())
        $stmt = $pdo->prepare(
            "SELECT host_id, name, email
             FROM hosts
             WHERE reset_token = ?
               AND reset_expires_at > NOW()"
        );
        $stmt->execute([$token]);
        $host = $stmt->fetch();

        if (!$host) {
            $token_invalid = true;
        }
    } catch (PDOException $e) {
        $error_message = 'A system error occurred. Please try again later.';
    }
}

// Process the new password ONLY if the token is valid and the form was submitted via POST
if (!$token_invalid && $host && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = $_POST['password'] ?? ''; // Do NOT trim passwords
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (!verify_csrf_token()) {
        $error_message = 'Invalid or expired security token. Please refresh the page and try again.';
    } elseif (empty($password) || empty($confirm_password)) {
        $error_message = 'Please fill in both password fields.';
    } elseif (strlen($password) < 6) {
        $error_message = 'Password must be at least 6 characters long.';
    } elseif ($password !== $confirm_password) {
        $error_message = 'Passwords do not match.';
    } else {
        try {
            // Hash the new password with bcrypt
            $new_hash = password_hash($password, PASSWORD_DEFAULT);

            // Save new hash AND clear reset_token + reset_expires_at in one atomic UPDATE (one-time use!)
            $updateStmt = $pdo->prepare(
                "UPDATE hosts
                 SET password_hash = ?, reset_token = NULL, reset_expires_at = NULL
                 WHERE host_id = ?"
            );
            $updateStmt->execute([$new_hash, $host['host_id']]);

            // Post-Redirect-Get to login.php with a success flag
            header('Location: login.php?reset=1');
            exit;
        } catch (PDOException $e) {
            $error_message = 'A system error occurred while updating your password.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password - VimoS</title>
    <style>
        body {
            font-family: sans-serif;
            background-color: #f4f6f9;
            margin: 0;
            padding: 20px;
        }

        .card {
            max-width: 420px;
            margin: 80px auto;
            background: #fff;
            padding: 28px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12);
        }

        h1 {
            margin-top: 0;
            font-size: 1.4rem;
            color: #333;
        }

        p.subtitle {
            font-size: 0.9rem;
            color: #555;
            margin-top: 0;
            margin-bottom: 18px;
        }

        .alert-error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
            padding: 10px 14px;
            border-radius: 4px;
            margin-bottom: 16px;
            font-size: 0.9rem;
        }

        .form-group {
            margin-bottom: 16px;
        }

        label {
            display: block;
            margin-bottom: 5px;
            font-weight: 600;
            font-size: 0.9rem;
            color: #444;
        }

        input {
            width: 100%;
            padding: 9px 11px;
            border: 1px solid #ccc;
            border-radius: 4px;
            box-sizing: border-box;
            font-size: 0.95rem;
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

        .nav-links {
            margin-top: 18px;
            font-size: 0.88rem;
            color: #555;
            text-align: center;
        }

        .nav-links a {
            color: #0066cc;
            text-decoration: none;
            font-weight: 600;
        }

        .nav-links a:hover {
            text-decoration: underline;
        }
    </style>
    <link rel="stylesheet" href="css/style.css">
</head>

<body>

    <div class="card">
        <h1>🔒 Set New Password</h1>

        <?php if ($token_invalid): ?>
            <div class="alert-error">
                This password reset link is invalid or has expired. Please request a new one.
            </div>
            <div class="nav-links">
                <a href="forgot_password.php">Request a new reset link</a> &middot;
                <a href="login.php">Back to login</a>
            </div>
        <?php else: ?>
            <p class="subtitle">
                Resetting password for <strong>
                    <?= htmlspecialchars($host['email']) ?>
                </strong>.
            </p>

            <?php if ($error_message): ?>
                <div class="alert-error">
                    <?= htmlspecialchars($error_message) ?>
                </div>
            <?php endif; ?>

            <form action="reset_password.php" method="POST">
                <?= csrf_field() ?>
                <!-- Pass the token safely inside the POST form so we re-verify it on submit -->
                <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">

                <div class="form-group">
                    <label for="password">New Password * (min 6 characters)</label>
                    <input type="password" id="password" name="password" required minlength="6"
                        placeholder="Enter your new password">
                </div>

                <div class="form-group">
                    <label for="confirm_password">Confirm New Password *</label>
                    <input type="password" id="confirm_password" name="confirm_password" required minlength="6"
                        placeholder="Re-enter your new password">
                </div>

                <button type="submit">Update Password</button>
            </form>
        <?php endif; ?>
    </div>

</body>

</html>