<?php
// API проекта «Снего-Путь». Настоящий сервер: PHP + MySQL, либо файловая БД на диске ПК (flock).
header('Content-Type: application/json; charset=utf-8');
function out($x){ echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
function jin(){ $d = json_decode(file_get_contents('php://input'), true); return is_array($d) ? $d : []; }

$DIR = __DIR__.'/data';
if(!is_dir($DIR)) @mkdir($DIR, 0777, true);
$FILE = $DIR.'/snegoput.json';
$LOCKF = $DIR.'/.lock';

function seedArray(){
  $reysy = []; $id = 1;
  foreach(['Верхоянск','Оймякон','Тикси'] as $n){
    foreach([7,14] as $d){
      $reysy[] = ['id'=>$id++, 'napr'=>$n, 'data'=>date('Y-m-d H:i:s', time()+$d*86400), 'tip'=>'зимник', 'g'=>0, 'v'=>0, 'lim_g'=>4000000, 'lim_v'=>16000000];
    }
  }
  $reysy[0]['g'] = 3900000; $reysy[0]['v'] = 15850000;
  return ['reysy'=>$reysy, 'zayavki'=>[]];
}
function f_read(){
  global $FILE;
  if(!is_file($FILE)) file_put_contents($FILE, json_encode(seedArray(), JSON_UNESCAPED_UNICODE), LOCK_EX);
  $d = json_decode((string)file_get_contents($FILE), true);
  if(!is_array($d) || !isset($d['reysy'])){ $d = seedArray(); file_put_contents($FILE, json_encode($d, JSON_UNESCAPED_UNICODE), LOCK_EX); }
  return $d;
}
function f_write($d){ global $FILE; file_put_contents($FILE, json_encode($d, JSON_UNESCAPED_UNICODE), LOCK_EX); }
function f_lock(){ global $LOCKF; $h = fopen($LOCKF, 'c'); if($h) flock($h, LOCK_EX); return $h; }
function f_unlock($h){ if($h){ flock($h, LOCK_UN); fclose($h); } }

$pdo = null; $chosenHost = '';
foreach(['127.0.0.1','127.0.1.30','localhost'] as $h){
  foreach(['','root'] as $p){
    try{
      $pdo = new PDO('mysql:host='.$h.';charset=utf8mb4', 'root', $p, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT=>2]);
      $chosenHost = $h; break 2;
    }catch(Exception $ex){ continue; }
  }
}
$ENGINE = 'file';
if($pdo){
  try{
    $pdo->exec('CREATE DATABASE IF NOT EXISTS snegoput CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
    $pdo->exec('USE snegoput');
    $pdo->exec('CREATE TABLE IF NOT EXISTS reysy (id INT AUTO_INCREMENT PRIMARY KEY, napr VARCHAR(60) NOT NULL, data DATETIME NOT NULL, tip VARCHAR(20) NOT NULL DEFAULT \'зимник\', g INT NOT NULL DEFAULT 0, v INT NOT NULL DEFAULT 0, lim_g INT NOT NULL DEFAULT 4000000, lim_v INT NOT NULL DEFAULT 16000000) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE IF NOT EXISTS zayavki (id INT AUTO_INCREMENT PRIMARY KEY, nomer VARCHAR(20) NOT NULL UNIQUE, reys_id INT NULL, napr VARCHAR(60) NOT NULL, imya VARCHAR(120) NOT NULL, kont VARCHAR(120) NOT NULL, g INT NOT NULL, v INT NOT NULL, itogo DECIMAL(10,2) NOT NULL, sost TEXT NOT NULL, status VARCHAR(20) NOT NULL DEFAULT \'НА РАССМОТРЕНИИ\', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (reys_id) REFERENCES reysy(id) ON DELETE SET NULL) ENGINE=InnoDB');
    if((int)$pdo->query('SELECT COUNT(*) c FROM reysy')->fetch()['c'] === 0){
      $st = $pdo->prepare('INSERT INTO reysy (napr,data,tip,g,v,lim_g,lim_v) VALUES (?,?,?,?,?,?,?)');
      $first = null;
      foreach(['Верхоянск','Оймякон','Тикси'] as $n){ foreach([7,14] as $d){
        $st->execute([$n, date('Y-m-d H:i:s', time()+$d*86400), 'зимник', 0, 0, 4000000, 16000000]);
        if($first === null) $first = $pdo->lastInsertId();
      }}
      $pdo->prepare('UPDATE reysy SET g=3900000, v=15850000 WHERE id=?')->execute([$first]);
    }
    $ENGINE = 'mysql';
  }catch(Exception $ex){ $pdo = null; $ENGINE = 'file'; }
}

$a = $_GET['a'] ?? '';

if($a === 'info'){
  if($ENGINE === 'mysql'){
    $r = $pdo->query('SELECT @@datadir AS d, VERSION() AS v')->fetch(PDO::FETCH_ASSOC);
    out(['engine'=>'mysql','php'=>PHP_VERSION,'host'=>$chosenHost,'version'=>$r['v'],'path'=>rtrim($r['d'],'\\/').'\\snegoput\\']);
  }
  out(['engine'=>'file','php'=>PHP_VERSION,'host'=>'127.0.0.1:8000','version'=>'flock-json','path'=>realpath($FILE) ?: $FILE]);
}

if($a === 'state'){
  if($ENGINE === 'mysql'){
    out(['engine'=>'mysql',
      'reysy'=>$pdo->query('SELECT * FROM reysy ORDER BY napr, data')->fetchAll(PDO::FETCH_ASSOC),
      'zayavki'=>$pdo->query('SELECT * FROM zayavki ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC)]);
  }
  $d = f_read();
  usort($d['reysy'], function($x,$y){ return strcmp($x['napr'].$x['data'], $y['napr'].$y['data']); });
  usort($d['zayavki'], function($x,$y){ return $y['id'] <=> $x['id']; });
  out(['engine'=>'file','reysy'=>$d['reysy'],'zayavki'=>$d['zayavki']]);
}

if($a === 'sozdat_reys'){ $in = jin();
  $ts = strtotime($in['data'] ?? '');
  if(!$ts || $ts < time() || !($in['lim_g'] > 0) || !($in['lim_v'] > 0)) out(['error'=>'Нужна будущая дата и положительные лимиты.']);
  if($ENGINE === 'mysql'){
    $pdo->prepare('INSERT INTO reysy (napr,data,tip,g,v,lim_g,lim_v) VALUES (?,?,?,0,0,?,?)')->execute([$in['napr'], date('Y-m-d H:i:s', $ts), $in['tip'] ?? 'зимник', (int)$in['lim_g'], (int)$in['lim_v']]);
    out(['ok'=>1,'id'=>$pdo->lastInsertId()]);
  }
  $h = f_lock(); $d = f_read();
  $id = 1; foreach($d['reysy'] as $r){ $id = max($id, $r['id']+1); }
  $d['reysy'][] = ['id'=>$id,'napr'=>$in['napr'],'data'=>date('Y-m-d H:i:s', $ts),'tip'=>$in['tip'] ?? 'зимник','g'=>0,'v'=>0,'lim_g'=>(int)$in['lim_g'],'lim_v'=>(int)$in['lim_v']];
  f_write($d); f_unlock($h); out(['ok'=>1,'id'=>$id]);
}

if($a === 'create_zayavka'){ $in = jin();
  $g = (int)($in['g'] ?? 0); $v = (int)($in['v'] ?? 0);
  $kont = trim($in['kont'] ?? ''); $imya = trim($in['imya'] ?? ''); if($imya === '') $imya = 'не указано';
  if($g <= 0 || $v <= 0) out(['error'=>'Заявка пуста: нужны вес и объём.']);
  if(mb_strlen($kont) < 5) out(['error'=>'Укажите контакт (телефон или почта, не короче 5 символов).']);
  if($ENGINE === 'mysql'){
    do{ $nomer = 'ЗА-'.random_int(100000,999999);
        $q = $pdo->prepare('SELECT id FROM zayavki WHERE nomer=?'); $q->execute([$nomer]); }while($q->fetch());
    $pdo->prepare("INSERT INTO zayavki (nomer,reys_id,napr,imya,kont,g,v,itogo,sost,status) VALUES (?,NULL,?,?,?,?,?,?,?,'НА РАССМОТРЕНИИ')")
        ->execute([$nomer,$in['napr'],$imya,$kont,$g,$v,$in['itogo'],json_encode($in['sost'] ?? [], JSON_UNESCAPED_UNICODE)]);
    out(['ok'=>1,'nomer'=>$nomer]);
  }
  $h = f_lock(); $d = f_read();
  do{ $nomer = 'ЗА-'.random_int(100000,999999); $ex = false;
      foreach($d['zayavki'] as $z){ if($z['nomer'] === $nomer) $ex = true; } }while($ex);
  $id = 1; foreach($d['zayavki'] as $z){ $id = max($id, $z['id']+1); }
  array_unshift($d['zayavki'], ['id'=>$id,'nomer'=>$nomer,'reys_id'=>null,'napr'=>$in['napr'],'imya'=>$imya,'kont'=>$kont,'g'=>$g,'v'=>$v,'itogo'=>$in['itogo'],'sost'=>json_encode($in['sost'] ?? [], JSON_UNESCAPED_UNICODE),'status'=>'НА РАССМОТРЕНИИ','created_at'=>date('Y-m-d H:i:s')]);
  f_write($d); f_unlock($h); out(['ok'=>1,'nomer'=>$nomer]);
}

if($a === 'naznachit'){ $in = jin();
  if($ENGINE === 'mysql'){
    $pdo->beginTransaction();
    try{
      $q = $pdo->prepare('SELECT * FROM zayavki WHERE nomer=? FOR UPDATE'); $q->execute([$in['nomer']]); $z = $q->fetch(PDO::FETCH_ASSOC);
      $q = $pdo->prepare('SELECT * FROM reysy WHERE id=? FOR UPDATE'); $q->execute([$in['reys_id']]); $r = $q->fetch(PDO::FETCH_ASSOC);
      if(!$z || $z['status'] !== 'НА РАССМОТРЕНИИ'){ $pdo->rollBack(); out(['error'=>'Заявка уже обработана.']); }
      if(!$r || $r['napr'] !== $z['napr']){ $pdo->rollBack(); out(['error'=>'Рейс не подходит по направлению.']); }
      if(strtotime($r['data']) < time()){ $pdo->rollBack(); out(['error'=>'Рейс уже ушёл.']); }
      if($z['g'] > $r['lim_g']-$r['g'] || $z['v'] > $r['lim_v']-$r['v']){ $pdo->rollBack(); out(['error'=>'На рейсе не хватило места — его заняли. Выберите другой рейс.']); }
      $pdo->prepare('UPDATE reysy SET g=g+?, v=v+? WHERE id=?')->execute([$z['g'],$z['v'],$r['id']]);
      $pdo->prepare("UPDATE zayavki SET status='ПОДТВЕРЖДЕНА', reys_id=? WHERE nomer=?")->execute([$r['id'],$z['nomer']]);
      $pdo->commit(); out(['ok'=>1]);
    }catch(Exception $ex){ $pdo->rollBack(); out(['error'=>'Ошибка: '.$ex->getMessage()]); }
  }
  $h = f_lock(); $d = f_read(); $z = null; $r = null;
  foreach($d['zayavki'] as &$x){ if($x['nomer'] === $in['nomer']) $z = &$x; } unset($x);
  foreach($d['reysy'] as &$x){ if((string)$x['id'] === (string)$in['reys_id']) $r = &$x; } unset($x);
  if(!$z || $z['status'] !== 'НА РАССМОТРЕНИИ'){ f_unlock($h); out(['error'=>'Заявка уже обработана.']); }
  if(!$r || $r['napr'] !== $z['napr']){ f_unlock($h); out(['error'=>'Рейс не подходит по направлению.']); }
  if(strtotime($r['data']) < time()){ f_unlock($h); out(['error'=>'Рейс уже ушёл.']); }
  if($z['g'] > $r['lim_g']-$r['g'] || $z['v'] > $r['lim_v']-$r['v']){ f_unlock($h); out(['error'=>'На рейсе не хватило места — его заняли. Выберите другой рейс.']); }
  $r['g'] += $z['g']; $r['v'] += $z['v']; $z['status'] = 'ПОДТВЕРЖДЕНА'; $z['reys_id'] = $r['id'];
  f_write($d); f_unlock($h); out(['ok'=>1]);
}

if($a === 'otmena'){ $in = jin();
  if($ENGINE === 'mysql'){
    $pdo->beginTransaction();
    $q = $pdo->prepare('SELECT * FROM zayavki WHERE nomer=? FOR UPDATE'); $q->execute([$in['nomer']]); $z = $q->fetch(PDO::FETCH_ASSOC);
    if(!$z || $z['status'] !== 'ПОДТВЕРЖДЕНА'){ $pdo->rollBack(); out(['ok'=>1,'note'=>'Заявка не подтверждена, отменять нечего.']); }
    $pdo->prepare('UPDATE reysy SET g=GREATEST(0,g-?), v=GREATEST(0,v-?) WHERE id=?')->execute([$z['g'],$z['v'],$z['reys_id']]);
    $pdo->prepare("UPDATE zayavki SET status='ОТМЕНЕНА', reys_id=NULL WHERE nomer=?")->execute([$z['nomer']]);
    $pdo->commit(); out(['ok'=>1]);
  }
  $h = f_lock(); $d = f_read(); $z = null;
  foreach($d['zayavki'] as &$x){ if($x['nomer'] === $in['nomer']) $z = &$x; } unset($x);
  if(!$z || $z['status'] !== 'ПОДТВЕРЖДЕНА'){ f_unlock($h); out(['ok'=>1,'note'=>'Заявка не подтверждена, отменять нечего.']); }
  foreach($d['reysy'] as &$r){ if((string)$r['id'] === (string)$z['reys_id']){ $r['g'] = max(0,$r['g']-$z['g']); $r['v'] = max(0,$r['v']-$z['v']); } } unset($r);
  $z['status'] = 'ОТМЕНЕНА'; $z['reys_id'] = null;
  f_write($d); f_unlock($h); out(['ok'=>1]);
}

if($a === 'otklonit'){ $in = jin();
  if($ENGINE === 'mysql'){
    $pdo->prepare("UPDATE zayavki SET status='ОТКЛОНЕНА' WHERE nomer=? AND status='НА РАССМОТРЕНИИ'")->execute([$in['nomer']]);
    out(['ok'=>1]);
  }
  $h = f_lock(); $d = f_read();
  foreach($d['zayavki'] as &$z){ if($z['nomer'] === $in['nomer'] && $z['status'] === 'НА РАССМОТРЕНИИ') $z['status'] = 'ОТКЛОНЕНА'; } unset($z);
  f_write($d); f_unlock($h); out(['ok'=>1]);
}

if($a === 'udalit_zayavku'){ $in = jin();
  if($ENGINE === 'mysql'){
    $q = $pdo->prepare('SELECT status FROM zayavki WHERE nomer=?'); $q->execute([$in['nomer']]); $z = $q->fetch(PDO::FETCH_ASSOC);
    if(!$z) out(['error'=>'Заявка не найдена.']);
    if(!in_array($z['status'], ['ОТКЛОНЕНА','ОТМЕНЕНА'])) out(['error'=>'Удалять можно только отклонённые или отменённые заявки.']);
    $pdo->prepare('DELETE FROM zayavki WHERE nomer=?')->execute([$in['nomer']]);
    out(['ok'=>1]);
  }
  $h = f_lock(); $d = f_read(); $st = null;
  foreach($d['zayavki'] as $z){ if($z['nomer'] === $in['nomer']) $st = $z['status']; }
  if($st === null){ f_unlock($h); out(['error'=>'Заявка не найдена.']); }
  if(!in_array($st, ['ОТКЛОНЕНА','ОТМЕНЕНА'])){ f_unlock($h); out(['error'=>'Удалять можно только отклонённые или отменённые заявки.']); }
  $d['zayavki'] = array_values(array_filter($d['zayavki'], function($z) use ($in){ return $z['nomer'] !== $in['nomer']; }));
  f_write($d); f_unlock($h); out(['ok'=>1]);
}

if($a === 'udalit_reys'){ $in = jin();
  if($ENGINE === 'mysql'){
    $q = $pdo->prepare("SELECT COUNT(*) c FROM zayavki WHERE reys_id=? AND status='ПОДТВЕРЖДЕНА'"); $q->execute([$in['id']]);
    if($q->fetch()['c'] > 0) out(['error'=>'Нельзя удалить рейс с подтверждёнными заявками.']);
    $pdo->prepare('DELETE FROM reysy WHERE id=?')->execute([$in['id']]);
    out(['ok'=>1]);
  }
  $h = f_lock(); $d = f_read();
  foreach($d['zayavki'] as $z){ if((string)$z['reys_id'] === (string)$in['id'] && $z['status'] === 'ПОДТВЕРЖДЕНА'){ f_unlock($h); out(['error'=>'Нельзя удалить рейс с подтверждёнными заявками.']); } }
  $d['reysy'] = array_values(array_filter($d['reysy'], function($r) use ($in){ return (string)$r['id'] !== (string)$in['id']; }));
  f_write($d); f_unlock($h); out(['ok'=>1]);
}

if($a === 'ust_zanyato'){ $in = jin();
  $g = max(0,(int)$in['g']); $v = max(0,(int)$in['v']);
  if($ENGINE === 'mysql'){
    $pdo->prepare('UPDATE reysy SET g=?, v=? WHERE id=?')->execute([$g,$v,(int)$in['id']]);
    out(['ok'=>1]);
  }
  $h = f_lock(); $d = f_read();
  foreach($d['reysy'] as &$r){ if((string)$r['id'] === (string)$in['id']){ $r['g'] = $g; $r['v'] = $v; } } unset($r);
  f_write($d); f_unlock($h); out(['ok'=>1]);
}

if($a === 'sbros'){
  if($ENGINE === 'mysql'){
    $pdo->exec('DELETE FROM zayavki'); $pdo->exec('DELETE FROM reysy');
    $st = $pdo->prepare('INSERT INTO reysy (napr,data,tip,g,v,lim_g,lim_v) VALUES (?,?,?,?,?,?,?)');
    $first = null;
    foreach(['Верхоянск','Оймякон','Тикси'] as $n){ foreach([7,14] as $d){
      $st->execute([$n, date('Y-m-d H:i:s', time()+$d*86400), 'зимник', 0, 0, 4000000, 16000000]);
      if($first === null) $first = $pdo->lastInsertId();
    }}
    $pdo->prepare('UPDATE reysy SET g=3900000, v=15850000 WHERE id=?')->execute([$first]);
    out(['ok'=>1]);
  }
  $h = f_lock(); f_write(seedArray()); f_unlock($h); out(['ok'=>1]);
}

out(['error'=>'Неизвестная команда: '.$a]);