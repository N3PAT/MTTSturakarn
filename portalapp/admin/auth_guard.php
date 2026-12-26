<?php
/* auth_guard.php — บังคับล็อกอินแอดมิน + CSRF token (require ไว้บนสุดของหน้าแอดมิน) */
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['admin_id'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { http_response_code(401); exit('Unauthorized'); }
    header('Location: admin_login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
function csrf_ok($t): bool { return is_string($t) && hash_equals((string)$_SESSION['csrf_token'], $t); }
