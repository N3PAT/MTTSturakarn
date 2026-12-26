<?php
/*
 * vote_pending.php — รายชื่อคนที่ "ยังไม่ได้ทำรายการจริง" (เกณฑ์เดียวกับ admin_votes.php)
 * ตัดออก: ลาออก, โหวตแล้ว, แอดมินบันทึกสถานะให้แล้ว, อยู่เวร, ถูกกักบริเวณ
 */
if (!function_exists('vote_window'))         require_once __DIR__ . '/vote_lib.php';
if (!function_exists('duty_codes_for_date')) require_once __DIR__ . '/duty_core.php';

/** คืน [รหัสนักเรียน => true] ของคนที่ยังค้างในรอบวันที่ $date */
function vote_pending_codes(mysqli $db, string $date): array
{
    $stmt = $db->prepare(
        "SELECT s.student_code FROM students s
          WHERE COALESCE(s.status, '') <> 'resigned'
            AND NOT EXISTS (SELECT 1 FROM weekly_votes v
                             WHERE v.student_code = s.student_code AND v.vote_date = ? AND COALESCE(v.status, '') <> '')
            AND NOT EXISTS (SELECT 1 FROM admin_overrides a
                             WHERE a.student_code = s.student_code AND a.target_date = ? AND COALESCE(a.override_status, '') <> '')");
    $stmt->bind_param('ss', $date, $date);
    $stmt->execute();
    $pending = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $pending[trim((string)$r['student_code'])] = true;
    $stmt->close();

    // อยู่เวร
    foreach (duty_codes_for_date($db, $date) as $code) unset($pending[trim((string)$code)]);

    // กักบริเวณ
    $type  = "(restrict_type = 'restrict' OR restrict_type IS NULL OR restrict_type = '')";
    $byWeek = "? >= DATE(created_at) AND ? <= DATE_ADD(DATE(created_at), INTERVAL weeks_count WEEK)";
    if ($db->query("SHOW COLUMNS FROM restrictions LIKE 'restrict_end_date'")->num_rows > 0) {
        $stmt = $db->prepare("SELECT student_code FROM restrictions WHERE $type AND (
              (restrict_date IS NOT NULL AND restrict_end_date IS NOT NULL AND ? BETWEEN restrict_date AND restrict_end_date)
           OR ((restrict_date IS NULL OR restrict_end_date IS NULL) AND $byWeek))");
        $stmt->bind_param('sss', $date, $date, $date);
    } else {
        $stmt = $db->prepare("SELECT student_code FROM restrictions WHERE $type AND $byWeek");
        $stmt->bind_param('ss', $date, $date);
    }
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) unset($pending[trim((string)$r['student_code'])]);
    $stmt->close();

    return $pending;
}
