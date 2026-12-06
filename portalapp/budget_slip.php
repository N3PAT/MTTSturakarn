<?php
/**
 * budget_slip.php — ดูสลิปของรายการงบ
 *   budget_slip.php?id=N            → หน้าดูสลิป (รองรับ PWA: มีปุ่มย้อนกลับ ซูมได้ ไม่หลุดออกจากแอป)
 *   budget_slip.php?id=N&raw=1      → ตัวรูปสลิปเอง (ใช้ใน <img>)
 * เปิดได้เฉพาะนักเรียนที่ล็อกอินหรือแอดมิน — รูปจริงอยู่ใน budget_slips/ ซึ่งเข้าตรงไม่ได้
 * วางไว้ในโฟลเดอร์หลัก (ข้างๆ budget.php)
 */
session_start();
ini_set('display_errors', 0);
date_default_timezone_set('Asia/Bangkok');

require_once 'db.php';
require_once 'budget_lib.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$isStudent = !empty($_SESSION['student_code']);
$isAdmin = false;
foreach (['admin_id', 'admin_username', 'admin_user', 'admin', 'admin_logged_in', 'is_admin'] as $k) {
    if (!empty($_SESSION[$k])) { $isAdmin = true; break; }
}
session_write_close();

$id  = (int)($_GET['id'] ?? 0);
// เบราว์เซอร์รุ่นใหม่บอกเองว่ากำลังขอเป็นรูป (Sec-Fetch-Dest) ใช้เป็นตัวสำรองของ raw=1
$raw = isset($_GET['raw']) || (($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'image');

function slip_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** หน้าข้อความสั้นๆ (ใช้เมื่อเปิดหน้าดูสลิปแล้วเข้าไม่ได้/ไม่พบ) */
function slip_message(int $code, string $msg, string $backUrl, string $backText): void
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html lang="th"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . '<meta name="theme-color" content="#503896"><link rel="manifest" href="manifest.json">'
       . '<title>สลิปโอนเงิน - MTTS</title>'
       . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:system-ui,sans-serif;background:#f2f3f8;color:#1c1b29;text-align:center;padding:24px}'
       . 'a{display:inline-block;margin-top:14px;padding:10px 20px;border-radius:999px;background:#503896;color:#fff;text-decoration:none}</style></head><body><div>'
       . '<p>' . slip_h($msg) . '</p><a href="' . slip_h($backUrl) . '">' . slip_h($backText) . '</a></div></body></html>';
    exit;
}

$backUrl = ($isAdmin && !$isStudent) ? 'admin/admin_budget.php' : 'budget.php';

if (!$isStudent && !$isAdmin) {
    if ($raw) { http_response_code(403); exit; }
    slip_message(403, 'กรุณาเข้าสู่ระบบก่อนดูสลิป', 'login.php', 'ไปหน้าเข้าสู่ระบบ');
}
if ($id <= 0) {
    if ($raw) { http_response_code(404); exit; }
    slip_message(404, 'ไม่พบสลิป', $backUrl, 'กลับ');
}

try {
    $st = $conn->prepare('SELECT slip_file, title, amount, entry_date, entry_type FROM budget_entries WHERE id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
} catch (Throwable $e) {
    error_log('budget_slip: ' . $e->getMessage());
    if ($raw) { http_response_code(500); exit; }
    slip_message(500, 'เกิดข้อผิดพลาด กรุณาลองใหม่อีกครั้ง', $backUrl, 'กลับ');
}

$file = (string)($row['slip_file'] ?? '');
$path = budget_slip_dir() . '/' . $file;
if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $file) || !is_file($path)) {
    if ($raw) { http_response_code(404); exit; }
    slip_message(404, 'ไม่พบรูปสลิปของรายการนี้', $backUrl, 'กลับ');
}

/* ---------- ส่งตัวรูป ---------- */
if ($raw) {
    $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    $ext = pathinfo($file, PATHINFO_EXTENSION);
    header('Content-Type: ' . $types[$ext]);
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    header('Vary: Cookie');
    if (isset($_GET['download'])) {
        header('Content-Disposition: attachment; filename="slip-' . $id . '.' . $ext . '"');
    }
    readfile($path);
    exit;
}

/* ---------- หน้าดูสลิป (PWA) ---------- */
$months = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
$when = '';
if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)$row['entry_date'], $m)) {
    $when = (int)$m[3] . ' ' . $months[(int)$m[2]] . ' ' . ((int)$m[1] + 543);
}
$isIn = ($row['entry_type'] ?? '') === 'income';
$amount = ($isIn ? '+' : '−') . '฿' . number_format((float)$row['amount'], 2);
$img = '?id=' . $id . '&raw=1';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#503896">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="robots" content="noindex,nofollow">
  <title>สลิปโอนเงิน - MTTS</title>
  <link rel="manifest" href="manifest.json">
  <link rel="apple-touch-icon" href="icon-192x192.png">
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@400;500;600&display=swap" rel="stylesheet">
  <style>
    :root{--st:env(safe-area-inset-top,0px);--sb:env(safe-area-inset-bottom,0px)}
    *{box-sizing:border-box;margin:0;padding:0;-webkit-tap-highlight-color:transparent}
    html,body{height:100%}
    body{display:flex;flex-direction:column;background:#14131f;color:#fff;font-family:'Prompt',system-ui,sans-serif;overscroll-behavior:none}
    .bar{flex:none;display:flex;align-items:center;gap:10px;padding:calc(var(--st) + 8px) 12px 10px;background:#503896}
    .bar a,.bar button{display:grid;place-items:center;flex:none;width:40px;height:40px;border:0;border-radius:50%;background:rgba(255,255,255,.16);color:#fff;font:inherit;font-size:1.15rem;text-decoration:none;cursor:pointer}
    .bar .t{flex:1;min-width:0}
    .bar .t b{display:block;font-size:.95rem;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    .bar .t span{display:block;font-size:.74rem;opacity:.85}
    .stage{flex:1;min-height:0;overflow:auto;display:flex;touch-action:pan-x pan-y pinch-zoom;-webkit-overflow-scrolling:touch}
    .stage img{margin:auto;display:block;max-width:100%;max-height:100%;object-fit:contain;cursor:zoom-in}
    .stage.zoom img{max-width:none;max-height:none;width:220%;cursor:zoom-out}
    .hint{flex:none;padding:8px 12px calc(10px + var(--sb));text-align:center;font-size:.72rem;opacity:.7}
  </style>
</head>
<body>
  <header class="bar">
    <a href="<?= slip_h($backUrl) ?>" id="back" aria-label="ย้อนกลับ">&#8592;</a>
    <div class="t">
      <b><?= slip_h($row['title']) ?></b>
      <span><?= slip_h($amount) ?><?= $when !== '' ? ' · ' . slip_h($when) : '' ?></span>
    </div>
    <a href="<?= slip_h($img) ?>&download=1" download aria-label="ดาวน์โหลดรูปสลิป">&#11015;</a>
  </header>
  <main class="stage" id="stage">
    <img id="pic" src="<?= slip_h($img) ?>" alt="รูปสลิปโอนเงิน">
  </main>
  <div class="hint">แตะสองครั้งเพื่อซูม · หรือใช้สองนิ้วถ่างภาพ</div>

<script>
(function () {
  var BACK = <?= json_encode($backUrl) ?>;
  document.getElementById('back').addEventListener('click', function (e) {
    e.preventDefault();
    if (history.length > 1) history.back(); else location.href = BACK;   // เปิดตรงๆ ในแอป PWA ไม่มีประวัติ → กลับหน้างบ
  });
  var st = document.getElementById('stage'), last = 0;
  st.addEventListener('click', function () {
    var n = Date.now();
    if (n - last < 320) { st.classList.toggle('zoom'); st.scrollTo(0, 0); last = 0; } else { last = n; }
  });
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () { navigator.serviceWorker.register('sw.js').catch(function () {}); });
  }
})();
</script>
</body>
</html>
