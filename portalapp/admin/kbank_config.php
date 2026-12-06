<?php
/**
 * kbank_config.sample.php — ตัวอย่างค่าตั้ง K API (KBank Open API: Slip Verification)
 *
 * วิธีใช้
 *   1) คัดลอกไฟล์นี้เป็น kbank_config.php วางที่โฟลเดอร์หลัก (ข้างๆ budget.php) ที่เดียวพอ
 *   2) ใส่ consumer key / secret จาก KBank API Portal (apiportal.kasikornbank.com)
 *   3) ใช้งานจริง (openapi.kasikornbank.com) KBank ต้องใช้ใบรับรอง mTLS — วางไฟล์ cert/key ไว้นอก public_html
 *      ถ้าทดสอบใน sandbox ให้เปลี่ยน base_url เป็น https://openapi-sandbox.kasikornbank.com
 *
 * ห้ามเอาไฟล์ kbank_config.php หรือไฟล์ใบรับรองขึ้น GitHub / ส่งให้ใคร
 */
return [
    'base_url'        => 'https://openapi.kasikornbank.com',
    'consumer_key'    => 'Yr73q6PAypx14ECZ4udWOS2AkXCRBoFg',
    'consumer_secret' => 'QATn5j62WZHNmdgX',

    // mTLS (ต้องใช้ตอนใช้งานจริง) — path เต็มของไฟล์ในเซิร์ฟเวอร์
    'cert_path'       => '/home/USER/secure/kbank_cert.pem',
    'key_path'        => '/home/USER/secure/kbank_key.pem',
    'key_password'    => '',

    // ปกติไม่ต้องแก้ (แก้เมื่อ KBank เปลี่ยนเส้นทางหรือบังคับ header เพิ่มใน sandbox)
    'token_path'      => '/v2/oauth/token',
    'verify_path'     => '/v1/verslip/kbank/verify',
    'extra_headers'   => [
        // 'x-test-mode: true',
        // 'env-id: ...',
    ],
];
