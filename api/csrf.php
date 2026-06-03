<?php
/**
 * api/csrf.php — Returns a fresh CSRF token (for SPA fetch flows)
 * Method: GET
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/security.php';

header('Content-Type: application/json; charset=UTF-8');

echo json_encode([
    'csrf_token' => csrf_generate(),
]);
