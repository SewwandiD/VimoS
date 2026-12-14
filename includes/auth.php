<?php
// includes/auth.php

// Auto-logout timeout: 8 hours = 28,800 seconds
define('SESSION_TIMEOUT_SECONDS', 8 * 60 * 60);

// Start a PHP session if one has not already been started
if (session_status() === PHP_SESSION_NONE) {
    // Allow XAMPP to keep an active session alive up to 8 hours (instead of 24-min default)
    ini_set('session.gc_maxlifetime', (string) SESSION_TIMEOUT_SECONDS);
    // Lifetime 0 = cookie disappears automatically when the user closes their browser
    session_set_cookie_params(0);
    session_start();
}

/**
 * Checks if a host is currently logged in.
 * Returns true if logged in, false otherwise.
 */
function is_host_logged_in(): bool
{
    return isset($_SESSION['host_id']);
}

/**
 * Enforces that only an authenticated host can access the page.
 * Also enforces the 8-hour automatic logout timeout.
 */
function require_login(): void
{
    // Prevent the browser from caching protected pages (stops Back-button viewing after logout)
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');

    if (!is_host_logged_in()) {
        header('Location: login.php');
        exit;
    }

    // Auto-logout if more than 8 hours have passed since the user's last activity
    if (isset($_SESSION['last_activity']) && (time() - (int) $_SESSION['last_activity']) > SESSION_TIMEOUT_SECONDS) {
        $_SESSION = [];
        session_destroy();
        header('Location: login.php?timeout=1');
        exit;
    }

    // Refresh last activity timestamp on every active page load
    $_SESSION['last_activity'] = time();
}

/**
 * Alias kept so existing calls to require_host_login() also use require_login().
 */
function require_host_login(): void
{
    require_login();
}

/**
 * Checks if the currently logged-in user has the 'admin' role.
 * Returns true only if logged in AND $_SESSION['host_role'] is 'admin'.
 */
function is_admin(): bool
{
    return is_host_logged_in()
        && isset($_SESSION['host_role'])
        && $_SESSION['host_role'] === 'admin';
}

/**
 * Enforces that only an authenticated Admin can access the page.
 * Unauthenticated visitors go to login.php; regular hosts go to dashboard.php.
 */
function require_admin(): void
{
    require_login();

    if (!is_admin()) {
        header('Location: dashboard.php');
        exit;
    }
}

/**
 * Returns (and lazily creates) the per-session 64-char CSRF protection token.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Outputs a hidden CSRF form input for every POST form.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
}

/**
 * Verifies the submitted $_POST['csrf_token'] against the server-side session token
 * using constant-time comparison (hash_equals).
 */
function verify_csrf_token(): bool
{
    $posted = $_POST['csrf_token'] ?? '';
    return isset($_SESSION['csrf_token'])
        && is_string($posted)
        && hash_equals($_SESSION['csrf_token'], $posted);
}