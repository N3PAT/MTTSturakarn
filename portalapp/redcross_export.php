<?php
// ส่งออกรายชื่อช่วยงานกาชาด (เฉพาะแอดมิน) : พิมพ์/บันทึก PDF หรือดาวน์โหลด Word
require_once __DIR__ . '/maintenance_gate.php';
if (!isset($conn) && !isset($pdo)) {
    foreach (['config.php', 'db.php', 'db_connect.php', 'connect.php'] as $f) {
        if (is_file(__DIR__ . "/$f")) { require_once __DIR__ . "/$f"; break; }
    }
}
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['admin_id'])) { http_response_code(403); exit('เฉพาะแอดมิน กรุณาเข้าสู่ระบบแอดมินก่อน'); }
$db = $pdo ?? $conn ?? null;
if (!$db) exit('ไม่พบการเชื่อมต่อฐานข้อมูล');

$sql = 'SELECT r.duty_date, s.prefix, s.first_name, s.last_name FROM redcross_signups r
        JOIN students s ON s.student_code = r.student_code ORDER BY r.duty_date, r.student_code';
$res = $db->query($sql);
$rows = $db instanceof PDO ? $res->fetchAll(PDO::FETCH_ASSOC) : $res->fetch_all(MYSQLI_ASSOC);
$by = [];
foreach ($rows as $r) $by[$r['duty_date']][] = $r;

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function th($v) { return str_replace(range(0, 9), ['๐','๑','๒','๓','๔','๕','๖','๗','๘','๙'], (string)$v); }

$word = ($_GET['format'] ?? '') === 'doc';
if ($word) {
    header('Content-Type: application/msword; charset=utf-8');
    header('Content-Disposition: attachment; filename="redcross_2570.doc"');
}
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>รายชื่อช่วยงานกาชาด 2570</title>
<style>
@page { size: A4; margin: 18mm 20mm; }
body { font-family: 'TH SarabunPSK', 'TH Sarabun New', 'Sarabun', sans-serif; font-size: 16pt; color: #000; background: #fff; }
.doc { max-width: 600px; margin: auto; }
h1 { font-size: 18pt; font-weight: normal; text-align: center; margin: 0 0 16px; }
.day { page-break-inside: avoid; break-inside: avoid; margin-bottom: 20px; }
.day p { text-align: center; margin: 0 0 2px; }
table { width: 100%; border-collapse: collapse; }
td, th { border: 1px solid #000; padding: 0 6px; font-weight: normal; height: 22px; }
td.n { border-width: 1px 0; }
.c { text-align: center; }
.bar { text-align: center; margin-bottom: 16px; }
.bar a, .bar button { font: inherit; margin: 0 6px; }
@media print { .bar { display: none; } }
</style>
</head>
<body>
<div class="doc">
<?php if (!$word): ?>
<div class="bar">
  <button onclick="window.print()">พิมพ์ / บันทึก PDF</button>
  <a href="?format=doc">ดาวน์โหลด Word</a>
</div>
<?php endif ?>
<h1>รายชื่อ นชท. ชั้นปีที่ ๑ ภาคปกติ รุ่นที่ ๖๗<br>ร่วมงานกาชาด ประจำปี ๒๕๗๐</h1>
<?php for ($d = 18; $d <= 31; $d++): $list = $by["2027-01-$d"] ?? []; ?>
<div class="day">
  <p>วันที่ <?= th($d) ?> มกราคม ๒๕๗๐</p>
  <table>
    <tr><th width="10%">ลำดับ</th><th colspan="3">ชื่อ - นามสกุล</th><th width="18%">หมายเหตุ</th></tr>
    <?php foreach ($list ?: [null] as $i => $p): ?>
    <tr>
      <td class="c"><?= $p ? $i + 1 : '' ?></td>
      <td class="n" width="10%"><?= $p ? h(trim((string)$p['prefix']) ?: 'นชท.') : '' ?></td>
      <td class="n" width="30%"><?= h($p['first_name'] ?? '') ?></td>
      <td class="n" width="32%"><?= h($p['last_name'] ?? '') ?></td>
      <td></td>
    </tr>
    <?php endforeach ?>
  </table>
</div>
<?php endfor ?>
</div>
</body>
</html>
