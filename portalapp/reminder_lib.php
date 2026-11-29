<?php
/**
 * reminder_lib.php — ตรรกะเตือนโหวตกลับบ้าน / เวรใกล้ถึง (ใช้ร่วมกัน)
 *   - notify_on_close.php : เตือนรายคนตอนผู้ใช้ปิดหน้า/สลับออกจากแอป
 *   - push_cron.php       : เตือนทุกคนตามเวลา แม้ไม่เปิดแอปเลย
 * สองทางใช้ตาราง push_notify_log ร่วมกัน จึงไม่เตือนซ้ำกันเอง
 */

require_once __DIR__ . '/push_lib.php'; // push_send_all($conn, $payload, $studentId)
@include_once __DIR__ . '/vote_lib.php'; // vote_window()

const NC_COOLDOWN_VOTE = 6 * 3600;    // เตือนโหวตซ้ำได้ทุก 6 ชม.
const NC_COOLDOWN_DUTY = 12 * 3600;   // เตือนเวรซ้ำได้ทุก 12 ชม.
const NC_DUTY_DAYS     = [1, 3];      // เตือนเวรล่วงหน้า 1 และ 3 วัน
const NC_QUIET_FROM    = 21;          // cron ไม่ส่งตั้งแต่ 21:00 ...
const NC_QUIET_TO      = 7;           // ... ถึง 07:00 (เวลาไทย)
const NC_CRON_EVERY    = 900;         // cron ตรวจจริงทุก 15 นาที (เรียกถี่กว่านี้ก็ไม่ซ้ำ)
const NC_CRON_MAX_PUSH = 300;         // เพดานจำนวน push ต่อรอบ กัน request ยาวเกินไป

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

/** วันกำหนดกลับของรอบโหวตปัจจุบัน (null ถ้าหาไม่ได้) */
function nc_vote_target(mysqli $db): ?string
{
    try {
        if (function_exists('vote_window')) {
            $w = vote_window($db);
            return $w['target_date'] ?? null;
        }
    } catch (Throwable $e) {
        error_log('reminder_lib vote_window: ' . $e->getMessage());
    }
    return null;
}

/** ตรรกะเดียวกับ has_voted_this_week() ใน main.php; คืน [โหวตแล้วหรือยัง, วันที่เป้าหมาย] */
function nc_vote_state(mysqli $db, string $code): array
{
    $target = nc_vote_target($db);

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
 * กันส่งซ้ำแบบ atomic: จองสิทธิ์ด้วย INSERT IGNORE บน unique key (คน+ชนิด+อ้างอิง+ช่วงเวลา)
 * request ที่ยิงซ้อนกัน (เช่น hidden + pagehide หรือ cron ซ้อน) จะมีแค่ตัวเดียวที่ได้ affected_rows = 1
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

/** ส่ง push ไปทุกอุปกรณ์ของนักเรียนคนนี้ */
function nc_send_push(mysqli $db, string $code, array $payload): void
{
    push_send_all($db, $payload, $code);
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
    ];
}

function nc_vote_payload(): array
{
    return nc_payload('ยังไม่ได้โหวตกลับบ้าน', 'กรุณาแจ้งความประสงค์ในสัปดาห์นี้', 'fill.php', 'mtts-vote');
}

function nc_duty_payload(array $d): array
{
    $ref = $d['duty_date'] . '|' . $d['duty_name'];
    return nc_payload('เวร: ' . $d['duty_name'],
        'อีก ' . $d['days_left'] . ' วัน (' . date('d/m/Y', strtotime($d['duty_date'])) . ')',
        'duty.php', 'mtts-duty-' . md5($ref));
}

/**
 * รอบ cron: เตือนทุกคนที่มี subscription และยังไม่โหวต / มีเวรใน 1 หรือ 3 วัน
 * - ตรวจจริงทุก NC_CRON_EVERY วินาที (จองรอบด้วย nc_claim) เรียกถี่กว่านั้นจะข้ามเงียบ ๆ
 * - ไม่ส่งช่วงเวลาพัก (NC_QUIET_FROM–NC_QUIET_TO)
 * คืนสถิติ ['skipped' => เหตุผล หรือ '', 'vote' => n, 'duty' => n]
 */
function nc_run_reminders(mysqli $db): array
{
    $out = ['skipped' => '', 'vote' => 0, 'duty' => 0];

    $h = (int)date('G'); // เวลาไทย (db.php ตั้ง timezone ไว้แล้ว)
    if ($h >= NC_QUIET_FROM || $h < NC_QUIET_TO) { $out['skipped'] = 'quiet hours'; return $out; }

    nc_ensure_log_table($db);
    if (!nc_claim($db, '_cron', 'reminder', 'run', NC_CRON_EVERY)) { $out['skipped'] = 'ran recently'; return $out; }

    $budget = NC_CRON_MAX_PUSH;

    // --- โหวต: คนที่มี subscription แต่ยังไม่มีแถวใน weekly_votes ของวันกำหนดกลับ ---
    $target = nc_vote_target($db);
    if ($target) {
        $rows = nc_db_all($db,
            "SELECT DISTINCT p.student_id FROM push_subscriptions p
             WHERE p.student_id <> ''
               AND NOT EXISTS (SELECT 1 FROM weekly_votes v
                               WHERE v.student_code = p.student_id AND v.vote_date = ?)",
            's', [$target]);
        foreach ($rows as $r) {
            if ($budget <= 0) break;
            $code = (string)$r['student_id'];
            if (!nc_claim($db, $code, 'vote', $target, NC_COOLDOWN_VOTE)) continue;
            try { nc_send_push($db, $code, nc_vote_payload()); $out['vote']++; $budget--; }
            catch (Throwable $e) { error_log('reminder vote ' . $code . ': ' . $e->getMessage()); }
        }
    }

    // --- เวร: ใกล้ถึงใน 1 / 3 วัน ---
    $in = implode(',', array_map('intval', NC_DUTY_DAYS));
    $duties = nc_db_all($db,
        "SELECT d.student_code, d.duty_name, d.duty_date, DATEDIFF(d.duty_date, CURDATE()) AS days_left
         FROM student_duties d
         WHERE DATEDIFF(d.duty_date, CURDATE()) IN ($in)
           AND EXISTS (SELECT 1 FROM push_subscriptions p WHERE p.student_id = d.student_code)
         ORDER BY d.duty_date ASC");
    foreach ($duties as $d) {
        if ($budget <= 0) break;
        $code = trim((string)$d['student_code']);
        $ref  = $d['duty_date'] . '|' . $d['duty_name'];
        if (!nc_claim($db, $code, 'duty', $ref, NC_COOLDOWN_DUTY)) continue;
        try { nc_send_push($db, $code, nc_duty_payload($d)); $out['duty']++; $budget--; }
        catch (Throwable $e) { error_log('reminder duty ' . $code . ': ' . $e->getMessage()); }
    }

    return $out;
}
