<?php
/**
 * includes/security.php — CSRF, XSS, rate-limit, and auth helpers
 * NYC Crash Analytics 25/26
 *
 * FIXES:
 *  - require_auth() now returns proper JSON 401 for API calls (was checking
 *    HTTP_ACCEPT, which is unreliable — now also checks request URI pattern)
 *  - login_user() validates the $user array before writing to session
 *  - logout_user() calls session_start() if session isn't active yet
 *  - Added session expiry enforcement (idle timeout)
 */

declare(strict_types=1);

// ── CSRF ─────────────────────────────────────────────────────

function csrf_generate(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(CSRF_TOKEN_LENGTH));
    }
    return $_SESSION['csrf_token'];
}

function csrf_verify(string $token): bool
{
    if (empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

function csrf_field(): string
{
    $token = csrf_generate();
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
}

// ── XSS ──────────────────────────────────────────────────────

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function sanitize_input(string $value): string
{
    return trim(strip_tags($value));
}

// ── Brute-force / Rate limiting ──────────────────────────────

function get_client_ip(): string
{
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
        if (!empty($_SERVER[$key])) {
            $ip = trim(explode(',', $_SERVER[$key])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }
    return '0.0.0.0';
}

function is_account_locked(string $identifier): bool
{
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE identifier = :id
           AND attempted_at > DATE_SUB(NOW(), INTERVAL :window SECOND)'
    );
    $stmt->execute([
        ':id'     => $identifier,
        ':window' => LOCKOUT_WINDOW,
    ]);

    return (int) $stmt->fetchColumn() >= MAX_LOGIN_ATTEMPTS;
}

function record_failed_attempt(string $identifier): void
{
    $pdo = Database::getConnection();
    $ip  = get_client_ip();

    $stmt = $pdo->prepare(
        'INSERT INTO login_attempts (identifier, ip_address) VALUES (:id, :ip)'
    );
    $stmt->execute([':id' => $identifier, ':ip' => $ip]);
}

function clear_login_attempts(string $identifier): void
{
    $pdo = Database::getConnection();
    $stmt = $pdo->prepare('DELETE FROM login_attempts WHERE identifier = :id');
    $stmt->execute([':id' => $identifier]);
}

// ── Session auth helpers ──────────────────────────────────────

function is_authenticated(): bool
{
    if (empty($_SESSION['user_id']) || empty($_SESSION['csrf_token'])) {
        return false;
    }

    // FIX: Enforce session idle timeout server-side
    // (cookie lifetime alone is not enforced by PHP)
    if (!empty($_SESSION['logged_in_at'])) {
        $idle = time() - (int) $_SESSION['logged_in_at'];
        if ($idle > SESSION_LIFETIME) {
            logout_user();
            return false;
        }
    }

    return true;
}

function require_auth(): void
{
    if (is_authenticated()) {
        return;
    }

    // FIX: Detect API requests more reliably.
    // The old check only looked at HTTP_ACCEPT, which browsers send as
    // "text/html,application/xhtml+xml,..." — so JSON responses were never
    // returned for XHR calls made from the dashboard, causing silent failures.
    $isApiRequest = (
        str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/') ||
        str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') ||
        strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    );

    if ($isApiRequest) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success' => false, 'message' => 'Unauthenticated. Please log in.']);
        exit;
    }

    header('Location: /login.php');
    exit;
}

function login_user(array $user): void
{
    // FIX: Validate required keys before writing to session
    $required = ['id', 'username', 'email', 'role'];
    foreach ($required as $key) {
        if (!array_key_exists($key, $user)) {
            throw new \InvalidArgumentException("login_user(): missing key '$key'");
        }
    }

    session_regenerate_id(true);

    $_SESSION['user_id']      = (int) $user['id'];
    $_SESSION['username']     = (string) $user['username'];
    $_SESSION['email']        = (string) $user['email'];
    $_SESSION['role']         = (string) $user['role'];
    $_SESSION['csrf_token']   = bin2hex(random_bytes(CSRF_TOKEN_LENGTH));
    $_SESSION['logged_in_at'] = time();
    // FIX: Mark as initiated so config.php doesn't regenerate the ID again
    $_SESSION['_initiated']   = true;
}

function logout_user(): void
{
    // FIX: Start session if not already started (e.g. called from logout.php directly)
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();
}

// ── JSON response helper ──────────────────────────────────────

function json_response(bool $success, string $message, array $data = [], int $httpCode = 200): never
{
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code($httpCode);
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $data));
    exit;
}