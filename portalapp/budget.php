<?php
/**
 * budget.php — งบประมาณรุ่น (นักเรียนดูอย่างเดียว)
 *   - สรุป งบรวม / ใช้ไป / คงเหลือ
 *   - กราฟสัดส่วนตามหมวดรายจ่าย + กราฟแนวโน้มรายเดือน
 *   - รายการเบิกจ่ายทั้งหมด ค้นหา/กรองได้
 * แอดมินกรอกข้อมูลที่ admin/admin_budget.php
 */
date_default_timezone_set('Asia/Bangkok');
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
require_once 'budget_lib.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (empty($_SESSION['student_code'])) {
    header('Location: login.php');
    exit();
}
$conn->set_charset('utf8mb4');

$entries    = [];
$load_error = false;
try {
    budget_ensure_table($conn);
    $entries = budget_fetch($conn);
} catch (Throwable $e) {
    error_log('budget load: ' . $e->getMessage());
    $load_error = true;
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
  <title>งบประมาณรุ่น - MTTS</title>
  <link rel="manifest" href="manifest.json">
  <link rel="apple-touch-icon" href="icon-192x192.png">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet"/>
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet"/>

  <style>
    :root{--primary:#503896;--primary-dark:#3d2b78;--bar:#503896;--bg:#f2f3f8;--ink:#1c1b29;--mute:#6b7280;--line:#eef0f5;--ok:#15803d;--bad:#b91c1c;--g:16px;--nav:64px;--st:env(safe-area-inset-top,0px);--sb:env(safe-area-inset-bottom,0px);--shadow:0 1px 2px rgba(20,20,43,.04),0 2px 8px rgba(20,20,43,.04)}
    *{box-sizing:border-box;-webkit-tap-highlight-color:transparent;margin:0;padding:0}
    html{-webkit-text-size-adjust:100%}
    body{font-family:'Prompt',sans-serif;background:#d9dce6;color:var(--ink);display:flex;justify-content:center;min-height:100vh;min-height:100dvh;overscroll-behavior-y:none;touch-action:manipulation;-webkit-font-smoothing:antialiased}
    ::-webkit-scrollbar{display:none}
    .app{width:100%;max-width:430px;min-height:100vh;min-height:100dvh;background:var(--bg);padding-bottom:calc(var(--nav) + var(--sb) + 20px)}
    @media(min-width:431px){.app{box-shadow:0 0 40px rgba(15,23,42,.14)}}

    /* app bar */
    .top{position:sticky;top:0;z-index:40;display:flex;align-items:center;gap:12px;padding:calc(10px + var(--st)) var(--g) 10px;background:rgba(80,56,150,.94);-webkit-backdrop-filter:saturate(180%) blur(14px);backdrop-filter:saturate(180%) blur(14px);color:#fff}
    .back{display:flex;align-items:center;justify-content:center;flex:none;width:40px;height:40px;border-radius:50%;background:rgba(255,255,255,.16);color:#fff;font-size:1.05rem;text-decoration:none;transition:transform .12s}
    .back:active{transform:scale(.92)}
    .top h1{font-size:1.05rem;font-weight:600;line-height:1.25}
    .top p{font-size:.72rem;opacity:.8}

    .label{margin:18px calc(var(--g) + 4px) 8px;font-size:.8rem;font-weight:600;letter-spacing:.02em;color:var(--mute)}
    .card{margin:0 var(--g) 14px;padding:16px;border-radius:20px;background:#fff;box-shadow:var(--shadow)}
    .card h3{font-size:.95rem;font-weight:600;line-height:1.35}
    .card .sub{margin-top:2px;font-size:.74rem;color:var(--mute);line-height:1.45}

    /* สรุปยอด */
    .sum{margin-top:12px}
    .sum .cap{font-size:.78rem;color:var(--mute);font-weight:500}
    .sum .big{margin-top:2px;font-size:2rem;font-weight:700;line-height:1.15;letter-spacing:-.01em;color:var(--primary)}
    .sum .big small{font-size:1rem;font-weight:500;margin-right:2px}
    .sum.neg .big{color:var(--bad)}
    .track{height:10px;margin:14px 0 6px;border-radius:6px;background:#eceef6;overflow:hidden}
    .fill{height:100%;width:0;border-radius:6px;background:var(--primary);transition:width .9s cubic-bezier(.2,.8,.3,1)}
    .fill.warn{background:#f59e0b}
    .fill.over{background:var(--bad)}
    .pct{display:flex;justify-content:space-between;font-size:.72rem;color:var(--mute)}
    .pair{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:14px}
    .pair div{padding:11px 12px;border-radius:14px;background:#f4f5fa}
    .pair span{display:block;font-size:.72rem;color:var(--mute)}
    .pair b{display:block;margin-top:2px;font-size:1.02rem;font-weight:600}

    /* โดนัท */
    .donut-wrap{display:flex;justify-content:center;margin:12px 0 6px}
    .donut{width:176px;height:176px}
    .donut circle.seg{transition:opacity .15s}
    .donut .c1{font-size:11px;fill:#6b7280;font-family:'Prompt',sans-serif}
    .donut .c2{font-size:15px;font-weight:700;fill:#1c1b29;font-family:'Prompt',sans-serif}
    .legend{display:flex;flex-direction:column;margin-top:4px}
    .lg{display:flex;align-items:center;gap:10px;width:100%;padding:10px 6px;border:0;border-top:1px solid var(--line);background:none;font-family:inherit;text-align:left;cursor:pointer;border-radius:10px}
    .lg:first-child{border-top:0}
    .lg:active{background:#f4f5fa}
    .lg.on{background:#efeaf9}
    .dot{flex:none;width:12px;height:12px;border-radius:4px}
    .lg .nm{flex:1;min-width:0;font-size:.88rem;font-weight:500;line-height:1.3;word-break:break-word}
    .lg .am{flex:none;text-align:right;font-size:.85rem;font-weight:600}
    .lg .am i{display:block;font-style:normal;font-size:.7rem;font-weight:400;color:var(--mute)}

    /* แนวโน้มรายเดือน */
    .bars{width:100%;height:auto;display:block;margin-top:10px;overflow:visible}
    .bars .bar{cursor:pointer;transition:opacity .15s}
    .bars text{font-family:'Prompt',sans-serif}
    .bars .v{font-size:9px;fill:#4b5563;font-weight:500}
    .bars .m{font-size:9.5px;fill:#374151}
    .bars .y{font-size:8px;fill:#9ca3af}
    .hintline{margin-top:8px;font-size:.72rem;color:var(--mute);text-align:center}

    /* รายการ */
    .search{position:relative;margin-top:12px}
    .search i{position:absolute;left:14px;top:50%;transform:translateY(-50%);color:#9aa0b4;font-size:.85rem;pointer-events:none}
    .input{width:100%;min-height:44px;padding:0 14px;border:2px solid transparent;border-radius:12px;background:#eef0f6;font-family:inherit;font-size:.92rem;color:var(--ink);outline:none;transition:border-color .15s,background .15s;-webkit-user-select:text;user-select:text}
    .search .input{padding-left:38px}
    .input:focus{border-color:var(--primary);background:#fff}
    .seg{display:flex;gap:6px;margin-top:10px}
    .seg button{flex:1;min-height:38px;border:0;border-radius:10px;background:#eef0f6;color:var(--ink);font-family:inherit;font-size:.8rem;font-weight:500;cursor:pointer;transition:background .15s,color .15s}
    .seg button.on{background:var(--primary);color:#fff;font-weight:600}
    .active-f{display:flex;flex-wrap:wrap;gap:6px;margin-top:10px}
    .active-f:empty{display:none}
    .fchip{display:inline-flex;align-items:center;gap:6px;padding:5px 6px 5px 11px;border:0;border-radius:20px;background:#efeaf9;color:var(--primary);font-family:inherit;font-size:.74rem;font-weight:500;cursor:pointer}
    .fchip i{display:grid;place-items:center;width:18px;height:18px;border-radius:50%;background:rgba(80,56,150,.14);font-size:.6rem}
    .count{margin:12px 2px 2px;font-size:.74rem;color:var(--mute)}
    .rows{margin-top:4px}
    .row{display:flex;gap:12px;align-items:flex-start;padding:13px 2px;border-top:1px solid var(--line);cursor:default}
    .row:first-child{border-top:0}
    .row.has-note{cursor:pointer}
    .ico{flex:none;display:grid;place-items:center;width:38px;height:38px;border-radius:12px;font-size:.85rem}
    .ico.out{background:#efeaf9;color:var(--primary)}
    .ico.in{background:#dcfce7;color:#166534}
    .mid{flex:1;min-width:0}
    .ttl{font-size:.9rem;font-weight:500;line-height:1.4;word-break:break-word}
    .meta{display:flex;flex-wrap:wrap;align-items:center;gap:4px 8px;margin-top:3px;font-size:.72rem;color:var(--mute)}
    .tag{padding:1px 8px;border-radius:10px;background:#f1f2f8;color:#4b5563;font-size:.68rem}
    .amt{flex:none;font-size:.92rem;font-weight:600;text-align:right;white-space:nowrap}
    .amt.in{color:var(--ok)}
    .note{margin-top:8px;padding:9px 11px;border-radius:10px;background:#f4f5fa;font-size:.78rem;line-height:1.5;color:#374151;word-break:break-word;white-space:pre-line}
    #listCard{scroll-margin-top:calc(64px + var(--st))}
    .more{display:flex;align-items:center;justify-content:center;width:100%;height:44px;margin-top:8px;border:0;border-radius:12px;background:#efeaf9;color:var(--primary);font-family:inherit;font-size:.88rem;font-weight:600;cursor:pointer}
    .more:active{transform:scale(.98)}
    .none{padding:26px 10px;text-align:center;font-size:.85rem;color:var(--mute)}

    .empty{margin:24px var(--g);padding:36px 20px;border-radius:20px;background:#fff;box-shadow:var(--shadow);text-align:center;color:var(--mute)}
    .empty i{margin-bottom:12px;font-size:2.4rem;color:#c3c7d4}
    .empty h3{margin-bottom:4px;font-size:1rem;color:var(--ink)}
    .empty p{font-size:.8rem;line-height:1.5}
    [hidden]{display:none!important}

    /* bottom nav สีม่วง */
    .nav{position:fixed;bottom:0;left:50%;transform:translateX(-50%);z-index:1000;width:100%;max-width:430px;height:calc(var(--nav) + var(--sb));padding-bottom:var(--sb);display:flex;align-items:center;background:var(--bar);box-shadow:0 -4px 18px rgba(20,20,43,.18)}
    .nav a{flex:1;display:flex;flex-direction:column;align-items:center;gap:2px;padding:6px 0;color:rgba(255,255,255,.6);font-size:.7rem;font-weight:500;text-decoration:none}
    .nav a i{display:grid;place-items:center;width:56px;height:30px;border-radius:15px;font-size:1.2rem;transition:background .2s}
    .nav a.active{color:#fff;font-weight:600}
    .nav a.active i{background:rgba(255,255,255,.2)}
    .nav a:active{color:#fff}

    /* รายละเอียดรายการ (bottom sheet) */
    .row{cursor:pointer}
    .row:active{background:#f7f6fb}
    .tag.ver{background:#dcfce7;color:#166534}
    .tag.att{background:#fef3c7;color:#92400e}
    .sheet{position:fixed;inset:0;z-index:2000;display:flex;align-items:flex-end;justify-content:center}
    .sheet-bd{position:absolute;inset:0;background:rgba(20,20,43,.5);animation:fade .2s}
    .sheet-pn{position:relative;width:100%;max-width:430px;max-height:90vh;max-height:90dvh;overflow-y:auto;overscroll-behavior:contain;padding:10px 18px calc(24px + var(--sb));border-radius:24px 24px 0 0;background:#fff;box-shadow:0 -8px 30px rgba(20,20,43,.2);animation:rise .25s cubic-bezier(.2,.8,.3,1)}
    @keyframes fade{from{opacity:0}to{opacity:1}}
    @keyframes rise{from{transform:translateY(40px);opacity:0}to{transform:none;opacity:1}}
    .sheet-grab{width:40px;height:4px;margin:0 auto 12px;border-radius:2px;background:#d8dbe6}
    .sheet-x{position:absolute;top:12px;right:14px;display:grid;place-items:center;width:34px;height:34px;border:0;border-radius:50%;background:#eef0f6;color:var(--ink);font-size:.9rem;cursor:pointer}
    .sheet-top{display:flex;gap:12px;align-items:flex-start;padding-right:40px}
    .sheet-top .mid{flex:1;min-width:0}
    .sheet-top h3{font-size:1rem;font-weight:600;line-height:1.4;word-break:break-word}
    .sheet-amt{margin-top:2px;font-size:1.5rem;font-weight:700;color:var(--primary)}
    .sheet-amt.in{color:var(--ok)}
    .sheet .kvs{margin-top:14px;padding:4px 14px;border-radius:14px;background:#f4f5fa}
    .kv{display:flex;justify-content:space-between;gap:14px;padding:10px 0;border-top:1px solid #e8eaf2;font-size:.84rem}
    .kv:first-child{border-top:0}
    .kv span{flex:none;color:var(--mute)}
    .kv b{min-width:0;font-weight:500;text-align:right;word-break:break-word;white-space:pre-line}
    .slip{margin-top:14px;padding:14px;border-radius:16px;border:1px solid var(--line)}
    .slip-hd{display:flex;align-items:center;gap:8px;font-size:.88rem;font-weight:600}
    .slip-hd.ok{color:#166534}
    .slip-hd.no{color:#92400e}
    .slip .kvs{margin-top:10px;padding:0 12px}
    .slip-img{display:block;margin-top:12px}
    .slip-img img{display:block;width:100%;max-height:420px;object-fit:contain;border-radius:12px;background:#f4f5fa}
    .slip-cap{margin-top:6px;font-size:.7rem;color:var(--mute);text-align:center}

    @media(prefers-reduced-motion:reduce){*{transition:none!important;animation:none!important}}
  </style>
</head>
<body>
<div class="app">

  <header class="top">
    <a href="main.php" class="back" aria-label="กลับหน้าหลัก"><i class="fas fa-chevron-left"></i></a>
    <div>
      <h1>งบประมาณรุ่น</h1>
      <p>การใช้งบและการเบิกจ่ายของรุ่น</p>
    </div>
  </header>

  <main id="view"></main>

  <nav class="nav" aria-label="เมนูหลัก">
    <a href="main.php"><i class="fas fa-home"></i><span>หน้าหลัก</span></a>
    <a href="budget.php" class="active"><i class="fas fa-wallet"></i><span>งบประมาณ</span></a>
  </nav>
</div>

<script>
(function () {
  'use strict';
  var LOAD_ERROR = <?= $load_error ? 'true' : 'false' ?>;
  var ALL = <?= json_encode($entries, $json_flags) ?>;

  var PALETTE = ['#503896', '#0ea5e9', '#f59e0b', '#10b981', '#ef4444', '#ec4899', '#8b5cf6'];
  var OTHER_COLOR = '#94a3b8';
  var MONTHS = ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
  var PAGE = 15;
  var NS = 'http://www.w3.org/2000/svg';

  var state = { q: '', type: 'all', cat: '', month: '', shown: PAGE };
  var catColor = {};
  var barAnimated = false;

  function $(id) { return document.getElementById(id); }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function svg(tag, attrs) {
    var n = document.createElementNS(NS, tag);
    for (var k in attrs) n.setAttribute(k, attrs[k]);
    return n;
  }
  function icon(cls) { var i = el('i', cls); i.setAttribute('aria-hidden', 'true'); return i; }
  function cents(n) { return Math.round(n * 100); }
  function baht(n) {
    return n.toLocaleString('th-TH', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
  }
  function compact(n) {
    if (n >= 1000000) return (n / 1000000).toFixed(1).replace(/\.0$/, '') + 'M';
    if (n >= 1000) return (n / 1000).toFixed(1).replace(/\.0$/, '') + 'k';
    return String(Math.round(n));
  }
  function thaiDate(s) {
    var p = s.split('-');
    if (p.length !== 3) return s;
    return parseInt(p[2], 10) + ' ' + MONTHS[parseInt(p[1], 10) - 1] + ' ' + (parseInt(p[0], 10) + 543);
  }
  function monthLabel(ym) {
    var p = ym.split('-');
    return MONTHS[parseInt(p[1], 10) - 1] + ' ' + (parseInt(p[0], 10) + 543);
  }

  /* ---------- คำนวณสรุป ---------- */
  function totals() {
    var inc = 0, exp = 0;
    ALL.forEach(function (r) {
      if (r.type === 'income') inc += cents(r.amount); else exp += cents(r.amount);
    });
    return { income: inc / 100, expense: exp / 100, remaining: (inc - exp) / 100 };
  }

  function categories() {
    var map = {};
    ALL.forEach(function (r) {
      if (r.type !== 'expense') return;
      var k = r.category || 'อื่นๆ';
      map[k] = (map[k] || 0) + cents(r.amount);
    });
    var list = Object.keys(map).map(function (k) { return { name: k, cents: map[k] }; });
    list.sort(function (a, b) { return b.cents - a.cents; });
    list.forEach(function (c, i) { catColor[c.name] = i < PALETTE.length ? PALETTE[i] : OTHER_COLOR; });
    return list;
  }

  function months() {
    var map = {};
    ALL.forEach(function (r) {
      if (r.type !== 'expense') return;
      var k = r.date.slice(0, 7);
      map[k] = (map[k] || 0) + cents(r.amount);
    });
    var keys = Object.keys(map).sort();
    if (!keys.length) return [];
    // เติมเดือนที่ไม่มีรายการให้ต่อเนื่อง (สูงสุด 12 เดือนล่าสุด)
    var last = keys[keys.length - 1].split('-');
    var y = parseInt(last[0], 10), m = parseInt(last[1], 10);
    var out = [];
    for (var i = 0; i < 12; i++) {
      var k = y + '-' + (m < 10 ? '0' : '') + m;
      out.unshift({ key: k, cents: map[k] || 0 });
      if (k <= keys[0]) break;
      m--; if (m === 0) { m = 12; y--; }
    }
    return out;
  }

  /* ---------- สรุปยอด ---------- */
  function buildSummary(t) {
    var card = el('section', 'card');
    card.appendChild(el('h3', null, 'สรุปงบประมาณ'));
    var over = t.remaining < 0;
    var s = el('div', 'sum' + (over ? ' neg' : ''));
    s.appendChild(el('div', 'cap', over ? 'ใช้เกินงบ' : 'คงเหลือ'));
    var big = el('div', 'big');
    big.appendChild(el('small', null, '฿'));
    big.appendChild(document.createTextNode(baht(Math.abs(t.remaining))));
    s.appendChild(big);

    if (t.income > 0) {
      var pct = Math.min(100, Math.round(t.expense / t.income * 100));
      var track = el('div', 'track');
      track.setAttribute('role', 'progressbar');
      track.setAttribute('aria-valuenow', String(pct));
      track.setAttribute('aria-valuemin', '0');
      track.setAttribute('aria-valuemax', '100');
      var fill = el('div', 'fill' + (over ? ' over' : (pct >= 80 ? ' warn' : '')));
      track.appendChild(fill);
      s.appendChild(track);
      var pl = el('div', 'pct');
      pl.appendChild(el('span', null, 'ใช้ไปแล้ว ' + (t.expense / t.income * 100).toFixed(1).replace(/\.0$/, '') + '%'));
      pl.appendChild(el('span', null, 'จากงบรวม'));
      s.appendChild(pl);
      if (barAnimated) { fill.style.transition = 'none'; fill.style.width = pct + '%'; }
      else { barAnimated = true; setTimeout(function () { fill.style.width = pct + '%'; }, 60); }
    }
    card.appendChild(s);

    var pair = el('div', 'pair');
    var a = el('div'); a.appendChild(el('span', null, 'งบรวม')); a.appendChild(el('b', null, '฿' + baht(t.income)));
    var b = el('div'); b.appendChild(el('span', null, 'ใช้ไป')); b.appendChild(el('b', null, '฿' + baht(t.expense)));
    pair.appendChild(a); pair.appendChild(b);
    card.appendChild(pair);
    return card;
  }

  /* ---------- โดนัทสัดส่วนหมวด ---------- */
  function buildCategories(cats, t) {
    var card = el('section', 'card');
    card.appendChild(el('h3', null, 'สัดส่วนตามหมวดรายจ่าย'));
    card.appendChild(el('p', 'sub', 'แตะหมวดเพื่อดูเฉพาะรายการในหมวดนั้น'));
    if (!cats.length) {
      card.appendChild(el('div', 'none', 'ยังไม่มีรายการเบิกจ่าย'));
      return card;
    }
    var totalC = cats.reduce(function (s, c) { return s + c.cents; }, 0);

    // รวมหมวดที่เกินจำนวนสีเป็น "อื่นๆ" เฉพาะในกราฟ (รายการด้านล่างยังแยกครบ)
    var R = 62, C = 2 * Math.PI * R, off = 0;
    var d = svg('svg', { 'class': 'donut', viewBox: '0 0 176 176', role: 'img', 'aria-label': 'กราฟโดนัทสัดส่วนรายจ่ายตามหมวด' });
    d.appendChild(svg('circle', { cx: 88, cy: 88, r: R, fill: 'none', stroke: '#eceef6', 'stroke-width': 26 }));
    cats.forEach(function (c) {
      var len = C * c.cents / totalC;
      var seg = svg('circle', {
        'class': 'seg', cx: 88, cy: 88, r: R, fill: 'none', stroke: catColor[c.name], 'stroke-width': 26,
        'stroke-dasharray': Math.max(0, len - (cats.length > 1 ? 1.5 : 0)) + ' ' + (C - len + (cats.length > 1 ? 1.5 : 0)),
        'stroke-dashoffset': -off, transform: 'rotate(-90 88 88)'
      });
      seg.setAttribute('data-cat', c.name);
      d.appendChild(seg);
      off += len;
    });
    var t1 = svg('text', { 'class': 'c1', x: 88, y: 84, 'text-anchor': 'middle' }); t1.textContent = 'ใช้ไปทั้งหมด';
    var t2 = svg('text', { 'class': 'c2', x: 88, y: 104, 'text-anchor': 'middle' }); t2.textContent = '฿' + baht(totalC / 100);
    d.appendChild(t1); d.appendChild(t2);
    var wrap = el('div', 'donut-wrap'); wrap.appendChild(d);
    card.appendChild(wrap);

    var lg = el('div', 'legend');
    cats.forEach(function (c) {
      var b = el('button', 'lg' + (state.cat === c.name ? ' on' : ''));
      b.type = 'button';
      var dot = el('span', 'dot'); dot.style.background = catColor[c.name];
      var nm = el('span', 'nm', c.name);
      var am = el('span', 'am', '฿' + baht(c.cents / 100));
      am.appendChild(el('i', null, (c.cents / totalC * 100).toFixed(1).replace(/\.0$/, '') + '%'));
      b.appendChild(dot); b.appendChild(nm); b.appendChild(am);
      b.addEventListener('click', function () {
        state.cat = state.cat === c.name ? '' : c.name;
        state.shown = PAGE;
        render();
        var l = $('listCard'); if (l) l.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
      lg.appendChild(b);
    });
    card.appendChild(lg);
    return card;
  }

  /* ---------- แนวโน้มรายเดือน ---------- */
  function buildMonths(ms) {
    var card = el('section', 'card');
    card.appendChild(el('h3', null, 'แนวโน้มรายจ่ายรายเดือน'));
    card.appendChild(el('p', 'sub', ms.length > 1 ? 'แตะแท่งกราฟเพื่อดูรายการของเดือนนั้น' : 'ยอดเบิกจ่ายรวมในแต่ละเดือน'));
    if (!ms.length) {
      card.appendChild(el('div', 'none', 'ยังไม่มีรายการเบิกจ่าย'));
      return card;
    }
    var W = 360, H = 190, padT = 22, padB = 36, baseY = H - padB;
    var n = ms.length, slot = W / n, bw = Math.min(30, slot * 0.62);
    var max = Math.max.apply(null, ms.map(function (m) { return m.cents; })) || 1;
    var g = svg('svg', { 'class': 'bars', viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': 'กราฟแท่งรายจ่ายรายเดือน' });
    g.appendChild(svg('line', { x1: 0, y1: baseY, x2: W, y2: baseY, stroke: '#e5e7ef', 'stroke-width': 1 }));
    ms.forEach(function (m, i) {
      var h = m.cents ? Math.max(3, (baseY - padT) * m.cents / max) : 0;
      var x = i * slot + (slot - bw) / 2;
      var sel = state.month === m.key;
      var dim = state.month && !sel;
      var grp = svg('g', { 'class': 'bar' });
      grp.style.opacity = dim ? '.35' : '1';
      if (h) grp.appendChild(svg('rect', { x: x, y: baseY - h, width: bw, height: h, rx: 5, fill: sel ? '#3d2b78' : '#503896' }));
      // พื้นที่แตะกว้างขึ้นสำหรับนิ้ว
      grp.appendChild(svg('rect', { x: i * slot, y: 0, width: slot, height: H, fill: 'transparent' }));
      var v = svg('text', { 'class': 'v', x: x + bw / 2, y: (h ? baseY - h : baseY) - 5, 'text-anchor': 'middle' });
      v.textContent = m.cents ? compact(m.cents / 100) : '–';
      grp.appendChild(v);
      var p = m.key.split('-');
      var ml = svg('text', { 'class': 'm', x: x + bw / 2, y: baseY + 15, 'text-anchor': 'middle' });
      ml.textContent = MONTHS[parseInt(p[1], 10) - 1];
      var yl = svg('text', { 'class': 'y', x: x + bw / 2, y: baseY + 27, 'text-anchor': 'middle' });
      yl.textContent = String(parseInt(p[0], 10) + 543);
      grp.appendChild(ml); grp.appendChild(yl);
      if (m.cents) {
        grp.addEventListener('click', function () {
          state.month = state.month === m.key ? '' : m.key;
          state.shown = PAGE;
          render();
          var l = $('listCard'); if (l) l.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
      }
      g.appendChild(grp);
    });
    card.appendChild(g);
    return card;
  }

  /* ---------- รายละเอียดรายการ ---------- */
  var sheetEl = null, lastFocus = null;
  function closeDetail() {
    if (!sheetEl) return;
    sheetEl.remove(); sheetEl = null;
    document.body.style.overflow = '';
    if (lastFocus && lastFocus.focus) { try { lastFocus.focus(); } catch (e) {} }
  }
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeDetail(); });

  function kvRow(label, value) {
    if (value == null || value === '') return null;
    var d = el('div', 'kv');
    d.appendChild(el('span', null, label));
    d.appendChild(el('b', null, String(value)));
    return d;
  }
  function kvBox(pairs) {
    var box = el('div', 'kvs'), n = 0;
    pairs.forEach(function (p) { var k = kvRow(p[0], p[1]); if (k) { box.appendChild(k); n++; } });
    return n ? box : null;
  }

  function openDetail(r) {
    closeDetail();
    lastFocus = document.activeElement;
    var isIn = r.type === 'income';

    sheetEl = el('div', 'sheet');
    var bd = el('div', 'sheet-bd'); bd.addEventListener('click', closeDetail);
    var pn = el('div', 'sheet-pn');
    pn.setAttribute('role', 'dialog'); pn.setAttribute('aria-modal', 'true'); pn.setAttribute('aria-label', 'รายละเอียดรายการ');
    pn.appendChild(el('div', 'sheet-grab'));
    var x = el('button', 'sheet-x'); x.type = 'button'; x.setAttribute('aria-label', 'ปิด'); x.appendChild(icon('fas fa-xmark'));
    x.addEventListener('click', closeDetail);
    pn.appendChild(x);

    var top = el('div', 'sheet-top');
    var ic = el('div', 'ico ' + (isIn ? 'in' : 'out')); ic.appendChild(icon('fas ' + (isIn ? 'fa-arrow-down' : 'fa-receipt')));
    var mid = el('div', 'mid');
    mid.appendChild(el('h3', null, r.title));
    mid.appendChild(el('div', 'sheet-amt' + (isIn ? ' in' : ''), (isIn ? '+' : '−') + '฿' + baht(r.amount)));
    top.appendChild(ic); top.appendChild(mid);
    pn.appendChild(top);

    var main = kvBox([
      ['ประเภท', isIn ? 'ได้รับงบ' : 'เบิกจ่าย'],
      ['วันที่', thaiDate(r.date)],
      ['หมวด', r.category],
      ['เลขที่เอกสาร', r.ref],
      ['หมายเหตุ', r.note]
    ]);
    if (main) pn.appendChild(main);

    if (r.slip) {
      var s = r.slip, inf = s.info || {};
      var sc = el('div', 'slip');
      var hd = el('div', 'slip-hd ' + (s.verified ? 'ok' : 'no'));
      hd.appendChild(icon('fas ' + (s.verified ? 'fa-circle-check' : 'fa-paperclip')));
      hd.appendChild(document.createTextNode(s.verified ? 'หลักฐานการโอน — ตรวจสอบกับธนาคารแล้ว' : 'หลักฐานการโอน — แนบรูปสลิป (ยังไม่ตรวจกับธนาคาร)'));
      sc.appendChild(hd);

      var when = inf.date ? thaiDate(inf.date) + (inf.time ? ' ' + inf.time + ' น.' : '') : '';
      var kb = kvBox([
        ['ผู้โอน', inf.sender_name ? inf.sender_name + (inf.bank_from_name ? ' · ' + inf.bank_from_name : '') : ''],
        ['บัญชีผู้โอน', inf.sender_account],
        ['ผู้รับ', inf.receiver_name ? inf.receiver_name + (inf.bank_to_name ? ' · ' + inf.bank_to_name : '') : ''],
        ['บัญชีผู้รับ', inf.receiver_account],
        ['วันเวลาที่โอน', when],
        ['ค่าธรรมเนียม', inf.fee > 0 ? '฿' + baht(inf.fee) : ''],
        ['เลขอ้างอิง', inf.trans_ref]
      ]);
      if (kb) sc.appendChild(kb);

      if (s.img) {
        var a = el('a', 'slip-img'); a.href = s.img;   // เปิดหน้าดูสลิปในแอปเดิม (ไม่เปิดแท็บใหม่ จึงไม่หลุดจาก PWA)
        var im = el('img'); im.src = s.img + '&raw=1'; im.alt = 'รูปสลิปโอนเงิน'; im.loading = 'lazy';
        a.appendChild(im);
        sc.appendChild(a);
        sc.appendChild(el('div', 'slip-cap', 'แตะที่รูปเพื่อดูภาพเต็ม'));
      }
      pn.appendChild(sc);
    }

    sheetEl.appendChild(bd); sheetEl.appendChild(pn);
    document.body.appendChild(sheetEl);
    document.body.style.overflow = 'hidden';
    x.focus();
  }

  /* ---------- รายการ ---------- */
  function filtered() {
    var q = state.q.trim().toLowerCase();
    return ALL.filter(function (r) {
      if (state.type !== 'all' && r.type !== state.type) return false;
      if (state.cat && (r.category || 'อื่นๆ') !== state.cat) return false;
      if (state.month && r.date.slice(0, 7) !== state.month) return false;
      if (q) {
        var hay = (r.title + ' ' + r.category + ' ' + r.ref + ' ' + r.note).toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    });
  }

  function buildList() {
    var card = el('section', 'card'); card.id = 'listCard';
    card.appendChild(el('h3', null, 'รายการเบิกจ่าย'));

    var sw = el('div', 'search');
    sw.appendChild(icon('fas fa-magnifying-glass'));
    var inp = el('input', 'input'); inp.type = 'search'; inp.id = 'q';
    inp.placeholder = 'ค้นหารายการ หมวด หรือเลขที่เอกสาร'; inp.value = state.q;
    inp.setAttribute('aria-label', 'ค้นหารายการ');
    inp.addEventListener('input', function () { state.q = inp.value; state.shown = PAGE; renderRows(); });
    sw.appendChild(inp);
    card.appendChild(sw);

    var seg = el('div', 'seg');
    [['all', 'ทั้งหมด'], ['expense', 'เบิกจ่าย'], ['income', 'ได้รับงบ']].forEach(function (o) {
      var b = el('button', state.type === o[0] ? 'on' : '', o[1]); b.type = 'button';
      b.addEventListener('click', function () {
        state.type = o[0]; state.shown = PAGE;
        seg.querySelectorAll('button').forEach(function (x) { x.classList.remove('on'); });
        b.classList.add('on');
        renderRows();
      });
      seg.appendChild(b);
    });
    card.appendChild(seg);

    var af = el('div', 'active-f'); af.id = 'activeF';
    card.appendChild(af);
    card.appendChild(el('div', 'count')).id = 'count';
    var rows = el('div', 'rows'); rows.id = 'rows';
    card.appendChild(rows);
    var more = el('button', 'more', 'ดูเพิ่ม'); more.type = 'button'; more.id = 'more'; more.hidden = true;
    more.addEventListener('click', function () { state.shown += PAGE; renderRows(); });
    card.appendChild(more);
    return card;
  }

  function fchip(text, onClear) {
    var b = el('button', 'fchip'); b.type = 'button';
    b.appendChild(document.createTextNode(text));
    b.appendChild(icon('fas fa-xmark'));
    b.setAttribute('aria-label', 'ล้างตัวกรอง ' + text);
    b.addEventListener('click', onClear);
    return b;
  }

  function renderRows() {
    var af = $('activeF'); af.textContent = '';
    if (state.cat) af.appendChild(fchip('หมวด: ' + state.cat, function () { state.cat = ''; state.shown = PAGE; render(); }));
    if (state.month) af.appendChild(fchip('เดือน: ' + monthLabel(state.month), function () { state.month = ''; state.shown = PAGE; render(); }));

    var list = filtered();
    var exp = 0;
    list.forEach(function (r) { if (r.type === 'expense') exp += cents(r.amount); });
    var ct = $('count');
    ct.textContent = list.length + ' รายการ' + (exp ? ' · เบิกจ่ายรวม ฿' + baht(exp / 100) : '');

    var box = $('rows'); box.textContent = '';
    if (!list.length) {
      box.appendChild(el('div', 'none', 'ไม่พบรายการที่ตรงกับการค้นหา'));
    }
    list.slice(0, state.shown).forEach(function (r) {
      var isIn = r.type === 'income';
      var row = el('div', 'row');
      row.setAttribute('role', 'button'); row.tabIndex = 0;
      var ic = el('div', 'ico ' + (isIn ? 'in' : 'out')); ic.appendChild(icon('fas ' + (isIn ? 'fa-arrow-down' : 'fa-receipt')));
      var mid = el('div', 'mid');
      mid.appendChild(el('div', 'ttl', r.title));
      var meta = el('div', 'meta');
      meta.appendChild(el('span', null, thaiDate(r.date)));
      if (r.category) {
        var tg = el('span', 'tag', r.category);
        if (!isIn && catColor[r.category]) tg.style.boxShadow = 'inset 3px 0 0 ' + catColor[r.category];
        meta.appendChild(tg);
      }
      if (r.slip) {
        var sg = el('span', 'tag ' + (r.slip.verified ? 'ver' : 'att'));
        sg.appendChild(icon('fas ' + (r.slip.verified ? 'fa-circle-check' : 'fa-paperclip')));
        sg.appendChild(document.createTextNode(' ' + (r.slip.verified ? 'สลิปตรวจแล้ว' : 'มีสลิป')));
        meta.appendChild(sg);
      }
      mid.appendChild(meta);
      var am = el('div', 'amt' + (isIn ? ' in' : ''), (isIn ? '+' : '−') + '฿' + baht(r.amount));
      row.appendChild(ic); row.appendChild(mid); row.appendChild(am);
      row.addEventListener('click', function () { openDetail(r); });
      row.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openDetail(r); } });
      box.appendChild(row);
    });
    var more = $('more');
    more.hidden = list.length <= state.shown;
    if (!more.hidden) more.textContent = 'ดูเพิ่ม (เหลืออีก ' + (list.length - state.shown) + ' รายการ)';
  }

  /* ---------- วาดทั้งหน้า ---------- */
  function render() {
    var view = $('view'); view.textContent = '';

    if (LOAD_ERROR) {
      var e = el('div', 'empty');
      e.appendChild(icon('fas fa-triangle-exclamation'));
      e.appendChild(el('h3', null, 'โหลดข้อมูลไม่สำเร็จ'));
      e.appendChild(el('p', null, 'กรุณาลองรีเฟรชหน้านี้อีกครั้ง หากยังไม่ได้ให้แจ้งผู้ดูแลระบบ'));
      view.appendChild(e);
      return;
    }
    if (!ALL.length) {
      var em = el('div', 'empty');
      em.appendChild(icon('fas fa-wallet'));
      em.appendChild(el('h3', null, 'ยังไม่มีข้อมูลงบประมาณ'));
      em.appendChild(el('p', null, 'เมื่อแอดมินบันทึกงบที่ได้รับหรือรายการเบิกจ่าย ข้อมูลจะแสดงที่นี่'));
      view.appendChild(em);
      return;
    }

    var t = totals();
    var cats = categories();
    var ms = months();
    var lead = el('div', 'label', 'ภาพรวม'); view.appendChild(lead);
    view.appendChild(buildSummary(t));
    view.appendChild(buildCategories(cats, t));
    view.appendChild(buildMonths(ms));
    var lab = el('div', 'label', 'รายการทั้งหมด'); view.appendChild(lab);
    view.appendChild(buildList());
    renderRows();
  }

  render();
})();
</script>
<script>
if ('serviceWorker' in navigator) {
  window.addEventListener('load', function () { navigator.serviceWorker.register('sw.js').catch(function () {}); });
}
</script>
</body>
</html>
