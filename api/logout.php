<?php
/**
 * api/logout.php — Secure logout
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/security.php';

logout_user();
header('Location: /index.php');
exit;
