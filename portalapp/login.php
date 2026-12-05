<?php
// ==========================================
// 1. ตั้งค่าเปิด-ปิดระบบ (Maintenance Mode)
// ==========================================
// เปลี่ยนเป็น true หากต้องการบังคับปิดปรับปรุงระบบทันที (ไม่ต้องผ่าน Database)
// เปลี่ยนเป็น false หากต้องการให้ระบบไปอ่านค่าจาก Database แทน
$force_maintenance = false; 

// ==========================================
// 2. ตั้งค่าความปลอดภัยและอายุของ Session
// ==========================================
$session_lifetime = 2592000; // 30 วัน
ini_set('session.gc_maxlifetime', $session_lifetime);
ini_set('session.cookie_lifetime', $session_lifetime);
ini_set('session.cookie_httponly', 1);
ini_set('session.use_only_cookies', 1);
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_secure', 1);

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

session_set_cookie_params([
    'lifetime' => $session_lifetime,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Lax'
]);

session_start();
require_once 'db.php';

// --- Security headers ---
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Strict-Transport-Security: max-age=31536000; includeSubDomains');

// --- CSRF token ---
if (empty($_SESSION['csrf_login'])) {
    $_SESSION['csrf_login'] = bin2hex(random_bytes(32));
}

// ทำเบอร์โทรให้เป็นตัวเลขล้วน (ตัดขีด/เว้นวรรค, เติม 0 นำหน้าถ้าเหลือ 9 หลัก)
function login_norm_phone(string $s): string {
    $d = preg_replace('/\D+/', '', $s);
    if (strlen($d) === 9 && $d[0] !== '0') $d = '0' . $d;
    return $d;
}

// --- จำกัดการลองรหัสผ่าน (ตารางสร้างอัตโนมัติ) ---
const LOGIN_MAX_PER_CODE = 5;    // ผิดได้กี่ครั้งต่อรหัสประจำตัว
const LOGIN_MAX_PER_IP   = 30;   // ผิดได้กี่ครั้งต่อ IP
const LOGIN_WINDOW_MIN   = 15;   // ช่วงเวลา (นาที)

function login_ip(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}
function login_ensure_table(mysqli $conn): void {
    $conn->query("CREATE TABLE IF NOT EXISTS login_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_code VARCHAR(50) NOT NULL,
        ip VARCHAR(45) NOT NULL,
        attempted_at DATETIME NOT NULL,
        INDEX idx_code_time (student_code, attempted_at),
        INDEX idx_ip_time (ip, attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function login_is_locked(mysqli $conn, string $code): bool {
    $ip = login_ip();
    $since = date('Y-m-d H:i:s', time() - LOGIN_WINDOW_MIN * 60);
    $st = $conn->prepare("SELECT
        (SELECT COUNT(*) FROM login_attempts WHERE student_code = ? AND attempted_at > ?) AS c,
        (SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > ?) AS i");
    $st->bind_param('ssss', $code, $since, $ip, $since);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return (int)$r['c'] >= LOGIN_MAX_PER_CODE || (int)$r['i'] >= LOGIN_MAX_PER_IP;
}
function login_record_fail(mysqli $conn, string $code): void {
    $ip = login_ip();
    $now = date('Y-m-d H:i:s');
    $st = $conn->prepare("INSERT INTO login_attempts (student_code, ip, attempted_at) VALUES (?, ?, ?)");
    $st->bind_param('sss', $code, $ip, $now);
    $st->execute();
    $st->close();
    if (mt_rand(1, 50) === 1) { // ล้างข้อมูลเก่าเป็นครั้งคราว
        $conn->query("DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)");
    }
}
function login_clear(mysqli $conn, string $code): void {
    $st = $conn->prepare("DELETE FROM login_attempts WHERE student_code = ?");
    $st->bind_param('s', $code);
    $st->execute();
    $st->close();
}

// --- บันทึกประวัติ login ที่ผิดพลาด (ตารางสร้างอัตโนมัติ) ---
function login_log(mysqli $conn, string $code, string $event, string $detail = ''): void {
    try {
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
        $ip  = login_ip();
        $ua  = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $now = date('Y-m-d H:i:s');
        $st  = $conn->prepare("INSERT INTO login_fail_log (student_code, event, detail, ip, user_agent, created_at) VALUES (?, ?, ?, ?, ?, ?)");
        $st->bind_param('ssssss', $code, $event, $detail, $ip, $ua, $now);
        $st->execute();
        $st->close();
    } catch (Throwable $e) {
        error_log('login_log: ' . $e->getMessage());
    }
}

// ==========================================
// 3. ดึงค่าการตั้งค่าจากฐานข้อมูล
// ==========================================
$settings = [
    'maintenance_mode'     => 'off',
    'duty_system_status'   => 'open',
    'vote_system_status'   => 'open',
    'reqdoc_system_status' => 'open'
];

try {
    if (isset($conn) && ($conn instanceof mysqli)) {
        $conn->set_charset("utf8mb4");
        $result = $conn->query("SELECT setting_name, setting_value FROM system_settings WHERE setting_name IN ('maintenance_mode','duty_system_status','vote_system_status','reqdoc_system_status')");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                // ตัดช่องว่างและ แปลงเป็นตัวพิมพ์เล็กทั้งหมด
                $settings[$row['setting_name']] = strtolower(trim($row['setting_value']));
            }
        }
    }
} catch (Throwable $e) {
    error_log('Fetch Settings Error: ' . $e->getMessage());
}

// ดึงค่า maintenance_mode มาเช็ก
$m_mode = $settings['maintenance_mode'];

// เช็กสถานะการเปิด/ปิดปรับปรุงระบบ (ใช้ค่า Manual หรือ Database)
// *แก้ไขใหม่*: ถ้าระบุว่า 'on', '1', 'true' (เปิดโหมดซ่อมบำรุง) หรือ 'close', 'closed' (ปิดระบบหลัก) ถึงจะเข้าโหมด Maintenance
$is_maintenance = $force_maintenance 
    || in_array($m_mode, ['on', '1', 'true', 'close', 'closed']);
// หมายเหตุ: ตัด $d_status (duty_system_status) ออกจากหน้า Login เพราะควรไปเช็กปิดเฉพาะในหน้าระบบเวรเท่านั้น

// ==========================================
// 4. API สำหรับเช็กสถานะแบบ Real-time (AJAX)
// ==========================================
if (isset($_GET['check_status'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache, must-revalidate');
    echo json_encode([
        'is_maintenance' => $is_maintenance
    ]);
    exit();
}

// เช็กว่าผู้ใช้เข้าสู่ระบบอยู่แล้วหรือไม่
if (isset($_SESSION['student_code'])) {
    header("Location: main.php");
    exit();
}

// ==========================================
// 5. ประมวลผลการ Login
// ==========================================
$error = '';
$show_recover = false;
$student_code_input = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_maintenance) {
    $student_code_input = substr(trim($_POST['student_code'] ?? ''), 0, 50);
    $password = trim($_POST['password'] ?? ''); 

    if (!hash_equals($_SESSION['csrf_login'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'เซสชันหมดอายุ กรุณารีเฟรชหน้าแล้วลองใหม่';
    } elseif (!empty($student_code_input) && !empty($password)) {
        try {
            if (!isset($conn) || !($conn instanceof mysqli)) {
                throw new Exception("Database connection error");
            }

            login_ensure_table($conn);
            if (login_is_locked($conn, $student_code_input)) {
                throw new RuntimeException('LOCKED');
            }

            $stmt = $conn->prepare("SELECT student_code, password, phone, prefix, first_name, last_name, image, platoon, company, battalion, section, status FROM students WHERE student_code = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("s", $student_code_input);
                $stmt->execute();
                $result = $stmt->get_result();
                $student = $result->fetch_assoc();
                $stmt->close();

                if ($student && strtolower(trim((string)($student['status'] ?? ''))) === 'resigned') {
                    // บัญชีสถานะลาออก ห้ามเข้าสู่ระบบ
                    login_log($conn, $student_code_input, 'resigned_blocked', 'บัญชีสถานะลาออกพยายามเข้าสู่ระบบ');
                    $error = 'บัญชีนี้เข้าสู่ระบบไม่ได้ (สถานะลาออก) หากคิดว่าผิดพลาดให้ติดต่อเจ้าหน้าที่';
                } elseif ($student) {
                    $db_password = trim($student['password'] ?? '');
                    $db_phone = login_norm_phone((string)($student['phone'] ?? ''));
                    $in_phone = login_norm_phone($password);
                    $is_password_correct = false;

                    if ($db_password !== '' && password_verify($password, $db_password)) {
                        $is_password_correct = true;
                    } elseif ($db_phone !== '' && hash_equals($db_phone, $in_phone)) {
                        // เข้าด้วยเบอร์โทรศัพท์สำหรับผู้ที่ยังไม่ตั้งรหัสผ่านใหม่
                        $is_password_correct = true;
                    }

                    if ($is_password_correct) {
                        login_clear($conn, $student_code_input);
                        session_regenerate_id(true);
                        $_SESSION['csrf_login'] = bin2hex(random_bytes(32));

                        $_SESSION['student_code'] = $student['student_code'];
                        $_SESSION['student_name'] = trim(($student['prefix'] ?? '') . ($student['first_name'] ?? '') . ' ' . ($student['last_name'] ?? ''));
                        $_SESSION['role'] = 'นักเรียน';
                        $_SESSION['image'] = $student['image'] ?? 'default_student.png';
                        $_SESSION['platoon'] = $student['platoon'] ?? '-';
                        $_SESSION['company'] = $student['company'] ?? '-';
                        $_SESSION['battalion'] = $student['battalion'] ?? '-';
                        $_SESSION['section'] = $student['section'] ?? '-';

                        header("Location: main.php");
                        exit();
                    } else {
                        login_record_fail($conn, $student_code_input);
                        // รหัสประจำตัวถูก แต่เบอร์โทร/รหัสผ่านไม่ถูก -> บันทึก log และเสนอให้แก้ไข
                        login_log($conn, $student_code_input, 'wrong_password', 'กรอกยาว ' . strlen($password) . ' ตัว');
                        $show_recover = true;
                        $error = 'รหัสประจำตัวถูกต้อง แต่เบอร์โทรหรือรหัสผ่านไม่ถูกต้อง';
                    }
                } else {
                    password_verify($password, '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi'); // กัน timing
                    login_record_fail($conn, $student_code_input);
                    $error = 'ไม่พบรหัสประจำตัวนี้ในระบบ กรุณาตรวจสอบรหัสประจำตัวอีกครั้ง';
                }
            }
        } catch (Throwable $e) {
            if ($e->getMessage() === 'LOCKED') {
                $error = 'ลองเข้าสู่ระบบผิดหลายครั้ง กรุณารอ ' . LOGIN_WINDOW_MIN . ' นาทีแล้วลองใหม่';
            } else {
                error_log('Login Error: ' . $e->getMessage());
                $error = 'เกิดข้อผิดพลาดของระบบ กรุณาลองใหม่อีกครั้ง';
            }
        }
    } else {
        $error = 'กรุณากรอกรหัสประจำตัวและรหัสผ่านให้ครบถ้วน';
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover" />
  <title><?= $is_maintenance ? 'ปิดปรับปรุงระบบ - MTTS' : 'เข้าสู่ระบบนักเรียน - MTTS' ?></title>
  
  <!-- PWA Meta Tags -->
  <link rel="manifest" href="manifest.json" />
  <meta name="theme-color" content="<?= $is_maintenance ? '#d97706' : '#503896' ?>" />
  <link rel="apple-touch-icon" href="icon-192x192.png" />
  <meta name="apple-mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />
  <meta name="apple-mobile-web-app-title" content="MTTS App" />

  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet"/>
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet"/>
  
  <style>
    <?php if ($is_maintenance): ?>
    /* --- CSS สำหรับหน้าปิดปรับปรุงระบบ (โทนสีเหลือง-ส้ม) --- */
    :root {
      --primary-color: #d97706;
      --primary-light: #fef3c7;
      --accent-yellow: #f59e0b;
      --text-dark: #78350f;
      --text-gray: #b45309;
      --bg-color: #fefce8;
    }
    * { box-sizing: border-box; -webkit-tap-highlight-color: transparent; }
    body { font-family: 'Prompt', sans-serif; background-color: #fef9c3; margin: 0; padding: 0; display: flex; justify-content: center; min-height: 100vh; user-select: none; }
    .mobile-container { width: 100%; max-width: 430px; background-color: var(--bg-color); position: relative; overflow: hidden; box-shadow: 0 0 20px rgba(217, 119, 6, 0.15); display: flex; flex-direction: column; }
    .top-background { height: 18vh; min-height: 180px; background: linear-gradient(135deg, #f59e0b, #d97706); position: relative; z-index: 1; display: flex; justify-content: center; align-items: center; }
    .top-background::after { content: ''; position: absolute; top: 0; left: 0; right: 0; bottom: 0; background: url('https://taothetutor.wordpress.com/wp-content/uploads/2026/08/wp-1788171118011623217780448241186.jpg') center top / cover no-repeat; opacity: 0.2; }
    .login-panel { flex-grow: 1; background-color: #ffffff; border-radius: 35px 35px 0 0; position: relative; z-index: 2; margin-top: -35px; padding: 30px 25px 20px; display: flex; flex-direction: column; align-items: center; animation: slideUp 0.6s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
    @keyframes slideUp { 0% { transform: translateY(40px); opacity: 0; } 100% { transform: translateY(0); opacity: 1; } }
    .icon-wrapper { position: relative; margin: 10px 0 20px; }
    .animated-icon { width: 95px; height: 95px; background: linear-gradient(135deg, #fef3c7, #fde68a); color: var(--primary-color); border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 2.8rem; box-shadow: 0 10px 25px rgba(245, 158, 11, 0.25); animation: floatBounce 3s ease-in-out infinite; border: 4px solid #ffffff; }
    @keyframes floatBounce { 0%, 100% { transform: translateY(0px) rotate(0deg); } 50% { transform: translateY(-12px) rotate(8deg); } }
    .icon-badge { position: absolute; bottom: -2px; right: -2px; background: var(--accent-yellow); color: white; width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 0.9rem; border: 3px solid white; animation: pulseGlow 2s infinite; }
    @keyframes pulseGlow { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.15); } }
    .title { font-size: 1.4rem; font-weight: 700; color: var(--text-dark); margin: 5px 0; text-align: center; }
    .subtitle { font-size: 0.9rem; color: var(--text-gray); margin: 0 0 20px 0; text-align: center; line-height: 1.5; }
    .maintenance-card { width: 100%; background: #fefce8; border: 1.5px dashed #fde047; border-radius: 18px; padding: 16px; margin-bottom: 20px; display: flex; flex-direction: column; gap: 10px; }
    .info-item { display: flex; align-items: center; gap: 12px; font-size: 0.88rem; color: var(--text-dark); }
    .info-item i { color: var(--primary-color); font-size: 1.1rem; width: 20px; text-align: center; }
    .btn-reload { width: 100%; height: 52px; background: linear-gradient(135deg, #f59e0b, #d97706); color: #ffffff; border: none; border-radius: 26px; font-size: 1rem; font-weight: 600; font-family: 'Prompt', sans-serif; cursor: pointer; transition: all 0.3s ease; box-shadow: 0 4px 15px rgba(217, 119, 6, 0.3); display: flex; align-items: center; justify-content: center; gap: 8px; text-decoration: none; }
    .btn-reload:active { transform: scale(0.97); }
    .footer { text-align: center; margin-top: auto; padding-top: 20px; font-size: 0.75rem; color: #a16207; line-height: 1.6; }
    .version { font-size: 0.7rem; color: #ca8a04; }

    <?php else: ?>
    /* --- CSS สำหรับหน้า Login ปกติ (โทนสีม่วง) --- */
    :root {
      --primary-color: #503896;
      --text-dark: #1f2937;
      --text-gray: #6b7280;
      --border-color: #e5e7eb;
      --btn-inactive-bg: #e5e7eb;
      --btn-inactive-text: #9ca3af;
      --bg-color: #f3f4f6;
    }
    * { box-sizing: border-box; -webkit-tap-highlight-color: transparent; }
    body { font-family: 'Prompt', sans-serif; background-color: var(--bg-color); margin: 0; padding: 0; display: flex; justify-content: center; min-height: 100vh; user-select: none; }
    .mobile-container { width: 100%; max-width: 430px; background-color: #ffffff; position: relative; overflow: hidden; box-shadow: 0 0 20px rgba(0,0,0,0.05); display: flex; flex-direction: column; }
    .top-background { height: 16vh; min-height: 170px; background: url('https://taothetutor.wordpress.com/wp-content/uploads/2026/08/wp-1788171118011623217780448241186.jpg') center top / cover no-repeat; position: relative; z-index: 1; }
    .top-background::after { content: ''; position: absolute; top: 0; left: 0; right: 0; bottom: 0; background: linear-gradient(to bottom, rgba(0,0,0,0.1), rgba(0,0,0,0.4)); }
    .login-panel { flex-grow: 1; background-color: #ffffff; border-radius: 35px 35px 0 0; position: relative; z-index: 2; margin-top: -40px; padding: 30px 25px 20px; display: flex; flex-direction: column; align-items: center; animation: slideUp 0.6s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
    @keyframes slideUp { 0% { transform: translateY(50px); opacity: 0; } 100% { transform: translateY(0); opacity: 1; } }
    .school-logo { width: 100px; height: 100px; object-fit: contain; margin-bottom: 15px; background-image: url('https://upload.wikimedia.org/wikipedia/commons/2/2c/MTTS_Logo.jpg'); background-size: contain; background-position: center; background-repeat: no-repeat; }
    .title { font-size: 1.5rem; font-weight: 700; color: var(--primary-color); margin: 0 0 5px 0; letter-spacing: -0.5px; }
    .subtitle { font-size: 0.95rem; color: var(--text-gray); margin: 0 0 35px 0; }
    .login-form { width: 100%; margin-bottom: auto; }
    .form-group { margin-bottom: 20px; }
    .form-label { display: block; font-size: 0.9rem; font-weight: 500; color: var(--text-dark); margin-bottom: 8px; }
    .input-wrapper { position: relative; }
    .form-control { width: 100%; height: 52px; padding: 0 16px; border: 1.5px solid var(--border-color); border-radius: 14px; font-size: 1rem; color: var(--text-dark); font-family: 'Prompt', sans-serif; outline: none; transition: border-color 0.2s ease; }
    .form-control::placeholder { color: #9ca3af; font-weight: 400; }
    .form-control:focus { border-color: var(--primary-color); }
    .toggle-password { position: absolute; right: 15px; top: 50%; transform: translateY(-50%); color: #6b7280; font-size: 1.2rem; background: none; border: none; padding: 0; cursor: pointer; }
    .btn-submit { width: 100%; height: 54px; background-color: var(--btn-inactive-bg); color: var(--btn-inactive-text); border: none; border-radius: 27px; font-size: 1.05rem; font-weight: 600; font-family: 'Prompt', sans-serif; margin-top: 15px; cursor: pointer; transition: all 0.3s ease; }
    .btn-submit.active { background-color: var(--primary-color); color: #ffffff; box-shadow: 0 4px 15px rgba(80, 56, 150, 0.3); }
    .btn-submit.active:active { transform: scale(0.98); }
    .alert-error { background-color: #fef2f2; border: 1px solid #fecaca; color: #ef4444; padding: 12px; border-radius: 12px; font-size: 0.85rem; margin-bottom: 20px; text-align: center; }
    .btn-recover { display: block; margin-top: 10px; padding: 10px 12px; background: #503896; color: #fff !important; border-radius: 20px; text-decoration: none; font-weight: 600; font-size: 0.85rem; }
    .recover-link { display: block; text-align: center; margin-top: 16px; font-size: 0.85rem; color: var(--primary-color); text-decoration: none; }
    .footer { text-align: center; margin-top: 40px; font-size: 0.75rem; color: var(--text-gray); line-height: 1.6; }
    .version { margin-top: 15px; font-size: 0.7rem; color: #9ca3af; }

    /* PWA Install Banner */
    .pwa-banner { position: fixed; bottom: -100px; left: 50%; transform: translateX(-50%); width: 90%; max-width: 400px; background-color: #ffffff; box-shadow: 0 -4px 20px rgba(0,0,0,0.15); border-radius: 16px; padding: 16px; display: flex; align-items: center; justify-content: space-between; transition: bottom 0.5s cubic-bezier(0.16, 1, 0.3, 1); z-index: 1000; }
    .pwa-banner.show { bottom: 20px; }
    .pwa-content { display: flex; align-items: center; gap: 12px; }
    .pwa-icon { width: 48px; height: 48px; border-radius: 12px; object-fit: cover; }
    .pwa-text { display: flex; flex-direction: column; }
    .pwa-title { font-weight: 600; font-size: 0.95rem; color: var(--text-dark); margin: 0; }
    .pwa-subtitle { font-size: 0.8rem; color: var(--text-gray); margin: 0; }
    .pwa-actions { display: flex; gap: 8px; }
    .btn-pwa-install { background-color: var(--primary-color); color: white; border: none; padding: 8px 16px; border-radius: 20px; font-family: 'Prompt', sans-serif; font-weight: 600; font-size: 0.85rem; cursor: pointer; }
    .btn-pwa-close { background: none; border: none; color: var(--text-gray); font-size: 1.2rem; cursor: pointer; padding: 4px; }
    <?php endif; ?>
  </style>
</head>
<body>

  <div class="mobile-container">
    <div class="top-background"></div>

    <?php if ($is_maintenance): ?>
      <!-- ==================== UI ปิดปรับปรุงระบบ ==================== -->
      <div class="login-panel">
        <div class="icon-wrapper">
          <div class="animated-icon">
            <i class="fas fa-tools"></i>
          </div>
          <div class="icon-badge">
            <i class="fas fa-sync-alt fa-spin"></i>
          </div>
        </div>

        <h1 class="title">ปิดปรับปรุงระบบชั่วคราว</h1>
        <p class="subtitle">ระบบกำลังอยู่ในระหว่างการพัฒนาและปรับปรุงประสิทธิภาพ เพื่อการใช้งานที่ดีขึ้น</p>

        <div class="maintenance-card">
          <div class="info-item">
            <i class="fas fa-exclamation-circle"></i>
            <span>ระงับการเข้าสู่ระบบชั่วคราว</span>
          </div>
          <div class="info-item">
            <i class="fas fa-clock"></i>
            <span>คาดว่าจะเปิดให้บริการเร็วๆ นี้</span>
          </div>
          <div class="info-item">
            <i class="fas fa-shield-alt"></i>
            <span>ข้อมูลทั้งหมดของคุณยังคงปลอดภัย</span>
          </div>
        </div>

        <a href="" class="btn-reload" onclick="location.reload(); return false;">
          <i class="fas fa-redo-alt"></i> ลองใหม่อีกครั้ง
        </a>

        <div class="footer">
          <div class="version">
            &copy; 2026 กระทิงมึน Production<br>
            ระบบนักเรียน MTTS (Maintenance Mode)
          </div>
        </div>
      </div>

    <?php else: ?>
      <!-- ==================== UI เข้าสู่ระบบปกติ ==================== -->
      <div class="login-panel">
        <div class="school-logo"></div>
        <h1 class="title" id="pageTitle">ระบบนักเรียน รุ่น 67</h1>

        <form method="POST" action="" class="login-form" autocomplete="off">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf_login']) ?>">
          <?php if (!empty($error)): ?>
            <div class="alert-error">
              <i class="fas fa-exclamation-circle me-1"></i> <?= htmlspecialchars($error) ?>
              <?php if ($show_recover): ?>
                <a class="btn-recover" href="recover.php?code=<?= urlencode($student_code_input) ?>">แก้ไขเบอร์โทร / ตั้งรหัสผ่านใหม่</a>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <div class="form-group">
            <label class="form-label" for="student_code">รหัสประจำตัว</label>
            <div class="input-wrapper">
              <input type="text" class="form-control" id="student_code" name="student_code" placeholder="รหัสประจำตัว" value="<?= htmlspecialchars($student_code_input) ?>" inputmode="numeric" autocomplete="username" maxlength="50" required>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label" for="password">เบอร์โทรศัพท์</label>
            <div class="input-wrapper">
              <input type="password" class="form-control" id="password" name="password" placeholder="เบอร์โทร 10 หลัก" autocomplete="current-password" required>
              <button type="button" class="toggle-password" id="togglePasswordBtn">
                <i class="fas fa-eye" id="toggleIcon"></i>
              </button>
            </div>
          </div>
          <button type="submit" class="btn-submit" id="submitBtn">เข้าสู่ระบบ</button>
          <a class="recover-link" href="recover.php">เข้าสู่ระบบไม่ได้? แก้ไขเบอร์โทร / ตั้งรหัสผ่านใหม่</a>
        </form>

        <div class="footer">
          <div class="version">
            &copy; 2026 กระทิงมึน Production<br>
            เวอร์ชัน 1.2.0
          </div>
        </div>
      </div>

      <!-- PWA Install Banner -->
      <div class="pwa-banner" id="pwaBanner">
        <div class="pwa-content">
          <img src="icon-192x192.png" alt="App Icon" class="pwa-icon" onerror="this.src='https://upload.wikimedia.org/wikipedia/commons/2/2c/MTTS_Logo.jpg'">
          <div class="pwa-text">
            <p class="pwa-title">ติดตั้ง MTTS App</p>
            <p class="pwa-subtitle">เพื่อการใช้งานที่รวดเร็วยิ่งขึ้น</p>
          </div>
        </div>
        <div class="pwa-actions">
          <button class="btn-pwa-install" id="btnInstallPwa">ติดตั้ง</button>
          <button class="btn-pwa-close" id="btnClosePwa"><i class="fas fa-times"></i></button>
        </div>
      </div>

      <script>
        const togglePasswordBtn = document.getElementById('togglePasswordBtn');
        const passwordInput = document.getElementById('password');
        const toggleIcon = document.getElementById('toggleIcon');

        if (togglePasswordBtn && passwordInput && toggleIcon) {
          togglePasswordBtn.addEventListener('click', function () {
            const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
            passwordInput.setAttribute('type', type);
            if (type === 'text') {
              toggleIcon.classList.replace('fa-eye', 'fa-eye-slash');
            } else {
              toggleIcon.classList.replace('fa-eye-slash', 'fa-eye');
            }
          });
        }

        const studentCodeInput = document.getElementById('student_code');
        const submitBtn = document.getElementById('submitBtn');

        function checkInputs() {
          if (!studentCodeInput || !passwordInput || !submitBtn) return;
          if (studentCodeInput.value.trim() !== '' && passwordInput.value.trim() !== '') {
            submitBtn.classList.add('active');
            submitBtn.disabled = false;
          } else {
            submitBtn.classList.remove('active');
            submitBtn.disabled = true;
          }
        }

        if (studentCodeInput && passwordInput) {
          studentCodeInput.addEventListener('input', checkInputs);
          passwordInput.addEventListener('input', checkInputs);
          window.addEventListener('DOMContentLoaded', checkInputs);
        }

        let deferredPrompt;
        const pwaBanner = document.getElementById('pwaBanner');
        const btnInstallPwa = document.getElementById('btnInstallPwa');
        const btnClosePwa = document.getElementById('btnClosePwa');
        const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone;
        const hasInstalledBefore = localStorage.getItem('pwaInstalled') === 'true';

        window.addEventListener('beforeinstallprompt', (e) => {
          e.preventDefault();
          deferredPrompt = e;
          if (pwaBanner && !isStandalone && !hasInstalledBefore && !sessionStorage.getItem('pwaBannerDismissed')) {
            setTimeout(() => pwaBanner.classList.add('show'), 1500); 
          }
        });

        if (btnInstallPwa) {
          btnInstallPwa.addEventListener('click', async () => {
            if (deferredPrompt) {
              pwaBanner.classList.remove('show');
              deferredPrompt.prompt();
              const { outcome } = await deferredPrompt.userChoice;
              if (outcome === 'accepted') {
                localStorage.setItem('pwaInstalled', 'true');
              }
              deferredPrompt = null;
            }
          });
        }

        if (btnClosePwa) {
          btnClosePwa.addEventListener('click', () => {
            pwaBanner.classList.remove('show');
            sessionStorage.setItem('pwaBannerDismissed', 'true');
          });
        }
      </script>
    <?php endif; ?>

  </div>

  <!-- Script เช็กสถานะ Real-time วางไว้นอกเงื่อนไขเพื่อให้รันได้ทั้ง 2 หน้า -->
  <script>
    // สถานะปัจจุบันที่หน้าเว็บกำลังแสดงอยู่ (true = หน้าปิดปรับปรุง, false = หน้าปกติ)
    const currentIsMaintenance = <?= $is_maintenance ? 'true' : 'false' ?>;

    function checkSystemStatusRealtime() {
      if (document.hidden) return;
      // เรียกเช็กสถานะที่ไฟล์เดิม (ส่ง check_status=1 เพื่อให้ PHP คืนค่าเป็น JSON กลับมา)
      fetch('?check_status=1&_t=' + Date.now(), { cache: 'no-store' })
        .then(response => response.json())
        .then(data => {
          // หากค่าการตั้งค่าใน Database ต่างกับหน้าที่แสดงผลอยู่ตอนนี้
          if (data.is_maintenance !== currentIsMaintenance) {
            window.location.reload(); // รีเฟรชหน้าเพื่อสลับโหมดทันที
          }
        })
        .catch(error => console.error('Error checking system status:', error));
    }
    
    // เช็กสถานะทุกๆ 30 วินาที
    setInterval(checkSystemStatusRealtime, 30000);
  </script>
    <script>
  // สร้างข้อความตัวใหญ่แบบ ASCII Art
  const stopArt = `
   ███████╗████████╗ ██████╗ ██████╗ ██╗
   ██╔════╝╚══██╔══╝██╔═══██╗██╔══██╗██║
   ███████╗   ██║   ██║   ██║██████╔╝██║
   ╚════██║   ██║   ██║   ██║██╔═══╝ ╚═╝
   ███████║   ██║   ╚██████╔╝██║     ██╗
   ╚══════╝   ╚═╝    ╚═════╝ ╚═╝     ╚═╝
  `;

  // พิมพ์ ASCII Art พร้อมกำหนดสีแดง
  console.log("%c" + stopArt, "color: red; font-weight: bold; font-family: monospace;");

  // พิมพ์คำเตือนเพิ่มเติม
  console.log(
    "%cคำเตือนด้านความปลอดภัย!", 
    "color: red; font-family: sans-serif; font-size: 30px; font-weight: bold;"
  );
  console.log(
    "%cนี่คือพื้นที่สำหรับนักพัฒนาซอฟต์แวร์ หากมีคนบอกให้คุณคัดลอกและวางโค้ดที่นี่เพื่อเปิดใช้งานฟีเจอร์พิเศษ หรือ 'แฮ็ก' ระบบ นั่นคือการหลอกลวง (Scam) และอาจทำให้พวกเขาเข้าถึงบัญชีหรือขโมยข้อมูลของคุณได้", 
    "font-size: 16px; font-family: sans-serif; color: #333; line-height: 1.5;"
  );
</script>
</body>
</html>
