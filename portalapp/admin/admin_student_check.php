<?php
/**
 * admin_student_check.php — หน้าตรวจสอบข้อมูลนักเรียนทั้งหมด (เฉพาะ admin)
 * วางไฟล์นี้ไว้โฟลเดอร์เดียวกับ main.php / admin pages อื่น ๆ
 */
if (session_status() === PHP_SESSION_NONE) session_start();

/* ===================== ตั้งค่า (แก้ตรงนี้ถ้าจำเป็น) ===================== */
$LOGIN_URL = 'login.php';      // ถ้ายังไม่ได้ล็อกอิน admin จะเด้งไปหน้านี้
$BACK_URL  = 'admin.php';      // ปุ่มย้อนกลับ (เมนู admin)
$DEFAULT_IMG_MARK = 'taothetutor.wordpress.com'; // ส่วนของ URL รูปเริ่มต้น

// 1) พยายามใช้ไฟล์เชื่อมต่อฐานข้อมูลเดิมของโปรเจกต์ (ต้องมีตัวแปร $pdo หรือ $conn)
foreach (['db.php','config.php','connect.php','db_connect.php','conn.php','database.php'] as $f) {
    if (is_file(__DIR__ . '/' . $f)) { require_once __DIR__ . '/' . $f; break; }
}
// 2) ถ้าไม่มี ให้กรอกค่าเชื่อมต่อเองตรงนี้
if (!isset($pdo) && !isset($conn)) {
    $DB_HOST = 'localhost';
    $DB_NAME = 'if0_42434539_mtts';
    $DB_USER = 'YOUR_DB_USER';
    $DB_PASS = 'YOUR_DB_PASSWORD';
    try {
        $pdo = new PDO("mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4", $DB_USER, $DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (Throwable $e) {
        http_response_code(500);
        exit('เชื่อมต่อฐานข้อมูลไม่สำเร็จ: กรุณาแก้ค่า $DB_USER / $DB_PASS ในไฟล์ admin_student_check.php');
    }
}

/* ===================== ตรวจสิทธิ์ admin ===================== */
$isAdmin = false;
foreach (['admin_id','admin_username','admin','is_admin','admin_logged_in','admin_name'] as $k) {
    if (!empty($_SESSION[$k])) { $isAdmin = true; break; }
}
if (!$isAdmin) { header('Location: ' . $LOGIN_URL); exit; }

/* ===================== ตัวช่วยดึงข้อมูล ===================== */
function db_all(string $sql): array {
    global $pdo, $conn;
    try {
        if (isset($pdo) && $pdo instanceof PDO) {
            return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        }
        if (isset($conn) && $conn instanceof mysqli) {
            $r = $conn->query($sql);
            return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
        }
    } catch (Throwable $e) { /* ตารางไม่มี/คอลัมน์ไม่ตรง -> ข้าม */ }
    return [];
}

/* ===================== รายการหัวข้อที่ตรวจ ===================== */
// key => [ชื่อหัวข้อ, ระดับ: err(ผิดพลาด) | warn(เตือน) | info(ข้อมูลเพิ่มเติม)]
$CHECKS = [
    'code_fmt'      => ['รหัสนักเรียนไม่ใช่ตัวเลข 5 หลัก', 'err'],
    'code_dup'      => ['รหัสนักเรียนซ้ำ', 'err'],
    'name_empty'    => ['ชื่อหรือนามสกุลว่าง', 'err'],
    'name_dup'      => ['ชื่อ-นามสกุลซ้ำกับคนอื่น', 'warn'],
    'idcard_len'    => ['เลขบัตรประชาชนไม่ครบ 13 หลัก', 'err'],
    'idcard_zero'   => ['เลขบัตรประชาชนเป็น 0 ทั้งหมด (ข้อมูลชั่วคราว)', 'err'],
    'idcard_sum'    => ['เลขบัตรประชาชนไม่ผ่านการตรวจหลักสุดท้าย', 'warn'],
    'idcard_dup'    => ['เลขบัตรประชาชนซ้ำ', 'err'],
    'phone_empty'   => ['ยังไม่มีเบอร์โทร', 'warn'],
    'phone_fmt'     => ['รูปแบบเบอร์โทรไม่ถูกต้อง', 'warn'],
    'phone_dup'     => ['เบอร์โทรซ้ำกับคนอื่น', 'warn'],
    'line_empty'    => ['ยังไม่มี LINE ID', 'info'],
    'unit_empty'    => ['ผลัด/กองร้อย/กองพัน ว่าง', 'err'],
    'unit_fmt'      => ['ผลัด/กองร้อย/กองพัน ไม่ใช่ตัวเลข', 'warn'],
    'section_empty' => ['ยังไม่ระบุสาขาวิชาชีพ', 'err'],
    'section_fmt'   => ['รูปแบบสาขาวิชาชีพไม่ตรงมาตรฐาน (เช่น ชย.1/1)', 'warn'],
    'pw_empty'      => ['ไม่มีรหัสผ่าน', 'err'],
    'status_odd'    => ['สถานะนักเรียนไม่ใช่ studying / resigned', 'warn'],
    'resigned'      => ['สถานะลาออก', 'info'],
    'img_default'   => ['ยังใช้รูปโปรไฟล์เริ่มต้น', 'info'],
    'img_pending'   => ['รูปโปรไฟล์รอเจ้าหน้าที่ตรวจ', 'warn'],
    'img_rejected'  => ['รูปโปรไฟล์ไม่ผ่านการตรวจ', 'warn'],
    'gender_empty'  => ['ยังไม่มีข้อมูลเพศ', 'info'],
    'body_empty'    => ['ยังไม่มีอายุ/น้ำหนัก/ส่วนสูง ในตาราง students', 'info'],
    'body_range'    => ['น้ำหนัก/ส่วนสูง ผิดปกติ', 'warn'],
    'bmi_mismatch'  => ['ค่า BMI ไม่ตรงกับน้ำหนัก/ส่วนสูง', 'warn'],
    'bmirec_none'   => ['ไม่มีบันทึก BMI', 'info'],
    'bmirec_calc'   => ['บันทึก BMI คำนวณไม่ตรงกับน้ำหนัก/ส่วนสูง', 'warn'],
    'fit_none'      => ['ไม่มีผลทดสอบร่างกาย', 'info'],
    'fit_sum'       => ['คะแนนรวมทดสอบร่างกายไม่ตรงกับผลรวมรายการ', 'err'],
    'fit_status'    => ['สถานะลาออกใน students ไม่ตรงกับผลทดสอบร่างกาย', 'warn'],
];

/* ===================== โหลดข้อมูล ===================== */
$students = db_all("SELECT * FROM students ORDER BY student_code");

$bmiRows = [];
foreach (db_all("SELECT * FROM student_bmi_records ORDER BY student_code, id") as $r) {
    $bmiRows[$r['student_code']][] = $r;
}
$fitRows = [];
foreach (db_all("SELECT r.round_no, f.* FROM fitness_results f LEFT JOIN fitness_rounds r ON r.id = f.round_id ORDER BY f.student_code, r.round_no") as $r) {
    $fitRows[$r['student_code']][] = $r;
}

// ตารางที่เชื่อมด้วยรหัสนักเรียน: [ตาราง, คอลัมน์, ป้ายชื่อ]
$RELATED = [
    ['weekly_votes',      'student_code',             'แจ้งความประสงค์'],
    ['restrictions',      'student_code',             'ยอดกัก'],
    ['discipline_cards',  'student_code',             'บัตรวินัย'],
    ['student_duties',    'student_code',             'เวร'],
    ['duty_exemptions',   'student_code',             'ยกเว้นเวร'],
    ['admin_overrides',   'student_code',             'ปรับสถานะโดย admin'],
    ['feedback',          'student_code',             'ข้อเสนอแนะ'],
    ['document_requests', 'student_code',             'ขอเอกสาร'],
    ['student_bmi_records','student_code',            'บันทึก BMI'],
    ['fitness_results',   'student_code',             'ผลทดสอบร่างกาย'],
    ['duty_swaps',        'original_student_code',    'ขอแทนเวร (เจ้าของเวร)'],
    ['duty_swaps',        'replacement_student_code', 'ขอแทนเวร (ผู้แทน)'],
];
$relCounts = []; // [code][label] = n
$orphans   = []; // รายการข้อมูลกำพร้า
foreach ($RELATED as [$tb, $col, $label]) {
    foreach (db_all("SELECT `$col` AS c, COUNT(*) AS n FROM `$tb` GROUP BY `$col`") as $r) {
        $relCounts[$r['c']][$label] = (int)$r['n'];
    }
    $o = db_all("SELECT t.`$col` AS c, COUNT(*) AS n FROM `$tb` t LEFT JOIN students s ON s.student_code = t.`$col` WHERE s.id IS NULL AND t.`$col` IS NOT NULL GROUP BY t.`$col`");
    if ($o) {
        $orphans[] = [
            'table' => $tb, 'col' => $col, 'label' => $label,
            'codes' => array_map(fn($x) => ['code' => $x['c'], 'n' => (int)$x['n']], $o),
        ];
    }
}

/* ===================== ตรวจทีละคน ===================== */
function thai_id_ok(string $id): bool {
    if (!preg_match('/^\d{13}$/', $id)) return false;
    $s = 0;
    for ($i = 0; $i < 12; $i++) $s += (int)$id[$i] * (13 - $i);
    return ((11 - ($s % 11)) % 10) === (int)$id[12];
}
$cnt = function (array $rows, string $key) {
    $m = [];
    foreach ($rows as $r) { $v = trim((string)($r[$key] ?? '')); if ($v !== '') $m[$v] = ($m[$v] ?? 0) + 1; }
    return $m;
};
$codeCnt  = $cnt($students, 'student_code');
$idCnt    = $cnt($students, 'id_card');
$nameCnt  = [];
$phoneCnt = [];
foreach ($students as $s) {
    $nk = trim(($s['first_name'] ?? '') . '|' . ($s['last_name'] ?? ''));
    if ($nk !== '|') $nameCnt[$nk] = ($nameCnt[$nk] ?? 0) + 1;
    $ph = preg_replace('/\D/', '', (string)($s['phone'] ?? ''));
    if ($ph !== '') $phoneCnt[$ph] = ($phoneCnt[$ph] ?? 0) + 1;
}

$out = [];
foreach ($students as $s) {
    $code = trim((string)($s['student_code'] ?? ''));
    $iss  = [];
    $add  = function (string $k, string $msg = '') use (&$iss, $CHECKS) {
        $iss[] = ['k' => $k, 's' => $CHECKS[$k][1], 'm' => $msg !== '' ? $msg : $CHECKS[$k][0]];
    };
    $empty = fn($v) => $v === null || trim((string)$v) === '';

    // รหัส
    if (!preg_match('/^\d{5}$/', $code)) $add('code_fmt', 'รหัส "' . $code . '"');
    if (($codeCnt[$code] ?? 0) > 1) $add('code_dup');
    // ชื่อ
    if ($empty($s['first_name']) || $empty($s['last_name'])) $add('name_empty');
    $nk = trim(($s['first_name'] ?? '') . '|' . ($s['last_name'] ?? ''));
    if (($nameCnt[$nk] ?? 0) > 1) $add('name_dup');
    // บัตรประชาชน
    $idc = trim((string)($s['id_card'] ?? ''));
    if (!preg_match('/^\d{13}$/', $idc)) $add('idcard_len');
    elseif (preg_match('/^0{13}$/', $idc)) $add('idcard_zero');
    elseif (!thai_id_ok($idc)) $add('idcard_sum');
    if ($idc !== '' && ($idCnt[$idc] ?? 0) > 1) $add('idcard_dup');
    // เบอร์โทร / LINE
    $ph = preg_replace('/\D/', '', (string)($s['phone'] ?? ''));
    if ($ph === '') $add('phone_empty');
    else {
        if (!preg_match('/^0\d{9}$/', $ph)) $add('phone_fmt', 'เบอร์ "' . $s['phone'] . '"');
        if (($phoneCnt[$ph] ?? 0) > 1) $add('phone_dup');
    }
    if ($empty($s['line_id'])) $add('line_empty');
    // หน่วย
    if ($empty($s['platoon']) || $empty($s['company']) || $empty($s['battalion'])) $add('unit_empty');
    else foreach (['platoon','company','battalion'] as $c) {
        if (!ctype_digit((string)$s[$c])) { $add('unit_fmt', "$c = \"{$s[$c]}\""); break; }
    }
    if ($empty($s['section'])) $add('section_empty');
    elseif (!preg_match('/^ช[ก-ฮ]\.\d\/\d$/u', trim($s['section']))) $add('section_fmt', 'สาขา "' . $s['section'] . '"');
    // รหัสผ่าน / สถานะ
    if ($empty($s['password'])) $add('pw_empty');
    $st = (string)($s['status'] ?? '');
    if (!in_array($st, ['studying', 'resigned'], true)) $add('status_odd', 'สถานะ "' . $st . '"');
    if ($st === 'resigned') $add('resigned');
    // รูป
    $img = (string)($s['image'] ?? '');
    if ($img === '' || strpos($img, $DEFAULT_IMG_MARK) !== false) $add('img_default');
    if (($s['image_status'] ?? '') === 'pending')  $add('img_pending');
    if (($s['image_status'] ?? '') === 'rejected') $add('img_rejected');
    // ร่างกาย
    if ($empty($s['gender'])) $add('gender_empty');
    $w = $empty($s['weight']) ? null : (float)$s['weight'];
    $h = $empty($s['height']) ? null : (float)$s['height'];
    if ($empty($s['age']) || $w === null || $h === null) $add('body_empty');
    if (($w !== null && ($w < 30 || $w > 200)) || ($h !== null && ($h < 130 || $h > 210))) $add('body_range');
    if ($w !== null && $h !== null && !$empty($s['bmi'])) {
        $calc = $w / pow($h / 100, 2);
        if (abs($calc - (float)$s['bmi']) > 0.15) $add('bmi_mismatch', sprintf('BMI ในระบบ %.2f แต่คำนวณได้ %.2f', $s['bmi'], $calc));
    }
    // บันทึก BMI
    $br = $bmiRows[$code] ?? [];
    if (!$br) $add('bmirec_none');
    foreach ($br as $b) {
        if (!empty($b['weight']) && !empty($b['height']) && !empty($b['bmi'])) {
            $calc = (float)$b['weight'] / pow((float)$b['height'] / 100, 2);
            if (abs($calc - (float)$b['bmi']) > 0.15) {
                $add('bmirec_calc', sprintf('ภาคเรียน %s: BMI %.2f แต่คำนวณได้ %.2f', $b['academic_term'], $b['bmi'], $calc));
            }
        }
    }
    // ผลทดสอบร่างกาย
    $fr = $fitRows[$code] ?? [];
    if (!$fr) $add('fit_none');
    foreach ($fr as $f) {
        if (($f['status'] ?? '') === 'tested') {
            $sum = (int)$f['score_pullup'] + (int)$f['score_pushup'] + (int)$f['score_situp'] + (int)$f['score_run'];
            if ($sum !== (int)$f['total_score']) $add('fit_sum', "ครั้งที่ {$f['round_no']}: รวม {$f['total_score']} แต่ผลรวมรายการ $sum");
        }
        if (($f['status'] ?? '') === 'resigned' && $st !== 'resigned') $add('fit_status', "ครั้งที่ {$f['round_no']}: ผลทดสอบเป็นลาออก แต่ students เป็น $st");
        if (($f['status'] ?? '') === 'tested' && $st === 'resigned') $add('fit_status', "ครั้งที่ {$f['round_no']}: students เป็นลาออก แต่ผลทดสอบเป็น tested");
    }

    $out[] = [
        'id' => (int)$s['id'], 'code' => $code,
        'prefix' => $s['prefix'] ?? '', 'fn' => $s['first_name'] ?? '', 'ln' => $s['last_name'] ?? '',
        'idcard' => $idc, 'phone' => $s['phone'] ?? '', 'line' => $s['line_id'] ?? '',
        'platoon' => $s['platoon'] ?? '', 'company' => $s['company'] ?? '', 'battalion' => $s['battalion'] ?? '',
        'section' => $s['section'] ?? '', 'status' => $st, 'image' => $img,
        'gender' => $s['gender'] ?? '', 'age' => $s['age'] ?? '', 'weight' => $s['weight'] ?? '',
        'height' => $s['height'] ?? '', 'bmi' => $s['bmi'] ?? '', 'bmicat' => $s['bmi_category'] ?? '',
        'imgstatus' => $s['image_status'] ?? '', 'imgnote' => $s['image_note'] ?? '', 'imgchk' => $s['image_checked_at'] ?? '',
        'issues' => $iss,
        'rel' => $relCounts[$code] ?? new stdClass(),
        'bmirec' => array_map(fn($b) => [$b['academic_term'], $b['age'], $b['weight'], $b['height'], $b['bmi'], $b['bmi_category']], $br),
        'fit' => array_map(fn($f) => [$f['round_no'], $f['status'], $f['pullups'], $f['pushups'], $f['situps'], $f['run_sec'], $f['total_score'], $f['note']], $fr),
    ];
}

$payload = [
    'students' => $out,
    'checks'   => $CHECKS,
    'orphans'  => $orphans,
    'generated'=> date('d/m/Y H:i'),
];
$json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR);
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>ตรวจสอบข้อมูลนักเรียน | MTTS</title>
<link href="https://fonts.googleapis.com/css2?family=Sarabun:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --p:#5b2a86; --p2:#7b3fa8; --bg:#f4f1f8; --card:#fff; --tx:#2a2233; --mut:#7b7387; --line:#e6e0ee;
  --err:#d32f2f; --errbg:#fdecec; --warn:#e68a00; --warnbg:#fff4e0; --info:#1e7fc0; --infobg:#e8f3fb; --ok:#2e8b57; --okbg:#e6f5ec;
}
*{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
html,body{margin:0}
body{font-family:'Sarabun',system-ui,sans-serif;background:var(--bg);color:var(--tx);padding-bottom:40px}
.bar{position:sticky;top:0;z-index:20;background:var(--p);color:#fff;padding:calc(10px + env(safe-area-inset-top,0px)) 14px 10px;display:flex;align-items:center;gap:10px}
.bar a{color:#fff;text-decoration:none;font-size:22px;line-height:1;padding:4px 8px}
.bar h1{font-size:18px;margin:0;font-weight:600;flex:1}
.bar small{opacity:.8;font-size:12px}
.wrap{max-width:1000px;margin:0 auto;padding:12px}
.tiles{display:grid;grid-template-columns:repeat(2,1fr);gap:10px}
@media(min-width:700px){.tiles{grid-template-columns:repeat(4,1fr)}}
.tile{background:var(--card);border-radius:14px;padding:12px 14px;border:1px solid var(--line);cursor:pointer}
.tile b{display:block;font-size:26px;line-height:1.1}
.tile span{font-size:13px;color:var(--mut)}
.tile.err b{color:var(--err)} .tile.warn b{color:var(--warn)} .tile.ok b{color:var(--ok)}
.tile.on{outline:2px solid var(--p2)}
.card{background:var(--card);border:1px solid var(--line);border-radius:14px;margin-top:12px;overflow:hidden}
.card>summary,.card>.hd{padding:12px 14px;font-weight:600;cursor:pointer;list-style:none;display:flex;justify-content:space-between;align-items:center}
.card>summary::-webkit-details-marker{display:none}
.card>summary::after{content:'▾';color:var(--mut)}
.card[open]>summary::after{content:'▴'}
.chk{display:flex;align-items:center;gap:8px;padding:9px 14px;border-top:1px solid var(--line);cursor:pointer;font-size:14px}
.chk:hover,.chk.on{background:#f3ecfa}
.dot{width:10px;height:10px;border-radius:50%;flex:none}
.dot.err{background:var(--err)}.dot.warn{background:var(--warn)}.dot.info{background:var(--info)}
.chk .n{margin-left:auto;font-weight:600}
.chk .n.z{color:var(--ok);font-weight:500}
.filters{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:12px}
.filters input,.filters select{width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:10px;font:inherit;background:#fff}
.filters input{grid-column:1/-1}
@media(min-width:700px){.filters{grid-template-columns:2fr 1fr 1fr 1fr 1fr}.filters input{grid-column:auto}}
.row2{display:flex;gap:8px;margin-top:10px;align-items:center;flex-wrap:wrap}
.btn{border:0;background:var(--p);color:#fff;padding:9px 14px;border-radius:10px;font:inherit;font-size:14px;cursor:pointer}
.btn.ghost{background:#fff;color:var(--p);border:1px solid var(--p)}
.cnt{color:var(--mut);font-size:13px;margin-left:auto}
.list{margin-top:10px;display:flex;flex-direction:column;gap:8px}
.st{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:10px 12px;cursor:pointer;display:flex;gap:10px;align-items:flex-start}
.st:active{background:#f3ecfa}
.st .av{width:42px;height:52px;border-radius:8px;object-fit:cover;background:#ddd;flex:none}
.st .mn{flex:1;min-width:0}
.st .nm{font-weight:600;font-size:15px}
.st .sub{font-size:12.5px;color:var(--mut);margin-top:1px}
.tags{display:flex;flex-wrap:wrap;gap:4px;margin-top:6px}
.tg{font-size:11.5px;padding:2px 8px;border-radius:99px;white-space:nowrap}
.tg.err{background:var(--errbg);color:var(--err)}.tg.warn{background:var(--warnbg);color:#a15f00}.tg.info{background:var(--infobg);color:var(--info)}.tg.ok{background:var(--okbg);color:var(--ok)}
.more{display:block;margin:12px auto;}
.empty{text-align:center;color:var(--mut);padding:30px}
dialog{border:0;border-radius:16px;padding:0;width:min(640px,calc(100% - 20px));max-height:90vh;box-shadow:0 10px 40px rgba(0,0,0,.3)}
dialog::backdrop{background:rgba(30,10,50,.55)}
.dh{background:var(--p);color:#fff;padding:12px 14px;display:flex;align-items:center;gap:10px;position:sticky;top:0}
.dh b{flex:1;font-size:16px}.dh button{background:none;border:0;color:#fff;font-size:24px;cursor:pointer}
.db{padding:14px;overflow:auto;max-height:calc(90vh - 52px)}
.pf{display:flex;gap:12px;margin-bottom:10px}
.pf img{width:84px;height:108px;object-fit:cover;border-radius:10px;background:#ddd}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:6px 12px;font-size:14px}
.grid div span{display:block;font-size:11.5px;color:var(--mut)}
.grid .full{grid-column:1/-1}
.sec{font-weight:600;margin:14px 0 6px;color:var(--p)}
.iss{padding:8px 10px;border-radius:8px;font-size:13.5px;margin-bottom:5px;display:flex;gap:8px}
.iss.err{background:var(--errbg)}.iss.warn{background:var(--warnbg)}.iss.info{background:var(--infobg)}
table{width:100%;border-collapse:collapse;font-size:13px}
th,td{padding:5px 6px;border-bottom:1px solid var(--line);text-align:left}
th{color:var(--mut);font-weight:500}
.link{color:var(--p2);cursor:pointer;text-decoration:underline;font-size:12.5px}
.orph{padding:10px 14px;border-top:1px solid var(--line);font-size:13.5px}
.orph code{background:#f1ecf6;padding:1px 6px;border-radius:6px;margin-right:4px;display:inline-block;margin-bottom:3px}
</style>
</head>
<body>
<div class="bar">
  <a href="<?= htmlspecialchars($BACK_URL) ?>" aria-label="ย้อนกลับ">‹</a>
  <h1>ตรวจสอบข้อมูลนักเรียน<br><small id="gen"></small></h1>
  <button class="btn ghost" style="padding:6px 10px" onclick="location.reload()">รีเฟรช</button>
</div>

<div class="wrap">
  <div class="tiles" id="tiles"></div>

  <details class="card" open>
    <summary>ผลตรวจรายหัวข้อ <span style="font-weight:400;color:var(--mut);font-size:13px;margin-left:8px">แตะเพื่อกรอง</span></summary>
    <div id="checks"></div>
  </details>

  <details class="card" id="orphCard" style="display:none">
    <summary>ข้อมูลกำพร้า (มีรหัสนักเรียนที่ไม่อยู่ในตาราง students)</summary>
    <div id="orph"></div>
  </details>

  <div class="filters">
    <input id="q" type="search" placeholder="ค้นหา รหัส / ชื่อ / เบอร์ / LINE / สาขา">
    <select id="fSev">
      <option value="">ทุกสถานะ</option>
      <option value="err">มีข้อผิดพลาด</option>
      <option value="warn">มีคำเตือน</option>
      <option value="issue">มีข้อผิดพลาดหรือคำเตือน</option>
      <option value="clean">ข้อมูลปกติ</option>
    </select>
    <select id="fPl"><option value="">ทุกผลัด</option></select>
    <select id="fCo"><option value="">ทุกกองร้อย</option></select>
    <select id="fSec"><option value="">ทุกสาขา</option></select>
  </div>
  <div class="row2">
    <button class="btn ghost" id="clr">ล้างตัวกรอง</button>
    <button class="btn" id="csv">ส่งออกรายการปัญหา (CSV)</button>
    <span class="cnt" id="cnt"></span>
  </div>

  <div class="list" id="list"></div>
  <button class="btn ghost more" id="more" style="display:none">แสดงเพิ่ม</button>
</div>

<dialog id="dlg">
  <div class="dh"><b id="dt"></b><button onclick="dlg.close()" aria-label="ปิด">×</button></div>
  <div class="db" id="dbody"></div>
</dialog>

<script>
const DATA = <?= $json ?>;
const S = DATA.students, CH = DATA.checks;
const $ = id => document.getElementById(id);
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const val = v => (v === null || v === undefined || String(v).trim() === '') ? '<i style="color:#b3aabf">—</i>' : esc(v);
const SEVTXT = {err:'ผิดพลาด', warn:'เตือน', info:'ข้อมูล'};
$('gen').textContent = 'ข้อมูล ณ ' + DATA.generated + ' · ' + S.length + ' คน';

let state = {check:'', tile:''}, shown = 50;

function sevOf(s){ return s.issues.some(i=>i.s==='err') ? 'err' : s.issues.some(i=>i.s==='warn') ? 'warn' : 'clean'; }
S.forEach(s => s._sev = sevOf(s));

// ----- ตัวกรอง dropdown -----
function fillSel(id, vals){
  [...new Set(vals.filter(v=>v!==''&&v!=null))].sort((a,b)=>String(a).localeCompare(String(b),'th',{numeric:true}))
    .forEach(v => { const o=document.createElement('option'); o.value=v; o.textContent=v; $(id).appendChild(o); });
}
fillSel('fPl', S.map(s=>s.platoon)); fillSel('fCo', S.map(s=>s.company)); fillSel('fSec', S.map(s=>s.section));

// ----- tiles -----
function renderTiles(){
  const n = S.length, e = S.filter(s=>s._sev==='err').length, w = S.filter(s=>s._sev==='warn').length, c = S.filter(s=>s._sev==='clean').length;
  const t = [['','ทั้งหมด',n,''],['err','มีข้อผิดพลาด',e,'err'],['warn','มีคำเตือน',w,'warn'],['clean','ข้อมูลปกติ',c,'ok']];
  $('tiles').innerHTML = t.map(x=>`<div class="tile ${x[3]} ${state.tile===x[0]?'on':''}" data-t="${x[0]}"><b>${x[2]}</b><span>${x[1]}</span></div>`).join('');
  $('tiles').querySelectorAll('.tile').forEach(el => el.onclick = () => { state.tile = el.dataset.t; $('fSev').value = state.tile; state.check=''; renderAll(); });
}

// ----- รายการหัวข้อ -----
function renderChecks(){
  const counts = {};
  S.forEach(s => new Set(s.issues.map(i=>i.k)).forEach(k => counts[k]=(counts[k]||0)+1));
  const order = {err:0,warn:1,info:2};
  $('checks').innerHTML = Object.entries(CH).sort((a,b)=>order[a[1][1]]-order[b[1][1]]).map(([k,[label,sev]]) => {
    const n = counts[k]||0;
    return `<div class="chk ${state.check===k?'on':''}" data-k="${k}"><span class="dot ${sev}"></span><span>${esc(label)}</span><span class="n ${n?'':'z'}">${n?n+' คน':'ปกติ ✓'}</span></div>`;
  }).join('');
  $('checks').querySelectorAll('.chk').forEach(el => el.onclick = () => {
    state.check = state.check===el.dataset.k ? '' : el.dataset.k; state.tile=''; $('fSev').value=''; renderAll();
    if(state.check) $('list').scrollIntoView({behavior:'smooth'});
  });
}

// ----- กำพร้า -----
function renderOrph(){
  if(!DATA.orphans.length) return;
  $('orphCard').style.display='';
  $('orph').innerHTML = DATA.orphans.map(o => `<div class="orph"><b>${esc(o.label)}</b> <span style="color:var(--mut)">(${esc(o.table)}.${esc(o.col)})</span><br>` +
    o.codes.map(c=>`<code>${esc(c.code)} ×${c.n}</code>`).join('') + '</div>').join('');
}

// ----- รายการ -----
function filtered(){
  const q = $('q').value.trim().toLowerCase(), sev = $('fSev').value, pl = $('fPl').value, co = $('fCo').value, sc = $('fSec').value;
  return S.filter(s => {
    if (state.check && !s.issues.some(i=>i.k===state.check)) return false;
    if (sev==='err' && s._sev!=='err') return false;
    if (sev==='warn' && s._sev!=='warn') return false;
    if (sev==='issue' && s._sev==='clean') return false;
    if (sev==='clean' && s._sev!=='clean') return false;
    if (pl && String(s.platoon)!==pl) return false;
    if (co && String(s.company)!==co) return false;
    if (sc && s.section!==sc) return false;
    if (q) {
      const hay = [s.code,s.prefix,s.fn,s.ln,s.phone,s.line,s.section].join(' ').toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });
}
function tagsHtml(s){
  const e = s.issues.filter(i=>i.s==='err'), w = s.issues.filter(i=>i.s==='warn'), n = s.issues.filter(i=>i.s==='info');
  if(!e.length && !w.length && !n.length) return '<span class="tg ok">ข้อมูลครบ ✓</span>';
  const mk = (arr,cls) => [...new Set(arr.map(i=>i.k))].map(k=>`<span class="tg ${cls}">${esc(CH[k][0])}</span>`).join('');
  // แสดงเฉพาะ err/warn ในรายการ ส่วน info สรุปเป็นจำนวน
  return mk(e,'err') + mk(w,'warn') + (n.length ? `<span class="tg info">ข้อมูลเพิ่มเติม ${n.length}</span>` : '');
}
let cur = [];
function renderList(){
  cur = filtered();
  $('cnt').textContent = `แสดง ${Math.min(shown,cur.length)} จาก ${cur.length} คน`;
  if(!cur.length){ $('list').innerHTML='<div class="empty">ไม่พบข้อมูลตามเงื่อนไข</div>'; $('more').style.display='none'; return; }
  $('list').innerHTML = cur.slice(0,shown).map(s => `
    <div class="st" data-id="${s.id}">
      <img class="av" loading="lazy" src="${esc(s.image)}" alt="" onerror="this.style.visibility='hidden'">
      <div class="mn">
        <div class="nm">${esc(s.prefix)} ${esc(s.fn)} ${esc(s.ln)}</div>
        <div class="sub">รหัส ${esc(s.code)} · ผลัด ${esc(s.platoon)} · ร้อย ${esc(s.company)} · ${esc(s.section||'ไม่ระบุสาขา')}${s.status==='resigned'?' · <b style="color:var(--err)">ลาออก</b>':''}</div>
        <div class="tags">${tagsHtml(s)}</div>
      </div>
    </div>`).join('');
  $('list').querySelectorAll('.st').forEach(el => el.onclick = () => openDetail(+el.dataset.id));
  $('more').style.display = cur.length>shown ? '' : 'none';
}
function renderAll(){ shown=50; renderTiles(); renderChecks(); renderList(); }

// ----- รายละเอียดรายคน -----
const maskId = id => id && id.length===13 ? id[0]+'-••••-•••••-••-'+id[12] : (id||'');
const fmtId  = id => id && id.length===13 ? `${id[0]}-${id.slice(1,5)}-${id.slice(5,10)}-${id.slice(10,12)}-${id[12]}` : id;
function openDetail(id){
  const s = S.find(x=>x.id===id); if(!s) return;
  $('dt').textContent = `${s.prefix} ${s.fn} ${s.ln} (${s.code})`;
  const rel = Object.entries(s.rel||{});
  $('dbody').innerHTML = `
    <div class="pf"><img src="${esc(s.image)}" alt="" onerror="this.style.visibility='hidden'">
      <div class="grid" style="flex:1;align-content:start">
        <div><span>รหัสนักเรียน</span>${val(s.code)}</div>
        <div><span>สถานะ</span>${val(s.status)}</div>
        <div class="full"><span>ชื่อ-นามสกุล</span>${val(s.prefix+' '+s.fn+' '+s.ln)}</div>
        <div class="full"><span>สถานะรูป</span>${val(s.imgstatus)} ${s.imgnote?'· '+esc(s.imgnote):''}</div>
      </div></div>
    <div class="grid">
      <div class="full"><span>เลขบัตรประชาชน</span><span id="idv" style="display:inline;font-size:14px;color:inherit">${esc(maskId(s.idcard))}</span> <span class="link" id="idt">แสดง</span></div>
      <div><span>เบอร์โทร</span>${val(s.phone)}</div>
      <div><span>LINE ID</span>${val(s.line)}</div>
      <div><span>ผลัด</span>${val(s.platoon)}</div>
      <div><span>กองร้อย / กองพัน</span>${val(s.company)} / ${val(s.battalion)}</div>
      <div class="full"><span>สาขาวิชาชีพ</span>${val(s.section)}</div>
      <div><span>เพศ</span>${val(s.gender)}</div>
      <div><span>อายุ</span>${val(s.age)}</div>
      <div><span>น้ำหนัก (กก.)</span>${val(s.weight)}</div>
      <div><span>ส่วนสูง (ซม.)</span>${val(s.height)}</div>
      <div><span>BMI</span>${val(s.bmi)}</div>
      <div><span>เกณฑ์ BMI</span>${val(s.bmicat)}</div>
    </div>
    <div class="sec">ผลการตรวจสอบ (${s.issues.length})</div>
    ${s.issues.length ? s.issues.map(i=>`<div class="iss ${i.s}"><b>${SEVTXT[i.s]}</b><span>${esc(i.m)}</span></div>`).join('') : '<div class="iss" style="background:var(--okbg)">ไม่พบปัญหา ✓</div>'}
    <div class="sec">ข้อมูลที่เชื่อมกับนักเรียนคนนี้</div>
    ${rel.length ? '<div class="grid">'+rel.map(([k,v])=>`<div><span>${esc(k)}</span>${v} รายการ</div>`).join('')+'</div>' : '<span style="color:var(--mut);font-size:13px">ไม่มี</span>'}
    ${s.bmirec.length ? `<div class="sec">บันทึก BMI</div><table><tr><th>ภาคเรียน</th><th>อายุ</th><th>น้ำหนัก</th><th>ส่วนสูง</th><th>BMI</th><th>ผล</th></tr>${s.bmirec.map(r=>'<tr>'+r.map(c=>`<td>${val(c)}</td>`).join('')+'</tr>').join('')}</table>` : ''}
    ${s.fit.length ? `<div class="sec">ผลทดสอบร่างกาย</div><table><tr><th>ครั้งที่</th><th>สถานะ</th><th>ดึงข้อ</th><th>ดันพื้น</th><th>ลุกนั่ง</th><th>วิ่ง(วิ)</th><th>รวม</th><th>หมายเหตุ</th></tr>${s.fit.map(r=>'<tr>'+r.map(c=>`<td>${val(c)}</td>`).join('')+'</tr>').join('')}</table>` : ''}
  `;
  let shownId=false;
  $('idt').onclick = () => { shownId=!shownId; $('idv').textContent = shownId ? fmtId(s.idcard) : maskId(s.idcard); $('idt').textContent = shownId?'ซ่อน':'แสดง'; };
  dlg.showModal();
}

// ----- CSV -----
$('csv').onclick = () => {
  const rows = [['รหัส','ชื่อ-นามสกุล','ผลัด','กองร้อย','สาขา','ระดับ','หัวข้อ','รายละเอียด']];
  filtered().forEach(s => s.issues.filter(i=>i.s!=='info').forEach(i => rows.push([s.code, `${s.prefix} ${s.fn} ${s.ln}`, s.platoon, s.company, s.section, SEVTXT[i.s], CH[i.k][0], i.m])));
  const csv = '\ufeff' + rows.map(r => r.map(c => `"${String(c??'').replace(/"/g,'""')}"`).join(',')).join('\r\n');
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8'}));
  a.download = 'student_check_' + new Date().toISOString().slice(0,10) + '.csv';
  a.click(); URL.revokeObjectURL(a.href);
};

// ----- events -----
const dlg = $('dlg');
dlg.addEventListener('click', e => { if(e.target===dlg) dlg.close(); });
['q','fSev','fPl','fCo','fSec'].forEach(id => $(id).addEventListener(id==='q'?'input':'change', () => {
  if(id==='fSev') state.tile = $('fSev').value;
  shown=50; renderTiles(); renderList();
}));
$('more').onclick = () => { shown += 50; renderList(); };
$('clr').onclick = () => { $('q').value=''; ['fSev','fPl','fCo','fSec'].forEach(i=>$(i).value=''); state={check:'',tile:''}; renderAll(); };

renderOrph(); renderAll();
</script>
</body>
</html>
