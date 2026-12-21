<?php
/**
 * birthday_popup.php — popup กรอกวันเดือนปีเกิด (บันทึกลง students.dob)
 * require จาก main.php หลังตรวจ login และมี $conn แล้ว
 */
// ถูกเรียกตรง ๆ ตอนกดบันทึก (ไม่ได้ผ่าน main.php) ต้องเปิด session และต่อฐานข้อมูลเอง
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    ini_set('display_errors', 0);
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    require_once __DIR__ . '/db.php';
    if (empty($_SESSION['student_code']) || !isset($conn)) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'กรุณาเข้าสู่ระบบใหม่'], JSON_UNESCAPED_UNICODE);
        exit();
    }
    $conn->set_charset('utf8mb4');
}
if (empty($_SESSION['student_code']) || !isset($conn)) return;

if (empty($_SESSION['dob_token'])) $_SESSION['dob_token'] = bin2hex(random_bytes(16));

/* ---------- บันทึกข้อมูล (AJAX) ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['dob_token'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $reply = function (bool $ok, string $msg = '') {
        echo json_encode(['ok' => $ok, 'message' => $msg], JSON_UNESCAPED_UNICODE);
        exit();
    };
    if (!hash_equals($_SESSION['dob_token'], (string)$_POST['dob_token'])) {
        $reply(false, 'หน้าหมดอายุ กรุณารีเฟรชแล้วลองใหม่');
    }
    $d = (int)($_POST['day'] ?? 0);
    $m = (int)($_POST['month'] ?? 0);
    $y = (int)($_POST['year'] ?? 0) - 543;
    if (!checkdate($m, $d, $y)) $reply(false, 'วันที่ไม่ถูกต้อง กรุณาตรวจสอบอีกครั้ง');

    $dob = sprintf('%04d-%02d-%02d', $y, $m, $d);
    $age = (new DateTime($dob))->diff(new DateTime('today'))->y;
    if ($age < 13 || $age > 35) $reply(false, 'ปีเกิดไม่ถูกต้อง กรุณาตรวจสอบอีกครั้ง');

    try {
        $code = (string)$_SESSION['student_code'];
        $st = $conn->prepare("UPDATE students SET dob = ? WHERE student_code = ? AND dob IS NULL");
        $st->bind_param('ss', $dob, $code);
        if (!$st->execute()) throw new Exception($st->error);
        try { // อายุเป็นข้อมูลเสริม ถ้าบันทึกไม่ได้ก็ไม่ให้กระทบวันเกิด
            $st = $conn->prepare("UPDATE students SET age = ? WHERE student_code = ?");
            $st->bind_param('is', $age, $code);
            $st->execute();
        } catch (Throwable $ex) {
            error_log('birthday_popup age: ' . $ex->getMessage());
        }
        $reply(true);
    } catch (Throwable $ex) {
        error_log('birthday_popup save: ' . $ex->getMessage());
        $reply(false, 'บันทึกไม่สำเร็จ (ฐานข้อมูล ' . (int)$ex->getCode() . ')');
    }
}

/* ---------- แสดง popup เฉพาะคนที่ยังไม่ได้กรอก ---------- */
function birthday_popup_html(mysqli $db): string
{
    try {
        $code = (string)$_SESSION['student_code'];
        $st = $db->prepare("SELECT 1 FROM students WHERE student_code = ? AND dob IS NULL");
        $st->bind_param('s', $code);
        $st->execute();
        if (!$st->get_result()->fetch_row()) return '';
    } catch (Throwable $ex) {
        error_log('birthday_popup check: ' . $ex->getMessage());
        return '';
    }

    $options = function (array $list): string {
        $html = '';
        foreach ($list as $value => $label) $html .= "<option value=\"$value\">$label</option>";
        return $html;
    };
    $days = array_combine(range(1, 31), range(1, 31));
    $months = array_combine(range(1, 12), ['มกราคม','กุมภาพันธ์','มีนาคม','เมษายน','พฤษภาคม','มิถุนายน','กรกฎาคม','สิงหาคม','กันยายน','ตุลาคม','พฤศจิกายน','ธันวาคม']);
    $now = (int)date('Y') + 543;
    $years = array_combine(range($now - 13, $now - 35), range($now - 13, $now - 35));

    ob_start(); ?>
<style>
  .dob-overlay{position:fixed;inset:0;z-index:9000;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(28,27,41,.6)}
  .dob-box{width:100%;max-width:360px;background:#fff;border-radius:20px;padding:24px 20px;text-align:center}
  .dob-box h2{margin:0 0 4px;font-size:1.15rem;color:#503896}
  .dob-box p{margin:0 0 16px;font-size:.82rem;color:#6b7280}
  .dob-row{display:grid;grid-template-columns:1fr 1.6fr 1.2fr;gap:8px}
  .dob-row select{width:100%;height:44px;border:1px solid #d5d8e3;border-radius:12px;background:#fff;color:#1c1b29;font:inherit;font-size:.85rem;padding:0 6px}
  .dob-box .dob-error{min-height:1.4em;margin:8px 0;color:#dc2626}
  .dob-box button{width:100%;height:46px;border:0;border-radius:999px;background:#503896;color:#fff;font:inherit;font-weight:600;cursor:pointer}
  .dob-box button:disabled{opacity:.6}
</style>
<div class="dob-overlay" id="dobOverlay" role="dialog" aria-modal="true" aria-labelledby="dobTitle">
  <form class="dob-box" id="dobForm">
    <h2 id="dobTitle">กรอกวันเดือนปีเกิด</h2>
    <p>กรอกครั้งเดียว กรุณาตรวจสอบก่อนบันทึก</p>
    <input type="hidden" name="dob_token" value="<?= htmlspecialchars($_SESSION['dob_token']) ?>">
    <div class="dob-row">
      <select name="day" aria-label="วัน" required><option value="">วัน</option><?= $options($days) ?></select>
      <select name="month" aria-label="เดือน" required><option value="">เดือน</option><?= $options($months) ?></select>
      <select name="year" aria-label="ปี พ.ศ." required><option value="">ปี พ.ศ.</option><?= $options($years) ?></select>
    </div>
    <p class="dob-error" id="dobError" role="alert"></p>
    <button type="submit">บันทึก</button>
  </form>
</div>
<script>
(() => {
  const form = document.getElementById('dobForm');
  const error = document.getElementById('dobError');
  const button = form.querySelector('button');
  document.body.style.overflow = 'hidden';
  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    button.disabled = true;
    error.textContent = '';
    try {
      const res = await fetch('birthday_popup.php', { method: 'POST', body: new FormData(form) });
      const text = await res.text();
      let data;
      try { data = JSON.parse(text); }
      catch (_) { throw new Error('บันทึกไม่สำเร็จ (HTTP ' + res.status + ') ' + text.trim().slice(0, 80)); }
      if (!data.ok) throw new Error(data.message);
      document.getElementById('dobOverlay').remove();
      document.body.style.overflow = '';
    } catch (err) {
      error.textContent = err instanceof TypeError ? 'เชื่อมต่อเซิร์ฟเวอร์ไม่ได้ กรุณาลองใหม่' : err.message;
      button.disabled = false;
    }
  });
})();
</script>
<?php
    return ob_get_clean();
}
