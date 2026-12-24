<?php
// ลงทะเบียนภารกิจงานกาชาด 2570 (ชั้นปีที่ 1)
require_once __DIR__ . '/maintenance_gate.php';
// ถ้า maintenance_gate.php ไม่ได้ต่อฐานข้อมูล ให้แก้ชื่อไฟล์เชื่อมต่อตรงนี้
if (!isset($conn) && !isset($pdo)) {
    foreach (['config.php', 'db.php', 'db_connect.php', 'connect.php'] as $f) {
        if (is_file(__DIR__ . "/$f")) { require_once __DIR__ . "/$f"; break; }
    }
}
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['student_code'])) { header('Location: login.php'); exit; }
$db = $pdo ?? $conn ?? null;
if (!$db) exit('ไม่พบการเชื่อมต่อฐานข้อมูล กรุณาแก้ชื่อไฟล์ใน redcross.php');

function q($sql, $p = []) {
    global $db;
    if ($db instanceof PDO) {
        $s = $db->prepare($sql); $s->execute($p);
        return $s->columnCount() ? $s->fetchAll(PDO::FETCH_ASSOC) : $s->rowCount();
    }
    $s = $db->prepare($sql);
    if ($p) $s->bind_param(str_repeat('s', count($p)), ...$p);
    $s->execute();
    $r = $s->get_result();
    return $r ? $r->fetch_all(MYSQLI_ASSOC) : $s->affected_rows;
}
function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

$days = [];
$dow = [1=>'จันทร์','อังคาร','พุธ','พฤหัสบดี','ศุกร์','เสาร์','อาทิตย์'];
for ($d = 18; $d <= 31; $d++) {
    $date = "2027-01-$d";
    $n = (int)date('N', strtotime($date));
    $days[$date] = ['label' => "วัน{$dow[$n]}ที่ $d ม.ค. 70", 'cap' => $n >= 5 ? 15 : 10];
}

$code = $_SESSION['student_code'];
$me = q('SELECT prefix, first_name, last_name, platoon, company, battalion FROM students WHERE student_code = ?', [$code])[0] ?? null;
if (!$me) exit('ไม่พบข้อมูลนักเรียน');
$name = trim("{$me['prefix']} {$me['first_name']} {$me['last_name']}");
if (empty($_SESSION['rc_token'])) $_SESSION['rc_token'] = bin2hex(random_bytes(16));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals($_SESSION['rc_token'], $_POST['token'] ?? '')) {
    $date = $_POST['date'] ?? '';
    $msg = 'กรุณาเลือกวันที่';
    if (isset($days[$date])) {
        if (($_POST['action'] ?? '') === 'cancel') {
            q('DELETE FROM redcross_signups WHERE student_code = ? AND duty_date = ?', [$code, $date]);
            $msg = 'ยกเลิก ' . $days[$date]['label'] . ' แล้ว';
        } else {
            // ล็อกกันลงพร้อมกันจนเกินยอด
            $lock = q("SELECT GET_LOCK('redcross', 5) AS l")[0]['l'] ?? 0;
            if (!$lock) {
                $msg = 'มีผู้ใช้งานจำนวนมาก กรุณาลองใหม่';
            } else {
                if (q('SELECT id FROM redcross_signups WHERE student_code = ? AND duty_date = ?', [$code, $date])) {
                    $msg = 'คุณลงวันนี้ไว้แล้ว';
                } elseif (q('SELECT COUNT(*) AS c FROM redcross_signups WHERE duty_date = ?', [$date])[0]['c'] >= $days[$date]['cap']) {
                    $msg = $days[$date]['label'] . ' เต็มแล้ว';
                } else {
                    q('INSERT INTO redcross_signups (student_code, duty_date) VALUES (?, ?)', [$code, $date]);
                    $msg = 'ลงทะเบียน ' . $days[$date]['label'] . ' แล้ว';
                }
                q("SELECT RELEASE_LOCK('redcross')");
            }
        }
    }
    $_SESSION['rc_msg'] = $msg;
    header('Location: redcross.php'); exit;
}
$msg = $_SESSION['rc_msg'] ?? ''; unset($_SESSION['rc_msg']);

$count = []; $names = []; $mine = [];
foreach (q('SELECT r.student_code, r.duty_date, s.first_name, s.last_name FROM redcross_signups r LEFT JOIN students s ON s.student_code = r.student_code ORDER BY r.created_at, r.id') as $r) {
    $k = $r['duty_date'];
    $count[$k] = ($count[$k] ?? 0) + 1;
    $names[$k][] = $r['student_code'] . ' ' . $r['first_name'] . ' ' . $r['last_name'];
    if ($r['student_code'] === $code) $mine[$k] = true;
}
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ลงทะเบียนงานกาชาด 2570</title>
<style>
:root{--p:#5b2a86;--bg:#f5f2f9;--card:#fff;--ink:#241b2e;--line:#ddd3e8;--red:#c62839}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 'Sarabun',system-ui,sans-serif}
header{background:var(--p);color:#fff;padding:14px 16px}
header a{color:#fff;text-decoration:none;margin-right:10px}
h1{display:inline;font-size:19px}
main{max-width:520px;margin:auto;padding:16px}
.box,details{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:12px;margin-bottom:10px}
label{display:block;font-weight:700;margin:8px 0 4px}
input,select,button{width:100%;font:inherit;padding:10px;border-radius:8px;border:1px solid var(--line)}
input{background:var(--bg)}
button{background:var(--p);color:#fff;border:0;margin-top:12px;font-weight:700}
button.x{background:#fff;color:var(--red);border:1px solid var(--red)}
.msg{border-left:5px solid var(--p)}
summary{display:flex;justify-content:space-between;gap:8px}
.left{font-weight:700;color:var(--p)}
.full{color:var(--red)}
ol{margin:8px 0 0;padding-left:24px}
</style>
</head>
<body>
<header><a href="main.php" aria-label="กลับหน้าหลัก">‹</a><h1>ภารกิจงานกาชาด 2570</h1></header>
<main>
<?php if ($msg): ?><div class="box msg" role="status"><?= h($msg) ?></div><?php endif ?>
<form method="post" class="box">
  <input type="hidden" name="token" value="<?= h($_SESSION['rc_token']) ?>">
  <label>ชื่อ–นามสกุล / เลขประจำตัว</label>
  <input readonly value="<?= h("$name / $code") ?>">
  <label>หมวด / ร้อย / กองพัน</label>
  <input readonly value="<?= h("หมวด {$me['platoon']} / ร้อย {$me['company']} / พัน {$me['battalion']}") ?>">
  <label for="date">วันที่ปฏิบัติภารกิจ</label>
  <select id="date" name="date" required>
    <option value="">เลือกวันที่</option>
    <?php foreach ($days as $k => $d): $left = max(0, $d['cap'] - ($count[$k] ?? 0)); ?>
    <option value="<?= $k ?>" <?= (!$left || isset($mine[$k])) ? 'disabled' : '' ?>><?= h($d['label']) ?> · <?= isset($mine[$k]) ? 'ลงแล้ว' : ($left ? "เหลือ $left" : 'เต็ม') ?></option>
    <?php endforeach ?>
  </select>
  <button>ลงทะเบียน</button>
</form>

<h2>ยอดคงเหลือ (ปี 1)</h2>
<?php foreach ($days as $k => $d): $used = $count[$k] ?? 0; $left = max(0, $d['cap'] - $used); ?>
<details>
  <summary><span><?= h($d['label']) ?><?= isset($mine[$k]) ? ' ✓' : '' ?></span>
  <span class="left <?= $left ? '' : 'full' ?>"><?= $left ? "เหลือ $left/{$d['cap']}" : 'เต็ม' ?></span></summary>
  <ol><?php foreach ($names[$k] ?? [] as $n): ?><li><?= h($n) ?></li><?php endforeach ?></ol>
  <?php if (isset($mine[$k])): ?>
  <form method="post">
    <input type="hidden" name="token" value="<?= h($_SESSION['rc_token']) ?>">
    <input type="hidden" name="date" value="<?= $k ?>">
    <button class="x" name="action" value="cancel">ยกเลิกการลงวันนี้</button>
  </form>
  <?php endif ?>
</details>
<?php endforeach ?>
</main>
</body>
</html>
