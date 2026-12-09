<?php
// includes/mailer.php
// Reusable email helper powered by PHPMailer (used by Forgot Password AND Slice 3 QR Emails)

// Load the 3 PHPMailer core files manually (no Composer required)
require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

/**
 * Sends an HTML email using SMTP credentials defined in config/db.php.
 * Optional $inline_image_path + $inline_cid lets Slice 3 embed a QR code PNG inside the email.
 *
 * Returns ['ok' => true, 'error' => ''] on success,
 * or ['ok' => false, 'error' => '...'] on failure.
 */
function send_vimos_email(
    string $to_email,
    string $to_name,
    string $subject,
    string $html_body,
    ?string $inline_image_bytes = null,
    string $inline_cid = ''
): array {
    // Pass true to enable PHPMailer exceptions so errors are caught cleanly
    $mail = new PHPMailer(true);

    try {
        // 1. Configure SMTP server connection from config/db.php
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USER;
        $mail->Password = SMTP_PASS;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS; // Encrypt SMTP traffic with TLS
        $mail->Port = SMTP_PORT;
        $mail->CharSet = 'UTF-8';

        // 2. Set sender and recipient
        $mail->setFrom(SMTP_USER, SMTP_FROM_NAME);
        $mail->addAddress($to_email, $to_name);

        // 3. Optional inline PNG image bytes (used in Slice 3 to embed the visitor's QR code)
        if ($inline_image_bytes !== null && $inline_cid !== '') {
            $mail->addStringEmbeddedImage($inline_image_bytes, $inline_cid, 'vimos_qr.png', 'base64', 'image/png');
        }

        // 4. Set HTML email content + plain-text fallback
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html_body;
        $mail->AltBody = strip_tags($html_body);

        // 5. Send the email
        $mail->send();
        return ['ok' => true, 'error' => ''];

    } catch (Exception $e) {
        // Return a clean error result instead of crashing the whole PHP page
        return ['ok' => false, 'error' => $mail->ErrorInfo];
    }
}