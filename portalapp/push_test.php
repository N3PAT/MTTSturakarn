<?php
/**
 * push_test.php — ทดสอบแจ้งเตือนตอนปิดแอป: กดแล้วปัดแอปทิ้ง เซิร์ฟเวอร์จะส่ง push ให้ตัวเองหลังผ่านไป 15 วินาที
 * (ต้องล็อกอิน, จำกัด 1 ครั้ง/นาที/คน)
 */
session_start();
ignore_user_abort(true);          // ปัดแอปแล้ว (client ตัดการเชื่อมต่อ) สคริปต์ยังทำงานต่อ
@set_time_limit(60);
ini_set('display_errors', 0);
header('Content-Type: application/json; charset=utf-8');

const PT_DELAY_SEC = 15;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit(json_encode(['ok' => false, 'reason' => 'method']));
}
$code = trim((string)($_SESSION['student_code'] ?? ''));
session_write_close();
if ($code === '') {
    http_response_code(401);
    exit(json_encode(['ok' => false, 'reason' => 'login']));
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/reminder_lib.php'; // nc_claim(), push_send_all()

// ตรวจความพร้อมก่อน เพื่อบอกสาเหตุแทนที่จะเงียบหรือ 500
$pre = '';
if (!class_exists('Minishlink\\WebPush\\WebPush'))                          $pre = 'no_vendor';
elseif (strlen(PUSH_VAPID_PUBLIC) < 80 || strlen(PUSH_VAPID_PRIVATE) < 40)  $pre = 'no_vapid';
if ($pre !== '') {
    http_response_code(200);
    exit(json_encode(['ok' => false, 'reason' => $pre]));
}

try {
    $conn->set_charset('utf8mb4');
    nc_ensure_log_table($conn);
    $granted = nc_claim($conn, $code, 'test', 'manual', 60); // 1 ครั้ง/นาที
} catch (Throwable $e) {
    error_log('push_test: ' . $e->getMessage());
    http_response_code(500);
    exit(json_encode(['ok' => false, 'reason' => 'server']));
}

// ตอบกลับทันที แล้วค่อยหน่วงเวลาส่ง
$body = json_encode($granted
    ? ['ok' => true, 'delay' => PT_DELAY_SEC]
    : ['ok' => false, 'reason' => 'wait']);
header('Content-Length: ' . strlen($body));
header('Connection: close');
echo $body;
while (ob_get_level() > 0) { ob_end_flush(); }
flush();
if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
if (!$granted) { exit; }

sleep(PT_DELAY_SEC);
try {
    push_send_all($conn, [
        'title' => 'ทดสอบแจ้งเตือน MTTS',
        'body'  => 'ถ้าเห็นข้อความนี้ตอนปิดแอปอยู่ แปลว่าระบบพร้อมใช้งานแล้ว',
        'url'   => 'main.php',
        'tag'   => 'mtts-test',
    ], $code);
} catch (Throwable $e) {
    error_log('push_test send: ' . $e->getMessage());
}
