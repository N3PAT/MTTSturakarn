<?php
session_start();
require_once 'db.php';
require_once 'vote_lib.php'; // เรียกใช้งานฟังก์ชันกลาง

// ตรวจสอบสิทธิ์ Admin
if (empty($_SESSION['admin_id'])) {
    header("Location: admin_main.php");
    exit();
}

$admin_name = $_SESSION['admin_id'] ?? '';

// ==========================================
// เตรียมคอลัมน์ช่วงวันที่กัก (สร้างให้ถ้ายังไม่มี)
// ==========================================
try {
    $c1 = $conn->query("SHOW COLUMNS FROM restrictions LIKE 'restrict_date'");
    if ($c1 && $c1->num_rows === 0) {
        $conn->query("ALTER TABLE restrictions ADD COLUMN restrict_date DATE NULL DEFAULT NULL AFTER weeks_count");
    }
    $c2 = $conn->query("SHOW COLUMNS FROM restrictions LIKE 'restrict_end_date'");
    if ($c2 && $c2->num_rows === 0) {
        $conn->query("ALTER TABLE restrictions ADD COLUMN restrict_end_date DATE NULL DEFAULT NULL AFTER restrict_date");
    }
} catch (Throwable $e) { error_log('restrict columns: ' . $e->getMessage()); }
$chk_range = $conn->query("SHOW COLUMNS FROM restrictions LIKE 'restrict_end_date'");
$restrict_has_range = ($chk_range && $chk_range->num_rows > 0);

// ลบรายการกักที่เกี่ยวกับวันที่เลือกเท่านั้น (ไม่ลบวันอื่นของคนเดียวกัน)
function delete_restrictions_for_date(mysqli $conn, string $code, string $date, bool $has_range): void
{
    if ($has_range) {
        // รายการเก่า (ไม่มีช่วงวันที่) ลบตามเดิม / รายการใหม่ลบเฉพาะที่กักวันเดียวตรงกับวันนี้
        $stmt = $conn->prepare("DELETE FROM restrictions
            WHERE student_code = ? AND restrict_type = 'restrict'
              AND ((restrict_date IS NULL OR restrict_end_date IS NULL)
                   OR (restrict_date = ? AND restrict_end_date = ?))");
        $stmt->bind_param("sss", $code, $date, $date);
    } else {
        $stmt = $conn->prepare("DELETE FROM restrictions WHERE student_code = ? AND restrict_type = 'restrict'");
        $stmt->bind_param("s", $code);
    }
    $stmt->execute();
    $stmt->close();
}

// ==========================================
// 0. จัดการ การแก้ไขสถานะ (Admin Override)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_status') {
    $target_stu = $_POST['student_code'];
    $target_d = $_POST['target_date'];
    $new_status = $_POST['override_status'];
    $reason = $_POST['override_reason'] ?? '';

    if ($new_status === 'clear') {
        // 1. ยกเลิกการแก้ไข (กลับไปใช้สถานะเดิมของระบบ)
        $stmt_del = $conn->prepare("DELETE FROM admin_overrides WHERE student_code = ? AND target_date = ?");
        $stmt_del->bind_param("ss", $target_stu, $target_d);
        $stmt_del->execute();
        $stmt_del->close();

        // ลบรายชื่อออกจาก restrictions เฉพาะของวันที่เลือก
        delete_restrictions_for_date($conn, $target_stu, $target_d, $restrict_has_range);
    } else {
        // เช็คว่ามีข้อมูลเดิมไหม ถ้ามีให้อัปเดต ถ้าไม่มีให้เพิ่มใหม่ ในตาราง admin_overrides
        $stmt_chk = $conn->prepare("SELECT id FROM admin_overrides WHERE student_code = ? AND target_date = ?");
        $stmt_chk->bind_param("ss", $target_stu, $target_d);
        $stmt_chk->execute();
        $res_chk = $stmt_chk->get_result();
        
        if ($res_chk->num_rows > 0) {
            $stmt_upd = $conn->prepare("UPDATE admin_overrides SET override_status = ?, override_reason = ?, admin_username = ? WHERE student_code = ? AND target_date = ?");
            $stmt_upd->bind_param("sssss", $new_status, $reason, $admin_name, $target_stu, $target_d);
            $stmt_upd->execute();
            $stmt_upd->close();
        } else {
            $stmt_ins = $conn->prepare("INSERT INTO admin_overrides (student_code, target_date, override_status, override_reason, admin_username) VALUES (?, ?, ?, ?, ?)");
            $stmt_ins->bind_param("sssss", $target_stu, $target_d, $new_status, $reason, $admin_name);
            $stmt_ins->execute();
            $stmt_ins->close();
        }
        $stmt_chk->close();

        // จัดการข้อมูลลงตาราง restrictions
        if ($new_status === 'restrict') {
            // เช็คว่ามีรายการกักที่ครอบคลุมวันที่เลือกอยู่แล้วหรือยัง
            if ($restrict_has_range) {
                $stmt_chk_rest = $conn->prepare("SELECT id FROM restrictions
                    WHERE student_code = ? AND restrict_type = 'restrict'
                      AND ((restrict_date IS NOT NULL AND restrict_end_date IS NOT NULL AND ? BETWEEN restrict_date AND restrict_end_date)
                        OR ((restrict_date IS NULL OR restrict_end_date IS NULL)
                            AND ? >= DATE(created_at) AND ? <= DATE_ADD(DATE(created_at), INTERVAL weeks_count WEEK)))
                    LIMIT 1");
                $stmt_chk_rest->bind_param("ssss", $target_stu, $target_d, $target_d, $target_d);
            } else {
                $stmt_chk_rest = $conn->prepare("SELECT id FROM restrictions
                    WHERE student_code = ? AND restrict_type = 'restrict'
                      AND ? >= DATE(created_at) AND ? <= DATE_ADD(DATE(created_at), INTERVAL weeks_count WEEK)
                    LIMIT 1");
                $stmt_chk_rest->bind_param("sss", $target_stu, $target_d, $target_d);
            }
            $stmt_chk_rest->execute();
            $has_cover = $stmt_chk_rest->get_result()->num_rows > 0;
            $stmt_chk_rest->close();

            if (!$has_cover) {
                if ($restrict_has_range) {
                    // กัก 1 วัน ตามวันที่กำลังดูอยู่ (พุธ/ศุกร์)
                    $stmt_ins_rest = $conn->prepare("INSERT INTO restrictions (student_code, weeks_count, restrict_type, restrict_date, restrict_end_date) VALUES (?, 1, 'restrict', ?, ?)");
                    $stmt_ins_rest->bind_param("sss", $target_stu, $target_d, $target_d);
                } else {
                    $stmt_ins_rest = $conn->prepare("INSERT INTO restrictions (student_code, weeks_count, restrict_type) VALUES (?, 1, 'restrict')");
                    $stmt_ins_rest->bind_param("s", $target_stu);
                }
                $stmt_ins_rest->execute();
                $stmt_ins_rest->close();
            }
        } else {
            delete_restrictions_for_date($conn, $target_stu, $target_d, $restrict_has_range);
        }
    }
    
    // Refresh หน้าจอ
    $search_param = isset($_POST['search']) ? "&search=" . urlencode($_POST['search']) : "";
    header("Location: ?target_date=" . $target_d . $search_param);
    exit();
}

// ==========================================
// 1. ระบบคำนวณวันที่ และการตั้งค่าพื้นฐาน
// ==========================================
$window = vote_window($conn);
$default_target_date = $window['target_date'];
$target_date = isset($_GET['target_date']) ? $_GET['target_date'] : $default_target_date;
$search_query = isset($_GET['search']) ? trim($_GET['search']) : '';

// ดึงรายการวันที่ที่มีการโหวตทั้งหมดสำหรับทำ Dropdown
$date_list = [];
try {
    $conn->set_charset("utf8mb4");
    $res_dates = $conn->query("SELECT DISTINCT vote_date FROM weekly_votes ORDER BY vote_date DESC");
    if ($res_dates) {
        while ($row = $res_dates->fetch_assoc()) {
            $date_list[] = $row['vote_date'];
        }
    }
    if (!in_array($target_date, $date_list)) {
        array_unshift($date_list, $target_date);
    }
} catch (Exception $e) {
    error_log("Date fetch error: " . $e->getMessage());
}

// ==========================================
// 2. ดึงข้อมูลนักเรียนและคำนวณเวรด้วย Algorithm เดียวกับฝั่งนักเรียน
// ==========================================
$all_students = [];
$start_date = "2026-07-06"; // วันเริ่มต้นคำนวณเวรหลัก
$skip_resigned_from = "2026-10-31"; // เงื่อนไขข้ามคนลาออก
$restricted_ids = [];
$duty_codes = [];
$students_data = [];
$summary = ['total' => 0, 'home' => 0, 'stay' => 0, 'duty' => 0, 'restrict' => 0, 'unvoted' => 0, 'resigned' => 0];
$stat_keys = ['home', 'stay', 'duty', 'restrict', 'unvoted'];
$group_summary = []; // สรุปยอดแยกตาม ร้อย. > หมวด : [company][platoon] => จำนวนแต่ละสถานะ

try {
    // 2.1 ดึงรายชื่อนักเรียนทั้งหมด (รวมคนลาออก เพื่อรักษาลำดับ id)
    $res_all = $conn->query("SELECT student_code, status FROM students ORDER BY id ASC");
    if ($res_all) {
        while ($row = $res_all->fetch_assoc()) {
            $all_students[] = $row;
        }
    }

    // 2.2 ฟังก์ชันจำลองการสร้างตารางเวรตามวันที่เลือก (ตรงกับฝั่งนักเรียน 100%)
    function getDutyCodesForDate(array $students, string $start_date, string $target_date, string $skip_from, int $per_day = 16): array {
        $total = count($students);
        if ($total === 0) return [];

        $p = 0; 
        $target_ts = strtotime($target_date);
        $start_ts = strtotime($start_date);
        
        if ($target_ts < $start_ts) return [];

        $schedule_for_date = [];
        for ($ts = $start_ts; $ts <= $target_ts; $ts += 86400) {
            $date = date('Y-m-d', $ts);
            $slots = [];
            for ($i = 0; $i < $per_day; $i++) {
                $tries = 0;
                while ($tries < $total) {
                    $s = $students[$p];
                    $p = ($p + 1) % $total;
                    $tries++;
                    $is_resigned = (($s['status'] ?? 'studying') === 'resigned');
                    if ($is_resigned && $date >= $skip_from) continue;
                    $slots[$i] = $s['student_code'];
                    break;
                }
            }
            if ($date === $target_date) {
                $schedule_for_date = $slots;
                break;
            }
        }
        return $schedule_for_date;
    }

    $duty_codes = getDutyCodesForDate($all_students, $start_date, $target_date, $skip_resigned_from, 16);

    // 2.3 ดึงรหัสนักเรียนที่ถูกกักบริเวณในวันที่เลือก (ใช้ช่วงวันที่ ถ้ารายการนั้นมี)
    if ($restrict_has_range) {
        $stmt_rest = $conn->prepare("
            SELECT DISTINCT student_code
            FROM restrictions
            WHERE (restrict_type = 'restrict' OR restrict_type IS NULL OR restrict_type = '')
              AND (
                    (restrict_date IS NOT NULL AND restrict_end_date IS NOT NULL
                      AND ? BETWEEN restrict_date AND restrict_end_date)
                 OR ((restrict_date IS NULL OR restrict_end_date IS NULL)
                      AND ? >= DATE(created_at)
                      AND ? <= DATE_ADD(DATE(created_at), INTERVAL weeks_count WEEK))
              )
        ");
        $stmt_rest->bind_param("sss", $target_date, $target_date, $target_date);
    } else {
        $stmt_rest = $conn->prepare("
            SELECT DISTINCT student_code
            FROM restrictions
            WHERE (restrict_type = 'restrict' OR restrict_type IS NULL OR restrict_type = '')
              AND ? >= DATE(created_at)
              AND ? <= DATE_ADD(DATE(created_at), INTERVAL weeks_count WEEK)
        ");
        $stmt_rest->bind_param("ss", $target_date, $target_date);
    }
    $stmt_rest->execute();
    $res_rest = $stmt_rest->get_result();
    while ($r_row = $res_rest->fetch_assoc()) {
        $restricted_ids[] = $r_row['student_code'];
    }
    $stmt_rest->close();

    // 2.4 ดึงข้อมูลนักเรียนสำหรับแสดงผล (รองรับการค้นหา)
    $sql_students = "
        SELECT s.id, s.student_code, s.prefix, s.first_name, s.last_name, s.platoon, s.company, s.section, s.status,
               v.status AS normal_vote, v.province, v.travel_method, v.return_day, v.created_at,
               a.override_status, a.override_reason, a.admin_username
        FROM students s
        LEFT JOIN weekly_votes v ON s.student_code = v.student_code AND v.vote_date = ?
        LEFT JOIN admin_overrides a ON s.student_code = a.student_code AND a.target_date = ?
    ";
    
    if ($search_query !== '') {
        $sql_students .= " WHERE s.student_code LIKE ? OR s.first_name LIKE ? OR s.last_name LIKE ? ORDER BY s.id ASC";
        $stmt = $conn->prepare($sql_students);
        $search_like = "%{$search_query}%";
        $stmt->bind_param("sssss", $target_date, $target_date, $search_like, $search_like, $search_like);
    } else {
        $sql_students .= " ORDER BY s.id ASC";
        $stmt = $conn->prepare($sql_students);
        $stmt->bind_param("ss", $target_date, $target_date);
    }

    $stmt->execute();
    $res = $stmt->get_result();
    while($row = $res->fetch_assoc()) {
        $students_data[] = $row;
    }
    $stmt->close();

} catch (Exception $e) {
    error_log("Data fetch error: " . $e->getMessage());
}

// ==========================================
// 3. ประมวลผลสถานะและคำนวณยอดรวมภาพรวมทั้งหมด (ไม่จำกัดเฉพาะที่ค้นหา)
// ==========================================
$res_summary_data = $conn->query("
    SELECT s.student_code, s.company, s.platoon, s.status AS student_status, v.status AS normal_vote, a.override_status 
    FROM students s
    LEFT JOIN weekly_votes v ON s.student_code = v.student_code AND v.vote_date = '" . $conn->real_escape_string($target_date) . "'
    LEFT JOIN admin_overrides a ON s.student_code = a.student_code AND a.target_date = '" . $conn->real_escape_string($target_date) . "'
");

if ($res_summary_data) {
    while ($s_row = $res_summary_data->fetch_assoc()) {
        // ผู้ลาออกไม่นับเป็นยอดของหน่วย (ไม่ให้ไปปนอยู่ในช่อง "ยังไม่ทำรายการ")
        if (($s_row['student_status'] ?? '') === 'resigned') {
            $summary['resigned']++;
            continue;
        }

        $code = $s_row['student_code'];
        $final_status = 'unvoted';
        $is_overridden = !empty($s_row['override_status']);

        if ($is_overridden) {
            $final_status = $s_row['override_status'];
        } elseif (in_array($code, $duty_codes)) {
            $final_status = 'duty';
        } elseif (in_array($code, $restricted_ids)) {
            $final_status = 'restrict';
        } elseif (!empty($s_row['normal_vote'])) {
            $final_status = $s_row['normal_vote'];
        }
        if (!in_array($final_status, $stat_keys, true)) {
            $final_status = 'unvoted'; // ค่าที่ไม่รู้จัก นับเป็นยังไม่ทำรายการ เพื่อให้ยอดรวมตรงกันเสมอ
        }

        $summary[$final_status]++;
        $summary['total']++;

        // สรุปยอดแยกตามหมวด (ร้อย. > หมวด)
        $co = trim((string)($s_row['company'] ?? ''));  if ($co === '') $co = '-';
        $pl = trim((string)($s_row['platoon'] ?? ''));  if ($pl === '') $pl = '-';
        if (!isset($group_summary[$co][$pl])) {
            $group_summary[$co][$pl] = array_fill_keys(array_merge(['total'], $stat_keys), 0);
        }
        $group_summary[$co][$pl][$final_status]++;
        $group_summary[$co][$pl]['total']++;
    }
}
ksort($group_summary, SORT_NATURAL);
foreach ($group_summary as &$__pls) { ksort($__pls, SORT_NATURAL); }
unset($__pls);

// ประมวลผลสถานะสำหรับรายการที่จะแสดงผลในหน้าจอ (รวมการค้นหา)
$processed_students = [];
foreach ($students_data as $stu) {
    $code = $stu['student_code'];
    $final_status = 'unvoted';
    $is_overridden = !empty($stu['override_status']);

    if ($is_overridden) {
        $final_status = $stu['override_status'];
    } elseif (in_array($code, $duty_codes)) {
        $final_status = 'duty';
    } elseif (in_array($code, $restricted_ids)) {
        $final_status = 'restrict';
    } elseif (!empty($stu['normal_vote'])) {
        $final_status = $stu['normal_vote'];
    }

    if (($stu['status'] ?? '') === 'resigned') { $final_status = 'resigned'; }
    $stu['final_status'] = $final_status;
    $processed_students[] = $stu;
}

// ==========================================
// 4. ฟังก์ชัน Export CSV
// ==========================================
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $filename = "report_votes_" . date('Ymd', strtotime($target_date)) . ".csv";
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $output = fopen('php://output', 'w');
    fputs($output, "\xEF\xBB\xBF");
    
    fputcsv($output, ['สรุปยอด นชท. ประจำวันที่', date('d/m/Y', strtotime($target_date))]);
    fputcsv($output, ['1. กลับภูมิลำเนา', $summary['home'], 'นาย']);
    fputcsv($output, ['2. ประสงค์อยู่ รร.ชท.', $summary['stay'], 'นาย']);
    fputcsv($output, ['3. เวรรักษาการณ์', $summary['duty'], 'นาย']);
    fputcsv($output, ['4. กักบริเวณ', $summary['restrict'], 'นาย']);
    fputcsv($output, ['5. ยังไม่ทำรายการ', $summary['unvoted'], 'นาย']);
    fputcsv($output, ['รวมทั้งสิ้น', $summary['total'], 'นาย']);
    if ($summary['resigned'] > 0) {
        fputcsv($output, ['(ไม่นับผู้ลาออก)', $summary['resigned'], 'นาย']);
    }
    fputcsv($output, []);

    // สรุปยอดแยกตามหมวด
    fputcsv($output, ['สรุปยอดแต่ละหมวด']);
    fputcsv($output, ['ร้อย.', 'หมวด', 'รวม', 'กลับภูมิลำเนา', 'อยู่ รร.ชท.', 'เวรรักษาการณ์', 'กักบริเวณ', 'ยังไม่ทำรายการ']);
    foreach ($group_summary as $co => $pls) {
        $co_tot = array_fill_keys(array_merge(['total'], $stat_keys), 0);
        foreach ($pls as $pl => $g) {
            fputcsv($output, [$co, $pl, $g['total'], $g['home'], $g['stay'], $g['duty'], $g['restrict'], $g['unvoted']]);
            foreach ($co_tot as $k => $_) { $co_tot[$k] += $g[$k]; }
        }
        fputcsv($output, ["รวมร้อย.$co", '', $co_tot['total'], $co_tot['home'], $co_tot['stay'], $co_tot['duty'], $co_tot['restrict'], $co_tot['unvoted']]);
    }
    fputcsv($output, []); 
    
    fputcsv($output, ['ลำดับ', 'รหัสประจำตัว', 'ชื่อ - นามสกุล', 'หมวด', 'กองร้อย', 'ตอนเรียน', 'สถานะ', 'จังหวัด', 'การเดินทาง', 'หมายเหตุ']);
    
    $res_export = $conn->query("
        SELECT s.student_code, s.prefix, s.first_name, s.last_name, s.platoon, s.company, s.section, 
               s.status AS student_status, v.status AS normal_vote, v.province, v.travel_method,
               a.override_status, a.override_reason, a.admin_username
        FROM students s
        LEFT JOIN weekly_votes v ON s.student_code = v.student_code AND v.vote_date = '" . $conn->real_escape_string($target_date) . "'
        LEFT JOIN admin_overrides a ON s.student_code = a.student_code AND a.target_date = '" . $conn->real_escape_string($target_date) . "'
        ORDER BY s.id ASC
    ");

    $run_no = 1;
    while ($s = $res_export->fetch_assoc()) {
        $code = $s['student_code'];
        $f_status = 'unvoted';
        if (!empty($s['override_status'])) {
            $f_status = $s['override_status'];
        } elseif (in_array($code, $duty_codes)) {
            $f_status = 'duty';
        } elseif (in_array($code, $restricted_ids)) {
            $f_status = 'restrict';
        } elseif (!empty($s['normal_vote'])) {
            $f_status = $s['normal_vote'];
        }

        if (($s['student_status'] ?? '') === 'resigned') { $f_status = 'resigned'; }

        $full_name = trim(($s['prefix'] ?? '') . ($s['first_name'] ?? '') . ' ' . ($s['last_name'] ?? ''));
        $status_th = 'ยังไม่ทำรายการ';
        if ($f_status == 'resigned') $status_th = 'ลาออก';
        if ($f_status == 'home') $status_th = 'กลับภูมิลำเนา';
        if ($f_status == 'stay') $status_th = 'อยู่ รร.ชท.';
        if ($f_status == 'duty') $status_th = 'เวรรักษาการณ์';
        if ($f_status == 'restrict') $status_th = 'กักบริเวณ';

        $note = '';
        if (!empty($s['override_status'])) {
            $note = "Admin แก้ไข (" . $s['admin_username'] . "): " . ($s['override_reason'] ?? '');
        }

        fputcsv($output, [
            $run_no++, $s['student_code'], $full_name, $s['platoon'] ?? '-', $s['company'] ?? '-',
            $s['section'] ?? '-', $status_th, $s['province'] ?? '-', $s['travel_method'] ?? '-', $note
        ]);
    }
    fclose($output);
    exit();
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no" />
  <title>ผลโหวตประสงค์กลับบ้าน - MTTS</title>
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet"/>
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet"/>
  <style>
    :root { --primary: #503896; --bg-color: #f8fafc; --text-dark: #1e293b; --text-gray: #64748b; }
    * { box-sizing: border-box; -webkit-tap-highlight-color: transparent; }
    body { font-family: 'Prompt', sans-serif; background-color: #e2e8f0; margin: 0; display: flex; justify-content: center; user-select: none; }
    .fade-in-up { opacity: 0; transform: translateY(20px); animation: fadeInUp 0.5s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
    @keyframes fadeInUp { to { opacity: 1; transform: translateY(0); } }
    .delay-1 { animation-delay: 0.1s; } .delay-2 { animation-delay: 0.2s; } .delay-3 { animation-delay: 0.3s; }
    .app-container { width: 100%; max-width: 430px; background-color: var(--bg-color); min-height: 100vh; padding-bottom: 100px; box-shadow: 0 0 20px rgba(0,0,0,0.05); position: relative; }
    
    .top-header { display: flex; align-items: center; justify-content: space-between; padding: 20px 24px 10px; background: var(--primary); color: #fff; }
    .header-left { display: flex; align-items: center; gap: 12px; }
    .back-btn { font-size: 1.2rem; color: var(--text-dark); text-decoration: none; display: flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 12px; background: white; box-shadow: 0 2px 8px rgba(0,0,0,0.05); }
    .page-title h1 { font-size: 1.1rem; font-weight: 700; color: #fff; margin: 0; }
    .export-btn { background-color: #10b981; color: white; padding: 8px 12px; border-radius: 10px; font-size: 0.85rem; font-weight: 600; text-decoration: none; display: flex; align-items: center; gap: 6px; box-shadow: 0 2px 8px rgba(16, 185, 129, 0.3); transition: transform 0.1s; }
    .export-btn:active { transform: scale(0.95); }

    .filter-section { margin: 15px 24px 0; }
    .select-wrapper { position: relative; display: flex; align-items: center; margin-bottom: 10px; }
    .select-icon { position: absolute; left: 14px; color: var(--primary); font-size: 1rem; pointer-events: none; }
    .week-select, .search-input { width: 100%; padding: 12px 14px 12px 40px; border-radius: 14px; border: 1px solid #cbd5e1; background-color: white; font-family: 'Prompt', sans-serif; font-size: 0.88rem; font-weight: 500; outline: none; box-shadow: 0 2px 6px rgba(0,0,0,0.03); }
    
    .search-wrapper { position: relative; display: flex; align-items: center; }
    .search-icon { position: absolute; left: 14px; color: #94a3b8; font-size: 1rem; }
    .search-input { padding-left: 40px; }

    .summary-card { background: linear-gradient(135deg, var(--primary), #3d2b78); border-radius: 18px; padding: 20px; margin: 15px 24px 20px; color: white; }
    .summary-card h2 { font-size: 1.1rem; font-weight: 600; margin: 0 0 15px 0; border-bottom: 1px solid rgba(255,255,255,0.1); padding-bottom: 10px;}
    .stats-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
    .stat-item { background: rgba(255,255,255,0.1); padding: 10px 5px; border-radius: 12px; text-align: center; border: 1px solid rgba(255,255,255,0.15); }
    .stat-item h3 { margin: 0; font-size: 1.2rem; font-weight: 700; }
    .stat-item p { margin: 0; font-size: 0.7rem; opacity: 0.8; white-space: nowrap; }

    .section-title { display: flex; align-items: center; gap: 10px; margin: 0 24px 15px; }
    .section-pill { width: 5px; height: 24px; background: var(--primary); border-radius: 4px; }
    .section-title h3 { font-size: 1.1rem; font-weight: 700; color: var(--text-dark); margin: 0; }

    .vote-list { margin: 0 24px 20px; display: flex; flex-direction: column; gap: 12px; }
    .vote-card { background: white; border-radius: 14px; padding: 15px; display: flex; flex-direction: column; gap: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.03); border: 1px solid #f1f5f9; position: relative; overflow: hidden; }
    .vote-header { display: flex; justify-content: space-between; align-items: flex-start; }
    .student-info h4 { margin: 0 0 4px 0; font-size: 0.95rem; font-weight: 600; color: var(--text-dark); }
    .student-info p { margin: 0; font-size: 0.75rem; color: var(--text-gray); }
    
    .status-badge { padding: 4px 10px; border-radius: 8px; font-size: 0.7rem; font-weight: 600; white-space: nowrap; display: inline-block; }
    .status-home { background: #dcfce7; color: #166534; }
    .status-stay { background: #fef3c7; color: #92400e; }
    .status-duty { background: #fee2e2; color: #991b1b; } 
    .status-restrict { background: #ffedd5; color: #c2410c; }
    .status-unvoted { background: #f1f5f9; color: #475569; }
    .status-resigned { background: #e2e8f0; color: #64748b; text-decoration: line-through; }

    .group-card { background: white; border-radius: 18px; padding: 16px 12px; margin: 0 24px 20px; box-shadow: 0 2px 8px rgba(0,0,0,0.04); border: 1px solid #f1f5f9; }
    .group-card h2 { font-size: 1rem; font-weight: 600; margin: 0 4px 10px; color: var(--text-dark); }
    .group-co { font-size: 0.8rem; font-weight: 600; color: var(--primary); margin: 12px 4px 6px; }
    .group-table { width: 100%; border-collapse: collapse; font-size: 0.78rem; text-align: center; }
    .group-table th { font-weight: 600; font-size: 0.68rem; color: var(--text-gray); padding: 6px 2px; border-bottom: 1px solid #e2e8f0; white-space: nowrap; }
    .group-table td { padding: 7px 2px; border-bottom: 1px solid #f1f5f9; color: var(--text-dark); }
    .group-table td:first-child, .group-table th:first-child { text-align: left; padding-left: 4px; }
    .group-table tr.sub td { font-weight: 700; background: #f8fafc; border-bottom: none; }
    .group-table .c-home { color: #16a34a; } .group-table .c-stay { color: #ca8a04; } .group-table .c-duty { color: #dc2626; }
    .group-table .c-restrict { color: #ea580c; } .group-table .c-unvoted { color: #64748b; }
    .group-note { font-size: 0.7rem; color: var(--text-gray); margin: 10px 4px 0; }
    
    .vote-details { font-size: 0.8rem; color: #475569; background: #f8fafc; padding: 10px; border-radius: 8px; display: flex; flex-direction: column; gap: 4px; }
    .override-note { font-size: 0.75rem; color: #ea580c; background: #fff7ed; padding: 6px 10px; border-radius: 6px; border-left: 3px solid #ea580c; margin-top: 5px; }

    .edit-btn { border: none; background: #f1f5f9; color: #64748b; padding: 5px 8px; border-radius: 6px; font-size: 0.7rem; font-family: 'Prompt'; cursor: pointer; transition: 0.2s; margin-top: 5px; width: 100%;}
    .edit-btn:hover { background: #e2e8f0; color: #0f172a; }

    .bottom-nav { position: fixed; bottom: 0; width: 100%; max-width: 430px; left: 50%; transform: translateX(-50%); height: 70px; background: var(--primary); border-top-left-radius: 25px; border-top-right-radius: 25px; display: flex; justify-content: space-around; align-items: center; box-shadow: 0 -5px 20px rgba(0,0,0,0.03); padding: 0 10px; z-index: 1000; }
    .nav-link { display: flex; flex-direction: column; align-items: center; text-decoration: none; color: rgba(255,255,255,0.6); font-size: 0.7rem; font-weight: 600; width: 30%; gap: 4px; }
    .nav-link.active { color: #fff; }
    .nav-link i { font-size: 1.3rem; }

    .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 2000; justify-content: center; align-items: center; }
    .modal-content { background: white; width: 90%; max-width: 380px; border-radius: 16px; padding: 20px; font-family: 'Prompt', sans-serif; position: relative; animation: fadeInUp 0.3s ease; }
    .modal-close { position: absolute; top: 15px; right: 20px; font-size: 1.2rem; color: #94a3b8; cursor: pointer; }
    .modal-title { font-size: 1.1rem; font-weight: 600; margin-bottom: 15px; color: var(--primary); }
    .form-group { margin-bottom: 12px; }
    .form-group label { display: block; font-size: 0.85rem; margin-bottom: 5px; color: var(--text-dark); font-weight: 500; }
    .form-control { width: 100%; padding: 10px; border-radius: 8px; border: 1px solid #cbd5e1; font-family: 'Prompt'; font-size: 0.9rem; outline: none; }
    .btn-submit { width: 100%; padding: 12px; background: var(--primary); color: white; border: none; border-radius: 8px; font-family: 'Prompt'; font-weight: 600; font-size: 1rem; cursor: pointer; margin-top: 10px;}
  </style>
</head>
<body>

  <div class="app-container">
    <div class="top-header fade-in-up delay-1">
      <div class="header-left">
        <a href="turakarn.php" class="back-btn" style="color:#1e293b;"><i class="fas fa-chevron-left"></i></a>
        <div class="page-title">
          <h1>ผลการทำรายการ</h1>
        </div>
      </div>
      <a href="?export=csv&target_date=<?= $target_date ?>&search=<?= urlencode($search_query) ?>" class="export-btn"><i class="fas fa-file-excel"></i> CSV</a>
    </div>

    <!-- Filter เลือกวันที่ และ ช่องค้นหา -->
    <div class="filter-section fade-in-up delay-2">
      <form method="GET" action="" id="filterForm">
        <div class="select-wrapper">
          <i class="fas fa-calendar-alt select-icon"></i>
          <select name="target_date" onchange="document.getElementById('filterForm').submit()" class="week-select" style="background-image: none;">
            <?php foreach ($date_list as $d): ?>
              <?php $is_selected = ($d === $target_date) ? 'selected' : ''; ?>
              <option value="<?= $d ?>" <?= $is_selected ?>>
                ประจำ<?= thai_day_name($d) ?>ที่ <?= date('d/m/Y', strtotime($d)) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        
        <div class="search-wrapper">
          <i class="fas fa-search search-icon"></i>
          <input type="text" name="search" class="search-input" placeholder="ค้นหา รหัส, ชื่อ หรือ นามสกุล..." value="<?= htmlspecialchars($search_query) ?>">
        </div>
        <button type="submit" style="display:none;">ค้นหา</button>
      </form>
    </div>

    <!-- Summary Card -->
    <div class="summary-card fade-in-up delay-2">
      <h2>นักเรียนทั้งหมด <?= $summary['total'] ?> นาย<?php if ($summary['resigned'] > 0): ?> <span style="font-size:0.7rem; font-weight:400; opacity:0.8;">(ไม่นับผู้ลาออก <?= $summary['resigned'] ?> นาย)</span><?php endif; ?></h2>
      <div class="stats-grid">
        <div class="stat-item"><h3 style="color: #4ade80;"><?= $summary['home'] ?></h3><p>กลับบ้าน</p></div>
        <div class="stat-item"><h3 style="color: #facc15;"><?= $summary['stay'] ?></h3><p>อยู่ รร.</p></div>
        <div class="stat-item"><h3 style="color: #f87171;"><?= $summary['duty'] ?></h3><p>เข้าเวร</p></div>
        <div class="stat-item"><h3 style="color: #fb923c;"><?= $summary['restrict'] ?></h3><p>กักบริเวณ</p></div>
        <div class="stat-item" style="grid-column: span 2;"><h3 style="color: #cbd5e1;"><?= $summary['unvoted'] ?></h3><p>ยังไม่ทำรายการ</p></div>
      </div>
    </div>


    <!-- สรุปยอดแต่ละหมวด -->
    <div class="group-card fade-in-up delay-2">
      <h2>สรุปยอดแต่ละหมวด</h2>
      <?php if (empty($group_summary)): ?>
        <div class="group-note">ไม่มีข้อมูล</div>
      <?php else: ?>
        <?php foreach ($group_summary as $co => $pls): ?>
          <?php $co_tot = array_fill_keys(array_merge(['total'], $stat_keys), 0); ?>
          <div class="group-co">ร้อย. <?= htmlspecialchars((string)$co) ?></div>
          <table class="group-table">
            <thead>
              <tr><th>หมวด</th><th>รวม</th><th>บ้าน</th><th>อยู่</th><th>เวร</th><th>กัก</th><th>ยังไม่</th></tr>
            </thead>
            <tbody>
              <?php foreach ($pls as $pl => $g): ?>
                <?php foreach ($co_tot as $k => $_) { $co_tot[$k] += $g[$k]; } ?>
                <tr>
                  <td>หมวด <?= htmlspecialchars((string)$pl) ?></td>
                  <td><b><?= $g['total'] ?></b></td>
                  <td class="c-home"><?= $g['home'] ?></td>
                  <td class="c-stay"><?= $g['stay'] ?></td>
                  <td class="c-duty"><?= $g['duty'] ?></td>
                  <td class="c-restrict"><?= $g['restrict'] ?></td>
                  <td class="c-unvoted"><?= $g['unvoted'] ?></td>
                </tr>
              <?php endforeach; ?>
              <tr class="sub">
                <td>รวมร้อย. <?= htmlspecialchars((string)$co) ?></td>
                <td><?= $co_tot['total'] ?></td>
                <td class="c-home"><?= $co_tot['home'] ?></td>
                <td class="c-stay"><?= $co_tot['stay'] ?></td>
                <td class="c-duty"><?= $co_tot['duty'] ?></td>
                <td class="c-restrict"><?= $co_tot['restrict'] ?></td>
                <td class="c-unvoted"><?= $co_tot['unvoted'] ?></td>
              </tr>
            </tbody>
          </table>
        <?php endforeach; ?>
        <div class="group-note">บ้าน = กลับภูมิลำเนา · อยู่ = อยู่ รร.ชท. · เวร = เวรรักษาการณ์ · กัก = กักบริเวณ · ยังไม่ = ยังไม่ทำรายการ</div>
      <?php endif; ?>
    </div>

    <div class="section-title fade-in-up delay-3">
      <div class="section-pill"></div>
      <h3>รายชื่อนักเรียน</h3>
    </div>

    <div class="vote-list fade-in-up delay-3">
      <?php if (empty($processed_students)): ?>
        <div style="text-align:center; color:#64748b; font-size:0.9rem; padding: 20px;">
          ไม่พบข้อมูลที่ค้นหา
        </div>
      <?php else: ?>
        <?php foreach ($processed_students as $s): ?>
          <?php 
            $full_name = (!empty($s['first_name'])) ? trim(($s['prefix'] ?? '').$s['first_name'].' '.$s['last_name']) : 'ไม่พบชื่อ';
            $unit = (!empty($s['company']) ? 'ร้อย.'.$s['company'] : '') . (!empty($s['platoon']) ? ' หมวด '.$s['platoon'] : '');
            
            $status_th = 'ยังไม่ทำรายการ';
            $badge_class = 'status-unvoted';
            
            if ($s['final_status'] === 'home') { $status_th = 'กลับบ้าน'; $badge_class = 'status-home'; }
            if ($s['final_status'] === 'stay') { $status_th = 'อยู่ รร.'; $badge_class = 'status-stay'; }
            if ($s['final_status'] === 'duty') { $status_th = 'เข้าเวร'; $badge_class = 'status-duty'; }
            if ($s['final_status'] === 'restrict') { $status_th = 'กักบริเวณ'; $badge_class = 'status-restrict'; }
            if ($s['final_status'] === 'resigned') { $status_th = 'ลาออก'; $badge_class = 'status-resigned'; }
          ?>
          <div class="vote-card">
            <div class="vote-header">
              <div class="student-info">
                <h4><?= htmlspecialchars($full_name) ?></h4>
                <p><?= htmlspecialchars($unit) ?> | รหัส: <?= htmlspecialchars($s['student_code']) ?></p>
              </div>
              <div style="text-align: right;">
                <div class="status-badge <?= $badge_class ?>"><?= htmlspecialchars($status_th) ?></div>
                <button type="button" class="edit-btn" onclick="openEditModal('<?= $s['student_code'] ?>', '<?= htmlspecialchars($full_name) ?>', '<?= $s['override_status'] ?? '' ?>', '<?= htmlspecialchars($s['override_reason'] ?? '') ?>')">
                  <i class="fas fa-cog"></i> แก้ไข
                </button>
              </div>
            </div>
            
            <?php if (!empty($s['override_status'])): ?>
              <div class="override-note">
                <i class="fas fa-exclamation-circle"></i> แก้ไขโดย <?= htmlspecialchars($s['admin_username']) ?>: <?= htmlspecialchars($s['override_reason'] ?? 'ไม่ระบุเหตุผล') ?>
              </div>
            <?php endif; ?>

            <?php if ($s['final_status'] === 'home' && !empty($s['normal_vote'])): ?>
            <div class="vote-details">
              <div><i class="fas fa-map-marker-alt" style="color:#ef4444; width:16px;"></i> <b>จังหวัด:</b> <?= htmlspecialchars($s['province'] ?? '-') ?></div>
              <div><i class="fas fa-bus" style="color:#3b82f6; width:16px;"></i> <b>การเดินทาง:</b> <?= htmlspecialchars($s['travel_method'] ?? '-') ?></div>
            </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <!-- Bottom Navigation -->
    <div class="bottom-nav">
      <a href="admin_main.php" class="nav-link">
        <i class="fas fa-home"></i> <span>หน้าหลัก</span>
      </a>
      <a href="admin_votes.php" class="nav-link active">
        <i class="fas fa-list-alt"></i> <span>สถานะ นชท.</span>
      </a>
    </div>
  </div>

  <!-- Modal แก้ไขสถานะ -->
  <div class="modal-overlay" id="editModal">
    <div class="modal-content">
      <i class="fas fa-times modal-close" onclick="closeEditModal()"></i>
      <div class="modal-title">แก้ไขสถานะ นชท.</div>
      
      <form method="POST" action="">
        <input type="hidden" name="action" value="edit_status">
        <input type="hidden" name="student_code" id="modal_student_code">
        <input type="hidden" name="target_date" value="<?= htmlspecialchars($target_date) ?>">
        <input type="hidden" name="search" value="<?= htmlspecialchars($search_query) ?>">
        
        <div class="form-group">
          <label>ชื่อนักเรียน:</label>
          <input type="text" id="modal_student_name" class="form-control" readonly style="background: #f1f5f9; color:#64748b;">
        </div>
        
        <div class="form-group">
          <label>เลือกสถานะบังคับ (Override):</label>
          <select name="override_status" id="modal_override_status" class="form-control" required>
            <option value="clear">-- ยกเลิกการบังคับ (ใช้ค่าปกติ) --</option>
            <option value="home">กลับภูมิลำเนา</option>
            <option value="stay">ประสงค์อยู่ รร.ชท.</option>
            <option value="restrict">กักบริเวณ</option>
            <option value="duty">เวรรักษาการณ์</option>
          </select>
        </div>

        <div class="form-group">
          <label>หมายเหตุ / เหตุผล:</label>
          <input type="text" name="override_reason" id="modal_override_reason" class="form-control" placeholder="ระบุเหตุผล (ถ้ามี)...">
        </div>

        <button type="submit" class="btn-submit">บันทึกข้อมูล</button>
      </form>
    </div>
  </div>

  <script>
    function openEditModal(code, name, status, reason) {
      document.getElementById('modal_student_code').value = code;
      document.getElementById('modal_student_name').value = name + ' (รหัส: ' + code + ')';
      
      let statusSelect = document.getElementById('modal_override_status');
      statusSelect.value = status ? status : 'clear';
      
      document.getElementById('modal_override_reason').value = reason;
      document.getElementById('editModal').style.display = 'flex';
    }

    function closeEditModal() {
      document.getElementById('editModal').style.display = 'none';
    }
  </script>
</body>
</html>
