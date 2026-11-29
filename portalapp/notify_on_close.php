<?php
/**
 * notify_on_close.php — รับสัญญาณตอนผู้ใช้ปิดหน้า/สลับออกจากแอป แล้วส่ง Web Push เตือน
 *
 *   1. Bootstrap  : session, ตรวจ method/origin, อ่าน payload
 *   2. Helpers    : อยู่ใน reminder_lib.php (เช็กโหวต / เวร / กันส่งซ้ำ / ส่ง push)
 *   3. Main       : ตัดสินใจว่าจะแจ้งอะไร แล้วส่ง
 *
 * ตอบ 204 เสมอ (sendBeacon ไม่อ่าน response) และไม่เปิดเผยรายละเอียดภายใน
 */

/* ========== 1. Bootstrap ========== */
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

function nc_done(): void
{
    http_response_code(204);
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') nc_done();

// รับเฉพาะคำขอจากเว็บเราเอง (เบราว์เซอร์สมัยใหม่ส่ง Sec-Fetch-Site มาให้)
$site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
if ($site !== '' && !in_array($site, ['same-origin', 'same-site', 'none'], true)) nc_done();

// ผู้ใช้ต้องล็อกอินอยู่ — ใช้รหัสจาก session เป็นหลักเสมอ
$code = trim((string)($_SESSION['student_code'] ?? ''));
session_write_close(); // ปล่อย session lock ไม่ให้บล็อกคำขออื่น
if ($code === '') nc_done();

// รองรับ JSON / form-urlencoded / text/plain (sendBeacon)
$raw  = (string)file_get_contents('php://input', false, null, 0, 4096);
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = [];
    parse_str($raw, $data);
}
if (!$data && !empty($_POST)) $data = $_POST;

$claimed = trim((string)($data['student_code'] ?? ''));
if ($claimed !== '' && $claimed !== $code) nc_done(); // ไม่ตรงกับ session = ไม่ทำอะไร
$event = in_array($data['event'] ?? '', ['hidden', 'pagehide'], true) ? $data['event'] : 'unknown';

require_once __DIR__ . '/db.php';
@include_once __DIR__ . '/vote_lib.php'; // vote_window()
require_once __DIR__ . '/reminder_lib.php'; // ตรรกะเตือนโหวต/เวร + push (ใช้ร่วมกับ push_cron.php)

if (!isset($conn) || !($conn instanceof mysqli)) nc_done();
$conn->set_charset('utf8mb4');

/* ========== 3. Main ========== */
try {
    nc_ensure_log_table($conn);
    $queue = [];

    // 3.1 ยังไม่ได้โหวตกลับบ้าน
    [$voted, $target] = nc_vote_state($conn, $code);
    if (!$voted && nc_claim($conn, $code, 'vote', $target, NC_COOLDOWN_VOTE)) {
        $queue[] = nc_vote_payload();
    }

    // 3.2 เวรใกล้ถึง (อีก 1 / 3 วัน)
    foreach (nc_upcoming_duties($conn, $code) as $d) {
        $ref = $d['duty_date'] . '|' . $d['duty_name'];
        if (nc_claim($conn, $code, 'duty', $ref, NC_COOLDOWN_DUTY)) {
            $queue[] = nc_duty_payload($d);
        }
    }

    foreach ($queue as $p) nc_send_push($conn, $code, $p);
} catch (Throwable $ex) {
    error_log('notify_on_close: ' . $ex->getMessage());
}

nc_done();
