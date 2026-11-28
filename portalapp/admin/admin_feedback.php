<?php
/**
 * admin_feedback.php — ดูและจัดการข้อเสนอแนะ (feedback) ของนักเรียน (แอดมิน)
 *   - สรุปคะแนนเฉลี่ย/จำนวนตามสถานะ/กราฟคะแนน 1–5 ดาว
 *   - กรองตามสถานะ + หมวดหมู่ + ค้นหาในข้อความ (แบ่งหน้า)
 *   - ตอบกลับ (นักเรียนเห็นในหน้า feedback.php), เปลี่ยนสถานะ, ลบ, ส่งออก CSV
 *   - ข้อความที่นักเรียนเลือก "ไม่แสดงชื่อ" จะไม่แสดงชื่อ/รหัส (ทั้งหน้านี้และ CSV)
 * ใช้ตาราง `feedback` เดิม ไม่ต้องแก้ฐานข้อมูล
 */
date_default_timezone_set('Asia/Bangkok');
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/* ===================== ตั้งค่าแอดมิน (ให้ตรงกับ admin_polls.php / ระบบเดิมของคุณ) ===================== */
const ADMIN_LOGIN_URL = 'admin_login.php';
const ADMIN_SESSION_KEYS = ['admin_id', 'admin_username', 'admin_user', 'admin', 'admin_logged_in', 'is_admin'];

function admin_identity(): ?string
{
    foreach (ADMIN_SESSION_KEYS as $k) {
        if (!empty($_SESSION[$k])) {
            $v = $_SESSION[$k];
            return (is_scalar($v) && $v !== true) ? substr((string)$v, 0, 50) : 'admin';
        }
    }
    return null;
}

$admin = admin_identity();
if ($admin === null) {
    header('Location: ' . ADMIN_LOGIN_URL);
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = (string)$_SESSION['csrf_token'];
$conn->set_charset('utf8mb4');

/* ===================== ค่าคงที่ (ตรงกับหน้า feedback.php ของนักเรียน) ===================== */
const FBA_PER_PAGE  = 20;
const FBA_MAX_REPLY = 1000;

$CATEGORIES = [
    'general' => ['ทั่วไป',            'fa-comment-dots'],
    'idea'    => ['อยากให้มีฟีเจอร์',   'fa-lightbulb'],
    'bug'     => ['แจ้งปัญหา/บั๊ก',     'fa-bug'],
    'data'    => ['ข้อมูลไม่ถูกต้อง',   'fa-triangle-exclamation'],
    'praise'  => ['ชื่นชม',             'fa-heart'],
];
$STATUS = [
    'new'      => ['รอดำเนินการ', 'st-new'],
    'read'     => ['รับทราบแล้ว',  'st-read'],
    'resolved' => ['แก้ไขแล้ว',    'st-done'],
];

/* ===================== ฟังก์ชันช่วย ===================== */
function h($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function th_dt(?string $dt): string
{
    if (!$dt) return '';
    $ts = strtotime($dt);
    if (!$ts) return '';
    $m = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    return date('j', $ts) . ' ' . $m[(int)date('n', $ts)] . ' ' . ((int)date('Y', $ts) + 543) . ' ' . date('H:i', $ts) . ' น.';
}

function csv_safe(string $s): string
{
    return ($s !== '' && strpos("=+-@\t\r", $s[0]) !== false) ? "'" . $s : $s;
}

function text_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function flash(bool $ok, string $msg): array
{
    return ['ok' => $ok, 'message' => $msg];
}

/** ตัวกรองจาก query string -> [where, types, params] */
function build_filters(array $q, array $CATEGORIES, array $STATUS): array
{
    $where = [];
    $types = '';
    $params = [];

    $status = (string)($q['status'] ?? '');
    if (isset($STATUS[$status])) { $where[] = 'f.status = ?'; $types .= 's'; $params[] = $status; }

    $cat = (string)($q['cat'] ?? '');
    if (isset($CATEGORIES[$cat])) { $where[] = 'f.category = ?'; $types .= 's'; $params[] = $cat; }

    $kw = trim((string)($q['q'] ?? ''));
    if ($kw !== '') {
        // ค้นเฉพาะในข้อความ (ไม่ค้นชื่อ/รหัส เพื่อไม่ให้เปิดเผยตัวตนของคนที่เลือกไม่ระบุชื่อ)
        $where[] = 'f.message LIKE ?';
        $types .= 's';
        $params[] = '%' . addcslashes($kw, '%_\\') . '%';
    }
    return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $types, $params];
}

/** สร้างลิงก์โดยคงตัวกรองปัจจุบัน แล้วทับด้วยค่าที่ระบุ */
function link_with(array $over): string
{
    $q = array_merge(
        array_filter(['status' => $_GET['status'] ?? '', 'cat' => $_GET['cat'] ?? '', 'q' => $_GET['q'] ?? ''], function ($v) { return $v !== ''; }),
        $over
    );
    $q = array_filter($q, function ($v) { return $v !== '' && $v !== null; });
    return '?' . http_build_query($q);
}

/* ===================== การทำงานของแอดมิน (POST) ===================== */
function fba_post(mysqli $conn, array $in, string $by, array $STATUS): array
{
    $tok = (string)($in['csrf_token'] ?? '');
    if ($tok === '' || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), $tok)) {
        return flash(false, 'เซสชันไม่ถูกต้อง กรุณารีเฟรชหน้าเว็บแล้วลองใหม่');
    }
    $id = (int)($in['id'] ?? 0);
    if ($id < 1) return flash(false, 'ไม่พบรายการ');

    try {
        switch ((string)($in['action'] ?? '')) {
            case 'status':
                $to = (string)($in['to'] ?? '');
                if (!isset($STATUS[$to])) return flash(false, 'สถานะไม่ถูกต้อง');
                $st = $conn->prepare('UPDATE feedback SET status = ? WHERE id = ?');
                $st->bind_param('si', $to, $id);
                $st->execute();
                $st->close();
                return flash(true, 'เปลี่ยนสถานะเป็น "' . $STATUS[$to][0] . '" แล้ว');

            case 'reply':
                $reply = trim((string)($in['reply'] ?? ''));
                if ($reply === '') return flash(false, 'กรุณาพิมพ์ข้อความตอบกลับ');
                if (text_len($reply) > FBA_MAX_REPLY) return flash(false, 'ข้อความตอบกลับยาวเกิน ' . FBA_MAX_REPLY . ' ตัวอักษร');
                $to = !empty($in['resolve']) ? 'resolved' : 'read';
                $st = $conn->prepare('UPDATE feedback SET admin_reply = ?, replied_by = ?, replied_at = NOW(), status = ? WHERE id = ?');
                $st->bind_param('sssi', $reply, $by, $to, $id);
                $st->execute();
                $st->close();
                return flash(true, 'บันทึกคำตอบแล้ว นักเรียนจะเห็นในหน้าข้อเสนอแนะของตัวเอง');

            case 'delete':
                $st = $conn->prepare('DELETE FROM feedback WHERE id = ?');
                $st->bind_param('i', $id);
                $st->execute();
                $st->close();
                return flash(true, 'ลบข้อเสนอแนะแล้ว');
        }
    } catch (Throwable $e) {
        error_log('admin_feedback: ' . $e->getMessage());
        return flash(false, 'ระบบขัดข้อง ทำรายการไม่สำเร็จ');
    }
    return flash(false, 'คำสั่งไม่ถูกต้อง');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['flash_fb_admin'] = fba_post($conn, $_POST, $admin, $STATUS);
    header('Location: ' . $_SERVER['REQUEST_URI']); // กลับมาที่ตัวกรอง/หน้าเดิม
    exit;
}
$flash = $_SESSION['flash_fb_admin'] ?? null;
unset($_SESSION['flash_fb_admin']);

/* ===================== ส่งออก CSV (ตามตัวกรองปัจจุบัน) ===================== */
if (($_GET['action'] ?? '') === 'export') {
    try {
        [$sqlWhere, $types, $params] = build_filters($_GET, $CATEGORIES, $STATUS);
        $st = $conn->prepare(
            "SELECT f.id, f.student_code, f.category, f.rating, f.message, f.is_anonymous, f.status, f.admin_reply, f.replied_at, f.created_at,
                    s.prefix, s.first_name, s.last_name
               FROM feedback f LEFT JOIN students s ON s.student_code = f.student_code
               $sqlWhere ORDER BY f.created_at DESC, f.id DESC LIMIT 5000"
        );
        if ($params) $st->bind_param($types, ...$params);
        $st->execute();
        $rs = $st->get_result();

        while (ob_get_level()) { ob_end_clean(); }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="feedback_' . date('Ymd_His') . '.csv"');
        header('Cache-Control: no-store');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        fputcsv($out, ['วันที่', 'หมวดหมู่', 'คะแนน', 'ข้อความ', 'สถานะ', 'รหัสนักเรียน', 'ชื่อ-สกุล', 'คำตอบจากผู้ดูแล', 'วันที่ตอบ'], ',', '"', '\\');
        while ($r = $rs->fetch_assoc()) {
            $anon = !empty($r['is_anonymous']);
            $name = trim(($r['prefix'] ?? '') . ($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
            fputcsv($out, [
                $r['created_at'],
                $CATEGORIES[$r['category']][0] ?? $r['category'],
                $r['rating'],
                csv_safe((string)$r['message']),
                $STATUS[$r['status']][0] ?? $r['status'],
                $anon ? 'ไม่ระบุชื่อ' : csv_safe((string)$r['student_code']),
                $anon ? '' : csv_safe($name),
                csv_safe((string)($r['admin_reply'] ?? '')),
                $r['replied_at'] ?? '',
            ], ',', '"', '\\');
        }
        fclose($out);
    } catch (Throwable $e) {
        error_log('admin_feedback export: ' . $e->getMessage());
        http_response_code(500);
        echo 'ส่งออกไม่สำเร็จ';
    }
    exit;
}

/* ===================== ข้อมูลสำหรับแสดงผล ===================== */
$stats = ['total' => 0, 'avg' => 0.0, 'new' => 0, 'read' => 0, 'resolved' => 0];
$dist = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
$rows = [];
$total_filtered = 0;
$load_error = false;

$page = max(1, (int)($_GET['p'] ?? 1));
try {
    $r = $conn->query("SELECT COUNT(*) AS total, COALESCE(AVG(rating), 0) AS avg_rating,
                              COALESCE(SUM(status = 'new'), 0) AS n_new, COALESCE(SUM(status = 'read'), 0) AS n_read, COALESCE(SUM(status = 'resolved'), 0) AS n_res
                         FROM feedback")->fetch_assoc();
    $stats = ['total' => (int)$r['total'], 'avg' => (float)$r['avg_rating'], 'new' => (int)$r['n_new'], 'read' => (int)$r['n_read'], 'resolved' => (int)$r['n_res']];

    $rs = $conn->query('SELECT rating, COUNT(*) AS c FROM feedback GROUP BY rating');
    while ($x = $rs->fetch_assoc()) {
        $k = (int)$x['rating'];
        if (isset($dist[$k])) $dist[$k] = (int)$x['c'];
    }

    [$sqlWhere, $types, $params] = build_filters($_GET, $CATEGORIES, $STATUS);

    $st = $conn->prepare("SELECT COUNT(*) AS c FROM feedback f $sqlWhere");
    if ($params) $st->bind_param($types, ...$params);
    $st->execute();
    $total_filtered = (int)$st->get_result()->fetch_assoc()['c'];
    $st->close();

    $pages = max(1, (int)ceil($total_filtered / FBA_PER_PAGE));
    if ($page > $pages) $page = $pages;
    $offset = ($page - 1) * FBA_PER_PAGE;

    $st = $conn->prepare(
        "SELECT f.id, f.student_code, f.category, f.rating, f.message, f.is_anonymous, f.status, f.admin_reply, f.replied_by, f.replied_at, f.created_at,
                s.prefix, s.first_name, s.last_name
           FROM feedback f LEFT JOIN students s ON s.student_code = f.student_code
           $sqlWhere
          ORDER BY (f.status = 'new') DESC, f.created_at DESC, f.id DESC
          LIMIT ? OFFSET ?"
    );
    $limit = FBA_PER_PAGE;
    $bind_types = $types . 'ii';
    $bind_params = array_merge($params, [$limit, $offset]);
    $st->bind_param($bind_types, ...$bind_params);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
} catch (Throwable $e) {
    error_log('admin_feedback load: ' . $e->getMessage());
    $load_error = true;
    $pages = 1;
}

$f_status = isset($STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$f_cat    = isset($CATEGORIES[$_GET['cat'] ?? '']) ? $_GET['cat'] : '';
$f_q      = trim((string)($_GET['q'] ?? ''));
$max_dist = max(1, max($dist));
header('Cache-Control: no-cache, no-store, must-revalidate');
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#503896">
  <title>ความคิดเห็น - จัดการ - MTTS</title>
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet"/>
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet"/>

  <style>
    :root{--primary:#503896;--primary-dark:#3d2b78;--bg:#f2f3f8;--ink:#1c1b29;--mute:#6b7280;--line:#eef0f5;--star:#f59e0b;--bad:#b91c1c;--g:16px;--st:env(safe-area-inset-top,0px);--sb:env(safe-area-inset-bottom,0px);--shadow:0 1px 2px rgba(20,20,43,.04),0 2px 8px rgba(20,20,43,.04)}
    *{box-sizing:border-box;-webkit-tap-highlight-color:transparent;margin:0;padding:0}
    html{-webkit-text-size-adjust:100%}
    body{font-family:'Prompt',sans-serif;background:#d9dce6;color:var(--ink);display:flex;justify-content:center;min-height:100vh;-webkit-font-smoothing:antialiased}
    .app{width:100%;max-width:680px;min-height:100vh;background:var(--bg);padding-bottom:calc(32px + var(--sb))}
    @media(min-width:681px){.app{box-shadow:0 0 40px rgba(15,23,42,.14)}}

    .top{position:sticky;top:0;z-index:40;display:flex;align-items:center;gap:12px;padding:calc(10px + var(--st)) var(--g) 10px;background:rgba(80,56,150,.94);-webkit-backdrop-filter:saturate(180%) blur(14px);backdrop-filter:saturate(180%) blur(14px);color:#fff}
    .back{display:flex;align-items:center;justify-content:center;flex:none;width:40px;height:40px;border-radius:50%;background:rgba(255,255,255,.16);color:#fff;font-size:1.05rem;text-decoration:none}
    .top h1{font-size:1.05rem;font-weight:600;line-height:1.25}
    .top p{font-size:.72rem;opacity:.8}
    .top .grow{flex:1;min-width:0}

    .label{margin:20px calc(var(--g) + 4px) 8px;font-size:.8rem;font-weight:600;letter-spacing:.02em;color:var(--mute)}
    .card{margin:0 var(--g) 14px;padding:16px;border-radius:20px;background:#fff;box-shadow:var(--shadow)}
    .flash{display:flex;align-items:flex-start;gap:10px;margin:16px var(--g) 0;padding:13px 14px;border-radius:16px;font-size:.88rem;font-weight:500;line-height:1.45}
    .flash.ok{background:#dcfce7;color:#166534}
    .flash.bad{background:#fee2e2;color:#991b1b}

    /* สรุป */
    .sum{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    .sum-big{display:flex;flex-direction:column;justify-content:center;align-items:center;padding:14px 8px;border-radius:16px;background:#efeaf9;text-align:center}
    .sum-big .num{font-size:2.3rem;font-weight:700;color:var(--primary);line-height:1}
    .sum-big .stars{margin-top:6px}
    .sum-big small{margin-top:6px;font-size:.72rem;color:var(--mute)}
    .dist{display:flex;flex-direction:column;justify-content:center;gap:5px}
    .dist-row{display:flex;align-items:center;gap:6px;font-size:.7rem;color:var(--mute)}
    .dist-row b{width:10px;text-align:right;color:var(--ink);font-weight:600}
    .dist-row .track{flex:1;height:7px;border-radius:4px;background:#eceef6;overflow:hidden}
    .dist-row .fill{height:100%;border-radius:4px;background:var(--star)}
    .dist-row span{width:24px;text-align:right}
    .stat-row{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-top:12px}
    .stat{padding:10px 6px;border-radius:14px;text-align:center;font-size:.72rem;color:var(--mute)}
    .stat b{display:block;font-size:1.25rem;font-weight:700;line-height:1.2}
    .stat.new{background:#fef3c7;color:#92400e}.stat.read{background:#e0f2fe;color:#075985}.stat.done{background:#dcfce7;color:#166534}

    /* ตัวกรอง */
    .tabs{display:flex;gap:8px;overflow-x:auto;padding:0 var(--g) 4px;margin-bottom:10px}
    .tabs a{flex:none;display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:999px;background:#fff;box-shadow:var(--shadow);color:var(--mute);font-size:.8rem;font-weight:500;text-decoration:none}
    .tabs a.on{background:var(--primary);color:#fff}
    .tabs a .n{padding:0 7px;border-radius:10px;background:rgba(0,0,0,.08);font-size:.7rem;font-weight:600}
    .tabs a.on .n{background:rgba(255,255,255,.22)}
    .filter{display:flex;gap:8px;margin:0 var(--g) 10px}
    .filter input,.filter select{height:44px;padding:0 14px;border:2px solid transparent;border-radius:12px;background:#fff;box-shadow:var(--shadow);font-family:inherit;font-size:.88rem;color:var(--ink);outline:none}
    .filter input{flex:1;min-width:0}
    .filter input:focus,.filter select:focus{border-color:var(--primary)}
    .filter button{flex:none;width:46px;height:44px;border:0;border-radius:12px;background:var(--primary);color:#fff;font-size:1rem;cursor:pointer}
    .bar{display:flex;align-items:center;justify-content:space-between;gap:10px;margin:0 calc(var(--g) + 4px) 10px;font-size:.78rem;color:var(--mute)}
    .bar a{color:var(--primary);font-weight:600;text-decoration:none}

    /* รายการ */
    .fb{margin:0 var(--g) 12px;padding:16px;border-radius:20px;background:#fff;box-shadow:var(--shadow)}
    .fb.is-new{box-shadow:0 0 0 2px #fcd34d,var(--shadow)}
    .fb-top{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px}
    .tag{display:inline-flex;align-items:center;gap:6px;padding:3px 10px;border-radius:20px;background:#efeaf9;color:var(--primary);font-size:.72rem;font-weight:600}
    .st{padding:3px 11px;border-radius:999px;font-size:.7rem;font-weight:600}
    .st-new{background:#fef3c7;color:#b45309}.st-read{background:#dbeafe;color:#1d4ed8}.st-done{background:#d1fae5;color:#047857}
    .stars{display:inline-flex;gap:1px;color:var(--star);font-size:.78rem}
    .stars .off{color:#d4d8e2}
    .who{display:flex;align-items:center;gap:8px;margin:8px 0 2px;font-size:.82rem;font-weight:600}
    .who i{color:var(--mute)}
    .who small{font-weight:400;color:var(--mute)}
    .msg{margin:6px 0;font-size:.9rem;line-height:1.6;white-space:pre-line;word-break:break-word}
    .time{font-size:.72rem;color:var(--mute)}
    .reply{margin-top:12px;padding:12px 14px;border-radius:14px;background:#f5f3ff;border-left:3px solid var(--primary);font-size:.84rem;line-height:1.55;white-space:pre-line;word-break:break-word}
    .reply b{display:block;margin-bottom:3px;font-size:.72rem;color:var(--primary)}

    .actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px;padding-top:14px;border-top:1px solid var(--line)}
    .actions form{display:inline}
    .btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:38px;padding:0 14px;border:0;border-radius:12px;font-family:inherit;font-size:.8rem;font-weight:600;cursor:pointer;text-decoration:none;transition:transform .1s}
    .btn:active{transform:scale(.97)}
    .btn-primary{background:var(--primary);color:#fff}
    .btn-soft{background:#efeaf9;color:var(--primary)}
    .btn-gray{background:#eef0f6;color:var(--ink)}
    .btn-danger{background:#fee2e2;color:var(--bad)}
    details.rbox{width:100%}
    details.rbox summary{list-style:none;display:inline-flex}
    details.rbox summary::-webkit-details-marker{display:none}
    .rform{margin-top:10px}
    .rform textarea{width:100%;min-height:96px;padding:12px 14px;border:2px solid transparent;border-radius:14px;background:#eef0f6;font-family:inherit;font-size:.9rem;line-height:1.55;color:var(--ink);outline:none;resize:vertical}
    .rform textarea:focus{border-color:var(--primary);background:#fff}
    .rform .row{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:10px}
    .check{display:flex;align-items:center;gap:8px;font-size:.82rem;cursor:pointer}
    .check input{width:18px;height:18px;accent-color:var(--primary)}

    .pager{display:flex;align-items:center;justify-content:center;gap:12px;margin:16px var(--g) 0;font-size:.82rem;color:var(--mute)}
    .empty{margin:0 var(--g);padding:34px 20px;border-radius:20px;background:#fff;box-shadow:var(--shadow);text-align:center;color:var(--mute);font-size:.88rem}
    .empty i{display:block;margin-bottom:10px;font-size:2.2rem;color:#c3c7d4}
  </style>
</head>
<body>
<div class="app">

  <header class="top">
    <a href="javascript:history.back()" class="back" aria-label="ย้อนกลับ"><i class="fas fa-chevron-left"></i></a>
    <div class="grow">
      <h1>ความคิดเห็นนักเรียน</h1>
      <p>ทั้งหมด <?= (int)$stats['total'] ?> รายการ · รอดำเนินการ <?= (int)$stats['new'] ?></p>
    </div>
  </header>

  <?php if ($flash): ?>
    <div class="flash <?= !empty($flash['ok']) ? 'ok' : 'bad' ?>">
      <i class="fas <?= !empty($flash['ok']) ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
      <span><?= h($flash['message'] ?? '') ?></span>
    </div>
  <?php endif; ?>

  <?php if ($load_error): ?>
    <div class="label">ผลลัพธ์</div>
    <div class="empty"><i class="fas fa-triangle-exclamation"></i>โหลดข้อมูลไม่ได้ — ตรวจว่าตาราง <b>feedback</b> มีอยู่ในฐานข้อมูล</div>
  <?php else: ?>

  <!-- สรุป -->
  <div class="label">ภาพรวม</div>
  <section class="card">
    <div class="sum">
      <div class="sum-big">
        <div class="num"><?= $stats['total'] > 0 ? number_format($stats['avg'], 1) : '–' ?></div>
        <div class="stars"><?php $a = (int)round($stats['avg']); for ($i = 1; $i <= 5; $i++): ?><i class="fas fa-star<?= $i <= $a && $stats['total'] > 0 ? '' : ' off' ?>"></i><?php endfor; ?></div>
        <small>ความพึงพอใจเฉลี่ย</small>
      </div>
      <div class="dist">
        <?php for ($i = 5; $i >= 1; $i--): ?>
          <div class="dist-row"><b><?= $i ?></b><i class="fas fa-star" style="color:var(--star);font-size:.65rem"></i>
            <div class="track"><div class="fill" style="width:<?= (int)round($dist[$i] * 100 / $max_dist) ?>%"></div></div><span><?= (int)$dist[$i] ?></span></div>
        <?php endfor; ?>
      </div>
    </div>
    <div class="stat-row">
      <div class="stat new"><b><?= (int)$stats['new'] ?></b>รอดำเนินการ</div>
      <div class="stat read"><b><?= (int)$stats['read'] ?></b>รับทราบแล้ว</div>
      <div class="stat done"><b><?= (int)$stats['resolved'] ?></b>แก้ไขแล้ว</div>
    </div>
  </section>

  <!-- ตัวกรอง -->
  <div class="label">รายการ</div>
  <nav class="tabs" aria-label="กรองตามสถานะ">
    <a href="<?= h(link_with(['status' => '', 'p' => ''])) ?>" class="<?= $f_status === '' ? 'on' : '' ?>">ทั้งหมด <span class="n"><?= (int)$stats['total'] ?></span></a>
    <?php foreach ($STATUS as $k => [$lbl]): ?>
      <a href="<?= h(link_with(['status' => $k, 'p' => ''])) ?>" class="<?= $f_status === $k ? 'on' : '' ?>"><?= h($lbl) ?> <span class="n"><?= (int)($k === 'new' ? $stats['new'] : ($k === 'read' ? $stats['read'] : $stats['resolved'])) ?></span></a>
    <?php endforeach; ?>
  </nav>

  <form class="filter" method="get" action="">
    <?php if ($f_status !== ''): ?><input type="hidden" name="status" value="<?= h($f_status) ?>"><?php endif; ?>
    <select name="cat" aria-label="หมวดหมู่" onchange="this.form.submit()">
      <option value="">ทุกหมวด</option>
      <?php foreach ($CATEGORIES as $k => [$lbl]): ?>
        <option value="<?= h($k) ?>"<?= $f_cat === $k ? ' selected' : '' ?>><?= h($lbl) ?></option>
      <?php endforeach; ?>
    </select>
    <input type="search" name="q" value="<?= h($f_q) ?>" placeholder="ค้นหาในข้อความ">
    <button type="submit" aria-label="ค้นหา"><i class="fas fa-magnifying-glass"></i></button>
  </form>

  <div class="bar">
    <span>พบ <?= (int)$total_filtered ?> รายการ<?= $pages > 1 ? ' · หน้า ' . (int)$page . '/' . (int)$pages : '' ?></span>
    <a href="<?= h(link_with(['action' => 'export', 'p' => ''])) ?>"><i class="fas fa-file-csv"></i> ส่งออก CSV</a>
  </div>

  <?php if (!$rows): ?>
    <div class="empty"><i class="far fa-comments"></i><?= $stats['total'] > 0 ? 'ไม่พบรายการตามตัวกรองนี้' : 'ยังไม่มีความคิดเห็นจากนักเรียน' ?></div>
  <?php endif; ?>

  <?php foreach ($rows as $r):
      $cat  = $CATEGORIES[$r['category']] ?? [(string)$r['category'], 'fa-comment-dots'];
      $stk  = isset($STATUS[$r['status']]) ? $r['status'] : 'new';
      $anon = !empty($r['is_anonymous']);
      $name = trim(($r['prefix'] ?? '') . ($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
      $rt   = max(0, min(5, (int)$r['rating']));
      $rid  = (int)$r['id'];
  ?>
  <article class="fb<?= $stk === 'new' ? ' is-new' : '' ?>">
    <div class="fb-top">
      <span class="tag"><i class="fas <?= h($cat[1]) ?>"></i><?= h($cat[0]) ?></span>
      <span class="st <?= h($STATUS[$stk][1]) ?>"><?= h($STATUS[$stk][0]) ?></span>
    </div>
    <div class="stars" aria-label="<?= $rt ?> ดาว"><?php for ($i = 1; $i <= 5; $i++): ?><i class="fas fa-star<?= $i <= $rt ? '' : ' off' ?>"></i><?php endfor; ?></div>

    <div class="who">
      <?php if ($anon): ?>
        <i class="fas fa-user-secret"></i> ไม่ระบุชื่อ
      <?php else: ?>
        <i class="fas fa-user"></i> <?= h($name !== '' ? $name : 'ไม่พบชื่อในระบบ') ?> <small>รหัส <?= h($r['student_code']) ?></small>
      <?php endif; ?>
    </div>
    <p class="msg"><?= h($r['message']) ?></p>
    <div class="time"><?= h(th_dt($r['created_at'])) ?></div>

    <?php if (!empty($r['admin_reply'])): ?>
      <div class="reply"><b><i class="fas fa-reply"></i> ตอบโดย <?= h($r['replied_by'] ?? 'ผู้ดูแล') ?><?= !empty($r['replied_at']) ? ' · ' . h(th_dt($r['replied_at'])) : '' ?></b><?= h($r['admin_reply']) ?></div>
    <?php endif; ?>

    <div class="actions">
      <details class="rbox">
        <summary><span class="btn btn-primary"><i class="fas fa-reply"></i> <?= !empty($r['admin_reply']) ? 'แก้ไขคำตอบ' : 'ตอบกลับ' ?></span></summary>
        <form class="rform" method="post" action="">
          <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="reply">
          <input type="hidden" name="id" value="<?= $rid ?>">
          <textarea name="reply" maxlength="<?= FBA_MAX_REPLY ?>" required placeholder="พิมพ์คำตอบถึงนักเรียน (นักเรียนจะเห็นในหน้าข้อเสนอแนะของตัวเอง)"><?= h($r['admin_reply'] ?? '') ?></textarea>
          <div class="row">
            <label class="check"><input type="checkbox" name="resolve" value="1"<?= $stk !== 'read' ? ' checked' : '' ?>> ทำเครื่องหมายว่าแก้ไขแล้ว</label>
            <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i> บันทึก</button>
          </div>
        </form>
      </details>

      <?php foreach ($STATUS as $k => [$lbl]): if ($k === $stk) continue; ?>
        <form method="post" action="">
          <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="status">
          <input type="hidden" name="id" value="<?= $rid ?>">
          <input type="hidden" name="to" value="<?= h($k) ?>">
          <button type="submit" class="btn btn-gray"><?= $k === 'new' ? '<i class="fas fa-rotate-left"></i> ' : '<i class="fas fa-check"></i> ' ?><?= $k === 'new' ? 'กลับเป็นรอดำเนินการ' : h($lbl) ?></button>
        </form>
      <?php endforeach; ?>

      <form method="post" action="">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?= $rid ?>">
        <button type="submit" class="btn btn-danger js-confirm" data-msg="ลบข้อเสนอแนะนี้? ย้อนกลับไม่ได้"><i class="fas fa-trash"></i> ลบ</button>
      </form>
    </div>
  </article>
  <?php endforeach; ?>

  <?php if ($pages > 1): ?>
    <div class="pager">
      <?php if ($page > 1): ?><a class="btn btn-soft" href="<?= h(link_with(['p' => $page - 1])) ?>"><i class="fas fa-chevron-left"></i> ก่อนหน้า</a><?php endif; ?>
      <span>หน้า <?= (int)$page ?> / <?= (int)$pages ?></span>
      <?php if ($page < $pages): ?><a class="btn btn-soft" href="<?= h(link_with(['p' => $page + 1])) ?>">ถัดไป <i class="fas fa-chevron-right"></i></a><?php endif; ?>
    </div>
  <?php endif; ?>

  <?php endif; /* load_error */ ?>
</div>

<script>
document.querySelectorAll('.js-confirm').forEach(function (b) {
  b.addEventListener('click', function (e) { if (!confirm(b.dataset.msg)) e.preventDefault(); });
});
</script>
</body>
</html>
