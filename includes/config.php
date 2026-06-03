<?php
/**
 * includes/config.php — Central configuration & security bootstrap
 * NYC Crash Analytics 25/26
 *
 * CHANGE LOG (API migration):
 *  - Added NYC_OPEN_DATA_APP_TOKEN constant (get a free token at
 *    https://data.cityofnewyork.us/profile/app_tokens)
 *  - DB constants kept for other features (login, register, etc.)
 *    but data.php no longer queries the DB — it calls the live API.
 */

declare(strict_types=1);

// ── Environment ────────────────────────────────────────────
define('APP_ENV',  'production');   // 'development' | 'production'
define('APP_NAME', 'NYC Crash Analytics');
define('APP_URL',  'https://2220700jwb.free.nf');

// ── NYC Open Data API ──────────────────────────────────────
// Register for a free app token at:
//   https://data.cityofnewyork.us/profile/app_tokens
// Using a token raises the rate limit from 1 000 to 1 000 000 req/day.
// Without a token the API still works but is heavily throttled.
define('NYC_OPEN_DATA_APP_TOKEN', getenv('NYC_APP_TOKEN') ?: 'kCSJbiDm4CPsRM0YP2nPASwRm');

// ── Database (used for auth only — users, login_attempts) ──
define('DB_HOST',    'sql212.infinityfree.com');
define('DB_NAME',    'if0_41634757_nyc_crash_analytics');
define('DB_USER',    'if0_41634757');
define('DB_PASS',    'Josephwee01');
define('DB_CHARSET', 'utf8mb4');

// ── Security constants ──────────────────────────────────────
define('CSRF_TOKEN_LENGTH',  32);
define('SESSION_LIFETIME',   3600);   // 1 hour (seconds)
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOCKOUT_WINDOW',     900);    // 15 minutes (seconds)
define('PASSWORD_MIN_LENGTH', 8);

// ── Error handling ──────────────────────────────────────────
if (APP_ENV === 'production') {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    error_reporting(0);
} else {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
}

// ── Security headers ────────────────────────────────────────
if (!headers_sent()) {
    header("X-Frame-Options: DENY");
    header("X-Content-Type-Options: nosniff");
    header("X-XSS-Protection: 1; mode=block");
    header("Referrer-Policy: strict-origin-when-cross-origin");
    header("Permissions-Policy: geolocation=(), microphone=(), camera=()");
    header(
        "Content-Security-Policy: " .
        "default-src 'self'; " .
        "script-src 'self' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://cdn.tailwindcss.com 'unsafe-inline'; " .
        "style-src 'self' https://fonts.googleapis.com https://cdn.tailwindcss.com 'unsafe-inline'; " .
        "font-src 'self' https://fonts.gstatic.com; " .
        "img-src 'self' data:; " .
        // FIX: added data.cityofnewyork.us to allow the live API calls
        "connect-src 'self' https://data.cityofnewyork.us; " .
        "frame-ancestors 'none';"
    );
}

// ── Secure session configuration ────────────────────────────
$isHttps = (
    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
    (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ||
    (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
);

session_set_cookie_params([
    'lifetime' => SESSION_LIFETIME,
    'path'     => '/',
    'domain'   => '',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Strict',
]);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['_initiated'])) {
    session_regenerate_id(true);
    $_SESSION['_initiated'] = true;
}
