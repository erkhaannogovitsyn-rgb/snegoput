<?php
// API проекта «Снего-Путь». PHP + MySQL (Open Server Panel).
header('Content-Type: application/json; charset=utf-8');
function out($x){ echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
function jin(){ $d = json_decode(file_get_contents('php://input'), true); return is_array($d) ? $d : []; }
try {
  $pdo = new PDO('mysql:host=127.0.0.1;dbname=snegoput;charset=utf8mb4', 'root', 'root',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Exception $ex) {
  out(['error' => 'Нет связи с БД. Проверь, что MySQL запущен в OSPanel и пароль root/root. '.$ex->getMessage()]);
}
$a = $_GET['a'] ?? '';
$NAP = ['Верхоянск','Оймякон','Тикси'];
$LIM_G = 4000000; $LIM_V = 16000000;

function seed($pdo, $NAP, $LIM_G, $LIM_V){
  $pdo->exec('DELETE FROM zayavki'); $pdo->exec('DELETE FROM reysy');
  $st = $pdo->prepare('INSERT INTO reysy (napr,data,tip,g,v,lim_g,lim_v) VALUES (?,?,?,?,?,?,?)');
  $first = null;
  foreach($NAP as $n){ foreach([7,14] as $d){
    $st->execute([$n, date('Y-m-d H:i:s', time()+$d*86400), 'зимник', 0, 0, $LIM_G, $LIM_V]);
    if($first === null) $first = $pdo->lastInsertId();
  }}
  $pdo->prepare('UPDATE reysy SET g=3900000, v=15850000 WHERE id=?')->execute([$first]);
}

if($a === 'state'){
  out([
    'reysy' => $pdo->query('SELECT * FROM reysy ORDER BY napr, data')->fetchAll(PDO::FETCH_ASSOC),
    'zayavki' => $pdo->query('SELECT * FROM zayavki ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC),
  ]);
}

if($a === 'sozdat_reys'){ $in = jin();
  $d = strtotime($in['data'] ?? '');
  if(!$d || $d < time() || !($in['lim_g'] > 0) || !($in['lim_v'] > 0)) out(['error' => 'Нужна будущая дата и положительные лимиты.']);
  $pdo->prepare('INSERT INTO reysy (napr,data,tip,g,v,lim_g,lim_v) VALUES (?,?,?,0,0,?,?)')
      ->execute([$in['napr'], date('Y-m-d H:i:s', $d), $in['tip'] ?? 'зимник', (int)$in['lim_g'], (int)$in['lim_v']]);
  out(['ok' => 1]);
}

if($a === 'create_zayavka'){ $in = jin();
  $g = (int)($in['g'] ?? 0); $v = (int)($in['v'] ?? 0);
  $kont = trim($in['kont'] ?? ''); $imya = trim($in['imya'] ?? ''); if($imya === '') $imya = 'не указано';
  if($g <= 0 || $v <= 0) out(['error' => 'Заявка пуста.']);
  if(mb_strlen($kont) < 5) out(['error' => 'Укажите контакт.']);
  do { $nomer = 'ЗА-'.random_int(100000, 999999);
       $q = $pdo->prepare('SELECT id FROM zayavki WHERE nomer=?'); $q->execute([$nomer]); } while($q->fetch());
  $pdo->prepare("INSERT INTO zayavki (nomer,reys_id,napr,imya,kont,g,v,itogo,sost,status) VALUES (?,NULL,?,?,?,?,?,?,?,'НА РАССМОТРЕНИИ')")
      ->execute([$nomer, $in['napr'], $imya, $kont, $g, $v, $in['itogo'], json_encode($in['sost'] ?? [], JSON_UNESCAPED_UNICODE)]);
  out(['ok' => 1, 'nomer' => $nomer]);
}

if($a === 'naznachit'){ $in = jin();
  $pdo->beginTransaction();
  try {
    $q = $pdo->prepare('SELECT * FROM zayavki WHERE nomer=? FOR UPDATE'); $q->execute([$in['nomer']]); $z = $q->fetch(PDO::FETCH_ASSOC);
    $q = $pdo->prepare('SELECT * FROM reysy WHERE id=? FOR UPDATE'); $q->execute([$in['reys_id']]); $r = $q->fetch(PDO::FETCH_ASSOC);
    if(!$z || $z['status'] !== 'НА РАССМОТРЕНИИ'){ $pdo->rollBack(); out(['error' => 'Заявка уже обработана.']); }
    if(!$r || $r['napr'] !== $z['napr']){ $pdo->rollBack(); out(['error' => 'Рейс не подходит по направлению.']); }
    if($z['g'] > $r['lim_g'] - $r['g'] || $z['v'] > $r['lim_v'] - $r['v']){ $pdo->rollBack(); out(['error' => 'На рейсе не хватило места — его заняли. Выберите другой рейс.']); }
    $pdo->prepare('UPDATE reysy SET g=g+?, v=v+? WHERE id=?')->execute([$z['g'], $z['v'], $r['id']]);
    $pdo->prepare("UPDATE zayavki SET status='ПОДТВЕРЖДЕНА', reys_id=? WHERE nomer=?")->execute([$r['id'], $z['nomer']]);
    $pdo->commit(); out(['ok' => 1]);
  } catch(Exception $ex){ $pdo->rollBack(); out(['error' => 'Ошибка: '.$ex->getMessage()]); }
}

if($a === 'otmena'){ $in = jin();
  $pdo->beginTransaction();
  $q = $pdo->prepare('SELECT * FROM zayavki WHERE nomer=? FOR UPDATE'); $q->execute([$in['nomer']]); $z = $q->fetch(PDO::FETCH_ASSOC);
  if(!$z || $z['status'] !== 'ПОДТВЕРЖДЕНА'){ $pdo->rollBack(); out(['ok' => 1, 'note' => 'Заявка не подтверждена, отменять нечего.']); }
  $pdo->prepare('UPDATE reysy SET g=g-?, v=v-? WHERE id=?')->execute([$z['g'], $z['v'], $z['reys_id']]);
  $pdo->prepare("UPDATE zayavki SET status='ОТМЕНЕНА', reys_id=NULL WHERE nomer=?")->execute([$z['nomer']]);
  $pdo->commit(); out(['ok' => 1]);
}

if($a === 'otklonit'){ $in = jin();
  $pdo->prepare("UPDATE zayavki SET status='ОТКЛОНЕНА' WHERE nomer=? AND status='НА РАССМОТРЕНИИ'")->execute([$in['nomer']]);
  out(['ok' => 1]);
}

if($a === 'udalit_reys'){ $in = jin();
  $q = $pdo->prepare("SELECT COUNT(*) c FROM zayavki WHERE reys_id=? AND status='ПОДТВЕРЖДЕНА'"); $q->execute([$in['id']]);
  if($q->fetch()['c'] > 0) out(['error' => 'Нельзя удалить рейс с подтверждёнными заявками.']);
  $pdo->prepare('DELETE FROM reysy WHERE id=?')->execute([$in['id']]);
  out(['ok' => 1]);
}

if($a === 'ust_zanyato'){ $in = jin();
  $pdo->prepare('UPDATE reysy SET g=?, v=? WHERE id=?')->execute([(int)$in['g'], (int)$in['v'], (int)$in['id']]);
  out(['ok' => 1]);
}

if($a === 'sbros'){ seed($pdo, $NAP, $LIM_G, $LIM_V); out(['ok' => 1]); }

out(['error' => 'Неизвестная команда: '.$a]);
