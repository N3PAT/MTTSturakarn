<?php
/**
 * admin_fitness.php — อัปโหลดผลทดสอบสมรรถภาพร่างกาย (แอดมิน)
 *   - เลือกไฟล์ Excel (.xlsx) -> แปลงในเบราว์เซอร์ -> ดูตัวอย่าง -> ระบุ "ครั้งที่" -> นำเข้า
 *   - ครั้งที่ซ้ำ: ถามยืนยันก่อน แล้วแทนที่ข้อมูลเดิมของครั้งนั้น
 *   - ดูอันดับ/กราฟสรุปของแต่ละครั้ง, ส่งออก CSV, ลบทั้งครั้ง
 * ต้องรัน fitness_setup.sql ก่อน
 */
date_default_timezone_set('Asia/Bangkok');
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/* ===================== ตั้งค่าแอดมิน (ให้ตรงกับ admin_polls.php / ระบบเดิมของคุณ) ===================== */
const ADMIN_LOGIN_URL = 'admin_login.php';
const ADMIN_SESSION_KEYS = ['admin_id', 'admin_username', 'admin_user', 'admin', 'admin_logged_in', 'is_admin'];

function admin_identity(): ?string
{
    foreach (ADMIN_SESSION_KEYS as $k) {
        if (!empty($_SESSION[$k])) {
            $v = $_SESSION[$k];
            return (is_scalar($v) && $v !== true) ? substr((string)$v, 0, 50) : 'admin';
        }
    }
    return null;
}

$admin = admin_identity();
if ($admin === null) {
    header('Location: ' . ADMIN_LOGIN_URL);
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = (string)$_SESSION['csrf_token'];
$conn->set_charset('utf8mb4');

const FIT_MAX_ROWS = 2000;
$STATUS_LABEL = ['tested' => 'ทดสอบแล้ว', 'absent' => 'ไม่ได้ทดสอบ', 'resigned' => 'ลาออก'];

/* ===================== ฟังก์ชันช่วย ===================== */
function h($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function th_date(?string $d): string
{
    if (!$d) return '';
    $ts = strtotime($d);
    if (!$ts) return '';
    $m = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    return date('j', $ts) . ' ' . $m[(int)date('n', $ts)] . ' ' . ((int)date('Y', $ts) + 543);
}

function mmss($sec): string
{
    if ($sec === null || $sec === '') return '–';
    $sec = (int)$sec;
    return floor($sec / 60) . ':' . str_pad((string)($sec % 60), 2, '0', STR_PAD_LEFT);
}

function csv_safe(string $s): string
{
    return ($s !== '' && strpos("=+-@\t\r", $s[0]) !== false) ? "'" . $s : $s;
}

function cut(string $s, int $n): string
{
    return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n);
}

function json_out(array $d, int $http = 200): void
{
    while (ob_get_level()) { ob_end_clean(); }
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

function fit_int($v, int $min, int $max): ?int
{
    if ($v === null || $v === '' || !is_numeric($v)) return null;
    $n = (int)round((float)$v);
    return ($n < $min || $n > $max) ? null : $n;
}

/* ===================== นำเข้าข้อมูล (JSON จากเบราว์เซอร์) ===================== */
function fit_import(mysqli $conn, string $by, string $csrf): void
{
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 4000000) {
        json_out(['ok' => false, 'message' => 'ข้อมูลใหญ่เกินไป'], 413);
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) json_out(['ok' => false, 'message' => 'รูปแบบข้อมูลไม่ถูกต้อง'], 400);

    if (!hash_equals($csrf, (string)($d['csrf'] ?? ''))) {
        json_out(['ok' => false, 'message' => 'เซสชันไม่ถูกต้อง กรุณารีเฟรชหน้าเว็บแล้วลองใหม่'], 403);
    }

    $round_no = fit_int($d['round_no'] ?? null, 1, 999);
    if ($round_no === null) json_out(['ok' => false, 'message' => 'กรุณาระบุ "ครั้งที่" เป็นตัวเลข 1–999']);

    $title = cut(trim((string)($d['title'] ?? '')), 100);
    $title_db = $title === '' ? null : $title;

    $date_raw = trim((string)($d['test_date'] ?? ''));
    $date_db = null;
    if ($date_raw !== '') {
        $dt = DateTime::createFromFormat('Y-m-d', $date_raw);
        if (!$dt || $dt->format('Y-m-d') !== $date_raw) json_out(['ok' => false, 'message' => 'รูปแบบวันที่ทดสอบไม่ถูกต้อง']);
        $date_db = $date_raw;
    }

    $replace = !empty($d['replace']);
    $rows = $d['rows'] ?? null;
    if (!is_array($rows) || !$rows) json_out(['ok' => false, 'message' => 'ไม่พบข้อมูลรายชื่อในไฟล์']);
    if (count($rows) > FIT_MAX_ROWS) json_out(['ok' => false, 'message' => 'จำนวนแถวเกิน ' . FIT_MAX_ROWS . ' แถว']);

    // ล้างข้อมูลแต่ละแถว
    $clean = [];
    $dups = 0;
    foreach ($rows as $r) {
        if (!is_array($r)) continue;
        $code = trim((string)($r['code'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/', $code)) continue;

        $status = (string)($r['status'] ?? 'tested');
        if (!in_array($status, ['tested', 'absent', 'resigned'], true)) $status = 'tested';

        $sp  = fit_int($r['sp'] ?? null, 0, 100)  ?? 0;
        $spu = fit_int($r['spu'] ?? null, 0, 100) ?? 0;
        $ss  = fit_int($r['ss'] ?? null, 0, 100)  ?? 0;
        $sr  = fit_int($r['sr'] ?? null, 0, 100)  ?? 0;
        $total = fit_int($r['total'] ?? null, 0, 400);
        if ($total === null) $total = $sp + $spu + $ss + $sr;

        if (isset($clean[$code])) $dups++;
        $clean[$code] = [
            'code'     => $code,
            'name'     => cut(trim((string)($r['name'] ?? '')), 150),
            'platoon'  => fit_int($r['platoon'] ?? null, 0, 99),
            'company'  => fit_int($r['company'] ?? null, 0, 99),
            'age'      => fit_int($r['age'] ?? null, 0, 99),
            'pullups'  => fit_int($r['pullups'] ?? null, 0, 999),
            'pushups'  => fit_int($r['pushups'] ?? null, 0, 999),
            'situps'   => fit_int($r['situps'] ?? null, 0, 999),
            'run_sec'  => fit_int($r['run_sec'] ?? null, 1, 5999),
            'sp' => $sp, 'spu' => $spu, 'ss' => $ss, 'sr' => $sr, 'total' => $total,
            'status'   => $status,
            'note'     => cut(trim((string)($r['note'] ?? '')), 100),
        ];
    }
    if (!$clean) json_out(['ok' => false, 'message' => 'ไม่พบแถวที่มีรหัสนักเรียนถูกต้อง']);

    try {
        $st = $conn->prepare('SELECT id FROM fitness_rounds WHERE round_no = ? LIMIT 1');
        $st->bind_param('i', $round_no);
        $st->execute();
        $existing = $st->get_result()->fetch_assoc();
        $st->close();

        if ($existing && !$replace) {
            json_out(['ok' => false, 'exists' => true, 'message' => 'ครั้งที่ ' . $round_no . ' มีข้อมูลอยู่แล้ว']);
        }

        $conn->begin_transaction();
        try {
            if ($existing) {
                $round_id = (int)$existing['id'];
                $st = $conn->prepare('DELETE FROM fitness_results WHERE round_id = ?');
                $st->bind_param('i', $round_id);
                $st->execute();
                $st->close();
                $st = $conn->prepare('UPDATE fitness_rounds SET title = ?, test_date = ?, created_by = ? WHERE id = ?');
                $st->bind_param('sssi', $title_db, $date_db, $by, $round_id);
                $st->execute();
                $st->close();
            } else {
                $st = $conn->prepare('INSERT INTO fitness_rounds (round_no, title, test_date, created_by) VALUES (?, ?, ?, ?)');
                $st->bind_param('isss', $round_no, $title_db, $date_db, $by);
                $st->execute();
                $round_id = (int)$conn->insert_id;
                $st->close();
            }

            $st = $conn->prepare(
                'INSERT INTO fitness_results
                   (round_id, student_code, full_name, platoon, company, age, pullups, pushups, situps, run_sec,
                    score_pullup, score_pushup, score_situp, score_run, total_score, status, note)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $counts = ['tested' => 0, 'absent' => 0, 'resigned' => 0];
            foreach ($clean as $c) {
                $name_db = $c['name'] === '' ? null : $c['name'];
                $note_db = $c['note'] === '' ? null : $c['note'];
                $st->bind_param(
                    'iss' . str_repeat('i', 12) . 'ss',
                    $round_id, $c['code'], $name_db, $c['platoon'], $c['company'], $c['age'],
                    $c['pullups'], $c['pushups'], $c['situps'], $c['run_sec'],
                    $c['sp'], $c['spu'], $c['ss'], $c['sr'], $c['total'], $c['status'], $note_db
                );
                $st->execute();
                $counts[$c['status']]++;
            }
            $st->close();
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        // รหัสที่ไม่มีในตาราง students (นักเรียนกลุ่มนี้จะล็อกอินดูผลไม่ได้)
        $unmatched = [];
        $st = $conn->prepare(
            'SELECT r.student_code FROM fitness_results r
               LEFT JOIN students s ON s.student_code = r.student_code
              WHERE r.round_id = ? AND s.student_code IS NULL ORDER BY r.student_code LIMIT 30'
        );
        $st->bind_param('i', $round_id);
        $st->execute();
        $rs = $st->get_result();
        while ($x = $rs->fetch_assoc()) { $unmatched[] = $x['student_code']; }
        $st->close();

        $st = $conn->prepare(
            'SELECT COUNT(*) AS c FROM fitness_results r
               LEFT JOIN students s ON s.student_code = r.student_code
              WHERE r.round_id = ? AND s.student_code IS NULL'
        );
        $st->bind_param('i', $round_id);
        $st->execute();
        $unmatched_total = (int)$st->get_result()->fetch_assoc()['c'];
        $st->close();

        json_out([
            'ok' => true, 'round_id' => $round_id, 'round_no' => $round_no, 'replaced' => (bool)$existing,
            'inserted' => count($clean), 'tested' => $counts['tested'], 'absent' => $counts['absent'], 'resigned' => $counts['resigned'],
            'duplicates' => $dups, 'unmatched_total' => $unmatched_total, 'unmatched' => $unmatched,
        ]);
    } catch (Throwable $e) {
        error_log('admin_fitness import: ' . $e->getMessage());
        json_out(['ok' => false, 'message' => 'ระบบขัดข้อง นำเข้าไม่สำเร็จ (ถ้าเพิ่งติดตั้ง ให้ตรวจว่ารัน fitness_setup.sql แล้ว)'], 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'import') {
    fit_import($conn, $admin, $csrf);
}

/* ===================== ลบทั้งครั้ง (ฟอร์มปกติ) ===================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $res = ['ok' => false, 'message' => 'คำสั่งไม่ถูกต้อง'];
    $tok = (string)($_POST['csrf_token'] ?? '');
    if ($tok === '' || !hash_equals($csrf, $tok)) {
        $res = ['ok' => false, 'message' => 'เซสชันไม่ถูกต้อง กรุณารีเฟรชหน้าเว็บแล้วลองใหม่'];
    } elseif (($_POST['action'] ?? '') === 'delete_round') {
        try {
            $id = (int)($_POST['id'] ?? 0);
            $conn->begin_transaction();
            $st = $conn->prepare('DELETE FROM fitness_results WHERE round_id = ?');
            $st->bind_param('i', $id);
            $st->execute();
            $st->close();
            $st = $conn->prepare('DELETE FROM fitness_rounds WHERE id = ?');
            $st->bind_param('i', $id);
            $st->execute();
            $st->close();
            $conn->commit();
            $res = ['ok' => true, 'message' => 'ลบข้อมูลทั้งครั้งแล้ว'];
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('admin_fitness delete: ' . $e->getMessage());
            $res = ['ok' => false, 'message' => 'ลบไม่สำเร็จ'];
        }
    }
    $_SESSION['flash_fit'] = $res;
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}
$flash = $_SESSION['flash_fit'] ?? null;
unset($_SESSION['flash_fit']);

/* ===================== ดึงรายการครั้งทั้งหมด ===================== */
$rounds = [];
$load_error = false;
try {
    $rs = $conn->query(
        "SELECT fr.id, fr.round_no, fr.title, fr.test_date, fr.created_at,
                COUNT(r.id) AS n,
                COALESCE(SUM(r.status = 'tested'), 0) AS n_tested,
                COALESCE(SUM(r.status = 'absent'), 0) AS n_absent,
                COALESCE(SUM(r.status = 'resigned'), 0) AS n_resigned,
                AVG(CASE WHEN r.status = 'tested' THEN r.total_score END) AS avg_total
           FROM fitness_rounds fr LEFT JOIN fitness_results r ON r.round_id = fr.id
          GROUP BY fr.id, fr.round_no, fr.title, fr.test_date, fr.created_at
          ORDER BY fr.round_no DESC"
    );
    while ($x = $rs->fetch_assoc()) { $rounds[] = $x; }
} catch (Throwable $e) {
    error_log('admin_fitness load: ' . $e->getMessage());
    $load_error = true;
}
$next_no = 1;
foreach ($rounds as $r) { if ((int)$r['round_no'] >= $next_no) $next_no = (int)$r['round_no'] + 1; }
$rounds_js = array_map(function ($r) { return ['no' => (int)$r['round_no'], 'n' => (int)$r['n']]; }, $rounds);

/* ===================== ส่งออก CSV ===================== */
function load_round_rows(mysqli $conn, int $round_id): array
{
    $st = $conn->prepare(
        "SELECT student_code, full_name, platoon, company, age, pullups, pushups, situps, run_sec,
                score_pullup, score_pushup, score_situp, score_run, total_score, status, note
           FROM fitness_results WHERE round_id = ?
          ORDER BY (status = 'tested') DESC, total_score DESC, full_name ASC, student_code ASC"
    );
    $st->bind_param('i', $round_id);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    // อันดับแบบเท่ากันได้ที่เดียวกัน (เฉพาะคนที่ทดสอบ)
    $pos = 0; $rank = 0; $prev = null;
    foreach ($rows as &$r) {
        if ($r['status'] === 'tested') {
            $pos++;
            if ($prev === null || (int)$r['total_score'] !== $prev) { $rank = $pos; $prev = (int)$r['total_score']; }
            $r['rank'] = $rank;
        } else {
            $r['rank'] = null;
        }
    }
    unset($r);
    return $rows;
}

if (($_GET['action'] ?? '') === 'export') {
    $rid = (int)($_GET['round'] ?? 0);
    try {
        $st = $conn->prepare('SELECT round_no, title, test_date FROM fitness_rounds WHERE id = ? LIMIT 1');
        $st->bind_param('i', $rid);
        $st->execute();
        $fr = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$fr) { http_response_code(404); exit('ไม่พบข้อมูล'); }

        $rows = load_round_rows($conn, $rid);
        while (ob_get_level()) { ob_end_clean(); }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="fitness_round' . (int)$fr['round_no'] . '_' . date('Ymd') . '.csv"');
        header('Cache-Control: no-store');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        fputcsv($out, ['ครั้งที่', 'อันดับ', 'รหัส', 'ชื่อ-สกุล', 'หมวด', 'ร้อย', 'อายุ', 'ดึงข้อ', 'ดันพื้น', 'ลุก-นั่ง', 'วิ่ง 2 กม.', 'คะแนนดึงข้อ', 'คะแนนดันพื้น', 'คะแนนลุกนั่ง', 'คะแนนวิ่ง', 'คะแนนรวม', 'สถานะ', 'หมายเหตุ'], ',', '"', '\\');
        foreach ($rows as $r) {
            fputcsv($out, [
                $fr['round_no'], $r['rank'] ?? '', csv_safe((string)$r['student_code']), csv_safe((string)$r['full_name']),
                $r['platoon'], $r['company'], $r['age'], $r['pullups'], $r['pushups'], $r['situps'],
                $r['run_sec'] === null ? '' : mmss($r['run_sec']),
                $r['score_pullup'], $r['score_pushup'], $r['score_situp'], $r['score_run'], $r['total_score'],
                $STATUS_LABEL[$r['status']] ?? $r['status'], csv_safe((string)$r['note']),
            ], ',', '"', '\\');
        }
        fclose($out);
    } catch (Throwable $e) {
        error_log('admin_fitness export: ' . $e->getMessage());
        http_response_code(500);
        echo 'ส่งออกไม่สำเร็จ';
    }
    exit;
}

/* ===================== รายละเอียดของครั้งที่เลือก ===================== */
$detail = null;
$detail_rows = [];
$chart = null;
$sel = (int)($_GET['round'] ?? 0);
if ($sel > 0 && !$load_error) {
    foreach ($rounds as $r) { if ((int)$r['id'] === $sel) { $detail = $r; break; } }
    if ($detail) {
        try {
            $detail_rows = load_round_rows($conn, $sel);
            $bands = ['0–99' => 0, '100–199' => 0, '200–249' => 0, '250–299' => 0, '300–349' => 0, '350–400' => 0];
            $sum = ['pull' => 0, 'push' => 0, 'sit' => 0, 'run' => 0];
            $nt = 0;
            foreach ($detail_rows as $r) {
                if ($r['status'] !== 'tested') continue;
                $nt++;
                $t = (int)$r['total_score'];
                if ($t < 100) $bands['0–99']++;
                elseif ($t < 200) $bands['100–199']++;
                elseif ($t < 250) $bands['200–249']++;
                elseif ($t < 300) $bands['250–299']++;
                elseif ($t < 350) $bands['300–349']++;
                else $bands['350–400']++;
                $sum['pull'] += (int)$r['score_pullup'];
                $sum['push'] += (int)$r['score_pushup'];
                $sum['sit']  += (int)$r['score_situp'];
                $sum['run']  += (int)$r['score_run'];
            }
            $chart = [
                'bands' => ['labels' => array_keys($bands), 'data' => array_values($bands)],
                'avg'   => ['labels' => ['ดึงข้อ', 'ดันพื้น', 'ลุก-นั่ง', 'วิ่ง 2 กม.'],
                            'data'   => $nt > 0 ? [round($sum['pull'] / $nt, 1), round($sum['push'] / $nt, 1), round($sum['sit'] / $nt, 1), round($sum['run'] / $nt, 1)] : [0, 0, 0, 0]],
            ];
        } catch (Throwable $e) {
            error_log('admin_fitness detail: ' . $e->getMessage());
        }
    }
}
$json_flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
header('Cache-Control: no-cache, no-store, must-revalidate');
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#503896">
  <title>สมรรถภาพร่างกาย - จัดการ - MTTS</title>
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet"/>
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet"/>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>

  <style>
    :root{--primary:#503896;--primary-dark:#3d2b78;--bg:#f2f3f8;--ink:#1c1b29;--mute:#6b7280;--line:#eef0f5;--ok:#15803d;--bad:#b91c1c;--g:16px;--st:env(safe-area-inset-top,0px);--sb:env(safe-area-inset-bottom,0px);--shadow:0 1px 2px rgba(20,20,43,.04),0 2px 8px rgba(20,20,43,.04)}
    *{box-sizing:border-box;-webkit-tap-highlight-color:transparent;margin:0;padding:0}
    html{-webkit-text-size-adjust:100%}
    body{font-family:'Prompt',sans-serif;background:#d9dce6;color:var(--ink);display:flex;justify-content:center;min-height:100vh;-webkit-font-smoothing:antialiased}
    .app{width:100%;max-width:760px;min-height:100vh;background:var(--bg);padding-bottom:calc(32px + var(--sb))}
    @media(min-width:761px){.app{box-shadow:0 0 40px rgba(15,23,42,.14)}}

    .top{position:sticky;top:0;z-index:40;display:flex;align-items:center;gap:12px;padding:calc(10px + var(--st)) var(--g) 10px;background:rgba(80,56,150,.94);-webkit-backdrop-filter:saturate(180%) blur(14px);backdrop-filter:saturate(180%) blur(14px);color:#fff}
    .back{display:flex;align-items:center;justify-content:center;flex:none;width:40px;height:40px;border-radius:50%;background:rgba(255,255,255,.16);color:#fff;font-size:1.05rem;text-decoration:none}
    .top h1{font-size:1.05rem;font-weight:600;line-height:1.25}
    .top p{font-size:.72rem;opacity:.8}

    .label{margin:20px calc(var(--g) + 4px) 8px;font-size:.8rem;font-weight:600;letter-spacing:.02em;color:var(--mute)}
    .card{margin:0 var(--g) 14px;padding:16px;border-radius:20px;background:#fff;box-shadow:var(--shadow)}
    .flash{display:flex;align-items:flex-start;gap:10px;margin:16px var(--g) 0;padding:13px 14px;border-radius:16px;font-size:.88rem;font-weight:500;line-height:1.45}
    .flash.ok{background:#dcfce7;color:#166534}
    .flash.bad{background:#fee2e2;color:#991b1b}

    .field{margin-bottom:14px}
    .field>label,.field>.lbl{display:block;margin-bottom:6px;font-size:.78rem;font-weight:600;color:var(--mute)}
    .req{color:#ef4444}
    .input{width:100%;min-height:46px;padding:0 14px;border:2px solid transparent;border-radius:12px;background:#eef0f6;font-family:inherit;font-size:.95rem;color:var(--ink);outline:none;transition:border-color .15s,background .15s}
    .input:focus{border-color:var(--primary);background:#fff}
    .row2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    .row3{display:grid;grid-template-columns:110px 1fr 1fr;gap:12px}
    @media(max-width:560px){.row2,.row3{grid-template-columns:1fr}}
    .hint{margin-top:6px;font-size:.74rem;color:var(--mute);line-height:1.5}

    .drop{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;padding:24px 16px;border:2px dashed #cbd5e1;border-radius:16px;background:#f8f9fc;text-align:center;cursor:pointer;transition:.15s}
    .drop:hover,.drop.over{border-color:var(--primary);background:#efeaf9}
    .drop i{font-size:1.8rem;color:var(--primary)}
    .drop b{font-size:.9rem}
    .drop small{font-size:.74rem;color:var(--mute)}
    .drop input{display:none}

    .btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:46px;padding:0 18px;border:0;border-radius:12px;font-family:inherit;font-size:.9rem;font-weight:600;cursor:pointer;text-decoration:none;transition:transform .1s,background .15s}
    .btn:active{transform:scale(.97)}
    .btn-primary{background:var(--primary);color:#fff}
    .btn-primary:hover{background:var(--primary-dark)}
    .btn-primary:disabled{opacity:.5;cursor:not-allowed;transform:none}
    .btn-block{width:100%}
    .btn-soft{background:#efeaf9;color:var(--primary)}
    .btn-gray{background:#eef0f6;color:var(--ink)}
    .btn-danger{background:#fee2e2;color:var(--bad)}
    .btn-sm{min-height:36px;padding:0 14px;font-size:.78rem}

    .chips{display:flex;flex-wrap:wrap;gap:6px;margin:10px 0}
    .chip{display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:20px;background:#efeaf9;color:var(--primary);font-size:.72rem;font-weight:500}
    .chip.ok{background:#dcfce7;color:#166534}
    .chip.gray{background:#f1f2f8;color:var(--mute)}
    .chip.bad{background:#fee2e2;color:#991b1b}
    .notice{margin-top:12px;padding:12px 14px;border-radius:14px;font-size:.82rem;line-height:1.55}
    .notice.warn{background:#fffbeb;border:1px solid #fde68a;color:#92400e}
    .notice.err{background:#fef2f2;border:1px solid #fecaca;color:var(--bad)}
    .notice.ok{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534}

    .tbl-wrap{overflow-x:auto;margin-top:10px;border-radius:12px;border:1px solid var(--line)}
    table{width:100%;border-collapse:collapse;font-size:.78rem}
    th,td{padding:8px 10px;white-space:nowrap;text-align:right}
    th:first-child,td:first-child,th.l,td.l{text-align:left}
    thead th{position:sticky;top:0;background:#f6f7fb;font-weight:600;color:var(--mute);font-size:.72rem}
    tbody tr+tr td{border-top:1px solid var(--line)}
    td.name{max-width:190px;overflow:hidden;text-overflow:ellipsis}
    .muted{color:var(--mute)}

    /* รายการครั้ง */
    .round{display:flex;align-items:center;gap:12px;padding:14px 0}
    .round+.round{border-top:1px solid var(--line)}
    .round .no{flex:none;display:grid;place-items:center;width:48px;height:48px;border-radius:14px;background:#efeaf9;color:var(--primary);font-size:1.15rem;font-weight:700}
    .round .info{flex:1;min-width:0}
    .round .info b{display:block;font-size:.92rem;font-weight:600}
    .round .info span{font-size:.74rem;color:var(--mute);line-height:1.5}
    .round .acts{display:flex;flex-wrap:wrap;gap:6px;justify-content:flex-end}
    .round .acts form{display:inline}
    .round.on .no{background:var(--primary);color:#fff}

    .charts{display:grid;grid-template-columns:1fr 1fr;gap:14px}
    @media(max-width:620px){.charts{grid-template-columns:1fr}}
    .chart-box{position:relative;height:220px}
    .card h3{font-size:.92rem;font-weight:600;margin-bottom:4px}
    .search{margin-bottom:10px}

    .empty{margin:0 var(--g);padding:30px 20px;border-radius:20px;background:#fff;box-shadow:var(--shadow);text-align:center;color:var(--mute);font-size:.88rem}
    .empty i{display:block;margin-bottom:10px;font-size:2.2rem;color:#c3c7d4}
  </style>
</head>
<body>
<div class="app">

  <header class="top">
    <a href="javascript:history.back()" class="back" aria-label="ย้อนกลับ"><i class="fas fa-chevron-left"></i></a>
    <div>
      <h1>สมรรถภาพร่างกาย</h1>
      <p>อัปโหลดผลทดสอบและดูสรุปแต่ละครั้ง</p>
    </div>
  </header>

  <?php if ($flash): ?>
    <div class="flash <?= !empty($flash['ok']) ? 'ok' : 'bad' ?>">
      <i class="fas <?= !empty($flash['ok']) ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
      <span><?= h($flash['message'] ?? '') ?></span>
    </div>
  <?php endif; ?>

  <!-- อัปโหลด -->
  <div class="label">อัปโหลดผลทดสอบ</div>
  <section class="card" id="uploadCard">
    <label class="drop" id="drop">
      <i class="fas fa-file-excel"></i>
      <b id="dropTitle">เลือกไฟล์ Excel (.xlsx)</b>
      <small>ใช้ไฟล์รูปแบบเดียวกับ "รายงานทดสอบร่างกาย" (ชีต "เรียงตามชื่อ") · อ่านไฟล์ในเบราว์เซอร์ ยังไม่บันทึกจนกว่าจะกดนำเข้า</small>
      <input type="file" id="fileIn" accept=".xlsx,.xlsm,.xls">
    </label>

    <div id="parseBox" hidden>
      <div class="field" id="sheetWrap" style="margin-top:14px" hidden>
        <label for="sheetSel">ชีตที่ใช้นำเข้า</label>
        <select class="input" id="sheetSel"></select>
      </div>
      <div class="chips" id="parseChips"></div>
      <div id="parseNotice"></div>
      <div class="tbl-wrap" id="previewWrap" hidden>
        <table>
          <thead><tr><th>รหัส</th><th class="l">ชื่อ</th><th>ดึงข้อ</th><th>ดันพื้น</th><th>ลุก-นั่ง</th><th>วิ่ง 2 กม.</th><th>รวม</th><th class="l">สถานะ</th></tr></thead>
          <tbody id="previewBody"></tbody>
        </table>
      </div>
    </div>

    <div id="metaBox" hidden>
      <div class="row3" style="margin-top:16px">
        <div class="field">
          <label for="roundNo">ครั้งที่ <span class="req">*</span></label>
          <input class="input" type="number" id="roundNo" min="1" max="999" inputmode="numeric" value="<?= (int)$next_no ?>">
        </div>
        <div class="field">
          <label for="testDate">วันที่ทดสอบ (ไม่บังคับ)</label>
          <input class="input" type="date" id="testDate">
        </div>
        <div class="field">
          <label for="roundTitle">ชื่อรอบ (ไม่บังคับ)</label>
          <input class="input" type="text" id="roundTitle" maxlength="100" placeholder="เช่น ทดสอบภาคต้น">
        </div>
      </div>
      <div id="existsNotice"></div>
      <button type="button" class="btn btn-primary btn-block" id="importBtn" disabled><i class="fas fa-cloud-arrow-up"></i> นำเข้าข้อมูล</button>
    </div>

    <div id="resultBox"></div>
  </section>

  <!-- รายการครั้ง -->
  <div class="label">ครั้งที่ทดสอบทั้งหมด</div>
  <?php if ($load_error): ?>
    <div class="empty"><i class="fas fa-triangle-exclamation"></i>โหลดข้อมูลไม่ได้ — ตรวจว่ารันไฟล์ <b>fitness_setup.sql</b> ในฐานข้อมูลแล้ว</div>
  <?php elseif (!$rounds): ?>
    <div class="empty"><i class="fas fa-person-running"></i>ยังไม่มีผลทดสอบ อัปโหลดไฟล์แรกได้จากกล่องด้านบน</div>
  <?php else: ?>
    <section class="card">
      <?php foreach ($rounds as $r): $isSel = ((int)$r['id'] === $sel); ?>
        <div class="round<?= $isSel ? ' on' : '' ?>">
          <div class="no"><?= (int)$r['round_no'] ?></div>
          <div class="info">
            <b>ครั้งที่ <?= (int)$r['round_no'] ?><?= $r['title'] ? ' · ' . h($r['title']) : '' ?></b>
            <span>
              <?= $r['test_date'] ? h(th_date($r['test_date'])) . ' · ' : '' ?>
              ทดสอบ <?= (int)$r['n_tested'] ?> · ไม่ได้ทดสอบ <?= (int)$r['n_absent'] ?> · ลาออก <?= (int)$r['n_resigned'] ?>
              <?= $r['avg_total'] !== null ? ' · เฉลี่ย ' . number_format((float)$r['avg_total'], 1) . '/400' : '' ?>
            </span>
          </div>
          <div class="acts">
            <a class="btn btn-soft btn-sm" href="?round=<?= (int)$r['id'] ?>#detail"><i class="fas fa-chart-column"></i> ดูผล</a>
            <a class="btn btn-gray btn-sm" href="?action=export&amp;round=<?= (int)$r['id'] ?>"><i class="fas fa-file-csv"></i> CSV</a>
            <form method="post" action="">
              <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
              <input type="hidden" name="action" value="delete_round">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <button type="submit" class="btn btn-danger btn-sm js-confirm" data-msg="ลบข้อมูลสมรรถภาพ ครั้งที่ <?= (int)$r['round_no'] ?> ทั้งหมด? ย้อนกลับไม่ได้"><i class="fas fa-trash"></i></button>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>

  <!-- รายละเอียดของครั้งที่เลือก -->
  <?php if ($detail): ?>
    <div class="label" id="detail">ผลครั้งที่ <?= (int)$detail['round_no'] ?><?= $detail['title'] ? ' · ' . h($detail['title']) : '' ?></div>

    <?php if ($chart): ?>
    <section class="card">
      <div class="charts">
        <div><h3>คะแนนเฉลี่ยแต่ละรายการ</h3><div class="chart-box"><canvas id="chAvg"></canvas></div></div>
        <div><h3>การกระจายคะแนนรวม (คน)</h3><div class="chart-box"><canvas id="chBands"></canvas></div></div>
      </div>
    </section>
    <?php endif; ?>

    <section class="card">
      <input class="input search" type="search" id="rowSearch" placeholder="ค้นหาชื่อหรือรหัส">
      <div class="tbl-wrap" style="max-height:70vh;overflow:auto">
        <table id="rankTable">
          <thead><tr><th>อันดับ</th><th class="l">รหัส</th><th class="l">ชื่อ</th><th>หมวด/ร้อย</th><th>ดึงข้อ</th><th>ดันพื้น</th><th>ลุก-นั่ง</th><th>วิ่ง</th><th>รวม</th><th class="l">สถานะ</th></tr></thead>
          <tbody>
          <?php foreach ($detail_rows as $r): ?>
            <tr data-s="<?= h(strtolower($r['student_code'] . ' ' . $r['full_name'])) ?>">
              <td><?= $r['rank'] !== null ? (int)$r['rank'] : '–' ?></td>
              <td class="l"><?= h($r['student_code']) ?></td>
              <td class="l name"><?= h($r['full_name']) ?></td>
              <td><?= $r['platoon'] !== null ? (int)$r['platoon'] : '–' ?>/<?= $r['company'] !== null ? (int)$r['company'] : '–' ?></td>
              <td><?= $r['pullups'] !== null ? (int)$r['pullups'] . ' <span class="muted">(' . (int)$r['score_pullup'] . ')</span>' : '–' ?></td>
              <td><?= $r['pushups'] !== null ? (int)$r['pushups'] . ' <span class="muted">(' . (int)$r['score_pushup'] . ')</span>' : '–' ?></td>
              <td><?= $r['situps'] !== null ? (int)$r['situps'] . ' <span class="muted">(' . (int)$r['score_situp'] . ')</span>' : '–' ?></td>
              <td><?= $r['run_sec'] !== null ? h(mmss($r['run_sec'])) . ' <span class="muted">(' . (int)$r['score_run'] . ')</span>' : '–' ?></td>
              <td><b><?= (int)$r['total_score'] ?></b></td>
              <td class="l"><?= h($STATUS_LABEL[$r['status']] ?? $r['status']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="hint">ตัวเลขในวงเล็บคือคะแนนของรายการนั้น (เต็ม 100) · เรียงตามคะแนนรวม คนที่ไม่ได้ทดสอบ/ลาออกอยู่ท้ายตาราง</p>
    </section>
  <?php endif; ?>

</div>

<script>
(function () {
  'use strict';
  var CSRF = <?= json_encode($csrf) ?>;
  var EXISTING = <?= json_encode($rounds_js, $json_flags) ?>;
  var CHART = <?= json_encode($chart, $json_flags) ?>;

  function $(id) { return document.getElementById(id); }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function chip(text, cls, ico) {
    var c = el('span', 'chip' + (cls ? ' ' + cls : ''));
    if (ico) { var i = el('i', ico); c.appendChild(i); }
    c.appendChild(document.createTextNode(text));
    return c;
  }
  function notice(kind, text) { return el('div', 'notice ' + kind, text); }
  function mmss(sec) { return sec == null ? '–' : Math.floor(sec / 60) + ':' + ('0' + (sec % 60)).slice(-2); }

  document.querySelectorAll('.js-confirm').forEach(function (b) {
    b.addEventListener('click', function (e) { if (!confirm(b.dataset.msg)) e.preventDefault(); });
  });

  /* ---------- ตารางอันดับ: ค้นหา ---------- */
  var rs = $('rowSearch');
  if (rs) {
    rs.addEventListener('input', function () {
      var k = rs.value.trim().toLowerCase();
      document.querySelectorAll('#rankTable tbody tr').forEach(function (tr) {
        tr.style.display = (!k || tr.dataset.s.indexOf(k) !== -1) ? '' : 'none';
      });
    });
  }

  /* ---------- กราฟสรุป ---------- */
  if (CHART && window.Chart) {
    Chart.defaults.font.family = 'Prompt, sans-serif';
    new Chart($('chAvg'), {
      type: 'bar',
      data: { labels: CHART.avg.labels, datasets: [{ label: 'คะแนนเฉลี่ย', data: CHART.avg.data, backgroundColor: ['#2563eb', '#6d28d9', '#d97706', '#059669'], borderRadius: 8 }] },
      options: { responsive: true, maintainAspectRatio: false, scales: { y: { min: 0, max: 100 } }, plugins: { legend: { display: false } } }
    });
    new Chart($('chBands'), {
      type: 'bar',
      data: { labels: CHART.bands.labels, datasets: [{ label: 'จำนวนคน', data: CHART.bands.data, backgroundColor: '#503896', borderRadius: 8 }] },
      options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }, plugins: { legend: { display: false } } }
    });
  }

  /* ---------- อ่านไฟล์ Excel ---------- */
  var wb = null, parsed = null, fileName = '';

  function norm(s) { return String(s == null ? '' : s).replace(/[\s.]/g, ''); }

  function findHeader(rows) {
    for (var i = 0; i < Math.min(rows.length, 15); i++) {
      var m = (rows[i] || []).map(norm);
      if (m.indexOf('รหัส') > -1 && m.indexOf('คะแนนรวม') > -1) return i;
    }
    return -1;
  }

  function mapCols(hdr) {
    var map = {};
    hdr.forEach(function (h, i) {
      var n = norm(h), key = null;
      if (n === 'รหัส') key = 'code';
      else if (n === 'คำนำหน้า') key = 'prefix';
      else if (n === 'ชื่อ') key = 'first';
      else if (n === 'นามสกุล') key = 'last';
      else if (n === 'หมวด') key = 'platoon';
      else if (n === 'ร้อย') key = 'company';
      else if (n === 'อายุ') key = 'age';
      else if (n === 'ดึงข้อ') key = 'pullups';
      else if (n === 'ดันพื้น') key = 'pushups';
      else if (n === 'ลุก-นั่ง' || n === 'ลุกนั่ง') key = 'situps';
      else if (/^ว[\u0E31-\u0E3A\u0E47-\u0E4E]*ง2กม/.test(n)) key = 'run';
      else if (n === 'คะแนนดึงข้อ') key = 'sp';
      else if (n === 'คะแนนดันพื้น') key = 'spu';
      else if (n === 'คะแนนลุกนั่ง' || n === 'คะแนนลุก-นั่ง') key = 'ss';
      else if (n === 'คะแนนวิ่ง') key = 'sr';
      else if (n === 'คะแนนรวม') key = 'total';
      else if (n === 'หมายเหตุ') key = 'note';
      if (key && !(key in map)) map[key] = i;
    });
    return map;
  }

  function num(v) {
    if (v == null || v === '') return null;
    if (typeof v === 'number') return isFinite(v) ? v : null;
    var t = String(v).trim().replace(',', '.');
    return /^-?\d+(\.\d+)?$/.test(t) ? parseFloat(t) : null;
  }
  // 10.16 = 10 นาที 16 วินาที (อ่านทศนิยม 2 ตำแหน่งเป็นวินาที)
  function runSec(v) {
    var x = num(v);
    if (x == null || x <= 0) return null;
    var c = Math.round(x * 100), m = Math.floor(c / 100), s = c % 100;
    return s >= 60 ? null : m * 60 + s;
  }
  function intOrNull(v) { var x = num(v); return x == null ? null : Math.round(x); }

  var REQUIRED = ['code', 'pullups', 'pushups', 'situps', 'run', 'sp', 'spu', 'ss', 'sr', 'total'];
  var REQ_NAME = { code: 'รหัส', pullups: 'ดึงข้อ', pushups: 'ดันพื้น', situps: 'ลุก - นั่ง', run: 'วิ่ง 2 กม.', sp: 'คะแนนดึงข้อ', spu: 'คะแนนดันพื้น', ss: 'คะแนนลุกนั่ง', sr: 'คะแนนวิ่ง', total: 'คะแนนรวม' };

  function parseSheet(ws) {
    var rows = XLSX.utils.sheet_to_json(ws, { header: 1, raw: true, defval: null });
    var hi = findHeader(rows);
    if (hi < 0) return { error: 'ไม่พบแถวหัวตาราง (ต้องมีคอลัมน์ "รหัส" และ "คะแนนรวม")' };
    var map = mapCols(rows[hi]);
    var missing = REQUIRED.filter(function (k) { return !(k in map); }).map(function (k) { return REQ_NAME[k]; });
    if (missing.length) return { error: 'ไม่พบคอลัมน์: ' + missing.join(', ') };

    var out = [], skipped = 0, badRun = 0;
    for (var i = hi + 1; i < rows.length; i++) {
      var r = rows[i] || [];
      var codeRaw = r[map.code];
      var code = codeRaw == null ? '' : String(codeRaw).trim();
      if (!/^\d{3,12}$/.test(code)) { if (r.some(function (x) { return x != null && x !== ''; })) skipped++; continue; }

      var name = [map.prefix != null ? r[map.prefix] : '', map.first != null ? r[map.first] : '', map.last != null ? r[map.last] : '']
        .map(function (x) { return x == null ? '' : String(x).trim(); }).join(' ').replace(/\s+/g, ' ').trim();
      var remark = map.note != null && r[map.note] != null ? String(r[map.note]).trim() : '';

      var raw4 = [r[map.pullups], r[map.pushups], r[map.situps], r[map.run]];
      var resigned = raw4.some(function (x) { return x != null && String(x).indexOf('ลาออก') > -1; }) || remark.indexOf('ลาออก') > -1;
      var run = runSec(r[map.run]);
      if (run == null && num(r[map.run]) > 0) badRun++;
      var vals = [intOrNull(r[map.pullups]), intOrNull(r[map.pushups]), intOrNull(r[map.situps]), run];
      var sc = [intOrNull(r[map.sp]), intOrNull(r[map.spu]), intOrNull(r[map.ss]), intOrNull(r[map.sr])];
      var total = intOrNull(r[map.total]);
      var anyScore = (total || 0) > 0 || sc.some(function (x) { return (x || 0) > 0; });
      var status = resigned ? 'resigned' : (anyScore ? 'tested' : (vals.every(function (x) { return x == null; }) ? 'absent' : 'tested'));

      out.push({
        code: code, name: name,
        platoon: map.platoon != null ? intOrNull(r[map.platoon]) : null,
        company: map.company != null ? intOrNull(r[map.company]) : null,
        age: map.age != null ? intOrNull(r[map.age]) : null,
        pullups: vals[0], pushups: vals[1], situps: vals[2], run_sec: vals[3],
        sp: sc[0] || 0, spu: sc[1] || 0, ss: sc[2] || 0, sr: sc[3] || 0, total: total == null ? (sc[0] || 0) + (sc[1] || 0) + (sc[2] || 0) + (sc[3] || 0) : total,
        status: status, note: remark.slice(0, 100)
      });
    }
    return { rows: out, skipped: skipped, badRun: badRun };
  }

  var STATUS_TH = { tested: 'ทดสอบแล้ว', absent: 'ไม่ได้ทดสอบ', resigned: 'ลาออก' };

  function showParsed(res) {
    $('parseBox').hidden = false;
    var chips = $('parseChips'), nt = $('parseNotice');
    chips.replaceChildren();
    nt.replaceChildren();
    $('previewWrap').hidden = true;
    parsed = null;
    $('metaBox').hidden = true;

    if (res.error) {
      nt.appendChild(notice('err', res.error));
      return;
    }
    var rows = res.rows;
    if (!rows.length) { nt.appendChild(notice('err', 'ไม่พบแถวที่มีรหัสนักเรียน')); return; }
    parsed = rows;

    var c = { tested: 0, absent: 0, resigned: 0 };
    rows.forEach(function (r) { c[r.status]++; });
    chips.appendChild(chip('พบ ' + rows.length + ' รายชื่อ', '', 'fas fa-users'));
    chips.appendChild(chip('ทดสอบแล้ว ' + c.tested, 'ok', 'fas fa-check'));
    if (c.absent) chips.appendChild(chip('ไม่ได้ทดสอบ ' + c.absent, 'gray', 'fas fa-minus'));
    if (c.resigned) chips.appendChild(chip('ลาออก ' + c.resigned, 'gray', 'fas fa-user-slash'));
    if (res.skipped) chips.appendChild(chip('ข้ามแถวที่ไม่ใช่รายชื่อ ' + res.skipped, 'gray', 'fas fa-forward'));

    var seen = {}, dup = 0;
    rows.forEach(function (r) { if (seen[r.code]) dup++; seen[r.code] = 1; });
    if (dup) nt.appendChild(notice('warn', 'พบรหัสซ้ำ ' + dup + ' รายการ — ระบบจะใช้แถวหลังสุดของแต่ละรหัส'));
    if (res.badRun) nt.appendChild(notice('warn', 'เวลาวิ่ง ' + res.badRun + ' แถวอ่านไม่ได้ (วินาทีเกิน 59) — เวลาวิ่งของแถวนั้นจะว่าง แต่คะแนนยังคงอยู่'));

    var body = $('previewBody');
    body.replaceChildren();
    rows.slice(0, 8).forEach(function (r) {
      var tr = document.createElement('tr');
      [r.code, r.name, r.pullups, r.pushups, r.situps, r.run_sec != null ? mmss(r.run_sec) : null, r.total, STATUS_TH[r.status]].forEach(function (v, i) {
        var td = el('td', (i === 1 || i === 7) ? 'l' : '', v == null ? '–' : String(v));
        tr.appendChild(td);
      });
      body.appendChild(tr);
    });
    $('previewWrap').hidden = false;
    $('metaBox').hidden = false;
    $('importBtn').disabled = false;
    checkExists();
  }

  function checkExists() {
    var box = $('existsNotice');
    box.replaceChildren();
    var no = parseInt($('roundNo').value, 10);
    var ex = EXISTING.filter(function (r) { return r.no === no; })[0];
    if (ex) box.appendChild(notice('warn', 'ครั้งที่ ' + no + ' มีข้อมูลอยู่แล้ว (' + ex.n + ' รายชื่อ) — ถ้านำเข้า ระบบจะแทนที่ข้อมูลเดิมของครั้งนี้ทั้งหมด'));
  }
  $('roundNo').addEventListener('input', checkExists);

  function loadWorkbook(file) {
    if (!window.XLSX) { $('parseBox').hidden = false; $('parseNotice').replaceChildren(notice('err', 'โหลดตัวอ่าน Excel ไม่ได้ กรุณาตรวจอินเทอร์เน็ตแล้วรีเฟรชหน้า')); return; }
    fileName = file.name;
    $('dropTitle').textContent = file.name;
    $('resultBox').replaceChildren();
    var fr = new FileReader();
    fr.onload = function (e) {
      try {
        wb = XLSX.read(new Uint8Array(e.target.result), { type: 'array' });
      } catch (err) {
        $('parseBox').hidden = false;
        $('metaBox').hidden = true;
        $('parseChips').replaceChildren();
        $('parseNotice').replaceChildren(notice('err', 'เปิดไฟล์ไม่ได้ กรุณาเลือกไฟล์ .xlsx ที่ถูกต้อง'));
        return;
      }
      var cands = wb.SheetNames.filter(function (n) { return findHeader(XLSX.utils.sheet_to_json(wb.Sheets[n], { header: 1, raw: true, defval: null })) > -1; });
      var sel = $('sheetSel');
      sel.replaceChildren();
      var list = cands.length ? cands : wb.SheetNames;
      list.forEach(function (n) { var o = el('option', null, n); o.value = n; sel.appendChild(o); });
      var pref = list.filter(function (n) { return n.indexOf('เรียงตามชื่อ') > -1; })[0];
      if (pref) sel.value = pref;
      $('sheetWrap').hidden = list.length < 2;
      showParsed(parseSheet(wb.Sheets[sel.value]));
    };
    fr.readAsArrayBuffer(file);
  }

  $('fileIn').addEventListener('change', function () { if (this.files[0]) loadWorkbook(this.files[0]); });
  $('sheetSel').addEventListener('change', function () { if (wb) showParsed(parseSheet(wb.Sheets[this.value])); });
  var drop = $('drop');
  ['dragover', 'dragenter'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('over'); }); });
  ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('over'); }); });
  drop.addEventListener('drop', function (e) { var f = e.dataTransfer.files[0]; if (f) loadWorkbook(f); });

  /* ---------- นำเข้า ---------- */
  function showResult(kind, text, extra) {
    var box = $('resultBox');
    box.replaceChildren();
    var n = notice(kind, text);
    if (extra) extra.forEach(function (x) { n.appendChild(document.createElement('br')); n.appendChild(document.createTextNode(x)); });
    box.appendChild(n);
  }

  function send(replace) {
    var btn = $('importBtn');
    var no = parseInt($('roundNo').value, 10);
    btn.disabled = true;
    btn.lastChild.textContent = ' กำลังนำเข้า...';
    return fetch('admin_fitness.php?action=import', {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ csrf: CSRF, round_no: no, title: $('roundTitle').value, test_date: $('testDate').value, replace: !!replace, rows: parsed })
    }).then(function (r) { return r.json().catch(function () { return { ok: false, message: 'เซิร์ฟเวอร์ตอบกลับไม่ถูกต้อง' }; }); })
      .then(function (d) {
        btn.disabled = false;
        btn.lastChild.textContent = ' นำเข้าข้อมูล';
        if (d.ok) {
          var extra = ['ทดสอบแล้ว ' + d.tested + ' · ไม่ได้ทดสอบ ' + d.absent + ' · ลาออก ' + d.resigned];
          if (d.duplicates) extra.push('รหัสซ้ำที่ถูกรวม ' + d.duplicates + ' รายการ');
          if (d.unmatched_total) extra.push('มี ' + d.unmatched_total + ' รหัสที่ไม่พบในตารางนักเรียน (นักเรียนกลุ่มนี้จะล็อกอินดูผลไม่ได้): ' + d.unmatched.join(', ') + (d.unmatched_total > d.unmatched.length ? ' …' : ''));
          showResult(d.unmatched_total ? 'warn' : 'ok', (d.replaced ? 'แทนที่ข้อมูล' : 'นำเข้า') + 'ครั้งที่ ' + d.round_no + ' เรียบร้อย ' + d.inserted + ' รายชื่อ', extra);
          var a = el('a', 'btn btn-soft btn-sm', 'ดูผลครั้งนี้');
          a.href = '?round=' + d.round_id + '#detail';
          a.style.marginTop = '10px';
          $('resultBox').appendChild(a);
          EXISTING = EXISTING.filter(function (r) { return r.no !== d.round_no; });
          EXISTING.push({ no: d.round_no, n: d.inserted });
        } else if (d.exists) {
          checkExists();
          showResult('warn', d.message + ' — กดนำเข้าอีกครั้งเพื่อยืนยันการแทนที่');
          $('importBtn').dataset.confirmReplace = '1';
        } else {
          showResult('err', d.message || 'นำเข้าไม่สำเร็จ');
        }
      })
      .catch(function () {
        btn.disabled = false;
        btn.lastChild.textContent = ' นำเข้าข้อมูล';
        showResult('err', 'เชื่อมต่อเซิร์ฟเวอร์ไม่ได้ กรุณาลองใหม่');
      });
  }

  $('importBtn').addEventListener('click', function () {
    if (!parsed) return;
    var no = parseInt($('roundNo').value, 10);
    if (!no || no < 1 || no > 999) { showResult('err', 'กรุณาระบุ "ครั้งที่" เป็นตัวเลข 1–999'); return; }
    var ex = EXISTING.filter(function (r) { return r.no === no; })[0];
    if (ex && !confirm('ครั้งที่ ' + no + ' มีข้อมูลอยู่แล้ว (' + ex.n + ' รายชื่อ)\nต้องการแทนที่ข้อมูลเดิมทั้งหมดของครั้งนี้หรือไม่?')) return;
    send(!!ex);
  });
})();
</script>
</body>
</html>
