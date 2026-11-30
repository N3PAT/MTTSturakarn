<?php
/* push_diag.php — ตรวจระบบ push ทีละขั้น เรียก: /push_diag.php?key=<PUSH_CRON_TOKEN>  (ใช้เสร็จให้ลบไฟล์ทิ้ง) */
ini_set('display_errors', '1'); error_reporting(E_ALL);
header('Content-Type: text/plain; charset=utf-8');
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        echo "\n[FATAL] {$e['message']}\n  at {$e['file']}:{$e['line']}\n";
    }
});
require_once __DIR__ . '/push_config.php';
if (PUSH_CRON_TOKEN === '' || !hash_equals(PUSH_CRON_TOKEN, (string)($_GET['key'] ?? ''))) { http_response_code(403); exit('Forbidden'); }

function ok($m){ echo "[ OK ] $m\n"; } function bad($m){ echo "[FAIL] $m\n"; }
echo 'PHP ' . PHP_VERSION . "\n";

strlen(PUSH_VAPID_PUBLIC)  >= 80 ? ok('PUSH_VAPID_PUBLIC ยาว ' . strlen(PUSH_VAPID_PUBLIC)) : bad('PUSH_VAPID_PUBLIC ว่าง/สั้นเกินไป');
strlen(PUSH_VAPID_PRIVATE) >= 40 ? ok('PUSH_VAPID_PRIVATE ยาว ' . strlen(PUSH_VAPID_PRIVATE)) : bad('PUSH_VAPID_PRIVATE ว่าง/สั้นเกินไป');

foreach (['vendor/autoload.php','../vendor/autoload.php','../../vendor/autoload.php'] as $f) { is_file(__DIR__ . "/$f") ? ok("พบ $f") : print("[ -- ] ไม่พบ $f\n"); }
foreach (['push_lib.php','reminder_lib.php','notification_lib.php','rich_content.php','vote_lib.php','duty_core.php','db.php'] as $f) {
    is_file(__DIR__ . "/$f") ? ok("พบไฟล์ $f") : bad("ไม่พบไฟล์ $f");
}

try { require_once __DIR__ . '/db.php'; isset($conn) && $conn instanceof mysqli ? ok('เชื่อมต่อฐานข้อมูลได้') : bad('ไม่มี $conn'); }
catch (Throwable $e) { bad('db.php: ' . $e->getMessage()); }

if (isset($conn) && $conn instanceof mysqli) {
    try { $n = $conn->query('SELECT COUNT(*) c FROM push_subscriptions')->fetch_assoc()['c']; ok("push_subscriptions มี $n แถว"); }
    catch (Throwable $e) { bad('push_subscriptions: ' . $e->getMessage()); }
    try { $conn->query('SELECT pushed_at FROM announcements LIMIT 1'); ok('announcements.pushed_at มีแล้ว'); }
    catch (Throwable $e) { bad('announcements.pushed_at ยังไม่มี → รัน push_setup.sql'); }
}

foreach (['push_lib.php', 'reminder_lib.php'] as $f) {
    echo "… โหลด $f\n";
    try { require_once __DIR__ . "/$f"; ok("โหลด $f ได้"); }
    catch (Throwable $e) { bad("$f: " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine()); }
}
echo class_exists('Minishlink\WebPush\WebPush') ? "[ OK ] คลาส WebPush พร้อมใช้\n" : "[FAIL] ไม่พบคลาส Minishlink\\WebPush\\WebPush (vendor ไม่ครบ)\n";
echo function_exists('push_send_all') ? "[ OK ] push_send_all มี " . (new ReflectionFunction('push_send_all'))->getNumberOfParameters() . " พารามิเตอร์ (ต้องเป็น 3)\n" : "[FAIL] ไม่มี push_send_all\n";

/* โหมดส่งจริงทันที: push_diag.php?key=...&send=<รหัสนักเรียน> — แสดงผลตอบกลับจริงจาก Google/Apple/Mozilla */
if (isset($_GET['send'])) {
    $who = trim((string)$_GET['send']);
    echo "\n== ส่ง push ทดสอบทันทีให้รหัส $who ==\n";
    try {
        $rows = fetch_all($conn, 'SELECT endpoint, p256dh, auth FROM push_subscriptions WHERE student_id = ?', 's', [$who]);
        echo 'พบ subscription ' . count($rows) . " เครื่อง\n";
        if (!$rows) echo "→ ยังไม่มีเครื่องลงทะเบียนสำหรับรหัสนี้ (เปิดแอปบนมือถือ กดอนุญาตแจ้งเตือนก่อน)\n";
        $wp = new Minishlink\WebPush\WebPush(['VAPID' => ['subject' => PUSH_VAPID_SUBJECT, 'publicKey' => PUSH_VAPID_PUBLIC, 'privateKey' => PUSH_VAPID_PRIVATE]]);
        foreach ($rows as $r) {
            $p = push_b64u((string)$r['p256dh']); $a = push_b64u((string)$r['auth']);
            echo '- ' . parse_url($r['endpoint'], PHP_URL_HOST) . '  p256dh=' . (push_key_ok($p, 65) ? 'ok' : 'BAD') . ' auth=' . (push_key_ok($a, 16) ? 'ok' : 'BAD') . "\n";
            $wp->queueNotification(
                Minishlink\WebPush\Subscription::create(['endpoint' => $r['endpoint'], 'publicKey' => $p, 'authToken' => $a, 'contentEncoding' => 'aes128gcm']),
                json_encode(['title' => 'ทดสอบ MTTS (diag)', 'body' => 'ถ้าเห็นข้อความนี้ แปลว่า push ถึงเครื่องแล้ว', 'url' => 'main.php', 'tag' => 'mtts-diag'], JSON_UNESCAPED_UNICODE),
                ['TTL' => 300, 'urgency' => 'high']
            );
        }
        foreach ($wp->flush() as $rep) {
            $resp = $rep->getResponse();
            echo ($rep->isSuccess() ? '[ OK ] ' : '[FAIL] ') . 'HTTP ' . ($resp ? $resp->getStatusCode() : '-') . ' ' . $rep->getReason() . "\n";
            if (!$rep->isSuccess() && $resp) echo '       ' . substr((string)$resp->getBody(), 0, 300) . "\n";
        }
    } catch (Throwable $e) { bad(get_class($e) . ': ' . $e->getMessage()); }
}
echo "\nจบการตรวจ\n";
