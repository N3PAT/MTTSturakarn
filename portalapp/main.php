<?php
/**
 * main.php — หน้าหลัก MTTS
 *
 * โครงสร้างไฟล์
 *   1. Bootstrap   : session, header, auth
 *   2. Config      : ค่าคงที่
 *   3. Helpers     : ฟังก์ชันช่วย (DB / แปลงค่า / escape)
 *   4. Data layer  : ฟังก์ชันดึงข้อมูลจากฐานข้อมูล
 *   5. View model  : เตรียมข้อมูลที่หน้าเว็บต้องใช้ (แจ้งเตือน, เมนู, ข่าว)
 *   6. View        : HTML + CSS + JS
 */

/* ========== 1. Bootstrap ========== */
@session_cache_limiter(''); // กัน PHP ใส่ no-store/Expires/Pragma ทับ Cache-Control ที่เราตั้งเอง
session_start();
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

// หน้านี้เป็นข้อมูลเฉพาะบุคคล: เก็บใน cache ของเบราว์เซอร์ได้ (private) แต่ต้องถามเซิร์ฟเวอร์ก่อนใช้ทุกครั้ง
// ถ้าเนื้อหาไม่เปลี่ยนจะได้ 304 (ไม่ส่ง HTML ซ้ำ) — ดูตอนท้ายไฟล์
header('Cache-Control: private, no-cache, must-revalidate');
header('Vary: Cookie');
header_remove('Pragma');
header_remove('Expires');
require_once 'birthday_popup.php';
require_once 'db.php';
require_once 'push_config.php';   // คีย์ VAPID ชุดเดียวกับที่เซิร์ฟเวอร์ใช้เซ็นตอนส่ง push
@include_once 'vote_lib.php'; // vote_window()

/* ---------- โหมดปิดปรับปรุงระบบ (ใช้ logic เดียวกับ login.php) ---------- */
// true = บังคับปิดปรับปรุงทันที / false = อ่านค่าจากตาราง system_settings
$force_maintenance = false;

$m_mode = 'off';
try {
    if (isset($conn) && ($conn instanceof mysqli)) {
        $conn->set_charset('utf8mb4');
        $res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_name = 'maintenance_mode' LIMIT 1");
        if ($res && ($r = $res->fetch_assoc())) {
            $m_mode = strtolower(trim((string)$r['setting_value']));
        }
    }
} catch (Throwable $ex) {
    error_log('main.php settings: ' . $ex->getMessage());
}
$is_maintenance = $force_maintenance || in_array($m_mode, ['on', '1', 'true', 'close', 'closed'], true);

// API เช็กสถานะแบบ real-time (AJAX)
if (isset($_GET['check_status'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['is_maintenance' => $is_maintenance]);
    exit();
}

function redirect(string $url): void
{
    header("Location: $url");
    exit();
}

if (empty($_SESSION['student_code'])) {
    redirect('login.php');
}

// แสดง loader เฉพาะครั้งแรกของ session
$show_loading = !isset($_SESSION['has_seen_loading']);
$_SESSION['has_seen_loading'] = true;

/* ========== 2. Config ========== */
const APP_LOGO_URL       = 'https://upload.wikimedia.org/wikipedia/commons/2/2c/MTTS_Logo.jpg';
const DEFAULT_AVATAR_URL = 'https://taothetutor.wordpress.com/wp-content/uploads/2026/10/300-400-px.png';
const VAPID_PUBLIC_KEY   = 'BDcVYH88lfTwHxM-yyzWmQzIc6_orJpWxXr156VsSppe-srH4z1gYGz0W6z9I67JHkBkcnnbrwqoLuBZLAzC7HA';
const PROFILE_IMG_DIR    = 'uploads/profiles/';
const NEWS_IMG_DIR       = 'uploads/news/';
const NEWS_LIMIT         = 10;
const DISCIPLINE_RED_AT  = 3; // จำนวนบัตรที่ถือเป็นสถานะแดง

/* ========== 3. Helpers ========== */
function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function is_url(string $value): bool
{
    return (bool)preg_match('/^https?:\/\//i', $value);
}

/** รัน prepared statement แล้วคืนทุกแถว (คืน [] ถ้า prepare ไม่สำเร็จ) */
function db_all(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        return [];
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function db_one(mysqli $db, string $sql, string $types = '', array $params = []): ?array
{
    return db_all($db, $sql, $types, $params)[0] ?? null;
}

/**
 * ต่อ ?v=<เวลาแก้ไขไฟล์> ท้ายไฟล์ในเครื่อง
 * ไฟล์ไม่เปลี่ยน -> URL เดิม -> เบราว์เซอร์ใช้ cache ได้ / ไฟล์เปลี่ยน -> URL ใหม่ -> โหลดใหม่ทันที
 * (เดิมใช้ time() ทำให้ URL เปลี่ยนทุกครั้งที่เปิดหน้า รูปเลยถูกโหลดใหม่ทุกครั้ง)
 */
function asset_url(string $path): string
{
    if ($path === '' || is_url($path)) return $path;
    $file  = __DIR__ . '/' . $path;
    $mtime = is_file($file) ? @filemtime($file) : false;
    return $mtime ? $path . '?v=' . $mtime : $path;
}

function resolve_profile_image(?string $image): string
{
    if (empty($image)) return DEFAULT_AVATAR_URL;
    return is_url($image) ? $image : asset_url(PROFILE_IMG_DIR . $image);
}

function resolve_news_attachment(?string $path): string
{
    $path = (string)$path;
    if ($path !== '' && !is_url($path) && strpos($path, 'uploads/') !== 0) {
        return NEWS_IMG_DIR . $path;
    }
    return $path;
}

function build_student_name(array $s): string
{
    return trim(($s['prefix'] ?? '') . ($s['first_name'] ?? '') . ' ' . ($s['last_name'] ?? ''));
}

function build_student_unit(array $s): string
{
    $parts = [];
    if (!empty($s['battalion'])) $parts[] = 'พัน นร.' . $s['battalion'];
    if (!empty($s['company']))   $parts[] = 'ร้อย.' . $s['company'];
    if (!empty($s['platoon']))   $parts[] = 'หมวด ' . $s['platoon'];
    if (!empty($s['section']))   $parts[] = 'วิชาชีพช่าง ' . $s['section'];
    return $parts ? implode(' ', $parts) : 'ไม่มีข้อมูล';
}

/* ========== 4. Data layer ========== */
function fetch_student(mysqli $db, string $code): ?array
{
    return db_one($db,
        "SELECT student_code, prefix, first_name, last_name, platoon, company, battalion, section, image
         FROM students WHERE student_code = ? LIMIT 1", 's', [$code]);
}

/** เวรที่จะถึงในอีก 1 วัน และ 3 วัน */
function fetch_upcoming_duties(mysqli $db, string $code): array
{
    return db_all($db,
        "SELECT duty_name, duty_date, DATEDIFF(duty_date, CURDATE()) AS days_left
         FROM student_duties
         WHERE student_code = ? AND DATEDIFF(duty_date, CURDATE()) IN (1, 3)
         ORDER BY duty_date ASC", 's', [$code]);
}

/**
 * โหวตประสงค์กลับบ้านแล้วหรือยัง
 * fill.php บันทึก vote_date = วันกำหนดกลับ (target_date จาก vote_window() ใน vote_lib.php)
 * ซึ่งมักเป็นวันศุกร์ "สัปดาห์หน้า" ของวันเสาร์-อาทิตย์ จึงต้องเทียบกับ target_date โดยตรง
 * ไม่ใช่เทียบกับสัปดาห์ปัจจุบัน
 */
function has_voted_this_week(mysqli $db, string $code): bool
{
    $target = null;
    try {
        if (function_exists('vote_window')) {
            $w = vote_window($db);
            $target = $w['target_date'] ?? null;
        }
    } catch (Throwable $e) {
        error_log('main.php vote_window: ' . $e->getMessage());
    }

    if ($target) {
        $row = db_one($db,
            "SELECT COUNT(*) AS vote_count FROM weekly_votes
             WHERE student_code = ? AND vote_date = ?", 'ss', [trim($code), $target]);
    } else { // สำรอง ถ้าใช้ vote_window ไม่ได้
        $row = db_one($db,
            "SELECT COUNT(*) AS vote_count FROM weekly_votes
             WHERE TRIM(student_code) = TRIM(?)
               AND (YEARWEEK(created_at, 1) = YEARWEEK(CURDATE(), 1) OR vote_date >= CURDATE())", 's', [$code]);
    }
    return $row ? ((int)$row['vote_count'] > 0) : true;
}

/** บัตรวินัยวันนี้ (คืน null ถ้าไม่มีข้อมูล) พร้อมคีย์ 'count' = จำนวนบัตรรวม */
function fetch_today_discipline(mysqli $db, string $code): ?array
{
    $row = db_one($db,
        "SELECT card_bed, card_shoe, card_cabinet, total_cards, status_color
         FROM discipline_cards
         WHERE TRIM(student_code) = TRIM(?) AND DATE(check_date) = ?
         ORDER BY id DESC LIMIT 1", 'ss', [$code, date('Y-m-d')]);
    if (!$row) return null;

    $sum = (int)($row['card_bed'] ?? 0) + (int)($row['card_shoe'] ?? 0) + (int)($row['card_cabinet'] ?? 0);
    $row['count'] = max((int)($row['total_cards'] ?? 0), $sum);
    return $row;
}

function fetch_total_discipline_cards(mysqli $db, string $code): int
{
    $row = db_one($db,
        "SELECT COALESCE(SUM(total_cards), 0) AS all_cards
         FROM discipline_cards WHERE TRIM(student_code) = TRIM(?)", 's', [$code]);
    return (int)($row['all_cards'] ?? 0);
}

function fetch_announcements(mysqli $db, int $limit): array
{
    return db_all($db,
        "SELECT id, title, content, attachment, created_at
         FROM announcements ORDER BY created_at DESC, id DESC LIMIT " . (int)$limit);
}

/* ========== 5. View model ========== */
function build_alerts(?array $disc, bool $hasVoted, array $duties): array
{
    $alerts = [];

    // 5.1 บัตรวินัย
    if ($disc && $disc['count'] > 0) {
        $total = $disc['count'];
        $items = [];
        if (!empty($disc['card_bed']))     $items[] = 'เตียง';
        if (!empty($disc['card_cabinet'])) $items[] = 'ตู้';
        if (!empty($disc['card_shoe']))    $items[] = 'รองเท้า';
        $itemsText = $items ? implode(', ', $items) : 'บัตรวินัย';
        $isRed = $total >= DISCIPLINE_RED_AT || strtolower(trim($disc['status_color'] ?? '')) === 'red';

        $alerts[] = [
            'type'   => $isRed ? 'urgent' : 'warning',
            'icon'   => $isRed ? 'fa-id-card-alt' : 'fa-exclamation-triangle',
            'title'  => ($isRed ? 'สถานะ: แดง' : 'สถานะ: เตือน') . " ($total ใบ)",
            'text'   => "รายการ: $itemsText",
            'action' => ['href' => 'discipline_history.php', 'label' => 'ตรวจสอบ'],
        ];
    } else {
        $alerts[] = [
            'type' => 'success', 'icon' => 'fa-check-circle',
            'title' => 'บัตรวินัยวันนี้: ปกติ', 'text' => 'ยังไม่มีรายการโดนตัดบัตรวินัย',
            'action' => null,
        ];
    }

    // 5.2 โหวตกลับบ้าน
    if (!$hasVoted) {
        $alerts[] = [
            'type' => 'urgent', 'icon' => 'fa-vote-yea',
            'title' => 'ยังไม่ได้โหวตกลับบ้าน', 'text' => 'กรุณาทำรายการในสัปดาห์นี้',
            'action' => ['href' => 'fill.php', 'label' => 'โหวตเลย'],
        ];
    }

    // 5.3 เวร
    foreach ($duties as $duty) {
        $alerts[] = [
            'type'   => ((int)$duty['days_left'] === 1) ? 'urgent' : 'warning',
            'icon'   => 'fa-clock',
            'title'  => 'เวร: ' . $duty['duty_name'],
            'text'   => 'อีก ' . $duty['days_left'] . ' วัน (' . date('d/m/Y', strtotime($duty['duty_date'])) . ')',
            'action' => null,
        ];
    }

    return $alerts;
}

function build_news_items(array $announcements): array
{
    $items = [];
    foreach ($announcements as $news) {
        $path    = resolve_news_attachment($news['attachment'] ?? '');
        $ext     = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $isImage = !empty($news['attachment']) && in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);

        $items[] = [
            'title'     => $news['title'],
            'content'   => $news['content'],
            'date'      => date('d/m/Y H:i', strtotime($news['created_at'])),
            'image_url' => $isImage ? asset_url($path) : null,
        ];
    }
    return $items;
}

$menu_items = [
    [
        'href'  => 'duty.php',
        'icon'  => 'fa-user-clock',
        'color' => 'bg-purple',
        'label' => 'เวรของฉัน',
        'svg'   => '<svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><rect width="64" height="64" fill="#6d4fc2"/><circle cx="32" cy="34" r="17" fill="#fff"/><path d="M32 23v11l8 5" stroke="#6d4fc2" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" fill="none"/><path d="M26 11h12l-3 7H29z" fill="#fbbf24"/></svg>',
    ],
    [
        'href'  => 'duty_substitutions.php',
        'icon'  => 'fa-address-book',
        'color' => 'bg-green',
        'label' => 'เปลี่ยนเวร',
        'svg'   => '<svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><rect width="64" height="64" fill="#059669"/><circle cx="22" cy="22" r="6" fill="#fff"/><path d="M12 38a10 10 0 0 1 20 0z" fill="#fff"/><circle cx="44" cy="22" r="6" fill="#a7f3d0"/><path d="M34 38a10 10 0 0 1 20 0z" fill="#a7f3d0"/><path d="M16 49h32M21 44l-5 5 5 5M43 44l5 5-5 5" stroke="#fff" stroke-width="3" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    ],
    [
        'href'  => 'fill.php',
        'icon'  => 'fa-vote-yea',
        'color' => 'bg-orange',
        'label' => 'โหวตกลับบ้าน',
        'svg'   => '<svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><rect width="64" height="64" fill="#f97316"/><rect x="14" y="32" width="36" height="20" rx="4" fill="#fff"/><rect x="22" y="36" width="20" height="4" rx="2" fill="#f97316"/><rect x="23" y="11" width="18" height="22" rx="3" fill="#ffedd5"/><path d="M28 21l3 3 6-7" stroke="#16a34a" stroke-width="3.5" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    ],
    [
        'href'  => 'poll.php',
        'icon'  => 'fa-solid fa-square-poll-vertical',
        'color' => 'bg-blue',
        'label' => 'แบบสำรวจ / โพล',
        'svg'   => '<svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><rect width="64" height="64" fill="#4f46e5"/><rect x="14" y="10" width="36" height="44" rx="5" fill="#fff"/><rect x="24" y="6" width="16" height="9" rx="3" fill="#fbbf24"/><rect x="20" y="34" width="6" height="12" rx="2" fill="#a5b4fc"/><rect x="29" y="25" width="6" height="21" rx="2" fill="#4f46e5"/><rect x="38" y="30" width="6" height="16" rx="2" fill="#34d399"/><rect x="20" y="19" width="24" height="3" rx="1.5" fill="#cbd5e1"/></svg>',
    ],
        [
        'href'  => 'budget.php',
        'icon'  => 'fa-solid fa-wallet',
        'color' => 'bg-green',
        'label' => 'งบประมาณรุ่น',
        'svg'   => '<svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><rect width="64" height="64" fill="#0d9488"/><rect x="11" y="19" width="42" height="30" rx="6" fill="#fff"/><path d="M11 25a6 6 0 0 1 6-6h24a4 4 0 0 1 4 4v2H11z" fill="#99f6e4"/><rect x="38" y="31" width="15" height="10" rx="5" fill="#0d9488"/><circle cx="43" cy="36" r="2.4" fill="#fff"/><circle cx="45" cy="15" r="6" fill="#fbbf24"/><path d="M45 12v6M43 14h3a1.5 1.5 0 0 1 0 3h-3" stroke="#92400e" stroke-width="1.6" fill="none" stroke-linecap="round"/></svg>',
    ],
    [
        'href'  => 'discipline_history.php',
        'icon'  => 'fa-file-alt',
        'color' => 'bg-orange',
        'label' => 'บัตรวินัย',
        'svg'   => '<svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><rect width="64" height="64" fill="#0284c7"/><rect x="11" y="16" width="42" height="32" rx="5" fill="#fff"/><path d="M11 21a5 5 0 0 1 5-5h32a5 5 0 0 1 5 5v4H11z" fill="#f472b6"/><circle cx="23" cy="36" r="5" fill="#bae6fd"/><rect x="32" y="31" width="15" height="3" rx="1.5" fill="#cbd5e1"/><rect x="32" y="38" width="11" height="3" rx="1.5" fill="#cbd5e1"/></svg>',
    ],
    [
        'href'  => 'fitness.php',
        'icon'  => 'fa-solid fa-heart-pulse',
        'color' => 'bg-green',
        'label' => 'สมรรถภาพร่างกาย',
        'svg'   => '<svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><rect width="64" height="64" fill="#e11d48"/><path d="M32 51C12 37 11 21 22 17c5-1.5 9 1 10 5 1-4 5-6.5 10-5 11 4 10 20-10 34z" fill="#fff"/><path d="M15 33h10l4-8 6 15 4-7h10" stroke="#e11d48" stroke-width="3.5" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    ],
    [
        'href'  => 'commanders.php',
        'icon'  => 'fa-solid fa-user-tie',
        'color' => 'bg-blue',
        'label' => 'รายนามผู้บังคับบัญชา',
        'svg'   => '<svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><rect width="64" height="64" fill="#1e3a8a"/><circle cx="32" cy="23" r="9" fill="#fff"/><path d="M14 54c0-11 8-17 18-17s18 6 18 17z" fill="#fff"/><path d="M29 38h6l-1 4 3 12H27l3-12z" fill="#fbbf24"/></svg>',
    ],
    [
        'href'  => 'feedback.php',
        'icon'  => 'fa-solid fa-envelope',
        'color' => 'bg-purple',
        'label' => 'ข้อเสนอแนะ',
        'svg'   => '<svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><rect width="64" height="64" fill="#db2777"/><path d="M14 16h36a4 4 0 0 1 4 4v20a4 4 0 0 1-4 4H30l-10 9v-9h-6a4 4 0 0 1-4-4V20a4 4 0 0 1 4-4z" fill="#fff"/><path d="M32 21l3 6.2 6.8.9-5 4.7 1.3 6.7-6.1-3.3-6.1 3.3 1.3-6.7-5-4.7 6.8-.9z" fill="#fbbf24"/></svg>',
    ],
];
$nav_items = [
    ['href' => 'main.php',    'icon' => 'fa-home', 'label' => 'หน้าหลัก', 'active' => true],
    ['href' => 'profile.php', 'icon' => 'fa-user', 'label' => 'โปรไฟล์',  'active' => false],
];

/* ========== โหมดปิดปรับปรุงระบบ: แสดงหน้านี้แทนหน้าหลัก ========== */
if ($is_maintenance) {
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
  <meta name="theme-color" content="#d97706">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <title>ปิดปรับปรุงระบบ - MTTS</title>
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root{--primary-color:#d97706;--accent-yellow:#f59e0b;--text-dark:#78350f;--text-gray:#b45309;--bg-color:#fefce8}
    *{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
    body{font-family:'Prompt',sans-serif;background:#fef9c3;margin:0;padding:0;display:flex;justify-content:center;min-height:100vh;user-select:none}
    .mobile-container{width:100%;max-width:430px;background:var(--bg-color);position:relative;overflow:hidden;box-shadow:0 0 20px rgba(217,119,6,.15);display:flex;flex-direction:column}
    .top-background{height:18vh;min-height:180px;background:linear-gradient(135deg,#f59e0b,#d97706);position:relative;z-index:1}
    .top-background::after{content:'';position:absolute;inset:0;background:url('https://taothetutor.wordpress.com/wp-content/uploads/2026/08/wp-1788171118011623217780448241186.jpg') center top/cover no-repeat;opacity:.2}
    .login-panel{flex-grow:1;background:#fff;border-radius:35px 35px 0 0;position:relative;z-index:2;margin-top:-35px;padding:30px 25px 20px;display:flex;flex-direction:column;align-items:center;animation:slideUp .6s cubic-bezier(.16,1,.3,1) forwards}
    @keyframes slideUp{0%{transform:translateY(40px);opacity:0}100%{transform:translateY(0);opacity:1}}
    .icon-wrapper{position:relative;margin:10px 0 20px}
    .animated-icon{width:95px;height:95px;background:linear-gradient(135deg,#fef3c7,#fde68a);color:var(--primary-color);border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:2.8rem;box-shadow:0 10px 25px rgba(245,158,11,.25);animation:floatBounce 3s ease-in-out infinite;border:4px solid #fff}
    @keyframes floatBounce{0%,100%{transform:translateY(0) rotate(0)}50%{transform:translateY(-12px) rotate(8deg)}}
    .icon-badge{position:absolute;bottom:-2px;right:-2px;background:var(--accent-yellow);color:#fff;width:32px;height:32px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.9rem;border:3px solid #fff;animation:pulseGlow 2s infinite}
    @keyframes pulseGlow{0%,100%{transform:scale(1)}50%{transform:scale(1.15)}}
    .title{font-size:1.4rem;font-weight:700;color:var(--text-dark);margin:5px 0;text-align:center}
    .subtitle{font-size:.9rem;color:var(--text-gray);margin:0 0 20px;text-align:center;line-height:1.5}
    .maintenance-card{width:100%;background:#fefce8;border:1.5px dashed #fde047;border-radius:18px;padding:16px;margin-bottom:20px;display:flex;flex-direction:column;gap:10px}
    .info-item{display:flex;align-items:center;gap:12px;font-size:.88rem;color:var(--text-dark)}
    .info-item i{color:var(--primary-color);font-size:1.1rem;width:20px;text-align:center}
    .btn-reload{width:100%;height:52px;background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;border:none;border-radius:26px;font-size:1rem;font-weight:600;font-family:'Prompt',sans-serif;cursor:pointer;transition:all .3s;box-shadow:0 4px 15px rgba(217,119,6,.3);display:flex;align-items:center;justify-content:center;gap:8px;text-decoration:none}
    .btn-reload:active{transform:scale(.97)}
    .footer{text-align:center;margin-top:auto;padding-top:20px;font-size:.75rem;color:#a16207;line-height:1.6}
    .version{font-size:.7rem;color:#ca8a04}
    .icon-box svg {width: 28px;height: 28px;display: block;color: #fff;}
  </style>
</head>
<body>
  <div class="mobile-container">
    <div class="top-background"></div>
    <div class="login-panel">
      <div class="icon-wrapper">
        <div class="animated-icon"><i class="fas fa-tools"></i></div>
        <div class="icon-badge"><i class="fas fa-sync-alt fa-spin"></i></div>
      </div>
      <h1 class="title">ปิดปรับปรุงระบบชั่วคราว</h1>
      <p class="subtitle">ระบบกำลังอยู่ในระหว่างการพัฒนาและปรับปรุงประสิทธิภาพ เพื่อการใช้งานที่ดีขึ้น</p>
      <div class="maintenance-card">
        <div class="info-item"><i class="fas fa-exclamation-circle"></i><span>ระงับการใช้งานระบบชั่วคราว</span></div>
        <div class="info-item"><i class="fas fa-clock"></i><span>คาดว่าจะเปิดให้บริการเร็วๆ นี้</span></div>
        <div class="info-item"><i class="fas fa-shield-alt"></i><span>ข้อมูลทั้งหมดของคุณยังคงปลอดภัย</span></div>
      </div>
      <a href="" class="btn-reload" onclick="location.reload(); return false;">
        <i class="fas fa-redo-alt"></i> ลองใหม่อีกครั้ง
      </a>
      <div class="footer">
        <div class="version">&copy; 2026 กระทิงมึน Production<br>ระบบนักเรียน MTTS (Maintenance Mode)</div>
      </div>
    </div>
  </div>
  <script>
    // เช็กทุก 30 วินาที ถ้าเปิดระบบแล้วให้รีเฟรชเข้าหน้าหลักอัตโนมัติ
    setInterval(function () {
      fetch('?check_status=1&_t=' + Date.now(), { cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (d) { if (!d.is_maintenance) location.reload(); })
        .catch(function () {});
    }, 30000);
  </script>
</body>
</html>
<?php
    exit();
}

/* โหลดข้อมูลทั้งหมดของหน้า */
try {
    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new Exception('Database connection error');
    }
    $conn->set_charset('utf8mb4');

    $rawCode = $_SESSION['student_code'];
    $code    = trim($rawCode);

    $student = fetch_student($conn, $rawCode);
    if (!$student) {
        session_destroy();
        redirect('login.php');
    }

    $duties         = fetch_upcoming_duties($conn, $rawCode);
    $has_voted      = has_voted_this_week($conn, $rawCode);
    $today_disc     = fetch_today_discipline($conn, $code);
    $total_cards    = fetch_total_discipline_cards($conn, $code);
    $announcements  = fetch_announcements($conn, NEWS_LIMIT);
} catch (Exception $e) {
    error_log('main.php: ' . $e->getMessage());
    die('เกิดข้อผิดพลาดของระบบ กรุณาลองใหม่อีกครั้ง');
}

$alerts     = array_values(array_filter(
    build_alerts($today_disc, $has_voted, $duties),
    fn($a) => $a['type'] !== 'success' // ซ่อนรายการ 'ปกติ' แสดงเฉพาะที่ต้องทำ
));
$news_items = build_news_items($announcements);

$noti_count = count($duties)
            + ($has_voted ? 0 : 1)
            + (($today_disc['count'] ?? 0) > 0 ? 1 : 0);

$profile = [
    'name'  => build_student_name($student),
    'code'  => 'รหัส ' . ($student['student_code'] ?? ''),
    'unit'  => build_student_unit($student),
    'image' => resolve_profile_image($student['image'] ?? ''),
];

ob_start(); // เก็บ HTML ไว้ก่อน เพื่อคำนวณ ETag และตอบ 304 ท้ายไฟล์
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
  <meta name="theme-color" content="#503896">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <title>หน้าหลัก - MTTS</title>
  <link rel="manifest" href="manifest.json">
  <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root{--primary:#503896;--bar:#503896;--bg:#f2f3f8;--ink:#1c1b29;--mute:#6b7280;--faint:#94a3b8;--danger:#ef4444;--warning:#f59e0b;--success:#10b981;--g:16px;--nav:64px;--st:env(safe-area-inset-top,0px);--sb:env(safe-area-inset-bottom,0px);--shadow:0 1px 2px rgba(20,20,43,.04),0 2px 8px rgba(20,20,43,.04)}
    *{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
    html{-webkit-text-size-adjust:100%}
    body{margin:0;font-family:'Prompt',sans-serif;background:#d9dce6;color:var(--ink);display:flex;justify-content:center;min-height:100dvh;-webkit-user-select:none;user-select:none;overscroll-behavior-y:none;touch-action:manipulation}
    .app-container{width:100%;max-width:430px;min-height:100dvh;background:var(--bg);padding-bottom:calc(var(--nav) + var(--sb) + 16px)}
    @media(min-width:431px){.app-container{box-shadow:0 0 40px rgba(15,23,42,.14)}}
    .section{margin-bottom:20px}
    .section-title{margin:0 calc(var(--g) + 4px) 8px}
    .section-title h2{margin:0;font-size:.8rem;font-weight:600;letter-spacing:.02em;color:var(--mute)}

    /* animation */
    .fade-in-up{opacity:0;transform:translateY(16px);animation:fadeInUp .5s cubic-bezier(.16,1,.3,1) forwards}
    .delay-2{animation-delay:.1s}.delay-3{animation-delay:.2s}.delay-4{animation-delay:.3s}
    @keyframes fadeInUp{to{opacity:1;transform:none}}
    @keyframes spin{to{transform:rotate(360deg)}}
    @keyframes pulse{50%{transform:scale(1.05)}}
    @media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}.fade-in-up{opacity:1;transform:none}}

    /* splash */
    #page-loader{position:fixed;inset:0;z-index:9999;background:linear-gradient(160deg,#503896,#3d2b78);display:flex;flex-direction:column;align-items:center;justify-content:center;gap:22px;transition:opacity .5s,visibility .5s}
    #page-loader.hidden{opacity:0;visibility:hidden}
    .loader-logo{width:88px;height:88px;padding:6px;border-radius:22px;background:#fff;animation:pulse 1.5s infinite ease-in-out}
    .loader-spinner{width:34px;height:34px;border-radius:50%;border:4px solid rgba(255,255,255,.25);border-top-color:#fff;animation:spin 1s linear infinite}

    /* app bar */
    .push-banner{display:flex;align-items:center;gap:10px;margin:12px var(--g) 0;padding:10px 12px;border-radius:14px;background:#efeaf9;color:var(--primary);font-size:.82rem;line-height:1.4;box-shadow:var(--shadow)}
    .push-banner[hidden]{display:none}
    .push-banner span{flex:1}
    .push-banner button{font:inherit;border:0;cursor:pointer}
    #pushBannerBtn{padding:7px 12px;border-radius:999px;background:var(--primary);color:#fff;font-weight:600;white-space:nowrap}
    #pushBannerBtn[hidden]{display:none}
    #pushBannerBtn:disabled{opacity:.6}
    #pushBannerClose{background:transparent;color:var(--mute);font-size:1.2rem;padding:0 4px}
    .top-header{position:sticky;top:0;z-index:40;display:flex;align-items:center;justify-content:space-between;padding:calc(10px + var(--st)) var(--g) 10px;background:rgba(80,56,150,.94);-webkit-backdrop-filter:saturate(180%) blur(14px);backdrop-filter:saturate(180%) blur(14px);color:#fff}
    .header-left{display:flex;align-items:center;gap:12px}
    .school-logo{width:40px;height:40px;border-radius:50%;object-fit:contain;background:#fff;padding:2px}
    .school-name h1{margin:0;font-size:.95rem;font-weight:600;line-height:1.25}
    .school-name p{margin:0;font-size:.72rem;opacity:.8}
    .noti-btn{position:relative;display:flex;align-items:center;justify-content:center;width:40px;height:40px;border-radius:50%;background:rgba(255,255,255,.16);color:#fff;font-size:1.15rem;text-decoration:none;transition:transform .12s}
    .noti-btn:active{transform:scale(.92)}
    .noti-badge{position:absolute;top:-2px;right:-2px;min-width:18px;height:18px;padding:0 4px;border-radius:9px;background:var(--danger);color:#fff;font-size:.65rem;font-weight:700;border:2px solid var(--bar);display:flex;align-items:center;justify-content:center}
    /* student card: การ์ดขาวเรียบ */
    .student-card{display:flex;align-items:center;gap:14px;margin:16px var(--g) 20px;padding:16px;border-radius:20px;background:#fff;box-shadow:var(--shadow)}
    .profile-img{width:64px;height:64px;flex:none;border-radius:50%;object-fit:cover;background:#eef0f6;border:2px solid #e5e7f0}
    .student-info{flex:1;min-width:0}
    .student-info h2{margin:0 0 2px;font-size:1.05rem;font-weight:600;line-height:1.3}
    .student-info p{margin:0 0 8px;font-size:.8rem;color:var(--mute)}
    .badges{display:flex;flex-wrap:wrap;gap:6px}
    .badge-item{padding:3px 10px;border-radius:20px;font-size:.7rem;font-weight:500;background:#efeaf9;color:var(--primary)}
    .badge-item.badge-danger{background:#fee2e2;color:var(--danger)}
    a.student-card{color:inherit;text-decoration:none;transition:transform .12s}
    .student-chevron{flex:none;color:#c3c7d4;font-size:.9rem}

    /* alerts: รายการแบบ grouped list */
    .alert-list{margin:0 var(--g);background:#fff;border-radius:20px;box-shadow:var(--shadow);overflow:hidden}
    .alert-card{display:flex;align-items:center;gap:12px;padding:13px 14px}
    .alert-card+.alert-card{border-top:1px solid #eef0f5}
    .alert-icon{flex:none;display:grid;place-items:center;width:40px;height:40px;border-radius:12px;font-size:1.05rem}
    .urgent .alert-icon{background:#fee2e2;color:var(--danger)}
    .warning .alert-icon{background:#fef3c7;color:#b45309}
    .alert-info{flex:1;min-width:0}
    .alert-info h4{margin:0 0 2px;font-size:.88rem;font-weight:600}
    .alert-info p{margin:0;font-size:.76rem;color:var(--mute)}
    .btn-action{padding:7px 14px;border-radius:999px;font-size:.75rem;font-weight:600;text-decoration:none;white-space:nowrap;transition:transform .12s}
    .btn-action:active{transform:scale(.94)}
    .btn-action.urgent{background:#fee2e2;color:var(--danger)}.btn-action.warning{background:#fef3c7;color:#b45309}

    /* บริการระบบ: การ์ดขาว + ไอคอนแอปแบบภาพ SVG (จับคู่ตามลิงก์) */
    .menu-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:16px 4px;margin:0 var(--g);padding:18px 8px;background:#fff;border-radius:20px;box-shadow:var(--shadow)}
    .menu-item{display:flex;flex-direction:column;align-items:center;text-align:center;color:var(--ink);text-decoration:none}
    .icon-box{width:58px;height:58px;margin-bottom:8px;border-radius:18px;overflow:hidden;background:#e2e8f0;box-shadow:0 2px 6px rgba(20,20,43,.1);transition:transform .12s}
    .icon-box svg{width:100%;height:100%;display:block}
    .menu-item:active .icon-box{transform:scale(.9)}
    .menu-text{font-size:.72rem;font-weight:600;line-height:1.3}


    /* news */
    .news-carousel{display:flex;gap:14px;padding:4px var(--g) 10px;overflow-x:auto;scroll-snap-type:x mandatory;scroll-behavior:smooth;-webkit-overflow-scrolling:touch;scrollbar-width:none}
    .news-carousel::-webkit-scrollbar{display:none}
    .news-empty{width:100%;padding:20px;text-align:center;color:var(--mute)}
    .news-card{flex:0 0 85%;max-width:350px;display:flex;flex-direction:column;overflow:hidden;scroll-snap-align:center;background:#fff;border-radius:20px;box-shadow:var(--shadow)}
    .news-media{position:relative;width:100%;height:180px;background:#e2e8f0;overflow:hidden;cursor:pointer}
    .news-media img{width:100%;height:100%;object-fit:cover}
    .news-media--placeholder{height:120px;background:var(--primary);cursor:default;display:flex;align-items:center;justify-content:center}
    .news-media--placeholder i{font-size:3rem;color:rgba(255,255,255,.5)}
    .news-tag{position:absolute;top:12px;left:12px;padding:4px 12px;border-radius:20px;background:rgba(255,255,255,.92);color:var(--primary);font-size:.7rem;font-weight:700}
    .news-body{display:flex;flex-direction:column;flex:1;padding:15px}
    .news-date{display:flex;align-items:center;gap:4px;margin-bottom:6px;font-size:.7rem;font-weight:500;color:var(--faint)}
    .news-title,.news-desc{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
    .news-title{margin:0 0 6px;font-size:.95rem;font-weight:700;line-height:1.4}
    .news-desc{margin:0;font-size:.8rem;color:var(--mute);line-height:1.5}
    .news-btn-link{display:inline-flex;align-items:center;gap:8px;align-self:flex-start;margin-top:12px;padding:8px 14px;border-radius:999px;background:#f1f5f9;border:1px solid #e2e8f0;color:var(--primary);font-size:.85rem;font-weight:600;text-decoration:none;transition:transform .12s}
    .news-btn-link:active{transform:scale(.96)}
    .news-card{transition:transform .12s}.news-card:active{transform:scale(.98)}
    a.student-card:active{transform:scale(.98)}
    .news-btn-link i.fa-google-drive{color:#16a34a}
    .carousel-dots{display:flex;justify-content:center;gap:6px;margin:6px 0 20px}
    .carousel-dots .dot{width:8px;height:8px;border-radius:50%;background:#cbd5e1;cursor:pointer;transition:all .3s cubic-bezier(.4,0,.2,1)}
    .carousel-dots .dot.active{width:22px;border-radius:10px;background:var(--primary)}

    /* bottom nav สีม่วง */
    .bottom-nav{position:fixed;bottom:0;left:50%;transform:translateX(-50%);z-index:1000;width:100%;max-width:430px;height:calc(var(--nav) + var(--sb));padding-bottom:var(--sb);display:flex;align-items:center;background:var(--bar);box-shadow:0 -4px 18px rgba(20,20,43,.18)}
    .nav-link{flex:1;display:flex;flex-direction:column;align-items:center;gap:2px;padding:6px 0;color:rgba(255,255,255,.6);font-size:.7rem;font-weight:500;text-decoration:none}
    .nav-link i{display:grid;place-items:center;width:56px;height:30px;border-radius:15px;font-size:1.2rem;transition:background .2s}
    .nav-link.active{color:#fff;font-weight:600}
    .nav-link.active i{background:rgba(255,255,255,.2)}
    .nav-link:active{color:#fff}

    /* image modal */
    .image-modal{display:none;position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.9);justify-content:center;align-items:center;opacity:0;transition:.3s}
    .image-modal.show{display:flex;opacity:1}
    .modal-content-img{max-width:90%;max-height:80vh;border-radius:12px}
    .modal-close-btn{position:absolute;top:calc(16px + var(--st));right:20px;width:40px;height:40px;border:0;border-radius:50%;background:rgba(255,255,255,.2);color:#fff;font-size:1.5rem;cursor:pointer}
  </style>
</head>
<body>

  <?php if ($show_loading): ?>
  <div id="page-loader">
    <img src="<?= e(APP_LOGO_URL) ?>" alt="Loading Logo" class="loader-logo">
    <div class="loader-spinner"></div>
  </div>
  <?php endif; ?>

  <div class="app-container">

    <header class="top-header">
      <div class="header-left">
        <img src="<?= e(APP_LOGO_URL) ?>" alt="Logo" class="school-logo" width="40" height="40" decoding="async">
        <div class="school-name">
          <h1>กองพันนักเรียนที่ 1</h1>
          <p>โรงเรียนช่างฝีมือทหาร</p>
        </div>
      </div>
      <a href="nofitication.php" class="noti-btn" id="notiBellBtn" aria-label="การแจ้งเตือน">
        <i class="far fa-bell"></i>
        <?php if ($noti_count > 0): ?><span class="noti-badge"><?= (int)$noti_count ?></span><?php endif; ?>
      </a>
    </header>

    <main>
      <div class="push-banner" id="pushBanner" role="status" hidden>
        <i class="fas fa-bell" aria-hidden="true"></i>
        <span id="pushBannerMsg"></span>
        <button type="button" id="pushBannerBtn" hidden></button>
        <button type="button" id="pushBannerClose" aria-label="ปิด">&times;</button>
      </div>

      <a href="profile.php" class="student-card fade-in-up delay-2" aria-label="โปรไฟล์ของฉัน">
        <img src="<?= e($profile['image']) ?>" alt="Profile" class="profile-img" width="64" height="64" decoding="async">
        <div class="student-info">
          <h2><?= e($profile['name']) ?></h2>
          <p><?= e($profile['code']) ?></p>
          <div class="badges">
            <div class="badge-item"><?= e($profile['unit']) ?></div>
            <?php if ($total_cards > 0): ?>
              <div class="badge-item badge-danger">โดนตัดบัตรสะสม: <?= $total_cards ?> ใบ</div>
            <?php endif; ?>
          </div>
        </div>
        <i class="fas fa-chevron-right student-chevron" aria-hidden="true"></i>
      </a>

      <?php if ($alerts): ?>
      <section class="section fade-in-up delay-3">
        <div class="section-title"><h2>การแจ้งเตือนของฉัน</h2></div>
        <div class="alert-list">
          <?php foreach ($alerts as $alert): ?>
            <div class="alert-card <?= e($alert['type']) ?>">
              <div class="alert-icon"><i class="fas <?= e($alert['icon']) ?>"></i></div>
              <div class="alert-info">
                <h4><?= e($alert['title']) ?></h4>
                <p><?= e($alert['text']) ?></p>
              </div>
              <?php if ($alert['action']): ?>
                <a href="<?= e($alert['action']['href']) ?>" class="btn-action <?= e($alert['type']) ?>"><?= e($alert['action']['label']) ?></a>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <section class="section fade-in-up delay-4">
        <div class="section-title"><h2>บริการระบบ</h2></div>
        <div class="menu-grid">
          <?php foreach ($menu_items as $menu): ?>
            <a href="<?= e($menu['href']) ?>" class="menu-item">
              <div class="icon-box"><?= $menu['svg'] ?></div>
              <span class="menu-text"><?= e($menu['label']) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      </section>

      <section class="fade-in-up delay-4">
        <div class="section-title"><h2>ประชาสัมพันธ์</h2></div>
        <div class="news-carousel" id="newsCarousel">
          <?php if ($news_items): ?>
            <?php foreach ($news_items as $news): ?>
              <article class="news-card">
                <?php if ($news['image_url']): ?>
                  <div class="news-media" data-full="<?= e($news['image_url']) ?>">
                    <img src="<?= e($news['image_url']) ?>" alt="ข่าวสาร" loading="lazy" decoding="async">
                    <div class="news-tag">ประกาศ</div>
                  </div>
                <?php else: ?>
                  <div class="news-media news-media--placeholder">
                    <i class="fas fa-bullhorn"></i>
                    <div class="news-tag">ประกาศ</div>
                  </div>
                <?php endif; ?>
                <div class="news-body">
                  <div class="news-date"><i class="far fa-clock"></i> <?= e($news['date']) ?></div>
                  <h4 class="news-title"><?= e($news['title']) ?></h4>
                  <?php
                    // ตรวจหา URL ในเนื้อหาข่าว แล้วแยกออกมาทำเป็นปุ่ม
                    $raw_content = $news['content'];
                    $attached_link = '';
                    if (preg_match('/(https?:\/\/[^\s]+)/i', $raw_content, $matches)) {
                        $attached_link = $matches[1];
                        $raw_content = trim(str_replace($attached_link, '', $raw_content));
                    }
                  ?>
                  <p class="news-desc"><?= e($raw_content) ?></p>
                  <?php if ($attached_link): ?>
                    <?php
                      $is_drive = strpos($attached_link, 'drive.google.com') !== false;
                      $btn_icon = $is_drive ? 'fab fa-google-drive' : 'fas fa-external-link-alt';
                    ?>
                    <a href="<?= e($attached_link) ?>" target="_blank" rel="noopener" class="news-btn-link">
                      <i class="<?= $btn_icon ?>"></i> เปิดดูไฟล์แนบ
                    </a>
                  <?php endif; ?>
                </div>
              </article>
            <?php endforeach; ?>
          <?php else: ?>
            <div class="news-empty">ยังไม่มีประกาศในขณะนี้</div>
          <?php endif; ?>
        </div>
        <?php if (count($news_items) > 1): ?>
          <div class="carousel-dots" id="newsDots"></div>
        <?php endif; ?>
      </section>
    </main>
  </div>

  <div id="imageModal" class="image-modal">
    <button type="button" class="modal-close-btn" aria-label="ปิด">&times;</button>
    <img id="modalImage" class="modal-content-img" src="" alt="Zoom">
  </div>

  <nav class="bottom-nav" aria-label="เมนูหลัก">
    <?php foreach ($nav_items as $nav): ?>
      <a href="<?= e($nav['href']) ?>" class="nav-link<?= $nav['active'] ? ' active' : '' ?>">
        <i class="fas <?= e($nav['icon']) ?>"></i>
        <span><?= e($nav['label']) ?></span>
      </a>
    <?php endforeach; ?>
  </nav>

  <script>
  (() => {
    'use strict';
    const $ = (id) => document.getElementById(id);

    /* ---------- 1. Page loader ---------- */
    function initLoader() {
      window.addEventListener('load', () => {
        const loader = $('page-loader');
        if (loader) setTimeout(() => loader.classList.add('hidden'), 300);
      });
    }

    /* ---------- 2. Image modal ---------- */
    function initImageModal() {
      const modal = $('imageModal');
      const img = $('modalImage');
      if (!modal || !img) return;

      document.addEventListener('click', (ev) => {
        const media = ev.target.closest('.news-media[data-full]');
        if (media) {
          img.src = media.dataset.full;
          modal.classList.add('show');
        }
      });
      modal.addEventListener('click', () => modal.classList.remove('show'));
    }

    /* ---------- 3. News carousel dots ---------- */
    function initNewsCarousel() {
      const carousel = $('newsCarousel');
      const dotsBox = $('newsDots');
      if (!carousel || !dotsBox) return;

      const cards = carousel.querySelectorAll('.news-card');
      if (cards.length < 2) return;

      cards.forEach((card, i) => {
        const dot = document.createElement('div');
        dot.className = 'dot' + (i === 0 ? ' active' : '');
        dot.addEventListener('click', () => {
          carousel.scrollTo({
            left: card.offsetLeft - carousel.offsetLeft - (carousel.clientWidth - card.offsetWidth) / 2,
            behavior: 'smooth'
          });
        });
        dotsBox.appendChild(dot);
      });

      const dots = dotsBox.querySelectorAll('.dot');
      let ticking = false;
      carousel.addEventListener('scroll', () => {
        if (ticking) return;
        ticking = true;
        requestAnimationFrame(() => {
          const center = carousel.scrollLeft + carousel.clientWidth / 2;
          let nearest = 0, minDiff = Infinity;
          cards.forEach((card, i) => {
            const diff = Math.abs(card.offsetLeft + card.offsetWidth / 2 - center);
            if (diff < minDiff) { minDiff = diff; nearest = i; }
          });
          dots.forEach((dot, i) => dot.classList.toggle('active', i === nearest));
          ticking = false;
        });
      });
    }

    /* ---------- 4. Push notification ----------
       แจ้งเตือนตอนปิด/ปัดแอปทิ้ง ทำงานผ่าน Service Worker + Web Push (เซิร์ฟเวอร์เป็นคนส่ง ไม่ต้องเปิดหน้าเว็บ)
       - ต้องขอสิทธิ์จาก "การกดของผู้ใช้" (iOS บังคับ / Chrome มือถือไม่เด้งถ้าไม่กด)
       - iOS ต้องติดตั้งลงหน้าจอโฮมก่อน (iOS 16.4+) */
    function initPush() {
      if (!('serviceWorker' in navigator)) return;

      const publicKey = <?= json_encode((defined('PUSH_VAPID_PUBLIC') && PUSH_VAPID_PUBLIC !== '') ? PUSH_VAPID_PUBLIC : VAPID_PUBLIC_KEY) ?>;
      const banner = $('pushBanner'), msg = $('pushBannerMsg'), btn = $('pushBannerBtn'), closeBtn = $('pushBannerClose');
      const DISMISS_KEY = 'mtts_push_banner_dismissed';

      const ua = navigator.userAgent || '';
      const isIOS = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
      const standalone = (window.matchMedia && matchMedia('(display-mode: standalone)').matches) || navigator.standalone === true;
      const canPush = 'PushManager' in window && 'Notification' in window;

      const urlB64ToUint8Array = (base64String) => {
        const padding = '='.repeat((4 - base64String.length % 4) % 4);
        const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        const raw = window.atob(base64);
        return Uint8Array.from(raw, (c) => c.charCodeAt(0));
      };

      /* ----- แบนเนอร์ ----- */
      let btnAction = null;
      const dismissed = () => { try { return sessionStorage.getItem(DISMISS_KEY) === '1'; } catch (_) { return false; } };
      function showBanner(text, btnText, action) {
        if (!banner) return;
        msg.textContent = text;
        if (btnText) { btn.textContent = btnText; btn.hidden = false; btnAction = action; }
        else { btn.hidden = true; btnAction = null; }
        banner.hidden = false;
      }
      if (btn) btn.addEventListener('click', () => { if (btnAction) btnAction(); });
      if (closeBtn) closeBtn.addEventListener('click', () => {
        banner.hidden = true;
        try { sessionStorage.setItem(DISMISS_KEY, '1'); } catch (_) {}
      });

      /* ----- subscription ----- */
      const sendSubscriptionToServer = (subscription) =>
        fetch('save_subscription.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(subscription)
        })
          .then((res) => { if (!res.ok) throw new Error('HTTP ' + res.status); return res.text(); })
          .then((data) => console.log('บันทึกแจ้งเตือน:', data));

      async function ensureSubscription() {
        await navigator.serviceWorker.register('sw.js');
        const reg = await navigator.serviceWorker.ready;
        let subscription = await reg.pushManager.getSubscription();
        // subscription เดิมที่สร้างด้วยคีย์ VAPID คนละชุดกับเซิร์ฟเวอร์ จะถูกปฏิเสธตอนส่ง push → ต้องสมัครใหม่
        if (subscription && subscription.options && subscription.options.applicationServerKey) {
          const have = new Uint8Array(subscription.options.applicationServerKey);
          const want = urlB64ToUint8Array(publicKey);
          const same = have.length === want.length && have.every((v, i) => v === want[i]);
          if (!same) { await subscription.unsubscribe(); subscription = null; }
        }
        if (!subscription) {
          subscription = await reg.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlB64ToUint8Array(publicKey)
          });
        }
        // ซิงก์ไปเซิร์ฟเวอร์เฉพาะเมื่อ endpoint/บัญชีเปลี่ยน หรือเกิน 7 วัน (เดิมยิง POST ทุกครั้งที่เปิดหน้า)
        const SYNC_KEY = 'mtts_push_synced';
        const sig = subscription.endpoint + '|' + <?= json_encode((string)$_SESSION['student_code']) ?>;
        let last = null;
        try { last = JSON.parse(localStorage.getItem(SYNC_KEY) || 'null'); } catch (_) {}
        if (!last || last.sig !== sig || Date.now() - last.t > 7 * 864e5) {
          await sendSubscriptionToServer(subscription);
          try { localStorage.setItem(SYNC_KEY, JSON.stringify({ sig, t: Date.now() })); } catch (_) {}
        }
        return subscription;
      }

      async function runTest() {
        btn.disabled = true;
        try {
          const res = await fetch('push_test.php', { method: 'POST' });
          const d = await res.json().catch(() => ({}));
          msg.textContent = d.ok
            ? 'ส่งคำสั่งแล้ว: ปัดปิดแอปได้เลย แล้วรอประมาณ 15 วินาที'
            : (d.reason === 'wait'
                ? 'ทดสอบได้ทุก 1 นาที กรุณารอสักครู่'
                : 'ทดสอบไม่สำเร็จ (' + (d.reason || res.status) + ')');
        } catch (_) {
          msg.textContent = 'ทดสอบไม่สำเร็จ ลองใหม่อีกครั้ง';
        }
        setTimeout(() => { btn.disabled = false; }, 5000);
      }

      async function enable() { // เรียกจากการกดปุ่มเท่านั้น
        try {
          const permission = await Notification.requestPermission();
          if (permission !== 'granted') {
            showBanner('ยังไม่ได้อนุญาตแจ้งเตือน — เปิดสิทธิ์ได้ที่ตั้งค่าของเครื่อง/เบราว์เซอร์', null);
            return;
          }
          await ensureSubscription();
          showBanner('เปิดแจ้งเตือนเรียบร้อยแล้ว', 'ส่งทดสอบ', runTest);
        } catch (err) {
          console.error('Push Registration Error:', err);
          showBanner('เปิดแจ้งเตือนไม่สำเร็จ ลองใหม่อีกครั้ง', 'ลองใหม่', enable);
        }
      }

      window.addEventListener('load', async () => {
        try {
          if (isIOS && !standalone) {
            if (!dismissed()) showBanner('iPhone: กดปุ่มแชร์ แล้วเลือก "เพิ่มลงในหน้าจอโฮม" จากนั้นเปิดแอปจากไอคอน จึงจะรับแจ้งเตือนตอนปิดแอปได้', null);
            return;
          }
          if (!canPush) return;

          const perm = Notification.permission;
          if (perm === 'granted') {
            await ensureSubscription();
            if (/[?&]pushtest=1(&|$)/.test(location.search)) {
              showBanner('พร้อมรับแจ้งเตือนตอนปิดแอป — ทดสอบได้', 'ส่งทดสอบ', runTest);
            }
          } else if (perm === 'default') {
            if (!dismissed()) showBanner('เปิดการแจ้งเตือนเพื่อรับเตือนโหวต เวร และประกาศ แม้ปิดแอปอยู่', 'เปิดแจ้งเตือน', enable);
          } else if (!dismissed()) {
            showBanner('การแจ้งเตือนถูกบล็อก — เปิดสิทธิ์แจ้งเตือนของแอปนี้ในตั้งค่าเครื่อง', null);
          }
        } catch (err) {
          console.error('Push Registration Error:', err);
        }
      });
    }

    /* ---------- 5. Console security warning ---------- */
    function showConsoleWarning() {
      const stopArt = `
   ███████╗████████╗ ██████╗ ██████╗ ██╗
   ██╔════╝╚══██╔══╝██╔═══██╗██╔══██╗██║
   ███████╗   ██║   ██║   ██║██████╔╝██║
   ╚════██║   ██║   ██║   ██║██╔═══╝ ╚═╝
   ███████║   ██║   ╚██████╔╝██║     ██╗
   ╚══════╝   ╚═╝    ╚═════╝ ╚═╝     ╚═╝
  `;
      console.log('%c' + stopArt, 'color: red; font-weight: bold; font-family: monospace;');
      console.log('%cคำเตือนด้านความปลอดภัย!', 'color: red; font-family: sans-serif; font-size: 30px; font-weight: bold;');
      console.log(
        "%cนี่คือพื้นที่สำหรับนักพัฒนาซอฟต์แวร์ หากมีคนบอกให้คุณคัดลอกและวางโค้ดที่นี่เพื่อเปิดใช้งานฟีเจอร์พิเศษ หรือ 'แฮ็ก' ระบบ นั่นคือการหลอกลวง (Scam) และอาจทำให้พวกเขาเข้าถึงบัญชีหรือขโมยข้อมูลของคุณได้",
        'font-size: 16px; font-family: sans-serif; color: #333; line-height: 1.5;'
      );
    }

    /* ---------- 6. Haptic feedback ---------- */
    function initHaptic() {
      if (!navigator.vibrate) return;
      document.addEventListener('click', (ev) => {
        if (ev.target.closest('a, .news-media')) navigator.vibrate(8);
      });
    }

    /* ---------- 7. เช็กโหมดปิดปรับปรุงแบบ real-time ---------- */
    function initMaintenanceWatch() {
      const POLL_MS = 60000; // ทุก 60 วินาที และเช็กเฉพาะตอนหน้าจออยู่หน้านี้
      let timer = null;
      const check = () => {
        fetch('?check_status=1&_t=' + Date.now(), { cache: 'no-store' })
          .then((r) => r.json())
          .then((d) => { if (d.is_maintenance) location.reload(); })
          .catch(() => {});
      };
      const start = () => { if (!timer) timer = setInterval(check, POLL_MS); };
      const stop  = () => { clearInterval(timer); timer = null; };
      document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') { check(); start(); } else { stop(); }
      });
      if (document.visibilityState === 'visible') start();
    }

    /* ---------- 8. แจ้งเตือนเมื่อปิดหน้า / สลับออกจากแอป ---------- */
    function initNotifyOnClose() {
      const ENDPOINT    = 'notify_on_close.php';
      const COOLDOWN_MS = 10 * 60 * 1000;           // กันยิงซ้ำฝั่ง client 10 นาที
      const LS_KEY      = 'mtts_notify_on_close_ts';
      const studentCode = <?= json_encode((string)$_SESSION['student_code']) ?>;

      const lastSent = () => { try { return Number(localStorage.getItem(LS_KEY)) || 0; } catch (_) { return 0; } };
      const markSent = (t) => { try { localStorage.setItem(LS_KEY, String(t)); } catch (_) {} };

      function notifyServer(reason) {
        if (typeof Notification === 'undefined' || Notification.permission !== 'granted') return;

        const now = Date.now();
        if (now - lastSent() < COOLDOWN_MS) return;   // visibilitychange + pagehide มักยิงติดกัน
        markSent(now);

        const body = JSON.stringify({ student_code: studentCode, event: reason, ts: now });
        let queued = false;
        try {
          if (navigator.sendBeacon) {
            queued = navigator.sendBeacon(ENDPOINT, new Blob([body], { type: 'text/plain;charset=UTF-8' }));
          }
        } catch (_) {}

        if (!queued) { // fallback
          try {
            fetch(ENDPOINT, {
              method: 'POST',
              headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
              body,
              keepalive: true,
              credentials: 'same-origin'
            }).catch(() => {});
          } catch (_) {}
        }
      }

      document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') notifyServer('hidden');
      });
      window.addEventListener('pagehide', () => notifyServer('pagehide'));
    }

    /* ---------- Init ---------- */
    initMaintenanceWatch();
    initLoader();
    initPush();
    initNotifyOnClose();
    document.addEventListener('DOMContentLoaded', () => {
      initImageModal();
      initNewsCarousel();
      initHaptic();
    });
    showConsoleWarning();
  })();
  </script>
    <?= birthday_popup_html($conn) ?>
</body>
</html>
<?php
/* ========== 7. ส่งผลลัพธ์: ETag + 304 + บีบอัด ========== */
$html = ob_get_clean();
$etag = '"' . md5($html) . '"';
header('ETag: ' . $etag);

// เทียบแบบหลวมๆ เผื่อเซิร์ฟเวอร์เติม W/ หรือ -gzip ต่อท้าย ETag
$inm = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
if ($inm !== '' && strpos($inm, trim($etag, '"')) !== false) {
    http_response_code(304);
    exit();
}

if (!headers_sent() && !ini_get('zlib.output_compression') && extension_loaded('zlib')) {
    ob_start('ob_gzhandler'); // บีบอัด HTML (ลดขนาดราว 70-80%) ถ้าเซิร์ฟเวอร์ยังไม่ได้บีบให้
}
echo $html;
