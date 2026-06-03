<?php
/**
 * api/register.php — Secure user registration endpoint
 * Method: POST
 * Content-Type: application/json  OR  application/x-www-form-urlencoded
 *
 * Security: CSRF, PDO prepared statements, Argon2id hashing, XSS sanitization
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/security.php';

header('Content-Type: application/json; charset=UTF-8');

// ── Allow POST only ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(false, 'Method not allowed.', [], 405);
}

// ── Parse body (JSON or form-urlencoded) ─────────────────────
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

// ── Extract & sanitize inputs ─────────────────────────────────
$username  = sanitize_input($body['username'] ?? '');
$email     = sanitize_input($body['email']    ?? '');
$password  = $body['password']  ?? '';     // raw; never sanitize before hashing
$password2 = $body['password2'] ?? '';

// ── Validation ────────────────────────────────────────────────
$errors = [];

if (strlen($username) < 3 || strlen($username) > 40) {
    $errors[] = 'Username must be 3–40 characters.';
}
if (!preg_match('/^[a-zA-Z0-9_.-]+$/', $username)) {
    $errors[] = 'Username may only contain letters, numbers, underscores, dots, and hyphens.';
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 180) {
    $errors[] = 'A valid email address is required.';
}
if (strlen($password) < PASSWORD_MIN_LENGTH) {
    $errors[] = 'Password must be at least ' . PASSWORD_MIN_LENGTH . ' characters.';
}
if ($password !== $password2) {
    $errors[] = 'Passwords do not match.';
}

if (!empty($errors)) {
    json_response(false, implode(' ', $errors), [], 422);
}

// ── Check uniqueness ──────────────────────────────────────────
$pdo = Database::getConnection();

$stmt = $pdo->prepare(
    'SELECT id FROM users WHERE email = :email OR username = :username LIMIT 1'
);
$stmt->execute([':email' => $email, ':username' => $username]);

if ($stmt->fetch()) {
    json_response(false, 'That email or username is already registered.', [], 409);
}

// ── Hash password (Argon2id preferred, bcrypt fallback) ───────
$algo    = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
$options = ($algo === PASSWORD_ARGON2ID)
    ? ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 2]
    : ['cost' => 12];

$hash = password_hash($password, $algo, $options);
if ($hash === false) {
    error_log('[Auth] password_hash() failed for new user.');
    json_response(false, 'Registration failed. Please try again.', [], 500);
}

// ── Insert user ────────────────────────────────────────────────
$stmt = $pdo->prepare(
    'INSERT INTO users (username, email, password_hash) VALUES (:username, :email, :hash)'
);
$stmt->execute([
    ':username' => $username,
    ':email'    => $email,
    ':hash'     => $hash,
]);

$newUserId = (int) $pdo->lastInsertId();

// ── Auto-login after registration ─────────────────────────────
login_user([
    'id'       => $newUserId,
    'username' => $username,
    'email'    => $email,
    'role'     => 'user',
]);

json_response(true, 'Account created successfully. Welcome!', [
    'redirect' => '/dashboard.php',
]);
