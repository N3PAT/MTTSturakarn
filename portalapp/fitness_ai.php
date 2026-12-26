<?php
/**
 * fitness_ai.php — วิเคราะห์สถิติสมรรถภาพด้วย Gemini
 *   include จาก fitness.php = แสดงปุ่ม / เรียกตรงแบบ POST = ตอบ JSON
 * key อ่านจาก environment variable GEMINI_API_KEY เท่านั้น ห้ามเขียนลงในไฟล์
 */
if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) { ?>
<div class="label">วิเคราะห์สถิติด้วย AI</div>
<section class="card chart-card">
  <button type="button" id="aiBtn" style="width:100%;padding:12px;border:0;border-radius:14px;background:var(--primary);color:#fff;font:600 .9rem 'Prompt',sans-serif;cursor:pointer">ให้ AI วิเคราะห์สถิติของฉัน</button>
  <div id="aiAns" aria-live="polite" style="margin-top:10px;font-size:.82rem;line-height:1.7;white-space:pre-line"></div>
  <p style="margin-top:8px;font-size:.68rem;color:var(--mute)">AI อาจผิดพลาดได้ ให้ปรึกษาครูฝึกก่อนเพิ่มการฝึกหนัก</p>
</section>
<script>
(function () {
  var b = document.getElementById('aiBtn'), a = document.getElementById('aiAns');
  b.addEventListener('click', function () {
    b.disabled = true;
    a.textContent = 'กำลังวิเคราะห์...';
    fetch('fitness_ai.php', { method: 'POST', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.text().then(function (t) {
        try { return JSON.parse(t); }
        catch (e) { return { error: 'เซิร์ฟเวอร์ตอบผิดรูปแบบ (HTTP ' + r.status + ') กรุณาแจ้งผู้ดูแล' }; }
      }); })
      .then(function (d) {
        a.textContent = d.text || d.error;
        if (d.text) b.style.display = 'none'; else b.disabled = false;
      })
      .catch(function () { a.textContent = 'เชื่อมต่อไม่ได้ ลองใหม่อีกครั้ง'; b.disabled = false; });
  });
})();
</script>
<?php
    return;
}

ob_start(); // กันข้อความจากไฟล์อื่นปนกับ JSON
ini_set('display_errors', 0);
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(array $d, int $code = 200): void
{
    $GLOBALS['replied'] = true;
    $stray = trim((string)ob_get_clean());
    if ($stray !== '') error_log('fitness_ai stray output: ' . substr($stray, 0, 300));
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit();
}

// ถ้าสคริปต์หยุดก่อนตอบ (fatal error หรือ die ใน db.php) ให้ตอบ JSON แทน
register_shutdown_function(function () {
    if (!empty($GLOBALS['replied'])) return;
    $err = error_get_last();
    $out = trim((string)ob_get_clean());
    error_log('fitness_ai stopped: ' . ($err['message'] ?? substr($out, 0, 300)));
    if (!headers_sent()) http_response_code(500);
    echo json_encode(['error' => 'ระบบขัดข้อง (S1) กรุณาแจ้งผู้ดูแล'], JSON_UNESCAPED_UNICODE);
});

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch' || empty($_SESSION['student_code'])) {
    reply(['error' => 'กรุณาเข้าสู่ระบบใหม่'], 403);
}
$code = (string)$_SESSION['student_code'];
session_write_close();

try {
    require_once 'db.php';
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn->set_charset('utf8mb4');

    // สถิติของตัวเองเทียบกับรุ่น (ไม่ส่งชื่อหรือรหัสให้ AI)
    $st = $conn->prepare(
        "SELECT fr.round_no, r.pullups, r.pushups, r.situps, r.run_sec,
                r.score_pullup, r.score_pushup, r.score_situp, r.score_run, r.total_score,
                COUNT(o.total_score) AS n,
                ROUND(AVG(o.score_pullup),1) AS avg_pullup, ROUND(AVG(o.score_pushup),1) AS avg_pushup,
                ROUND(AVG(o.score_situp),1) AS avg_situp, ROUND(AVG(o.score_run),1) AS avg_run,
                ROUND(AVG(o.total_score),1) AS avg_total,
                SUM(o.total_score > r.total_score) + 1 AS my_rank
           FROM fitness_results r
           JOIN fitness_rounds fr ON fr.id = r.round_id
           JOIN fitness_results o ON o.round_id = r.round_id AND o.status = 'tested'
          WHERE r.student_code = ? AND r.status = 'tested'
          GROUP BY r.round_id, fr.round_no, r.pullups, r.pushups, r.situps, r.run_sec,
                   r.score_pullup, r.score_pushup, r.score_situp, r.score_run, r.total_score
          ORDER BY fr.round_no"
    );
    $st->bind_param('s', $code);
    $st->execute();
    $stats = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    if (!$stats) reply(['error' => 'ยังไม่มีผลทดสอบให้วิเคราะห์']);

    $model = getenv('GEMINI_MODEL') ?: 'gemini-3.5-flash-lite';
    $prompt = "คุณเป็นโค้ชสมรรถภาพของนักเรียนช่างฝีมือทหาร (วัยรุ่น) วิเคราะห์สถิติ JSON ด้านล่าง "
        . "คะแนนเต็มรายการละ 100 รวม 400, run_sec ยิ่งน้อยยิ่งดี "
        . "ตอบภาษาไทยไม่เกิน 180 คำ ข้อความธรรมดา ไม่ใช้ markdown บอก: แนวโน้ม จุดแข็ง จุดที่ควรพัฒนา "
        . "เป้าครั้งหน้าที่ทำได้จริง และแผนฝึก 1 สัปดาห์ที่ปลอดภัยมีวันพัก ใช้เฉพาะตัวเลขที่ให้มา\n"
        . json_encode($stats);
    $hash = md5($model . $prompt);

    // ใช้คำตอบเดิมถ้าสถิติไม่เปลี่ยน
    $conn->query('CREATE TABLE IF NOT EXISTS fitness_ai_cache (
        student_code VARCHAR(20) PRIMARY KEY, data_hash CHAR(32) NOT NULL, answer TEXT NOT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) DEFAULT CHARSET=utf8mb4');
    $st = $conn->prepare('SELECT answer FROM fitness_ai_cache WHERE student_code = ? AND data_hash = ?');
    $st->bind_param('ss', $code, $hash);
    $st->execute();
    if ($hit = $st->get_result()->fetch_assoc()) reply(['text' => $hit['answer']]);

    $key = getenv('GEMINI_API_KEY');
    if (!$key) reply(['error' => 'ยังไม่ได้ตั้งค่า AI กรุณาแจ้งผู้ดูแล'], 500);

    $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
        CURLOPT_POSTFIELDS => json_encode(['contents' => [['parts' => [['text' => $prompt]]]]], JSON_UNESCAPED_UNICODE),
    ]);
    $res = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = json_decode((string)$res, true);
    $text = trim(implode('', array_column($data['candidates'][0]['content']['parts'] ?? [], 'text')));
    if ($status !== 200 || $text === '') {
        error_log('fitness_ai HTTP ' . $status . ': ' . substr((string)$res, 0, 300));
        reply(['error' => 'AI ไม่พร้อมใช้งาน (รหัส ' . $status . ') ลองใหม่ภายหลัง'], 502);
    }

    $st = $conn->prepare('REPLACE INTO fitness_ai_cache (student_code, data_hash, answer) VALUES (?, ?, ?)');
    $st->bind_param('sss', $code, $hash, $text);
    $st->execute();
    reply(['text' => $text]);
} catch (Throwable $e) {
    error_log('fitness_ai: ' . $e->getMessage());
    reply(['error' => 'ระบบขัดข้อง (S2) ลองใหม่ภายหลัง'], 500);
}
