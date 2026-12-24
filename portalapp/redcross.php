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
    $names[$k][] = ['code' => $r['student_code'], 'name' => "{$r['first_name']} {$r['last_name']}"];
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
:root{--p:#5b2a86;--soft:#efe8f7;--bg:#f6f4fa;--card:#fff;--ink:#241b2e;--mute:#6f647c;--line:#e4dcee;--red:#b4232f}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.55 'Sarabun',system-ui,sans-serif}
header{background:var(--p);color:#fff;padding:18px 16px 40px;border-radius:0 0 22px 22px}
header div,main{max-width:560px;margin:auto}
header a{color:#fff;text-decoration:none;font-size:14px}
h1{font-size:21px;margin:8px 0 0}
header p{margin:2px 0 0;opacity:.85}
main{padding:0 14px 28px}
.box{background:var(--card);border-radius:14px;padding:16px;margin-top:-24px;box-shadow:0 6px 18px rgba(64,30,100,.12)}
.msg{background:var(--soft);border-radius:10px;padding:10px 12px;margin-bottom:12px;font-weight:700}
.who{display:grid;grid-template-columns:auto 1fr;gap:4px 14px;margin:0 0 12px;padding-bottom:12px;border-bottom:1px solid var(--line)}
.who dt{color:var(--mute)}.who dd{margin:0;font-weight:700}
label{display:block;font-weight:700;margin-bottom:6px}
select,button{font:inherit;border-radius:10px}
select{width:100%;padding:11px;border:1px solid var(--line);background:#fff;color:var(--ink)}
.go{width:100%;padding:12px;margin-top:10px;background:var(--p);color:#fff;border:0;font-weight:700}
h2{font-size:17px;margin:24px 2px 10px}
section{background:var(--card);border:1px solid var(--line);border-radius:12px;margin-bottom:10px;overflow:hidden}
h3{display:flex;justify-content:space-between;align-items:center;gap:8px;margin:0;padding:10px 12px;background:var(--soft);font-size:15px}
.tag{background:var(--p);color:#fff;border-radius:99px;padding:2px 10px;font-size:13px;white-space:nowrap}
.tag.full{background:var(--red)}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{padding:7px 8px;text-align:left;border-top:1px solid var(--line)}
th{color:var(--mute);font-weight:600}
th:first-child,td:first-child{width:40px;text-align:center}
tr.me{background:#fbf6d9}
.x{background:none;border:1px solid var(--red);color:var(--red);font-size:12px;padding:1px 8px;float:right}
.empty{margin:0;padding:8px 12px;color:var(--mute);font-size:13px}
</style>
</head>
<body>
<header><div><a href="main.php">‹ หน้าหลัก</a><h1>ภารกิจงานกาชาด 2570</h1><p>18–31 มกราคม 2570 · นชท. ชั้นปีที่ 1</p></div></header>
<main>
<form method="post" class="box">
  <input type="hidden" name="token" value="<?= h($_SESSION['rc_token']) ?>">
  <?php if ($msg): ?><div class="msg" role="status"><?= h($msg) ?></div><?php endif ?>
  <dl class="who">
    <dt>ชื่อ</dt><dd><?= h($name) ?></dd>
    <dt>เลขประจำตัว</dt><dd><?= h($code) ?></dd>
    <dt>สังกัด</dt><dd><?= h("หมวด {$me['platoon']} ร้อย {$me['company']} พัน {$me['battalion']}") ?></dd>
  </dl>
  <label for="date">วันที่ปฏิบัติภารกิจ</label>
  <select id="date" name="date" required>
    <option value="">เลือกวันที่</option>
    <?php foreach ($days as $k => $d): $left = max(0, $d['cap'] - ($count[$k] ?? 0)); ?>
    <option value="<?= $k ?>" <?= (!$left || isset($mine[$k])) ? 'disabled' : '' ?>><?= h($d['label']) ?> · <?= isset($mine[$k]) ? 'ลงแล้ว' : ($left ? "เหลือ $left" : 'เต็ม') ?></option>
    <?php endforeach ?>
  </select>
  <button class="go">ลงทะเบียน</button>
</form>

<?php $i = 0; foreach ($days as $k => $d): $list = $names[$k] ?? []; $left = max(0, $d['cap'] - count($list)); ?>
<?php if ($i % 7 === 0): ?><h2>สัปดาห์ที่ <?= $i / 7 + 1 ?></h2><?php endif; $i++; ?>
<section>
  <h3><span><?= h($d['label']) ?></span><span class="tag <?= $left ? '' : 'full' ?>"><?= $left ? "เหลือ $left จาก {$d['cap']}" : 'เต็ม' ?></span></h3>
  <?php if (!$list): ?><p class="empty">ยังไม่มีผู้ลงทะเบียน</p><?php else: ?>
  <table>
    <tr><th>ที่</th><th>เลขประจำตัว</th><th>ชื่อ–นามสกุล</th></tr>
    <?php foreach ($list as $no => $p): $own = $p['code'] === $code; ?>
    <tr<?= $own ? ' class="me"' : '' ?>>
      <td><?= $no + 1 ?></td><td><?= h($p['code']) ?></td>
      <td><?= h($p['name']) ?>
      <?php if ($own): ?>
        <form method="post">
          <input type="hidden" name="token" value="<?= h($_SESSION['rc_token']) ?>">
          <input type="hidden" name="date" value="<?= $k ?>">
          <button class="x" name="action" value="cancel">ยกเลิก</button>
        </form>
      <?php endif ?>
      </td>
    </tr>
    <?php endforeach ?>
  </table>
  <?php endif ?>
</section>
<?php endforeach ?>
</main>
</body>
</html>
