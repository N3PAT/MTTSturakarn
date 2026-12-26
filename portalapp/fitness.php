<?php
/**
 * fitness.php — ผลทดสอบสมรรถภาพร่างกายของฉัน (นักเรียน)
 *   - เลือกดูผลแต่ละ "ครั้งที่" ได้
 *   - คะแนนรวม / อันดับ / ผลแต่ละรายการ + เทียบกับค่าเฉลี่ยของรุ่น
 *   - กราฟเรดาร์ (เทียบค่าเฉลี่ย) และกราฟพัฒนาการข้ามครั้ง
 */
date_default_timezone_set('Asia/Bangkok');
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (empty($_SESSION['student_code'])) {
    header('Location: login.php');
    exit();
}
$student_code = (string)$_SESSION['student_code'];
$conn->set_charset('utf8mb4');
session_write_close();

function h($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function fit_thai_date(?string $d): string
{
    if (!$d) return '';
    $ts = strtotime($d);
    if (!$ts) return '';
    $m = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    return date('j', $ts) . ' ' . $m[(int)date('n', $ts)] . ' ' . ((int)date('Y', $ts) + 543);
}

function nint($v): ?int
{
    return $v === null ? null : (int)$v;
}

$rounds = [];
$name = '';
$load_error = false;

try {
    // ชื่อนักเรียน
    $st = $conn->prepare('SELECT prefix, first_name, last_name FROM students WHERE student_code = ? LIMIT 1');
    $st->bind_param('s', $student_code);
    $st->execute();
    $s = $st->get_result()->fetch_assoc();
    $st->close();
    if ($s) $name = trim(($s['prefix'] ?? '') . ($s['first_name'] ?? '') . ' ' . ($s['last_name'] ?? ''));

    // ผลของฉันทุกครั้ง
    $st = $conn->prepare(
        'SELECT r.round_id, r.age, r.pullups, r.pushups, r.situps, r.run_sec,
                r.score_pullup, r.score_pushup, r.score_situp, r.score_run, r.total_score, r.status,
                fr.round_no, fr.title, fr.test_date
           FROM fitness_results r JOIN fitness_rounds fr ON fr.id = r.round_id
          WHERE r.student_code = ?
          ORDER BY fr.round_no ASC'
    );
    $st->bind_param('s', $student_code);
    $st->execute();
    $mine = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $ids = array_map(function ($r) { return (int)$r['round_id']; }, $mine);

    $avg = [];
    $rank = [];
    if ($ids) {
        $in = implode(',', $ids); // int ล้วน ปลอดภัย

        // ค่าเฉลี่ยของรุ่นในแต่ละครั้ง (เฉพาะคนที่เข้าทดสอบ)
        $rs = $conn->query(
            "SELECT round_id, COUNT(*) AS n, AVG(score_pullup) AS a1, AVG(score_pushup) AS a2,
                    AVG(score_situp) AS a3, AVG(score_run) AS a4, AVG(total_score) AS at
               FROM fitness_results WHERE status = 'tested' AND round_id IN ($in) GROUP BY round_id"
        );
        while ($x = $rs->fetch_assoc()) {
            $avg[(int)$x['round_id']] = [
                'n'     => (int)$x['n'],
                'pull'  => round((float)$x['a1'], 1),
                'push'  => round((float)$x['a2'], 1),
                'sit'   => round((float)$x['a3'], 1),
                'run'   => round((float)$x['a4'], 1),
                'total' => round((float)$x['at'], 1),
            ];
        }

        // อันดับของฉันในแต่ละครั้ง
        $st = $conn->prepare(
            "SELECT a.round_id,
                    (SELECT COUNT(*) FROM fitness_results b WHERE b.round_id = a.round_id AND b.status = 'tested' AND b.total_score > a.total_score) + 1 AS rnk
               FROM fitness_results a
              WHERE a.student_code = ? AND a.status = 'tested'"
        );
        $st->bind_param('s', $student_code);
        $st->execute();
        $rs = $st->get_result();
        while ($x = $rs->fetch_assoc()) { $rank[(int)$x['round_id']] = (int)$x['rnk']; }
        $st->close();
    }

    foreach ($mine as $r) {
        $rid = (int)$r['round_id'];
        $rounds[] = [
            'no'     => (int)$r['round_no'],
            'title'  => (string)($r['title'] ?? ''),
            'date'   => fit_thai_date($r['test_date']),
            'status' => (string)$r['status'],
            'age'    => nint($r['age']),
            'raw'    => ['pull' => nint($r['pullups']), 'push' => nint($r['pushups']), 'sit' => nint($r['situps']), 'run' => nint($r['run_sec'])],
            'score'  => ['pull' => (int)$r['score_pullup'], 'push' => (int)$r['score_pushup'], 'sit' => (int)$r['score_situp'], 'run' => (int)$r['score_run']],
            'total'  => (int)$r['total_score'],
            'rank'   => $rank[$rid] ?? null,
            'n'      => $avg[$rid]['n'] ?? 0,
            'avg'    => $avg[$rid] ?? null,
        ];
    }
} catch (Throwable $e) {
    error_log('fitness page: ' . $e->getMessage());
    $load_error = true; // เช่น ยังไม่ได้รัน fitness_setup.sql
}

$json_flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
header('Cache-Control: no-cache, no-store, must-revalidate');
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
  <meta name="theme-color" content="#503896">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <title>สมรรถภาพร่างกาย - MTTS</title>
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet"/>
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet"/>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>

  <style>
    :root{--primary:#503896;--bar:#503896;--bg:#f2f3f8;--ink:#1c1b29;--mute:#6b7280;--line:#eef0f5;--up:#15803d;--down:#b91c1c;--g:16px;--nav:64px;--st:env(safe-area-inset-top,0px);--sb:env(safe-area-inset-bottom,0px);--shadow:0 1px 2px rgba(20,20,43,.04),0 2px 8px rgba(20,20,43,.04)}
    *{box-sizing:border-box;-webkit-tap-highlight-color:transparent;margin:0;padding:0}
    html{-webkit-text-size-adjust:100%}
    body{font-family:'Prompt',sans-serif;background:#d9dce6;color:var(--ink);display:flex;justify-content:center;min-height:100vh;min-height:100dvh;-webkit-user-select:none;user-select:none;overscroll-behavior-y:none;touch-action:manipulation;-webkit-font-smoothing:antialiased}
    ::-webkit-scrollbar{display:none}
    .app{width:100%;max-width:430px;min-height:100vh;min-height:100dvh;background:var(--bg);padding-bottom:calc(var(--nav) + var(--sb) + 20px)}
    @media(min-width:431px){.app{box-shadow:0 0 40px rgba(15,23,42,.14)}}

    .top{position:sticky;top:0;z-index:40;display:flex;align-items:center;gap:12px;padding:calc(10px + var(--st)) var(--g) 10px;background:rgba(80,56,150,.94);-webkit-backdrop-filter:saturate(180%) blur(14px);backdrop-filter:saturate(180%) blur(14px);color:#fff}
    .back{display:flex;align-items:center;justify-content:center;flex:none;width:40px;height:40px;border-radius:50%;background:rgba(255,255,255,.16);color:#fff;font-size:1.05rem;text-decoration:none}
    .top h1{font-size:1.05rem;font-weight:600;line-height:1.25}
    .top p{font-size:.72rem;opacity:.8}

    .label{margin:18px calc(var(--g) + 4px) 8px;font-size:.8rem;font-weight:600;letter-spacing:.02em;color:var(--mute)}
    .card{margin:0 var(--g) 14px;padding:16px;border-radius:20px;background:#fff;box-shadow:var(--shadow)}

    /* เลือกครั้งที่ */
    .rounds{display:flex;gap:8px;overflow-x:auto;padding:16px var(--g) 4px}
    .rounds button{flex:none;padding:9px 16px;border:0;border-radius:999px;background:#fff;box-shadow:var(--shadow);font-family:inherit;font-size:.82rem;font-weight:500;color:var(--mute);cursor:pointer;transition:.15s}
    .rounds button.on{background:var(--primary);color:#fff;font-weight:600}
    .round-info{margin:8px calc(var(--g) + 4px) 0;font-size:.78rem;color:var(--mute)}

    /* สรุป */
    .hero{display:flex;align-items:center;gap:16px}
    .ring{position:relative;flex:none;width:104px;height:104px}
    .ring svg{width:100%;height:100%;transform:rotate(-90deg)}
    .ring .bg{stroke:#eceef6}
    .ring .fg{stroke:var(--primary);transition:stroke-dashoffset .9s cubic-bezier(.2,.8,.3,1)}
    .ring .mid{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;line-height:1.1}
    .ring .mid b{font-size:1.5rem;font-weight:700;color:var(--primary)}
    .ring .mid span{font-size:.62rem;color:var(--mute)}
    .hero-text{flex:1;min-width:0}
    .hero-text .pct{font-size:1.15rem;font-weight:700}
    .hero-text .sub{margin-top:2px;font-size:.78rem;color:var(--mute);line-height:1.5}
    .chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}
    .chip{display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:20px;background:#efeaf9;color:var(--primary);font-size:.7rem;font-weight:500}
    .chip.up{background:#dcfce7;color:#166534}
    .chip.down{background:#fee2e2;color:#991b1b}
    .chip.gray{background:#f1f2f8;color:var(--mute)}

    /* 4 รายการ */
    .tiles{display:grid;grid-template-columns:1fr 1fr;gap:10px}
    .tile{padding:14px;border-radius:18px;background:#fff;box-shadow:var(--shadow)}
    .tile-top{display:flex;align-items:center;gap:8px;margin-bottom:10px;font-size:.78rem;font-weight:600;color:var(--mute)}
    .tile-ic{display:grid;place-items:center;width:30px;height:30px;border-radius:10px;background:var(--bg-c);color:var(--c);font-size:.85rem}
    .tile-val{font-size:1.5rem;font-weight:700;line-height:1.1}
    .tile-val small{font-size:.72rem;font-weight:500;color:var(--mute);margin-left:3px}
    .tile-score{margin-top:2px;font-size:.74rem;color:var(--mute)}
    .track{height:7px;margin-top:10px;border-radius:4px;background:#eceef6;overflow:hidden}
    .fill{height:100%;width:0;border-radius:4px;background:var(--c);transition:width .8s cubic-bezier(.2,.8,.3,1)}
    .tile-delta{display:inline-block;margin-top:8px;font-size:.7rem;font-weight:600}
    .tile-delta.up{color:var(--up)}.tile-delta.down{color:var(--down)}.tile-delta.flat{color:var(--mute)}
    .t1{--c:#2563eb;--bg-c:#e3edff}.t2{--c:#6d28d9;--bg-c:#ece6ff}.t3{--c:#d97706;--bg-c:#fff1d6}.t4{--c:#059669;--bg-c:#d9f5ea}

    /* กราฟ */
    .chart-card h3{margin-bottom:2px;font-size:.92rem;font-weight:600}
    .chart-card .hint{margin-bottom:10px;font-size:.74rem;color:var(--mute);line-height:1.5}
    .chart-box{position:relative;width:100%}
    .chart-box.radar{height:300px}
    .chart-box.line{height:230px}

    .msg{margin:16px var(--g) 0;padding:28px 20px;border-radius:20px;background:#fff;box-shadow:var(--shadow);text-align:center;color:var(--mute);font-size:.88rem;line-height:1.6}
    .msg i{display:block;margin-bottom:10px;font-size:2.4rem;color:#c3c7d4}
    .msg b{color:var(--ink)}

    .nav{position:fixed;bottom:0;left:50%;transform:translateX(-50%);z-index:1000;width:100%;max-width:430px;height:calc(var(--nav) + var(--sb));padding-bottom:var(--sb);display:flex;align-items:center;background:var(--bar);box-shadow:0 -4px 18px rgba(20,20,43,.18)}
    .nav a{flex:1;display:flex;flex-direction:column;align-items:center;gap:2px;padding:6px 0;color:rgba(255,255,255,.6);font-size:.7rem;font-weight:500;text-decoration:none}
    .nav a i{display:grid;place-items:center;width:56px;height:30px;border-radius:15px;font-size:1.2rem}
    .nav a.active{color:#fff;font-weight:600}
    .nav a.active i{background:rgba(255,255,255,.2)}

    @media(prefers-reduced-motion:reduce){*{transition:none!important}}
  </style>
</head>
<body>
<div class="app">

  <header class="top">
    <a href="main.php" class="back" aria-label="กลับหน้าหลัก"><i class="fas fa-chevron-left"></i></a>
    <div>
      <h1>สมรรถภาพร่างกาย</h1>
      <p><?= h($name !== '' ? $name : 'รหัส ' . $student_code) ?></p>
    </div>
  </header>

  <main id="main"></main>
    <?php include 'fitness_ai.php'; ?>
<?php include 'fitness_bmi.php'; ?>
    
  <nav class="nav" aria-label="เมนูหลัก">
    <a href="main.php"><i class="fas fa-home"></i><span>หน้าหลัก</span></a>
    <a href="fitness.php" class="active"><i class="fas fa-person-running"></i><span>สมรรถภาพ</span></a>
  </nav>
</div>

<script>
(function () {
  'use strict';
  var ROUNDS = <?= json_encode($rounds, $json_flags) ?>;
  var LOAD_ERROR = <?= $load_error ? 'true' : 'false' ?>;
  var PURPLE = '#503896', GRAY = '#9aa3b2';

  var TESTS = [
    { key: 'pull', name: 'ดึงข้อ',     unit: 'ครั้ง', icon: 'fa-hand-fist',     cls: 't1' },
    { key: 'push', name: 'ดันพื้น',    unit: 'ครั้ง', icon: 'fa-dumbbell',      cls: 't2' },
    { key: 'sit',  name: 'ลุก-นั่ง',   unit: 'ครั้ง', icon: 'fa-child-reaching', cls: 't3' },
    { key: 'run',  name: 'วิ่ง 2 กม.', unit: 'นาที',  icon: 'fa-person-running', cls: 't4' }
  ];

  function $(id) { return document.getElementById(id); }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function icon(c) { var i = el('i', c); i.setAttribute('aria-hidden', 'true'); return i; }
  function mmss(sec) {
    if (sec == null) return '–';
    var m = Math.floor(sec / 60), s = sec % 60;
    return m + ':' + (s < 10 ? '0' : '') + s;
  }
  function rawText(t, r) {
    var v = r.raw[t.key];
    if (v == null) return '–';
    return t.key === 'run' ? mmss(v) : String(v);
  }

  var main = $('main');
  var charts = {};
  var current = null; // index ใน ROUNDS ที่กำลังดู

  function message(ico, title, text) {
    var m = el('div', 'msg');
    m.appendChild(icon(ico));
    var b = el('b', null, title);
    m.appendChild(b);
    m.appendChild(document.createElement('br'));
    m.appendChild(document.createTextNode(text));
    return m;
  }

  /* หาครั้งก่อนหน้าที่มีผล (เข้าทดสอบ) */
  function prevTested(idx) {
    for (var i = idx - 1; i >= 0; i--) { if (ROUNDS[i].status === 'tested') return ROUNDS[i]; }
    return null;
  }

  function delta(now, before) {
    var d = now - before;
    var s = el('span', 'tile-delta ' + (d > 0 ? 'up' : d < 0 ? 'down' : 'flat'));
    s.appendChild(icon('fas ' + (d > 0 ? 'fa-arrow-trend-up' : d < 0 ? 'fa-arrow-trend-down' : 'fa-minus')));
    s.appendChild(document.createTextNode(' ' + (d > 0 ? '+' : '') + d + ' คะแนน จากครั้งก่อน'));
    return s;
  }

  function buildHero(r, idx) {
    var card = el('section', 'card hero');
    var pct = Math.round(r.total * 100 / 400 * 10) / 10;

    var ring = el('div', 'ring');
    var C = 2 * Math.PI * 44;
    ring.innerHTML = '<svg viewBox="0 0 100 100"><circle class="bg" cx="50" cy="50" r="44" fill="none" stroke-width="9"/>' +
      '<circle class="fg" cx="50" cy="50" r="44" fill="none" stroke-width="9" stroke-linecap="round" stroke-dasharray="' + C + '" stroke-dashoffset="' + C + '"/></svg>';
    var mid = el('div', 'mid');
    mid.appendChild(el('b', null, String(r.total)));
    mid.appendChild(el('span', null, 'จาก 400'));
    ring.appendChild(mid);
    card.appendChild(ring);
    requestAnimationFrame(function () { requestAnimationFrame(function () {
      var fg = ring.querySelector('.fg');
      if (fg) fg.style.strokeDashoffset = String(C * (1 - r.total / 400));
    }); });

    var tx = el('div', 'hero-text');
    tx.appendChild(el('div', 'pct', pct + '%'));
    var sub = el('div', 'sub', 'คะแนนรวม 4 รายการ');
    tx.appendChild(sub);
    var chips = el('div', 'chips');
    if (r.rank) {
      var c = el('span', 'chip');
      c.appendChild(icon('fas fa-ranking-star'));
      c.appendChild(document.createTextNode('อันดับ ' + r.rank + ' / ' + r.n));
      chips.appendChild(c);
    }
    if (r.avg) {
      var diff = Math.round((r.total - r.avg.total) * 10) / 10;
      var c2 = el('span', 'chip ' + (diff >= 0 ? 'up' : 'down'));
      c2.appendChild(icon('fas ' + (diff >= 0 ? 'fa-arrow-up' : 'fa-arrow-down')));
      c2.appendChild(document.createTextNode((diff >= 0 ? 'สูงกว่า' : 'ต่ำกว่า') + 'ค่าเฉลี่ย ' + Math.abs(diff)));
      chips.appendChild(c2);
    }
    var pv = prevTested(idx);
    if (pv) {
      var dd = r.total - pv.total;
      var c3 = el('span', 'chip ' + (dd > 0 ? 'up' : dd < 0 ? 'down' : 'gray'));
      c3.appendChild(icon('fas ' + (dd > 0 ? 'fa-arrow-trend-up' : dd < 0 ? 'fa-arrow-trend-down' : 'fa-minus')));
      c3.appendChild(document.createTextNode('จากครั้งที่ ' + pv.no + ': ' + (dd > 0 ? '+' : '') + dd));
      chips.appendChild(c3);
    }
    tx.appendChild(chips);
    card.appendChild(tx);
    return card;
  }

  function buildTiles(r, idx) {
    var grid = el('div', 'tiles');
    grid.style.margin = '0 var(--g) 14px';
    var pv = prevTested(idx);
    TESTS.forEach(function (t) {
      var tile = el('div', 'tile ' + t.cls);
      var top = el('div', 'tile-top');
      var ic = el('span', 'tile-ic');
      ic.appendChild(icon('fas ' + t.icon));
      top.appendChild(ic);
      top.appendChild(document.createTextNode(t.name));
      tile.appendChild(top);

      var val = el('div', 'tile-val', rawText(t, r));
      val.appendChild(el('small', null, t.unit));
      tile.appendChild(val);
      tile.appendChild(el('div', 'tile-score', 'ได้ ' + r.score[t.key] + ' / 100 คะแนน'));

      var track = el('div', 'track');
      var fill = el('div', 'fill');
      track.appendChild(fill);
      tile.appendChild(track);
      requestAnimationFrame(function () { requestAnimationFrame(function () { fill.style.width = r.score[t.key] + '%'; }); });

      if (pv) tile.appendChild(delta(r.score[t.key], pv.score[t.key]));
      grid.appendChild(tile);
    });
    return grid;
  }

  /* ---------- กราฟ ---------- */
  function destroy(k) { if (charts[k]) { charts[k].destroy(); delete charts[k]; } }

  function radarCard(r) {
    var card = el('section', 'card chart-card');
    card.appendChild(el('h3', null, 'เทียบกับค่าเฉลี่ยของรุ่น'));
    card.appendChild(el('p', 'hint', 'คะแนนแต่ละรายการ (เต็ม 100) ของคุณเทียบกับค่าเฉลี่ยคนที่เข้าทดสอบ'));
    var box = el('div', 'chart-box radar');
    var cv = document.createElement('canvas');
    box.appendChild(cv);
    card.appendChild(box);
    setTimeout(function () {
      if (!window.Chart) return;
      destroy('radar');
      var ds = [{
        label: 'ของฉัน', data: TESTS.map(function (t) { return r.score[t.key]; }),
        borderColor: PURPLE, backgroundColor: 'rgba(80,56,150,.22)', pointBackgroundColor: PURPLE, borderWidth: 2
      }];
      if (r.avg) ds.push({
        label: 'ค่าเฉลี่ยรุ่น', data: TESTS.map(function (t) { return r.avg[t.key]; }),
        borderColor: GRAY, backgroundColor: 'rgba(154,163,178,.15)', pointBackgroundColor: GRAY, borderWidth: 2, borderDash: [5, 4]
      });
      charts.radar = new Chart(cv, {
        type: 'radar',
        data: { labels: TESTS.map(function (t) { return t.name; }), datasets: ds },
        options: {
          responsive: true, maintainAspectRatio: false,
          scales: { r: { min: 0, max: 100, ticks: { stepSize: 25, backdropColor: 'transparent', font: { size: 10 } }, pointLabels: { font: { size: 12, family: 'Prompt' } } } },
          plugins: { legend: { position: 'bottom', labels: { font: { family: 'Prompt' }, usePointStyle: true } } }
        }
      });
    }, 0);
    return card;
  }

  function trendCards(idx) {
    var tested = ROUNDS.filter(function (x) { return x.status === 'tested'; });
    var frag = document.createDocumentFragment();

    var c1 = el('section', 'card chart-card');
    c1.appendChild(el('h3', null, 'พัฒนาการคะแนนรวม'));
    var c2 = el('section', 'card chart-card');
    c2.appendChild(el('h3', null, 'พัฒนาการรายรายการ'));

    if (tested.length < 2) {
      c1.appendChild(el('p', 'hint', 'ต้องมีผลทดสอบอย่างน้อย 2 ครั้งจึงจะแสดงกราฟพัฒนาการ'));
      c2.appendChild(el('p', 'hint', 'ต้องมีผลทดสอบอย่างน้อย 2 ครั้งจึงจะแสดงกราฟพัฒนาการ'));
      frag.appendChild(c1);
      frag.appendChild(c2);
      return frag;
    }

    c1.appendChild(el('p', 'hint', 'คะแนนรวม (เต็ม 400) แต่ละครั้ง เทียบกับค่าเฉลี่ยของรุ่น'));
    c2.appendChild(el('p', 'hint', 'คะแนนของแต่ละรายการ (เต็ม 100) ในแต่ละครั้ง'));
    var b1 = el('div', 'chart-box line'), v1 = document.createElement('canvas');
    var b2 = el('div', 'chart-box line'), v2 = document.createElement('canvas');
    b1.appendChild(v1); b2.appendChild(v2);
    c1.appendChild(b1); c2.appendChild(b2);
    frag.appendChild(c1); frag.appendChild(c2);

    var labels = tested.map(function (x) { return 'ครั้งที่ ' + x.no; });
    var selNo = ROUNDS[idx].no;
    var radius = tested.map(function (x) { return x.no === selNo ? 6 : 3.5; });

    setTimeout(function () {
      if (!window.Chart) return;
      destroy('total'); destroy('tests');
      charts.total = new Chart(v1, {
        type: 'line',
        data: { labels: labels, datasets: [
          { label: 'ของฉัน', data: tested.map(function (x) { return x.total; }), borderColor: PURPLE, backgroundColor: 'rgba(80,56,150,.12)', fill: true, tension: .3, borderWidth: 2.5, pointRadius: radius, pointBackgroundColor: PURPLE },
          { label: 'ค่าเฉลี่ยรุ่น', data: tested.map(function (x) { return x.avg ? x.avg.total : null; }), borderColor: GRAY, borderDash: [5, 4], tension: .3, borderWidth: 2, pointRadius: 3, pointBackgroundColor: GRAY }
        ] },
        options: {
          responsive: true, maintainAspectRatio: false,
          scales: { y: { min: 0, max: 400, ticks: { stepSize: 100 } } },
          plugins: { legend: { position: 'bottom', labels: { font: { family: 'Prompt' }, usePointStyle: true } } }
        }
      });
      var colors = ['#2563eb', '#6d28d9', '#d97706', '#059669'];
      charts.tests = new Chart(v2, {
        type: 'line',
        data: { labels: labels, datasets: TESTS.map(function (t, i) {
          return { label: t.name, data: tested.map(function (x) { return x.score[t.key]; }), borderColor: colors[i], backgroundColor: colors[i], tension: .3, borderWidth: 2, pointRadius: 3.5 };
        }) },
        options: {
          responsive: true, maintainAspectRatio: false,
          scales: { y: { min: 0, max: 100, ticks: { stepSize: 25 } } },
          plugins: { legend: { position: 'bottom', labels: { font: { family: 'Prompt' }, usePointStyle: true } } }
        }
      });
    }, 0);
    return frag;
  }

  /* ---------- หน้าหลัก ---------- */
  function render() {
    main.replaceChildren();
    destroy('radar'); destroy('total'); destroy('tests');

    if (LOAD_ERROR) {
      main.appendChild(message('fas fa-triangle-exclamation', 'โหลดข้อมูลไม่ได้', 'กรุณาลองใหม่ภายหลัง หรือแจ้งผู้ดูแลระบบ'));
      return;
    }
    if (!ROUNDS.length) {
      main.appendChild(message('fas fa-person-running', 'ยังไม่มีผลทดสอบ', 'เมื่อมีการทดสอบสมรรถภาพและผู้ดูแลอัปโหลดผล คุณจะเห็นคะแนนและกราฟที่นี่'));
      return;
    }
    if (current == null) current = ROUNDS.length - 1;
    var r = ROUNDS[current];

    var tabs = el('div', 'rounds');
    ROUNDS.forEach(function (x, i) {
      var b = el('button', i === current ? 'on' : '', 'ครั้งที่ ' + x.no);
      b.type = 'button';
      b.addEventListener('click', function () { current = i; render(); window.scrollTo({ top: 0 }); });
      tabs.appendChild(b);
    });
    main.appendChild(tabs);

    var info = [];
    if (r.title) info.push(r.title);
    if (r.date) info.push(r.date);
    if (r.age != null) info.push('อายุ ' + r.age + ' ปี');
    if (info.length) main.appendChild(el('div', 'round-info', info.join(' · ')));

    if (r.status !== 'tested') {
      main.appendChild(message('fas fa-circle-info',
        r.status === 'resigned' ? 'ไม่มีผลในครั้งที่ ' + r.no : 'ไม่ได้เข้ารับการทดสอบในครั้งที่ ' + r.no,
        'ไม่มีคะแนนสำหรับครั้งนี้ ลองเลือกดูครั้งอื่นด้านบน'));
    } else {
      var lab1 = el('div', 'label', 'สรุปผล');
      main.appendChild(lab1);
      main.appendChild(buildHero(r, current));
      main.appendChild(el('div', 'label', 'ผลแต่ละรายการ'));
      main.appendChild(buildTiles(r, current));
      main.appendChild(el('div', 'label', 'กราฟ'));
      main.appendChild(radarCard(r));
    }
    main.appendChild(trendCards(current));
  }

  // ตั้งค่าฟอนต์กราฟ
  if (window.Chart) { Chart.defaults.font.family = 'Prompt, sans-serif'; }
  render();
})();
</script>
</body>
</html>
