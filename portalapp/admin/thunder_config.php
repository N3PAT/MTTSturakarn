<?php
/**
 * thunder_config.sample.php — ตัวอย่างค่าตั้ง Thunder Slip Verification API
 *
 * วิธีใช้
 *   1) คัดลอกไฟล์นี้เป็น thunder_config.php วางที่โฟลเดอร์หลัก (ข้างๆ budget.php) ที่เดียวพอ
 *      (หน้าแอดมินใน admin/ จะอ่านจากโฟลเดอร์หลักให้เอง)
 *   2) สมัครที่ https://developer.thunder.in.th แล้วนำ API Key มาใส่ด้านล่าง
 *   3) ถ้าเปิด IP Whitelist ในแดชบอร์ด Thunder ให้ใส่ IP ของเซิร์ฟเวอร์เว็บนี้ด้วย
 *      (ถ้าขึ้น error IP_NOT_ALLOWED แปลว่ายังไม่ได้ใส่)
 *
 * ห้ามเอาไฟล์ thunder_config.php ขึ้น GitHub หรือส่งให้ใคร
 */
return [
    'api_key'  => '964a39ca-8779-4a27-98c0-6e43e0cfc1da',
    'base_url' => 'https://api.thunder.in.th/v2',   // ปกติไม่ต้องแก้
];
