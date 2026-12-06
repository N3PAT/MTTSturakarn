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
 *   - แอดมินอัปโหลดรูปสลิป → อ่าน QR บนสลิป (ฝั่งเบราว์เซอร์) → ตรวจกับ KBank Open API
 *     (Slip Verification: POST /v1/verslip/kbank/verify ส่ง sendingBank + transRef)
 *   - เก็บรูปไว้ในโฟลเดอร์ budget_slips/ (ปิดไม่ให้เข้าตรง ต้องผ่าน budget_slip.php)
 *   - เก็บผลตรวจแบบย่อ (slip_info) และ JSON เต็มจากธนาคาร (slip_raw) ลงตาราง
 *   - ค่าตั้งของ K API อยู่ในไฟล์ kbank_config.php (โฟลเดอร์หลักที่เดียว) ดู kbank_config.sample.php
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
 *  สลิป: อ่าน QR / ตรวจกับ KBank / เก็บรูป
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

/** แยก TLV แบบ EMV (แท็ก 2 หลัก + ความยาว 2 หลัก + ค่า) */
function budget_tlv(string $s): array
{
    $out = [];
    $i = 0;
    $n = strlen($s);
    while ($i + 4 <= $n) {
        $tag = substr($s, $i, 2);
        $len = substr($s, $i + 2, 2);
        if (!ctype_digit($tag) || !ctype_digit($len)) { return []; }
        $len = (int)$len;
        $val = substr($s, $i + 4, $len);
        if (strlen($val) !== $len) { return []; }
        $out[$tag] = $val;
        $i += 4 + $len;
    }
    return $out;
}

/**
 * อ่านข้อความใน QR ของสลิปโอน → ['bank' => '014', 'ref' => '...'] หรือ null
 * รูปแบบ: 00{len}[ 00 06 000001 | 01 03 {ธนาคารผู้ส่ง} | 02 {len} {transRef} ] 5102TH 9104{CRC}
 */
function budget_slip_parse_qr(string $payload): ?array
{
    $payload = trim($payload);
    if ($payload === '' || strlen($payload) > 300) { return null; }
    $top = budget_tlv($payload);
    if (!isset($top['00'])) { return null; }
    $in = budget_tlv($top['00']);
    $bank = $in['01'] ?? '';
    $ref  = $in['02'] ?? '';
    if (!preg_match('/^\d{3}$/', $bank)) { return null; }
    if (!preg_match('/^[A-Za-z0-9]{10,40}$/', $ref)) { return null; }
    return ['bank' => $bank, 'ref' => $ref];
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

/** ค่าตั้ง K API จาก kbank_config.php (null = ยังไม่ได้ตั้ง) */
function budget_kbank_config(): ?array
{
    $f = budget_base_dir() . '/kbank_config.php';
    if (!is_file($f)) { return null; }
    $c = require $f;
    if (!is_array($c) || empty($c['consumer_key']) || empty($c['consumer_secret'])) { return null; }
    return $c;
}

/** เรียก HTTP ด้วย cURL (รองรับ mTLS ตามใบรับรองของ KBank) → [status, body, error] */
function budget_http(string $url, array $headers, string $body, array $cfg): array
{
    if (!function_exists('curl_init')) { return [0, '', 'เซิร์ฟเวอร์ไม่มี cURL']; }
    $ch = curl_init($url);
    $opt = [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 25,
    ];
    if (!empty($cfg['cert_path'])) { $opt[CURLOPT_SSLCERT] = $cfg['cert_path']; }
    if (!empty($cfg['key_path']))  { $opt[CURLOPT_SSLKEY]  = $cfg['key_path']; }
    if (!empty($cfg['key_password'])) { $opt[CURLOPT_KEYPASSWD] = $cfg['key_password']; }
    curl_setopt_array($ch, $opt);
    $resp = curl_exec($ch);
    $err  = $resp === false ? curl_error($ch) : '';
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $resp === false ? '' : (string)$resp, $err];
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

/** ขอ access token (OAuth2 client credentials) และเก็บแคชไว้ ~20 นาที → [token|null, error|null] */
function budget_kbank_token(array $cfg): array
{
    $cacheFile = budget_slip_dir() . '/.kbank_token.json';
    if (is_file($cacheFile)) {
        $c = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($c) && !empty($c['token']) && (int)($c['exp'] ?? 0) > time() + 30) {
            return [(string)$c['token'], null];
        }
    }

    $base = rtrim((string)($cfg['base_url'] ?? 'https://openapi.kasikornbank.com'), '/');
    $path = (string)($cfg['token_path'] ?? '/v2/oauth/token');
    $headers = [
        'Authorization: Basic ' . base64_encode($cfg['consumer_key'] . ':' . $cfg['consumer_secret']),
        'Content-Type: application/x-www-form-urlencoded',
    ];
    foreach ((array)($cfg['extra_headers'] ?? []) as $h) { $headers[] = (string)$h; }

    [$st, $body, $err] = budget_http($base . $path, $headers, 'grant_type=client_credentials', $cfg);
    if ($err !== '') { return [null, 'เชื่อมต่อ KBank ไม่ได้: ' . $err]; }
    $j = json_decode($body, true);
    if ($st !== 200 || !is_array($j) || empty($j['access_token'])) {
        error_log('kbank token HTTP ' . $st . ' ' . substr($body, 0, 300));
        return [null, 'ขอ token จาก KBank ไม่สำเร็จ (HTTP ' . $st . ') ตรวจ consumer key/secret และใบรับรอง'];
    }
    $ttl = (int)($j['expires_in'] ?? 1200);
    $ttl = max(120, min(1200, $ttl - 60));
    if (budget_ensure_slip_dir()) {
        @file_put_contents($cacheFile, json_encode(['token' => $j['access_token'], 'exp' => time() + $ttl]), LOCK_EX);
    }
    return [(string)$j['access_token'], null];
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

/** วันที่/เวลาจากสลิป → [Y-m-d, H:i] (รองรับ 20241225, ISO, ปี พ.ศ.) */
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

/** ทำผลตอบกลับของ KBank ให้เป็นรูปแบบย่อที่ใช้แสดงผล (อ่านหลายชื่อคีย์เผื่อรูปแบบต่างกัน) */
function budget_slip_normalize(array $j, array $p): array
{
    $d = (isset($j['data']) && is_array($j['data'])) ? $j['data'] : $j;
    $s = (isset($d['sender']) && is_array($d['sender'])) ? $d['sender'] : [];
    $r = (isset($d['receiver']) && is_array($d['receiver'])) ? $d['receiver'] : [];

    $acct = function (array $x): string {
        $v = budget_pick($x['account'] ?? [], ['value', 'no', 'number']);
        if ($v === '') { $v = budget_pick($x['proxy'] ?? [], ['value']); }
        if ($v === '') { $v = budget_pick($x, ['accountNo', 'accountNumber']); }
        return $v;
    };

    $from = budget_pick($d, ['sendingBank']) ?: $p['bank'];
    $to   = budget_pick($d, ['receivingBank']);
    [$date, $time] = budget_slip_datetime(
        budget_pick($d, ['transDate', 'transactionDate', 'date']),
        budget_pick($d, ['transTime', 'transactionTime', 'time'])
    );
    $amt = str_replace(',', '', budget_pick($d, ['amount', 'paidLocalAmount']));
    $fee = str_replace(',', '', budget_pick($d, ['transFeeAmount', 'fee']));

    return [
        'trans_ref'        => budget_pick($d, ['transRef']) ?: $p['ref'],
        'bank_from'        => $from,
        'bank_from_name'   => budget_bank_name($from),
        'bank_to'          => $to,
        'bank_to_name'     => $to !== '' ? budget_bank_name($to) : '',
        'sender_name'      => budget_pick($s, ['displayName', 'name', 'accountName']),
        'sender_account'   => $acct($s),
        'receiver_name'    => budget_pick($r, ['displayName', 'name', 'accountName']),
        'receiver_account' => $acct($r),
        'amount'           => is_numeric($amt) ? round((float)$amt, 2) : 0.0,
        'fee'              => is_numeric($fee) ? round((float)$fee, 2) : 0.0,
        'date'             => $date,
        'time'             => $time,
        'ref1'             => budget_pick($d, ['ref1']),
        'ref2'             => budget_pick($d, ['ref2']),
        'ref3'             => budget_pick($d, ['ref3']),
    ];
}

/**
 * ตรวจสลิปกับ KBank Open API
 * คืน ['ok'=>bool, 'message'=>string, 'info'=>array|null, 'raw'=>string|null]
 */
function budget_slip_verify(array $p): array
{
    $fail = function (string $m): array { return ['ok' => false, 'message' => $m, 'info' => null, 'raw' => null]; };

    $cfg = budget_kbank_config();
    if ($cfg === null) {
        return $fail('ยังไม่ได้ตั้งค่า K API — สร้างไฟล์ kbank_config.php (ดู kbank_config.sample.php)');
    }
    [$token, $err] = budget_kbank_token($cfg);
    if ($token === null) { return $fail((string)$err); }

    $base = rtrim((string)($cfg['base_url'] ?? 'https://openapi.kasikornbank.com'), '/');
    $path = (string)($cfg['verify_path'] ?? '/v1/verslip/kbank/verify');
    $body = json_encode([
        'rqUID' => bin2hex(random_bytes(16)),
        'rqDt'  => date('c'),
        'data'  => ['sendingBank' => $p['bank'], 'transRef' => $p['ref']],
    ], JSON_UNESCAPED_UNICODE);
    $headers = [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
    ];
    foreach ((array)($cfg['extra_headers'] ?? []) as $h) { $headers[] = (string)$h; }

    [$st, $resp, $cerr] = budget_http($base . $path, $headers, (string)$body, $cfg);
    if ($cerr !== '') { return $fail('เชื่อมต่อ KBank ไม่ได้: ' . $cerr); }
    if ($st === 401) {
        @unlink(budget_slip_dir() . '/.kbank_token.json');
        return $fail('KBank ปฏิเสธการยืนยันตัวตน (401) ลองใหม่อีกครั้ง');
    }
    $j = json_decode($resp, true);
    if (!is_array($j)) {
        error_log('kbank verify HTTP ' . $st . ' ' . substr($resp, 0, 300));
        return $fail('KBank ตอบกลับผิดรูปแบบ (HTTP ' . $st . ')');
    }

    $msg = strtoupper(trim(budget_pick($j, ['statusMessage', 'status_message'])));
    $dataOk = isset($j['data']) && is_array($j['data']) && !empty($j['data']);
    if ($st !== 200 || $msg !== 'SUCCESS' || !$dataOk) {
        $why = budget_pick($j, ['statusMessage', 'statusDesc', 'message']);
        error_log('kbank verify not ok HTTP ' . $st . ' ' . substr($resp, 0, 300));
        return $fail('KBank ไม่พบหรือไม่ยืนยันสลิปนี้' . ($why !== '' ? ' (' . $why . ')' : ''));
    }

    return [
        'ok'      => true,
        'message' => 'ตรวจสอบกับ KBank แล้ว',
        'info'    => budget_slip_normalize($j, $p),
        'raw'     => $resp,
    ];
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
