<?php
/**
 * fitness_ai.php — วิเคราะห์สถิติสมรรถภาพด้วย Gemini
 *   include จาก fitness.php = แสดงปุ่ม / เรียกตรงแบบ POST = ตอบ JSON
 * key อ่านจาก environment variable GEMINI_API_KEY เท่านั้น ห้ามเขียนลงในไฟล์
 */
if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    // เปลี่ยนเมื่อผลสอบหรือค่าเฉลี่ยเปลี่ยน ใช้ตรวจว่าคำตอบที่เก็บในเครื่องยังใช้ได้
    $ai_ver = md5('v2' . ($student_code ?? '') . json_encode($rounds ?? [])); ?>
<style>
  .ai-go{width:100%;padding:12px;border:0;border-radius:14px;background:var(--primary);color:#fff;font:600 .9rem 'Prompt',sans-serif;cursor:pointer}
  .ai-go:disabled{opacity:.6}
  .ai-sum{font-size:.95rem;font-weight:600;line-height:1.6;margin-bottom:10px}
  .ai-box{margin-top:8px;padding:12px 14px;border-radius:14px;background:#f6f7fb;font-size:.82rem;line-height:1.65}
  .ai-box h4{font-size:.76rem;margin-bottom:4px;color:var(--primary)}
  .ai-box.good{background:#ecfdf5}.ai-box.good h4{color:#047857}
  .ai-box.fix{background:#fff7ed}.ai-box.fix h4{color:#c2410c}
  .ai-box ul{padding-left:18px}
  .ai-day{display:flex;gap:10px;padding:5px 0;border-top:1px solid #e8eaf2}
  .ai-day:first-of-type{border-top:0}
  .ai-day b{flex:none;width:64px}
</style>
<div class="label">วิเคราะห์สถิติด้วย AI</div>
<section class="card chart-card">
  <button type="button" id="aiBtn" class="ai-go">ให้ AI วิเคราะห์สถิติของฉัน</button>
  <div id="aiAns" aria-live="polite"></div>
  <p style="margin-top:8px;font-size:.68rem;color:var(--mute)">AI อาจผิดพลาดได้ ให้ปรึกษาครูฝึกก่อนเพิ่มการฝึกหนัก</p>
</section>
<script>
(function () {
  var VER = '<?= $ai_ver ?>';
  var b = document.getElementById('aiBtn'), a = document.getElementById('aiAns');
  function el(parent, tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    parent.appendChild(n);
    return n;
  }
  function box(title, cls) {
    var n = el(a, 'div', 'ai-box ' + (cls || ''));
    el(n, 'h4', null, title);
    return n;
  }
  function show(d) {
    a.textContent = '';
    el(a, 'div', 'ai-sum', d.summary);
    el(box('จุดแข็ง', 'good'), 'div', null, d.strength);
    el(box('ควรพัฒนา', 'fix'), 'div', null, d.improve);
    var ul = el(box('เป้าครั้งหน้า'), 'ul');
    (d.goals || []).forEach(function (g) { el(ul, 'li', null, g); });
    var plan = box('แผน 1 สัปดาห์');
    (d.plan || []).forEach(function (p) {
      var row = el(plan, 'div', 'ai-day');
      el(row, 'b', null, p.day);
      el(row, 'span', null, p.task);
    });
    b.style.display = 'none';
  }
  try {
    var saved = JSON.parse(localStorage.getItem('fitai'));
    if (saved && saved.v === VER) show(saved.d);
  } catch (e) {}

  b.addEventListener('click', function () {
    b.disabled = true;
    a.textContent = 'กำลังวิเคราะห์...';
    fetch('fitness_ai.php', { method: 'POST', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.text().then(function (t) {
        try { return JSON.parse(t); }
        catch (e) { return { error: 'เซิร์ฟเวอร์ตอบผิดรูปแบบ (HTTP ' + r.status + ') กรุณาแจ้งผู้ดูแล' }; }
      }); })
      .then(function (d) {
        if (!d.data) { a.textContent = d.error; b.disabled = false; return; }
        show(d.data);
        try { localStorage.setItem('fitai', JSON.stringify({ v: VER, d: d.data })); } catch (e) {}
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

    // ส่งเฉพาะ 2 ครั้งล่าสุดแบบย่อ เพื่อประหยัด token
    $data_in = [];
    foreach (array_slice($stats, -2) as $r) {
        $row = ['round' => (int)$r['round_no'], 'rank' => $r['my_rank'] . '/' . $r['n'], 'total' => [(int)$r['total_score'], (float)$r['avg_total']]];
        foreach (['pullup' => 'pullups', 'pushup' => 'pushups', 'situp' => 'situps', 'run' => 'run_sec'] as $k => $raw) {
            $row[$k] = [(int)$r[$raw], (int)$r['score_' . $k], (float)$r['avg_' . $k]];
        }
        $data_in[] = $row;
    }

    $model = getenv('GEMINI_MODEL') ?: 'gemini-3.5-flash-lite';
    $prompt = "โค้ชฟิตเนสของนักเรียนวัยรุ่น รายการ=[ผลดิบ,คะแนนเต็ม100,ค่าเฉลี่ยรุ่น] total=[ของฉัน,เฉลี่ย] เต็ม400 run คือวินาที ยิ่งน้อยยิ่งดี "
        . "ตอบภาษาไทยง่ายๆ สั้น ให้กำลังใจ ใช้เฉพาะตัวเลขที่ให้: summary 1 ประโยค, strength และ improve อย่างละ 1 ประโยค, "
        . "goals 2-3 ข้อสั้นๆ ที่ทำได้จริง (เวลาวิ่งเขียนเป็น นาที:วินาที), plan 7 วันมีวันพัก วันละไม่เกิน 12 คำ\n"
        . json_encode($data_in);
    $hash = md5($model . $prompt);

    $str = ['type' => 'STRING'];
    $schema = ['type' => 'OBJECT', 'required' => ['summary', 'strength', 'improve', 'goals', 'plan'], 'properties' => [
        'summary' => $str, 'strength' => $str, 'improve' => $str,
        'goals' => ['type' => 'ARRAY', 'items' => $str],
        'plan' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'required' => ['day', 'task'], 'properties' => ['day' => $str, 'task' => $str]]],
    ]];

    // ใช้คำตอบเดิมถ้าสถิติไม่เปลี่ยน
    $conn->query('CREATE TABLE IF NOT EXISTS fitness_ai_cache (
        student_code VARCHAR(20) PRIMARY KEY, data_hash CHAR(32) NOT NULL, answer TEXT NOT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) DEFAULT CHARSET=utf8mb4');
    $st = $conn->prepare('SELECT answer FROM fitness_ai_cache WHERE student_code = ? AND data_hash = ?');
    $st->bind_param('ss', $code, $hash);
    $st->execute();
    if ($hit = $st->get_result()->fetch_assoc()) reply(['data' => json_decode($hit['answer'], true)]);

    $key = getenv('GEMINI_API_KEY');
    if (!$key) reply(['error' => 'ยังไม่ได้ตั้งค่า AI กรุณาแจ้งผู้ดูแล'], 500);

    $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
        CURLOPT_POSTFIELDS => json_encode([
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => ['responseMimeType' => 'application/json', 'responseSchema' => $schema, 'maxOutputTokens' => 2000],
        ], JSON_UNESCAPED_UNICODE),
    ]);
    $res = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = json_decode((string)$res, true);
    $text = trim(implode('', array_column($data['candidates'][0]['content']['parts'] ?? [], 'text')));
    $answer = json_decode($text, true);
    if ($status !== 200 || empty($answer['summary'])) {
        error_log('fitness_ai HTTP ' . $status . ': ' . substr((string)$res, 0, 300));
        reply(['error' => 'AI ไม่พร้อมใช้งาน (รหัส ' . $status . ') ลองใหม่ภายหลัง'], 502);
    }

    $st = $conn->prepare('REPLACE INTO fitness_ai_cache (student_code, data_hash, answer) VALUES (?, ?, ?)');
    $st->bind_param('sss', $code, $hash, $text);
    $st->execute();
    reply(['data' => $answer]);
} catch (Throwable $e) {
    error_log('fitness_ai: ' . $e->getMessage());
    reply(['error' => 'ระบบขัดข้อง (S2) ลองใหม่ภายหลัง'], 500);
}
