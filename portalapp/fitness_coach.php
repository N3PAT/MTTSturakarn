<?php
/**
 * fitness_coach.php — ผู้ช่วยแนะนำการฝึก (include จาก fitness.php)
 * ทำงานในเบราว์เซอร์ทั้งหมด ไม่เรียก API ใช้ $rounds และ $json_flags จากหน้าหลัก
 */
if (!isset($rounds, $json_flags)) { exit(); }
$tested = array_values(array_filter($rounds, function ($r) { return $r['status'] === 'tested'; }));
if (!$tested) return;
?>
<style>
  .coach-btns{display:flex;flex-wrap:wrap;gap:6px;margin:10px 0}
  .coach-btns button{padding:8px 12px;border:0;border-radius:999px;background:#efeaf9;color:var(--primary);font:500 .76rem 'Prompt',sans-serif;cursor:pointer}
  .coach-btns button.on{background:var(--primary);color:#fff}
  .coach-ans{padding:12px 14px;border-radius:14px;background:#f6f7fb;font-size:.82rem;line-height:1.7;white-space:pre-line}
  .coach-note{margin-top:8px;font-size:.68rem;color:var(--mute);line-height:1.5}
</style>

<div class="label">Ai ช่วยพัฒนา</div>
<section class="card chart-card">
  <h3><i class="fas fa-robot"></i> ควรพัฒนายังไง</h3>
  <div class="coach-btns" id="coachBtns"></div>
  <div class="coach-ans" id="coachAns" aria-live="polite"></div>
  <p class="coach-note">คำแนะนำทั่วไปจากผลครั้งล่าสุด ถ้าเจ็บ เวียนหัว หรือแน่นหน้าอก ให้หยุดฝึกและแจ้งครูฝึกหรือแพทย์</p>
</section>

<script>
(function () {
  'use strict';
  var R = <?= json_encode($tested[count($tested) - 1], $json_flags) ?>;
  var T = {
    pull: { name: 'ดึงข้อ', tips: [
      'โหนบาร์ค้าง 3 เซต เซตละ 10–30 วินาที\nขึ้นบาร์ด้วยการกระโดดแล้วค่อย ๆ หย่อนตัวลง 3–5 วินาที 3 เซต เซตละ 3–5 ครั้ง',
      'ดึงข้อ 4–5 เซต เซตละประมาณครึ่งหนึ่งของที่ทำได้สูงสุด พัก 2 นาที\nเสริมด้วยการหย่อนตัวช้า ๆ 2 เซต',
      'ดึงข้อ 5 เซต โดยเหลือแรงไว้ 1–2 ครั้งต่อเซต\nหยุดค้างคางเหนือบาร์ 2 วินาที'] },
    push: { name: 'ดันพื้น', tips: [
      'ดันพื้นแบบมือวางบนที่สูงหรือเข่าแตะพื้น 3 เซต เซตละ 8–12 ครั้ง\nแพลงก์ 3 เซต เซตละ 20–40 วินาที',
      'ดันพื้น 4 เซต เซตละประมาณ 60% ของที่ทำได้สูงสุด พัก 90 วินาที\nลงช้า 2 วินาที ลำตัวตรง',
      'ดันพื้นจับเวลา 30 วินาที 5 รอบ พัก 30 วินาที\nสลับท่ามือแคบและมือกว้าง'] },
    sit: { name: 'ลุก-นั่ง', tips: [
      'ครันช์และแพลงก์ อย่างละ 3 เซต\nลุก-นั่ง 3 เซต เซตละ 10–15 ครั้ง เน้นท่าถูก ไม่ดึงคอ',
      'ลุก-นั่ง 4 เซต เซตละประมาณ 60% ของที่ทำได้สูงสุด พัก 60 วินาที\nเสริมยกขา 3 เซต',
      'ลุก-นั่งจับเวลา 30 วินาที 5 รอบ รักษาจังหวะให้สม่ำเสมอ\nเสริมแพลงก์ข้าง'] },
    run: { name: 'วิ่ง 2 กม.', tips: [
      'วิ่งสลับเดิน 20–30 นาที สัปดาห์ละ 3 วัน\nเพิ่มช่วงวิ่งทีละน้อยจนวิ่งต่อเนื่องได้',
      'วิ่งสบาย ๆ 3–4 กม. 1 วัน\nวิ่งเร็ว 400 เมตร 4–6 เที่ยว พักเดิน 2 นาที 1 วัน',
      'วิ่ง 400 เมตร 6–8 เที่ยว เร็วกว่าความเร็วสอบเล็กน้อย 1 วัน\nวิ่งยาว 5 กม. 1 วัน'] }
  };
  var keys = Object.keys(T);
  var order = keys.slice().sort(function (a, b) { return R.score[a] - R.score[b]; });

  function mmss(s) { return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }
  function goal(k) {
    var v = R.raw[k];
    if (v == null) return '';
    if (R.score[k] >= 100) return 'ได้คะแนนเต็มแล้ว รักษาระดับไว้';
    if (k === 'run') return 'เป้าครั้งหน้า: ' + mmss(Math.round(v * 0.97)) + ' นาที (ตอนนี้ ' + mmss(v) + ')';
    return 'เป้าครั้งหน้า: ' + (v + Math.max(1, Math.round(v * 0.1))) + ' ครั้ง (ตอนนี้ ' + v + ')';
  }
  function advice(k) {
    var s = R.score[k];
    var avg = R.avg ? ' ค่าเฉลี่ยรุ่น ' + R.avg[k] : '';
    return T[k].name + ': ' + s + ' คะแนน' + avg + '\n' + goal(k) + '\n\n' + T[k].tips[s < 50 ? 0 : s < 80 ? 1 : 2];
  }
  var items = [
    ['ควรเริ่มจากอะไร', function () {
      return 'ครั้งที่ ' + R.no + ' รายการที่ควรเน้นก่อนคือ ' + T[order[0]].name + ' และ ' + T[order[1]].name +
        ' เพราะได้คะแนนน้อยที่สุด\n\n' + advice(order[0]);
    }],
    ['แผน 1 สัปดาห์', function () {
      var a = T[order[0]].name, b = T[order[1]].name;
      return 'จันทร์: ' + a + '\nอังคาร: วิ่ง\nพุธ: พัก\nพฤหัส: ' + b + '\nศุกร์: ' + a +
        '\nเสาร์: ฝึกครบ 4 รายการเบา ๆ\nอาทิตย์: พัก\n\nอบอุ่นร่างกาย 5–10 นาทีก่อนฝึก ถ้ามีการฝึกของโรงเรียนในวันนั้นให้ลดปริมาณลง';
    }]
  ].concat(keys.map(function (k) { return [T[k].name, function () { return advice(k); }]; }));

  var box = document.getElementById('coachBtns'), ans = document.getElementById('coachAns');
  items.forEach(function (it) {
    var b = document.createElement('button');
    b.type = 'button';
    b.textContent = it[0];
    b.addEventListener('click', function () {
      Array.prototype.forEach.call(box.children, function (x) { x.classList.toggle('on', x === b); });
      ans.textContent = it[1]();
    });
    box.appendChild(b);
  });
  box.firstChild.click();
})();
</script>
