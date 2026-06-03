<?php
/**
 * api/login.php — Secure login endpoint with brute-force protection
 * Method: POST
 *
 * Security: CSRF, PDO, account lockout, timing-safe comparison, session fixation prevention
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/security.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(false, 'Method not allowed.', [], 405);
}

// ── Parse body ────────────────────────────────────────────────
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (str_contains($contentType, 'application/json')) {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
} else {
    $body = $_POST;
}

// ── CSRF verification ─────────────────────────────────────────
$csrfToken = trim($body['csrf_token'] ?? '');
if (!csrf_verify($csrfToken)) {
    json_response(false, 'Invalid security token. Please refresh and try again.', [], 403);
}

// ── Extract & sanitize ────────────────────────────────────────
$identifier = sanitize_input($body['identifier'] ?? '');  // email OR username
$password   = $body['password'] ?? '';

if (empty($identifier) || empty($password)) {
    json_response(false, 'Email/username and password are required.', [], 422);
}

// ── Brute-force check ─────────────────────────────────────────
if (is_account_locked($identifier)) {
    $minutes = (int) ceil(LOCKOUT_WINDOW / 60);
    json_response(
        false,
        "Too many failed attempts. Account locked for {$minutes} minutes.",
        [],
        429
    );
}

// ── Fetch user (email OR username) ────────────────────────────
$pdo  = Database::getConnection();
$stmt = $pdo->prepare(
    'SELECT id, username, email, password_hash, role
     FROM users
     WHERE email = :email OR username = :username
     LIMIT 1'
);
$stmt->execute([':email' => $identifier, ':username' => $identifier]);
$user = $stmt->fetch();

// ── Verify password (always run verify to prevent timing attacks) ──
$dummyHash = '$argon2id$v=19$m=65536,t=4,p=2$dummysalt$dummyhash'; // prevent short-circuit
$passwordOk = $user
    ? password_verify($password, $user['password_hash'])
    : password_verify($password, $dummyHash);   // constant-time dummy

if (!$user || !$passwordOk) {
    record_failed_attempt($identifier);

    $pdo  = Database::getConnection();
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE identifier = :id
           AND attempted_at > DATE_SUB(NOW(), INTERVAL :window SECOND)'
    );
    $stmt->execute([':id' => $identifier, ':window' => LOCKOUT_WINDOW]);
    $attempts = (int) $stmt->fetchColumn();
    $remaining = max(0, MAX_LOGIN_ATTEMPTS - $attempts);

    json_response(
        false,
        $remaining > 0
            ? "Invalid credentials. {$remaining} attempt(s) remaining before lockout."
            : 'Account locked due to too many failed attempts.',
        [],
        401
    );
}

// ── Rehash if algorithm/options have changed ───────────────────
$algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
if (password_needs_rehash($user['password_hash'], $algo)) {
    $newHash = password_hash($password, $algo);
    $upd = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
    $upd->execute([':hash' => $newHash, ':id' => $user['id']]);
}

// ── Clear failed attempts ─────────────────────────────────────
clear_login_attempts($identifier);

// ── Establish session ─────────────────────────────────────────
login_user($user);

json_response(true, 'Login successful.', ['redirect' => '/dashboard.php']);
