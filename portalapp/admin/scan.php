<?php
/**
 * scan.php — สแกนกระดาษคำตอบ OMR สมรรถภาพทางกาย (MTTS) · วางไว้โฟลเดอร์ admin/ ข้าง admin_fitness_entry.php
 *  - อัปโหลดรูป/ไฟล์สแกน หรือ "กล้องเว็บแคมสด" (live) พร้อม log
 *  - ภาพ A4 แนวนอนที่มี 3 แผ่นย่อย ระบบหาสี่เหลี่ยมดำ 12 จุดแล้วแยกเป็น 3 แผ่นเอง (รูปแผ่นเดียว = 4 จุด, 2 แผ่น = 8 จุด)
 *  - รหัส 5 หลัก · ดึงข้อ 2 หลัก · ดันพื้น 3 หลัก · ลุกนั่ง 3 หลัก · วิ่ง นาที 2 หลัก + วินาที 2 หลัก
 *  - ?action=sheet = หน้าพิมพ์กระดาษคำตอบ (A4 แนวนอน 3 แผ่น) สร้างจาก LAYOUT ชุดเดียวกับตัวอ่าน
 *  - บันทึกลง fitness_results และคิดคะแนนใหม่ฝั่งเซิร์ฟเวอร์ตาม fitness_standards.php
 * ไฟล์ที่ต้องมี: db.php, fitness_standards.php
 * หมายเหตุ: กล้องเว็บแคมใช้ได้เฉพาะหน้าที่เปิดผ่าน https:// (หรือ localhost)
 */
date_default_timezone_set('Asia/Bangkok');
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/fitness_standards.php';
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
if (admin_identity() === null) { header('Location: ' . ADMIN_LOGIN_URL); exit(); }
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

/**
 * LAYOUT กระดาษ 1 แผ่น (หน่วย มม., แผ่น 99 x 210) — ใช้ทั้งตอนพิมพ์และตอนอ่าน ห้ามแก้ฝั่งเดียว
 * แต่ละแถว = 1 หลัก (ฝน 0-9) ; ดันพื้น/ลุกนั่ง 3 แถว (ร้อย สิบ หน่วย)
 */
function omr_layout(): array
{
    $cols = [];
    for ($i = 0; $i < 10; $i++) { $cols[] = 33 + 6 * $i; }
    $groups = [
        ['id',      5,  48.0, 'รหัสประจำตัว',                ['หลัก 1', 'หลัก 2', 'หลัก 3', 'หลัก 4', 'หลัก 5']],
        ['pullups', 2,  87.5, 'ดึงข้อ (ครั้ง)',              ['สิบ', 'หน่วย']],
        ['pushups', 3, 107.5, 'ดันพื้น (ครั้ง)',             ['ร้อย', 'สิบ', 'หน่วย']],
        ['situps',  3, 134.0, 'ลุกนั่ง (ครั้ง)',             ['ร้อย', 'สิบ', 'หน่วย']],
        ['run',     2, 160.5, 'วิ่ง 2 กม. (นาที . วินาที)',  ['น.สิบ', 'น.หน่วย']],
        ['run',     2, 173.5, '',                            ['ว.สิบ', 'ว.หน่วย']],
    ];
    $rows = []; $titles = [];
    foreach ($groups as [$field, $n, $y0, $title, $labels]) {
        if ($title !== '') { $titles[] = ['text' => $title, 'y' => $y0 - 9]; } // y = ขอบบนของแถบหัวข้อสีเทา
        for ($k = 0; $k < $n; $k++) { $rows[] = ['field' => $field, 'y' => $y0 + 6.5 * $k, 'label' => $labels[$k]]; }
    }
    return [
        'cols' => $cols, 'rows' => $rows, 'titles' => $titles, 'D' => 8.0,
        'marks' => [[8.5, 8.5], [90.5, 8.5], [8.5, 201.5], [90.5, 201.5]], // TL, TR, BL, BR
        'slip' => [99, 210],
    ];
}

$action = $_GET['action'] ?? '';

/* ---------- หน้าพิมพ์กระดาษคำตอบ A4 แนวนอน 3 แผ่น ---------- */
if ($action === 'sheet') {
    $L = omr_layout();
    [$sw, $sh] = $L['slip'];
    $f = fn($v) => number_format((float)$v, 2, '.', '');
    $svg = function (int $n) use ($L, $sw, $sh, $f): string {
        $o = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $sw . ' ' . $sh . '" width="' . $sw . 'mm" height="' . $sh . 'mm" font-family="Sarabun, Tahoma, sans-serif">';
        if ($n > 0) { $o .= '<line x1="0.2" y1="0" x2="0.2" y2="' . $sh . '" stroke="#aaa" stroke-width="0.2" stroke-dasharray="2 2"/>'; }
        foreach ($L['marks'] as [$mx, $my]) {
            $o .= '<rect x="' . $f($mx - $L['D'] / 2) . '" y="' . $f($my - $L['D'] / 2) . '" width="' . $L['D'] . '" height="' . $L['D'] . '" fill="#000"/>';
        }
        $o .= '<text x="49.5" y="15.5" text-anchor="middle" font-size="4.6" font-weight="700">แบบบันทึกผลสมรรถภาพทางกาย</text>';
        $o .= '<text x="49.5" y="20.5" text-anchor="middle" font-size="2.6" fill="#444">ใช้ดินสอ 2B ฝนวงกลมให้ดำเต็มวง</text>';
        $ln = fn($x1, $x2, $y) => '<line x1="' . $x1 . '" y1="' . $y . '" x2="' . $x2 . '" y2="' . $y . '" stroke="#222" stroke-width="0.25"/>';
        $o .= '<text x="11" y="28" font-size="3">ชื่อ-สกุล</text>' . $ln(24, 88, 28.4);
        $o .= '<text x="11" y="34.5" font-size="3">สังกัด</text>' . $ln(21, 52, 34.9);
        $o .= '<text x="56" y="34.5" font-size="3">วันที่</text>' . $ln(63, 88, 34.9);
        foreach ($L['titles'] as $t) {
            $o .= '<rect x="9" y="' . $f($t['y']) . '" width="81" height="4.5" fill="#e2e2e2"/>';
            $o .= '<text x="49.5" y="' . $f($t['y'] + 3.3) . '" text-anchor="middle" font-size="3.1" font-weight="700">' . h($t['text']) . '</text>';
        }
        foreach ($L['rows'] as $r) {
            $y = $r['y'];
            $o .= '<rect x="3.2" y="' . $f($y - 1) . '" width="4" height="2" fill="#000"/><rect x="91.8" y="' . $f($y - 1) . '" width="4" height="2" fill="#000"/>';
            $o .= '<text x="10" y="' . $f($y + 0.9) . '" font-size="2.4" fill="#333">' . h($r['label']) . '</text>';
            $o .= '<rect x="21" y="' . $f($y - 2.5) . '" width="6" height="5" fill="none" stroke="#333" stroke-width="0.25"/>';
            foreach ($L['cols'] as $d => $cx) {
                $o .= '<circle cx="' . $f($cx) . '" cy="' . $f($y) . '" r="2.4" fill="none" stroke="#333" stroke-width="0.25"/>';
                $o .= '<text x="' . $f($cx) . '" y="' . $f($y + 0.95) . '" text-anchor="middle" font-size="2.7" fill="#999">' . $d . '</text>';
            }
        }
        $o .= '<text x="49.5" y="189.5" text-anchor="middle" font-size="2.2" fill="#444">ตัวอย่าง: วิ่ง 11.00 → ฝน 1 1 0 0 · รหัส 5 หลัก · เลขน้อยกว่า 10 เติม 0 นำหน้า</text>';
        $o .= '<text x="49.5" y="193.5" text-anchor="middle" font-size="2.2" fill="#444">ดึงข้อ 2 หลัก · ดันพื้น/ลุกนั่ง 3 หลัก เช่น 45 ครั้ง → ฝน 0 4 5 · ช่องสี่เหลี่ยมไว้เขียนตัวเลขกำกับ</text>';
        return $o . '</svg>';
    };
    ?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>พิมพ์กระดาษคำตอบสมรรถภาพทางกาย (A4 แนวนอน 3 แผ่น)</title>
<style>
  @page { size: A4 landscape; margin: 0; }
  html, body { margin: 0; background: #8a8f98; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .sheet { width: 297mm; height: 210mm; display: flex; background: #fff; margin: 0 auto; }
  .sheet svg { display: block; flex: none; }
  .tb { position: fixed; top: 8px; left: 8px; background: #fff; padding: 8px 12px; border-radius: 8px; font: 14px "Sarabun", Tahoma, sans-serif; box-shadow: 0 2px 8px #0004; max-width: 260px; }
  .tb button { font: inherit; padding: 6px 14px; margin-bottom: 6px; }
  @media print { html, body { background: #fff; } .tb { display: none; } }
</style>
</head>
<body>
<div class="tb">
  <button onclick="print()">พิมพ์</button><br>
  พิมพ์ที่ขนาด 100% (ไม่ใช้ Fit to page) · กระดาษ A4 แนวนอน · ตัดตามเส้นประเป็น 3 แผ่น
</div>
<div class="sheet"><?= $svg(0) . $svg(1) . $svg(2) ?></div>
</body>
</html>
    <?php
    exit;
}

/* ---------- ค้นชื่อ/อายุ/ผลเดิมจากรหัสนักเรียน ---------- */
if ($action === 'lookup') {
    $rid = (int)($_GET['round'] ?? 0);
    $codes = array_values(array_unique(array_filter(
        explode(',', (string)($_GET['codes'] ?? '')),
        fn($c) => preg_match('/^\d{5}$/', $c) === 1
    )));
    $out = [];
    if ($codes) {
        try {
            $in = implode(',', array_fill(0, count($codes), '?'));
            $st = $conn->prepare("SELECT s.student_code, s.prefix, s.first_name, s.last_name, s.gender, s.age AS s_age,
                                         r.age AS r_age, r.pullups, r.pushups, r.situps, r.run_sec
                                    FROM students s
                                    LEFT JOIN fitness_results r ON r.round_id = ? AND r.student_code = s.student_code
                                   WHERE s.student_code IN ($in)");
            $st->bind_param('i' . str_repeat('s', count($codes)), $rid, ...$codes);
            $st->execute();
            $rs = $st->get_result();
            while ($r = $rs->fetch_assoc()) {
                $g = strtolower(trim((string)($r['gender'] ?? '')));
                $out[$r['student_code']] = [
                    'name' => trim(($r['prefix'] ?? '') . ' ' . ($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')),
                    'age'  => $r['r_age'] ?? $r['s_age'],
                    'sex'  => in_array($g, ['f', 'female', 'หญิง'], true) ? 'F' : 'M',
                    'prev' => ($r['pullups'] !== null || $r['pushups'] !== null || $r['situps'] !== null || $r['run_sec'] !== null),
                ];
            }
            $st->close();
        } catch (Throwable $e) {
            error_log('scan lookup: ' . $e->getMessage());
        }
    }
    json_out($out);
}

/* ---------- บันทึกผล (หลายคน) ---------- */
if ($action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body)) json_out(['error' => 'รูปแบบข้อมูลไม่ถูกต้อง'], 400);
    if (!hash_equals($csrf, (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        json_out(['error' => 'เซสชันไม่ถูกต้อง กรุณารีเฟรชหน้าแล้วลองใหม่'], 403);
    }
    $rid = (int)($body['round_id'] ?? 0);
    $st = $conn->prepare('SELECT id FROM fitness_rounds WHERE id = ? LIMIT 1');
    $st->bind_param('i', $rid); $st->execute();
    $okRound = (bool)$st->get_result()->fetch_assoc(); $st->close();
    if (!$okRound) json_out(['error' => 'ไม่พบรอบการทดสอบที่เลือก'], 404);

    $results = [];
    foreach (($body['items'] ?? []) as $i => $it) {
        $res = ['index' => $it['index'] ?? $i, 'ok' => false];
        try {
            $code = (string)($it['code'] ?? '');
            if (!preg_match('/^\d{5}$/', $code)) throw new RuntimeException('รหัสต้องเป็นตัวเลข 5 หลัก');

            $st = $conn->prepare('SELECT prefix, first_name, last_name, platoon, company FROM students WHERE student_code = ? LIMIT 1');
            $st->bind_param('s', $code); $st->execute();
            $s = $st->get_result()->fetch_assoc(); $st->close();
            if (!$s) throw new RuntimeException('ไม่พบรหัส ' . $code . ' ในฐานข้อมูลนักเรียน');

            $age = fit_int($it['age'] ?? null, 10, 70);
            if ($age === null) throw new RuntimeException('กรุณาระบุอายุ (10–70 ปี)');
            $sex = (($it['sex'] ?? '') === 'F') ? 'F' : 'M';
            $pu = fit_int($it['pullups'] ?? null, 0, 999);
            $pp = fit_int($it['pushups'] ?? null, 0, 999);
            $si = fit_int($it['situps'] ?? null, 0, 999);
            $run = fit_int($it['run_sec'] ?? null, 1, 7200);
            if ($pu === null && $pp === null && $si === null && $run === null) throw new RuntimeException('ไม่มีผลทดสอบให้บันทึก');

            $sc = [fit_score_reps('pull', $pu, $age, $sex), fit_score_reps('push', $pp, $age, $sex),
                   fit_score_reps('sit', $si, $age, $sex), fit_score_run($run, $age, $sex)];
            $total = array_sum($sc);
            $status = 'tested';

            $st = $conn->prepare('SELECT id FROM fitness_results WHERE round_id = ? AND student_code = ? LIMIT 1');
            $st->bind_param('is', $rid, $code); $st->execute();
            $ex = $st->get_result()->fetch_assoc(); $st->close();

            if ($ex) {
                $id = (int)$ex['id'];
                $st = $conn->prepare('UPDATE fitness_results SET age=?, pullups=?, pushups=?, situps=?, run_sec=?,
                                      score_pullup=?, score_pushup=?, score_situp=?, score_run=?, total_score=?, status=? WHERE id=?');
                $st->bind_param('iiiiiiiiiisi', $age, $pu, $pp, $si, $run, $sc[0], $sc[1], $sc[2], $sc[3], $total, $status, $id);
            } else {
                $name = cut(trim(($s['prefix'] ?? '') . ' ' . ($s['first_name'] ?? '') . ' ' . ($s['last_name'] ?? '')), 150);
                $plt = fit_int($s['platoon'] ?? null, 1, 99);
                $com = fit_int($s['company'] ?? null, 1, 99);
                $st = $conn->prepare('INSERT INTO fitness_results (round_id, student_code, full_name, platoon, company, age, pullups, pushups, situps, run_sec,
                                      score_pullup, score_pushup, score_situp, score_run, total_score, status)
                                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $st->bind_param('iss' . str_repeat('i', 12) . 's', $rid, $code, $name, $plt, $com, $age, $pu, $pp, $si, $run,
                                $sc[0], $sc[1], $sc[2], $sc[3], $total, $status);
            }
            $st->execute(); $st->close();
            $res['ok'] = true;
            $res['total'] = $total;
        } catch (Throwable $e) {
            $res['error'] = $e instanceof RuntimeException ? $e->getMessage() : 'บันทึกไม่สำเร็จ';
            if (!($e instanceof RuntimeException)) error_log('scan save: ' . $e->getMessage());
        }
        $results[] = $res;
    }
    json_out(['results' => $results]);
}

/* ---------- หน้าเว็บ ---------- */
$rounds = [];
$rs = $conn->query('SELECT id, round_no, title, test_date FROM fitness_rounds ORDER BY round_no DESC');
while ($r = $rs->fetch_assoc()) { $rounds[] = $r; }
$selRound = (int)($_GET['round'] ?? ($rounds[0]['id'] ?? 0));

$L = omr_layout();
$jsLayout = [
    'cols'  => $L['cols'],
    'rows'  => array_map(fn($r) => ['field' => $r['field'], 'y' => $r['y']], $L['rows']),
    'marks' => $L['marks'],
];
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>สแกนกระดาษคำตอบสมรรถภาพทางกาย</title>
<link href="https://fonts.googleapis.com/css2?family=Sarabun:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
  :root { --bg:#f3f1f8; --card:#fff; --ink:#221c33; --mut:#6d6780; --line:#e3deee; --soft:#f7f5fc;
          --pri:#5b34b0; --pri2:#44248c; --ok:#15803d; --warn:#b45309; --bad:#b91c1c; }
  @media (prefers-color-scheme: dark) { :root { --bg:#131119; --card:#1d1a27; --ink:#ece9f4; --mut:#a29cb5; --line:#322d42; --soft:#242030;
          --pri:#8a63e0; --pri2:#3a2478; --ok:#4ade80; --warn:#fbbf24; --bad:#f87171; } }
  * { box-sizing:border-box; }
  [hidden] { display:none !important; }
  body { margin:0; background:var(--bg); color:var(--ink); font:15px/1.5 "Sarabun",system-ui,sans-serif; }

  header { background:var(--pri2); color:#fff; padding:14px 20px; display:flex; flex-wrap:wrap; gap:10px; align-items:center; justify-content:space-between; }
  h1 { margin:0; font-size:19px; }
  nav { display:flex; flex-wrap:wrap; gap:8px; }
  nav a { color:#fff; text-decoration:none; font-size:14px; padding:6px 12px; border:1px solid #ffffff55; border-radius:8px; }
  nav a:hover { background:#ffffff22; }

  main { display:grid; grid-template-columns:300px minmax(0,1fr); gap:18px; max-width:1320px; margin:0 auto; padding:18px; align-items:start; }
  aside { position:sticky; top:18px; background:var(--card); border:1px solid var(--line); border-radius:14px; }
  .step { padding:16px; display:grid; gap:10px; }
  .step + .step { border-top:1px solid var(--line); }
  .step h2 { margin:0; font-size:15px; display:flex; gap:8px; align-items:center; }
  .step h2 b { width:24px; height:24px; border-radius:50%; background:var(--pri); color:#fff; display:grid; place-items:center; font-size:13px; }

  select, input[type=text], input[type=number] { font:inherit; color:var(--ink); background:var(--soft); border:1px solid var(--line); border-radius:8px; padding:7px 10px; width:100%; min-width:0; }
  button { font:inherit; font-weight:600; border:1px solid var(--line); background:var(--card); color:var(--ink); padding:9px 14px; border-radius:9px; cursor:pointer; }
  button:hover:not(:disabled) { border-color:var(--pri); }
  button.pri { background:var(--pri); border-color:var(--pri); color:#fff; }
  button:disabled { opacity:.45; cursor:default; }
  :focus-visible { outline:3px solid var(--pri); outline-offset:2px; }
  input[type=checkbox] { accent-color:var(--pri); width:16px; height:16px; flex:none; margin:3px 0 0; }
  .chk { display:flex; gap:8px; align-items:flex-start; font-size:14px; }
  .hint { color:var(--mut); font-size:13px; margin:0; }

  .work { display:grid; gap:16px; min-width:0; }
  #camWrap { display:grid; grid-template-columns:minmax(0,3fr) minmax(0,2fr); gap:14px; }
  .vid { position:relative; background:#000; border-radius:14px; overflow:hidden; line-height:0; align-self:start; }
  .vid video { width:100%; display:block; }
  .vid video.flip { transform:rotate(180deg); }
  .vid canvas { position:absolute; inset:0; width:100%; height:100%; pointer-events:none; }
  #log { background:#17141f; color:#d9d6e3; font:12.5px/1.6 ui-monospace,Consolas,monospace; height:320px; overflow:auto; padding:10px 12px; border-radius:14px; white-space:pre-wrap; }
  #log .ln.ok { color:#4ade80; } #log .ln.warn { color:#fbbf24; } #log .ln.bad { color:#f87171; }
  #drop { border:2px dashed var(--line); border-radius:14px; padding:30px 20px; text-align:center; background:var(--card); color:var(--mut); }
  #drop strong { display:block; color:var(--ink); font-size:17px; margin-bottom:4px; }
  #drop.over { border-color:var(--pri); background:var(--soft); }

  #list { display:grid; grid-template-columns:repeat(auto-fill,minmax(min(100%,400px),1fr)); gap:14px; }
  .card { background:var(--card); border:1px solid var(--line); border-radius:14px; padding:14px; display:flex; gap:14px; align-items:flex-start; }
  .card.err { border-color:var(--bad); }
  .card.done { border-color:var(--ok); background:color-mix(in srgb,var(--ok) 6%,var(--card)); }
  .prev { width:130px; flex:none; }
  .prev canvas { width:100%; border:1px solid var(--line); border-radius:8px; display:block; }
  .fields { flex:1; min-width:0; display:grid; grid-template-columns:96px minmax(0,1fr); gap:7px 10px; align-items:center; }
  .fields label { color:var(--mut); font-size:13px; }
  .fields input.w, .fields select.w { border-color:var(--warn); background:color-mix(in srgb,var(--warn) 14%,var(--card)); }
  .run { display:flex; gap:6px; align-items:center; font-size:13px; }
  .who, .msg, .act { grid-column:1/-1; font-size:13px; }
  .msg:empty { display:none; }
  .who.ok, .msg.ok { color:var(--ok); } .who.bad, .msg.bad { color:var(--bad); }
  .act { display:flex; gap:8px; align-items:center; flex-wrap:wrap; border-top:1px solid var(--line); padding-top:10px; }
  .act label { display:flex; gap:6px; align-items:center; margin-right:auto; color:var(--ink); font-size:14px; }
  .act input { margin:0; }
  .act button { padding:5px 11px; font-size:13px; }

  @media (max-width:1100px) { #camWrap { grid-template-columns:1fr; } #log { height:180px; } }
  @media (max-width:760px) { main { grid-template-columns:1fr; padding:12px; gap:12px; } aside { position:static; } }
  @media (max-width:460px) { .card { flex-direction:column; } .prev { align-self:center; } .fields { width:100%; flex:none; } }
</style>
</head>
<body>
<header>
  <h1>สแกนกระดาษคำตอบสมรรถภาพทางกาย</h1>
  <nav>
    <a href="admin_fitness_entry.php?round=<?= (int)$selRound ?>">กรอกคะแนนรายคน</a>
    <a href="?action=sheet" target="_blank">พิมพ์กระดาษคำตอบ</a>
  </nav>
</header>
<main>
  <aside>
    <div class="step">
      <h2><b>1</b> เลือกรอบการทดสอบ</h2>
      <select id="round" aria-label="รอบการทดสอบ">
        <?php foreach ($rounds as $r): ?>
          <option value="<?= (int)$r['id'] ?>"<?= (int)$r['id'] === $selRound ? ' selected' : '' ?>>ครั้งที่ <?= (int)$r['round_no'] ?><?= $r['test_date'] ? ' · ' . h($r['test_date']) : '' ?><?= $r['title'] ? ' · ' . h($r['title']) : '' ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="step">
      <h2><b>2</b> นำเข้ากระดาษคำตอบ</h2>
      <button class="pri" id="pick">เลือกรูป / ไฟล์สแกน</button>
      <input id="file" type="file" accept="image/*" capture="environment" multiple hidden>
      <button id="camBtn">📷 เปิดกล้อง (live)</button>
      <select id="camSel" title="เลือกกล้อง" aria-label="เลือกกล้อง"><option value="">กล้องเริ่มต้น</option></select>
      <label class="chk"><input type="checkbox" id="flip"> กลับภาพกล้อง 180°</label>
      <label class="chk"><input type="checkbox" id="relax"> รับแผ่นที่เว้นว่างบางช่อง</label>
    </div>
    <div class="step">
      <h2><b>3</b> ตรวจสอบและบันทึก</h2>
      <p class="hint">ช่องสีส้มคือฝนไม่ชัด ไม่ฝน หรือฝนซ้อน กรุณาตรวจก่อนบันทึก</p>
      <label class="chk"><input type="checkbox" id="autoSave"> บันทึกอัตโนมัติเมื่ออ่านครบและพบรหัส (โหมดกล้อง)</label>
      <button class="pri" id="saveAll" disabled>บันทึกที่เลือกทั้งหมด</button>
      <span id="count" class="hint"></span>
    </div>
  </aside>
  <div class="work">
    <section id="camWrap" hidden>
      <div class="vid"><video id="cam" playsinline muted></video><canvas id="ov"></canvas></div>
      <div id="log"></div>
    </section>
    <div id="drop"><strong>ลากรูปมาวางที่นี่</strong>รูป A4 แนวนอน 3 แผ่นจะถูกแยกให้อัตโนมัติ ต้องเห็นสี่เหลี่ยมดำมุมกระดาษครบทุกแผ่น</div>
    <div id="list"></div>
    <p class="hint">ระบบอ่านค่าในเบราว์เซอร์ ไม่อัปโหลดรูปไปเซิร์ฟเวอร์ โหมดกล้องจะรอให้ค่านิ่ง 3 เฟรมแล้วเพิ่มเข้ารายการเอง (กล้อง 1080p ขึ้นไปแม่นที่สุด)</p>
  </div>
</main>

<script>
const LAYOUT = <?= json_encode($jsLayout) ?>;
const CSRF = <?= json_encode($csrf) ?>;
const STABLE_FRAMES = 3;
const $ = (s, el = document) => el.querySelector(s);

/* ================= OMR core ================= */
function toGray(canvas) {
  const w = canvas.width, h = canvas.height;
  const d = canvas.getContext('2d').getImageData(0, 0, w, h).data;
  const g = new Uint8ClampedArray(w * h);
  for (let i = 0, j = 0; i < d.length; i += 4, j++) g[j] = (d[i] * 299 + d[i + 1] * 587 + d[i + 2] * 114) / 1000;
  // ปรับระดับสีกระดาษให้เป็นขาว (ลดผลจากแสง)
  const hist = new Uint32Array(256); for (let i = 0; i < g.length; i += 7) hist[g[i]]++;
  let tot = 0; for (const v of hist) tot += v; let acc = 0, paper = 255;
  for (let v = 0; v < 256; v++) { acc += hist[v]; if (acc >= tot * 0.9) { paper = Math.max(v, 100); break; } }
  const k = 255 / paper; for (let i = 0; i < g.length; i++) g[i] = Math.min(255, g[i] * k);
  return { g, w, h };
}
function otsu(g) {
  const hist = new Uint32Array(256); for (let i = 0; i < g.length; i += 3) hist[g[i]]++;
  let tot = 0, sum = 0; for (let i = 0; i < 256; i++) { tot += hist[i]; sum += i * hist[i]; }
  let wB = 0, sB = 0, best = 0, th = 128;
  for (let t = 0; t < 256; t++) { wB += hist[t]; if (!wB) continue; const wF = tot - wB; if (!wF) break; sB += t * hist[t];
    const mB = sB / wB, mF = (sum - sB) / wF, v = wB * wF * (mB - mF) ** 2; if (v > best) { best = v; th = t; } }
  return th;
}
function solveH(src, dst) {
  const A = [], b = [];
  for (let i = 0; i < 4; i++) { const [x, y] = src[i], [u, v] = dst[i];
    A.push([x, y, 1, 0, 0, 0, -u * x, -u * y]); b.push(u); A.push([0, 0, 0, x, y, 1, -v * x, -v * y]); b.push(v); }
  const n = 8; for (let i = 0; i < n; i++) A[i].push(b[i]);
  for (let c = 0; c < n; c++) { let p = c; for (let r = c + 1; r < n; r++) if (Math.abs(A[r][c]) > Math.abs(A[p][c])) p = r;
    [A[c], A[p]] = [A[p], A[c]]; for (let r = 0; r < n; r++) if (r !== c) { const f = A[r][c] / A[c][c]; for (let k = c; k <= n; k++) A[r][k] -= f * A[c][k]; } }
  return [...A.map((r, i) => r[n] / r[i]), 1];
}
const proj = (H, x, y) => { const d = H[6] * x + H[7] * y + 1; return [(H[0] * x + H[1] * y + H[2]) / d, (H[3] * x + H[4] * y + H[5]) / d]; };
const median = a => { const s = [...a].sort((x, y) => x - y); return s[Math.floor(s.length / 2)]; };

/* หาสี่เหลี่ยมดำทึบทั้งภาพ (เครื่องหมายมุมของทุกแผ่น) */
function findSquares(img, th, minFill = 0.85, minCorners = 3) {
  const { g, w, h } = img, N = w * h, seen = new Uint8Array(N), stack = new Int32Array(N);
  const maxS = Math.max(w, h) * 0.10, minS = Math.max(6, Math.min(w, h) * 0.012), out = [];
  for (let i = 0; i < N; i++) {
    if (seen[i] || g[i] >= th) continue;
    let sp = 0, area = 0, mnx = 1e9, mxx = -1, mny = 1e9, mxy = -1;
    stack[sp++] = i; seen[i] = 1;
    while (sp) {
      const p = stack[--sp], x = p % w, y = (p - x) / w; area++;
      if (x < mnx) mnx = x; if (x > mxx) mxx = x; if (y < mny) mny = y; if (y > mxy) mxy = y;
      if (x > 0 && !seen[p - 1] && g[p - 1] < th) { seen[p - 1] = 1; stack[sp++] = p - 1; }
      if (x < w - 1 && !seen[p + 1] && g[p + 1] < th) { seen[p + 1] = 1; stack[sp++] = p + 1; }
      if (y > 0 && !seen[p - w] && g[p - w] < th) { seen[p - w] = 1; stack[sp++] = p - w; }
      if (y < h - 1 && !seen[p + w] && g[p + w] < th) { seen[p + w] = 1; stack[sp++] = p + w; }
    }
    const bw = mxx - mnx + 1, bh = mxy - mny + 1, fill = area / (bw * bh), asp = bw / bh;
    if (bw < minS || bh < minS || bw > maxS || bh > maxS || fill < minFill || asp < 0.7 || asp > 1.43) continue;
    // สี่เหลี่ยมจริงต้องดำถึงมุม (วงกลมที่ฝนดำจะไม่ดำที่มุม) — ตรวจ 4 มุมของกรอบ ต้องดำอย่างน้อย 3 จุด
    const ix = Math.max(1, Math.round(0.12 * bw)), iy = Math.max(1, Math.round(0.12 * bh));
    const cornersDark = (g[(mny + iy) * w + mnx + ix] < th) + (g[(mny + iy) * w + mxx - ix] < th) + (g[(mxy - iy) * w + mnx + ix] < th) + (g[(mxy - iy) * w + mxx - ix] < th);
    if (cornersDark < minCorners) continue;
    out.push({ x: (mnx + mxx) / 2, y: (mny + mxy) / 2, s: (bw + bh) / 2, w: bw, h: bh });
  }
  return out;
}
/* แยกแผ่น: 4 จุด = 1 แผ่น, 8 = 2 แผ่น, 12 = 3 แผ่น (เรียงซ้าย→ขวา) */
/* จัดกลุ่มจุดมุม 4/8/12 จุดเป็นแผ่น: หา 4 มุมนอกสุดของทั้งชุด → ทำ homography ของทั้งชุด → ทำนายตำแหน่งมุมของแต่ละแผ่นแล้วจับคู่จุดที่ใกล้สุด
   (ทนต่อการหมุน/เอียง/perspective ได้ดีกว่าการเรียงตามแกน x) */
function groupSlips(keep) {
  const k = keep.length / 4, pick = (f, mx) => keep.reduce((b, p) => (b === null || (mx ? f(p) > f(b) : f(p) < f(b))) ? p : b, null);
  const TL = pick(p => p.x + p.y, false), BR = pick(p => p.x + p.y, true), TR = pick(p => p.x - p.y, true), BL = pick(p => p.x - p.y, false);
  if (new Set([TL, TR, BL, BR]).size < 4) return null;
  const Hs = solveH([[8.5, 8.5], [90.5 + 99 * (k - 1), 8.5], [8.5, 201.5], [90.5 + 99 * (k - 1), 201.5]], [TL, TR, BL, BR].map(p => [p.x, p.y]));
  const used = new Set(), slips = [];
  for (let j = 0; j < k; j++) {
    const f = [];
    for (const [mx, my] of LAYOUT.marks) {
      const X = mx + 99 * j, [px, py] = proj(Hs, X, my), [qx, qy] = proj(Hs, X + 12, my), tol = Math.hypot(qx - px, qy - py);
      let best = null, bd = tol;
      for (const p of keep) { if (used.has(p)) continue; const d = Math.hypot(p.x - px, p.y - py); if (d < bd) { bd = d; best = p; } }
      if (!best) return null; used.add(best); f.push(best);
    }
    slips.push({ found: f, H: solveH(LAYOUT.marks, f.map(p => [p.x, p.y])) });
  }
  return slips;
}
function detectAt(img, th, minFill, minCorners) {
  const sq = findSquares(img, th, minFill, minCorners);
  if (!sq.length) return { slips: [], count: 0, cands: [] };
  const smax = Math.max(...sq.map(s => s.s)), big = sq.filter(s => s.s >= 0.75 * smax); // เครื่องหมายมุมใหญ่กว่าวงกลมฝน
  const med = median(big.map(s => s.s)), keep = big.filter(s => Math.abs(s.s - med) <= 0.3 * med), n = keep.length;
  if (![4, 8, 12].includes(n)) return { slips: [], count: n, cands: keep, error: `พบสี่เหลี่ยมดำ ${n} จุด (ต้องครบ 4 / 8 / 12 จุด)` };
  const slips = groupSlips(keep);
  if (!slips) return { slips: [], count: n, cands: keep, error: 'จัดกลุ่มเครื่องหมายมุมเป็นแผ่นไม่ได้ (เห็นไม่ครบ/เอียงมาก/กระดาษหมุน 90°)' };
  for (const sl of slips) {
    const f = sl.found, wTop = Math.hypot(f[1].x - f[0].x, f[1].y - f[0].y), hLeft = Math.hypot(f[2].x - f[0].x, f[2].y - f[0].y), r = hLeft / wTop;
    if (r < 1.3 || r > 4) return { slips: [], count: n, cands: keep, error: 'สัดส่วนมุมกระดาษไม่ตรง (กระดาษอาจหมุน 90° หรือเห็นไม่ครบ)' };
  }
  return { slips, count: n, cands: keep };
}
/* ลองหลายระดับเกณฑ์ความดำ (รับมือแสงไม่เท่ากัน/เงา) จนกว่าจะได้ 4/8/12 จุด */
function detectSlips(img) {
  const base = otsu(img.g); let first = null;
  for (const [fillMin, corners] of [[0.85, 3], [0.75, 2]]) for (const k of [0.85, 0.6, 0.45]) {
    const r = detectAt(img, Math.min(base * k, 120), fillMin, corners);
    if (r.slips.length) return r;
    if (!first || (r.count > 0 && first.count === 0)) first = r;
  }
  return first;
}
/* หาขีดดำหัวแถว (ซ้าย/ขวา) เพื่อชดเชยกระดาษโค้ง/เบี้ยว คืนค่าความคลาดเคลื่อนเป็น มม. */
function findTick(img, H, tx, ty) {
  const { g, w, h } = img;
  let dx = 0, dy = 0;
  for (let pass = 0; pass < 2; pass++) {
    const pts = [];
    for (let v = -2.6; v <= 2.6; v += 0.25) for (let u = -3.2; u <= 3.2; u += 0.25) {
      const [px, py] = proj(H, tx + dx + u, ty + dy + v), x = Math.round(px), y = Math.round(py);
      if (x >= 0 && y >= 0 && x < w && y < h) pts.push([u, v, g[y * w + x]]);
    }
    if (!pts.length) return null;
    const light = pts.map(p => p[2]).sort((a, b) => a - b)[Math.floor(pts.length * 0.85)];
    const dark = pts.filter(p => p[2] < light * 0.6), area = dark.length * 0.0625; // ตร.มม. (ขีดจริง = 8)
    if (area < 4 || area > 14) return null;
    dx += dark.reduce((a, p) => a + p[0], 0) / dark.length;
    dy += dark.reduce((a, p) => a + p[1], 0) / dark.length;
  }
  return Math.abs(dx) <= 3 && Math.abs(dy) <= 3 ? [dx, dy] : null;
}
/* ความเข้มของวงกลม 0..1 เทียบกับสีกระดาษรอบวงนั้นเอง (ไม่โดนเงาหลอก) */
function bubbleDark(img, H, cx, cy) {
  const { g, w, h } = img;
  const at = (mx, my) => { const [px, py] = proj(H, mx, my), x = Math.round(px), y = Math.round(py);
    return x >= 0 && y >= 0 && x < w && y < h ? g[y * w + x] : null; };
  const around = [];
  for (const u of [-3, -1.5, 0, 1.5, 3]) for (const v of [-3.25, 3.25]) { const p = at(cx + u, cy + v); if (p !== null) around.push(p); }
  around.sort((a, b) => a - b);
  const paper = Math.max(1, around[Math.floor(around.length * 0.7)] || 255);
  let sum = 0, n = 0;
  for (let v = -1.7; v <= 1.7; v += 0.25) for (let u = -1.7; u <= 1.7; u += 0.25) {
    if (u * u + v * v > 2.89) continue;
    const p = at(cx + u, cy + v); if (p === null) continue;
    sum += Math.max(0, 1 - p / paper); n++;
  }
  return n ? sum / n : 0;
}
/* อ่านการฝนของ 1 แผ่นด้วย homography H */
function readSlip(img, H) {
  const rows = LAYOUT.rows.map(row => {
    const L = findTick(img, H, 5.2, row.y), R = findTick(img, H, 93.8, row.y);
    const l = L || R || [0, 0], r = R || L || [0, 0];
    const pos = LAYOUT.cols.map(cx => {
      const t = (cx - 5.2) / 88.6;
      return [cx + l[0] + (r[0] - l[0]) * t, row.y + l[1] + (r[1] - l[1]) * t];
    });
    return { field: row.field, y: row.y, pos, vals: pos.map(([x, y]) => bubbleDark(img, H, x, y)) };
  });
  for (const r of rows) { const m = median(r.vals); r.ex = r.vals.map(v => v - m); r.top = Math.max(...r.ex); }
  // เกณฑ์ขั้นต่ำ 0.14 และปรับตามความเข้มดินสอของแผ่นนี้
  const strong = rows.map(r => r.top).filter(v => v > 0.14);
  const T = Math.max(0.14, strong.length ? 0.45 * median(strong) : 0);
  for (const r of rows) {
    r.marked = r.ex.map((v, i) => v > T ? i : -1).filter(i => i >= 0);
    // ฝนซ้อนแต่วงหนึ่งเข้มกว่ามาก (รอยลบไม่หมด) ให้ถือวงที่เข้มกว่า
    if (r.marked.length > 1) { const d = r.marked.filter(i => r.ex[i] > 0.65 * r.top); if (d.length === 1) r.marked = d; }
    r.digit = r.marked.length === 1 ? r.marked[0] : null;
    r.state = r.marked.length === 0 ? 'blank' : r.marked.length > 1 ? 'multi' : 'ok';
  }
  return { rows };
}
/* ภาพที่ครอปมาแล้ว (ต้องมีแผ่นเดียว) */
function analyzeCanvas(canvas) {
  const img = toGray(canvas), det = detectSlips(img);
  if (!det.slips.length) return { ok: false, error: det.error || 'ไม่พบสี่เหลี่ยมดำมุมกระดาษ' };
  if (det.slips.length > 1) return { ok: false, error: 'พบกระดาษมากกว่า 1 แผ่นในภาพเดียว' };
  return { ok: true, ...readSlip(img, det.slips[0].H), H: det.slips[0].H };
}

const fi = rows => ({ d: rows.map(r => r.digit), full: rows.every(r => r.state === 'ok'), empty: rows.every(r => r.state === 'blank') });
const numVal = x => ({ v: x.full ? String(x.d.reduce((a, d) => a * 10 + d, 0)) : '', bad: !x.full && !x.empty });
function interpret(res) {
  const by = f => res.rows.filter(r => r.field === f), run = by('run'), idf = fi(by('id'));
  return {
    id: { v: idf.full ? idf.d.join('') : '', bad: !idf.full },
    pullups: numVal(fi(by('pullups'))),   // 2 หลัก
    pushups: numVal(fi(by('pushups'))),   // 3 หลัก
    situps: numVal(fi(by('situps'))),     // 3 หลัก
    mm: numVal(fi(run.slice(0, 2))), ss: numVal(fi(run.slice(2, 4))),
  };
}

function cropSlip(src, f) {
  const xs = f.map(p => p.x), ys = f.map(p => p.y), span = Math.max(...xs) - Math.min(...xs), m = 0.07 * span;
  const x0 = Math.max(0, Math.floor(Math.min(...xs) - m)), y0 = Math.max(0, Math.floor(Math.min(...ys) - m));
  const x1 = Math.min(src.width, Math.ceil(Math.max(...xs) + m)), y1 = Math.min(src.height, Math.ceil(Math.max(...ys) + m));
  const c = document.createElement('canvas'); c.width = x1 - x0; c.height = y1 - y0;
  c.getContext('2d').drawImage(src, x0, y0, c.width, c.height, 0, 0, c.width, c.height);
  return c;
}

function drawPreview(card) {
  const cv = $('canvas', card.el), src = card.canvas, W = 260, sc = W / src.width;
  cv.width = W; cv.height = Math.round(src.height * sc);
  const ctx = cv.getContext('2d'); ctx.drawImage(src, 0, 0, cv.width, cv.height);
  if (!card.res.ok) return;
  for (const r of card.res.rows) {
    if (r.state !== 'ok') {
      const [ax, ay] = proj(card.res.H, LAYOUT.cols[0] - 4, r.y), [bx, by] = proj(card.res.H, LAYOUT.cols[9] + 4, r.y);
      ctx.strokeStyle = '#dc2626'; ctx.lineWidth = 2; ctx.strokeRect(ax * sc, (ay - 14) * sc, (bx - ax) * sc, 28 * sc);
    }
    for (const i of r.marked) {
      const [x, y] = proj(card.res.H, ...r.pos[i]); ctx.strokeStyle = '#16a34a'; ctx.lineWidth = 2.5;
      ctx.beginPath(); ctx.arc(x * sc, y * sc, 9 * sc, 0, 7); ctx.stroke();
    }
  }
}

/* ================= UI ================= */
const cards = []; let uid = 0;
const list = $('#list');

function fieldHTML(label, name, type = 'text') { return `<label>${label}</label><input type="${type}" name="${name}" inputmode="numeric" autocomplete="off">`; }
function makeCard(canvas, label) {
  const el = document.createElement('div'); el.className = 'card';
  el.innerHTML = `<div class="prev"><canvas></canvas><small class="hint"></small></div>
    <div class="fields">
      ${fieldHTML('รหัส 5 หลัก', 'id')}<div class="who"></div>
      ${fieldHTML('อายุ (ปี)', 'age', 'number')}<label>เพศ</label><select name="sex"><option value="M">ชาย</option><option value="F">หญิง</option></select>
      ${fieldHTML('ดึงข้อ (ครั้ง)', 'pullups', 'number')}${fieldHTML('ดันพื้น (ครั้ง)', 'pushups', 'number')}${fieldHTML('ลุกนั่ง (ครั้ง)', 'situps', 'number')}
      <label>วิ่ง 2 กม.</label><div class="run"><input type="number" name="mm" inputmode="numeric"> นาที <input type="number" name="ss" inputmode="numeric"> วินาที</div>
      <div class="msg"></div>
      <div class="act"><label><input type="checkbox" name="sel" checked> บันทึก</label><button data-a="rot">หมุน 180°</button><button data-a="del">ลบ</button></div>
    </div>`;
  $('small', el).textContent = label;
  const card = { id: ++uid, el, canvas, label, saved: false };
  el.addEventListener('input', e => { if (e.target.name === 'id') card.filledFor = null; el.querySelectorAll('input.w').forEach(i => i.classList.remove('w')); refreshWho(card); updateButtons(); });
  el.addEventListener('click', e => { const a = e.target.dataset.a; if (a === 'del') { el.remove(); cards.splice(cards.indexOf(card), 1); updateButtons(); }
    if (a === 'rot') { const r = document.createElement('canvas'); r.width = card.canvas.width; r.height = card.canvas.height;
      const c = r.getContext('2d'); c.translate(r.width, r.height); c.rotate(Math.PI); c.drawImage(card.canvas, 0, 0); card.canvas = r; runCard(card); } });
  cards.push(card); list.appendChild(el); return card;
}
const inp = (card, n) => $(`[name=${n}]`, card.el);
async function runCard(card) {
  card.res = analyzeCanvas(card.canvas);
  const msg = $('.msg', card.el);
  if (!card.res.ok) { card.el.classList.add('err'); msg.className = 'msg bad'; msg.textContent = card.res.error + ' — ลองหมุนภาพหรือสแกนใหม่'; $('[name=sel]', card.el).checked = false;
    const cv = $('canvas', card.el); cv.width = 260; cv.height = Math.round(card.canvas.height * 260 / card.canvas.width); cv.getContext('2d').drawImage(card.canvas, 0, 0, cv.width, cv.height); updateButtons(); return; }
  card.el.classList.remove('err'); msg.textContent = '';
  const v = interpret(card.res);
  for (const [k, o] of Object.entries(v)) { const i = inp(card, k); i.value = o.v; i.classList.toggle('w', o.bad || o.v === ''); }
  if (+v.ss.v >= 60) inp(card, 'ss').classList.add('w');
  drawPreview(card); await refreshWho(card); updateButtons();
}
const whoCache = {};
async function refreshWho(card) {
  const code = inp(card, 'id').value.trim(), who = $('.who', card.el), rid = $('#round').value, key = rid + ':' + code;
  if (!/^\d{5}$/.test(code)) { who.className = 'who bad'; who.textContent = 'รหัสไม่ครบ 5 หลัก'; card.known = false; return; }
  if (!(key in whoCache)) { try { const j = await (await fetch(`?action=lookup&round=${rid}&codes=${code}`)).json(); whoCache[key] = j[code] || null; } catch (e) { whoCache[key] = null; } }
  const s = whoCache[key]; who.className = 'who ' + (s ? 'ok' : 'bad');
  who.textContent = s ? `${s.name}${s.prev ? ' · มีผลเดิมในรอบนี้ (จะถูกทับ)' : ''}` : 'ไม่พบรหัสนี้ในฐานข้อมูล';
  if (s && card.filledFor !== key) { card.filledFor = key; if (!inp(card, 'age').value && s.age) inp(card, 'age').value = s.age; inp(card, 'sex').value = s.sex; }
  inp(card, 'age').classList.toggle('w', !inp(card, 'age').value);
  card.known = !!s; updateButtons();
}
function updateButtons() { const n = cards.filter(c => !c.saved).length; $('#saveAll').disabled = !n; $('#count').textContent = cards.length ? `${cards.length} แผ่น` : ''; }

async function loadFile(file) {
  const bmp = await createImageBitmap(file), sc = Math.min(1, 3600 / Math.max(bmp.width, bmp.height));
  const full = document.createElement('canvas'); full.width = Math.round(bmp.width * sc); full.height = Math.round(bmp.height * sc);
  full.getContext('2d').drawImage(bmp, 0, 0, full.width, full.height);
  const det = detectSlips(toGray(full));
  if (!det.slips.length) { const c = makeCard(full, file.name); c.res = null; await runCard(c); if (det.error) { $('.msg', c.el).textContent = det.error + ' — ลองหมุนภาพหรือสแกนใหม่'; } return; }
  const n = det.slips.length;
  for (let i = 0; i < n; i++) await runCard(makeCard(cropSlip(full, det.slips[i].found), n > 1 ? `${file.name} (แผ่น ${i + 1}/${n})` : file.name));
}
async function handleFiles(files) { for (const f of files) { try { await loadFile(f); } catch (e) { alert('เปิดไฟล์ไม่ได้: ' + f.name); } } }

$('#round').onchange = () => cards.forEach(c => { c.filledFor = null; if (!c.saved) refreshWho(c); });
$('#pick').onclick = () => $('#file').click();
$('#file').onchange = e => { handleFiles([...e.target.files]); e.target.value = ''; };
const drop = $('#drop');
['dragover', 'dragenter'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.add('over'); }));
['dragleave', 'drop'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.remove('over'); }));
drop.addEventListener('drop', e => handleFiles([...e.dataTransfer.files]));

async function saveCards(todo) {
  const items = todo.map((c, i) => { const mm = inp(c, 'mm').value, ss = inp(c, 'ss').value, n = k => inp(c, k).value === '' ? null : +inp(c, k).value;
    return { index: i, code: inp(c, 'id').value.trim(), age: n('age'), sex: inp(c, 'sex').value, pullups: n('pullups'), pushups: n('pushups'), situps: n('situps'), run_sec: mm === '' || ss === '' ? null : +mm * 60 + +ss }; });
  const r = await fetch('?action=save', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF }, body: JSON.stringify({ round_id: +$('#round').value, items }) });
  const j = await r.json(); if (!r.ok) throw new Error(j.error || 'ผิดพลาด');
  return j.results.map(res => {
    const c = todo[res.index], m = $('.msg', c.el);
    if (res.ok) { c.saved = true; c.el.classList.add('done'); m.className = 'msg ok'; m.textContent = '✔ บันทึกแล้ว · คะแนนรวม ' + res.total; c.el.querySelectorAll('input,button,select').forEach(i => i.disabled = true); }
    else { c.el.classList.add('err'); m.className = 'msg bad'; m.textContent = '✖ ' + res.error; }
    return { card: c, code: items[res.index].code, ...res };
  });
}
$('#saveAll').onclick = async () => {
  const todo = cards.filter(c => !c.saved && c.res && c.res.ok && $('[name=sel]', c.el).checked);
  if (!todo.length) return;
  const codes = todo.map(c => inp(c, 'id').value.trim()), dup = codes.filter((c, i) => codes.indexOf(c) !== i);
  if (dup.length && !confirm('มีรหัสซ้ำในชุดนี้: ' + [...new Set(dup)].join(', ') + '\nรายการหลังจะทับรายการแรก ต้องการบันทึกต่อหรือไม่?')) return;
  $('#saveAll').disabled = true;
  try { await saveCards(todo); } catch (e) { alert(e.message); }
  updateButtons();
};

/* ================= กล้องสด + log ================= */
const live = { stream: null, timer: null, slots: [], accepted: {}, lastErr: '' };
const cap = document.createElement('canvas');
const logEl = $('#log');
function log(msg, cls = '') {
  const d = document.createElement('div'); d.className = 'ln ' + cls;
  d.textContent = new Date().toLocaleTimeString('th-TH', { hour12: false }) + '  ' + msg;
  logEl.appendChild(d); while (logEl.childNodes.length > 300) logEl.removeChild(logEl.firstChild);
  logEl.scrollTop = logEl.scrollHeight;
}
const FIELD_NAMES = { id: 'รหัส', pullups: 'ดึงข้อ', pushups: 'ดันพื้น', situps: 'ลุกนั่ง', mm: 'วิ่ง(นาที)', ss: 'วิ่ง(วินาที)' };
const pad2 = s => s === '' ? '--' : String(s).padStart(2, '0');
const summary = v => `${v.id.v || '?????'} · ดึงข้อ ${v.pullups.v || '-'} · ดันพื้น ${v.pushups.v || '-'} · ลุกนั่ง ${v.situps.v || '-'} · วิ่ง ${pad2(v.mm.v)}:${pad2(v.ss.v)}`;

async function startCam() {
  try {
    const dev = $('#camSel').value;
    const stream = await navigator.mediaDevices.getUserMedia({ audio: false,
      video: Object.assign({ width: { ideal: 1920 }, height: { ideal: 1080 } }, dev ? { deviceId: { exact: dev } } : { facingMode: 'environment' }) });
    live.stream = stream; live.slots = []; live.lastErr = '';
    const v = $('#cam'); v.srcObject = stream; await v.play();
    $('#camWrap').hidden = false; $('#camBtn').textContent = '⏹ ปิดกล้อง';
    const devs = (await navigator.mediaDevices.enumerateDevices()).filter(d => d.kind === 'videoinput'), sel = $('#camSel'), cur = stream.getVideoTracks()[0].getSettings().deviceId;
    sel.innerHTML = ''; devs.forEach((d, i) => { const o = document.createElement('option'); o.value = d.deviceId; o.textContent = d.label || ('กล้อง ' + (i + 1)); sel.appendChild(o); });
    if (cur) sel.value = cur;
    const st = stream.getVideoTracks()[0].getSettings();
    log(`เปิดกล้องแล้ว ${st.width || '?'}×${st.height || '?'} — วางกระดาษให้เห็นสี่เหลี่ยมดำมุมครบ`);
    tick();
  } catch (e) { log('เปิดกล้องไม่ได้: ' + e.message + ' (ต้องเปิดหน้านี้ผ่าน https และอนุญาตกล้อง)', 'bad'); }
}
function stopCam() {
  clearTimeout(live.timer);
  if (live.stream) live.stream.getTracks().forEach(t => t.stop());
  live.stream = null; $('#cam').srcObject = null; $('#camBtn').textContent = '📷 เปิดกล้อง (live)'; log('ปิดกล้อง');
}
$('#camBtn').onclick = () => live.stream ? stopCam() : startCam();
$('#camSel').onchange = () => { if (live.stream) { stopCam(); startCam(); } };
$('#flip').onchange = e => $('#cam').classList.toggle('flip', e.target.checked);

async function tick() {
  if (!live.stream) return;
  try {
    const v = $('#cam');
    if (v.videoWidth) {
      const sc = Math.min(1, 1600 / v.videoWidth), W = Math.round(v.videoWidth * sc), H = Math.round(v.videoHeight * sc);
      cap.width = W; cap.height = H;
      const cx = cap.getContext('2d', { willReadFrequently: true });
      if ($('#flip').checked) { cx.translate(W, H); cx.rotate(Math.PI); }
      cx.drawImage(v, 0, 0, W, H); cx.setTransform(1, 0, 0, 1, 0, 0);
      const img = toGray(cap);
      processLive(img, detectSlips(img));
    }
  } catch (e) { log('ผิดพลาด: ' + e.message, 'bad'); }
  if (live.stream) live.timer = setTimeout(tick, 120);
}

function processLive(img, det) {
  const ov = $('#ov'); ov.width = cap.width; ov.height = cap.height;
  const o = ov.getContext('2d'); o.clearRect(0, 0, ov.width, ov.height);
  o.lineWidth = Math.max(3, cap.width / 400); o.font = `bold ${Math.round(cap.width / 42)}px sans-serif`;
  const now0 = Date.now(), idleMsg = det.error || (det.slips.length ? '' : `ยังไม่พบสี่เหลี่ยมดำมุมกระดาษ (เห็น ${det.count} จุด) — ให้เห็นมุมดำครบและไม่เงา/สะท้อนแสง`);
  if (idleMsg && (idleMsg !== live.lastErr ? now0 - (live.lastErrT || 0) > 2000 : now0 - (live.lastErrT || 0) > 6000)) { live.lastErr = idleMsg; live.lastErrT = now0; log(idleMsg, 'warn'); }
  if (!idleMsg) live.lastErr = '';
  if (!det.slips.length && det.cands) { o.strokeStyle = '#facc15'; det.cands.forEach(c => o.strokeRect(c.x - c.w / 2 - 3, c.y - c.h / 2 - 3, c.w + 6, c.h + 6)); }
  const relaxed = $('#relax').checked, now = Date.now(), seen = new Set();

  det.slips.forEach((s, i) => {
    seen.add(i);
    const slot = live.slots[i] || (live.slots[i] = { sig: '', n: 0, miss: 0, done: false, doneSig: '', alt: 0, altSig: '', key: '', lastT: 0 });
    slot.miss = 0;
    const v = interpret(readSlip(img, s.H)), label = 'แผ่น ' + (i + 1);
    const probs = [];
    for (const k in FIELD_NAMES) { const f = v[k]; if (f.bad) probs.push(FIELD_NAMES[k]); else if (f.v === '' && (k === 'id' || !relaxed)) probs.push(FIELD_NAMES[k] + ' (ว่าง)'); }
    if (v.ss.v !== '' && +v.ss.v >= 60) probs.push('วินาที ≥ 60');
    const sig = JSON.stringify([v.id.v, v.pullups.v, v.pushups.v, v.situps.v, v.mm.v, v.ss.v]);
    let color = '#f59e0b', tag = '';

    if (slot.done) {
      color = '#16a34a'; tag = ' ✔';
      if (!probs.length && sig !== slot.doneSig) { // เปลี่ยนกระดาษแผ่นใหม่ในตำแหน่งเดิมโดยไม่ได้ยกออก
        slot.alt = slot.altSig === sig ? slot.alt + 1 : 1; slot.altSig = sig;
        if (slot.alt >= STABLE_FRAMES) { slot.done = false; slot.sig = ''; slot.n = 0; slot.alt = 0; }
      } else slot.alt = 0;
    }
    if (!slot.done) {
      if (probs.length) {
        slot.n = 0; slot.sig = ''; color = '#dc2626';
        const key = 'p:' + probs.join(',');
        if (key !== slot.key) { slot.key = key; log(`${label}: อ่านไม่ครบ → ${probs.join(', ')}`, 'warn'); }
      } else {
        if (sig === slot.sig) slot.n++; else { slot.sig = sig; slot.n = 1; }
        tag = ` ${slot.n}/${STABLE_FRAMES}`;
        if (slot.n === 1 && now - slot.lastT > 1200) { slot.lastT = now; slot.key = ''; log(`${label}: ${summary(v)} (กำลังยืนยัน)`); }
        if (slot.n >= STABLE_FRAMES) { slot.done = true; slot.doneSig = sig; slot.alt = 0; slot.key = ''; color = '#16a34a'; tag = ' ✔'; acceptLive(i, s.found, v, sig); }
      }
    }
    const f = s.found; o.strokeStyle = color; o.fillStyle = color;
    o.beginPath(); o.moveTo(f[0].x, f[0].y); o.lineTo(f[1].x, f[1].y); o.lineTo(f[3].x, f[3].y); o.lineTo(f[2].x, f[2].y); o.closePath(); o.stroke();
    o.fillText(`${label} ${v.id.v || '?????'}${tag}`, f[0].x, Math.max(cap.width / 40, f[0].y - 8));
  });

  live.slots.forEach((slot, i) => {
    if (!slot || seen.has(i)) return;
    if (++slot.miss >= 6) { if (slot.done) log(`แผ่น ${i + 1}: นำออกจากกรอบแล้ว`); live.slots[i] = null; }
  });
}

async function acceptLive(i, found, v, sig) {
  const code = v.id.v, prevSig = live.accepted[code], label = 'แผ่น ' + (i + 1);
  if (prevSig === sig) { log(`${label}: ${code} ซ้ำกับที่อ่านไปแล้ว (ข้าม)`, 'warn'); return; }
  const crop = cropSlip(cap, found); // ครอปทันที ก่อนเฟรมถัดไปเขียนทับ
  live.accepted[code] = sig;
  const card = makeCard(crop, `กล้อง · ${label}`);
  await runCard(card);
  if (!card.res || !card.res.ok) { log(`${label}: ${code} อ่านซ้ำจากภาพที่ครอปไม่สำเร็จ — ตรวจในรายการ`, 'bad'); return; }
  const s = whoCache[$('#round').value + ':' + code];
  log(`✔ ${summary(v)} → ${s ? s.name : 'ไม่พบรหัสนี้ในฐานข้อมูล'}`, s ? 'ok' : 'bad');
  if (prevSig) { log(`${code}: อ่านซ้ำแต่ค่าต่างจากเดิม — ไม่บันทึกอัตโนมัติ กรุณาตรวจรายการ`, 'warn'); return; }
  if ($('#autoSave').checked) {
    if (!card.known) return;
    try {
      const r = (await saveCards([card]))[0];
      log(r.ok ? `💾 บันทึก ${code} แล้ว · คะแนนรวม ${r.total}` : `✖ บันทึก ${code} ไม่สำเร็จ: ${r.error}`, r.ok ? 'ok' : 'bad');
    } catch (e) { log(`✖ บันทึก ${code} ไม่สำเร็จ: ${e.message}`, 'bad'); }
    updateButtons();
  }
}
</script>
</body>
</html>
