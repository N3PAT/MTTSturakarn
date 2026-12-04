<?php
// dbadmin.php — แผงจัดการฐานข้อมูล MTTS (ล็อกอินด้วยบัญชีแอดมินจากตาราง admins)
session_set_cookie_params(['httponly'=>true,'samesite'=>'Strict','secure'=>!empty($_SERVER['HTTPS'])]);
session_start();
header('X-Robots-Tag: noindex'); header('Cache-Control: no-store');

// ===== ตั้งค่าการเชื่อมต่อ (อ่านจาก environment variable; ห้ามเขียนรหัสผ่านลงในไฟล์) =====
// ตั้งค่า: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, และ (แนะนำ) DB_SSL_CA = path ของไฟล์ ca.pem จาก Aiven
function envv($k,$d=''){$v=getenv($k);return($v===false||$v==='')?$d:$v;}
define('DB_HOST',envv('DB_HOST','mtts-mtts.a.aivencloud.com'));
define('DB_PORT',envv('DB_PORT','15983'));
define('DB_NAME',envv('DB_NAME','defaultdb'));
define('DB_USER',envv('DB_USER','avnadmin'));
define('DB_PASS',envv('DB_PASS','CHANGE_ME'));
define('DB_SSL_CA',envv('DB_SSL_CA',__DIR__.'/ca.pem'));
const PER=50;

function h($s){return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
function id($n){return '`'.str_replace('`','``',$n).'`';}
function db(){static $p;if(!$p){
 $o=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>10];
 if(is_file(DB_SSL_CA)){$o[PDO::MYSQL_ATTR_SSL_CA]=DB_SSL_CA;$o[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]=true;}
 else{ // ไม่มี ca.pem: ยังเข้ารหัส SSL แต่ไม่ตรวจใบรับรอง (ควรวาง ca.pem แล้วใช้แบบด้านบน)
  foreach(['/etc/ssl/certs/ca-certificates.crt','/etc/pki/tls/certs/ca-bundle.crt'] as $f)if(is_file($f)){$o[PDO::MYSQL_ATTR_SSL_CA]=$f;break;}
  $o[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]=false;}
 $p=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,$o);}
 return $p;}
$_SESSION['csrf']=$_SESSION['csrf']??bin2hex(random_bytes(16));
function tok(){return '<input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'">';}

function split_sql($s){$r=[];$b='';$n=strlen($s);$q='';
 for($i=0;$i<$n;$i++){$c=$s[$i];
  if($q){$b.=$c;if($c==='\\'&&$q!=='`'&&$i+1<$n){$b.=$s[++$i];}elseif($c===$q){if($i+1<$n&&$s[$i+1]===$q){$b.=$s[++$i];}else $q='';}continue;}
  if($c==="'"||$c==='"'||$c==='`'){$q=$c;$b.=$c;continue;}
  if(($c==='-'&&substr($s,$i,3)==='-- ')||$c==='#'){$e=strpos($s,"\n",$i);$i=$e===false?$n:$e;continue;}
  if($c==='/'&&substr($s,$i,2)==='/*'){$e=strpos($s,'*/',$i+2);$i=$e===false?$n:$e+1;continue;}
  if($c===';'){if(trim($b)!=='')$r[]=trim($b);$b='';continue;}
  $b.=$c;}
 if(trim($b)!=='')$r[]=trim($b);return $r;}
function bad($x){return preg_match('/INTO\s+(OUTFILE|DUMPFILE)|LOAD_FILE\s*\(|^\s*(LOAD\s+DATA|USE|GRANT|REVOKE|CREATE\s+USER|SET\s+PASSWORD)\b/i',$x);}
function risky($x){if(preg_match('/^\s*(DROP|TRUNCATE)\b/i',$x))return 'DROP / TRUNCATE';
 if(preg_match('/^\s*(UPDATE|DELETE)\b/i',$x)&&!preg_match('/\bWHERE\b/i',$x))return 'UPDATE/DELETE ไม่มี WHERE (กระทบทั้งตาราง)';return '';}
function grid($rows){if(!$rows)return '';$o='<div class=sc><table><tr>';foreach(array_keys($rows[0]) as $k)$o.='<th>'.h($k);
 foreach(array_slice($rows,0,500) as $r){$o.='<tr>';foreach($r as $v)$o.='<td>'.($v===null?'<i>NULL</i>':h(mb_substr($v,0,120)));}return $o.'</table></div>';}
function runsql($sql,&$out){foreach(split_sql($sql) as $x){
 if(bad($x)){$out.='<p class=e>ถูกบล็อก: '.h(mb_substr($x,0,80)).'</p>';return;}
 try{if(preg_match('/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH)\b/i',$x)){$rows=db()->query($x)->fetchAll(PDO::FETCH_ASSOC);$out.='<p class=m>'.count($rows).' แถว</p>'.grid($rows);}
  else{$n=db()->exec($x);$out.='<p class=m>สำเร็จ ('.(int)$n.' แถว) <code>'.h(mb_substr($x,0,80)).'</code></p>';}}
 catch(Exception $e){$out.='<p class=e>'.h($e->getMessage()).'<br><code>'.h(mb_substr($x,0,120)).'</code></p>';return;}}}

function shell($body,$T=[],$t='',$v=''){echo '<!doctype html><html lang=th><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1"><meta name=robots content=noindex><title>DB Admin</title><style>
body{margin:0;font:14px/1.5 system-ui,Tahoma,sans-serif;background:#f4f1f8;color:#222}header{background:#5b2a86;color:#fff;padding:10px 14px;display:flex;justify-content:space-between;align-items:center;position:sticky;top:0}
header a,header button{color:#fff;background:none;border:0;font:inherit;cursor:pointer}.w{display:flex;gap:12px;padding:12px}nav{width:210px;flex:none;background:#fff;border-radius:10px;padding:8px;max-height:80vh;overflow:auto}
nav a{display:block;padding:4px 8px;border-radius:6px;color:#333;text-decoration:none;word-break:break-all}nav a.on,nav a:hover{background:#e9defa}main{flex:1;min-width:0;background:#fff;border-radius:10px;padding:14px}
.sc{overflow:auto;max-width:100%;margin:8px 0}table{border-collapse:collapse;font-size:13px}td,th{border:1px solid #ddd;padding:3px 7px;white-space:nowrap;max-width:260px;overflow:hidden;text-overflow:ellipsis}th{background:#efe8fa;text-align:left}
textarea,input[type=text],input[type=password],select{width:100%;box-sizing:border-box;padding:7px;border:1px solid #bbb;border-radius:6px;font:13px ui-monospace,Consolas,monospace}textarea{min-height:170px}
.b{background:#5b2a86;color:#fff;border:0;border-radius:6px;padding:7px 14px;cursor:pointer;text-decoration:none;display:inline-block;font-size:13px}.r{background:#c62828}.g{background:#777}
.e{background:#fdecea;color:#b71c1c;padding:8px;border-radius:6px}.m{background:#e8f5e9;color:#1b5e20;padding:6px 8px;border-radius:6px}.x{background:#fff3cd;padding:10px;border-radius:8px}
.tabs a{margin-right:6px}.f{display:grid;grid-template-columns:160px 1fr;gap:6px;align-items:start}code{background:#eee;padding:0 4px;border-radius:4px}
@media(max-width:720px){.w{flex-direction:column}nav{width:auto;max-height:150px}.f{grid-template-columns:1fr}}</style>';
 echo '<header><b>🗄 DB Admin · '.h(DB_NAME).'</b>';
 if(isset($_SESSION['dba']))echo '<form method=post style="margin:0">'.tok().'<input type=hidden name=a value=logout>'.h($_SESSION['dba']).' <button>ออกจากระบบ</button></form>';
 echo '</header><div class=w>';
 if(isset($_SESSION['dba'])){echo '<nav><a href="?v=sql" class="'.($v==='sql'&&!$t?'on':'').'">▶ SQL / Import / Export</a><hr>';
  foreach($T as $x)echo '<a href="?t='.urlencode($x).'" class="'.($x===$t?'on':'').'">'.h($x).'</a>';echo '</nav>';}
 echo '<main>'.$body.'</main></div></html>';}

$P=$_SERVER['REQUEST_METHOD']==='POST';$a=$_POST['a']??'';$msg='';

// ----- ล็อกอิน -----
if($P&&$a==='login'){
 if(($_SESSION['lt']??0)>time())$msg='<p class=e>ลองผิดหลายครั้ง กรุณารอ 5 นาที</p>';
 else{$r=null;try{$s=db()->prepare('SELECT username,password FROM admins WHERE username=?');$s->execute([trim($_POST['u']??'')]);$r=$s->fetch(PDO::FETCH_ASSOC);}catch(Exception $e){$msg='<p class=e>เชื่อมต่อฐานข้อมูลไม่ได้ ตรวจค่า DB_* (environment) และตาราง admins'.(envv('DB_DEBUG')==='1'||DB_PASS==='CHANGE_ME'?'<br><code>'.h($e->getMessage()).'</code>':'').'</p>';}
  if($r&&password_verify($_POST['p']??'',$r['password'])){session_regenerate_id(true);$_SESSION['dba']=$r['username'];$_SESSION['fail']=0;$_SESSION['csrf']=bin2hex(random_bytes(16));header('Location: '.strtok($_SERVER['REQUEST_URI'],'?'));exit;}
  if(!$msg){$msg='<p class=e>ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง</p>';if(($_SESSION['fail']=($_SESSION['fail']??0)+1)>=5){$_SESSION['lt']=time()+300;$_SESSION['fail']=0;}}}}
if(!isset($_SESSION['dba'])){shell($msg.'<h3>เข้าสู่ระบบแอดมิน</h3><form method=post><input type=hidden name=a value=login><p><input type=text name=u placeholder="ชื่อผู้ใช้แอดมิน" autocomplete=username><p><input type=password name=p placeholder="รหัสผ่าน" autocomplete=current-password><p><button class=b>เข้าสู่ระบบ</button></form>');exit;}
if($P&&!hash_equals($_SESSION['csrf'],$_POST['csrf']??'')){http_response_code(400);exit('CSRF');}
if($P&&$a==='logout'){session_destroy();header('Location: '.strtok($_SERVER['REQUEST_URI'],'?'));exit;}

$T=db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$t=in_array($_GET['t']??'',$T,true)?$_GET['t']:'';$v=$_GET['v']??($t?'browse':'sql');

// ----- Export -----
if(isset($_GET['export'])){$sel=$_GET['x']??$T;header('Content-Type: application/sql; charset=utf-8');header('Content-Disposition: attachment; filename="'.DB_NAME.'_'.date('Y-m-d_H-i-s').'.sql"');
 echo "-- MTTS export ".date('c')."\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";
 foreach($sel as $x){if(!in_array($x,$T,true))continue;echo 'DROP TABLE IF EXISTS '.id($x).";\n".db()->query('SHOW CREATE TABLE '.id($x))->fetch(PDO::FETCH_NUM)[1].";\n\n";
  $st=db()->query('SELECT * FROM '.id($x));while($r=$st->fetch(PDO::FETCH_NUM))echo 'INSERT INTO '.id($x).' VALUES('.implode(',',array_map(fn($z)=>$z===null?'NULL':db()->quote($z),$r)).");\n";echo "\n";}
 echo "SET FOREIGN_KEY_CHECKS=1;\n";exit;}

$cols=$pk=[];
if($t){$cols=db()->query('SHOW COLUMNS FROM '.id($t))->fetchAll(PDO::FETCH_ASSOC);foreach($cols as $c)if($c['Key']==='PRI')$pk[]=$c['Field'];}
$pkv=$_REQUEST['pk']??[];$wh=function()use($pk,$pkv){return implode(' AND ',array_map(fn($k)=>id($k).'=?',$pk));};
$pkp=function()use($pk,$pkv){return array_map(fn($k)=>$pkv[$k]??'',$pk);};

// ----- Actions -----
try{
if($P&&$t&&$a==='save'){$ins=$_POST['mode']==='ins';$f=[];
  foreach($cols as $c){$k=$c['Field'];$val=isset($_POST['n'][$k])?null:($_POST['f'][$k]??'');
   if($ins&&$val===''&&($c['Default']!==null||strpos($c['Extra'],'auto_increment')!==false||$c['Null']==='YES'))continue;$f[$k]=$val;}
  if($ins){db()->prepare('INSERT INTO '.id($t).($f?' ('.implode(',',array_map('id',array_keys($f))).') VALUES ('.implode(',',array_fill(0,count($f),'?')).')':' () VALUES ()'))->execute(array_values($f));}
  else{if(!$pk)throw new Exception('ตารางไม่มี Primary Key แก้ผ่าน SQL แทน');db()->prepare('UPDATE '.id($t).' SET '.implode(',',array_map(fn($k)=>id($k).'=?',array_keys($f))).' WHERE '.$wh().' LIMIT 1')->execute(array_merge(array_values($f),$pkp()));}
  $msg='<p class=m>บันทึกแล้ว</p>';$v='browse';}
if($P&&$t&&$a==='del'&&$pk){db()->prepare('DELETE FROM '.id($t).' WHERE '.$wh().' LIMIT 1')->execute($pkp());$msg='<p class=m>ลบแถวแล้ว</p>';$v='browse';}
if($P&&$t&&$a==='coldrop'){$c=$_POST['col']??'';if(in_array($c,array_column($cols,'Field'),true)){db()->exec('ALTER TABLE '.id($t).' DROP COLUMN '.id($c));$msg='<p class=m>ลบคอลัมน์ '.h($c).' แล้ว</p>';$cols=db()->query('SHOW COLUMNS FROM '.id($t))->fetchAll(PDO::FETCH_ASSOC);}$v='struct';}
if($P&&$t&&($a==='tbldrop'||$a==='trunc')){if(($_POST['name']??'')!==$t)$msg='<p class=e>พิมพ์ชื่อตารางไม่ตรง ไม่ได้ทำรายการ</p>';
  else{db()->exec(($a==='tbldrop'?'DROP TABLE ':'TRUNCATE TABLE ').id($t));$msg='<p class=m>ทำรายการกับ '.h($t).' แล้ว</p>';if($a==='tbldrop'){$T=db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$t='';$v='sql';}}}
}catch(Exception $e){$msg='<p class=e>'.h($e->getMessage()).'</p>';}

$o=$msg;
// ----- หน้า SQL / Import / Export -----
if($v==='sql'||$v==='import'){
 $sql=$_POST['sql']??'';$res='';
 if($P&&$a==='sql'&&trim($sql)!==''){$risk=[];foreach(split_sql($sql)as $x)if($r=risky($x))$risk[]=[$r,$x];
  if($risk&&empty($_POST['ok'])){$o.='<div class=x><b>⚠ คำสั่งเสี่ยง ต้องยืนยันก่อน</b><ul>';foreach($risk as $r)$o.='<li>'.h($r[0]).': <code>'.h(mb_substr($r[1],0,100)).'</code>';
   $o.='</ul><form method=post action="?v=sql">'.tok().'<input type=hidden name=a value=sql><input type=hidden name=ok value=1><textarea name=sql hidden>'.h($sql).'</textarea><button class="b r">ยืนยัน รันเลย</button> <a class="b g" href="?v=sql">ยกเลิก</a></form></div>';$sql='';$res='-';}
  else runsql($sql,$res);}
 if($P&&$a==='import'){if(empty($_POST['ok'])||empty($_FILES['f']['tmp_name']))$res='<p class=e>เลือกไฟล์และติ๊กยืนยันก่อน</p>';
  else{$c=file_get_contents($_FILES['f']['tmp_name']);$ansi=preg_match('/CREATE TABLE\s+"/i',$c);$n=0;
   try{db()->exec('SET FOREIGN_KEY_CHECKS=0');if($ansi)db()->exec("SET SESSION sql_mode='ANSI_QUOTES,NO_AUTO_VALUE_ON_ZERO'");
    foreach(split_sql($c)as $x){if(bad($x)||($ansi&&preg_match('/^SET\s+SQL_MODE/i',$x)))continue;db()->exec($x);$n++;}
    $res='<p class=m>นำเข้าสำเร็จ '.$n.' คำสั่ง</p>';}catch(Exception $e){$res='<p class=e>หยุดที่คำสั่งที่ '.($n+1).': '.h($e->getMessage()).'</p>';}
   $T=db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);}}
 $o.='<h3>คำสั่ง SQL</h3><form method=post action="?v=sql">'.tok().'<input type=hidden name=a value=sql><textarea name=sql id=q placeholder="SELECT * FROM students LIMIT 10;">'.h($res==='-'?'':$sql).'</textarea>
<p><button class=b>▶ รัน</button> <button type=button class="b g" data-s="CREATE TABLE new_table (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  name VARCHAR(100) NOT NULL,\n  created_at DATETIME DEFAULT CURRENT_TIMESTAMP\n) CHARACTER SET utf8mb4;">แม่แบบ: สร้างตาราง</button> <button type=button class="b g" data-s="ALTER TABLE '.h($t?:'ชื่อตาราง').' ADD COLUMN new_col VARCHAR(50) NULL;">แม่แบบ: เพิ่มคอลัมน์</button></form>
<script>document.querySelectorAll("[data-s]").forEach(b=>b.onclick=()=>q.value=b.dataset.s)</script>'.($res==='-'?'':$res).'
<hr><h3>Export (.sql)</h3><form method=get><input type=hidden name=export value=1><div class=sc>';
 foreach($T as $x)$o.='<label style="margin-right:12px"><input type=checkbox name="x[]" value="'.h($x).'" checked> '.h($x).'</label>';
 $o.='</div><button class=b>⬇ ดาวน์โหลด</button></form><hr><h3>Import (.sql)</h3><form method=post enctype=multipart/form-data action="?v=sql">'.tok().'<input type=hidden name=a value=import><input type=file name=f accept=".sql">
<p><label><input type=checkbox name=ok value=1> ฉันเข้าใจว่าไฟล์อาจ DROP/เขียนทับตารางเดิม</label><p><button class="b r">นำเข้า</button></form>';
}
// ----- Browse -----
elseif($t&&$v==='browse'){$p=max(1,(int)($_GET['p']??1));$names=array_column($cols,'Field');$s=in_array($_GET['s']??'',$names,true)?$_GET['s']:($pk[0]??'');$d=($_GET['d']??'')==='desc'?'DESC':'ASC';
 $tot=(int)db()->query('SELECT COUNT(*) FROM '.id($t))->fetchColumn();
 $rows=db()->query('SELECT * FROM '.id($t).($s?' ORDER BY '.id($s).' '.$d:'').' LIMIT '.PER.' OFFSET '.(($p-1)*PER))->fetchAll(PDO::FETCH_ASSOC);
 $o.='<h3>'.h($t).' <small>('.$tot.' แถว)</small></h3><p class=tabs><a class="b g" href="?t='.urlencode($t).'&v=struct">โครงสร้าง</a><a class=b href="?t='.urlencode($t).'&v=insert">+ เพิ่มแถว</a></p><div class=sc><table><tr><th>';
 foreach($names as $k)$o.='<th><a href="?t='.urlencode($t).'&s='.urlencode($k).'&d='.($s===$k&&$d==='ASC'?'desc':'asc').'">'.h($k).'</a>';
 foreach($rows as $r){$q=[];foreach($pk as $k)$q['pk['.$k.']']=$r[$k];$o.='<tr><td>';
  if($pk)$o.='<a href="?t='.urlencode($t).'&v=edit&'.http_build_query($q).'">✏</a> <form method=post style="display:inline" onsubmit="return confirm(\'ลบแถวนี้?\')">'.tok().'<input type=hidden name=a value=del>'.implode('',array_map(fn($k)=>'<input type=hidden name="pk['.h($k).']" value="'.h($r[$k]).'">',$pk)).'<button style="border:0;background:none;cursor:pointer">🗑</button></form>';
  foreach($r as $z)$o.='<td>'.($z===null?'<i>NULL</i>':h(mb_substr($z,0,80)));}
 $o.='</table></div>';if(!$pk)$o.='<p class=x>ตารางนี้ไม่มี Primary Key จึงแก้/ลบทีละแถวไม่ได้ ใช้หน้า SQL แทน</p>';
 $last=max(1,(int)ceil($tot/PER));if($p>1)$o.='<a class="b g" href="?t='.urlencode($t).'&p='.($p-1).'&s='.urlencode($s).'&d='.strtolower($d).'">‹</a> ';$o.='หน้า '.$p.'/'.$last.' ';if($p<$last)$o.='<a class="b g" href="?t='.urlencode($t).'&p='.($p+1).'&s='.urlencode($s).'&d='.strtolower($d).'">›</a>';}
// ----- Edit / Insert -----
elseif($t&&($v==='edit'||$v==='insert')){$cur=[];
 if($v==='edit'&&$pk){$st=db()->prepare('SELECT * FROM '.id($t).' WHERE '.$wh().' LIMIT 1');$st->execute($pkp());$cur=$st->fetch(PDO::FETCH_ASSOC)?:[];}
 $o.='<h3>'.($v==='edit'?'แก้ไข':'เพิ่มแถว').' · '.h($t).'</h3><form method=post action="?t='.urlencode($t).'">'.tok().'<input type=hidden name=a value=save><input type=hidden name=mode value='.($v==='edit'?'upd':'ins').'>';
 foreach($pk as $k)if($v==='edit')$o.='<input type=hidden name="pk['.h($k).']" value="'.h($pkv[$k]??'').'">';
 foreach($cols as $c){$k=$c['Field'];$val=$cur[$k]??null;$big=preg_match('/text|json|blob/i',$c['Type'])||strlen((string)$val)>100;
  $o.='<div class=f><label><b>'.h($k).'</b><br><small>'.h($c['Type']).'</small></label><div>'.($big?'<textarea name="f['.h($k).']">'.h($val).'</textarea>':'<input type=text name="f['.h($k).']" value="'.h($val).'">');
  if($c['Null']==='YES')$o.='<label><input type=checkbox name="n['.h($k).']" '.(($v==='edit'&&$val===null)?'checked':'').'> NULL</label>';$o.='</div></div>';}
 $o.='<p><button class=b>บันทึก</button> <a class="b g" href="?t='.urlencode($t).'">ยกเลิก</a></form>';}
// ----- Structure -----
elseif($t&&$v==='struct'){$o.='<h3>โครงสร้าง · '.h($t).'</h3><p class=tabs><a class="b g" href="?t='.urlencode($t).'">ดูข้อมูล</a><a class=b href="?v=sql&t='.urlencode($t).'">เขียน SQL (ALTER)</a></p><div class=sc><table><tr><th>คอลัมน์<th>ชนิด<th>Null<th>Key<th>Default<th>Extra<th>';
 foreach($cols as $c)$o.='<tr><td><b>'.h($c['Field']).'<td>'.h($c['Type']).'<td>'.h($c['Null']).'<td>'.h($c['Key']).'<td>'.h($c['Default']).'<td>'.h($c['Extra']).'<td><form method=post onsubmit="return confirm(\'ลบคอลัมน์นี้และข้อมูลในคอลัมน์?\')">'.tok().'<input type=hidden name=a value=coldrop><input type=hidden name=col value="'.h($c['Field']).'"><button class="b r">ลบ</button></form>';
 $o.='</table></div><div class=x><b>โซนอันตราย</b> — พิมพ์ชื่อตาราง <code>'.h($t).'</code> เพื่อยืนยัน<form method=post>'.tok().'<p><input type=text name=name placeholder="พิมพ์ชื่อตาราง"><p><button class="b r" name=a value=trunc>TRUNCATE (ล้างข้อมูลทั้งหมด)</button> <button class="b r" name=a value=tbldrop>DROP (ลบตาราง)</button></form></div>';}
else $o.='<p>เลือกตารางทางซ้าย หรือไปที่ SQL</p>';
shell($o,$T,$t,$v);
