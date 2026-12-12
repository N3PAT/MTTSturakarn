<?php
/**
 * admin_fitness_entry.php — กรอกคะแนนสมรรถภาพร่างกายทีละคน (แอดมิน)
 *   - สร้างครั้งใหม่ = ดึงรายชื่อจาก students ทั้งหมดให้ทันที (อายุใช้จากครั้งก่อน)
 *   - ค้นหาชื่อ/รหัส (กด Enter เมื่อเหลือคนเดียวเพื่อเปิด) -> กรอกผล เห็นคะแนนทันที -> บันทึก -> ช่องค้นหาถูกล้างเพื่อค้นคนต่อไป
 *   - คะแนนคำนวณซ้ำฝั่งเซิร์ฟเวอร์ทุกครั้งตามเกณฑ์ใน fitness_standards.php (ไม่เชื่อค่าจากเบราว์เซอร์)
 *   - เพิ่มรายชื่อใหม่ / สร้างครั้งใหม่ได้ในหน้านี้ — ใช้ตารางเดียวกับ admin_fitness.php
 * ไฟล์ที่ต้องมี: db.php, fitness_standards.php (และรัน fitness_setup.sql แล้ว)
 */
date_default_timezone_set('Asia/Bangkok');
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
require_once 'fitness_standards.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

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
if ($admin === null) { header('Location: ' . ADMIN_LOGIN_URL); exit(); }
if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }
$csrf = (string)$_SESSION['csrf_token'];
$conn->set_charset('utf8mb4');

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function cut(string $s, int $n): string { return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n); }
function fit_int($v, int $min, int $max): ?int
{
    if ($v === null || $v === '' || !is_numeric($v)) return null;
    $n = (int)round((float)$v);
    return ($n < $min || $n > $max) ? null : $n;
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

const ROW_SQL = 'SELECT student_code AS code, full_name AS name, platoon, company, age, pullups, pushups, situps, run_sec,
                        score_pullup AS sp, score_pushup AS spu, score_situp AS ss, score_run AS sr, total_score AS total, status, note
                   FROM fitness_results WHERE round_id = ?';

/* ===================== บันทึกคะแนนรายคน (JSON) ===================== */
function save_row(mysqli $conn, string $csrf): void
{
    $d = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($d)) json_out(['ok' => false, 'message' => 'รูปแบบข้อมูลไม่ถูกต้อง'], 400);
    if (!hash_equals($csrf, (string)($d['csrf'] ?? ''))) json_out(['ok' => false, 'message' => 'เซสชันไม่ถูกต้อง กรุณารีเฟรชหน้าแล้วลองใหม่'], 403);

    $rid = (int)($d['round_id'] ?? 0);
    $code = trim((string)($d['code'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/', $code)) json_out(['ok' => false, 'message' => 'รหัสนักเรียนไม่ถูกต้อง']);
    $mode = (($d['mode'] ?? '') === 'new') ? 'new' : 'edit';
    $status = (string)($d['status'] ?? 'tested');
    if (!in_array($status, ['tested', 'absent', 'resigned'], true)) $status = 'tested';
    $sex = (($d['sex'] ?? '') === 'F') ? 'F' : 'M';
    $note = cut(trim((string)($d['note'] ?? '')), 100);
    $note_db = $note === '' ? null : $note;

    $age = fit_int($d['age'] ?? null, 10, 70);
    $pu = $pp = $si = $run = null;
    $sc = [0, 0, 0, 0];
    if ($status === 'tested') {
        if ($age === null) json_out(['ok' => false, 'message' => 'กรุณาระบุอายุ (10–70 ปี)']);
        $pu = fit_int($d['pullups'] ?? null, 0, 999);
        $pp = fit_int($d['pushups'] ?? null, 0, 999);
        $si = fit_int($d['situps'] ?? null, 0, 999);
        $run_raw = trim((string)($d['run'] ?? ''));
        if ($run_raw !== '') {
            $run = fit_run_to_sec($run_raw);
            if ($run === null || $run < 1) json_out(['ok' => false, 'message' => 'เวลาวิ่งไม่ถูกต้อง (ตัวอย่าง 9.45 = 9 นาที 45 วินาที)']);
        }
        $sc = [fit_score_reps('pull', $pu, $age, $sex), fit_score_reps('push', $pp, $age, $sex),
               fit_score_reps('sit', $si, $age, $sex), fit_score_run($run, $age, $sex)];
    }
    $total = array_sum($sc);

    try {
        $st = $conn->prepare('SELECT id FROM fitness_rounds WHERE id = ? LIMIT 1');
        $st->bind_param('i', $rid); $st->execute();
        $okRound = (bool)$st->get_result()->fetch_assoc(); $st->close();
        if (!$okRound) json_out(['ok' => false, 'message' => 'ไม่พบครั้งที่เลือก'], 404);

        $st = $conn->prepare('SELECT id FROM fitness_results WHERE round_id = ? AND student_code = ? LIMIT 1');
        $st->bind_param('is', $rid, $code); $st->execute();
        $ex = $st->get_result()->fetch_assoc(); $st->close();

        if ($mode === 'new' && $ex) json_out(['ok' => false, 'message' => 'รหัส ' . $code . ' มีในครั้งนี้แล้ว']);
        if ($mode === 'edit' && !$ex) json_out(['ok' => false, 'message' => 'ไม่พบรายชื่อนี้ในครั้งที่เลือก'], 404);

        if ($ex) {
            $id = (int)$ex['id'];
            $st = $conn->prepare('UPDATE fitness_results SET age=?, pullups=?, pushups=?, situps=?, run_sec=?,
                                  score_pullup=?, score_pushup=?, score_situp=?, score_run=?, total_score=?, status=?, note=? WHERE id=?');
            $st->bind_param('iiiiiiiiiissi', $age, $pu, $pp, $si, $run, $sc[0], $sc[1], $sc[2], $sc[3], $total, $status, $note_db, $id);
        } else {
            $name = cut(trim((string)($d['name'] ?? '')), 150);
            if ($name === '') json_out(['ok' => false, 'message' => 'กรุณาระบุชื่อ-สกุล']);
            $plt = fit_int($d['platoon'] ?? null, 0, 99);
            $com = fit_int($d['company'] ?? null, 0, 99);
            $st = $conn->prepare('INSERT INTO fitness_results (round_id, student_code, full_name, platoon, company, age, pullups, pushups, situps, run_sec,
                                  score_pullup, score_pushup, score_situp, score_run, total_score, status, note)
                                  VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $st->bind_param('iss' . str_repeat('i', 12) . 'ss', $rid, $code, $name, $plt, $com, $age, $pu, $pp, $si, $run,
                            $sc[0], $sc[1], $sc[2], $sc[3], $total, $status, $note_db);
        }
        $st->execute(); $st->close();

        $st = $conn->prepare(ROW_SQL . ' AND student_code = ? LIMIT 1');
        $st->bind_param('is', $rid, $code); $st->execute();
        $row = $st->get_result()->fetch_assoc(); $st->close();
        json_out(['ok' => true, 'row' => $row]);
    } catch (Throwable $e) {
        error_log('admin_fitness_entry save: ' . $e->getMessage());
        json_out(['ok' => false, 'message' => 'ระบบขัดข้อง บันทึกไม่สำเร็จ'], 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'save') { save_row($conn, $csrf); }

/* ===================== ดึงรายชื่อนักเรียนเข้าครั้งใหม่ ===================== */
/** ดึงจากตาราง students ทั้งหมด (คนที่ status = resigned ใส่สถานะ "ลาออก" ให้เลย); อายุ (และชื่อ/หมวด/ร้อยที่หาจาก students ไม่เจอ) ใช้จากครั้งก่อน; สถานะเริ่มต้น = ยังไม่กรอก */
function seed_roster(mysqli $conn, int $rid, int $no): array
{
    $cols = [];
    $rs = $conn->query('SHOW COLUMNS FROM students');
    while ($x = $rs->fetch_assoc()) { $cols[strtolower($x['Field'])] = $x['Field']; }
    $pick = function (array $c) use ($cols) { foreach ($c as $k) { if (isset($cols[$k])) return '`' . str_replace('`', '', $cols[$k]) . '`'; } return null; };
    $code = $pick(['student_code']);
    if ($code === null) return ['n' => 0, 'warn' => 'ตาราง students ไม่มีคอลัมน์ student_code'];

    $nameCol = $pick(['full_name', 'fullname', 'student_name', 'name']);
    $first = $pick(['first_name', 'firstname', 'fname']);
    $last = $pick(['last_name', 'lastname', 'lname', 'surname']);
    $prefix = $pick(['prefix', 'rank', 'title']);
    if ($nameCol !== null) $nameExpr = 's.' . $nameCol;
    elseif ($first !== null && $last !== null) $nameExpr = 'CONCAT_WS(" ", ' . ($prefix ? 's.' . $prefix . ', ' : '') . 's.' . $first . ', s.' . $last . ')';
    else $nameExpr = 'NULL';
    $plt = $pick(['platoon', 'mu']); $com = $pick(['company', 'roi']);
    $stCol = $pick(['status']);
    $stExpr = $stCol ? 'CASE WHEN s.' . $stCol . ' = "resigned" THEN "resigned" ELSE "absent" END' : '"absent"';
    $pltExpr = $plt ? 'NULLIF(CAST(s.' . $plt . ' AS UNSIGNED), 0)' : 'NULL';
    $comExpr = $com ? 'NULLIF(CAST(s.' . $com . ' AS UNSIGNED), 0)' : 'NULL';

    $st = $conn->prepare('SELECT id FROM fitness_rounds WHERE id <> ? ORDER BY CASE WHEN round_no < ? THEN 0 ELSE 1 END, round_no DESC LIMIT 1');
    $st->bind_param('ii', $rid, $no); $st->execute();
    $prev = (int)(($st->get_result()->fetch_assoc())['id'] ?? 0); $st->close();

    $sql = 'INSERT INTO fitness_results (round_id, student_code, full_name, platoon, company, age, status)
            SELECT ?, s.' . $code . ', COALESCE(' . $nameExpr . ', p.full_name), COALESCE(' . $pltExpr . ', p.platoon), COALESCE(' . $comExpr . ', p.company), p.age, ' . $stExpr . '
              FROM students s
              LEFT JOIN fitness_results p ON p.round_id = ? AND p.student_code = s.' . $code . '
             WHERE s.' . $code . ' <> ""';
    $st = $conn->prepare($sql);
    $st->bind_param('ii', $rid, $prev); $st->execute();
    $n = (int)$st->affected_rows; $st->close();
    $warn = [];
    if ($nameExpr === 'NULL' && !$prev) $warn[] = 'ไม่พบคอลัมน์ชื่อใน students';
    if (!$prev) $warn[] = 'ยังไม่มีครั้งก่อน จึงไม่มีอายุให้ — กรอกอายุตอนบันทึก';
    return ['n' => $n, 'warn' => implode(' · ', $warn)];
}

/* ===================== สร้างครั้งใหม่ (ฟอร์มปกติ) ===================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $res = ['ok' => false, 'message' => 'คำสั่งไม่ถูกต้อง'];
    $go = strtok($_SERVER['REQUEST_URI'], '?');
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $res['message'] = 'เซสชันไม่ถูกต้อง กรุณารีเฟรชหน้าแล้วลองใหม่';
    } elseif (($_POST['action'] ?? '') === 'new_round') {
        $no = fit_int($_POST['round_no'] ?? null, 1, 999);
        $title = cut(trim((string)($_POST['title'] ?? '')), 100);
        $title_db = $title === '' ? null : $title;
        $date = trim((string)($_POST['test_date'] ?? ''));
        $dt = $date === '' ? null : DateTime::createFromFormat('Y-m-d', $date);
        $date_db = ($dt && $dt->format('Y-m-d') === $date) ? $date : null;
        if ($no === null) {
            $res['message'] = 'กรุณาระบุ "ครั้งที่" เป็นตัวเลข 1–999';
        } else {
            try {
                $st = $conn->prepare('SELECT id FROM fitness_rounds WHERE round_no = ? LIMIT 1');
                $st->bind_param('i', $no); $st->execute();
                $ex = $st->get_result()->fetch_assoc(); $st->close();
                if ($ex) {
                    $res['message'] = 'ครั้งที่ ' . $no . ' มีอยู่แล้ว';
                } else {
                    $st = $conn->prepare('INSERT INTO fitness_rounds (round_no, title, test_date, created_by) VALUES (?,?,?,?)');
                    $st->bind_param('isss', $no, $title_db, $date_db, $admin); $st->execute();
                    $new_id = (int)$conn->insert_id;
                    $st->close();
                    $go .= '?round=' . $new_id;
                    $msg = 'สร้างครั้งที่ ' . $no . ' แล้ว';
                    try {
                        $seed = seed_roster($conn, $new_id, $no);
                        $msg .= ' · ดึงรายชื่อนักเรียน ' . $seed['n'] . ' คนแล้ว' . ($seed['warn'] !== '' ? ' (' . $seed['warn'] . ')' : '');
                    } catch (Throwable $e) {
                        error_log('admin_fitness_entry seed: ' . $e->getMessage());
                        $msg .= ' แต่ดึงรายชื่อจากตาราง students ไม่สำเร็จ — เพิ่มรายชื่อด้วยปุ่ม "+ เพิ่มรายชื่อ" หรืออัปโหลดจาก admin_fitness.php';
                    }
                    $res = ['ok' => true, 'message' => $msg];
                }
            } catch (Throwable $e) {
                error_log('admin_fitness_entry new_round: ' . $e->getMessage());
                $res['message'] = 'สร้างไม่สำเร็จ';
            }
        }
    }
    $_SESSION['flash_fit'] = $res;
    header('Location: ' . $go);
    exit;
}
$flash = $_SESSION['flash_fit'] ?? null;
unset($_SESSION['flash_fit']);

/* ===================== โหลดครั้ง + รายชื่อ ===================== */
$rounds = []; $rows = []; $load_error = false; $next_no = 1;
$sel = (int)($_GET['round'] ?? 0);
try {
    $rs = $conn->query('SELECT id, round_no, title, test_date FROM fitness_rounds ORDER BY round_no DESC');
    while ($x = $rs->fetch_assoc()) { $rounds[] = $x; if ((int)$x['round_no'] >= $next_no) $next_no = (int)$x['round_no'] + 1; }
    $ids = array_map(function ($r) { return (int)$r['id']; }, $rounds);
    if (!in_array($sel, $ids, true)) $sel = $ids ? $ids[0] : 0;
    if ($sel) {
        $st = $conn->prepare(ROW_SQL . ' ORDER BY student_code ASC');
        $st->bind_param('i', $sel); $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();
    }
} catch (Throwable $e) {
    error_log('admin_fitness_entry load: ' . $e->getMessage());
    $load_error = true;
}
$jf = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
header('Cache-Control: no-cache, no-store, must-revalidate');
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#503896">
  <title>กรอกคะแนนสมรรถภาพ - MTTS</title>
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet"/>
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet"/>
  <style>
    :root{--primary:#503896;--bg:#f2f3f8;--ink:#1c1b29;--mute:#6b7280;--line:#eef0f5;--ok:#15803d;--bad:#b91c1c;--g:16px;--st:env(safe-area-inset-top,0px);--sb:env(safe-area-inset-bottom,0px);--shadow:0 1px 2px rgba(20,20,43,.04),0 2px 8px rgba(20,20,43,.04)}
    *{box-sizing:border-box;-webkit-tap-highlight-color:transparent;margin:0;padding:0}
    body{font-family:'Prompt',sans-serif;background:#d9dce6;color:var(--ink);display:flex;justify-content:center;min-height:100vh}
    .app{width:100%;max-width:760px;min-height:100vh;background:var(--bg);padding-bottom:calc(40px + var(--sb))}
    .top{position:sticky;top:0;z-index:40;display:flex;align-items:center;gap:12px;padding:calc(10px + var(--st)) var(--g) 10px;background:rgba(80,56,150,.94);backdrop-filter:blur(14px);color:#fff}
    .back{display:flex;align-items:center;justify-content:center;width:40px;height:40px;border-radius:50%;background:rgba(255,255,255,.16);color:#fff;text-decoration:none}
    .top h1{font-size:1.05rem;font-weight:600}.top p{font-size:.72rem;opacity:.8}
    .card{margin:14px var(--g) 0;padding:14px;border-radius:20px;background:#fff;box-shadow:var(--shadow)}
    .flash{margin:14px var(--g) 0;padding:12px 14px;border-radius:16px;font-size:.86rem;font-weight:500}
    .flash.ok{background:#dcfce7;color:#166534}.flash.bad{background:#fee2e2;color:#991b1b}
    .input{width:100%;min-height:46px;padding:0 14px;border:2px solid transparent;border-radius:12px;background:#eef0f6;font-family:inherit;font-size:.95rem;color:var(--ink);outline:none}
    .input:focus{border-color:var(--primary);background:#fff}
    label.l{display:block;margin:0 0 5px;font-size:.76rem;font-weight:600;color:var(--mute)}
    .grid2{display:grid;grid-template-columns:1fr 1fr;gap:10px}.grid3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px}
    .field{margin-bottom:12px}
    .btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:46px;padding:0 18px;border:0;border-radius:12px;font-family:inherit;font-size:.9rem;font-weight:600;cursor:pointer}
    .btn:active{transform:scale(.97)}.btn:disabled{opacity:.5}
    .btn-primary{background:var(--primary);color:#fff}.btn-soft{background:#efeaf9;color:var(--primary)}.btn-gray{background:#eef0f6;color:var(--ink)}
    .btn-sm{min-height:38px;padding:0 14px;font-size:.8rem}.btn-block{width:100%}
    .bar{height:8px;border-radius:8px;background:#eef0f6;overflow:hidden;margin-top:8px}.bar i{display:block;height:100%;background:var(--primary);transition:width .3s}
    .chips{display:flex;gap:6px;flex-wrap:wrap;margin-top:10px}
    .chip{padding:6px 12px;border-radius:20px;background:#f1f2f8;color:var(--mute);font-size:.76rem;font-weight:500;border:0;font-family:inherit;cursor:pointer}
    .chip.on{background:var(--primary);color:#fff}
    .person{display:flex;align-items:center;gap:12px;padding:12px 4px;cursor:pointer;border-radius:12px}
    .person+.person{border-top:1px solid var(--line)}.person:active{background:#f6f7fb}
    .code{flex:none;min-width:58px;padding:4px 8px;border-radius:10px;background:#efeaf9;color:var(--primary);font-size:.78rem;font-weight:600;text-align:center}
    .person .nm{flex:1;min-width:0}.person .nm b{display:block;font-size:.9rem;font-weight:500;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .person .nm span{font-size:.72rem;color:var(--mute)}
    .tag{flex:none;padding:4px 10px;border-radius:20px;font-size:.72rem;font-weight:600}
    .tag.ok{background:#dcfce7;color:#166534}.tag.wait{background:#fef3c7;color:#92400e}.tag.gray{background:#f1f2f8;color:var(--mute)}
    .empty{padding:28px 10px;text-align:center;color:var(--mute);font-size:.86rem}
    details summary{cursor:pointer;font-size:.84rem;font-weight:600;color:var(--primary);list-style:none}
    .ov{position:fixed;inset:0;z-index:60;background:rgba(15,15,30,.5);display:none;align-items:flex-end;justify-content:center}
    .ov.on{display:flex}
    .sheet{width:100%;max-width:760px;max-height:92vh;overflow:auto;background:#fff;border-radius:24px 24px 0 0;padding:18px var(--g) calc(18px + var(--sb))}
    .sheet h2{font-size:1rem;font-weight:600}.sheet .sub{font-size:.76rem;color:var(--mute);margin-bottom:14px}
    .sc{margin-top:5px;font-size:.78rem;font-weight:600;color:var(--primary);min-height:1.2em}.sc.zero{color:var(--bad)}
    .seg{display:flex;gap:6px}.seg button{flex:1;min-height:46px;border:2px solid transparent;border-radius:12px;background:#eef0f6;font-family:inherit;font-size:.9rem;cursor:pointer}
    .seg button.on{border-color:var(--primary);background:#efeaf9;color:var(--primary);font-weight:600}
    .total{display:flex;justify-content:space-between;align-items:center;margin:4px 0 14px;padding:12px 14px;border-radius:14px;background:#f6f7fb;font-size:.9rem}
    .total b{font-size:1.3rem;color:var(--primary)}
    .err{margin-bottom:10px;padding:10px 12px;border-radius:12px;background:#fee2e2;color:#991b1b;font-size:.82rem;display:none}
    .toast{position:fixed;left:50%;bottom:calc(24px + var(--sb));transform:translateX(-50%);z-index:80;padding:11px 18px;border-radius:30px;background:#1c1b29;color:#fff;font-size:.84rem;display:none}
  </style>
</head>
<body>
<div class="app">
  <header class="top">
    <a href="admin_fitness.php" class="back" aria-label="กลับ"><i class="fas fa-chevron-left"></i></a>
    <div><h1>กรอกคะแนนสมรรถภาพ</h1><p>ค้นหาชื่อ/รหัส → กรอกผล → บันทึก แล้วค้นคนต่อไป</p></div>
  </header>

  <?php if ($flash): ?><div class="flash <?= !empty($flash['ok']) ? 'ok' : 'bad' ?>"><?= h($flash['message'] ?? '') ?></div><?php endif; ?>

  <?php if ($load_error): ?>
    <div class="card empty">โหลดข้อมูลไม่ได้ — ตรวจว่ารัน <b>fitness_setup.sql</b> แล้ว</div>
  <?php else: ?>
  <section class="card">
    <label class="l" for="roundSel">ครั้งที่ทดสอบ</label>
    <select class="input" id="roundSel">
      <?php foreach ($rounds as $r): ?>
        <option value="<?= (int)$r['id'] ?>"<?= (int)$r['id'] === $sel ? ' selected' : '' ?>>ครั้งที่ <?= (int)$r['round_no'] ?><?= $r['title'] ? ' · ' . h($r['title']) : '' ?></option>
      <?php endforeach; ?>
      <?php if (!$rounds): ?><option value="0">ยังไม่มีครั้งที่ทดสอบ</option><?php endif; ?>
    </select>
    <details style="margin-top:12px">
      <summary><i class="fas fa-plus"></i> สร้างครั้งใหม่</summary>
      <form method="post" action="" style="margin-top:12px">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="new_round">
        <div class="grid3">
          <div><label class="l">ครั้งที่</label><input class="input" type="number" name="round_no" min="1" max="999" value="<?= (int)$next_no ?>" required></div>
          <div><label class="l">วันที่ทดสอบ</label><input class="input" type="date" name="test_date"></div>
          <div><label class="l">ชื่อรอบ</label><input class="input" type="text" name="title" maxlength="100" placeholder="ไม่บังคับ"></div>
        </div>
        <button class="btn btn-primary btn-sm" style="margin-top:12px" type="submit">สร้าง</button>
      </form>
    </details>
  </section>

  <?php if ($sel): ?>
  <section class="card">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px">
      <div><b id="prog" style="font-size:.95rem"></b><div style="font-size:.74rem;color:var(--mute)" id="progSub"></div></div>
      <button class="btn btn-soft btn-sm" id="addBtn"><i class="fas fa-user-plus"></i> เพิ่มรายชื่อ</button>
    </div>
    <div class="bar"><i id="barFill" style="width:0"></i></div>
    <input class="input" type="search" id="q" placeholder="ค้นหาชื่อหรือรหัส" style="margin-top:12px">
    <div class="chips" id="chips"></div>
    <div id="list" style="margin-top:6px"></div>
  </section>
  <?php endif; ?>
  <?php endif; ?>
</div>

<div class="ov" id="ov">
  <div class="sheet" role="dialog" aria-modal="true">
    <h2 id="shTitle"></h2><div class="sub" id="shSub"></div>
    <div class="err" id="shErr"></div>

    <div id="newBox" hidden>
      <div class="grid2"><div class="field"><label class="l">รหัส *</label><input class="input" id="fCode" maxlength="20" inputmode="numeric"></div>
        <div class="field"><label class="l">ชื่อ-สกุล *</label><input class="input" id="fName" maxlength="150"></div></div>
      <div class="grid2"><div class="field"><label class="l">หมวด</label><input class="input" id="fPlt" type="number" min="0" max="99" inputmode="numeric"></div>
        <div class="field"><label class="l">ร้อย</label><input class="input" id="fCom" type="number" min="0" max="99" inputmode="numeric"></div></div>
    </div>

    <div class="field"><label class="l">สถานะ</label>
      <div class="seg" id="stSeg"><button type="button" data-v="tested">ทดสอบ</button><button type="button" data-v="absent">ไม่ได้ทดสอบ</button><button type="button" data-v="resigned">ลาออก</button></div></div>

    <div id="scoreBox">
      <div class="grid2">
        <div class="field"><label class="l">อายุ (ปี)</label><input class="input" id="fAge" type="number" min="10" max="70" inputmode="numeric"></div>
        <div class="field"><label class="l">เพศ</label><div class="seg" id="sexSeg"><button type="button" data-v="M">ชาย</button><button type="button" data-v="F">หญิง</button></div></div>
      </div>
      <div class="grid2">
        <div class="field"><label class="l">ดึงข้อ (ครั้ง)</label><input class="input" id="fPull" type="number" min="0" max="999" inputmode="numeric"><div class="sc" id="sPull"></div></div>
        <div class="field"><label class="l">ดันพื้น (ครั้ง/2 นาที)</label><input class="input" id="fPush" type="number" min="0" max="999" inputmode="numeric"><div class="sc" id="sPush"></div></div>
        <div class="field"><label class="l">ลุก-นั่ง (ครั้ง/2 นาที)</label><input class="input" id="fSit" type="number" min="0" max="999" inputmode="numeric"><div class="sc" id="sSit"></div></div>
        <div class="field"><label class="l">วิ่ง 2 กม. (นาที.วินาที)</label><input class="input" id="fRun" type="text" inputmode="decimal" placeholder="เช่น 9.45"><div class="sc" id="sRun"></div></div>
      </div>
      <div class="total"><span>คะแนนรวม</span><span><b id="tTotal">0</b> / 400 · <span id="tPct">0%</span></span></div>
    </div>

    <div class="field"><label class="l">หมายเหตุ</label><input class="input" id="fNote" maxlength="100"></div>
    <div class="grid2">
      <button class="btn btn-gray" id="cancelBtn" type="button">ปิด</button>
      <button class="btn btn-primary" id="saveBtn" type="button">บันทึก</button>
    </div>
  </div>
</div>
<div class="toast" id="toast"></div>

<script>
(function () {
  'use strict';
  var CSRF = <?= json_encode($csrf) ?>, RID = <?= (int)$sel ?>, ROWS = <?= json_encode($rows, $jf) ?>, STD = <?= json_encode(FIT_STD, $jf) ?>;
  var LV = <?= json_encode(FIT_LEVELS) ?>, BR = [[14,16],[17,21],[22,26],[27,31],[32,36],[37,41],[42,46],[47,51],[52,55],[56,60]];
  function $(i) { return document.getElementById(i); }
  function el(t, c, x) { var n = document.createElement(t); if (c) n.className = c; if (x != null) n.textContent = x; return n; }

  $('roundSel') && $('roundSel').addEventListener('change', function () { location.search = '?round=' + this.value; });
  if (!RID) return;

  /* ---- คำนวณคะแนน (ตรงกับ fitness_standards.php) ---- */
  function bracket(a) { for (var i = 0; i < BR.length; i++) if (a >= BR[i][0] && a <= BR[i][1]) return BR[i][0] + '-' + BR[i][1]; return a < 14 ? '14-16' : '56-60'; }
  function runSec(s) {
    var m = String(s == null ? '' : s).trim().replace(':', '.').match(/^(\d{1,2})(?:\.(\d{1,2}))?$/);
    if (!m) return null;
    var x = m[2] ? parseInt((m[2] + '0').slice(0, 2), 10) : 0;
    return x > 59 ? null : parseInt(m[1], 10) * 60 + x;
  }
  function reps(k, v, age, sex) {
    if (v == null || isNaN(v) || v < 0) return 0;
    var row = (STD[k][sex] || {})[bracket(age)] || [];
    for (var i = 0; i < row.length; i++) if (row[i] != null && row[i] > 0 && v >= row[i]) return LV[i];
    return 0;
  }
  function runScore(sec, age, sex) {
    if (sec == null || sec <= 0) return 0;
    var row = (STD.run[sex] || {})[bracket(age)] || [];
    for (var i = 0; i < row.length; i++) { var t = row[i] == null ? null : runSec(row[i]); if (t != null && sec <= t) return LV[i]; }
    return 0;
  }
  function mmss(s) { return s == null ? '–' : Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }
  function numOrNull(v) { v = String(v).trim(); return v === '' || isNaN(v) ? null : parseInt(v, 10); }

  /* ---- รายชื่อ ---- */
  var filter = 'all', cur = null, mode = 'edit', sex = 'M', status = 'tested';
  function pending(r) { return r.pullups == null && r.pushups == null && r.situps == null && r.run_sec == null && r.status !== 'resigned' && !r.note; }
  function toast(t) { var n = $('toast'); n.textContent = t; n.style.display = 'block'; clearTimeout(toast.t); toast.t = setTimeout(function () { n.style.display = 'none'; }, 2200); }

  function visible() {
    var k = $('q').value.trim().toLowerCase();
    return ROWS.filter(function (r) {
      if (k && (r.code + ' ' + (r.name || '')).toLowerCase().indexOf(k) < 0) return false;
      return filter === 'all' || (filter === 'wait' ? pending(r) : !pending(r));
    });
  }
  function render() {
    var done = ROWS.filter(function (r) { return !pending(r); }).length;
    $('prog').textContent = 'กรอกแล้ว ' + done + ' / ' + ROWS.length + ' คน';
    $('progSub').textContent = 'เหลือ ' + (ROWS.length - done) + ' คน';
    $('barFill').style.width = (ROWS.length ? done * 100 / ROWS.length : 0) + '%';
    var ch = $('chips'); ch.replaceChildren();
    [['all', 'ทั้งหมด'], ['wait', 'ยังไม่กรอก'], ['done', 'กรอกแล้ว']].forEach(function (c) {
      var b = el('button', 'chip' + (filter === c[0] ? ' on' : ''), c[1]); b.type = 'button';
      b.onclick = function () { filter = c[0]; render(); }; ch.appendChild(b);
    });
    var list = $('list'); list.replaceChildren();
    var rows = visible();
    if (!rows.length) { list.appendChild(el('div', 'empty', ROWS.length ? 'ไม่พบรายชื่อ' : 'ยังไม่มีรายชื่อในครั้งนี้ — กด "เพิ่มรายชื่อ" หรืออัปโหลดไฟล์ที่ admin_fitness.php')); return; }
    rows.forEach(function (r) {
      var p = el('div', 'person'); p.setAttribute('role', 'button');
      p.appendChild(el('span', 'code', r.code));
      var nm = el('div', 'nm'); nm.appendChild(el('b', null, r.name || '(ไม่มีชื่อ)'));
      nm.appendChild(el('span', null, 'หมวด ' + (r.platoon == null ? '–' : r.platoon) + ' / ร้อย ' + (r.company == null ? '–' : r.company) + (r.note ? ' · ' + r.note : '')));
      p.appendChild(nm);
      var tag = pending(r) ? el('span', 'tag wait', 'รอกรอก')
        : r.status === 'resigned' ? el('span', 'tag gray', 'ลาออก')
        : r.status === 'absent' ? el('span', 'tag gray', 'ไม่ได้ทดสอบ')
        : el('span', 'tag ok', r.total + '/400');
      p.appendChild(tag);
      p.onclick = function () { openSheet(r); };
      list.appendChild(p);
    });
  }

  /* ---- ฟอร์มกรอกคะแนน ---- */
  function seg(id, val) { Array.prototype.forEach.call($(id).children, function (b) { b.classList.toggle('on', b.dataset.v === val); }); }
  function setStatus(v) { status = v; seg('stSeg', v); $('scoreBox').hidden = v !== 'tested'; }
  function setSex(v) { sex = v; seg('sexSeg', v); calc(); }
  $('stSeg').onclick = function (e) { if (e.target.dataset.v) setStatus(e.target.dataset.v); };
  $('sexSeg').onclick = function (e) { if (e.target.dataset.v) setSex(e.target.dataset.v); };

  function show(id, s, v, hasInput) {
    var n = $(id); n.className = 'sc' + (hasInput && s === 0 ? ' zero' : '');
    n.textContent = hasInput ? '→ ' + s + ' คะแนน' + (s === 0 ? ' (ต่ำกว่า 50%)' : '') : '';
  }
  function calc() {
    var age = numOrNull($('fAge').value) || 17;
    var p = numOrNull($('fPull').value), u = numOrNull($('fPush').value), s = numOrNull($('fSit').value);
    var rt = $('fRun').value.trim(), rs = rt === '' ? null : runSec(rt);
    var a = reps('pull', p, age, sex), b = reps('push', u, age, sex), c = reps('sit', s, age, sex), d = runScore(rs, age, sex);
    show('sPull', a, p, p != null); show('sPush', b, u, u != null); show('sSit', c, s, s != null);
    show('sRun', d, rs, rt !== '' && rs != null);
    if (rt !== '' && rs == null) { $('sRun').className = 'sc zero'; $('sRun').textContent = 'รูปแบบเวลาไม่ถูกต้อง (9.45 = 9 นาที 45 วินาที)'; }
    var t = a + b + c + d; $('tTotal').textContent = t; $('tPct').textContent = (t / 4).toFixed(1) + '%';
  }
  ['fAge', 'fPull', 'fPush', 'fSit', 'fRun'].forEach(function (i) { $(i).addEventListener('input', calc); });

  function openSheet(r) {
    cur = r; mode = r ? 'edit' : 'new';
    $('shErr').style.display = 'none';
    $('newBox').hidden = !!r;
    $('shTitle').textContent = r ? (r.name || r.code) : 'เพิ่มรายชื่อใหม่';
    $('shSub').textContent = r ? 'รหัส ' + r.code + ' · หมวด ' + (r.platoon == null ? '–' : r.platoon) + ' / ร้อย ' + (r.company == null ? '–' : r.company) : 'กรอกรหัสและชื่อ แล้วใส่ผลทดสอบ';
    ['fCode', 'fName', 'fPlt', 'fCom'].forEach(function (i) { $(i).value = ''; });
    $('fAge').value = r && r.age != null ? r.age : '';
    $('fPull').value = r && r.pullups != null ? r.pullups : '';
    $('fPush').value = r && r.pushups != null ? r.pushups : '';
    $('fSit').value = r && r.situps != null ? r.situps : '';
    $('fRun').value = r && r.run_sec != null ? Math.floor(r.run_sec / 60) + '.' + ('0' + (r.run_sec % 60)).slice(-2) : '';
    $('fNote').value = r && r.note ? r.note : '';
    sex = 'M'; seg('sexSeg', 'M');
    setStatus(r && !pending(r) ? r.status : 'tested');
    calc();
    $('ov').classList.add('on');
    setTimeout(function () { (r ? $('fAge').value ? $('fPull') : $('fAge') : $('fCode')).focus(); }, 80);
  }
  function closeSheet() { $('ov').classList.remove('on'); }
  $('cancelBtn').onclick = closeSheet;
  $('ov').addEventListener('click', function (e) { if (e.target === this) closeSheet(); });
  $('addBtn').onclick = function () { openSheet(null); };

  function err(m) { var n = $('shErr'); n.textContent = m; n.style.display = 'block'; n.scrollIntoView({ block: 'nearest' }); }

  function save() {
    var code = mode === 'new' ? $('fCode').value.trim() : cur.code;
    var body = {
      csrf: CSRF, round_id: RID, mode: mode, code: code, name: $('fName').value, platoon: $('fPlt').value, company: $('fCom').value,
      status: status, sex: sex, age: $('fAge').value, pullups: $('fPull').value, pushups: $('fPush').value, situps: $('fSit').value,
      run: $('fRun').value, note: $('fNote').value
    };
    var btns = [$('saveBtn')]; btns.forEach(function (b) { b.disabled = true; });
    fetch('admin_fitness_entry.php?action=save', {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body)
    }).then(function (r) { return r.json().catch(function () { return { ok: false, message: 'เซิร์ฟเวอร์ตอบกลับไม่ถูกต้อง' }; }); })
      .then(function (d) {
        btns.forEach(function (b) { b.disabled = false; });
        if (!d.ok) { err(d.message || 'บันทึกไม่สำเร็จ'); return; }
        var idx = -1; ROWS.forEach(function (r, i) { if (r.code === d.row.code) idx = i; });
        if (idx < 0) { ROWS.push(d.row); ROWS.sort(function (a, b) { return a.code < b.code ? -1 : 1; }); } else ROWS[idx] = d.row;
        render();
        toast('บันทึก ' + (d.row.name || d.row.code) + ' แล้ว');
        closeSheet(); $('q').value = ''; filter = filter === 'done' ? 'all' : filter; render(); $('q').focus();
      })
      .catch(function () { btns.forEach(function (b) { b.disabled = false; }); err('เชื่อมต่อเซิร์ฟเวอร์ไม่ได้ กรุณาลองใหม่'); });
  }
  $('saveBtn').onclick = save;
  $('fRun').addEventListener('keydown', function (e) { if (e.key === 'Enter') save(); });
  $('q').addEventListener('keydown', function (e) { if (e.key === 'Enter') { var v = visible(); if (v.length === 1) { e.preventDefault(); openSheet(v[0]); } } });
  $('q').addEventListener('input', render);
  render();
})();
</script>
</body>
</html>
