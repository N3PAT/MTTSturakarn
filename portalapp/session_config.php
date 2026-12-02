<?php
// session_config.php
$session_lifetime = 2592000; // 30 วัน

ini_set('session.gc_maxlifetime', $session_lifetime);
ini_set('session.cookie_lifetime', $session_lifetime);
ini_set('session.cookie_httponly', 1);
ini_set('session.use_only_cookies', 1);
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_secure', 1);

// ตัวเลือกที่ 1: เก็บไฟล์ Session ในโฟลเดอร์ถาวรนอกโฟลเดอร์โค้ด (แก้เส้นทางให้ตรงกับโฮสต์ของคุณ)
$persistentSessionDir = __DIR__ . '/../persistent_sessions';
if (!is_dir($persistentSessionDir)) {
    @mkdir($persistentSessionDir, 0700, true);
}
if (is_dir($persistentSessionDir) && is_writable($persistentSessionDir)) {
    session_save_path($persistentSessionDir);
}

session_set_cookie_params([
    'lifetime' => $session_lifetime,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Lax'
]);
