<?php
// ==========================================
// recover.php — แก้ไขเบอร์โทร / ตั้งรหัสผ่านใหม่ (กรณี login ไม่ได้)
// ใช้เมื่อ "รหัสประจำตัวถูก แต่เบอร์โทรหรือรหัสผ่านไม่ถูก"
// ยืนยันตัวตนด้วย ชื่อ + นามสกุล ให้ตรงกับในระบบ
// ทุกเหตุการณ์ถูกบันทึกลงตาราง login_fail_log
// ==========================================
$session_lifetime = 2592000; // 30 วัน (ตรงกับ login.php)
ini_set('session.gc_maxlifetime', $session_lifetime);
ini_set('session.cookie_httponly', 1);
ini_set('session.use_only_cookies', 1);
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_secure', 1);
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

session_set_cookie_params([
    'lifetime' => $session_lifetime,
    'path'     => '/',
    'secure'   => true,
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();
require_once 'db.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

if (isset($_SESSION['student_code'])) {
    header('Location: main.php');
    exit();
}

if (empty($_SESSION['csrf_recover'])) {
    $_SESSION['csrf_recover'] = bin2hex(random_bytes(32));
}

const REC_MAX_PER_CODE = 5;   // พลาดได้กี่ครั้งต่อรหัสประจำตัว
const REC_MAX_PER_IP   = 30;  // พลาดได้กี่ครั้งต่อ IP
const REC_WINDOW_MIN   = 15;  // ช่วงเวลา (นาที)

function rec_ip(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function rec_ensure_tables(mysqli $conn): void {
    $conn->query("CREATE TABLE IF NOT EXISTS login_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_code VARCHAR(50) NOT NULL,
        ip VARCHAR(45) NOT NULL,
        attempted_at DATETIME NOT NULL,
        INDEX idx_code_time (student_code, attempted_at),
        INDEX idx_ip_time (ip, attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS login_fail_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_code VARCHAR(50) NOT NULL,
        event VARCHAR(40) NOT NULL,
        detail VARCHAR(255) DEFAULT NULL,
        ip VARCHAR(45) NOT NULL,
        user_agent VARCHAR(255) DEFAULT NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_code (student_code),
        INDEX idx_time (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function rec_log(mysqli $conn, string $code, string $event, string $detail = ''): void {
    try {
        $ip  = rec_ip();
        $ua  = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $now = date('Y-m-d H:i:s');
        $st  = $conn->prepare("INSERT INTO login_fail_log (student_code, event, detail, ip, user_agent, created_at) VALUES (?, ?, ?, ?, ?, ?)");
        $st->bind_param('ssssss', $code, $event, $detail, $ip, $ua, $now);
        $st->execute();
        $st->close();
    } catch (Throwable $e) {
        error_log('rec_log: ' . $e->getMessage());
    }
}

// ใช้ key "R:รหัส" เพื่อแยกการนับออกจากการ login ปกติ
function rec_is_locked(mysqli $conn, string $key): bool {
    $ip    = rec_ip();
    $since = date('Y-m-d H:i:s', time() - REC_WINDOW_MIN * 60);
    $st = $conn->prepare("SELECT
        (SELECT COUNT(*) FROM login_attempts WHERE student_code = ? AND attempted_at > ?) AS c,
        (SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND student_code LIKE 'R:%' AND attempted_at > ?) AS i");
    $st->bind_param('ssss', $key, $since, $ip, $since);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return (int)$r['c'] >= REC_MAX_PER_CODE || (int)$r['i'] >= REC_MAX_PER_IP;
}

function rec_record_fail(mysqli $conn, string $key): void {
    $ip  = rec_ip();
    $now = date('Y-m-d H:i:s');
    $st  = $conn->prepare("INSERT INTO login_attempts (student_code, ip, attempted_at) VALUES (?, ?, ?)");
    $st->bind_param('sss', $key, $ip, $now);
    $st->execute();
    $st->close();
}

function rec_clear(mysqli $conn, string $key): void {
    $st = $conn->prepare("DELETE FROM login_attempts WHERE student_code = ?");
    $st->bind_param('s', $key);
    $st->execute();
    $st->close();
}

// ทำเบอร์โทรให้เป็นตัวเลขล้วน (ตัดขีด/เว้นวรรค, เติม 0 นำหน้าถ้าเหลือ 9 หลัก)
function rec_norm_phone(string $s): string {
    $d = preg_replace('/\D+/', '', $s);
    if (strlen($d) === 9 && $d[0] !== '0') $d = '0' . $d;
    return $d;
}

// เบอร์โทรไทย 10 หลัก ขึ้นต้นด้วย 0
function rec_valid_phone(string $p): bool {
    return (bool)preg_match('/^0\d{9}$/', $p);
}

function rec_norm(string $s): string {
    $s = preg_replace('/\s+/u', ' ', trim($s));
    return mb_strtolower($s, 'UTF-8');
}

function rec_tail(string $s): string {
    return $s === '' ? '-' : '***' . substr($s, -4);
}

// เข้าสู่ระบบให้ทันที (ชุด session เดียวกับ login.php)
function rec_login(array $stu): void {
    session_regenerate_id(true);
    $_SESSION['csrf_login']   = bin2hex(random_bytes(32));
    $_SESSION['student_code'] = $stu['student_code'];
    $_SESSION['student_name'] = trim(($stu['prefix'] ?? '') . ($stu['first_name'] ?? '') . ' ' . ($stu['last_name'] ?? ''));
    $_SESSION['role']         = 'นักเรียน';
    $_SESSION['image']        = $stu['image'] ?? 'default_student.png';
    $_SESSION['platoon']      = $stu['platoon'] ?? '-';
    $_SESSION['company']      = $stu['company'] ?? '-';
    $_SESSION['battalion']    = $stu['battalion'] ?? '-';
    $_SESSION['section']      = $stu['section'] ?? '-';
    header('Location: main.php');
    exit();
}

$error   = '';
$success = '';
$phone_in = '';
$code_in = substr(trim((string)($_GET['code'] ?? '')), 0, 50);
$first_in = '';
$last_in  = '';
$mode_in  = 'phone';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code_in  = substr(trim((string)($_POST['student_code'] ?? '')), 0, 50);
    $first_in = trim((string)($_POST['first_name'] ?? ''));
    $last_in  = trim((string)($_POST['last_name'] ?? ''));
    $mode_in  = (($_POST['mode'] ?? '') === 'password') ? 'password' : 'phone';
    $new_phone = rec_norm_phone((string)($_POST['new_phone'] ?? ''));
    $phone_in  = $new_phone; // คงค่าไว้ในช่อง ไม่ต้องพิมพ์ใหม่เมื่อ error
    $new_pass = trim((string)($_POST['new_password'] ?? ''));
    $conf_pass = trim((string)($_POST['confirm_password'] ?? ''));

    if (!hash_equals($_SESSION['csrf_recover'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'เซสชันหมดอายุ กรุณารีเฟรชหน้าแล้วลองใหม่';
    } elseif ($code_in === '' || $first_in === '' || $last_in === '') {
        $error = 'กรุณากรอกรหัสประจำตัว ชื่อ และนามสกุลให้ครบ';
    } elseif ($mode_in === 'phone' && strlen($new_phone) !== 10) {
        $error = 'เบอร์โทรต้องมี 10 หลัก (ตอนนี้กรอกมา ' . strlen($new_phone) . ' หลัก)';
    } elseif ($mode_in === 'phone' && !rec_valid_phone($new_phone)) {
        $error = 'เบอร์โทรต้องขึ้นต้นด้วย 0 กรุณาตรวจสอบอีกครั้ง';
    } elseif ($mode_in === 'password' && strlen($new_pass) < 6) {
        $error = 'รหัสผ่านใหม่ต้องยาวอย่างน้อย 6 ตัวอักษร';
    } elseif ($mode_in === 'password' && $new_pass !== $conf_pass) {
        $error = 'รหัสผ่านใหม่และการยืนยันไม่ตรงกัน';
    } else {
        try {
            if (!isset($conn) || !($conn instanceof mysqli)) {
                throw new Exception('Database connection error');
            }
            $conn->set_charset('utf8mb4');
            rec_ensure_tables($conn);

            $key = 'R:' . $code_in;
            if (rec_is_locked($conn, $key)) {
                throw new RuntimeException('LOCKED');
            }

            $st = $conn->prepare("SELECT student_code, phone, prefix, first_name, last_name, image, platoon, company, battalion, section, status FROM students WHERE student_code = ? LIMIT 1");
            $st->bind_param('s', $code_in);
            $st->execute();
            $stu = $st->get_result()->fetch_assoc();
            $st->close();

            $first_ok = $stu && rec_norm($first_in) === rec_norm((string)$stu['first_name']);
            $last_ok  = $stu && rec_norm($last_in)  === rec_norm((string)$stu['last_name']);
            $verified = $stu && $first_ok && $last_ok;

            if (!$verified) {
                rec_record_fail($conn, $key);
                if (!$stu) {
                    $why   = 'ไม่พบรหัสประจำตัว';
                    $error = 'ไม่พบรหัสประจำตัวนี้ในระบบ กรุณาตรวจสอบรหัสประจำตัวอีกครั้ง';
                } elseif (!$first_ok && !$last_ok) {
                    $why   = 'ชื่อและนามสกุลไม่ตรง';
                    $error = 'ชื่อและนามสกุลไม่ตรงกับในระบบ';
                } elseif (!$first_ok) {
                    $why   = 'ชื่อไม่ตรง';
                    $error = 'ชื่อไม่ตรงกับในระบบ (ตรวจตัวสะกด เช่น ฎ/ฏ)';
                } else {
                    $why   = 'นามสกุลไม่ตรง';
                    $error = 'นามสกุลไม่ตรงกับในระบบ (ตรวจตัวสะกด เช่น ฎ/ฏ)';
                }
                rec_log($conn, $code_in, 'recover_verify_fail', $why);
            } elseif (strtolower(trim((string)($stu['status'] ?? ''))) === 'resigned') {
                rec_log($conn, $code_in, 'recover_resigned_blocked', 'บัญชีสถานะลาออก');
                $error = 'บัญชีนี้เข้าสู่ระบบไม่ได้ (สถานะลาออก) หากคิดว่าผิดพลาดให้ติดต่อเจ้าหน้าที่';
            } elseif ($mode_in === 'phone') {
                $old_phone = trim((string)($stu['phone'] ?? ''));
                $up = $conn->prepare("UPDATE students SET phone = ? WHERE student_code = ?");
                $up->bind_param('ss', $new_phone, $code_in);
                $up->execute();
                $up->close();
                rec_clear($conn, $key);
                rec_clear($conn, $code_in); // ปลดล็อกการ login ปกติด้วย
                rec_log($conn, $code_in, 'recover_phone_ok', 'แก้เบอร์โทร ' . rec_tail($old_phone) . ' -> ' . rec_tail($new_phone));
                $_SESSION['csrf_recover'] = bin2hex(random_bytes(32));
                rec_login($stu); // เข้าสู่ระบบให้ทันที แล้วไปหน้าหลัก
            } else {
                $hash = password_hash($new_pass, PASSWORD_DEFAULT);
                $up = $conn->prepare("UPDATE students SET password = ? WHERE student_code = ?");
                $up->bind_param('ss', $hash, $code_in);
                $up->execute();
                $up->close();
                rec_clear($conn, $key);
                rec_clear($conn, $code_in);
                rec_log($conn, $code_in, 'recover_password_ok', 'ตั้งรหัสผ่านใหม่');
                $_SESSION['csrf_recover'] = bin2hex(random_bytes(32));
                rec_login($stu); // เข้าสู่ระบบให้ทันที แล้วไปหน้าหลัก
            }
        } catch (Throwable $e) {
            if ($e->getMessage() === 'LOCKED') {
                $error = 'ลองผิดหลายครั้ง กรุณารอ ' . REC_WINDOW_MIN . ' นาทีแล้วลองใหม่';
            } else {
                error_log('Recover Error: ' . $e->getMessage());
                $error = 'เกิดข้อผิดพลาดของระบบ กรุณาลองใหม่อีกครั้ง';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title>แก้ไขเบอร์โทร / ตั้งรหัสผ่านใหม่ - MTTS</title>
  <meta name="theme-color" content="#503896" />
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet"/>
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet"/>
  <style>
    :root { --primary:#503896; --text:#1f2937; --gray:#6b7280; --border:#e5e7eb; --bg:#f3f4f6; }
    * { box-sizing:border-box; -webkit-tap-highlight-color:transparent; }
    body { font-family:'Prompt',sans-serif; background:var(--bg); margin:0; display:flex; justify-content:center; min-height:100vh; }
    .wrap { width:100%; max-width:430px; background:#fff; min-height:100vh; box-shadow:0 0 20px rgba(0,0,0,.05); }
    .bar { background:var(--primary); color:#fff; padding:calc(14px + env(safe-area-inset-top,0px)) 18px 14px; display:flex; align-items:center; gap:12px; }
    .bar a { color:#fff; text-decoration:none; font-size:1.1rem; }
    .bar h1 { font-size:1.05rem; font-weight:600; margin:0; }
    .body { padding:22px 20px 30px; }
    .hint { font-size:.85rem; color:var(--gray); line-height:1.6; margin:0 0 18px; }
    .alert { padding:12px; border-radius:12px; font-size:.85rem; margin-bottom:16px; text-align:center; line-height:1.5; }
    .alert.err { background:#fef2f2; border:1px solid #fecaca; color:#ef4444; }
    .alert.ok { background:#f0fdf4; border:1px solid #bbf7d0; color:#15803d; }
    .group { margin-bottom:16px; }
    label.lbl { display:block; font-size:.88rem; font-weight:500; color:var(--text); margin-bottom:6px; }
    .ctl { width:100%; height:50px; padding:0 14px; border:1.5px solid var(--border); border-radius:14px; font-size:1rem; font-family:'Prompt',sans-serif; color:var(--text); outline:none; }
    .ctl:focus { border-color:var(--primary); }
    .row2 { display:flex; gap:10px; }
    .row2 .group { flex:1; }
    .modes { display:flex; gap:8px; margin-bottom:16px; }
    .modes label { flex:1; border:1.5px solid var(--border); border-radius:14px; padding:10px 8px; text-align:center; font-size:.82rem; cursor:pointer; color:var(--gray); line-height:1.4; }
    .modes input { display:none; }
    .modes input:checked + span { color:var(--primary); font-weight:600; }
    .modes label:has(input:checked) { border-color:var(--primary); background:#f5f3ff; }
    .btn { width:100%; height:52px; border:none; border-radius:26px; background:var(--primary); color:#fff; font-size:1.02rem; font-weight:600; font-family:'Prompt',sans-serif; cursor:pointer; margin-top:6px; display:flex; align-items:center; justify-content:center; text-decoration:none; }
    .btn:active { transform:scale(.98); }
    .note { font-size:.75rem; color:#9ca3af; text-align:center; margin-top:18px; line-height:1.6; }
  </style>
</head>
<body>
<div class="wrap">
  <div class="bar">
    <a href="login.php" aria-label="กลับ"><i class="fas fa-arrow-left"></i></a>
    <h1>แก้ไขเบอร์โทร / ตั้งรหัสผ่านใหม่</h1>
  </div>
  <div class="body">

  <?php if ($success !== ''): ?>
    <div class="alert ok"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($success) ?></div>
    <a class="btn" href="login.php">กลับไปหน้าเข้าสู่ระบบ</a>
  <?php else: ?>
    <p class="hint">เข้าสู่ระบบไม่ได้เพราะเบอร์โทรหรือรหัสผ่านไม่ถูกต้องใช่ไหม? กรอกรหัสประจำตัว พร้อมชื่อและนามสกุลให้ตรงกับในระบบ แล้วเลือกวิธีแก้ไขด้านล่าง</p>

    <?php if ($error !== ''): ?>
      <div class="alert err"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST" action="" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf_recover']) ?>">

      <div class="group">
        <label class="lbl" for="student_code">รหัสประจำตัว</label>
        <input class="ctl" type="text" id="student_code" name="student_code" inputmode="numeric" maxlength="50" value="<?= htmlspecialchars($code_in) ?>" required>
      </div>

      <div class="row2">
        <div class="group">
          <label class="lbl" for="first_name">ชื่อ</label>
          <input class="ctl" type="text" id="first_name" name="first_name" value="<?= htmlspecialchars($first_in) ?>" required>
        </div>
        <div class="group">
          <label class="lbl" for="last_name">นามสกุล</label>
          <input class="ctl" type="text" id="last_name" name="last_name" value="<?= htmlspecialchars($last_in) ?>" required>
        </div>
      </div>

      <div class="modes">
        <label><input type="radio" name="mode" value="phone" <?= $mode_in === 'phone' ? 'checked' : '' ?>><span>ใส่เบอร์โทรที่ถูกต้อง</span></label>
        <label><input type="radio" name="mode" value="password" <?= $mode_in === 'password' ? 'checked' : '' ?>><span>ตั้งรหัสผ่านใหม่</span></label>
      </div>

      <div id="boxPhone">
        <div class="group">
          <label class="lbl" for="new_phone">เบอร์โทรศัพท์ที่ถูกต้อง (10 หลัก)</label>
          <input class="ctl" type="tel" id="new_phone" name="new_phone" inputmode="numeric" maxlength="12" placeholder="เบอร์โทร 10 หลัก" value="<?= htmlspecialchars($phone_in) ?>">
        </div>
      </div>

      <div id="boxPass" style="display:none">
        <div class="group">
          <label class="lbl" for="new_password">รหัสผ่านใหม่ (อย่างน้อย 6 ตัว)</label>
          <input class="ctl" type="password" id="new_password" name="new_password" autocomplete="new-password">
        </div>
        <div class="group">
          <label class="lbl" for="confirm_password">ยืนยันรหัสผ่านใหม่</label>
          <input class="ctl" type="password" id="confirm_password" name="confirm_password" autocomplete="new-password">
        </div>
      </div>

      <button class="btn" type="submit">บันทึก</button>
    </form>
    <p class="note">ทุกครั้งที่ใช้หน้านี้ ระบบจะบันทึกประวัติไว้เพื่อความปลอดภัย</p>
  <?php endif; ?>

  </div>
</div>

<script>
  (function () {
    var radios = document.querySelectorAll('input[name="mode"]');
    var boxPhone = document.getElementById('boxPhone');
    var boxPass = document.getElementById('boxPass');
    if (!boxPhone || !boxPass) return;
    function sync() {
      var m = document.querySelector('input[name="mode"]:checked').value;
      boxPhone.style.display = (m === 'phone') ? '' : 'none';
      boxPass.style.display = (m === 'password') ? '' : 'none';
      boxPhone.querySelectorAll('input').forEach(function (i) { i.disabled = (m !== 'phone'); i.required = (m === 'phone'); });
      boxPass.querySelectorAll('input').forEach(function (i) { i.disabled = (m !== 'password'); i.required = (m === 'password'); });
    }
    radios.forEach(function (r) { r.addEventListener('change', sync); });
    sync();
  })();
</script>
</body>
</html>
