<?php
/**
 * gnor_forms.php — หน้ากรอกใบ กนร.๐๑–๐๕ (ใบลา / รายงานความผิด / รายงานชี้แจง / ชุดวอร์ม / เปลี่ยนเวร)
 * ดึงข้อมูลนักเรียนจากบัญชีที่ล็อกอิน, บันทึกลงตาราง gnor_forms, พิมพ์ A4 ได้
 * ชื่อ/ตำแหน่งผู้ลงชื่อเว้นว่างไว้ (ช่อง *_n, *_p) เพิ่มภายหลังได้
 */
session_start();
ini_set('display_errors', 0);
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

if (empty($_SESSION['student_code'])) { header('Location: login.php'); exit(); }
$code = (string)$_SESSION['student_code'];
$conn->set_charset('utf8mb4');
if (empty($_SESSION['gnor_token'])) $_SESSION['gnor_token'] = bin2hex(random_bytes(16));

$conn->query("CREATE TABLE IF NOT EXISTS gnor_forms (
  id INT AUTO_INCREMENT PRIMARY KEY, student_code VARCHAR(10) NOT NULL, form_type CHAR(2) NOT NULL,
  data MEDIUMTEXT NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_student_form (student_code, form_type)) DEFAULT CHARSET=utf8mb4");

function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function td($s): string { return strtr((string)$s, '0123456789', '๐๑๒๓๔๕๖๗๘๙'); }
function out($a) { header('Content-Type: application/json; charset=utf-8'); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit(); }

/* ---------- API ---------- */
if (isset($_GET['list'])) {
    $t = substr(preg_replace('/\D/', '', $_GET['list']), 0, 2);
    $st = $conn->prepare("SELECT id, created_at FROM gnor_forms WHERE student_code=? AND form_type=? ORDER BY id DESC LIMIT 30");
    $st->bind_param('ss', $code, $t); $st->execute();
    out($st->get_result()->fetch_all(MYSQLI_ASSOC));
}
if (isset($_GET['load'])) {
    $id = (int)$_GET['load'];
    $st = $conn->prepare("SELECT data FROM gnor_forms WHERE id=? AND student_code=?");
    $st->bind_param('is', $id, $code); $st->execute();
    $r = $st->get_result()->fetch_assoc();
    out($r ? json_decode($r['data'], true) : []);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    if (!hash_equals($_SESSION['gnor_token'], (string)($in['token'] ?? ''))) out(['ok' => false, 'message' => 'หน้าหมดอายุ กรุณารีเฟรช']);
    $t = (string)($in['form'] ?? '');
    if (!in_array($t, ['01', '02', '03', '04', '05'], true) || !is_array($in['data'] ?? null)) out(['ok' => false, 'message' => 'ข้อมูลไม่ถูกต้อง']);
    $json = json_encode($in['data'], JSON_UNESCAPED_UNICODE);
    $st = $conn->prepare("INSERT INTO gnor_forms (student_code, form_type, data) VALUES (?,?,?)");
    $st->bind_param('sss', $code, $t, $json);
    out($st->execute() ? ['ok' => true, 'id' => $st->insert_id] : ['ok' => false, 'message' => 'บันทึกไม่สำเร็จ']);
}

/* ---------- ข้อมูลนักเรียน → ค่าเริ่มต้นของทุกใบ ---------- */
$st = $conn->prepare("SELECT prefix, first_name, last_name, battalion, section FROM students WHERE student_code=? LIMIT 1");
$st->bind_param('s', $code); $st->execute();
$s = $st->get_result()->fetch_assoc() ?: [];
$trade = $year = $ton = '';
if (preg_match('/^(.+?)\.?\s*(\d+)\s*\/\s*(\d+)$/u', trim($s['section'] ?? ''), $m)) { $trade = $m[1]; $year = $m[2]; $ton = $m[3]; }
$trade_names = ['ชอ' => 'ช่างอิเล็กทรอนิกส์', 'ชฟ' => 'ช่างไฟฟ้ากำลัง']; // เพิ่มสาขาอื่นได้ที่นี่
$b = trim($s['battalion'] ?? '');
$mon = ['ม.ค.','ก.พ.','มี.ค.','เม.ย.','พ.ค.','มิ.ย.','ก.ค.','ส.ค.','ก.ย.','ต.ค.','พ.ย.','ธ.ค.'];
$D = [
    'place' => 'พัน นร.' . td($b) . ' กรม นร.รร.ชท.', 'to' => 'ผบ.พัน นร. ' . td($b) . ' กรม นร.รร.ชท.',
    'day' => td(date('j')), 'month' => $mon[(int)date('n') - 1], 'year' => td(substr((string)((int)date('Y') + 543), -2)),
    'name' => trim(($s['prefix'] ?? 'นชท.') . ' ' . ($s['first_name'] ?? '') . ' ' . ($s['last_name'] ?? '')),
    'code' => td($code), 'trade' => $trade_names[$trade] ?? $trade, 'ton' => td($ton), 'class_year' => td($year),
    'batch' => '๖๗', 'phase' => 'ปกติ',
];

/* ---------- ตัวช่างสร้างฟอร์ม ---------- */
function f($n, $w, $v = '', $m = ''): string {
    global $D;
    $val = $D[$n] ?? ($m !== '' ? ($D[$m] ?? '') : $v);
    return '<input class="f" name="' . $n . '" style="width:' . $w . ';flex-grow:' . (float)$w . '" value="' . e($val) . '"' . ($m !== '' ? ' data-m="' . $m . '"' : '') . '>';
}
function ck($n): string { return '<input type="checkbox" class="bx" name="' . $n . '">'; }
function top($subject): string {
    global $D;
    $D['subject'] = $subject;
    return '<div class="ln r">เขียนที่ ' . f('place', '60mm') . '</div>'
        . '<div class="ln r">วันที่ ' . f('day', '14mm') . ' เดือน ' . f('month', '28mm') . ' พ.ศ. ' . f('year', '16mm') . '</div>'
        . '<div class="ln h"><b>เรื่อง</b>' . f('subject', '60mm') . '</div><div class="ln h"><b>เรียน</b>' . f('to', '60mm') . '</div><br>';
}
function ln($h, $c = ''): string { return '<div class="ln ' . $c . '">' . $h . '</div>'; }
function sig($k, $pre = '(ลงชื่อ)', $date = true): string {
    return '<div class="sg">' . ln($pre . f($k . '_n', '40mm')) . ln('(' . f($k . '_n2', '40mm', '', $k . '_n') . ')', 'in')
        . ln('ตำแหน่ง' . f($k . '_p', '40mm'))
        . ($date ? ln(f($k . '_d', '12mm') . '/' . f($k . '_m', '16mm') . '/' . f($k . '_y', '12mm'), 'in') : '') . '</div>';
}
function me($k = 's', $m = 'name'): string {
    return '<div class="sg">' . ln('นชท.' . f($k . '_name', '40mm', '', $m)) . ln('(' . f($k . '_name2', '40mm', '', $m) . ')', 'in') . '</div>';
}
function who(): string { return f('name', '65mm'); }
$tabs = ['01' => 'ใบลา', '02' => 'รายงานความผิด', '03' => 'รายงานชี้แจง', '04' => 'ชุดวอร์ม', '05' => 'เปลี่ยนเวร'];
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ใบ กนร. - MTTS</title>
<link href="https://fonts.googleapis.com/css2?family=Sarabun:wght@400;700&display=swap" rel="stylesheet">
<style>
@font-face{font-family:'SarabunForm';src:local('TH SarabunPSK'),local('THSarabunPSK'),url('fonts/THSarabunPSK.ttf') format('truetype');font-weight:400}
@font-face{font-family:'SarabunForm';src:local('TH SarabunPSK Bold'),local('THSarabunPSK-Bold'),url('fonts/THSarabunPSK%20Bold.ttf') format('truetype');font-weight:700}
:root{--p:#503896}
*{box-sizing:border-box}
body{margin:0;background:#d9dce6;font-family:'SarabunForm','Sarabun',sans-serif;color:#000}
.bar{position:sticky;top:0;z-index:10;background:var(--p);color:#fff;padding:8px 10px;display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:18px}
.bar button,.bar select{font:inherit;border:0;border-radius:999px;padding:4px 14px;cursor:pointer}
.bar .tab{background:rgba(255,255,255,.18);color:#fff}.bar .tab.on{background:#fff;color:var(--p);font-weight:700}
.bar .act{background:#fbbf24;color:#3b2a00;font-weight:700}.bar .sp{flex:1}
.bar select{max-width:190px;background:#fff;color:#111;border-radius:8px}
.form{display:none}.form.on{display:block}
.sheet{width:210mm;min-height:297mm;margin:12px auto;background:#fff;padding:13mm 25.4mm 10mm;font-size:16pt;line-height:22pt;box-shadow:0 2px 12px rgba(0,0,0,.2)}
.sheet br{line-height:22pt}
.no{text-align:right;font-weight:700;margin-bottom:9mm}.ttl{text-align:center;font-weight:700;font-size:18pt;margin-bottom:6mm}
.ln{display:flex;align-items:baseline;column-gap:1mm;white-space:nowrap;min-height:22pt}
.ln.r{justify-content:flex-end}.ln.r .f{flex:0 0 auto!important}
.ln.h{width:74mm}.ln.h b{font-weight:400;width:12mm}
.ln.ind{padding-left:12.7mm}.ln.in{padding-left:9mm}
.ind{padding-left:12.7mm}.c{text-align:center;padding-left:45mm}
.f{border:0;border-bottom:1.5px dotted #000;border-radius:0;background:transparent;font:inherit;text-align:center;padding:0;height:20pt;flex:1 1 0;min-width:0;color:#000}
.f.l{text-align:left}.f.w{width:100%;display:block;height:22pt}
.bx{-webkit-appearance:none;appearance:none;flex:none;width:8mm;height:7mm;border:1.5px solid #000;margin:0 1mm;text-align:center;font:inherit;color:#000;cursor:pointer;align-self:center}
.bx:checked::after{content:"/"}
.sg{margin:8mm 0 0 auto;width:66mm}.ack{padding-left:88mm;margin-top:8mm}.ack+.sg{margin-top:2mm}
.two{display:flex;justify-content:space-between;align-items:flex-start}.two>.sg{margin:8mm 0 0}
hr{border:0;border-top:2px dashed #000;margin:7mm 0}
table{width:100%;border-collapse:collapse;line-height:20pt;margin-top:4mm;table-layout:fixed}
td,th{border:1px solid #000;padding:0 2px;text-align:center;font-weight:400}td .f{width:100%;border:0;display:block}
@media screen and (max-width:230mm){.sheet{zoom:.45;margin:6px 0}}
@media print{@page{size:A4;margin:0}body{background:#fff}.bar{display:none}.form{display:none!important}.form.on{display:block!important}
 .sheet{margin:0;box-shadow:none;break-after:page;height:296mm;min-height:0;overflow:hidden}.sheet:last-child{break-after:auto}}
</style>
</head>
<body>
<div class="bar">
  <?php foreach ($tabs as $k => $t): ?><button class="tab" data-t="<?= $k ?>">กนร.<?= td((int)$k) ?> <?= e($t) ?></button><?php endforeach; ?>
  <span class="sp"></span>
  <select id="hist" title="ใบที่บันทึกไว้"><option value="">ใบที่บันทึกไว้…</option></select>
  <button class="act" id="save">บันทึก</button>
  <button class="act" id="print">พิมพ์</button>
  <span id="msg"></span>
</div>

<!-- ===== กนร.๐๑ ใบลา ===== -->
<form class="form" id="f01">
<div class="sheet">
  <div class="no">กนร.๐๑</div>
  <?= top('รายงานขออนุญาตลากิจ/ลาป่วย') ?>
  <div class="ln ind">กระผม นชท. <?= f('name', '62mm') ?> เลขประจำตัว <?= f('code', '28mm') ?></div>
  <div class="ln">ตอนเรียน/สาขาวิชาช่าง <?= f('trade', '45mm') ?> ชั้นปีที่ <?= f('class_year', '12mm') ?> รุ่นที่ <?= f('batch', '14mm') ?> ขออนุญาตลา</div>
  <div class="ln"><?= ck('l_gid') ?>กิจ <?= ck('l_sick') ?>ป่วย เนื่องจาก <?= f('reason', '82mm') ?> มีกำหนด <?= f('days', '12mm') ?> วัน</div>
  <div class="ln">ตั้งแต่วันที่ <?= f('d1', '12mm') ?> เดือน <?= f('m1', '22mm') ?> พ.ศ. <?= f('y1', '12mm') ?> ถึง วันที่ <?= f('d2', '12mm') ?> เดือน <?= f('m2', '22mm') ?> พ.ศ. <?= f('y2', '12mm') ?></div>
  <div class="ln">ในระหว่างการลานี้ กระผมได้พักอาศัยอยู่บ้านเลขที่ <?= f('h', '18mm') ?> หมู่ที่ <?= f('moo', '12mm') ?> ซอย <?= f('soi', '30mm') ?></div>
  <div class="ln">ถนน <?= f('road', '30mm') ?> ตำบล/แขวง <?= f('sub', '32mm') ?> อำเภอ/เขต <?= f('dist', '32mm') ?> จังหวัด <?= f('prov', '32mm') ?></div>
  <div class="ln ind">ทั้งนี้ กระผมได้เคยลา <?= ck('p_gid') ?>กิจ <?= ck('p_sick') ?>ป่วย มาแล้ว <?= f('times', '12mm') ?> ครั้ง รวมครั้งนี้เป็น <?= f('tot', '12mm') ?> วัน</div>
  <div class="c">ควรมิควรแล้วแต่จะกรุณา</div>
  <?= me() ?>
  <hr>
  <div class="ln ind">ในปีการศึกษานี้ นชท. <?= f('y_name', '55mm', '', 'name') ?> ได้เคยลา <?= ck('y_gid') ?>กิจ <?= ck('y_sick') ?>ป่วย</div>
  <div class="ln">มาแล้ว <?= f('y_days', '12mm') ?> วัน รวมครั้งนี้เป็น <?= f('y_tot', '12mm') ?> วัน</div>
  <div class="ln ind">ทั้งนี้ การลาในช่วงปีการศึกษานี้อยู่ในอำนาจของ <?= f('auth', '50mm') ?> ผู้มีอำนาจ</div>
  <div>อนุญาตให้ลาได้ตามข้อบังคับฯ</div>
  <div class="ack">ทราบ</div>
  <div class="two"><?= sig('a', 'นชท.') ?><div><?= sig('b') ?><br><?= sig('c') ?></div></div>
</div>
<div class="sheet">
  <div class="ln r">พัน นร. <?= f('place2', '14mm', td($b)) ?> กรม นร.รร.ชท.</div>
  <div class="ln ind">ขอรับรองว่า นชท. <?= f('r_name', '60mm', '', 'name') ?> ชั้นปีที่ <?= f('r_year', '12mm', '', 'class_year') ?></div>
  <div class="ln">ตอนเรียน/สาขาวิชาช่าง <?= f('r_trade', '55mm', '', 'trade') ?> มีเวลาเรียนไม่น้อยกว่า ๘๐ %</div>
  <table>
    <tr><th rowspan="2" width="8%">ลำดับ</th><th rowspan="2">วิชา</th><th colspan="2">วันเรียน</th><th rowspan="2" width="20%">อาจารย์ผู้สอน</th><th rowspan="2" width="14%">วันที่อนุญาต</th></tr>
    <tr><th width="14%">วันที่</th><th width="18%">ระหว่างเวลา ถึงเวลา</th></tr>
    <?php for ($i = 1; $i <= 10; $i++): ?>
    <tr><td><?= td($i) ?></td><td><?= f("t{$i}_sub", '100%') ?></td><td><?= f("t{$i}_date", '100%') ?></td><td><?= f("t{$i}_time", '100%') ?></td><td><?= f("t{$i}_tch", '100%') ?></td><td><?= f("t{$i}_ok", '100%') ?></td></tr>
    <?php endfor; ?>
    <tr><td>&nbsp;</td><td></td><td></td><td></td><td></td><td></td></tr>
  </table>
  <br><div class="ack">- อนุมัติ</div>
  <?= sig('d') ?>
</div>
</form>

<!-- ===== กนร.๐๒ รายงานความผิด ===== -->
<form class="form" id="f02"><div class="sheet">
  <div class="no">กนร.๐๒</div>
  <?= top('รายงานความผิด') ?>
  <div class="ln ind">เนื่องด้วยกระผม/ดิฉัน <?= f('name', '62mm') ?> ชั้นปีที่ <?= f('class_year', '12mm') ?> ภาค <?= f('phase', '22mm') ?></div>
  <div class="ln">รหัสประจำตัว <?= f('code', '28mm') ?> ตอนเรียน/สาขาวิชาช่าง <?= f('trade', '50mm') ?> ได้กระทำความผิดหมวด</div>
  <div class="ln"><?= f('cat', '50mm') ?> กล่าวคือ <?= f('d1', '50mm') ?></div>
  <input class="f w l" name="d2"><input class="f w l" name="d3"><input class="f w l" name="d4">
  <div class="ln">ถูกตรวจพบโดย <?= f('by', '58mm') ?> เมื่อเวลา <?= f('time', '18mm') ?> ของวันที่ <?= f('on', '40mm') ?></div>
  <div class="ln">ในระหว่างปีการศึกษานี้ กระผม/ดิฉัน <?= f('ever', '20mm', 'ไม่เคย') ?> ถูกตัดคะแนนความประพฤติมาก่อน <?= f('pts', '20mm') ?> คะแนน</div>
  <div>ซึ่งความผิดในครั้งนี้ กระผม/ดิฉัน ยอมรับผิดทุกประการ</div>
  <div class="ind">จึงเรียนมาเพื่อกรุณาพิจารณา</div>
  <div class="c">ควรมิควรแล้วแต่จะกรุณา</div>
  <?= me() ?>
  <div class="ack">ทราบ</div><?= sig('a') ?>
</div></form>

<!-- ===== กนร.๐๓ รายงานชี้แจง ===== -->
<form class="form" id="f03"><div class="sheet">
  <div class="no">กนร.๐๓</div>
  <?= top('รายงานชี้แจง') ?>
  <div class="ln ind">เนื่องด้วยกระผม/ดิฉัน <?= f('name', '62mm') ?> ชั้นปีที่ <?= f('class_year', '12mm') ?> ภาค <?= f('phase', '22mm') ?></div>
  <div class="ln">รหัสประจำตัว <?= f('code', '28mm') ?> ตอนเรียน/สาขาวิชาช่าง <?= f('trade', '50mm') ?> ขออนุญาตชี้แจง</div>
  <div class="ln">ดังนี้ <?= f('d1', '125mm') ?></div>
  <input class="f w l" name="d2"><input class="f w l" name="d3"><input class="f w l" name="d4">
  <div class="ln">ถูกตรวจพบโดย <?= f('by', '58mm') ?> เมื่อเวลา <?= f('time', '18mm') ?> ของวันที่ <?= f('on', '40mm') ?></div>
  <div>กระผม/ดิฉัน ขอรับรองว่าเป็นความจริงทุกประการ</div>
  <div class="ind">จึงเรียนมาเพื่อกรุณาพิจารณา</div>
  <div class="c">ควรมิควรแล้วแต่จะกรุณา</div>
  <?= me() ?>
  <div class="ack">ทราบ</div><?= sig('a') ?>
</div></form>

<!-- ===== กนร.๐๔ แต่งกายชุดวอร์ม ===== -->
<form class="form" id="f04"><div class="sheet">
  <div class="no">กนร.๐๔</div>
  <div class="ttl">ใบขออนุญาตแต่งกายชุดวอร์ม</div>
  <?= top('ขออนุญาตแต่งกายชุดวอร์ม') ?>
  <div class="ln ind">เนื่องด้วยกระผม <?= f('name', '62mm') ?> ชั้นปีที่ <?= f('class_year', '12mm') ?></div>
  <div class="ln">รหัสประจำตัว <?= f('code', '28mm') ?> ตอนเรียน/สาขาวิชาช่าง <?= f('trade', '50mm') ?> มีความประสงค์</div>
  <div class="ln">ขออนุญาตแต่งกายชุดวอร์มในห้วง <?= f('period', '45mm') ?> ของวันที่ <?= f('from', '38mm') ?></div>
  <div class="ln">ถึงวันที่ <?= f('until', '38mm') ?> เนื่องจาก <?= f('d1', '80mm') ?></div>
  <input class="f w l" name="d2"><input class="f w l" name="d3">
  <div class="ind">จึงเรียนมาเพื่อกรุณาพิจารณา</div>
  <div class="c">ควรมิควรแล้วแต่จะกรุณา</div>
  <?= me() ?>
  <div class="ack">- อนุมัติ</div><?= sig('a') ?>
</div></form>

<!-- ===== กนร.๐๕ เปลี่ยนเวรรักษาการณ์ ===== -->
<form class="form" id="f05"><div class="sheet">
  <div class="no">กนร.๐๕</div>
  <div class="ttl">ใบขออนุญาตเปลี่ยนเวรรักษาการณ์</div>
  <?= top('ขออนุญาตเปลี่ยนเวรรักษาการณ์') ?>
  <div class="ln ind">กระผม <?= f('name', '62mm') ?> ชั้นปีที่ <?= f('class_year', '12mm') ?> รหัสประจำตัว <?= f('code', '28mm') ?></div>
  <div class="ln">ตอนเรียน/สาขาวิชาช่าง <?= f('trade', '50mm') ?> ปฏิบัติหน้าที่เวรรักษาการณ์</div>
  <div class="ln">ประจำวันที่ <?= f('duty_date', '38mm') ?> แต่ในวันดังกล่าว กระผมไม่สามารถปฏิบัติหน้าที่เวรรักษาการณ์ได้</div>
  <div class="ln">เนื่องจาก <?= f('d1', '125mm') ?></div>
  <input class="f w l" name="d2">
  <div class="ln">จึงขออนุญาตให้ นชท. <?= f('sub_name', '60mm') ?> รหัสประจำตัว <?= f('sub_code', '28mm') ?></div>
  <div class="ln">ปฏิบัติหน้าที่แทนกระผม และกระผมจะปฏิบัติหน้าที่เวรรักษาการณ์ ประจำวันที่ <?= f('back_date', '38mm') ?></div>
  <div class="ln">แทน นชท. <?= f('sub_name2', '60mm', '', 'sub_name') ?> ต่อไป</div>
  <div class="ind">จึงเรียนมาเพื่อทราบและดำเนินการต่อไป</div>
  <div class="c">ควรมิควรแล้วแต่กรุณา</div>
  <?= me() ?>
  <?= me('t', 'sub_name') ?>
  <div>เพื่อกรุณาพิจารณาต่อไป<br><?= ck('ok_yes') ?>อนุญาต<br><?= ck('ok_no') ?>ไม่อนุญาต</div>
  <div class="two"><?= sig('a') ?><div class="sg"><div>ทราบ</div><?= ln('(ลงชื่อ)' . f('b_n', '40mm')) . ln('(' . f('b_n2', '40mm', '', 'b_n') . ')', 'in') ?><div class="c">นายทหารเวร กรมนักเรียน</div><?= ln(f('b_d', '12mm') . '/' . f('b_m', '16mm') . '/' . f('b_y', '12mm'), 'in') ?></div></div>
</div></form>

<script>
const TOKEN = <?= json_encode($_SESSION['gnor_token']) ?>;
let cur = '01';
const $ = (s) => document.querySelector(s);
const note = (t) => { $('#msg').textContent = t; setTimeout(() => $('#msg').textContent = '', 3500); };

function show(t) {
  cur = t;
  document.querySelectorAll('.form').forEach(f => f.classList.toggle('on', f.id === 'f' + t));
  document.querySelectorAll('.tab').forEach(b => b.classList.toggle('on', b.dataset.t === t));
  refreshHist();
}
async function refreshHist() {
  const sel = $('#hist');
  sel.innerHTML = '<option value="">ใบที่บันทึกไว้…</option>';
  try {
    const rows = await (await fetch('?list=' + cur)).json();
    rows.forEach(r => sel.insertAdjacentHTML('beforeend', `<option value="${r.id}">${r.created_at}</option>`));
  } catch (_) {}
}
function collect() {
  const data = {};
  document.querySelectorAll('#f' + cur + ' input[name]').forEach(i => data[i.name] = i.type === 'checkbox' ? (i.checked ? 1 : 0) : i.value);
  return data;
}
document.querySelectorAll('.tab').forEach(b => b.onclick = () => show(b.dataset.t));
$('#save').onclick = async () => {
  try {
    const res = await fetch('gnor_forms.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ token: TOKEN, form: cur, data: collect() }) });
    const d = await res.json();
    note(d.ok ? 'บันทึกแล้ว' : (d.message || 'บันทึกไม่สำเร็จ'));
    if (d.ok) refreshHist();
  } catch (_) { note('บันทึกไม่สำเร็จ ลองใหม่อีกครั้ง'); }
};
$('#print').onclick = () => window.print();
$('#hist').onchange = async (ev) => {
  if (!ev.target.value) return;
  const data = await (await fetch('?load=' + ev.target.value)).json();
  document.querySelectorAll('#f' + cur + ' input[name]').forEach(i => {
    if (!(i.name in data)) return;
    if (i.type === 'checkbox') i.checked = !!+data[i.name]; else i.value = data[i.name];
  });
};
// ช่องที่ซ้ำกับช่องต้นทาง (data-m) อัปเดตตามอัตโนมัติ แก้เองทีหลังได้
document.querySelectorAll('.form').forEach(form => form.addEventListener('input', (ev) => {
  if (!ev.target.name) return;
  form.querySelectorAll('[data-m="' + ev.target.name + '"]').forEach(x => x.value = ev.target.value);
}));
show('01');
</script>
</body>
</html>
