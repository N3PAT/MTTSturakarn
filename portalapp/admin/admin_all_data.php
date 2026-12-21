<?php
session_start();
require_once 'db.php';

// เช็คสิทธิ์ Admin
if (empty($_SESSION['admin_id'])) {
    header("Location: admin_login.php");
    exit();
}
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

// ใช้การเชื่อมต่อจาก db.php (รองรับทั้ง PDO และ mysqli)
$db = null;
foreach ([$pdo ?? null, $conn ?? null, $db_conn ?? null, $mysqli ?? null] as $c)
    if ($c instanceof PDO || $c instanceof mysqli) { $db = $c; break; }
if (!$db) exit('ไม่พบตัวแปรเชื่อมต่อฐานข้อมูลใน db.php');
if ($db instanceof mysqli) $db->set_charset('utf8mb4');

function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
$head = '<!doctype html><html lang="th"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ข้อมูลทั้งหมด MTTS</title><style>
body{font-family:Sarabun,sans-serif;margin:0;background:#f5f3fa;color:#222}header{background:#5b2d90;color:#fff;padding:12px 16px}header a{color:#fff;margin-right:14px}
main{padding:12px}.box{background:#fff;border-radius:10px;padding:12px;margin-bottom:12px;overflow-x:auto}table{border-collapse:collapse;width:100%;font-size:14px}
th,td{border-bottom:1px solid #eee;padding:6px 8px;text-align:left;white-space:nowrap}th{background:#efe9f7}input,select,button{font:inherit;padding:8px;border:1px solid #ccc;border-radius:8px}a{color:#5b2d90}</style>';

function run($db,$sql,$p=[]){
    $q = $db->prepare($sql);
    if (!$q) exit('คำสั่งฐานข้อมูลผิดพลาด');
    if ($db instanceof PDO) { $q->execute($p); return $q->fetchAll(PDO::FETCH_ASSOC); }
    if ($p) $q->bind_param(str_repeat('s',count($p)), ...$p);
    $q->execute();
    return $q->get_result()->fetch_all(MYSQLI_ASSOC);
}
// โครงสร้างจริงของฐานข้อมูล (ใช้เป็น whitelist ด้วย)
$schema = [];
foreach (run($db,'SHOW TABLES') as $r) {
    $name = array_values($r)[0];
    $schema[$name] = array_column(run($db,"SHOW COLUMNS FROM `$name`"), 'Field');
}

function cell($table,$col,$v){
    if ($v === null) return '-';
    if (preg_match('/pass|token|auth|p256dh|endpoint|session|secret/i',$col) || (preg_match('/sessions$/',$table) && in_array($col,['id','data']))) return '••••';
    if ($col === 'id_card') return '•••••••••' . mb_substr($v,-4);
    return mb_strlen($v) > 150 ? mb_substr($v,0,150).'…' : $v;
}
function grid($table,$rows){
    if (!$rows) return '<p>ไม่มีข้อมูล</p>';
    $o = '<table><tr>'; foreach (array_keys($rows[0]) as $c) $o .= '<th>'.h($c).'</th>';
    foreach ($rows as $r) {
        $o .= '</tr><tr>';
        foreach ($r as $c=>$v) {
            $s = h(cell($table,$c,$v));
            if (preg_match('/student_(code|id)$/',$c) && $v) $s = '<a href="?s='.urlencode($v).'">'.$s.'</a>';
            $o .= "<td>$s</td>";
        }
    }
    return $o.'</tr></table>';
}

$t = (string)($_GET['t'] ?? '');
if (!isset($schema[$t])) $t = 'students';
$q = trim((string)($_GET['q'] ?? ''));
$where = ''; $params = [];
if ($q !== '') {
    $parts = [];
    foreach ($schema[$t] as $c) {
        if (preg_match('/pass|token|auth|p256dh|endpoint|session|secret|id_card|^data$/i',$c)) continue;
        $parts[] = "`$c` LIKE ?"; $params[] = "%$q%";
    }
    if ($parts) $where = ' WHERE '.implode(' OR ',$parts);
}
$order = in_array('student_code',$schema[$t]) ? ' ORDER BY `student_code`' : '';

if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"$t.csv\"");
    $f = fopen('php://output','w'); fwrite($f,"\xEF\xBB\xBF"); fputcsv($f,$schema[$t],',','"','');
    foreach (run($db,"SELECT * FROM `$t`$where$order",$params) as $r) {
        $line = [];
        foreach ($r as $c=>$v) {
            $x = preg_match('/pass|token|auth|p256dh|endpoint|session|secret|id_card/i',$c) || preg_match('/sessions$/',$t) && in_array($c,['id','data']) ? cell($t,$c,$v) : (string)$v;
            $line[] = preg_match('/^[=+\-@]/',$x) ? "'".$x : $x;
        }
        fputcsv($f,$line,',','"','');
    }
    exit;
}

echo $head.'<header><a href="?">นักเรียนทั้งหมด</a></header><main>';

$s = (string)($_GET['s'] ?? '');
if ($s !== '') {
    // ข้อมูลรายคน: ดึงจากทุกตารางที่อ้างถึงรหัสนักเรียน
    echo '<h2>ข้อมูลของ '.h($s).'</h2>';
    foreach ($schema as $table=>$cols) {
        $keys = array_values(preg_grep('/student_(code|id)$/',$cols));
        if (!$keys) continue;
        $w = implode(' OR ', array_map(fn($k)=>"`$k` = ?", $keys));
        $rows = run($db,"SELECT * FROM `$table` WHERE $w",array_fill(0,count($keys),$s));
        if ($table==='students' && $rows) {
            echo '<div class="box"><h3>ประวัติส่วนตัว</h3><table>';
            foreach ($rows[0] as $c=>$v) echo '<tr><th>'.h($c).'</th><td>'.h(cell($table,$c,$v)).'</td></tr>';
            echo '</table></div>';
        } elseif ($rows) echo '<div class="box"><h3>'.h($table).' ('.count($rows).')</h3>'.grid($table,$rows).'</div>';
    }
} else {
    echo '<form class="box"><select name="t" onchange="this.form.q.value=\'\';this.form.submit()">';
    foreach ($schema as $table=>$cols) {
        $n = run($db,"SELECT COUNT(*) c FROM `$table`")[0]['c'];
        echo '<option value="'.h($table).'"'.($table===$t?' selected':'').'>'.h($table)." ($n)</option>";
    }
    echo '</select> <input name="q" value="'.h($q).'" placeholder="ค้นหาชื่อ รหัส เบอร์ ฯลฯ"> <button>ค้นหา</button> ';
    echo '<a href="?'.h(http_build_query(['t'=>$t,'q'=>$q,'csv'=>1])).'">ดาวน์โหลด CSV</a></form>';
    $total = (int)run($db,"SELECT COUNT(*) c FROM `$t`$where",$params)[0]['c'];
    $pages = max(1,(int)ceil($total/100)); $p = min($pages,max(1,(int)($_GET['p'] ?? 1)));
    $rows = run($db,"SELECT * FROM `$t`$where$order LIMIT 100 OFFSET ".(($p-1)*100),$params);
    echo '<div class="box"><p>พบ '.$total.' รายการ · หน้า '.$p.'/'.$pages.'</p>'.grid($t,$rows).'<p>';
    foreach ([$p-1=>'‹ ก่อนหน้า', $p+1=>'ถัดไป ›'] as $n=>$label)
        if ($n>=1 && $n<=$pages) echo '<a href="?'.h(http_build_query(['t'=>$t,'q'=>$q,'p'=>$n])).'">'.$label.'</a> &nbsp; ';
    echo '</p></div>';
}
echo '</main></html>';
