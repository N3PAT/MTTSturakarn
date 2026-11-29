<?php
/**
 * notify_on_close.php — รับสัญญาณตอนผู้ใช้ปิดหน้า/สลับออกจากแอป แล้วส่ง Web Push เตือน
 *
 *   1. Bootstrap  : session, ตรวจ method/origin, อ่าน payload
 *   2. Helpers    : เช็กโหวต / เวร / กันส่งซ้ำ / ส่ง push
 *   3. Main       : ตัดสินใจว่าจะแจ้งอะไร แล้วส่ง
 *
 * ตอบ 204 เสมอ (sendBeacon ไม่อ่าน response) และไม่เปิดเผยรายละเอียดภายใน
 */

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/* ========== 1. Bootstrap ========== */
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

const NC_COOLDOWN_VOTE = 6 * 3600;    // เตือนโหวตซ้ำได้ทุก 6 ชม.
const NC_COOLDOWN_DUTY = 12 * 3600;   // เตือนเวรซ้ำได้ทุก 12 ชม.
const NC_DUTY_DAYS     = [1, 3];      // เตือนเวรล่วงหน้า 1 และ 3 วัน

function nc_done(): void
{
    http_response_code(204);
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') nc_done();

// รับเฉพาะคำขอจากเว็บเราเอง (เบราว์เซอร์สมัยใหม่ส่ง Sec-Fetch-Site มาให้)
$site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
if ($site !== '' && !in_array($site, ['same-origin', 'same-site', 'none'], true)) nc_done();

// ผู้ใช้ต้องล็อกอินอยู่ — ใช้รหัสจาก session เป็นหลักเสมอ
$code = trim((string)($_SESSION['student_code'] ?? ''));
session_write_close(); // ปล่อย session lock ไม่ให้บล็อกคำขออื่น
if ($code === '') nc_done();

// รองรับ JSON / form-urlencoded / text/plain (sendBeacon)
$raw  = (string)file_get_contents('php://input', false, null, 0, 4096);
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = [];
    parse_str($raw, $data);
}
if (!$data && !empty($_POST)) $data = $_POST;

$claimed = trim((string)($data['student_code'] ?? ''));
if ($claimed !== '' && $claimed !== $code) nc_done(); // ไม่ตรงกับ session = ไม่ทำอะไร
$event = in_array($data['event'] ?? '', ['hidden', 'pagehide'], true) ? $data['event'] : 'unknown';

require_once 'db.php';
@include_once 'vote_lib.php'; // vote_window()
@include_once 'push_lib.php';

if (!isset($conn) || !($conn instanceof mysqli)) nc_done();
$conn->set_charset('utf8mb4');

/* ========== 2. Helpers ========== */
function nc_db_all(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    $stmt = $db->prepare($sql);
    if (!$stmt) return [];
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** ตรรกะเดียวกับ has_voted_this_week() ใน main.php; คืน [โหวตแล้วหรือยัง, วันที่เป้าหมาย] */
function nc_vote_state(mysqli $db, string $code): array
{
    $target = null;
    try {
        if (function_exists('vote_window')) {
            $w = vote_window($db);
            $target = $w['target_date'] ?? null;
        }
    } catch (Throwable $e) {
        error_log('notify_on_close vote_window: ' . $e->getMessage());
    }

    if ($target) {
        $rows = nc_db_all($db,
            "SELECT COUNT(*) AS c FROM weekly_votes WHERE student_code = ? AND vote_date = ?",
            'ss', [$code, $target]);
    } else {
        $rows = nc_db_all($db,
            "SELECT COUNT(*) AS c FROM weekly_votes
             WHERE TRIM(student_code) = TRIM(?)
               AND (YEARWEEK(created_at, 1) = YEARWEEK(CURDATE(), 1) OR vote_date >= CURDATE())",
            's', [$code]);
    }
    $voted = $rows ? ((int)$rows[0]['c'] > 0) : true; // ถ้าเช็กไม่ได้ ถือว่าโหวตแล้ว (ไม่รบกวน)
    return [$voted, $target ?: date('Y-m-d')];
}

function nc_upcoming_duties(mysqli $db, string $code): array
{
    $in = implode(',', array_map('intval', NC_DUTY_DAYS));
    return nc_db_all($db,
        "SELECT duty_name, duty_date, DATEDIFF(duty_date, CURDATE()) AS days_left
         FROM student_duties
         WHERE student_code = ? AND DATEDIFF(duty_date, CURDATE()) IN ($in)
         ORDER BY duty_date ASC", 's', [$code]);
}

/**
 * กันส่งซ้ำแบบ atomic: จองสิทธิ์ด้วย INSERT IGNORE บน unique key (คน+ชนิด+อ้างอิง+ช่วงเวลา)
 * request ที่ยิงซ้อนกัน (เช่น hidden + pagehide) จะมีแค่ตัวเดียวที่ได้ affected_rows = 1
 */
function nc_claim(mysqli $db, string $code, string $kind, string $ref, int $cooldown): bool
{
    $bucket = intdiv(time(), $cooldown);
    $stmt = $db->prepare(
        "INSERT IGNORE INTO push_notify_log (student_code, kind, ref_key, bucket, sent_at)
         VALUES (?, ?, ?, ?, NOW())");
    if (!$stmt) return false;
    $stmt->bind_param('sssi', $code, $kind, $ref, $bucket);
    $stmt->execute();
    $ok = ($stmt->affected_rows === 1);
    $stmt->close();
    return $ok;
}

function nc_ensure_log_table(mysqli $db): void
{
    $db->query(
        "CREATE TABLE IF NOT EXISTS push_notify_log (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            student_code VARCHAR(30)  NOT NULL,
            kind         VARCHAR(20)  NOT NULL,
            ref_key      VARCHAR(100) NOT NULL,
            bucket       INT UNSIGNED NOT NULL,
            sent_at      DATETIME     NOT NULL,
            UNIQUE KEY uq_notify (student_code, kind, ref_key, bucket),
            KEY idx_sent_at (sent_at)
        ) CHARACTER SET utf8mb4");
}

/**
 * ส่ง push ไปทุกอุปกรณ์ของนักเรียนคนนี้
 * ถ้า push_lib.php มีฟังก์ชันส่งอยู่แล้ว ให้แก้ชื่อฟังก์ชันในบรรทัดแรกให้ตรง
 */
function nc_send_push(mysqli $db, string $code, array $payload): void
{
    if (function_exists('send_push_to_student')) {
        send_push_to_student($db, $code, $payload);
        return;
    }

    // --- fallback: ใช้ minishlink/web-push ตรง ๆ ---
    if (!class_exists(WebPush::class)) {
        @require_once __DIR__ . '/vendor/autoload.php';
    }
    $pub  = defined('VAPID_PUBLIC_KEY')  ? VAPID_PUBLIC_KEY  : getenv('VAPID_PUBLIC_KEY');
    $priv = defined('VAPID_PRIVATE_KEY') ? VAPID_PRIVATE_KEY : getenv('VAPID_PRIVATE_KEY');
    if (!$pub || !$priv) return;

    $subs = nc_db_all($db,
        "SELECT endpoint, p256dh, auth FROM push_subscriptions WHERE student_code = ?", 's', [$code]);
    if (!$subs) return;

    $webPush = new WebPush(['VAPID' => [
        'subject'    => 'mailto:admin@example.com', // ← แก้เป็นอีเมลจริง
        'publicKey'  => $pub,
        'privateKey' => $priv,
    ]]);
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);

    foreach ($subs as $s) {
        $webPush->queueNotification(Subscription::create([
            'endpoint' => $s['endpoint'],
            'keys'     => ['p256dh' => $s['p256dh'], 'auth' => $s['auth']],
        ]), $json);
    }
    foreach ($webPush->flush() as $report) {
        if ($report->isSubscriptionExpired()) { // 404/410 = subscription ตายแล้ว ลบทิ้ง
            $stmt = $db->prepare("DELETE FROM push_subscriptions WHERE endpoint = ?");
            if ($stmt) {
                $ep = $report->getEndpoint();
                $stmt->bind_param('s', $ep);
                $stmt->execute();
                $stmt->close();
            }
        }
    }
}

function nc_payload(string $title, string $body, string $url, string $tag): array
{
    return [
        'title' => $title,
        'body'  => $body,
        'icon'  => 'icon-512x512.png',
        'badge' => 'icon-512x512.png',
        'tag'   => $tag,   // tag เดียวกันจะเขียนทับกัน ไม่เด้งซ้อน
        'url'   => $url,
        'data'  => ['url' => $url],
    ];
}

/* ========== 3. Main ========== */
try {
    nc_ensure_log_table($conn);
    $queue = [];

    // 3.1 ยังไม่ได้โหวตกลับบ้าน
    [$voted, $target] = nc_vote_state($conn, $code);
    if (!$voted && nc_claim($conn, $code, 'vote', $target, NC_COOLDOWN_VOTE)) {
        $queue[] = nc_payload('ยังไม่ได้โหวตกลับบ้าน',
            'กรุณาแจ้งความประสงค์ในสัปดาห์นี้', 'fill.php', 'mtts-vote');
    }

    // 3.2 เวรใกล้ถึง (อีก 1 / 3 วัน)
    foreach (nc_upcoming_duties($conn, $code) as $d) {
        $ref = $d['duty_date'] . '|' . $d['duty_name'];
        if (nc_claim($conn, $code, 'duty', $ref, NC_COOLDOWN_DUTY)) {
            $queue[] = nc_payload('เวร: ' . $d['duty_name'],
                'อีก ' . $d['days_left'] . ' วัน (' . date('d/m/Y', strtotime($d['duty_date'])) . ')',
                'duty.php', 'mtts-duty-' . md5($ref));
        }
    }

    foreach ($queue as $p) nc_send_push($conn, $code, $p);
} catch (Throwable $ex) {
    error_log('notify_on_close: ' . $ex->getMessage());
}

nc_done();
