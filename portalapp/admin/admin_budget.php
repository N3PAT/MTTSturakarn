<?php
/**
 * admin_budget.php — จัดการงบประมาณรุ่น (สำหรับแอดมิน)
 *   - บันทึก "งบที่ได้รับ" และ "รายการเบิกจ่าย"
 *   - แก้ไข / ลบรายการ
 *   - นักเรียนดูผลสรุปและกราฟที่ budget.php
 */
date_default_timezone_set('Asia/Bangkok');
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
require_once 'budget_lib.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/* ===================== ตั้งค่าแอดมิน (เหมือน admin_polls.php) ===================== */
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

function h($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}
function admin_fail(string $m): array { return ['ok' => false, 'message' => $m]; }
function admin_ok(string $m): array   { return ['ok' => true,  'message' => $m]; }

function thai_short_date(string $d): string
{
    static $m = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    $p = explode('-', $d);
    if (count($p) !== 3) { return $d; }
    return (int)$p[2] . ' ' . $m[(int)$p[1]] . ' ' . ((int)$p[0] + 543);
}

/** ตรวจสลิปด้วย AJAX (เรียกจากหน้าฟอร์มทันทีที่อ่าน QR ได้) — ตอบเป็น JSON แล้วจบ */
function admin_verify_ajax(mysqli $conn, array $in): void
{
    header('Content-Type: application/json; charset=utf-8');
    $out = ['ok' => false, 'message' => 'คำสั่งไม่ถูกต้อง'];
    $tok = (string)($in['csrf_token'] ?? '');
    if ($tok === '' || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), $tok)) {
        $out['message'] = 'เซสชันหมดอายุ กรุณารีเฟรชหน้าแล้วลองใหม่';
    } else {
        try {
            $p = budget_slip_parse_qr((string)($in['slip_qr'] ?? ''));
            if ($p === null) {
                $out['message'] = 'ไม่พบ QR ตรวจสอบสลิปโอนเงินในรูปนี้';
            } elseif (budget_slip_ref_used($conn, $p['ref'], (int)($in['id'] ?? 0))) {
                $out['message'] = 'สลิปนี้ถูกบันทึกในรายการอื่นแล้ว';
            } else {
                $res = $_SESSION['slip_cache'][$p['ref']] ?? budget_slip_verify($p);
                if (!empty($res['ok'])) { $_SESSION['slip_cache'][$p['ref']] = $res; }
                $out = ['ok' => !empty($res['ok']), 'message' => (string)$res['message'], 'info' => $res['info'] ?? null];
            }
        } catch (Throwable $e) {
            error_log('admin_budget verify: ' . $e->getMessage());
            // หน้านี้เป็นของแอดมิน จึงแสดงสาเหตุจริงเพื่อให้แก้ปัญหาได้ง่าย
            $out['message'] = 'ตรวจสลิปไม่สำเร็จ: ' . get_class($e) . ' — ' . mb_substr($e->getMessage(), 0, 250)
                . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
        }
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ===================== การทำงานของแอดมิน ===================== */
function admin_post(mysqli $conn, array $in, string $by): array
{
    $tok = (string)($in['csrf_token'] ?? '');
    if ($tok === '' || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), $tok)) {
        return admin_fail('เซสชันหมดอายุ กรุณารีเฟรชหน้าแล้วลองใหม่');
    }

    try {
        switch ((string)($in['action'] ?? '')) {
            case 'save':
                [$d, $err] = budget_validate($in);
                if ($d === null) {
                    $_SESSION['budget_old'] = $in;   // เก็บค่าเดิมไว้เติมฟอร์มให้ไม่ต้องกรอกใหม่
                    return admin_fail($err);
                }
                $id = (int)($in['id'] ?? 0);

                /* ---- สลิป: ตรวจกับ KBank (ถ้ามี QR) ---- */
                $sl = null;                       // null = ไม่แตะข้อมูลสลิปเดิม
                $qr = trim((string)($in['slip_qr'] ?? ''));
                if ($qr !== '') {
                    $p = budget_slip_parse_qr($qr);
                    if ($p === null) {
                        $_SESSION['budget_old'] = $in;
                        return admin_fail('อ่านข้อมูล QR บนสลิปไม่ถูกต้อง ลองเลือกรูปสลิปใหม่');
                    }
                    if (budget_slip_ref_used($conn, $p['ref'], $id)) {
                        $_SESSION['budget_old'] = $in;
                        return admin_fail('สลิปนี้ถูกบันทึกในรายการอื่นแล้ว (เลขอ้างอิง ' . $p['ref'] . ')');
                    }
                    $res = $_SESSION['slip_cache'][$p['ref']] ?? budget_slip_verify($p);
                    if (empty($res['ok'])) {
                        $_SESSION['budget_old'] = $in;
                        return admin_fail((string)$res['message']);
                    }
                    $_SESSION['slip_cache'][$p['ref']] = $res;
                    $sa = (float)($res['info']['amount'] ?? 0);
                    if ($sa > 0 && abs($sa - $d['amount']) > 0.004) {
                        $_SESSION['budget_old'] = $in;
                        return admin_fail('ยอดในฟอร์ม ฿' . number_format($d['amount'], 2) . ' ไม่ตรงกับยอดในสลิป ฿' . number_format($sa, 2));
                    }
                    $sl = [
                        'ref'      => $p['ref'],
                        'verified' => 1,
                        'info'     => json_encode($res['info'], JSON_UNESCAPED_UNICODE),
                        'raw'      => (string)$res['raw'],
                        'at'       => date('Y-m-d H:i:s'),
                    ];
                }

                /* ---- สลิป: เก็บรูป ---- */
                $newFile = null;
                if (!empty($_FILES['slip']) && (int)($_FILES['slip']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    [$newFile, $ferr] = budget_slip_store($_FILES['slip']);
                    if ($newFile === null) {
                        $_SESSION['budget_old'] = $in;
                        return admin_fail((string)$ferr);
                    }
                    if ($sl === null) {   // เปลี่ยนรูปโดยไม่มีผลตรวจ → ล้างผลตรวจเก่า (ไม่ตรงกับรูปใหม่แล้ว)
                        $sl = ['ref' => null, 'verified' => 0, 'info' => null, 'raw' => null, 'at' => null];
                    }
                }

                $oldFile = null;
                try {
                    if ($id > 0) {
                        $q = $conn->prepare('SELECT slip_file FROM budget_entries WHERE id = ?');
                        $q->bind_param('i', $id);
                        $q->execute();
                        $oldFile = ($q->get_result()->fetch_assoc()['slip_file'] ?? null);
                        $q->close();

                        $set = "entry_type = ?, entry_date = ?, category = ?, title = ?, amount = ?, doc_ref = NULLIF(?, ''), note = NULLIF(?, '')";
                        $types = 'ssssdss';
                        $vals = [$d['type'], $d['date'], $d['category'], $d['title'], $d['amount'], $d['ref'], $d['note']];
                        if ($sl !== null) {
                            $set .= ', slip_ref = ?, slip_verified = ?, slip_info = ?, slip_raw = ?, slip_at = ?';
                            $types .= 'sisss';
                            array_push($vals, $sl['ref'], $sl['verified'], $sl['info'], $sl['raw'], $sl['at']);
                        }
                        if ($newFile !== null) {
                            $set .= ', slip_file = ?';
                            $types .= 's';
                            $vals[] = $newFile;
                        }
                        $types .= 'i';
                        $vals[] = $id;
                        $st = $conn->prepare("UPDATE budget_entries SET $set WHERE id = ?");
                        $st->bind_param($types, ...$vals);
                        $st->execute();
                        $st->close();
                        if ($newFile !== null && $oldFile && $oldFile !== $newFile) { budget_slip_delete($oldFile); }
                        if ($sl !== null && $sl['ref']) { unset($_SESSION['slip_cache'][$sl['ref']]); }
                        return admin_ok('แก้ไขรายการแล้ว');
                    }

                    $st = $conn->prepare(
                        "INSERT INTO budget_entries
                            (entry_type, entry_date, category, title, amount, doc_ref, note, created_by,
                             slip_file, slip_ref, slip_verified, slip_info, slip_raw, slip_at)
                         VALUES (?, ?, ?, ?, ?, NULLIF(?, ''), NULLIF(?, ''), ?, ?, ?, ?, ?, ?, ?)"
                    );
                    $sv = $sl['verified'] ?? 0;
                    $sr = $sl['ref'] ?? null;
                    $si = $sl['info'] ?? null;
                    $sw = $sl['raw'] ?? null;
                    $sa2 = $sl['at'] ?? null;
                    $st->bind_param('ssssdsssssisss', $d['type'], $d['date'], $d['category'], $d['title'], $d['amount'],
                        $d['ref'], $d['note'], $by, $newFile, $sr, $sv, $si, $sw, $sa2);
                    $st->execute();
                    $st->close();
                    if ($sr) { unset($_SESSION['slip_cache'][$sr]); }
                    return admin_ok($d['type'] === 'income' ? 'บันทึกงบที่ได้รับแล้ว' : 'บันทึกรายการเบิกจ่ายแล้ว');
                } catch (Throwable $e) {
                    if ($newFile !== null) { budget_slip_delete($newFile); }   // DB ไม่สำเร็จ → ไม่ทิ้งไฟล์ค้าง
                    if ($e instanceof mysqli_sql_exception && (int)$e->getCode() === 1062) {
                        $_SESSION['budget_old'] = $in;
                        return admin_fail('สลิปนี้ถูกบันทึกในรายการอื่นแล้ว');
                    }
                    throw $e;
                }

            case 'delete':
                $id = (int)($in['id'] ?? 0);
                if ($id <= 0) { return admin_fail('ไม่พบรายการที่จะลบ'); }
                $q = $conn->prepare('SELECT slip_file FROM budget_entries WHERE id = ?');
                $q->bind_param('i', $id);
                $q->execute();
                $oldFile = ($q->get_result()->fetch_assoc()['slip_file'] ?? null);
                $q->close();
                $st = $conn->prepare('DELETE FROM budget_entries WHERE id = ?');
                $st->bind_param('i', $id);
                $st->execute();
                $st->close();
                budget_slip_delete($oldFile);
                return admin_ok('ลบรายการแล้ว');
        }
    } catch (Throwable $e) {
        error_log('admin_budget: ' . $e->getMessage());
        return admin_fail('บันทึกไม่สำเร็จ: ' . mb_substr($e->getMessage(), 0, 250) . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }
    return admin_fail('คำสั่งไม่ถูกต้อง');
}

try {
    budget_ensure_table($conn);
} catch (Throwable $e) {
    error_log('admin_budget ensure: ' . $e->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'verify_slip') { admin_verify_ajax($conn, $_POST); }
    $_SESSION['flash_budget'] = admin_post($conn, $_POST, $admin);
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}
$flash = $_SESSION['flash_budget'] ?? null;
unset($_SESSION['flash_budget']);
$old = $_SESSION['budget_old'] ?? null;
unset($_SESSION['budget_old']);

/* ===================== ข้อมูลสำหรับแสดงผล ===================== */
$entries    = [];
$cats       = [];
$totals     = ['income' => 0, 'expense' => 0, 'remaining' => 0];
$load_error = false;
try {
    $entries = budget_fetch($conn, 500, '../budget_slip.php?id=');
    $cats    = budget_categories($conn);
    $totals  = budget_totals($entries);
} catch (Throwable $e) {
    error_log('admin_budget load: ' . $e->getMessage());
    $load_error = true;
}

// ฟอร์ม: โหมดแก้ไข (?edit=ID) หรือค่าเดิมหลังกรอกผิด หรือค่าเริ่มต้น
$form = ['id' => 0, 'type' => 'expense', 'date' => date('Y-m-d'), 'category' => '', 'title' => '', 'amount' => '', 'ref' => '', 'note' => '', 'slip' => null];
$editing = false;
$edit_id = (int)($_GET['edit'] ?? 0);
if ($edit_id > 0) {
    foreach ($entries as $e) {
        if ($e['id'] === $edit_id) {
            $form = [
                'id' => $e['id'], 'type' => $e['type'], 'date' => $e['date'], 'category' => $e['category'],
                'title' => $e['title'], 'amount' => rtrim(rtrim(number_format($e['amount'], 2, '.', ''), '0'), '.'),
                'ref' => $e['ref'], 'note' => $e['note'], 'slip' => $e['slip'],
            ];
            $editing = true;
            break;
        }
    }
}
if ($old) {
    $form = [
        'id' => (int)($old['id'] ?? 0),
        'type' => (($old['entry_type'] ?? '') === 'income') ? 'income' : 'expense',
        'date' => (string)($old['entry_date'] ?? $form['date']),
        'category' => (string)($old['category'] ?? ''),
        'title' => (string)($old['title'] ?? ''),
        'amount' => (string)($old['amount'] ?? ''),
        'ref' => (string)($old['doc_ref'] ?? ''),
        'note' => (string)($old['note'] ?? ''),
        'slip' => null,
    ];
    $editing = $form['id'] > 0;
    if ($editing) {   // กลับมาแก้ไขหลังกรอกผิด: ดึงสลิปเดิมของรายการมาแสดง
        foreach ($entries as $e) { if ($e['id'] === $form['id']) { $form['slip'] = $e['slip']; break; } }
    }
}
header('Cache-Control: no-cache, no-store, must-revalidate');
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#503896">
  <title>จัดการงบประมาณรุ่น - MTTS Admin</title>
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet"/>
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet"/>
  <style>
    :root{--primary:#503896;--primary-dark:#3d2b78;--bg:#f2f3f8;--ink:#1c1b29;--mute:#6b7280;--line:#eef0f5;--ok:#15803d;--bad:#b91c1c;--g:16px;--st:env(safe-area-inset-top,0px);--sb:env(safe-area-inset-bottom,0px);--shadow:0 1px 2px rgba(20,20,43,.04),0 2px 8px rgba(20,20,43,.04)}
    *{box-sizing:border-box;-webkit-tap-highlight-color:transparent;margin:0;padding:0}
    html{-webkit-text-size-adjust:100%}
    body{font-family:'Prompt',sans-serif;background:#d9dce6;color:var(--ink);display:flex;justify-content:center;min-height:100vh;-webkit-font-smoothing:antialiased}
    .app{width:100%;max-width:680px;min-height:100vh;background:var(--bg);padding-bottom:calc(32px + var(--sb))}
    @media(min-width:681px){.app{box-shadow:0 0 40px rgba(15,23,42,.14)}}

    .top{position:sticky;top:0;z-index:40;display:flex;align-items:center;gap:12px;padding:calc(10px + var(--st)) var(--g) 10px;background:rgba(80,56,150,.94);-webkit-backdrop-filter:saturate(180%) blur(14px);backdrop-filter:saturate(180%) blur(14px);color:#fff}
    .back{display:flex;align-items:center;justify-content:center;flex:none;width:40px;height:40px;border-radius:50%;background:rgba(255,255,255,.16);color:#fff;font-size:1.05rem;text-decoration:none}
    .top .ttl{flex:1;min-width:0}
    .top h1{font-size:1.05rem;font-weight:600;line-height:1.25}
    .top p{font-size:.72rem;opacity:.8}
    .top .view{flex:none;display:inline-flex;align-items:center;gap:6px;padding:8px 12px;border-radius:20px;background:rgba(255,255,255,.16);color:#fff;font-size:.76rem;font-weight:500;text-decoration:none}

    .label{margin:20px calc(var(--g) + 4px) 8px;font-size:.8rem;font-weight:600;letter-spacing:.02em;color:var(--mute)}
    .card{margin:0 var(--g) 14px;padding:16px;border-radius:20px;background:#fff;box-shadow:var(--shadow)}
    .flash{display:flex;align-items:flex-start;gap:10px;margin:16px var(--g) 0;padding:13px 14px;border-radius:16px;font-size:.88rem;font-weight:500;line-height:1.45}
    .flash.ok{background:#dcfce7;color:#166534}
    .flash.bad{background:#fee2e2;color:#991b1b}

    .stats{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin:16px var(--g) 0}
    .stat{padding:12px;border-radius:16px;background:#fff;box-shadow:var(--shadow)}
    .stat span{display:block;font-size:.7rem;color:var(--mute)}
    .stat b{display:block;margin-top:2px;font-size:.98rem;font-weight:700;word-break:break-all}
    .stat.neg b{color:var(--bad)}

    .field{margin-bottom:14px}
    .field>label,.field>.lbl{display:block;margin-bottom:6px;font-size:.78rem;font-weight:600;color:var(--mute)}
    .input,textarea.input{width:100%;min-height:46px;padding:0 14px;border:2px solid transparent;border-radius:12px;background:#eef0f6;font-family:inherit;font-size:.95rem;color:var(--ink);outline:none;transition:border-color .15s,background .15s}
    textarea.input{padding:10px 14px;min-height:72px;resize:vertical;line-height:1.5}
    .input:focus{border-color:var(--primary);background:#fff}
    .row2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    @media(max-width:480px){.row2{grid-template-columns:1fr}}
    .seg{display:flex;gap:8px}
    .seg label{flex:1;display:flex;align-items:center;justify-content:center;gap:6px;padding:11px 8px;border:2px solid transparent;border-radius:12px;background:#eef0f6;font-size:.88rem;font-weight:500;color:var(--ink);cursor:pointer;transition:.15s}
    .seg input{display:none}
    .seg label:has(input:checked){border-color:var(--primary);background:#efeaf9;color:var(--primary);font-weight:600}
    .hint{margin-top:6px;font-size:.74rem;color:var(--mute);line-height:1.5}
    .req{color:#ef4444}

    .btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:46px;padding:0 18px;border:0;border-radius:12px;font-family:inherit;font-size:.9rem;font-weight:600;cursor:pointer;text-decoration:none;transition:transform .1s,background .15s}
    .btn:active{transform:scale(.97)}
    .btn-primary{background:var(--primary);color:#fff}
    .btn-primary:hover{background:var(--primary-dark)}
    .btn-block{width:100%}
    .btn-gray{background:#eef0f6;color:var(--ink)}
    .btn-danger{background:#fee2e2;color:var(--bad)}
    .btn-sm{min-height:36px;padding:0 12px;font-size:.78rem}
    .formbtns{display:flex;gap:10px}
    .formbtns .btn-primary{flex:1}

    .search{position:relative;margin-bottom:6px}
    .search i{position:absolute;left:14px;top:50%;transform:translateY(-50%);color:#9aa0b4;font-size:.85rem;pointer-events:none}
    .search .input{padding-left:38px}
    .item{padding:13px 0;border-top:1px solid var(--line)}
    .item:first-of-type{border-top:0}
    .item .l1{display:flex;gap:10px;align-items:flex-start;justify-content:space-between}
    .item .t{flex:1;min-width:0;font-size:.92rem;font-weight:500;line-height:1.4;word-break:break-word}
    .item .a{flex:none;font-size:.95rem;font-weight:700;white-space:nowrap}
    .item .a.in{color:var(--ok)}
    .item .meta{display:flex;flex-wrap:wrap;gap:4px 8px;margin-top:4px;font-size:.74rem;color:var(--mute)}
    .tag{padding:1px 8px;border-radius:10px;background:#f1f2f8;color:#4b5563;font-size:.7rem}
    .tag.in{background:#dcfce7;color:#166534}
    .item .acts{display:flex;gap:8px;margin-top:10px}
    .item .acts form{display:inline}
    .none{padding:22px 10px;text-align:center;font-size:.85rem;color:var(--mute)}

    /* สลิป */
    .slipbox{margin-bottom:14px;padding:14px;border:2px dashed #cfc7ea;border-radius:16px;background:#faf8ff}
    .slipbox .pick{display:flex;align-items:center;gap:12px}
    .slipbox .pick .ic{flex:none;display:grid;place-items:center;width:44px;height:44px;border-radius:12px;background:#efeaf9;color:var(--primary);font-size:1.1rem}
    .slipbox .pick .tx{flex:1;min-width:0;font-size:.82rem;line-height:1.4;color:var(--mute)}
    .slipbox .pick .tx b{display:block;font-size:.9rem;color:var(--ink);font-weight:600}
    .slipbox input[type=file]{display:none}
    .slipst{display:none;margin-top:12px;padding:11px 12px;border-radius:12px;font-size:.82rem;line-height:1.5}
    .slipst.show{display:block}
    .slipst.load{background:#eef2ff;color:#3730a3}
    .slipst.good{background:#dcfce7;color:#166534}
    .slipst.warn{background:#fef3c7;color:#92400e}
    .slipst.err{background:#fee2e2;color:#991b1b}
    .slipst .kv{display:flex;justify-content:space-between;gap:10px;margin-top:4px;font-size:.78rem}
    .slipst .kv span{opacity:.8}
    .slipst .kv b{text-align:right;font-weight:600;word-break:break-word}
    .slipst .lnk{margin-top:8px;padding:0;border:0;background:none;font-family:inherit;font-size:.76rem;color:inherit;text-decoration:underline;cursor:pointer}
    .slipimg{display:none;margin-top:12px}
    .slipimg.show{display:block}
    .slipimg img{display:block;max-width:100%;max-height:260px;margin:0 auto;border-radius:12px;border:1px solid var(--line)}
    .tag.ver{background:#dcfce7;color:#166534}
    .tag.att{background:#fef3c7;color:#92400e}
    .meta a{color:var(--primary);text-decoration:none;font-weight:500}
    [hidden]{display:none!important}
    @media(prefers-reduced-motion:reduce){*{transition:none!important;animation:none!important}}
  </style>
</head>
<body>
<div class="app">

  <header class="top">
    <a href="admin_main.php" class="back" aria-label="กลับเมนูแอดมิน"><i class="fas fa-chevron-left"></i></a>
    <div class="ttl">
      <h1>จัดการงบประมาณรุ่น</h1>
      <p>ทั้งหมด <?= count($entries) ?> รายการ</p>
    </div>
    <a href="../budget.php" class="view"><i class="fas fa-eye"></i>หน้านักเรียน</a>
  </header>

  <?php if ($flash): ?>
    <div class="flash <?= !empty($flash['ok']) ? 'ok' : 'bad' ?>">
      <i class="fas <?= !empty($flash['ok']) ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
      <span><?= h($flash['message'] ?? '') ?></span>
    </div>
  <?php endif; ?>
  <?php if ($load_error): ?>
    <div class="flash bad"><i class="fas fa-circle-exclamation"></i><span>โหลดข้อมูลไม่สำเร็จ กรุณารีเฟรชหน้านี้</span></div>
  <?php endif; ?>

  <div class="stats">
    <div class="stat"><span>งบรวม</span><b>฿<?= number_format($totals['income'], 2) ?></b></div>
    <div class="stat"><span>ใช้ไป</span><b>฿<?= number_format($totals['expense'], 2) ?></b></div>
    <div class="stat<?= $totals['remaining'] < 0 ? ' neg' : '' ?>"><span>คงเหลือ</span><b><?= $totals['remaining'] < 0 ? '−' : '' ?>฿<?= number_format(abs($totals['remaining']), 2) ?></b></div>
  </div>

  <!-- ฟอร์มบันทึก / แก้ไข -->
  <div class="label" id="formTop"><?= $editing ? 'แก้ไขรายการ' : 'เพิ่มรายการ' ?></div>
  <form class="card" id="entryForm" method="post" action="" enctype="multipart/form-data" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">

    <div class="field">
      <div class="lbl">ประเภท</div>
      <div class="seg">
        <label><input type="radio" name="entry_type" value="expense" <?= $form['type'] === 'expense' ? 'checked' : '' ?>><i class="fas fa-receipt"></i> เบิกจ่าย</label>
        <label><input type="radio" name="entry_type" value="income" <?= $form['type'] === 'income' ? 'checked' : '' ?>><i class="fas fa-arrow-down"></i> ได้รับงบ</label>
      </div>
    </div>

    <div class="slipbox">
      <input type="hidden" name="slip_qr" id="slipQr" value="">
      <label class="pick" for="slipFile" style="cursor:pointer">
        <span class="ic"><i class="fas fa-file-invoice-dollar"></i></span>
        <span class="tx"><b>แนบสลิปโอนเงิน</b>เลือกรูปสลิป K PLUS / ธนาคารอื่น ระบบอ่าน QR แล้วตรวจกับ KBank และกรอกยอด วันที่ ให้อัตโนมัติ</span>
        <span class="btn btn-gray btn-sm"><i class="fas fa-image"></i> เลือกรูป</span>
      </label>
      <input type="file" id="slipFile" name="slip" accept="image/jpeg,image/png,image/webp">
      <div class="slipst" id="slipSt" role="status" aria-live="polite"></div>
      <div class="slipimg<?= (!empty($form['slip']['img'])) ? ' show' : '' ?>" id="slipImgBox">
        <?php if (!empty($form['slip']['img'])): ?>
          <a href="<?= h($form['slip']['img']) ?>" target="_blank" rel="noopener"><img id="slipImg" src="<?= h($form['slip']['img']) ?>" alt="สลิปที่แนบไว้"></a>
          <div class="hint" style="text-align:center">สลิปที่แนบไว้เดิม<?= !empty($form['slip']['verified']) ? ' (ตรวจกับ KBank แล้ว)' : '' ?> — เลือกรูปใหม่เพื่อแทนที่</div>
        <?php else: ?>
          <img id="slipImg" src="" alt="ตัวอย่างสลิป">
        <?php endif; ?>
      </div>
    </div>

    <div class="field">
      <label for="f_title">รายการ <span class="req">*</span></label>
      <input class="input" id="f_title" name="title" maxlength="200" required value="<?= h($form['title']) ?>" placeholder="เช่น ค่าเช่าเต็นท์กิจกรรมกีฬาสี">
    </div>

    <div class="row2">
      <div class="field">
        <label for="f_amount">จำนวนเงิน (บาท) <span class="req">*</span></label>
        <input class="input" id="f_amount" name="amount" inputmode="decimal" required value="<?= h($form['amount']) ?>" placeholder="เช่น 1500 หรือ 1500.50">
      </div>
      <div class="field">
        <label for="f_date">วันที่ <span class="req">*</span></label>
        <input class="input" type="date" id="f_date" name="entry_date" required value="<?= h($form['date']) ?>">
      </div>
    </div>

    <div class="field">
      <label for="f_cat">หมวด</label>
      <input class="input" id="f_cat" name="category" maxlength="80" list="catList" value="<?= h($form['category']) ?>" placeholder="เลือกหมวดเดิมหรือพิมพ์หมวดใหม่">
      <datalist id="catList">
        <?php foreach ($cats as $c): ?><option value="<?= h($c) ?>"><?php endforeach; ?>
      </datalist>
      <div class="hint">ถ้าเว้นว่าง ระบบจะใส่ “อื่นๆ” (เบิกจ่าย) หรือ “งบที่ได้รับ” (ได้รับงบ) ให้ — พิมพ์ชื่อหมวดให้ตรงกันเพื่อให้กราฟรวมเป็นหมวดเดียว</div>
    </div>

    <div class="field">
      <label for="f_ref">เลขที่เอกสาร / ใบเบิก</label>
      <input class="input" id="f_ref" name="doc_ref" maxlength="100" value="<?= h($form['ref']) ?>">
    </div>

    <div class="field">
      <label for="f_note">หมายเหตุ</label>
      <textarea class="input" id="f_note" name="note" maxlength="500"><?= h($form['note']) ?></textarea>
      <div class="hint">นักเรียนทุกคนมองเห็นหมายเหตุนี้ในหน้างบประมาณ</div>
    </div>

    <div class="formbtns">
      <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> <?= $editing ? 'บันทึกการแก้ไข' : 'บันทึกรายการ' ?></button>
      <?php if ($editing): ?><a href="<?= h(strtok($_SERVER['REQUEST_URI'], '?')) ?>" class="btn btn-gray">ยกเลิก</a><?php endif; ?>
    </div>
  </form>

  <!-- รายการทั้งหมด -->
  <div class="label">รายการทั้งหมด</div>
  <div class="card">
    <div class="search">
      <i class="fas fa-magnifying-glass"></i>
      <input class="input" type="search" id="q" placeholder="ค้นหารายการ หมวด หรือเลขที่เอกสาร" aria-label="ค้นหารายการ">
    </div>
    <div id="items">
      <?php foreach ($entries as $e): $in = $e['type'] === 'income'; ?>
        <div class="item" data-s="<?= h(mb_strtolower($e['title'] . ' ' . $e['category'] . ' ' . $e['ref'])) ?>">
          <div class="l1">
            <div class="t"><?= h($e['title']) ?></div>
            <div class="a<?= $in ? ' in' : '' ?>"><?= $in ? '+' : '−' ?>฿<?= number_format($e['amount'], 2) ?></div>
          </div>
          <div class="meta">
            <span><?= h(thai_short_date($e['date'])) ?></span>
            <span class="tag<?= $in ? ' in' : '' ?>"><?= $in ? 'ได้รับงบ' : 'เบิกจ่าย' ?></span>
            <?php if ($e['category'] !== ''): ?><span class="tag"><?= h($e['category']) ?></span><?php endif; ?>
            <?php if ($e['ref'] !== ''): ?><span>เลขที่ <?= h($e['ref']) ?></span><?php endif; ?>
            <?php if (!empty($e['slip'])): ?>
              <span class="tag <?= !empty($e['slip']['verified']) ? 'ver' : 'att' ?>"><i class="fas <?= !empty($e['slip']['verified']) ? 'fa-circle-check' : 'fa-paperclip' ?>"></i> <?= !empty($e['slip']['verified']) ? 'สลิปตรวจแล้ว' : 'แนบสลิป' ?></span>
              <?php if (!empty($e['slip']['img'])): ?><a href="<?= h($e['slip']['img']) ?>" target="_blank" rel="noopener">ดูสลิป</a><?php endif; ?>
            <?php endif; ?>
          </div>
          <div class="acts">
            <a class="btn btn-gray btn-sm" href="?edit=<?= (int)$e['id'] ?>#formTop"><i class="fas fa-pen"></i> แก้ไข</a>
            <form method="post" action="" onsubmit="return confirm('ลบรายการนี้? การลบไม่สามารถย้อนกลับได้');">
              <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
              <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-trash"></i> ลบ</button>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="none" id="noItems" <?= $entries ? 'hidden' : '' ?>><?= $entries ? 'ไม่พบรายการที่ค้นหา' : 'ยังไม่มีรายการ เริ่มจากบันทึก “ได้รับงบ” ก่อนเพื่อให้มียอดงบรวม' ?></div>
    <?php if (count($entries) >= 500): ?><div class="hint" style="text-align:center">แสดง 500 รายการล่าสุด</div><?php endif; ?>
  </div>

</div>

<script>
window.jsqrReady = new Promise(function (ok) {
  var urls = ['https://cdnjs.cloudflare.com/ajax/libs/jsQR/1.4.0/jsQR.min.js', 'https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js'];
  (function next(i) {
    if (window.jsQR) return ok(true);
    if (i >= urls.length) return ok(false);
    var sc = document.createElement('script');
    sc.src = urls[i];
    sc.onload = function () { window.jsQR ? ok(true) : next(i + 1); };
    sc.onerror = function () { next(i + 1); };
    document.head.appendChild(sc);
  })(0);
});
</script>
<script>
(function () {
  var CSRF = <?= json_encode($csrf) ?>;
  var EDIT_ID = <?= (int)$form['id'] ?>;
  var file = document.getElementById('slipFile');
  var qrIn = document.getElementById('slipQr');
  var st = document.getElementById('slipSt');
  var box = document.getElementById('slipImgBox');
  var form = document.getElementById('entryForm');
  var seq = 0;

  function $(id) { return document.getElementById(id); }
  function money(n) { return Number(n).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function show(kind, html) { st.className = 'slipst show ' + kind; st.innerHTML = html; }
  function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
  function kv(a, b) { return b ? '<div class="kv"><span>' + esc(a) + '</span><b>' + esc(b) + '</b></div>' : ''; }

  function loadImage(f) {
    return new Promise(function (ok, no) {
      var url = URL.createObjectURL(f), im = new Image();
      im.onload = function () { ok({ img: im, url: url }); };
      im.onerror = function () { URL.revokeObjectURL(url); no(new Error('load')); };
      im.src = url;
    });
  }

  /* อ่าน QR: QR บนสลิปมักเล็กและอยู่มุมล่าง จึงลองตัดบริเวณ + ขยายภาพหลายแบบ */
  function decode(im) {
    var W = im.naturalWidth, H = im.naturalHeight;
    var regions = [[0, 0, 1, 1], [0, 0.5, 1, 0.5], [0.4, 0.55, 0.6, 0.45], [0.5, 0.7, 0.5, 0.3], [0, 0, 1, 0.5]];
    var ks = [1, 2, 0.6, 3];
    for (var i = 0; i < regions.length; i++) {
      for (var j = 0; j < ks.length; j++) {
        var r = regions[i], sw = W * r[2], sh = H * r[3];
        var w = Math.round(sw * ks[j]), h = Math.round(sh * ks[j]);
        var m = Math.max(w, h);
        if (m < 200) continue;
        if (m > 2400) { w = Math.round(w * 2400 / m); h = Math.round(h * 2400 / m); }
        var c = document.createElement('canvas'); c.width = w; c.height = h;
        var x = c.getContext('2d', { willReadFrequently: true });
        x.fillStyle = '#fff'; x.fillRect(0, 0, w, h);
        x.drawImage(im, W * r[0], H * r[1], sw, sh, 0, 0, w, h);
        var d = x.getImageData(0, 0, w, h);
        var q = window.jsQR && jsQR(d.data, w, h, { inversionAttempts: 'attemptBoth' });
        if (q && q.data) return q.data;
        // ลองอีกรอบแบบขาว-ดำคมชัด (ช่วยกรณีพื้นหลังสลิปเป็นไล่สี/ภาพเบลอ)
        var px = d.data;
        for (var t = 0; t < px.length; t += 4) {
          var v = (px[t] * 0.299 + px[t + 1] * 0.587 + px[t + 2] * 0.114) < 140 ? 0 : 255;
          px[t] = px[t + 1] = px[t + 2] = v;
        }
        q = window.jsQR && jsQR(px, w, h, { inversionAttempts: 'dontInvert' });
        if (q && q.data) return q.data;
      }
    }
    return '';
  }

  /* ใช้ตัวอ่านของเบราว์เซอร์ (BarcodeDetector) ก่อนถ้ามี แล้วค่อย fallback ไป jsQR */
  function decodeAsync(im) {
    var p = Promise.resolve('');
    if (window.BarcodeDetector) {
      try {
        p = new BarcodeDetector({ formats: ['qr_code'] }).detect(im)
          .then(function (r) { return r && r.length ? r[0].rawValue : ''; })
          .catch(function () { return ''; });
      } catch (e) { p = Promise.resolve(''); }
    }
    return p.then(function (v) { return v || window.jsqrReady.then(function () { return decode(im); }); });
  }

  /* ย่อรูปใหญ่ก่อนอัปโหลด (ฟรีโฮสต์มักจำกัดขนาดไฟล์) */
  function shrink(im, f) {
    if (f.size <= 1500000) return Promise.resolve();
    return new Promise(function (ok) {
      var k = Math.min(1, 1800 / Math.max(im.naturalWidth, im.naturalHeight));
      var c = document.createElement('canvas');
      c.width = Math.round(im.naturalWidth * k); c.height = Math.round(im.naturalHeight * k);
      c.getContext('2d').drawImage(im, 0, 0, c.width, c.height);
      c.toBlob(function (b) {
        try {
          if (b) { var dt = new DataTransfer(); dt.items.add(new File([b], 'slip.jpg', { type: 'image/jpeg' })); file.files = dt.files; }
        } catch (e) { /* เบราว์เซอร์ไม่รองรับ ใช้ไฟล์เดิม */ }
        ok();
      }, 'image/jpeg', 0.88);
    });
  }

  function fill(info) {
    var amt = $('f_amount'), dt = $('f_date'), ti = $('f_title'), rf = $('f_ref'), nt = $('f_note');
    if (info.amount > 0) amt.value = String(info.amount);
    if (info.date) dt.value = info.date;
    if (!ti.value.trim() && info.receiver_name) ti.value = 'โอนให้ ' + info.receiver_name;
    if (!rf.value.trim() && info.trans_ref) rf.value = info.trans_ref;
    if (!nt.value.trim() && info.sender_name) nt.value = 'ผู้โอน: ' + info.sender_name + (info.time ? ' เวลา ' + info.time + ' น.' : '');
  }

  function verify(payload, mine) {
    show('load', '<i class="fas fa-spinner fa-spin"></i> กำลังตรวจสลิปกับ KBank…');
    var fd = new FormData();
    fd.append('csrf_token', CSRF); fd.append('action', 'verify_slip');
    fd.append('slip_qr', payload); fd.append('id', String(EDIT_ID));
    fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (mine !== seq) return;
        if (j.ok && j.info) {
          var i = j.info;
          fill(i);
          show('good',
            '<b><i class="fas fa-circle-check"></i> สลิปถูกต้อง ธนาคารยืนยันแล้ว</b>' +
            kv('จำนวนเงิน', '฿' + money(i.amount)) +
            kv('ผู้โอน', i.sender_name + (i.bank_from_name ? ' (' + i.bank_from_name + ')' : '')) +
            kv('ผู้รับ', i.receiver_name + (i.bank_to_name ? ' (' + i.bank_to_name + ')' : '')) +
            kv('วันเวลา', (i.date || '') + (i.time ? ' ' + i.time + ' น.' : '')) +
            kv('เลขอ้างอิง', i.trans_ref) +
            '<div class="hint" style="color:inherit;opacity:.8">เติมยอด วันที่ และรายการให้แล้ว ตรวจแก้ได้ก่อนกดบันทึก — ยอดต้องตรงกับสลิป</div>');
        } else {
          qrIn.value = '';
          show('err', '<b><i class="fas fa-circle-exclamation"></i> ตรวจสลิปไม่ผ่าน</b><br>' + esc(j.message || 'เกิดข้อผิดพลาด') +
            '<br><button type="button" class="lnk" id="slipRetry">ลองตรวจอีกครั้ง</button> · <button type="button" class="lnk" id="slipKeep">แนบรูปอย่างเดียว (ไม่ตรวจ)</button>');
          $('slipRetry').onclick = function () { qrIn.value = payload; verify(payload, ++seq); };
          $('slipKeep').onclick = function () { show('warn', 'แนบรูปสลิปอย่างเดียว — จะไม่มีเครื่องหมายตรวจสอบกับธนาคาร และต้องกรอกยอดเอง'); };
        }
      })
      .catch(function () {
        if (mine !== seq) return;
        qrIn.value = '';
        show('err', 'เชื่อมต่อเซิร์ฟเวอร์ไม่ได้ ลองใหม่อีกครั้ง');
      });
  }

  file.addEventListener('change', function () {
    var f = file.files && file.files[0];
    var mine = ++seq;
    qrIn.value = '';
    if (!f) { st.className = 'slipst'; return; }
    show('load', '<i class="fas fa-spinner fa-spin"></i> กำลังอ่าน QR บนสลิป…');
    loadImage(f).then(function (o) {
      if (mine !== seq) return;
      box.classList.add('show');
      box.innerHTML = '<img id="slipImg" alt="ตัวอย่างสลิป">';   // แทนรูปเดิม (ถ้ามี) ด้วยตัวอย่างรูปใหม่
      $('slipImg').src = o.url;
      return decodeAsync(o.img).catch(function () { return ''; }).then(function (payload) {
       return shrink(o.img, f).then(function () {
        if (mine !== seq) return;
        if (!payload) {
          show('warn', '<b>ไม่พบ QR บนสลิป</b><br>ใช้รูปสลิปต้นฉบับที่บันทึกจากแอปธนาคาร (ไม่ใช่ภาพแคปหน้าจอที่ย่อมาแล้ว) และให้เห็น QR ชัดเจน — หรือบันทึกต่อได้โดยแนบรูปอย่างเดียว (ไม่ตรวจกับธนาคาร และต้องกรอกยอดเอง)' +
            '<div class="hint" style="color:inherit;opacity:.75">ข้อมูลตรวจสอบ: รูป ' + o.img.naturalWidth + '×' + o.img.naturalHeight +
            ' px · ตัวอ่าน QR ' + (window.jsQR ? 'โหลดแล้ว' : 'โหลดไม่สำเร็จ (เช็กอินเทอร์เน็ต/CDN)') + '</div>');
          return;
        }
        qrIn.value = payload;
        verify(payload, mine);
       });
      });
    }).catch(function () {
      if (mine === seq) show('err', 'เปิดรูปนี้ไม่ได้ กรุณาเลือกไฟล์ JPG, PNG หรือ WEBP');
    });
  });

  form.addEventListener('submit', function () {
    var b = form.querySelector('button[type=submit]');
    if (b) { b.disabled = true; b.style.opacity = '.7'; }
  });

  /* ค้นหารายการ */
  var q = document.getElementById('q');
  var items = document.querySelectorAll('#items .item');
  var none = document.getElementById('noItems');
  q.addEventListener('input', function () {
    var s = q.value.trim().toLowerCase(), shown = 0;
    items.forEach(function (it) {
      var ok = !s || it.getAttribute('data-s').indexOf(s) !== -1;
      it.hidden = !ok;
      if (ok) shown++;
    });
    none.hidden = shown > 0;
    none.textContent = 'ไม่พบรายการที่ค้นหา';
  });
})();
</script>

</body>
</html>
