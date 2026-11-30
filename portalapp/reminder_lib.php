<?php
/**
 * reminder_lib.php — ตรรกะเตือนโหวตกลับบ้าน / เวรใกล้ถึง (ใช้ร่วมกัน)
 *   - notify_on_close.php : เตือนรายคนตอนผู้ใช้ปิดหน้า/สลับออกจากแอป
 *   - push_cron.php       : เตือนทุกคนตามเวลา แม้ไม่เปิดแอปเลย
 * สองทางใช้ตาราง push_notify_log ร่วมกัน จึงไม่เตือนซ้ำกันเอง
 */

require_once __DIR__ . '/push_lib.php'; // push_send_all($conn, $payload, $studentId)
if (is_file(__DIR__ . '/vote_lib.php')) {
    require_once __DIR__ . '/vote_lib.php'; // vote_window()
}
if (is_file(__DIR__ . '/duty_core.php')) {
    require_once __DIR__ . '/duty_core.php'; // duty_codes_for_date() — ตารางเวรหมุนเวียน
}

const NC_COOLDOWN_VOTE = 6 * 3600;    // เตือนโหวตซ้ำได้ทุก 6 ชม.
const NC_COOLDOWN_DUTY = 12 * 3600;   // เตือนเวรซ้ำได้ทุก 12 ชม.
const NC_DUTY_DAYS     = [1, 3];      // เตือนเวรล่วงหน้า 1 และ 3 วัน
const NC_SHIFTS        = ['ผลัดที่ 1', 'ผลัดที่ 2', 'ผลัดที่ 3', 'ผลัดที่ 4'];                 // ต้องตรงกับ duty.php
const NC_LOCATIONS     = ['จุดที่ 4 อาคารยานยนต์', 'จุดที่ 5 ผฟอ.', 'จุดที่ 6 กศน.', 'จุดที่ 3 โรงรถ บก.หน้า']; // ต้องตรงกับ duty.php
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

/**
 * เวรทั้งหมดของวัน $date ตามตารางหมุนเวียน (duty_core.php) รวมการแทนเวรที่อนุมัติแล้ว
 * ตรรกะเดียวกับ duty.php: slot ที่ i → ผลัด = i div 4, จุด = i mod 4
 * คืน [รหัสผู้อยู่เวรจริง => ['ผลัดที่ 1 จุดที่ 4 ...', ...]]
 */
function nc_duty_day(mysqli $db, string $date): array
{
    static $memo = [];
    if (isset($memo[$date])) return $memo[$date];

    $out = [];
    if (!function_exists('duty_codes_for_date')) {
        error_log('reminder_lib: duty_core.php not found or duty_codes_for_date missing');
        return $memo[$date] = $out;
    }

    try {
        $start = defined('START_DATE')
            ? START_DATE
            : (defined('DUTY_CORE_START_DATE') ? DUTY_CORE_START_DATE : date('Y-m-d'));

        $slots = duty_codes_for_date($db, $date, $start);
        if (!is_array($slots)) {
            return $memo[$date] = $out;
        }

        $swaps = []; // คนขอแทน => คนไปเข้าแทน (เฉพาะที่อนุมัติแล้ว)
        foreach (nc_db_all($db,
            "SELECT requester_code, replacement_code FROM duty_swaps
             WHERE duty_date = ? AND (status = 'approved' OR status = '1')", 's', [$date]) as $sw) {
            $swaps[trim((string)$sw['requester_code'])] = trim((string)$sw['replacement_code']);
        }

        $perShift = count(NC_LOCATIONS);
        foreach ($slots as $i => $orig) {
            $orig   = trim((string)$orig);
            $holder = $orig;
            $extra  = '';
            if (isset($swaps[$orig])) { $holder = $swaps[$orig]; $extra = ' (เข้าแทน)'; }
            if ($holder === '') continue;

            $shiftIdx = intdiv((int)$i, $perShift);
            $shift    = NC_SHIFTS[$shiftIdx] ?? ('ผลัดที่ ' . ($shiftIdx + 1));
            $out[$holder][] = $shift . $extra . ' ' . NC_LOCATIONS[(int)$i % $perShift];
        }
    } catch (Throwable $e) {
        error_log('reminder_lib nc_duty_day (' . $date . '): ' . $e->getMessage());
    }

    return $memo[$date] = $out;
}

/** เวรของนักเรียนคนนี้ในอีก NC_DUTY_DAYS วัน — รูปแบบแถวเดิม: duty_name, duty_date, days_left */
function nc_upcoming_duties(mysqli $db, string $code): array
{
    $rows = [];
    foreach (NC_DUTY_DAYS as $off) {
        $date = date('Y-m-d', strtotime('+' . (int)$off . ' days'));
        foreach (nc_duty_day($db, $date)[$code] ?? [] as $label) {
            $rows[] = ['duty_name' => $label, 'duty_date' => $date, 'days_left' => (int)$off];
        }
    }
    return $rows;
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

/** ปลดล็อกสิทธิ์กรณีเกิดข้อผิดพลาดระหว่างรัน จะได้ไม่ค้างรอจนครบ cooldown */
function nc_release_claim(mysqli $db, string $code, string $kind, string $ref, int $cooldown): void
{
    $bucket = intdiv(time(), $cooldown);
    $stmt = $db->prepare(
        "DELETE FROM push_notify_log
         WHERE student_code = ? AND kind = ? AND ref_key = ? AND bucket = ?");
    if (!$stmt) return;
    $stmt->bind_param('sssi', $code, $kind, $ref, $bucket);
    $stmt->execute();
    $stmt->close();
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
        'tag'   => $tag,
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
 */
function nc_run_reminders(mysqli $db): array
{
    $out = ['skipped' => '', 'vote' => 0, 'duty' => 0];

    $h = (int)date('G'); // เวลาไทย (db.php ตั้ง timezone ไว้แล้ว)
    if ($h >= NC_QUIET_FROM || $h < NC_QUIET_TO) {
        $out['skipped'] = 'quiet hours';
        return $out;
    }

    nc_ensure_log_table($db);
    if (!nc_claim($db, '_cron', 'reminder', 'run', NC_CRON_EVERY)) {
        $out['skipped'] = 'ran recently';
        return $out;
    }

    try {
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
                try {
                    nc_send_push($db, $code, nc_vote_payload());
                    $out['vote']++;
                    $budget--;
                } catch (Throwable $e) {
                    nc_release_claim($db, $code, 'vote', $target, NC_COOLDOWN_VOTE);
                    error_log('reminder vote ' . $code . ': ' . $e->getMessage());
                }
            }
        }

        // --- เวร: ใกล้ถึงใน 1 / 3 วัน (ตารางหมุนเวียน + แทนเวร) เฉพาะคนที่มี subscription ---
        $subscribed = [];
        foreach (nc_db_all($db, "SELECT DISTINCT student_id FROM push_subscriptions WHERE student_id <> ''") as $r) {
            $subscribed[trim((string)$r['student_id'])] = true;
        }
        foreach (NC_DUTY_DAYS as $off) {
            $date = date('Y-m-d', strtotime('+' . (int)$off . ' days'));
            foreach (nc_duty_day($db, $date) as $code => $labels) {
                $code = (string)$code;
                if (!isset($subscribed[$code])) continue;
                foreach ($labels as $label) {
                    if ($budget <= 0) break 3;
                    $d = ['duty_name' => $label, 'duty_date' => $date, 'days_left' => (int)$off];
                    $ref = $date . '|' . $label;
                    if (!nc_claim($db, $code, 'duty', $ref, NC_COOLDOWN_DUTY)) continue;
                    try {
                        nc_send_push($db, $code, nc_duty_payload($d));
                        $out['duty']++;
                        $budget--;
                    } catch (Throwable $e) {
                        nc_release_claim($db, $code, 'duty', $ref, NC_COOLDOWN_DUTY);
                        error_log('reminder duty ' . $code . ': ' . $e->getMessage());
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // คืนสิทธิ์รอบ cron ถ้าเกิดข้อผิดพลาดกลางทาง จะได้ไม่ต้องรอ 15 นาที
        nc_release_claim($db, '_cron', 'reminder', 'run', NC_CRON_EVERY);
        throw $e;
    }

    return $out;
}
