<?php
/**
 * admin_fitness_report.php — รายงานผลการทดสอบสมรรถภาพร่างกาย (แอดมิน)
 *   แท็บ: สรุปภาพรวม / เรียงตามชื่อ / เรียงตามคะแนน / 10 อันดับแรก  (โครงเดียวกับไฟล์ "รายงานทดสอบร่างกาย รุ่น67")
 *   ปุ่ม: พิมพ์ (A4 แนวนอน) และ ส่งออก Excel (4 ชีต พร้อมสูตร SUM / %)
 * ใช้ข้อมูลจากตาราง fitness_rounds / fitness_results เดียวกับ admin_fitness.php และ admin_fitness_entry.php
 */
date_default_timezone_set('Asia/Bangkok');
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const ADMIN_LOGIN_URL = 'admin_login.php';
const ADMIN_SESSION_KEYS = ['admin_id', 'admin_username', 'admin_user', 'admin', 'admin_logged_in', 'is_admin'];
$ok = false;
foreach (ADMIN_SESSION_KEYS as $k) { if (!empty($_SESSION[$k])) { $ok = true; break; } }
if (!$ok) { header('Location: ' . ADMIN_LOGIN_URL); exit(); }
$conn->set_charset('utf8mb4');

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

$rounds = []; $rows = []; $round = null; $load_error = false;
$sel = (int)($_GET['round'] ?? 0);
try {
    $rs = $conn->query('SELECT id, round_no, title, test_date FROM fitness_rounds ORDER BY round_no DESC');
    while ($x = $rs->fetch_assoc()) { $rounds[] = $x; }
    foreach ($rounds as $r) { if ((int)$r['id'] === $sel) $round = $r; }
    if (!$round && $rounds) { $round = $rounds[0]; $sel = (int)$round['id']; }
    if ($round) {
        $st = $conn->prepare('SELECT student_code AS code, full_name AS name, platoon, company, age, pullups, pushups, situps, run_sec,
                                     score_pullup AS sp, score_pushup AS spu, score_situp AS ss, score_run AS sr, total_score AS total, status, note
                                FROM fitness_results WHERE round_id = ? ORDER BY full_name ASC, student_code ASC');
        $st->bind_param('i', $sel); $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();
    }
} catch (Throwable $e) {
    error_log('admin_fitness_report: ' . $e->getMessage());
    $load_error = true;
}
$jf = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$data = ['round' => $round ? ['no' => (int)$round['round_no'], 'title' => (string)$round['title'], 'date' => (string)$round['test_date']] : null, 'rows' => $rows];
header('Cache-Control: no-cache, no-store, must-revalidate');
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>รายงานสมรรถภาพร่างกาย - MTTS</title>
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet"/>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/exceljs/4.4.0/exceljs.min.js"></script>
  <style>
    :root{--primary:#503896;--bg:#f2f3f8;--ink:#1c1b29;--mute:#6b7280;--line:#e5e7ef;--ok:#15803d;--bad:#b91c1c}
    *{box-sizing:border-box;margin:0;padding:0}
    body{font-family:'Prompt',sans-serif;background:var(--bg);color:var(--ink);font-size:14px}
    .wrap{max-width:1240px;margin:0 auto;padding:20px 16px 48px}
    .bar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-bottom:16px}
    .bar h1{font-size:1.2rem;font-weight:600}
    .ctrl{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
    select,.btn{min-height:40px;border-radius:10px;border:1px solid var(--line);background:#fff;font-family:inherit;font-size:.86rem;padding:0 14px;color:var(--ink)}
    .btn{cursor:pointer;font-weight:600;display:inline-flex;align-items:center;text-decoration:none}
    .btn.p{background:var(--primary);color:#fff;border-color:var(--primary)}
    .btn:disabled{opacity:.5}
    .tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px}
    .tab{padding:9px 16px;border-radius:10px;background:#fff;border:1px solid var(--line);font-family:inherit;font-size:.86rem;cursor:pointer;color:var(--mute)}
    .tab.on{background:var(--primary);border-color:var(--primary);color:#fff;font-weight:600}
    .paper{background:#fff;border-radius:16px;padding:20px;box-shadow:0 1px 3px rgba(20,20,43,.08)}
    .paper h2{font-size:1.05rem;font-weight:600;text-align:center}
    .paper .sub{text-align:center;color:var(--mute);font-size:.82rem;margin:2px 0 16px}
    .kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-bottom:18px}
    .kpi{padding:12px 14px;border-radius:12px;background:#f6f7fb}
    .kpi span{font-size:.74rem;color:var(--mute)}.kpi b{display:block;font-size:1.5rem;font-weight:700;margin-top:2px}
    .kpi.ok b{color:var(--ok)}.kpi.bad b{color:var(--bad)}.kpi.pr b{color:var(--primary)}
    h3{font-size:.92rem;font-weight:600;margin:18px 0 8px}
    .scroll{overflow-x:auto}
    table{width:100%;border-collapse:collapse;font-size:.8rem}
    th,td{border:1px solid var(--line);padding:6px 8px;text-align:center;white-space:nowrap}
    th{background:#f0eef8;font-weight:600}
    td.l,th.l{text-align:left}
    td.tot{background:#e8f5d5;font-weight:600}
    tr.gone td{color:#9ca3af}
    .pass{color:var(--ok);font-weight:600}.fail{color:var(--bad);font-weight:600}
    .meter{display:inline-block;height:10px;border-radius:5px;background:var(--primary);vertical-align:middle}
    .empty{padding:40px;text-align:center;color:var(--mute)}
    .pane{display:none}.pane.on{display:block}
    .foot{margin-top:12px;font-size:.74rem;color:var(--mute)}
    @media print{
      @page{size:A4 landscape;margin:10mm}
      body{background:#fff;font-size:10px}.wrap{padding:0;max-width:none}
      .bar,.tabs,.foot .noprint{display:none!important}
      .paper{box-shadow:none;padding:0}
      th,td{padding:3px 4px;font-size:9px}
      thead{display:table-header-group}tr{page-break-inside:avoid}
    }
  </style>
</head>
<body>
<div class="wrap">
  <div class="bar">
    <h1>รายงานผลการทดสอบสมรรถภาพร่างกาย</h1>
    <div class="ctrl">
      <?php if ($rounds): ?>
      <select id="roundSel" aria-label="ครั้งที่">
        <?php foreach ($rounds as $r): ?>
          <option value="<?= (int)$r['id'] ?>"<?= (int)$r['id'] === $sel ? ' selected' : '' ?>>ครั้งที่ <?= (int)$r['round_no'] ?><?= $r['title'] ? ' · ' . h($r['title']) : '' ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn" id="printBtn" type="button">พิมพ์</button>
      <button class="btn p" id="xlsBtn" type="button">ส่งออก Excel</button>
      <?php endif; ?>
      <a class="btn" href="admin_fitness_entry.php<?= $sel ? '?round=' . $sel : '' ?>">กรอกคะแนน</a>
      <a class="btn" href="admin_fitness.php">อัปโหลด</a>
    </div>
  </div>

  <?php if ($load_error): ?>
    <div class="paper empty">โหลดข้อมูลไม่ได้ — ตรวจว่ารัน <b>fitness_setup.sql</b> แล้ว</div>
  <?php elseif (!$round || !$rows): ?>
    <div class="paper empty">ยังไม่มีข้อมูลในครั้งนี้ — อัปโหลดไฟล์ที่ admin_fitness.php หรือกรอกคะแนนที่ admin_fitness_entry.php</div>
  <?php else: ?>
    <div class="tabs" id="tabs">
      <button class="tab on" data-t="sum" type="button">สรุปภาพรวม</button>
      <button class="tab" data-t="name" type="button">เรียงตามชื่อ</button>
      <button class="tab" data-t="score" type="button">เรียงตามคะแนน</button>
      <button class="tab" data-t="top" type="button">10 อันดับแรก</button>
    </div>
    <div class="paper">
      <h2 id="rTitle"></h2><div class="sub" id="rSub"></div>
      <div class="pane on" id="p-sum"></div>
      <div class="pane" id="p-name"></div>
      <div class="pane" id="p-score"></div>
      <div class="pane" id="p-top"></div>
      <div class="foot">เกณฑ์ผ่าน: คะแนนรวมเฉลี่ย 4 ท่า ≥ 50% (รวมตั้งแต่ 200/400) · คะแนนแต่ละท่าเต็ม 100 · อ้างอิงเกณฑ์ทดสอบสมรรถภาพร่างกายกำลังพล ทบ. (ม.ค. 67)</div>
    </div>
  <?php endif; ?>
</div>

<script>
(function () {
  'use strict';
  var D = <?= json_encode($data, $jf) ?>;
  var sel = document.getElementById('roundSel');
  if (sel) sel.addEventListener('change', function () { location.search = '?round=' + this.value; });
  if (!D.round || !D.rows.length) return;

/*BUILD_START*/
  var MON = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
  function thDate(s) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || ''); return m ? (+m[3]) + ' ' + MON[+m[2]] + ' ' + (+m[1] + 543) : ''; }
  function runTxt(s) { return s == null || s === '' ? '-' : Math.floor(s / 60) + '.' + ('0' + (s % 60)).slice(-2); }
  function nz(v) { return v == null || v === '' ? '-' : +v; }

  function prep(r) {
    var t = r.status === 'tested', total = +r.total || 0;
    return {
      code: r.code, name: r.name || '', platoon: r.platoon == null ? null : +r.platoon, company: r.company == null ? null : +r.company,
      age: r.age == null ? null : +r.age, pull: r.pullups, push: r.pushups, sit: r.situps, run: r.run_sec,
      sp: +r.sp || 0, spu: +r.spu || 0, ss: +r.ss || 0, sr: +r.sr || 0, total: total, tested: t, note: r.note || '',
      pct: t ? total / 400 : null,
      label: r.status === 'resigned' ? 'ลาออก' : r.status === 'absent' ? 'ไม่ได้ทดสอบ' : (total >= 200 ? 'ผ่านเกณฑ์' : 'ไม่ผ่านเกณฑ์')
    };
  }
  function byName(a, b) { return a.name.localeCompare(b.name, 'th') || (a.code < b.code ? -1 : 1); }
  function byScore(a, b) { return a.tested !== b.tested ? (a.tested ? -1 : 1) : (b.total - a.total) || byName(a, b); }

  function lists(raw) {
    var all = raw.map(prep);
    var name = all.slice().sort(byName), score = all.slice().sort(byScore), rank = 0, prev = null, pos = 0;
    score.forEach(function (r) {
      if (!r.tested) { r.rank = null; return; }
      pos++; if (prev === null || r.total !== prev) { rank = pos; prev = r.total; } r.rank = rank;
    });
    return { all: all, name: name, score: score, top: score.filter(function (r) { return r.tested; }).slice(0, 10) };
  }

  function stats(all) {
    var T = all.filter(function (r) { return r.tested; }), n = T.length;
    var pass = T.filter(function (r) { return r.total >= 200; }).length;
    var avg = function (k) { return n ? T.reduce(function (a, r) { return a + r[k]; }, 0) / n : 0; };
    var st = [['ดึงข้อ', 'sp'], ['ดันพื้น', 'spu'], ['ลุก-นั่ง', 'ss'], ['วิ่ง 2 กม.', 'sr']].map(function (s) {
      return { name: s[0], avg: avg(s[1]), low: T.filter(function (r) { return r[s[1]] === 0; }).length };
    });
    var bands = [['360–400 (90%+)', 360, 401], ['320–359 (80–89%)', 320, 360], ['280–319 (70–79%)', 280, 320], ['240–279 (60–69%)', 240, 280], ['200–239 (50–59%)', 200, 240], ['ต่ำกว่า 200 (ไม่ผ่าน)', -1, 200]]
      .map(function (b) { return { name: b[0], n: T.filter(function (r) { return r.total >= b[1] && r.total < b[2]; }).length }; });
    var g = {};
    all.forEach(function (r) { if (r.company != null && r.platoon != null) { var k = r.company + '/' + r.platoon; (g[k] = g[k] || { c: r.company, p: r.platoon, T: [] }); if (r.tested) g[k].T.push(r); } });
    var groups = Object.keys(g).map(function (k) { return g[k]; }).sort(function (a, b) { return a.c - b.c || a.p - b.p; }).map(function (x) {
      return { c: x.c, p: x.p, n: x.T.length, avg: x.T.length ? x.T.reduce(function (a, r) { return a + r.pct; }, 0) / x.T.length : 0, pass: x.T.filter(function (r) { return r.total >= 200; }).length };
    });
    return { total: all.length, n: n, pass: pass, fail: n - pass, absent: all.filter(function (r) { return r.label === 'ไม่ได้ทดสอบ'; }).length,
             resigned: all.filter(function (r) { return r.label === 'ลาออก'; }).length, avg: avg('total') / 4 / 100, st: st, bands: bands, groups: groups };
  }

  /* ---------- สร้างไฟล์ Excel (ExcelJS) ---------- */
  var HEAD = ['ลำดับ', 'รหัส', 'ชื่อ-สกุล', 'หมวด', 'ร้อย', 'อายุ', 'ดึงข้อ', 'ดันพื้น', 'ลุก - นั่ง', 'วิ่ง 2 กม.', 'คะแนนดึงข้อ', 'คะแนนดันพื้น', 'คะแนนลุกนั่ง', 'คะแนนวิ่ง', 'คะแนนรวม', '%ดึงข้อ', '%ดันพื้น', '%ลุกนั่ง', '%วิ่ง', '%รวม', 'ผลการทดสอบ', 'หมายเหตุ'];
  var WID = [7, 10, 28, 7, 7, 7, 9, 9, 9, 10, 12, 12, 12, 11, 12, 9, 9, 9, 9, 9, 16, 22];
  var FONT = 'TH SarabunPSK', THIN = { style: 'thin', color: { argb: 'FF999999' } }, BORDER = { top: THIN, left: THIN, bottom: THIN, right: THIN };
  function colL(i) { return String.fromCharCode(64 + i); }

  function buildWorkbook(EJS, data) {
    var L = lists(data.rows), S = stats(L.all), wb = new EJS.Workbook(), no = data.round.no;
    var title = 'รายงานผลการทดสอบสมรรถภาพร่างกาย นชท. ครั้งที่ ' + no + (data.round.title ? ' · ' + data.round.title : '');
    var sub = (data.round.date ? 'วันที่ทดสอบ ' + thDate(data.round.date) + '  ·  ' : '') + 'กำลังพลทั้งหมด ' + S.total + ' นาย  ·  ทดสอบ ' + S.n + '  ·  ไม่ได้ทดสอบ ' + S.absent + '  ·  ลาออก ' + S.resigned;
    wb.creator = 'MTTS'; wb.created = new Date();

    function head(ws, last, hdr) {
      ws.mergeCells('A1:' + last + '1'); ws.mergeCells('A2:' + last + '2');
      ws.getCell('A1').value = title; ws.getCell('A1').font = { name: FONT, size: 20, bold: true };
      ws.getCell('A2').value = sub; ws.getCell('A2').font = { name: FONT, size: 14, color: { argb: 'FF555555' } };
      ws.getCell('A1').alignment = ws.getCell('A2').alignment = { horizontal: 'center', vertical: 'middle' };
      ws.getRow(1).height = 30;
      var row = ws.getRow(4); row.height = 26;
      hdr.forEach(function (t, i) {
        var c = row.getCell(i + 1); c.value = t; c.font = { name: FONT, size: 14, bold: true }; c.border = BORDER;
        c.alignment = { horizontal: 'center', vertical: 'middle', wrapText: true };
        c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: t === 'คะแนนรวม' ? 'FF92D050' : 'FFE4DFF3' } };
      });
    }

    function detail(name, list, ranked) {
      var ws = wb.addWorksheet(name, { views: [{ state: 'frozen', ySplit: 4 }], pageSetup: { paperSize: 9, orientation: 'landscape', fitToPage: true, fitToWidth: 1, fitToHeight: 0, printTitlesRow: '4:4' } });
      WID.forEach(function (w, i) { ws.getColumn(i + 1).width = w; });
      head(ws, 'V', HEAD);
      list.forEach(function (r, i) {
        var n = 5 + i, row = ws.getRow(n), t = r.tested;
        var v = [ranked ? (r.rank == null ? '-' : r.rank) : i + 1, r.code, r.name, nz(r.platoon), nz(r.company), nz(r.age),
                 t ? nz(r.pull) : '-', t ? nz(r.push) : '-', t ? nz(r.sit) : '-', t ? runTxt(r.run) : '-',
                 t ? r.sp : '-', t ? r.spu : '-', t ? r.ss : '-', t ? r.sr : '-'];
        v.forEach(function (x, j) { row.getCell(j + 1).value = x; });
        if (t) {
          row.getCell(15).value = { formula: 'SUM(K' + n + ':N' + n + ')', result: r.total };
          [['K', 16, r.sp], ['L', 17, r.spu], ['M', 18, r.ss], ['N', 19, r.sr]].forEach(function (p) { row.getCell(p[1]).value = { formula: p[0] + n + '/100', result: p[2] / 100 }; });
          row.getCell(20).value = { formula: 'O' + n + '/400', result: r.total / 400 };
        } else { for (var k = 15; k <= 20; k++) row.getCell(k).value = '-'; }
        row.getCell(21).value = r.label; row.getCell(22).value = r.note;
        for (var c = 1; c <= 22; c++) {
          var cell = row.getCell(c);
          cell.font = { name: FONT, size: 14, color: { argb: t ? 'FF000000' : 'FF888888' }, bold: c === 15 };
          cell.border = BORDER; cell.alignment = { horizontal: c === 3 || c === 22 ? 'left' : 'center', vertical: 'middle' };
          if (c >= 16 && c <= 20) cell.numFmt = '0%';
          if (c === 15) cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF92D050' } };
        }
        if (r.label === 'ผ่านเกณฑ์') row.getCell(21).font = { name: FONT, size: 14, bold: true, color: { argb: 'FF15803D' } };
        if (r.label === 'ไม่ผ่านเกณฑ์') row.getCell(21).font = { name: FONT, size: 14, bold: true, color: { argb: 'FFB91C1C' } };
      });
      if (list.length) ws.autoFilter = { from: 'A4', to: 'V' + (4 + list.length) };
      return ws;
    }

    function summary(rowsN) {
      var ws = wb.addWorksheet('สรุป', { pageSetup: { paperSize: 9, orientation: 'portrait', fitToPage: true, fitToWidth: 1, fitToHeight: 0 } });
      [30, 16, 16, 16, 16].forEach(function (w, i) { ws.getColumn(i + 1).width = w; });
      ws.mergeCells('A1:E1'); ws.mergeCells('A2:E2');
      ws.getCell('A1').value = title; ws.getCell('A1').font = { name: FONT, size: 18, bold: true };
      ws.getCell('A2').value = sub; ws.getCell('A2').font = { name: FONT, size: 13, color: { argb: 'FF555555' } };
      ws.getCell('A1').alignment = ws.getCell('A2').alignment = { horizontal: 'center', wrapText: true };
      var e = 4 + rowsN, N = "'เรียงตามชื่อ'!", R = function (c) { return N + '$' + c + '$5:$' + c + '$' + e; };
      var cur = 4;
      function put(vals, bold, fmt, fill) {
        var row = ws.getRow(cur++);
        vals.forEach(function (x, i) {
          var c = row.getCell(i + 1); c.value = x; c.border = BORDER;
          c.font = { name: FONT, size: 14, bold: !!bold };
          c.alignment = { horizontal: i === 0 ? 'left' : 'center', vertical: 'middle' };
          if (fmt && i > 0 && fmt[i - 1]) c.numFmt = fmt[i - 1];
          if (fill) c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: fill } };
        });
        return cur - 1;
      }
      var H = 'FFE4DFF3', first = cur;
      put(['ภาพรวม', 'จำนวน'], true, null, H);
      var rTot = put(['กำลังพลทั้งหมด (นาย)', { formula: 'COUNTA(' + R('B') + ')', result: S.total }]);
      var rPass = put(['ผ่านเกณฑ์ (คะแนนรวม ≥ 50%)', { formula: 'COUNTIF(' + R('U') + ',"ผ่านเกณฑ์")', result: S.pass }]);
      var rFail = put(['ไม่ผ่านเกณฑ์', { formula: 'COUNTIF(' + R('U') + ',"ไม่ผ่านเกณฑ์")', result: S.fail }]);
      put(['ไม่ได้ทดสอบ', { formula: 'COUNTIF(' + R('U') + ',"ไม่ได้ทดสอบ")', result: S.absent }]);
      put(['ลาออก', { formula: 'COUNTIF(' + R('U') + ',"ลาออก")', result: S.resigned }]);
      put(['ร้อยละผู้ผ่าน (จากผู้เข้าทดสอบ)', { formula: 'IFERROR(B' + rPass + '/(B' + rPass + '+B' + rFail + '),0)', result: S.n ? S.pass / S.n : 0 }], false, ['0.0%']);
      put(['คะแนนเฉลี่ยรวม (%)', { formula: 'IFERROR(AVERAGE(' + R('T') + '),0)', result: S.avg }], false, ['0.0%']);
      cur++;
      put(['รายท่า', 'คะแนนเฉลี่ย (เต็ม 100)', 'ได้คะแนน (≥ 50%)', 'ต่ำกว่า 50% (0 คะแนน)'], true, null, H);
      [['ดึงข้อ', 'K'], ['ดันพื้น', 'L'], ['ลุก-นั่ง', 'M'], ['วิ่ง 2 กม.', 'N']].forEach(function (s, i) {
        put([s[0], { formula: 'IFERROR(AVERAGE(' + R(s[1]) + '),0)', result: S.st[i].avg }, { formula: 'COUNTIF(' + R(s[1]) + ',">0")', result: S.n - S.st[i].low }, { formula: 'COUNTIF(' + R(s[1]) + ',0)', result: S.st[i].low }], false, ['0.0']);
      });
      cur++;
      put(['ร้อย / หมวด', 'ผู้เข้าทดสอบ', 'ผ่านเกณฑ์', 'ไม่ผ่านเกณฑ์', 'คะแนนเฉลี่ย (%)'], true, null, H);
      S.groups.forEach(function (g) {
        var cr = 'COUNTIFS(' + R('E') + ',' + g.c + ',' + R('D') + ',' + g.p + ',' + R('U') + ',', rr = cur;
        put(['ร้อย ' + g.c + ' / หมวด ' + g.p, { formula: 'C' + rr + '+D' + rr, result: g.n }, { formula: cr + '"ผ่านเกณฑ์")', result: g.pass },
             { formula: cr + '"ไม่ผ่านเกณฑ์")', result: g.n - g.pass },
             { formula: 'IFERROR(AVERAGEIFS(' + R('T') + ',' + R('E') + ',' + g.c + ',' + R('D') + ',' + g.p + '),0)', result: g.avg }], false, [null, null, null, '0.0%']);
      });
      ws.getCell('A' + (cur + 1)).value = 'หมายเหตุ: ตัวเลขในชีตนี้คำนวณจากชีต "เรียงตามชื่อ" — แก้ไขข้อมูลที่ชีตนั้นแล้วสรุปจะอัปเดตตาม';
      ws.getCell('A' + (cur + 1)).font = { name: FONT, size: 12, italic: true, color: { argb: 'FF666666' } };
      return ws;
    }

    summary(L.name.length); // ชีตสรุปอยู่หน้าสุด (สูตรอ้างอิงชีต "เรียงตามชื่อ")
    detail('เรียงตามชื่อ', L.name, false);
    detail('เรียงตามคะแนน', L.score, true);
    detail('10 อันดับแรก', L.top, true);
    return wb;
  }
/*BUILD_END*/

  /* ---------- แสดงผลบนหน้าเว็บ ---------- */
  function el(t, c, x) { var n = document.createElement(t); if (c) n.className = c; if (x != null) n.textContent = x; return n; }
  function td(tr, v, cls) { var c = el('td', cls || '', v == null ? '' : String(v)); tr.appendChild(c); return c; }
  function pct(x) { return (x * 100).toFixed(1) + '%'; }

  function detailTable(list, ranked) {
    var wrap = el('div', 'scroll'), tb = el('table'), hd = el('tr');
    HEAD.forEach(function (t, i) { if (i >= 15 && i <= 18) return; hd.appendChild(el('th', i === 2 || i === 21 ? 'l' : '', t)); });
    var th = el('thead'); th.appendChild(hd); tb.appendChild(th);
    var body = el('tbody');
    list.forEach(function (r, i) {
      var tr = el('tr', r.tested ? '' : 'gone'), t = r.tested;
      td(tr, ranked ? (r.rank == null ? '-' : r.rank) : i + 1); td(tr, r.code); td(tr, r.name, 'l');
      td(tr, nz(r.platoon)); td(tr, nz(r.company)); td(tr, nz(r.age));
      td(tr, t ? nz(r.pull) : '-'); td(tr, t ? nz(r.push) : '-'); td(tr, t ? nz(r.sit) : '-'); td(tr, t ? runTxt(r.run) : '-');
      td(tr, t ? r.sp : '-'); td(tr, t ? r.spu : '-'); td(tr, t ? r.ss : '-'); td(tr, t ? r.sr : '-');
      td(tr, t ? r.total : '-', 'tot'); td(tr, t ? Math.round(r.pct * 100) + '%' : '-');
      td(tr, r.label, 'l ' + (r.label === 'ผ่านเกณฑ์' ? 'pass' : r.label === 'ไม่ผ่านเกณฑ์' ? 'fail' : '')); td(tr, r.note, 'l');
      body.appendChild(tr);
    });
    tb.appendChild(body); wrap.appendChild(tb); return wrap;
  }

  function simpleTable(head, rows) {
    var wrap = el('div', 'scroll'), tb = el('table'), hd = el('tr');
    head.forEach(function (t, i) { hd.appendChild(el('th', i === 0 ? 'l' : '', t)); });
    var th = el('thead'); th.appendChild(hd); tb.appendChild(th);
    var body = el('tbody');
    rows.forEach(function (r) { var tr = el('tr'); r.forEach(function (v, i) { if (v instanceof Node) { var c = el('td', 'l'); c.appendChild(v); tr.appendChild(c); } else td(tr, v, i === 0 ? 'l' : ''); }); body.appendChild(tr); });
    tb.appendChild(body); wrap.appendChild(tb); return wrap;
  }

  function summaryPane(S) {
    var p = el('div'), k = el('div', 'kpis');
    [['กำลังพลทั้งหมด', S.total + ' นาย', 'pr'], ['ผู้เข้าทดสอบ', S.n, ''], ['ผ่านเกณฑ์', S.pass + ' (' + (S.n ? (S.pass * 100 / S.n).toFixed(1) : 0) + '%)', 'ok'],
     ['ไม่ผ่านเกณฑ์', S.fail, 'bad'], ['ไม่ได้ทดสอบ / ลาออก', S.absent + ' / ' + S.resigned, ''], ['คะแนนเฉลี่ยรวม', pct(S.avg), 'pr']].forEach(function (x) {
      var c = el('div', 'kpi ' + x[2]); c.appendChild(el('span', null, x[0])); c.appendChild(el('b', null, x[1])); k.appendChild(c);
    });
    p.appendChild(k);
    p.appendChild(el('h3', null, 'รายท่า'));
    p.appendChild(simpleTable(['ท่า', 'คะแนนเฉลี่ย (เต็ม 100)', 'ได้คะแนน (≥ 50%)', 'ต่ำกว่า 50% (0 คะแนน)'], S.st.map(function (s) { return [s.name, s.avg.toFixed(1), S.n - s.low, s.low]; })));
    var mx = Math.max.apply(null, S.bands.map(function (b) { return b.n; }).concat(1));
    p.appendChild(el('h3', null, 'การกระจายคะแนนรวม (เต็ม 400)'));
    p.appendChild(simpleTable(['ช่วงคะแนน', 'จำนวน (คน)', 'สัดส่วน'], S.bands.map(function (b) {
      var m = el('span', 'meter'); m.style.width = Math.round(b.n * 160 / mx) + 'px';
      var w = el('span'); w.appendChild(m); w.appendChild(document.createTextNode(' ' + (S.n ? (b.n * 100 / S.n).toFixed(1) : 0) + '%'));
      return [b.name, b.n, w];
    })));
    if (S.groups.length) {
      p.appendChild(el('h3', null, 'แยกตามร้อย / หมวด'));
      p.appendChild(simpleTable(['ร้อย / หมวด', 'ผู้เข้าทดสอบ', 'ผ่านเกณฑ์', 'ไม่ผ่านเกณฑ์', 'คะแนนเฉลี่ย'], S.groups.map(function (g) { return ['ร้อย ' + g.c + ' / หมวด ' + g.p, g.n, g.pass, g.n - g.pass, pct(g.avg)]; })));
    }
    return p;
  }

  var L = lists(D.rows), S = stats(L.all);
  document.getElementById('rTitle').textContent = 'รายงานผลการทดสอบสมรรถภาพร่างกาย นชท. ครั้งที่ ' + D.round.no + (D.round.title ? ' · ' + D.round.title : '');
  document.getElementById('rSub').textContent = (D.round.date ? 'วันที่ทดสอบ ' + thDate(D.round.date) + ' · ' : '') + 'ทดสอบ ' + S.n + ' · ไม่ได้ทดสอบ ' + S.absent + ' · ลาออก ' + S.resigned + ' (รวม ' + S.total + ' นาย)';
  document.getElementById('p-sum').appendChild(summaryPane(S));
  document.getElementById('p-name').appendChild(detailTable(L.name, false));
  document.getElementById('p-score').appendChild(detailTable(L.score, true));
  document.getElementById('p-top').appendChild(detailTable(L.top, true));

  document.getElementById('tabs').addEventListener('click', function (e) {
    var t = e.target.dataset && e.target.dataset.t; if (!t) return;
    Array.prototype.forEach.call(this.children, function (b) { b.classList.toggle('on', b === e.target); });
    ['sum', 'name', 'score', 'top'].forEach(function (x) { document.getElementById('p-' + x).classList.toggle('on', x === t); });
  });
  document.getElementById('printBtn').addEventListener('click', function () { window.print(); });

  document.getElementById('xlsBtn').addEventListener('click', function () {
    var b = this;
    if (!window.ExcelJS) { alert('โหลดตัวสร้างไฟล์ Excel ไม่ได้ กรุณาตรวจอินเทอร์เน็ตแล้วรีเฟรชหน้า'); return; }
    b.disabled = true;
    buildWorkbook(window.ExcelJS, D).xlsx.writeBuffer().then(function (buf) {
      var a = document.createElement('a'), u = URL.createObjectURL(new Blob([buf], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
      a.href = u; a.download = 'รายงานทดสอบร่างกาย_ครั้งที่' + D.round.no + '_' + new Date().toISOString().slice(0, 10) + '.xlsx';
      document.body.appendChild(a); a.click(); a.remove(); setTimeout(function () { URL.revokeObjectURL(u); }, 2000);
    }).catch(function () { alert('สร้างไฟล์ไม่สำเร็จ'); }).then(function () { b.disabled = false; });
  });
})();
</script>
</body>
</html>
