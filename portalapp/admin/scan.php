<?php
/**
 * scan.php — หน้าสแกนกระดาษคำตอบ OMR สมรรถภาพทางกาย (MTTS)  · วางไว้โฟลเดอร์ admin/ ข้าง admin_fitness_entry.php
 *  - อัปโหลดรูป/ไฟล์สแกน หรือถ่ายจากกล้อง (รองรับแผ่นที่ตัดแล้ว และ A4 แนวนอนทั้งหน้า 3 แผ่น)
 *  - อ่านรหัส 5 หลัก + ดึงข้อ/ดันพื้น/ลุกนั่ง/วิ่ง ในเบราว์เซอร์ ให้ตรวจ/แก้ไขก่อนบันทึก
 *  - บันทึกลง fitness_results ตารางเดียวกับ admin_fitness_entry.php และคิดคะแนนใหม่ฝั่งเซิร์ฟเวอร์ตาม fitness_standards.php
 * ไฟล์ที่ต้องมี: db.php, fitness_standards.php
 */
date_default_timezone_set('Asia/Bangkok');
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/fitness_standards.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const ADMIN_LOGIN_URL = 'admin_login.php';
const ADMIN_SESSION_KEYS = ['admin_id', 'admin_username', 'admin_user', 'admin', 'admin_logged_in', 'is_admin'];

function admin_identity(): ?string
{
    foreach (ADMIN_SESSION_KEYS as $k) {
        if (!empty($_SESSION[$k])) {
            $v = $_SESSION[$k];
            return (is_scalar($v) && $v !== true) ? substr((string)$v, 0, 50) : 'admin';
        }
    }
    return null;
}
if (admin_identity() === null) { header('Location: ' . ADMIN_LOGIN_URL); exit(); }
if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }
$csrf = (string)$_SESSION['csrf_token'];
$conn->set_charset('utf8mb4');

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function cut(string $s, int $n): string { return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n); }
function fit_int($v, int $min, int $max): ?int
{
    if ($v === null || $v === '' || !is_numeric($v)) return null;
    $n = (int)round((float)$v);
    return ($n < $min || $n > $max) ? null : $n;
}
function json_out(array $d, int $http = 200): void
{
    while (ob_get_level()) { ob_end_clean(); }
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

$action = $_GET['action'] ?? '';

/* ---------- ค้นชื่อ/อายุ/ผลเดิมจากรหัสนักเรียน ---------- */
if ($action === 'lookup') {
    $rid = (int)($_GET['round'] ?? 0);
    $codes = array_values(array_unique(array_filter(
        explode(',', (string)($_GET['codes'] ?? '')),
        fn($c) => preg_match('/^\d{5}$/', $c) === 1
    )));
    $out = [];
    if ($codes) {
        try {
            $in = implode(',', array_fill(0, count($codes), '?'));
            $st = $conn->prepare("SELECT s.student_code, s.prefix, s.first_name, s.last_name, s.gender, s.age AS s_age,
                                         r.age AS r_age, r.pullups, r.pushups, r.situps, r.run_sec
                                    FROM students s
                                    LEFT JOIN fitness_results r ON r.round_id = ? AND r.student_code = s.student_code
                                   WHERE s.student_code IN ($in)");
            $st->bind_param('i' . str_repeat('s', count($codes)), $rid, ...$codes);
            $st->execute();
            $rs = $st->get_result();
            while ($r = $rs->fetch_assoc()) {
                $g = strtolower(trim((string)($r['gender'] ?? '')));
                $out[$r['student_code']] = [
                    'name' => trim(($r['prefix'] ?? '') . ' ' . ($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')),
                    'age'  => $r['r_age'] ?? $r['s_age'],
                    'sex'  => in_array($g, ['f', 'female', 'หญิง'], true) ? 'F' : 'M',
                    'prev' => ($r['pullups'] !== null || $r['pushups'] !== null || $r['situps'] !== null || $r['run_sec'] !== null),
                ];
            }
            $st->close();
        } catch (Throwable $e) {
            error_log('scan lookup: ' . $e->getMessage());
        }
    }
    json_out($out);
}

/* ---------- บันทึกผล (หลายคน) ---------- */
if ($action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body)) json_out(['error' => 'รูปแบบข้อมูลไม่ถูกต้อง'], 400);
    if (!hash_equals($csrf, (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        json_out(['error' => 'เซสชันไม่ถูกต้อง กรุณารีเฟรชหน้าแล้วลองใหม่'], 403);
    }
    $rid = (int)($body['round_id'] ?? 0);
    $st = $conn->prepare('SELECT id FROM fitness_rounds WHERE id = ? LIMIT 1');
    $st->bind_param('i', $rid); $st->execute();
    $okRound = (bool)$st->get_result()->fetch_assoc(); $st->close();
    if (!$okRound) json_out(['error' => 'ไม่พบรอบการทดสอบที่เลือก'], 404);

    $results = [];
    foreach (($body['items'] ?? []) as $i => $it) {
        $res = ['index' => $it['index'] ?? $i, 'ok' => false];
        try {
            $code = (string)($it['code'] ?? '');
            if (!preg_match('/^\d{5}$/', $code)) throw new RuntimeException('รหัสต้องเป็นตัวเลข 5 หลัก');

            $st = $conn->prepare('SELECT prefix, first_name, last_name, platoon, company FROM students WHERE student_code = ? LIMIT 1');
            $st->bind_param('s', $code); $st->execute();
            $s = $st->get_result()->fetch_assoc(); $st->close();
            if (!$s) throw new RuntimeException('ไม่พบรหัส ' . $code . ' ในฐานข้อมูลนักเรียน');

            $age = fit_int($it['age'] ?? null, 10, 70);
            if ($age === null) throw new RuntimeException('กรุณาระบุอายุ (10–70 ปี)');
            $sex = (($it['sex'] ?? '') === 'F') ? 'F' : 'M';
            $pu = fit_int($it['pullups'] ?? null, 0, 999);
            $pp = fit_int($it['pushups'] ?? null, 0, 999);
            $si = fit_int($it['situps'] ?? null, 0, 999);
            $run = fit_int($it['run_sec'] ?? null, 1, 7200);
            if ($pu === null && $pp === null && $si === null && $run === null) throw new RuntimeException('ไม่มีผลทดสอบให้บันทึก');

            $sc = [fit_score_reps('pull', $pu, $age, $sex), fit_score_reps('push', $pp, $age, $sex),
                   fit_score_reps('sit', $si, $age, $sex), fit_score_run($run, $age, $sex)];
            $total = array_sum($sc);
            $status = 'tested';

            $st = $conn->prepare('SELECT id FROM fitness_results WHERE round_id = ? AND student_code = ? LIMIT 1');
            $st->bind_param('is', $rid, $code); $st->execute();
            $ex = $st->get_result()->fetch_assoc(); $st->close();

            if ($ex) {
                $id = (int)$ex['id'];
                $st = $conn->prepare('UPDATE fitness_results SET age=?, pullups=?, pushups=?, situps=?, run_sec=?,
                                      score_pullup=?, score_pushup=?, score_situp=?, score_run=?, total_score=?, status=? WHERE id=?');
                $st->bind_param('iiiiiiiiiisi', $age, $pu, $pp, $si, $run, $sc[0], $sc[1], $sc[2], $sc[3], $total, $status, $id);
            } else {
                $name = cut(trim(($s['prefix'] ?? '') . ' ' . ($s['first_name'] ?? '') . ' ' . ($s['last_name'] ?? '')), 150);
                $plt = fit_int($s['platoon'] ?? null, 1, 99);
                $com = fit_int($s['company'] ?? null, 1, 99);
                $st = $conn->prepare('INSERT INTO fitness_results (round_id, student_code, full_name, platoon, company, age, pullups, pushups, situps, run_sec,
                                      score_pullup, score_pushup, score_situp, score_run, total_score, status)
                                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $st->bind_param('iss' . str_repeat('i', 12) . 's', $rid, $code, $name, $plt, $com, $age, $pu, $pp, $si, $run,
                                $sc[0], $sc[1], $sc[2], $sc[3], $total, $status);
            }
            $st->execute(); $st->close();
            $res['ok'] = true;
            $res['total'] = $total;
        } catch (Throwable $e) {
            $res['error'] = $e instanceof RuntimeException ? $e->getMessage() : 'บันทึกไม่สำเร็จ';
            if (!($e instanceof RuntimeException)) error_log('scan save: ' . $e->getMessage());
        }
        $results[] = $res;
    }
    json_out(['results' => $results]);
}

/* ---------- หน้าเว็บ ---------- */
$rounds = [];
$rs = $conn->query('SELECT id, round_no, title, test_date FROM fitness_rounds ORDER BY round_no DESC');
while ($r = $rs->fetch_assoc()) { $rounds[] = $r; }
$selRound = (int)($_GET['round'] ?? ($rounds[0]['id'] ?? 0));
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>สแกนกระดาษคำตอบสมรรถภาพทางกาย</title>
<style>
  :root { --bg:#f5f6f8; --card:#fff; --ink:#1c1f24; --mut:#6b7280; --line:#e2e5ea; --ok:#15803d; --warn:#b45309; --bad:#b91c1c; --pri:#1d4ed8; }
  @media (prefers-color-scheme: dark) { :root { --bg:#14161a; --card:#1d2026; --ink:#e8eaee; --mut:#98a0ad; --line:#2d323b; --ok:#4ade80; --warn:#fbbf24; --bad:#f87171; --pri:#6ea0ff; } }
  * { box-sizing: border-box; }
  body { margin:0; background:var(--bg); color:var(--ink); font-family:"Sarabun","Noto Sans Thai",system-ui,sans-serif; font-size:15px; }
  header { padding:14px 16px; background:var(--card); border-bottom:1px solid var(--line); position:sticky; top:0; z-index:5; }
  h1 { margin:0 0 10px; font-size:18px; }
  .bar { display:flex; flex-wrap:wrap; gap:10px; align-items:center; }
  select, input[type=text], input[type=number] { font:inherit; color:var(--ink); background:var(--bg); border:1px solid var(--line); border-radius:8px; padding:6px 9px; }
  button, .btn { font:inherit; border:1px solid var(--line); background:var(--card); color:var(--ink); padding:7px 13px; border-radius:8px; cursor:pointer; }
  button.pri, .btn.pri { background:var(--pri); border-color:var(--pri); color:#fff; }
  button:disabled { opacity:.5; cursor:default; }
  main { padding:16px; max-width:1200px; margin:0 auto; }
  #drop { border:2px dashed var(--line); border-radius:12px; padding:22px; text-align:center; color:var(--mut); background:var(--card); }
  #drop.over { border-color:var(--pri); }
  #list { display:grid; grid-template-columns:repeat(auto-fill,minmax(330px,1fr)); gap:14px; margin-top:16px; }
  .card { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:12px; display:flex; gap:12px; }
  .card.err { border-color:var(--bad); }
  .card.done { border-color:var(--ok); opacity:.8; }
  .prev { width:130px; flex:none; }
  .prev canvas { width:130px; border:1px solid var(--line); border-radius:6px; display:block; }
  .fields { flex:1; min-width:0; display:grid; grid-template-columns:auto 1fr; gap:6px 8px; align-items:center; }
  .fields label { color:var(--mut); font-size:13px; }
  .fields input[type=text], .fields input[type=number], .fields select { width:100%; }
  .fields input.w, .fields select.w { border-color:var(--warn); background:color-mix(in srgb, var(--warn) 12%, var(--bg)); }
  .run { display:flex; gap:6px; align-items:center; }
  .run input { width:64px !important; }
  .who { grid-column:1/-1; font-size:13px; min-height:18px; }
  .who.ok { color:var(--ok); } .who.bad { color:var(--bad); }
  .act { grid-column:1/-1; display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-top:2px; }
  .act small { color:var(--mut); }
  .msg { grid-column:1/-1; font-size:13px; }
  .msg.ok { color:var(--ok); } .msg.bad { color:var(--bad); }
  .hint { color:var(--mut); font-size:13px; margin-top:8px; }
</style>
</head>
<body>
<header>
  <h1>สแกนกระดาษคำตอบสมรรถภาพทางกาย <a class="hint" href="admin_fitness_entry.php?round=<?= (int)$selRound ?>">← กรอกคะแนนรายคน</a></h1>
  <div class="bar">
    <label>รอบการทดสอบ
      <select id="round">
        <?php foreach ($rounds as $r): ?>
          <option value="<?= (int)$r['id'] ?>"<?= (int)$r['id'] === $selRound ? ' selected' : '' ?>>ครั้งที่ <?= (int)$r['round_no'] ?><?= $r['test_date'] ? ' · ' . h($r['test_date']) : '' ?><?= $r['title'] ? ' · ' . h($r['title']) : '' ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>ไฟล์ที่สแกน
      <select id="mode">
        <option value="auto">อัตโนมัติ (แนวนอน = 3 แผ่น)</option>
        <option value="1">แผ่นเดียวต่อรูป</option>
        <option value="3">A4 แนวนอน 3 แผ่น</option>
      </select>
    </label>
    <button class="pri" id="pick">เลือกรูป / ถ่ายภาพ</button>
    <input id="file" type="file" accept="image/*" multiple hidden>
    <button id="saveAll" disabled>บันทึกที่เลือกทั้งหมด</button>
    <span id="count" class="hint"></span>
  </div>
</header>
<main>
  <div id="drop">ลากรูปมาวางที่นี่ หรือกด “เลือกรูป / ถ่ายภาพ” · แนะนำสแกน 200 dpi ขึ้นไป พื้นหลังสะอาด เห็นสี่เหลี่ยมดำ 4 มุมครบ</div>
  <div id="list"></div>
  <p class="hint">ระบบอ่านค่าในเบราว์เซอร์ ไม่อัปโหลดรูปไปเซิร์ฟเวอร์ — ช่องที่ไฮไลต์สีส้มคือฝนไม่ชัด/ไม่ฝน/ฝนซ้อน กรุณาตรวจก่อนบันทึก</p>
</main>

<script>
const LAYOUT = {"cols": [33.0, 39.0, 45.0, 51.0, 57.0, 63.0, 69.0, 75.0, 81.0, 87.0], "rows": [{"field": "id", "y": 48.9}, {"field": "id", "y": 56.7}, {"field": "id", "y": 64.5}, {"field": "id", "y": 72.3}, {"field": "id", "y": 80.1}, {"field": "pullups", "y": 92.9}, {"field": "pullups", "y": 100.7}, {"field": "pushups", "y": 113.5}, {"field": "pushups", "y": 121.3}, {"field": "situps", "y": 134.1}, {"field": "situps", "y": 141.9}, {"field": "run", "y": 154.7}, {"field": "run", "y": 162.5}, {"field": "run", "y": 171.8}, {"field": "run", "y": 179.6}], "D": 5.0, "marks": [[8.5, 8.5], [90.5, 8.5], [8.5, 201.5], [90.5, 201.5]], "slip": [99, 210]};
const CSRF = <?= json_encode($csrf) ?>;
const $ = (s, el = document) => el.querySelector(s);

/* ================= OMR core ================= */
function toGray(canvas) {
  const w = canvas.width, h = canvas.height;
  const d = canvas.getContext('2d').getImageData(0, 0, w, h).data;
  const g = new Uint8ClampedArray(w * h);
  for (let i = 0, j = 0; i < d.length; i += 4, j++) g[j] = (d[i] * 299 + d[i + 1] * 587 + d[i + 2] * 114) / 1000;
  // ปรับระดับสีกระดาษให้เป็นขาว (ลดผลจากแสง)
  const hist = new Uint32Array(256); for (let i = 0; i < g.length; i += 7) hist[g[i]]++;
  let tot = 0; for (const v of hist) tot += v; let acc = 0, paper = 255;
  for (let v = 0; v < 256; v++) { acc += hist[v]; if (acc >= tot * 0.9) { paper = Math.max(v, 100); break; } }
  const k = 255 / paper; for (let i = 0; i < g.length; i++) g[i] = Math.min(255, g[i] * k);
  return { g, w, h };
}
function otsu(g) {
  const hist = new Uint32Array(256); for (let i = 0; i < g.length; i += 3) hist[g[i]]++;
  let tot = 0, sum = 0; for (let i = 0; i < 256; i++) { tot += hist[i]; sum += i * hist[i]; }
  let wB = 0, sB = 0, best = 0, th = 128;
  for (let t = 0; t < 256; t++) { wB += hist[t]; if (!wB) continue; const wF = tot - wB; if (!wF) break; sB += t * hist[t];
    const mB = sB / wB, mF = (sum - sB) / wF, v = wB * wF * (mB - mF) ** 2; if (v > best) { best = v; th = t; } }
  return th;
}
function findCornerMark(img, th, region, corner) {
  const { g, w, h } = img, [x0, y0, x1, y1] = region.map(Math.round);
  const rw = x1 - x0, rh = y1 - y0, seen = new Uint8Array(rw * rh);
  const minS = 0.035 * w, maxS = 0.10 * w; let best = null;
  for (let y = y0; y < y1; y++) for (let x = x0; x < x1; x++) {
    const id = (y - y0) * rw + (x - x0);
    if (seen[id] || g[y * w + x] >= th) continue;
    let st = [x, y], area = 0, mnx = x, mxx = x, mny = y, mxy = y; seen[id] = 1;
    while (st.length) {
      const cy = st.pop(), cx = st.pop(); area++;
      if (cx < mnx) mnx = cx; if (cx > mxx) mxx = cx; if (cy < mny) mny = cy; if (cy > mxy) mxy = cy;
      for (const [dx, dy] of [[1, 0], [-1, 0], [0, 1], [0, -1]]) {
        const nx = cx + dx, ny = cy + dy; if (nx < x0 || nx >= x1 || ny < y0 || ny >= y1) continue;
        const nid = (ny - y0) * rw + (nx - x0); if (seen[nid] || g[ny * w + nx] >= th) continue; seen[nid] = 1; st.push(nx, ny);
      }
    }
    const bw = mxx - mnx + 1, bh = mxy - mny + 1, fill = area / (bw * bh), asp = bw / bh;
    if (bw < minS || bh < minS || bw > maxS || bh > maxS || fill < 0.8 || asp < 0.7 || asp > 1.43) continue;
    const cx = (mnx + mxx) / 2, cy = (mny + mxy) / 2, dist = Math.hypot(cx - corner[0], cy - corner[1]);
    if (!best || dist < best.dist) best = { x: cx, y: cy, dist };
  }
  return best;
}
function solveH(src, dst) {
  const A = [], b = [];
  for (let i = 0; i < 4; i++) { const [x, y] = src[i], [u, v] = dst[i];
    A.push([x, y, 1, 0, 0, 0, -u * x, -u * y]); b.push(u); A.push([0, 0, 0, x, y, 1, -v * x, -v * y]); b.push(v); }
  const n = 8; for (let i = 0; i < n; i++) A[i].push(b[i]);
  for (let c = 0; c < n; c++) { let p = c; for (let r = c + 1; r < n; r++) if (Math.abs(A[r][c]) > Math.abs(A[p][c])) p = r;
    [A[c], A[p]] = [A[p], A[c]]; for (let r = 0; r < n; r++) if (r !== c) { const f = A[r][c] / A[c][c]; for (let k = c; k <= n; k++) A[r][k] -= f * A[c][k]; } }
  return [...A.map((r, i) => r[n] / r[i]), 1];
}
const proj = (H, x, y) => { const d = H[6] * x + H[7] * y + 1; return [(H[0] * x + H[1] * y + H[2]) / d, (H[3] * x + H[4] * y + H[5]) / d]; };
const median = a => { const s = [...a].sort((x, y) => x - y); return s[Math.floor(s.length / 2)]; };

function analyzeSlip(canvas) {
  const img = toGray(canvas), { g, w, h } = img, th = otsu(g) * 0.85;
  const fx = 0.40 * w, fy = 0.22 * h;
  const found = [
    findCornerMark(img, th, [0, 0, fx, fy], [0, 0]),
    findCornerMark(img, th, [w - fx, 0, w, fy], [w, 0]),
    findCornerMark(img, th, [0, h - fy, fx, h], [0, h]),
    findCornerMark(img, th, [w - fx, h - fy, w, h], [w, h]),
  ];
  if (found.some(f => !f)) return { ok: false, error: 'ไม่พบสี่เหลี่ยมดำมุมกระดาษครบ 4 มุม' };
  const H = solveH(LAYOUT.marks, found.map(f => [f.x, f.y]));
  const rad = 1.6, rows = [];
  for (const row of LAYOUT.rows) {
    const vals = LAYOUT.cols.map(cx => {
      const [px, py] = proj(H, cx, row.y), [qx] = proj(H, cx + 1, row.y), s = Math.abs(qx - px), r = rad * s;
      let sum = 0, n = 0;
      for (let y = Math.floor(py - r); y <= Math.ceil(py + r); y++) for (let x = Math.floor(px - r); x <= Math.ceil(px + r); x++) {
        if (x < 0 || y < 0 || x >= w || y >= h || (x - px) ** 2 + (y - py) ** 2 > r * r) continue; sum += 255 - g[y * w + x]; n++;
      }
      return n ? sum / n : 0;
    });
    rows.push({ field: row.field, y: row.y, vals });
  }
  // เกณฑ์ปรับตามความเข้มการฝนของแผ่นนี้
  const ex = rows.map(r => { const m = median(r.vals); r.ex = r.vals.map(v => v - m); return Math.max(...r.ex); });
  const T = Math.max(22, 0.5 * median(ex));
  for (const r of rows) {
    r.marked = r.ex.map((v, i) => v > T ? i : -1).filter(i => i >= 0);
    r.digit = r.marked.length ? r.ex.indexOf(Math.max(...r.ex)) : null;
    r.state = r.marked.length === 0 ? 'blank' : r.marked.length > 1 ? 'multi' : 'ok';
  }
  return { ok: true, rows, H, found };
}

function digitsOf(res, field) {
  const rs = res.rows.filter(r => r.field === field);
  return { d: rs.map(r => r.digit), bad: rs.some(r => r.state !== 'ok') };
}
function interpret(res) {
  const id = digitsOf(res, 'id');
  const num2 = f => { const x = digitsOf(res, f); return { v: x.d.some(v => v === null) ? '' : String(x.d[0] * 10 + x.d[1]), bad: x.bad }; };
  const run = digitsOf(res, 'run');
  const mm = run.d[0] === null || run.d[1] === null ? '' : String(run.d[0] * 10 + run.d[1]);
  const ss = run.d[2] === null || run.d[3] === null ? '' : String(run.d[2] * 10 + run.d[3]);
  return {
    id: { v: id.d.every(v => v !== null) ? id.d.join('') : '', bad: id.bad },
    pullups: num2('pullups'), pushups: num2('pushups'), situps: num2('situps'),
    mm: { v: mm, bad: run.bad }, ss: { v: ss, bad: run.bad },
  };
}

function drawPreview(card) {
  const cv = $('canvas', card.el), src = card.canvas, W = 260, sc = W / src.width;
  cv.width = W; cv.height = Math.round(src.height * sc);
  const ctx = cv.getContext('2d'); ctx.drawImage(src, 0, 0, cv.width, cv.height);
  if (!card.res.ok) return;
  for (const r of card.res.rows) {
    if (r.state !== 'ok') {
      const [ax, ay] = proj(card.res.H, LAYOUT.cols[0] - 4, r.y), [bx, by] = proj(card.res.H, LAYOUT.cols[9] + 4, r.y);
      ctx.strokeStyle = '#dc2626'; ctx.lineWidth = 2; ctx.strokeRect(ax * sc, (ay - 14) * sc, (bx - ax) * sc, 28 * sc);
    }
    for (const i of r.marked) {
      const [x, y] = proj(card.res.H, LAYOUT.cols[i], r.y); ctx.strokeStyle = '#16a34a'; ctx.lineWidth = 2.5;
      ctx.beginPath(); ctx.arc(x * sc, y * sc, 9 * sc, 0, 7); ctx.stroke();
    }
  }
}

/* ================= UI ================= */
const cards = []; let uid = 0;
const list = $('#list');

function fieldHTML(label, name, type = 'text') { return `<label>${label}</label><input type="${type}" name="${name}" inputmode="numeric" autocomplete="off">`; }
function makeCard(canvas, label) {
  const el = document.createElement('div'); el.className = 'card';
  el.innerHTML = `<div class="prev"><canvas></canvas><small class="hint">${label}</small></div>
    <div class="fields">
      ${fieldHTML('รหัส 5 หลัก', 'id')}<div class="who"></div>
      ${fieldHTML('อายุ (ปี)', 'age', 'number')}<label>เพศ</label><select name="sex"><option value="M">ชาย</option><option value="F">หญิง</option></select>
      ${fieldHTML('ดึงข้อ (ครั้ง)', 'pullups', 'number')}${fieldHTML('ดันพื้น (ครั้ง)', 'pushups', 'number')}${fieldHTML('ลุกนั่ง (ครั้ง)', 'situps', 'number')}
      <label>วิ่ง 2 กม.</label><div class="run"><input type="number" name="mm" inputmode="numeric"> นาที <input type="number" name="ss" inputmode="numeric"> วินาที</div>
      <div class="msg"></div>
      <div class="act"><label><input type="checkbox" name="sel" checked> บันทึก</label><button data-a="rot">หมุน 180°</button><button data-a="del">ลบ</button></div>
    </div>`;
  const card = { id: ++uid, el, canvas, label, saved: false };
  el.addEventListener('input', e => { if (e.target.name === 'id') card.filledFor = null; el.querySelectorAll('input.w').forEach(i => i.classList.remove('w')); refreshWho(card); updateButtons(); });
  el.addEventListener('click', e => { const a = e.target.dataset.a; if (a === 'del') { el.remove(); cards.splice(cards.indexOf(card), 1); updateButtons(); }
    if (a === 'rot') { const r = document.createElement('canvas'); r.width = card.canvas.width; r.height = card.canvas.height;
      const c = r.getContext('2d'); c.translate(r.width, r.height); c.rotate(Math.PI); c.drawImage(card.canvas, 0, 0); card.canvas = r; runCard(card); } });
  cards.push(card); list.appendChild(el); return card;
}
const inp = (card, n) => $(`[name=${n}]`, card.el);
function runCard(card) {
  card.res = analyzeSlip(card.canvas);
  const msg = $('.msg', card.el);
  if (!card.res.ok) { card.el.classList.add('err'); msg.className = 'msg bad'; msg.textContent = card.res.error + ' — ลองหมุนภาพหรือสแกนใหม่'; $('[name=sel]', card.el).checked = false;
    const cv = $('canvas', card.el); cv.width = 260; cv.height = Math.round(card.canvas.height * 260 / card.canvas.width); cv.getContext('2d').drawImage(card.canvas, 0, 0, cv.width, cv.height); updateButtons(); return; }
  card.el.classList.remove('err'); msg.textContent = '';
  const v = interpret(card.res);
  for (const [k, o] of Object.entries(v)) { const i = inp(card, k); i.value = o.v; i.classList.toggle('w', o.bad || o.v === ''); }
  if (+v.ss.v >= 60) inp(card, 'ss').classList.add('w');
  drawPreview(card); refreshWho(card); updateButtons();
}
const whoCache = {};
async function refreshWho(card) {
  const code = inp(card, 'id').value.trim(), who = $('.who', card.el), rid = $('#round').value, key = rid + ':' + code;
  if (!/^\d{5}$/.test(code)) { who.className = 'who bad'; who.textContent = 'รหัสไม่ครบ 5 หลัก'; return; }
  if (!(key in whoCache)) { try { const j = await (await fetch(`?action=lookup&round=${rid}&codes=${code}`)).json(); whoCache[key] = j[code] || null; } catch (e) { whoCache[key] = null; } }
  const s = whoCache[key]; who.className = 'who ' + (s ? 'ok' : 'bad');
  who.textContent = s ? `${s.name}${s.prev ? ' · มีผลเดิมในรอบนี้ (จะถูกทับ)' : ''}` : 'ไม่พบรหัสนี้ในฐานข้อมูล';
  if (s && card.filledFor !== key) { card.filledFor = key; if (!inp(card, 'age').value && s.age) inp(card, 'age').value = s.age; inp(card, 'sex').value = s.sex; }
  inp(card, 'age').classList.toggle('w', !inp(card, 'age').value);
  card.known = !!s; updateButtons();
}
function updateButtons() { const n = cards.filter(c => !c.saved).length; $('#saveAll').disabled = !n; $('#count').textContent = cards.length ? `${cards.length} แผ่น` : ''; }

async function loadFile(file) {
  const bmp = await createImageBitmap(file), mode = $('#mode').value;
  const full = document.createElement('canvas'), sc = Math.min(1, 3600 / Math.max(bmp.width, bmp.height));
  full.width = Math.round(bmp.width * sc); full.height = Math.round(bmp.height * sc); full.getContext('2d').drawImage(bmp, 0, 0, full.width, full.height);
  const parts = mode === '3' || (mode === 'auto' && full.width / full.height > 1.3) ? 3 : 1;
  for (let p = 0; p < parts; p++) {
    const c = document.createElement('canvas'), pw = Math.round(full.width / parts); c.width = pw; c.height = full.height;
    c.getContext('2d').drawImage(full, p * pw, 0, pw, full.height, 0, 0, pw, full.height);
    runCard(makeCard(c, parts > 1 ? `${file.name} (แผ่น ${p + 1}/3)` : file.name));
  }
}
async function handleFiles(files) { for (const f of files) { try { await loadFile(f); } catch (e) { alert('เปิดไฟล์ไม่ได้: ' + f.name); } } }

$('#round').onchange = () => cards.forEach(c => { c.filledFor = null; if (!c.saved) refreshWho(c); });
$('#pick').onclick = () => $('#file').click();
$('#file').onchange = e => { handleFiles([...e.target.files]); e.target.value = ''; };
const drop = $('#drop');
['dragover', 'dragenter'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.add('over'); }));
['dragleave', 'drop'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.remove('over'); }));
drop.addEventListener('drop', e => handleFiles([...e.dataTransfer.files]));

$('#saveAll').onclick = async () => {
  const todo = cards.filter(c => !c.saved && c.res && c.res.ok && $('[name=sel]', c.el).checked);
  if (!todo.length) return;
  const codes = todo.map(c => inp(c, 'id').value.trim()), dup = codes.filter((c, i) => codes.indexOf(c) !== i);
  if (dup.length && !confirm('มีรหัสซ้ำในชุดนี้: ' + [...new Set(dup)].join(', ') + '\nรายการหลังจะทับรายการแรก ต้องการบันทึกต่อหรือไม่?')) return;
  const items = todo.map((c, i) => { const mm = inp(c, 'mm').value, ss = inp(c, 'ss').value, n = k => inp(c, k).value === '' ? null : +inp(c, k).value;
    return { index: i, code: inp(c, 'id').value.trim(), age: n('age'), sex: inp(c, 'sex').value, pullups: n('pullups'), pushups: n('pushups'), situps: n('situps'), run_sec: mm === '' || ss === '' ? null : +mm * 60 + +ss }; });
  $('#saveAll').disabled = true;
  try {
    const r = await fetch('?action=save', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF }, body: JSON.stringify({ round_id: +$('#round').value, items }) });
    const j = await r.json(); if (!r.ok) throw new Error(j.error || 'ผิดพลาด');
    j.results.forEach(res => { const c = todo[res.index], m = $('.msg', c.el);
      if (res.ok) { c.saved = true; c.el.classList.add('done'); m.className = 'msg ok'; m.textContent = '✔ บันทึกแล้ว · คะแนนรวม ' + res.total; c.el.querySelectorAll('input,button,select').forEach(i => i.disabled = true); }
      else { c.el.classList.add('err'); m.className = 'msg bad'; m.textContent = '✖ ' + res.error; } });
  } catch (e) { alert(e.message); }
  updateButtons();
};
</script>
</body>
</html>
