<?php
header('Content-Type: application/json; charset=utf-8');

// ------------------------------------------------------------------
// ปรับแต่ง Performance เพื่อรองรับการส่งพร้อมกัน 300+ รายการ
// ------------------------------------------------------------------
set_time_limit(120);          // ขยายเวลาประมวลผลสูงสุดเป็น 2 นาที ป้องกัน PHP Timeout
ini_set('memory_limit', '256M'); // ขยาย RAM เผื่อการดึงข้อมูลและดึงคิวจำนวนมาก

// ------------------------------------------------------------------
// 1. ความปลอดภัยขั้นที่ 1: ป้องกันการกดเข้าผ่าน Web URL โดยตรง (อนุญาตเฉพาะ POST)
// ------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Method Not Allowed: ไม่อนุญาตให้เข้าถึงผ่าน URL โดยตรง (เปิดรับเฉพาะ POST Request)'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ------------------------------------------------------------------
// 2. ความปลอดภัยขั้นที่ 2: ตรวจสอบ Security Secret Key (X-API-KEY)
// ------------------------------------------------------------------
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
// อนุญาต: แอดมินที่ล็อกอิน (ส่งจากหน้าเว็บเรา) หรือระบบภายนอกที่มี API_SECRET_KEY
$apiKey   = (string)getenv('API_SECRET_KEY');
$isAdmin  = !empty($_SESSION['admin_id']) && ($_SERVER['HTTP_X_MTTS_ADMIN'] ?? '') === '1';
$hasKey   = $apiKey !== '' && hash_equals($apiKey, (string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
session_write_close();
if (!$isAdmin && !$hasKey) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized: สิทธิ์ไม่ถูกต้อง'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ------------------------------------------------------------------
// 3. โหลด Composer Autoload
// ------------------------------------------------------------------
$autoloadPath = __DIR__ . '/../../vendor/autoload.php';
if (!file_exists($autoloadPath)) {
    $autoloadPath = __DIR__ . '/../vendor/autoload.php';
}

if (!file_exists($autoloadPath)) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'ไม่พบโฟลเดอร์ vendor/autoload.php กรุณารัน composer install บน Render'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once $autoloadPath;

// ------------------------------------------------------------------
// 4. เชื่อมต่อฐานข้อมูล
// ------------------------------------------------------------------
if (file_exists(__DIR__ . '/../db.php')) {
    require_once __DIR__ . '/../db.php';
} elseif (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ไม่พบไฟล์ db.php'], JSON_UNESCAPED_UNICODE);
    exit;
}

use Minishlink\WebPush\WebPush;
use Minishlink\WebPush\Subscription;

// ------------------------------------------------------------------
// 5. ตั้งค่า VAPID Keys
// ------------------------------------------------------------------
require_once __DIR__ . '/../push_config.php';
if (PUSH_VAPID_PUBLIC === '' || PUSH_VAPID_PRIVATE === '') {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ยังไม่ได้ตั้งค่า VAPID ใน Environment'], JSON_UNESCAPED_UNICODE);
    exit;
}
$vapidSubject = PUSH_VAPID_SUBJECT;
$publicKey    = PUSH_VAPID_PUBLIC;
$privateKey   = PUSH_VAPID_PRIVATE;

if (empty($publicKey) || empty($privateKey)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'กรุณาตั้งค่า VAPID Keys'], JSON_UNESCAPED_UNICODE);
    exit;
}

$auth = [
    'VAPID' => [
        'subject'    => $vapidSubject,
        'publicKey'  => $publicKey,
        'privateKey' => $privateKey,
    ],
];

/**
 * บันทึกแจ้งเตือนลงตาราง app_notifications เพื่อให้แอป Android (NotificationSyncWorker) ดึงไปแสดง
 */
function queueAndroidDeviceNotifications(mysqli $conn, ?array $onlyIds, string $title, string $body, string $url): int
{
    $inserted = 0;

    // ตรวจสอบว่ามีตาราง android_devices หรือไม่
    $checkTable = $conn->query("SHOW TABLES LIKE 'android_devices'");
    if (!$checkTable || $checkTable->num_rows === 0) {
        return 0;
    }

    $checkNotiTable = $conn->query("SHOW TABLES LIKE 'app_notifications'");
    if (!$checkNotiTable || $checkNotiTable->num_rows === 0) {
        return 0;
    }

    $targetStudentIds = [];
    $devRes = $conn->query("SELECT DISTINCT student_id FROM android_devices WHERE student_id IS NOT NULL AND student_id != ''");
    while ($r = $devRes->fetch_assoc()) {
        $sid = trim((string)$r['student_id']);
        if ($onlyIds === null || isset($onlyIds[$sid])) {
            $targetStudentIds[] = $sid;
        }
    }

    if (empty($targetStudentIds)) {
        return 0;
    }

    $insStmt = $conn->prepare("INSERT INTO app_notifications (notice_key, student_id, title, message, url) VALUES (?, ?, ?, ?, ?)");
    if (!$insStmt) {
        return 0;
    }

    foreach ($targetStudentIds as $sid) {
        $noticeKey = uniqid('ntf_', true);
        $insStmt->bind_param("sssss", $noticeKey, $sid, $title, $body, $url);
        if ($insStmt->execute()) {
            $inserted++;
        }
    }
    $insStmt->close();

    return $inserted;
}

try {
    // ------------------------------------------------------------------
    // 6. ดึงและทำความสะอาด Input Data
    // ------------------------------------------------------------------
    $inputData  = json_decode(file_get_contents('php://input'), true) ?? [];

    $studentId  = isset($inputData['student_id']) ? trim((string)$inputData['student_id']) : null;
    $rawDate    = isset($inputData['target_date']) ? (string)$inputData['target_date'] : date('d/m/Y');
    $targetDate = htmlspecialchars(strip_tags($rawDate), ENT_QUOTES, 'UTF-8');

    // แจ้งเตือน "ยังไม่ได้ทำรายการ" (ไม่ได้กำหนดหัวข้อ/ข้อความเอง) ส่งเฉพาะคนที่ยังค้างจริง
    $isReminder = !isset($inputData['title']) && !isset($inputData['body']);
    $onlyIds    = null; // null = ทุกคน (ใช้กับประกาศที่กำหนดข้อความเอง)
    if ($isReminder) {
        require_once __DIR__ . '/../vote_pending.php';
        $voteDate   = vote_window($conn)['target_date'];
        $targetDate = date('d/m/Y', strtotime($voteDate));
        $onlyIds    = vote_pending_codes($conn, $voteDate);
    }
    if (!empty($studentId)) {
        $onlyIds = ($onlyIds === null || isset($onlyIds[$studentId])) ? [$studentId => true] : [];
    }
    if ($onlyIds === []) {
        echo json_encode(['success' => true, 'sent_count' => 0, 'pending_count' => 0, 'android_queued' => 0,
            'message' => 'ไม่มีผู้ค้างรายการ'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $title = isset($inputData['title']) ? (string)$inputData['title'] : 'ประกาศ: ยังไม่ได้ทำรายการ';
    $body  = isset($inputData['body']) ? (string)$inputData['body'] : "ระบบตรวจสอบพบว่าคุณยังไม่ได้ทำรายการประจำวันที่ {$targetDate}\n\nกรุณาเข้าสู่ระบบเพื่อดำเนินการให้เรียบร้อย";
    $url   = isset($inputData['url']) ? (string)$inputData['url'] : '/portalapp/main.php';

    // บันทึกแจ้งเตือนสำหรับเครื่อง Android ในตาราง app_notifications ก่อน
    $androidQueuedCount = queueAndroidDeviceNotifications($conn, $onlyIds, $title, $body, $url);

    // ------------------------------------------------------------------
    // 7. ดึงข้อมูลผู้รับแจ้งเตือนจากตาราง push_subscriptions (Web Push)
    // ------------------------------------------------------------------
    $stmt = $conn->prepare("SELECT id, student_id, endpoint, p256dh, auth FROM push_subscriptions");
    $stmt->execute();
    $result = $stmt->get_result();

    $sentCount = 0;
    $skippedCount = 0;
    $failedIds = [];

    if ($result->num_rows > 0) {
        $webPush = new WebPush($auth);

        // --------------------------------------------------------------
        // 8. เตรียม Payload
        // --------------------------------------------------------------
        $payload = json_encode([
            'title' => $title,
            'body'  => $body,
            'icon'  => 'https://upload.wikimedia.org/wikipedia/commons/2/2c/MTTS_Logo.jpg',
            'image' => isset($inputData['image']) ? (string)$inputData['image'] : 'https://taothetutor.wordpress.com/wp-content/uploads/2026/09/wp-17898328944611784106779603276252.jpg',
            'url'   => $url,
            'requireInteraction' => true,
            'vibrate' => [200, 100, 200],
            'actions' => [
                [
                    'action' => 'open_app',
                    'title'  => 'เข้าสู่ระบบเพื่อทำรายการ'
                ]
            ]
        ], JSON_UNESCAPED_UNICODE);

        // --------------------------------------------------------------
        // 9. เข้าคิวแจ้งเตือน (Queue Batching)
        // --------------------------------------------------------------
        $subscriptionsMap = [];
        $queuedCount = 0;

        while ($row = $result->fetch_assoc()) {
            if ($onlyIds !== null && !isset($onlyIds[trim((string)$row['student_id'])])) {
                continue;
            }
            try {
                $subscription = Subscription::create([
                    'endpoint'  => $row['endpoint'],
                    'publicKey' => $row['p256dh'],
                    'authToken' => $row['auth'],
                ]);

                $webPush->queueNotification($subscription, $payload);
                $subscriptionsMap[$row['endpoint']] = (int)$row['id'];
                $queuedCount++;
            } catch (Throwable $subErr) {
                $skippedCount++;
                error_log("Skipped invalid subscription id={$row['id']}: " . $subErr->getMessage());
            }
        }

        // --------------------------------------------------------------
        // 10. ประมวลผลยิงข้อมูลออกพร้อมกันแบบ Asynchronous
        // --------------------------------------------------------------
        if ($queuedCount > 0) {
            foreach ($webPush->flush() as $report) {
                $endpoint = $report->getRequest()->getUri()->__toString();

                if ($report->isSuccess()) {
                    $sentCount++;
                } elseif ($report->isSubscriptionExpired() && isset($subscriptionsMap[$endpoint])) {
                    $failedIds[] = $subscriptionsMap[$endpoint];
                }
            }
        }

        // --------------------------------------------------------------
        // 11. เคลียร์ข้อมูล Token ที่หมดอายุออกจาก DB
        // --------------------------------------------------------------
        if (!empty($failedIds)) {
            $delStmt = $conn->prepare("DELETE FROM push_subscriptions WHERE id = ?");
            if ($delStmt) {
                foreach ($failedIds as $expiredId) {
                    $idInt = (int)$expiredId;
                    $delStmt->bind_param("i", $idInt);
                    $delStmt->execute();
                }
                $delStmt->close();
            }
        }
    }
    $stmt->close();

    if ($sentCount === 0 && $androidQueuedCount === 0 && !$isReminder) {
        echo json_encode([
            'success' => false,
            'sent_count' => 0,
            'android_queued' => 0,
            'skipped_count' => $skippedCount,
            'message' => 'ไม่พบข้อมูลเครื่องที่ลงทะเบียนรับแจ้งเตือนในระบบ'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'success' => true,
        'pending_count' => $onlyIds === null ? null : count($onlyIds),
        'sent_count' => $sentCount,
        'android_queued' => $androidQueuedCount,
        'skipped_count' => $skippedCount,
        'expired_removed' => count($failedIds)
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'เกิดข้อผิดพลาด: ' . $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
?>
