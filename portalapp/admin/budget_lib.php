<?php
/**
 * budget_lib.php — ฟังก์ชันกลางของระบบงบประมาณรุ่น
 * ใช้ร่วมกันระหว่าง budget.php (นักเรียนดู) และ admin/admin_budget.php (แอดมินกรอก)
 * (ไฟล์นี้มีสำเนาเหมือนกันทั้งในโฟลเดอร์หลักและโฟลเดอร์ admin เหมือน poll_lib.php)
 *
 * ตาราง budget_entries เก็บทั้ง "งบที่ได้รับ" (income) และ "การเบิกจ่าย" (expense)
 *   งบรวม     = ผลรวมรายการ income
 *   ใช้ไป     = ผลรวมรายการ expense
 *   คงเหลือ   = งบรวม - ใช้ไป
 *
 * ส่วนสลิป (เพิ่มใหม่)
 *   - แอดมินอัปโหลดรูปสลิป → ส่งรูปให้ Thunder Slip Verification API (v2: POST /verify/bank)
 *     Thunder อ่าน QR บนสลิปและตรวจกับธนาคารให้ (รองรับหลายธนาคาร)
 *   - เก็บรูปไว้ในโฟลเดอร์ budget_slips/ (ปิดไม่ให้เข้าตรง ต้องผ่าน budget_slip.php)
 *   - เก็บผลตรวจแบบย่อ (slip_info) และ JSON เต็มจากธนาคาร (slip_raw) ลงตาราง
 *   - ค่าตั้ง API key อยู่ในไฟล์ thunder_config.php (โฟลเดอร์หลักที่เดียว) ดู thunder_config.sample.php
 */

const BUDGET_MAX_AMOUNT = 99999999.99;
const BUDGET_SLIP_MAX_BYTES = 5242880; // 5 MB

/** โฟลเดอร์หลักของแอป (ที่มี budget.php) — ใช้ได้ทั้งจากไฟล์หลักและไฟล์ใน admin/ */
function budget_base_dir(): string
{
    return is_file(__DIR__ . '/budget.php') ? __DIR__ : dirname(__DIR__);
}

function budget_slip_dir(): string
{
    return budget_base_dir() . '/budget_slips';
}

function budget_ensure_table(mysqli $conn): void
{
    $conn->query(
        "CREATE TABLE IF NOT EXISTS budget_entries (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            entry_type  ENUM('income','expense') NOT NULL DEFAULT 'expense',
            entry_date  DATE NOT NULL,
            category    VARCHAR(80)  NOT NULL DEFAULT '',
            title       VARCHAR(200) NOT NULL,
            amount      DECIMAL(12,2) NOT NULL,
            doc_ref     VARCHAR(100) NULL,
            note        VARCHAR(500) NULL,
            created_by  VARCHAR(50)  NULL,
            created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_budget_date (entry_date),
            KEY idx_budget_type (entry_type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    budget_migrate($conn);
}

/** เพิ่มคอลัมน์สลิปให้ตารางเดิม (รันซ้ำได้ ไม่กระทบข้อมูลเก่า) */
function budget_migrate(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }

    $have = [];
    $rs = $conn->query('SHOW COLUMNS FROM budget_entries');
    while ($r = $rs->fetch_assoc()) { $have[$r['Field']] = true; }

    $add = [
        'slip_file'     => 'VARCHAR(80) NULL',               // ชื่อไฟล์รูปสลิป
        'slip_ref'      => 'VARCHAR(64) NULL',               // เลขอ้างอิงรายการ (transRef) กันสลิปซ้ำ
        'slip_verified' => 'TINYINT(1) NOT NULL DEFAULT 0',  // 1 = ธนาคารยืนยันแล้ว
        'slip_info'     => 'TEXT NULL',                      // ข้อมูลสลิปแบบย่อ (JSON)
        'slip_raw'      => 'MEDIUMTEXT NULL',                // JSON เต็มที่ธนาคารตอบกลับ
        'slip_at'       => 'DATETIME NULL',                  // เวลาที่ตรวจสลิป
    ];
    foreach ($add as $col => $def) {
        if (!isset($have[$col])) {
            $conn->query("ALTER TABLE budget_entries ADD COLUMN $col $def");
        }
    }
    if (!isset($have['slip_ref'])) {
        try {
            $conn->query('ALTER TABLE budget_entries ADD UNIQUE KEY uq_budget_slip_ref (slip_ref)');
        } catch (Throwable $e) {
            error_log('budget_migrate unique: ' . $e->getMessage());
        }
    }
    $done = true;
}

/**
 * ดึงรายการทั้งหมด (ใหม่สุดก่อน) ในรูปแบบพร้อมส่งให้ JS
 * $slipUrlBase = ที่อยู่สำหรับเปิดรูปสลิป (หน้าแอดมินส่ง '../budget_slip.php?id=')
 */
function budget_fetch(mysqli $conn, int $limit = 3000, string $slipUrlBase = 'budget_slip.php?id='): array
{
    $limit = max(1, min(10000, $limit));
    $rs = $conn->query(
        "SELECT id, entry_type, entry_date, category, title, amount, doc_ref, note,
                slip_file, slip_ref, slip_verified, slip_info, slip_at
           FROM budget_entries
          ORDER BY entry_date DESC, id DESC
          LIMIT $limit"
    );
    $rows = [];
    while ($r = $rs->fetch_assoc()) {
        $slip = null;
        $info = null;
        if (!empty($r['slip_info'])) {
            $tmp = json_decode((string)$r['slip_info'], true);
            if (is_array($tmp)) { $info = $tmp; }
        }
        if (!empty($r['slip_file']) || $info !== null) {
            $slip = [
                'img'      => !empty($r['slip_file']) ? $slipUrlBase . (int)$r['id'] : '',
                'verified' => (int)$r['slip_verified'] === 1,
                'info'     => $info,
                'at'       => (string)($r['slip_at'] ?? ''),
            ];
        }
        $rows[] = [
            'id'       => (int)$r['id'],
            'type'     => $r['entry_type'] === 'income' ? 'income' : 'expense',
            'date'     => (string)$r['entry_date'],
            'category' => (string)$r['category'],
            'title'    => (string)$r['title'],
            'amount'   => (float)$r['amount'],
            'ref'      => (string)($r['doc_ref'] ?? ''),
            'note'     => (string)($r['note'] ?? ''),
            'slip'     => $slip,
        ];
    }
    return $rows;
}

/** รวมยอด: งบรวม / ใช้ไป / คงเหลือ (คำนวณเป็นสตางค์เพื่อไม่ให้เศษทศนิยมเพี้ยน) */
function budget_totals(array $rows): array
{
    $in = 0;
    $out = 0;
    foreach ($rows as $r) {
        $c = (int)round($r['amount'] * 100);
        if ($r['type'] === 'income') { $in += $c; } else { $out += $c; }
    }
    return [
        'income'    => $in / 100,
        'expense'   => $out / 100,
        'remaining' => ($in - $out) / 100,
    ];
}

/** รายชื่อหมวดที่เคยใช้ (ให้แอดมินเลือกซ้ำได้ง่าย) */
function budget_categories(mysqli $conn): array
{
    $rs = $conn->query(
        "SELECT category, COUNT(*) AS n FROM budget_entries
          WHERE category <> '' GROUP BY category ORDER BY n DESC, category LIMIT 100"
    );
    $out = [];
    while ($r = $rs->fetch_assoc()) { $out[] = (string)$r['category']; }
    return $out;
}

/** ตรวจและทำความสะอาดข้อมูลจากฟอร์ม — คืน [ข้อมูล|null, ข้อความผิดพลาด|null] */
function budget_validate(array $in): array
{
    $type = (($in['entry_type'] ?? '') === 'income') ? 'income' : 'expense';

    $date = trim((string)($in['entry_date'] ?? ''));
    $d = DateTime::createFromFormat('Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) {
        return [null, 'วันที่ไม่ถูกต้อง'];
    }

    $title = trim((string)($in['title'] ?? ''));
    if ($title === '') { return [null, 'กรุณากรอกรายการ']; }
    if (mb_strlen($title) > 200) { return [null, 'ชื่อรายการยาวเกิน 200 ตัวอักษร']; }

    $category = trim((string)($in['category'] ?? ''));
    if (mb_strlen($category) > 80) { return [null, 'ชื่อหมวดยาวเกิน 80 ตัวอักษร']; }
    if ($category === '') { $category = $type === 'income' ? 'งบที่ได้รับ' : 'อื่นๆ'; }

    $raw = str_replace([',', ' '], '', (string)($in['amount'] ?? ''));
    if ($raw === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $raw)) {
        return [null, 'จำนวนเงินไม่ถูกต้อง (ใส่ตัวเลข เช่น 1500 หรือ 1500.50)'];
    }
    $amount = round((float)$raw, 2);
    if ($amount <= 0) { return [null, 'จำนวนเงินต้องมากกว่า 0']; }
    if ($amount > BUDGET_MAX_AMOUNT) { return [null, 'จำนวนเงินสูงเกินไป']; }

    $ref = trim((string)($in['doc_ref'] ?? ''));
    if (mb_strlen($ref) > 100) { return [null, 'เลขที่เอกสารยาวเกิน 100 ตัวอักษร']; }

    $note = trim((string)($in['note'] ?? ''));
    if (mb_strlen($note) > 500) { return [null, 'หมายเหตุยาวเกิน 500 ตัวอักษร']; }

    return [[
        'type'     => $type,
        'date'     => $date,
        'category' => $category,
        'title'    => $title,
        'amount'   => $amount,
        'ref'      => $ref,
        'note'     => $note,
    ], null];
}

/* =====================================================================
 *  สลิป: ตรวจกับ Thunder API / เก็บรูป
 * ===================================================================== */

/** ชื่อธนาคารจากรหัส 3 หลัก */
function budget_bank_name(string $code): string
{
    static $m = [
        '002' => 'ธนาคารกรุงเทพ', '004' => 'ธนาคารกสิกรไทย', '006' => 'ธนาคารกรุงไทย',
        '011' => 'ธนาคารทหารไทยธนชาต', '014' => 'ธนาคารไทยพาณิชย์', '017' => 'ซิตี้แบงก์',
        '022' => 'ธนาคารซีไอเอ็มบี ไทย', '024' => 'ธนาคารยูโอบี', '025' => 'ธนาคารกรุงศรีอยุธยา',
        '030' => 'ธนาคารออมสิน', '033' => 'ธนาคารอาคารสงเคราะห์', '034' => 'ธ.ก.ส.',
        '066' => 'ธนาคารอิสลามแห่งประเทศไทย', '067' => 'ธนาคารทิสโก้', '069' => 'ธนาคารเกียรตินาคินภัทร',
        '070' => 'ธนาคารไอซีบีซี (ไทย)', '071' => 'ธนาคารไทยเครดิต', '073' => 'ธนาคารแลนด์ แอนด์ เฮ้าส์',
    ];
    return $m[$code] ?? ($code !== '' ? 'ธนาคารรหัส ' . $code : '');
}

/** เลขอ้างอิงนี้ถูกบันทึกในรายการอื่นแล้วหรือยัง (กันสลิปซ้ำ) */
function budget_slip_ref_used(mysqli $conn, string $ref, int $exceptId = 0): bool
{
    $st = $conn->prepare('SELECT id FROM budget_entries WHERE slip_ref = ? AND id <> ? LIMIT 1');
    $st->bind_param('si', $ref, $exceptId);
    $st->execute();
    $found = $st->get_result()->fetch_assoc();
    $st->close();
    return (bool)$found;
}

/** ค่าตั้ง Thunder API จาก thunder_config.php (null = ยังไม่ได้ตั้ง) */
function budget_thunder_config(): ?array
{
    $f = budget_base_dir() . '/thunder_config.php';
    if (!is_file($f)) { return null; }
    $c = require $f;
    if (!is_array($c) || empty($c['api_key'])) { return null; }
    return $c;
}

function budget_ensure_slip_dir(): bool
{
    $dir = budget_slip_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { return false; }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n");
    }
    $idx = $dir . '/index.html';
    if (!is_file($idx)) { @file_put_contents($idx, ''); }
    return true;
}

/** หยิบค่าแรกที่ไม่ว่างจากหลายชื่อคีย์ */
function budget_pick($arr, array $keys): string
{
    if (!is_array($arr)) { return ''; }
    foreach ($keys as $k) {
        if (isset($arr[$k]) && is_scalar($arr[$k]) && trim((string)$arr[$k]) !== '') {
            return trim((string)$arr[$k]);
        }
    }
    return '';
}

/** วันที่/เวลาจากสลิป → [Y-m-d, H:i] (รองรับ ISO 8601, 20241225 และปี พ.ศ.) */
function budget_slip_datetime(string $date, string $time): array
{
    $d = '';
    $t = '';
    if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $date, $m)) {
        $y = (int)$m[1];
        if ($y > 2400) { $y -= 543; }
        $d = sprintf('%04d-%s-%s', $y, $m[2], $m[3]);
    } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $m)) {
        $y = (int)$m[1];
        if ($y > 2400) { $y -= 543; }
        $d = sprintf('%04d-%s-%s', $y, $m[2], $m[3]);
        if ($time === '' && preg_match('/[T ](\d{2}:\d{2})/', $date, $mt)) { $t = $mt[1]; }
    }
    if ($t === '' && preg_match('/(\d{2}):?(\d{2})/', $time, $mt)) { $t = $mt[1] . ':' . $mt[2]; }
    return [$d, $t];
}

/** ทำผลตอบกลับของ Thunder (data.rawSlip) ให้เป็นรูปแบบย่อที่ใช้แสดงผล */
function budget_slip_normalize(array $j): array
{
    $d = (isset($j['data']) && is_array($j['data'])) ? $j['data'] : [];
    $s = (isset($d['rawSlip']) && is_array($d['rawSlip'])) ? $d['rawSlip'] : [];

    $party = function ($x): array {
        $x = is_array($x) ? $x : [];
        $bank = (isset($x['bank']) && is_array($x['bank'])) ? $x['bank'] : [];
        $acc  = (isset($x['account']) && is_array($x['account'])) ? $x['account'] : [];
        $nm   = (isset($acc['name']) && is_array($acc['name'])) ? $acc['name'] : [];
        $no = budget_pick($acc['bank'] ?? [], ['account']);
        if ($no === '') { $no = budget_pick($acc['proxy'] ?? [], ['account']); }
        $id = budget_pick($bank, ['id']);
        return [
            'bank_id'   => $id,
            'bank_name' => budget_pick($bank, ['name']) ?: budget_bank_name($id),
            'name'      => budget_pick($nm, ['th', 'en']),
            'account'   => $no,
        ];
    };
    $snd = $party($s['sender'] ?? []);
    $rcv = $party($s['receiver'] ?? []);

    [$date, $time] = budget_slip_datetime(budget_pick($s, ['date']), '');
    $amt = '';
    if (isset($s['amount']) && is_array($s['amount'])) { $amt = budget_pick($s['amount'], ['amount']); }
    if ($amt === '') { $amt = budget_pick($d, ['amountInSlip']); }
    $fee = budget_pick($s, ['fee']);

    return [
        'trans_ref'        => budget_pick($s, ['transRef']),
        'bank_from'        => $snd['bank_id'],
        'bank_from_name'   => $snd['bank_name'],
        'bank_to'          => $rcv['bank_id'],
        'bank_to_name'     => $rcv['bank_name'],
        'sender_name'      => $snd['name'],
        'sender_account'   => $snd['account'],
        'receiver_name'    => $rcv['name'],
        'receiver_account' => $rcv['account'],
        'amount'           => is_numeric($amt) ? round((float)$amt, 2) : 0.0,
        'fee'              => is_numeric($fee) ? round((float)$fee, 2) : 0.0,
        'date'             => $date,
        'time'             => $time,
        'ref1'             => budget_pick($s, ['ref1']),
        'ref2'             => budget_pick($s, ['ref2']),
        'ref3'             => budget_pick($s, ['ref3']),
    ];
}

/**
 * ส่งรูปสลิปให้ Thunder ตรวจ (POST /v2/verify/bank แบบอัปโหลดรูป)
 * คืน ['ok'=>bool, 'message'=>string, 'info'=>array|null, 'raw'=>string|null]
 */
function budget_slip_verify_file(string $tmp): array
{
    $fail = function (string $m): array { return ['ok' => false, 'message' => $m, 'info' => null, 'raw' => null]; };

    $cfg = budget_thunder_config();
    if ($cfg === null) {
        return $fail('ยังไม่ได้ตั้งค่า Thunder API — สร้างไฟล์ thunder_config.php (ดู thunder_config.sample.php)');
    }
    if (!function_exists('curl_init') || !class_exists('CURLFile')) {
        return $fail('เซิร์ฟเวอร์ไม่มี cURL จึงเรียก Thunder ไม่ได้');
    }
    if (!is_file($tmp)) { return $fail('ไม่พบไฟล์รูปสลิป'); }
    if (filesize($tmp) > 4194304) { return $fail('รูปสลิปใหญ่เกิน 4 MB (Thunder รับได้ไม่เกิน 4 MB)'); }

    $img = @getimagesize($tmp);
    $mime = '';
    $ext = '';
    if ($img) {
        if ($img[2] === IMAGETYPE_JPEG) { $mime = 'image/jpeg'; $ext = 'jpg'; }
        elseif ($img[2] === IMAGETYPE_PNG) { $mime = 'image/png'; $ext = 'png'; }
        elseif (defined('IMAGETYPE_WEBP') && $img[2] === IMAGETYPE_WEBP) { $mime = 'image/webp'; $ext = 'webp'; }
    }
    if ($mime === '') { return $fail('รองรับเฉพาะรูป JPG, PNG หรือ WEBP'); }

    $url = rtrim((string)($cfg['base_url'] ?? 'https://api.thunder.in.th/v2'), '/') . '/verify/bank';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => ['image' => new CURLFile($tmp, $mime, 'slip.' . $ext)],
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $cfg['api_key']],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 40,
    ]);
    $resp = curl_exec($ch);
    $cerr = $resp === false ? curl_error($ch) : '';
    $st   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false) { return $fail('เชื่อมต่อ Thunder ไม่ได้: ' . $cerr); }
    $j = json_decode((string)$resp, true);
    if (!is_array($j)) {
        error_log('thunder verify HTTP ' . $st . ' ' . substr((string)$resp, 0, 300));
        return $fail('Thunder ตอบกลับผิดรูปแบบ (HTTP ' . $st . ')');
    }

    if (empty($j['success'])) {
        $code = (string)($j['error']['code'] ?? '');
        $msg  = (string)($j['error']['message'] ?? '');
        static $th = [
            'MISSING_API_KEY'      => 'ไม่ได้ส่ง API key',
            'INVALID_API_KEY'      => 'API key ไม่ถูกต้อง ตรวจไฟล์ thunder_config.php',
            'IP_NOT_ALLOWED'       => 'IP ของเซิร์ฟเวอร์นี้ไม่อยู่ใน IP Whitelist ของ Thunder (ตั้งค่าในแดชบอร์ด Thunder)',
            'QUOTA_EXCEEDED'       => 'โควต้าตรวจสลิปของ Thunder หมดแล้ว',
            'BRANCH_INACTIVE'      => 'API key นี้ถูกปิดใช้งาน',
            'SLIP_NOT_FOUND'       => 'ไม่พบ QR ในรูป หรือสลิปนี้ตรวจไม่พบในระบบธนาคาร',
            'SLIP_PENDING'         => 'สลิปธนาคารกรุงเทพที่เพิ่งโอนยังตรวจไม่ได้ รอสักครู่แล้วลองใหม่',
            'IMAGE_SIZE_TOO_LARGE' => 'รูปสลิปใหญ่เกิน 4 MB',
            'INVALID_IMAGE_FORMAT' => 'ไฟล์นี้ไม่ใช่รูปภาพที่ถูกต้อง',
        ];
        error_log('thunder verify not ok HTTP ' . $st . ' ' . substr((string)$resp, 0, 300));
        $txt = $th[$code] ?? ($msg !== '' ? $msg : 'ตรวจสลิปไม่ผ่าน');
        return $fail($txt . ($code !== '' ? ' [' . $code . ']' : ''));
    }

    $info = budget_slip_normalize($j);
    if ($info['trans_ref'] === '') { return $fail('Thunder ไม่ส่งเลขอ้างอิงสลิปกลับมา'); }
    return ['ok' => true, 'message' => 'ตรวจสอบสลิปแล้ว', 'info' => $info, 'raw' => (string)$resp];
}

/** เก็บรูปสลิปที่อัปโหลด → [ชื่อไฟล์|null, ข้อความผิดพลาด|null] */
function budget_slip_store(array $f): array
{
    $e = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($e === UPLOAD_ERR_INI_SIZE || $e === UPLOAD_ERR_FORM_SIZE) { return [null, 'ไฟล์สลิปใหญ่เกินที่เซิร์ฟเวอร์รับได้']; }
    if ($e !== UPLOAD_ERR_OK) { return [null, 'อัปโหลดสลิปไม่สำเร็จ (รหัส ' . $e . ')']; }
    $tmp = (string)($f['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp)) { return [null, 'ไฟล์สลิปไม่ถูกต้อง']; }
    if ((int)($f['size'] ?? 0) > BUDGET_SLIP_MAX_BYTES) { return [null, 'ไฟล์สลิปใหญ่เกิน 5 MB']; }

    $info = @getimagesize($tmp);
    $ext = '';
    if ($info) {
        if ($info[2] === IMAGETYPE_JPEG) { $ext = 'jpg'; }
        elseif ($info[2] === IMAGETYPE_PNG) { $ext = 'png'; }
        elseif (defined('IMAGETYPE_WEBP') && $info[2] === IMAGETYPE_WEBP) { $ext = 'webp'; }
    }
    if ($ext === '') { return [null, 'รองรับเฉพาะรูป JPG, PNG หรือ WEBP']; }
    if (!budget_ensure_slip_dir()) { return [null, 'สร้างโฟลเดอร์เก็บสลิปไม่ได้ (ตรวจสิทธิ์โฟลเดอร์)']; }

    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($tmp, budget_slip_dir() . '/' . $name)) {
        return [null, 'บันทึกไฟล์สลิปไม่สำเร็จ'];
    }
    return [$name, null];
}

/** ลบไฟล์สลิป (ตรวจชื่อไฟล์ก่อนเพื่อกันลบนอกโฟลเดอร์) */
function budget_slip_delete(?string $file): void
{
    if ($file && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $file)) {
        @unlink(budget_slip_dir() . '/' . $file);
    }
}
