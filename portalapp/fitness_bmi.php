<?php
/**
 * fitness_bmi.php — ส่วนดัชนีมวลกาย (BMI) ของ fitness.php
 * ใช้ $conn, $student_code, $json_flags จาก fitness.php
 */
if (empty($student_code) || !isset($conn)) { exit(); }

$bmi_rows = [];
$bmi_error = false;
try {
    $st = $conn->prepare(
        'SELECT academic_term, weight, height, bmi
           FROM student_bmi_records WHERE student_code = ?
          ORDER BY created_at ASC, id ASC'
    );
    $st->bind_param('s', $student_code);
    $st->execute();
    $by_term = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $w = (float)$r['weight'];
        $ht = (float)$r['height'];
        $b = (float)$r['bmi'];
        if ($b <= 0 && $w > 0 && $ht > 0) $b = $w / (($ht / 100) ** 2);
        if ($b <= 0) continue;
        $term = (string)$r['academic_term'];
        $by_term[$term] = ['term' => $term, 'w' => $w, 'h' => $ht, 'bmi' => round($b, 2), 'avg' => null]; // เทอมซ้ำใช้รายการล่าสุด
    }
    $st->close();

    // ค่าเฉลี่ยของทุกคนในเทอมเดียวกัน
    $st = $conn->prepare('SELECT AVG(bmi) AS a FROM student_bmi_records WHERE academic_term = ? AND bmi > 0');
    foreach ($by_term as $term => $row) {
        $term = (string)$term;
        $st->bind_param('s', $term);
        $st->execute();
        $a = $st->get_result()->fetch_assoc()['a'] ?? null;
        if ($a !== null) $row['avg'] = round((float)$a, 2);
        $bmi_rows[] = $row;
    }
    $st->close();
} catch (Throwable $e) {
    error_log('fitness bmi: ' . $e->getMessage());
    $bmi_error = true;
}
?>
<style>
  .bmi-num{font-size:2rem;font-weight:700;line-height:1.1}
  .bmi-cat{margin-left:8px;font-size:.9rem;font-weight:600}
  .bmi-sub{font-size:.78rem;color:var(--mute);line-height:1.6}
  .bmi-scale{position:relative;display:flex;height:12px;margin:18px 0 4px}
  .bmi-scale span{height:100%}
  .bmi-mark{position:absolute;top:-5px;width:6px;height:22px;margin-left:-3px;border-radius:3px;background:var(--ink);border:1px solid #fff}
  .bmi-ticks{position:relative;height:18px;margin-bottom:10px;font-size:.66rem;color:var(--mute)}
  .bmi-ticks span{position:absolute;transform:translateX(-50%)}
  .bmi-legend{display:flex;flex-wrap:wrap;gap:4px 12px;margin-bottom:14px;font-size:.68rem;color:var(--mute)}
  .bmi-legend i{display:inline-block;width:8px;height:8px;border-radius:2px;margin-right:4px}
</style>

<div class="label">ดัชนีมวลกาย (BMI)</div>
<section class="card chart-card" id="bmiCard"></section>

<script>
(function () {
  'use strict';
  var ROWS = <?= json_encode($bmi_rows, $json_flags) ?>;
  var FAILED = <?= $bmi_error ? 'true' : 'false' ?>;
  var card = document.getElementById('bmiCard');
  function add(parent, tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    parent.appendChild(n);
    return n;
  }
  if (FAILED || !ROWS.length) {
    add(card, 'p', 'bmi-sub', FAILED ? 'โหลดข้อมูล BMI ไม่ได้ กรุณาลองใหม่ภายหลัง' : 'ยังไม่มีข้อมูลน้ำหนักและส่วนสูง');
    return;
  }

  // เกณฑ์ BMI สำหรับคนเอเชีย: [ขอบบน, ชื่อ, สี]
  var LEVELS = [
    [18.5, 'ผอม', '#2563eb'], [23, 'ปกติ', '#059669'], [25, 'น้ำหนักเกิน', '#d97706'],
    [30, 'อ้วนระดับ 1', '#ea580c'], [Infinity, 'อ้วนระดับ 2', '#b91c1c']
  ];
  var MIN = 15, MAX = 35;
  function pos(v) { return (Math.min(MAX, Math.max(MIN, v)) - MIN) / (MAX - MIN) * 100; }

  var r = ROWS[ROWS.length - 1];
  var level = LEVELS.filter(function (l) { return r.bmi < l[0]; })[0];

  var head = add(card, 'div');
  add(head, 'span', 'bmi-num', r.bmi.toFixed(1)).style.color = level[2];
  add(head, 'span', 'bmi-cat', level[1]).style.color = level[2];
  add(card, 'div', 'bmi-sub', 'น้ำหนัก ' + (r.w || '–') + ' กก. ส่วนสูง ' + (r.h || '–') + ' ซม. (เทอม ' + r.term + ')');
  if (r.h) {
    var m2 = Math.pow(r.h / 100, 2);
    add(card, 'div', 'bmi-sub', 'น้ำหนักในเกณฑ์ปกติของส่วนสูงนี้: ' + (18.5 * m2).toFixed(1) + '–' + (22.9 * m2).toFixed(1) + ' กก.');
  }

  var scale = add(card, 'div', 'bmi-scale');
  var from = MIN;
  LEVELS.forEach(function (l) {
    var to = Math.min(l[0], MAX);
    var seg = add(scale, 'span');
    seg.style.width = (pos(to) - pos(from)) + '%';
    seg.style.background = l[2];
    from = to;
  });
  add(scale, 'div', 'bmi-mark').style.left = pos(r.bmi) + '%';
  var ticks = add(card, 'div', 'bmi-ticks');
  [18.5, 23, 25, 30].forEach(function (v) { add(ticks, 'span', null, String(v)).style.left = pos(v) + '%'; });
  var legend = add(card, 'div', 'bmi-legend');
  LEVELS.forEach(function (l) {
    var item = add(legend, 'span');
    add(item, 'i').style.background = l[2];
    item.appendChild(document.createTextNode(l[1]));
  });

  add(card, 'h3', null, 'กราฟ BMI แต่ละเทอม');
  if (!window.Chart) return;
  var box = add(card, 'div', 'chart-box line');
  function line(label, data, color, dash) {
    return { label: label, data: data, borderColor: color, backgroundColor: color, borderDash: dash || [], borderWidth: 2, pointRadius: dash ? 0 : 4 };
  }
  function flat(v) { return ROWS.map(function () { return v; }); }
  new Chart(add(box, 'canvas'), {
    type: 'line',
    data: {
      labels: ROWS.map(function (x) { return x.term; }),
      datasets: [
        line('ของฉัน', ROWS.map(function (x) { return x.bmi; }), '#503896'),
        Object.assign(line('ค่าเฉลี่ย', ROWS.map(function (x) { return x.avg; }), '#9aa3b2'), { pointRadius: 4 }),
        line('ต่ำสุดเกณฑ์ปกติ', flat(18.5), '#2563eb', [5, 4]),
        line('เริ่มน้ำหนักเกิน', flat(23), '#d97706', [5, 4])
      ]
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      scales: { x: { offset: true }, y: { suggestedMin: 15, suggestedMax: 28 } },
      plugins: { legend: { position: 'bottom', labels: { font: { family: 'Prompt' }, usePointStyle: true } } }
    }
  });
})();
</script>
