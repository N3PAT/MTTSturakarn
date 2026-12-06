<?php
/**
 * budget_slip.php — แสดงรูปสลิปของรายการงบ (budget_slip.php?id=รหัสรายการ)
 * เปิดได้เฉพาะนักเรียนที่ล็อกอินหรือแอดมิน — รูปจริงอยู่ใน budget_slips/ ซึ่งเข้าตรงไม่ได้
 * วางไว้ในโฟลเดอร์หลัก (ข้างๆ budget.php)
 */
session_start();
ini_set('display_errors', 0);

require_once 'db.php';
require_once 'budget_lib.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$allowed = !empty($_SESSION['student_code']);
foreach (['admin_id', 'admin_username', 'admin_user', 'admin', 'admin_logged_in', 'is_admin'] as $k) {
    if (!empty($_SESSION[$k])) { $allowed = true; break; }
}
if (!$allowed) { http_response_code(403); exit; }
session_write_close();

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) { http_response_code(404); exit; }

try {
    $st = $conn->prepare('SELECT slip_file FROM budget_entries WHERE id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
} catch (Throwable $e) {
    error_log('budget_slip: ' . $e->getMessage());
    http_response_code(500);
    exit;
}

$file = (string)($row['slip_file'] ?? '');
if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $file)) { http_response_code(404); exit; }
$path = budget_slip_dir() . '/' . $file;
if (!is_file($path)) { http_response_code(404); exit; }

$types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
header('Content-Type: ' . $types[pathinfo($file, PATHINFO_EXTENSION)]);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');
readfile($path);
