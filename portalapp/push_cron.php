<?php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . '/db.php';          // ต้องมี $conn (mysqli)
require_once __DIR__ . '/push_config.php';
require_once __DIR__ . '/push_lib.php';
require_once __DIR__ . '/reminder_lib.php';

$isDebug = false;
if (PHP_SAPI !== 'cli') {
    $token = defined('PUSH_CRON_TOKEN') ? (string)PUSH_CRON_TOKEN : '';
    $providedKey = (string)($_GET['key'] ?? '');
    if ($token === '' || !hash_equals($token, $providedKey)) {
        http_response_code(403);
        exit('Forbidden');
    }
    $isDebug = (($_GET['debug'] ?? '') === '1');
    header('Content-Type: text/plain; charset=utf-8');
}

@set_time_limit(120);

try {
    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new RuntimeException('ไม่พบการเชื่อมต่อฐานข้อมูล $conn');
    }
    $conn->set_charset('utf8mb4');

    $pushedCount = push_new_announcements($conn);
    echo 'pushed announcements: ' . (int)$pushedCount . PHP_EOL;

    // เตือนโหวต/เวร — แยก try เพื่อไม่ให้พังแล้วกระทบการส่งประกาศด้านบน
    try {
        $r = nc_run_reminders($conn);
        echo 'reminders: ' . ($r['skipped'] !== ''
            ? 'skipped (' . $r['skipped'] . ')'
            : 'vote=' . (int)$r['vote'] . ' duty=' . (int)$r['duty']) . PHP_EOL;
    } catch (Throwable $e) {
        $detail = $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine();
        error_log('push cron reminders: ' . $detail);
        echo 'reminders: error' . ($isDebug ? ' (' . $detail . ')' : '') . PHP_EOL;
    }
} catch (RuntimeException $e) {
    error_log('push cron config/runtime: ' . $e->getMessage());
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }
    echo 'config/runtime error' . PHP_EOL;
} catch (Throwable $e) {
    error_log('push cron: ' . $e->getMessage());
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }
    echo 'error' . PHP_EOL;
} finally {
    if (isset($conn) && ($conn instanceof mysqli)) {
        $conn->close();
    }
}
