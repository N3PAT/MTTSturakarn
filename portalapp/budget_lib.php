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
 */

const BUDGET_MAX_AMOUNT = 99999999.99;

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
}

/** ดึงรายการทั้งหมด (ใหม่สุดก่อน) ในรูปแบบพร้อมส่งให้ JS */
function budget_fetch(mysqli $conn, int $limit = 3000): array
{
    $limit = max(1, min(10000, $limit));
    $rs = $conn->query(
        "SELECT id, entry_type, entry_date, category, title, amount, doc_ref, note
           FROM budget_entries
          ORDER BY entry_date DESC, id DESC
          LIMIT $limit"
    );
    $rows = [];
    while ($r = $rs->fetch_assoc()) {
        $rows[] = [
            'id'       => (int)$r['id'],
            'type'     => $r['entry_type'] === 'income' ? 'income' : 'expense',
            'date'     => (string)$r['entry_date'],
            'category' => (string)$r['category'],
            'title'    => (string)$r['title'],
            'amount'   => (float)$r['amount'],
            'ref'      => (string)($r['doc_ref'] ?? ''),
            'note'     => (string)($r['note'] ?? ''),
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
