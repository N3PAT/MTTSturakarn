<?php
/* อ่านค่าจาก Environment (รองรับทั้งชื่อ PUSH_VAPID_* และ VAPID_*) */
function push_env(string ...$names): string
{
    foreach ($names as $n) {
        $v = getenv($n);
        if ($v === false || $v === '') { $v = $_ENV[$n] ?? $_SERVER[$n] ?? ''; }
        $v = trim((string)$v, " \t\n\r\0\x0B\"'");   // ตัดเครื่องหมายคำพูดที่หลุดมาจากไฟล์ .env
        if ($v !== '') return $v;
    }
    return '';
}

define('PUSH_VAPID_SUBJECT', push_env('PUSH_VAPID_SUBJECT', 'VAPID_SUBJECT') ?: 'mailto:admin@example.com');
define('PUSH_VAPID_PUBLIC',  push_env('PUSH_VAPID_PUBLIC',  'VAPID_PUBLIC_KEY'));
define('PUSH_VAPID_PRIVATE', push_env('PUSH_VAPID_PRIVATE', 'VAPID_PRIVATE_KEY'));
define('PUSH_CRON_TOKEN',    push_env('PUSH_CRON_TOKEN'));
