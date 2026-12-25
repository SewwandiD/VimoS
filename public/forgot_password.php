<?php
// public/forgot_password.php
// Lets a host or admin request a one-time, 30-minute password reset link by email

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';

// If the user is already logged in, send them straight to the dashboard
if (is_host_logged_in()) {
    header('Location: dashboard.php');
    exit;
}

$success_message = '';
$error_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');

    if (!verify_csrf_token()) {
        $error_message = 'Invalid or expired security token. Please refresh the page and try again.';
    } elseif (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_message = 'Please enter a valid email address.';
    } else {
        try {
            // Look up the staff account by email
            $stmt = $pdo->prepare("SELECT host_id, name, email FROM hosts WHERE email = ?");
            $stmt->execute([$email]);
            $host = $stmt->fetch();

            // Generic message shown whether the email exists OR not (prevents account enumeration)
            $generic_success = 'If an account with that email exists, a password reset link has been sent. Please check your inbox (and spam folder).';

            if ($host) {
                // Generate a cryptographically secure 64-character hex token
                $token = bin2hex(random_bytes(32));

                // Save token + 30-minute expiry computed using MySQL's own NOW() clock
                $updateStmt = $pdo->prepare(
                    "UPDATE hosts
                     SET reset_token = ?, reset_expires_at = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
                     WHERE host_id = ?"
                );
                $updateStmt->execute([$token, $host['host_id']]);

                // Build the full reset URL from BASE_URL defined in config/db.php
                $reset_link = BASE_URL . '/reset_password.php?token=' . urlencode($token);

                // Escape values before inserting into HTML email
                $safe_name = htmlspecialchars($host['name']);
                $safe_link = htmlspecialchars($reset_link);

                $html_body = "
                    <div style='font-family: sans-serif; color: #333; line-height: 1.6;'>
                        <h2 style='color: #0066cc;'>VimoS Password Reset</h2>
                        <p>Hello {$safe_name},</p>
                        <p>We received a request to reset your VimoS staff account password. Click the button below to choose a new password:</p>
                        <p style='margin: 22px 0;'>
                            <a href='{$safe_link}' style='background: #0066cc; color: #fff; padding: 10px 18px; text-decoration: none; border-radius: 4px; font-weight: bold;'>
                                Reset My Password
                            </a>
                        </p>
                        <p style='font-size: 0.9rem; color: #555;'>Or copy and paste this link into your browser:<br>{$safe_link}</p>
                        <p style='font-size: 0.85rem; color: #777;'>This link expires in <strong>30 minutes</strong> and can only be used once. If you did not request this, you can safely ignore this email.</p>
                    </div>
                ";

                // Send the email through our shared PHPMailer helper
                $mailResult = send_vimos_email(
                    $host['email'],
                    $host['name'],
                    'VimoS Password Reset Request',
                    $html_body
                );

                if (!$mailResult['ok']) {
                    // Log technical mail error internally instead of exposing config paths or SMTP details to the UI
                    error_log('VimoS Reset Mail Error: ' . $mailResult['error']);
                    $error_message = 'Could not send reset email right now. Please try again later or contact the administrator.';
                } else {
                    $success_message = $generic_success;
                }
            } else {
                // Email not found — still show the exact same generic message!
                $success_message = $generic_success;
            }
        } catch (PDOException $e) {
            $error_message = 'A system error occurred. Please try again later.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - VimoS</title>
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

        .alert-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
            padding: 10px 14px;
            border-radius: 4px;
            margin-bottom: 16px;
            font-size: 0.9rem;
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
        <h1>🔑 Forgot Password</h1>
        <p class="subtitle">Enter your staff email address and we'll send you a link to reset your password.</p>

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

        <form action="forgot_password.php" method="POST">
            <?= csrf_field() ?>
            <div class="form-group">
                <label for="email">Staff Email Address</label>
                <input type="email" id="email" name="email" required placeholder="you@example.com"
                    value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
            </div>

            <button type="submit">Send Reset Link</button>
        </form>

        <div class="nav-links">
            Remembered your password? <a href="login.php">Back to login</a>
        </div>
    </div>

</body>

</html>