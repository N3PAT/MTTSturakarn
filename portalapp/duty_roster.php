<?php
/**
 * duty_roster.php — ปฏิทินเวรและรายชื่อผู้เข้าเวรรายวัน (include จาก duty.php)
 */
if (!isset($duty_schedule, $all_students, $selected_month)) { exit(); }

$full_name = function (array $r, string $p = ''): string {
    return trim(($r[$p . 'prefix'] ?? '') . ($r[$p . 'first_name'] ?? '') . ' ' . ($r[$p . 'last_name'] ?? ''));
};
$names = [];
foreach ($all_students as $s) { $names[$s['student_code']] = $full_name($s); }

$roster = [];
for ($d = 1; $d <= $days_in_month; $d++) {
    $date = sprintf('%s-%02d', $selected_month, $d);
    if (strtotime($date) < $start_timestamp || !isset($duty_schedule[$date])) continue;
    foreach ($duty_schedule[$date] as $i => $orig) {
        $code = $orig;
        $who = $names[$orig] ?? $orig;
        $note = '';
        $swap = $swaps_by_date_and_orig[$date . '_' . $orig] ?? null;
        if ($swap) {
            $code = $swap['replacement_code'];
            $note = 'แทน ' . $who;
            $who = $full_name($swap, 'rep_') ?: ($names[$code] ?? $code);
        }
        $roster[$d][] = [
            's' => intdiv($i, $locations_count), 'l' => $i % $locations_count,
            'n' => $who, 'x' => $note, 'me' => (string)$code === (string)$login_student_code,
        ];
    }
}
$flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<style>
  .cal{display:grid;grid-template-columns:repeat(7,1fr);gap:4px;margin:0 var(--g) 20px;padding:12px;border-radius:20px;background:#fff;box-shadow:var(--shadow)}
  .cal-head{text-align:center;font-size:.68rem;color:var(--mute);padding-bottom:4px}
  .cal button{position:relative;height:42px;border:0;border-radius:12px;background:var(--bg);font-family:inherit;font-size:.85rem;color:var(--ink);cursor:pointer}
  .cal button:disabled{opacity:.35;cursor:default}
  .cal button.today{box-shadow:inset 0 0 0 2px var(--primary)}
  .cal button.mine{background:#efeaf9;color:var(--primary);font-weight:700}
  .cal button.mine::after{content:'';position:absolute;bottom:5px;left:50%;width:5px;height:5px;margin-left:-2.5px;border-radius:50%;background:currentColor}
  .cal button.open{background:var(--primary);color:#fff}
  .roster{grid-column:1/-1;padding:12px;border-radius:14px;background:#f6f7fb;text-align:left}
  .roster h4{font-size:.85rem;margin-bottom:4px}
  .roster h5{margin:10px 0 4px;font-size:.74rem;color:var(--primary)}
  .roster-row{padding:5px 8px;border-radius:8px;font-size:.8rem;line-height:1.45}
  .roster-row small{display:block;color:var(--mute);font-size:.7rem}
  .roster-row.me{background:#efeaf9;font-weight:600}
  .duty-row{cursor:pointer}
  .duty-row~.duty-row{border-top:1px solid #eef0f5}
  .duty-container>.roster{margin:0 14px 14px}
</style>

<div class="cal" id="dutyCal"></div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var ROSTER = <?= json_encode((object)$roster, $flags) ?>;
  var SHIFTS = <?= json_encode($shift_labels, $flags) ?>;
  var PLACES = <?= json_encode($location_names, $flags) ?>;
  var MONTH = <?= json_encode($month_display_text, $flags) ?>;
  var FIRST = <?= (int)date('w', strtotime($selected_month . '-01')) ?>;
  var DAYS = <?= (int)$days_in_month ?>;
  var TODAY = <?= $selected_month === date('Y-m') ? (int)date('j') : 0 ?>;

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function panel(d) {
    var box = el('div', 'roster');
    box.appendChild(el('h4', null, 'ผู้เข้าเวรวันที่ ' + d + ' ' + MONTH));
    var last = null;
    ROSTER[d].forEach(function (p) {
      if (p.s !== last) { last = p.s; box.appendChild(el('h5', null, SHIFTS[p.s])); }
      var row = el('div', 'roster-row' + (p.me ? ' me' : ''), p.n + (p.me ? ' (ฉัน)' : ''));
      row.appendChild(el('small', null, PLACES[p.l] + (p.x ? ' · ' + p.x : '')));
      box.appendChild(row);
    });
    return box;
  }

  var cal = document.getElementById('dutyCal');
  <?= json_encode($thai_days_short, $flags) ?>.forEach(function (n) {
    cal.appendChild(el('div', 'cal-head', n.slice(0, n === 'พฤหัสบดี' ? 2 : 1)));
  });
  for (var i = 0; i < FIRST; i++) cal.appendChild(el('span'));

  var openBtn = null, openBox = null;
  var buttons = [];
  for (var d = 1; d <= DAYS; d++) (function (d) {
    var b = el('button', null, d);
    b.type = 'button';
    b.disabled = !ROSTER[d];
    if (d === TODAY) b.classList.add('today');
    if (ROSTER[d] && ROSTER[d].some(function (p) { return p.me; })) b.classList.add('mine');
    b.setAttribute('aria-expanded', 'false');
    b.addEventListener('click', function () {
      var same = openBtn === b;
      if (openBtn) { openBtn.classList.remove('open'); openBtn.setAttribute('aria-expanded', 'false'); openBox.remove(); openBtn = null; }
      if (same) return;
      openBtn = b;
      openBox = panel(d);
      b.classList.add('open');
      b.setAttribute('aria-expanded', 'true');
      // แทรกใต้แถวสัปดาห์ของวันที่กด
      var end = Math.min(DAYS, d + 6 - ((FIRST + d - 1) % 7));
      buttons[end - 1].after(openBox);
    });
    buttons.push(b);
    cal.appendChild(b);
  })(d);

  // กดรายการเวรของฉันเพื่อกางรายชื่อ
  document.querySelectorAll('.duty-row').forEach(function (row) {
    var d = parseInt(row.querySelector('.day-num').textContent, 10);
    var box = null;
    if (!ROSTER[d]) return;
    row.tabIndex = 0;
    row.setAttribute('role', 'button');
    function toggle() {
      if (box) { box.remove(); box = null; }
      else { box = panel(d); row.after(box); }
      row.setAttribute('aria-expanded', String(!!box));
    }
    row.addEventListener('click', toggle);
    row.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); }
    });
  });
});
</script>
