<?php
declare(strict_types=1);
/**
* Снего-Путь · серверный API (учебная практика, кейс 2)
* PHP 8.1+ · MySQL 8 (OSPanel) с автоматическим переходом на файловую JSON-БД под flock.
* Клиент: index.html (заказчик), disp.html (диспетчер). Все ответы — JSON.
*
* Тарифы кейса: 100 ₽/кг; 4000 кг / 16 м³ = 250 кг/м³ → 25 000 ₽/м³.
* Доставка = max(вес×100, объём×25000). Считает СЕРВЕР, клиенту не доверяем.
*/
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
const DISP_LOGIN = 'dispetcher';
const DISP_PASS  = 'disp2024';          // учебный проект: пароль диспетчера в коде (по ТЗ)
const TARIFF_KG  = 100;                 // ₽ за кг
const TARIFF_M3  = 25000;               // ₽ за м³
const LIM_G      = 4000000;             // лимит рейса по весу, г (4 000 кг)
const LIM_V      = 16000000;            // лимит рейса по объёму, см³ (16 м³)
const DB_HOST = '127.0.0.1';
const DB_PORT = 3306;
const DB_USER = 'root';
const DB_PASS = '';                     // OSPanel по умолчанию: root без пароля
const DB_NAME = 'snegoput';
const MYSQL_RETRY_SEC = 60;             // после неудачи не дёргаем MySQL минуту → быстрые ответы
const DATA_DIR = __DIR__ . DIRECTORY_SEPARATOR . 'data';
const DIRS = ['Айхал','Батагай','Батагай-Алыта','Белая Гора','Верхоянск','Вилюйск','Жиганск','Зырянка','Ленск','Мирный','Нюрба','Оймякон','Олёкминск','Саскылах','Среднеколымск','Сунтар','Тикси','Томтор','Усть-Нера','Удачный','Черский','Чокурдах','Хонуу','Депутатский'];
const REGS = ['обычный','охлаждённый','заморозка'];
const CLASSES = ['продукты','бытовое','топливо/уголь'];
const STATUSES = ['НА РАССМОТРЕНИИ','ПОДТВЕРЖДЕНА','ОТКЛОНЕНА','ОТМЕНЕНА'];
/* ------------------------------------------------------------------ */
/* Утилиты                                                             */
/* ------------------------------------------------------------------ */
// Полифилы mbstring: API работает даже на сборке PHP без расширения mbstring.
if (!function_exists('mb_strlen')) {
function mb_strlen(string $s): int { return (int)preg_match_all('/./us', $s); }
}
if (!function_exists('mb_substr')) {
function mb_substr(string $s, int $start, ?int $length = null): string {
preg_match_all('/./us', $s, $m); return implode('', array_slice($m[0], $start, $length));
}
}
if (!function_exists('mb_strtolower')) {
function mb_strtolower(string $s): string { return strtolower($s); } // e-mail — ASCII
}
function out(array $res): void { echo json_encode($res, JSON_UNESCAPED_UNICODE); exit; }
function nowSql(): string { return date('Y-m-d H:i:s'); }
function rndTok(): string { return bin2hex(random_bytes(24)); }
function ensureDataDir(): void { if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0777, true); }
/** Стартовые рейсы: по каждому направлению недельные интервалы.
*  Первый рейс Верхоянска заранее заполнен: 3 900 кг и 15,85 м³ (сценарий защиты). */
function seedReysy(): array {
$plan = [
['Верхоянск',7,3900000,15850000],['Верхоянск',14,0,0],['Верхоянск',21,0,0],
['Оймякон',7,0,0],['Оймякон',14,0,0],['Тикси',7,0,0],['Тикси',14,0,0],
['Батагай',10,0,0],['Жиганск',12,0,0],['Мирный',9,0,0],['Нюрба',8,0,0],
['Чокурдах',16,0,0],['Белая Гора',15,0,0],['Усть-Нера',11,0,0],
];
$rows = [];
foreach ($plan as $i => $p) {
$rows[] = ['id'=>$i+1,'napr'=>$p[0],'data'=>date('Y-m-d H:i:s', time()+$p[1]*86400),
'tip'=>'зимник','g'=>$p[2],'v'=>$p[3],'lim_g'=>LIM_G,'lim_v'=>LIM_V];
}
return $rows;
}
/** Проверка состава и расчёт стоимости на сервере.
*  items: [{n,qty,g,v,p,cls,chem,reg}] — g в граммах, v в см³, p в ₽ за единицу. */
function validateItems(array $items, string $napr, string $kont): array {
if (!in_array($napr, DIRS, true)) return ['error'=>'Неизвестное направление.'];
if (mb_strlen(trim($kont)) < 5)   return ['error'=>'Укажите контакт (телефон или почту, от 5 символов).'];
if (!$items)                      return ['error'=>'Заявка пуста: добавьте товары или свой груз.'];
$g=0; $v=0; $tov=0; $sost=[]; $regs=[]; $hasFood=false; $hasChem=false; $hasFuel=false;
foreach ($items as $it) {
if (!is_array($it)) return ['error'=>'Некорректная строка состава.'];
$qty=(int)($it['qty']??0); $ig=(int)($it['g']??0); $iv=(int)($it['v']??0); $ip=(int)($it['p']??0);
$n=trim((string)($it['n']??'')); $reg=(string)($it['reg']??'обычный');
$cls=(string)($it['cls']??'бытовое'); $chem=!empty($it['chem']);
if ($qty<1 || $qty>999)        return ['error'=>'Количество должно быть от 1 до 999.'];
if ($ig<=0 || $iv<=0)          return ['error'=>'У каждой строки должны быть положительные вес и объём.'];
if ($ip<0)                     return ['error'=>'Цена не может быть отрицательной.'];
if ($n==='' || mb_strlen($n)>160) return ['error'=>'Укажите название груза (до 160 символов).'];
if (!in_array($reg, REGS, true))   return ['error'=>'Неизвестный температурный режим.'];
if (!in_array($cls, CLASSES, true))return ['error'=>'Неизвестный класс груза.'];
$g+=$ig*$qty; $v+=$iv*$qty; $tov+=$ip*$qty; $regs[$reg]=true;
if ($chem) $hasChem=true;
if ($cls==='продукты') $hasFood=true;
if ($cls==='топливо/уголь') { $hasFuel=true; if ($reg!=='обычный') return ['error'=>'Топливо/уголь возят только в обычном режиме.']; }
$sost[]=$n.' ×'.$qty.' — '.rtrim(rtrim(number_format($ig*$qty/1000,3,',',' '),'0'),',').' кг, '
.rtrim(rtrim(number_format($iv*$qty/1e6,4,',',' '),'0'),',').' м³, '.$reg.($chem?' (бытовая химия)':'');
}
if ($g<=0 || $v<=0) return ['error'=>'Заявка пуста: нулевой вес или объём.'];
if (isset($regs['охлаждённый'],$regs['заморозка'])) return ['error'=>'Охлаждённый и заморозка — разные температурные зоны: оформите двумя заявками.'];
if ($hasFood && $hasChem) return ['error'=>'Продукты и бытовая химия несовместимы: разделите на две заявки.'];
$dost=(int)max(round($g/1000*TARIFF_KG), round($v/1e6*TARIFF_M3));
return ['ok'=>1,'g'=>$g,'v'=>$v,'tovary'=>$tov,'dostavka'=>$dost,'itogo'=>$tov+$dost,
'sost'=>json_encode($sost, JSON_UNESCAPED_UNICODE)];
}
/** Ближайший предстоящий рейс направления, где хватает и веса, и объёма. */
function predReys(array $reysy, string $napr, int $g, int $v): ?array {
$best=null;
foreach ($reysy as $r) {
if ($r['napr']!==$napr) continue;
if (strtotime((string)$r['data'])<=time()) continue;
if ((int)$r['lim_g']-(int)$r['g']<$g) continue;
if ((int)$r['lim_v']-(int)$r['v']<$v) continue;
if ($best===null || strtotime((string)$r['data'])<strtotime((string)$best['data'])) $best=$r;
}
return $best;
}
/* ------------------------------------------------------------------ */
/* MySQL                                                               */
/* ------------------------------------------------------------------ */
function mysql(): ?PDO {
static $pdo=null, $tried=false;
if ($pdo instanceof PDO) return $pdo;
if ($tried) return null;
$tried=true;
ensureDataDir();
$stamp=DATA_DIR.DIRECTORY_SEPARATOR.'mysql.off';
if (is_file($stamp) && time()-(int)filemtime($stamp) < MYSQL_RETRY_SEC) return null;
if (!in_array('mysql', PDO::getAvailableDrivers(), true)) { @touch($stamp); return null; }
try {
$pdo=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';charset=utf8mb4', DB_USER, DB_PASS, [
PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
PDO::ATTR_TIMEOUT=>1,                 // быстрый отказ, если MySQL выключен
PDO::ATTR_EMULATE_PREPARES=>false,
]);
$pdo->exec('CREATE DATABASE IF NOT EXISTS `'.DB_NAME.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$pdo->exec('USE `'.DB_NAME.'`');
initSchema($pdo);
@unlink($stamp);
return $pdo;
} catch (Throwable $e) { @touch($stamp); $pdo=null; return null; }
}
function initSchema(PDO $pdo): void {
$pdo->exec("CREATE TABLE IF NOT EXISTS reysy(
id INT AUTO_INCREMENT PRIMARY KEY,
napr VARCHAR(64) NOT NULL,
data DATETIME NOT NULL,
tip VARCHAR(16) NOT NULL DEFAULT 'зимник',
g BIGINT NOT NULL DEFAULT 0,
v BIGINT NOT NULL DEFAULT 0,
lim_g BIGINT NOT NULL DEFAULT 4000000,
lim_v BIGINT NOT NULL DEFAULT 16000000
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS zayavki(
id INT AUTO_INCREMENT PRIMARY KEY,
nomer VARCHAR(16) NOT NULL UNIQUE,
reys_id INT NULL,
napr VARCHAR(64) NOT NULL,
imya VARCHAR(120) NOT NULL,
kont VARCHAR(120) NOT NULL,
email VARCHAR(190) NULL,
g BIGINT NOT NULL, v BIGINT NOT NULL,
tovary INT NOT NULL DEFAULT 0,
dostavka INT NOT NULL DEFAULT 0,
itogo INT NOT NULL DEFAULT 0,
sost TEXT NOT NULL,
status VARCHAR(24) NOT NULL DEFAULT 'НА РАССМОТРЕНИИ',
created_at DATETIME NOT NULL,
INDEX(status), INDEX(email), INDEX(reys_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS users(
id INT AUTO_INCREMENT PRIMARY KEY,
email VARCHAR(190) NOT NULL UNIQUE,
name VARCHAR(120) NOT NULL,
pass_hash VARCHAR(255) NOT NULL,
created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS sessions(
token CHAR(48) PRIMARY KEY,
email VARCHAR(190) NOT NULL,
role VARCHAR(8) NOT NULL,
created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$n=(int)$pdo->query('SELECT COUNT(*) FROM reysy')->fetchColumn();
if ($n===0) {
$ins=$pdo->prepare('INSERT INTO reysy(napr,data,tip,g,v,lim_g,lim_v) VALUES(?,?,?,?,?,?,?)');
foreach (seedReysy() as $r) $ins->execute([$r['napr'],$r['data'],$r['tip'],$r['g'],$r['v'],$r['lim_g'],$r['lim_v']]);
}
}
/* ------------------------------------------------------------------ */
/* Хранилища: общий интерфейс, две реализации                          */
/* ------------------------------------------------------------------ */
interface Store {
public function engine(): string;
public function reysy(): array;
public function zayavkiAll(): array;
public function zayavkiFor(string $email): array;
public function findZ(string $nomer): ?array;
public function findR(int $id): ?array;
public function addSession(string $token, string $email, string $role): void;
public function findSession(string $token): ?array;
public function delSession(string $token): void;
public function addUser(string $email, string $name, string $hash): array;   // ['ok']|['error']
public function findUser(string $email): ?array;
public function createZ(array $z): void;
public function reserve(string $nomer, int $rid): array;                    // атомарный резерв
public function cancel(string $nomer): array;                               // идемпотентно
public function reject(string $nomer): array;
public function deleteZ(string $nomer): array;
public function addR(string $napr, string $data, string $tip, int $lg, int $lv): array;
public function deleteR(int $id): array;
public function setOcc(int $id, int $g, int $v): array;
public function reset(): void;
public function probe(): array;                                             // запись-чтение-удаление
public function forceCleanup(array $nomera, int $rid): void;                // для автотестов
public function dataPath(): string;
}
final class MySQLStore implements Store {
public function __construct(private PDO $pdo) {}
public function engine(): string { return 'mysql'; }
public function dataPath(): string { return 'MySQL · база '.DB_NAME.' @ '.DB_HOST.':'.DB_PORT; }
public function reysy(): array { return $this->pdo->query('SELECT * FROM reysy ORDER BY id')->fetchAll(PDO::FETCH_ASSOC); }
public function zayavkiAll(): array { return $this->pdo->query('SELECT * FROM zayavki ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC); }
public function zayavkiFor(string $email): array {
$st=$this->pdo->prepare('SELECT * FROM zayavki WHERE email=? ORDER BY id DESC'); $st->execute([$email]);
return $st->fetchAll(PDO::FETCH_ASSOC);
}
public function findZ(string $nomer): ?array {
$st=$this->pdo->prepare('SELECT * FROM zayavki WHERE nomer=?'); $st->execute([$nomer]);
return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
public function findR(int $id): ?array {
$st=$this->pdo->prepare('SELECT * FROM reysy WHERE id=?'); $st->execute([$id]);
return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
public function addSession(string $token, string $email, string $role): void {
$this->pdo->prepare('INSERT INTO sessions(token,email,role,created_at) VALUES(?,?,?,?)')
->execute([$token,$email,$role,nowSql()]);
}
public function findSession(string $token): ?array {
if ($token==='') return null;
$st=$this->pdo->prepare('SELECT * FROM sessions WHERE token=?'); $st->execute([$token]);
return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
public function delSession(string $token): void {
$this->pdo->prepare('DELETE FROM sessions WHERE token=?')->execute([$token]);
}
public function addUser(string $email, string $name, string $hash): array {
if ($this->findUser($email)) return ['error'=>'Такой e-mail уже зарегистрирован.'];
$this->pdo->prepare('INSERT INTO users(email,name,pass_hash,created_at) VALUES(?,?,?,?)')
->execute([$email,$name,$hash,nowSql()]);
return ['ok'=>1];
}
public function findUser(string $email): ?array {
$st=$this->pdo->prepare('SELECT * FROM users WHERE email=?'); $st->execute([$email]);
return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
public function createZ(array $z): void {
$this->pdo->prepare('INSERT INTO zayavki(nomer,reys_id,napr,imya,kont,email,g,v,tovary,dostavka,itogo,sost,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
->execute([$z['nomer'],null,$z['napr'],$z['imya'],$z['kont'],$z['email'],$z['g'],$z['v'],$z['tovary'],$z['dostavka'],$z['itogo'],$z['sost'],'НА РАССМОТРЕНИИ',nowSql()]);
}
public function reserve(string $nomer, int $rid): array {
$this->pdo->beginTransaction();
try {
$st=$this->pdo->prepare('SELECT * FROM zayavki WHERE nomer=? FOR UPDATE'); $st->execute([$nomer]);
$z=$st->fetch(PDO::FETCH_ASSOC);
$st=$this->pdo->prepare('SELECT * FROM reysy WHERE id=? FOR UPDATE'); $st->execute([$rid]);
$r=$st->fetch(PDO::FETCH_ASSOC);
$err=$this->checkReserve($z,$r);
if ($err) { $this->pdo->rollBack(); return $err; }
$this->pdo->prepare('UPDATE reysy SET g=g+?, v=v+? WHERE id=?')->execute([$z['g'],$z['v'],$rid]);
$this->pdo->prepare("UPDATE zayavki SET status='ПОДТВЕРЖДЕНА', reys_id=? WHERE nomer=?")->execute([$rid,$nomer]);
$this->pdo->commit();
return ['ok'=>1];
} catch (Throwable $e) { $this->pdo->rollBack(); throw $e; }
}
private function checkReserve(?array $z, ?array $r): ?array {
if (!$z || $z['status']!=='НА РАССМОТРЕНИИ') return ['error'=>'Заявка уже обработана.'];
if (!$r || $r['napr']!==$z['napr']) return ['error'=>'Рейс не подходит по направлению.'];
if (strtotime((string)$r['data'])<=time()) return ['error'=>'Рейс уже ушёл.'];
if ((int)$z['g']>(int)$r['lim_g']-(int)$r['g'] || (int)$z['v']>(int)$r['lim_v']-(int)$r['v'])
return ['error'=>'На рейсе не хватило места — его заняли. Выберите другой рейс.'];
return null;
}
public function cancel(string $nomer): array {
$this->pdo->beginTransaction();
try {
$st=$this->pdo->prepare('SELECT * FROM zayavki WHERE nomer=? FOR UPDATE'); $st->execute([$nomer]);
$z=$st->fetch(PDO::FETCH_ASSOC);
if (!$z || $z['status']!=='ПОДТВЕРЖДЕНА') { $this->pdo->commit(); return ['ok'=>1,'note'=>'Отменять нечего.']; }
if ($z['reys_id']) {
$this->pdo->prepare('UPDATE reysy SET g=GREATEST(0,g-?), v=GREATEST(0,v-?) WHERE id=?')
->execute([$z['g'],$z['v'],$z['reys_id']]);
}
$this->pdo->prepare("UPDATE zayavki SET status='ОТМЕНЕНА', reys_id=NULL WHERE nomer=?")->execute([$nomer]);
$this->pdo->commit();
return ['ok'=>1];
} catch (Throwable $e) { $this->pdo->rollBack(); throw $e; }
}
public function reject(string $nomer): array {
$this->pdo->prepare("UPDATE zayavki SET status='ОТКЛОНЕНА' WHERE nomer=? AND status='НА РАССМОТРЕНИИ'")->execute([$nomer]);
return ['ok'=>1];
}
public function deleteZ(string $nomer): array {
$z=$this->findZ($nomer);
if (!$z) return ['error'=>'Заявка не найдена.'];
if (!in_array($z['status'],['ОТКЛОНЕНА','ОТМЕНЕНА'],true)) return ['error'=>'Удалять можно только отклонённые или отменённые заявки.'];
$this->pdo->prepare('DELETE FROM zayavki WHERE nomer=?')->execute([$nomer]);
return ['ok'=>1];
}
public function addR(string $napr, string $data, string $tip, int $lg, int $lv): array {
$this->pdo->prepare('INSERT INTO reysy(napr,data,tip,g,v,lim_g,lim_v) VALUES(?,?,?,?,0,?,?)')
->execute([$napr,$data,$tip,0,$lg,$lv]);
return ['ok'=>1,'id'=>(int)$this->pdo->lastInsertId()];
}
public function deleteR(int $id): array {
$st=$this->pdo->prepare("SELECT COUNT(*) FROM zayavki WHERE reys_id=? AND status='ПОДТВЕРЖДЕНА'"); $st->execute([$id]);
if ((int)$st->fetchColumn()>0) return ['error'=>'Нельзя удалить рейс с подтверждёнными заявками.'];
$this->pdo->prepare('DELETE FROM reysy WHERE id=?')->execute([$id]);
return ['ok'=>1];
}
public function setOcc(int $id, int $g, int $v): array {
$r=$this->findR($id); if (!$r) return ['error'=>'Рейс не найден.'];
$g=max(0,min($g,(int)$r['lim_g'])); $v=max(0,min($v,(int)$r['lim_v']));
$this->pdo->prepare('UPDATE reysy SET g=?, v=? WHERE id=?')->execute([$g,$v,$id]);
return ['ok'=>1];
}
public function reset(): void {
$this->pdo->exec('DELETE FROM zayavki');
$this->pdo->exec('DELETE FROM reysy');
$this->pdo->exec('ALTER TABLE reysy AUTO_INCREMENT=1');
$ins=$this->pdo->prepare('INSERT INTO reysy(napr,data,tip,g,v,lim_g,lim_v) VALUES(?,?,?,?,?,?,?)');
foreach (seedReysy() as $r) $ins->execute([$r['napr'],$r['data'],$r['tip'],$r['g'],$r['v'],$r['lim_g'],$r['lim_v']]);
}
public function probe(): array {
$t0=microtime(true); $tok='probe-'.rndTok();
$this->addSession($tok,'__probe__','probe');
$ok=$this->findSession($tok)!==null;
$this->delSession($tok);
return ['ok'=>$ok?1:0,'ms'=>round((microtime(true)-$t0)*1000,1),'path'=>$this->dataPath()];
}
public function forceCleanup(array $nomera, int $rid): void {
foreach ($nomera as $n) $this->pdo->prepare('DELETE FROM zayavki WHERE nomer=?')->execute([$n]);
$this->pdo->prepare('DELETE FROM reysy WHERE id=?')->execute([$rid]);
}
}
final class FileStore implements Store {
private string $path;
public function __construct() { ensureDataDir(); $this->path=DATA_DIR.DIRECTORY_SEPARATOR.'snegoput.json'; }
public function engine(): string { return 'file'; }
public function dataPath(): string { return $this->path; }
/** Транзакция файловой БД: эксклюзивная блокировка на весь цикл чтения-изменения-записи. */
private function tx(callable $fn): array {
$fh=fopen($this->path,'c+');
if (!$fh) return ['error'=>'Не удалось открыть файловую БД.'];
flock($fh,LOCK_EX);
$raw=stream_get_contents($fh);
$db=json_decode($raw?:'',true);
if (!is_array($db) || !isset($db['reysy'])) $db=['reysy'=>seedReysy(),'zayavki'=>[],'users'=>[],'sessions'=>[],'seq'=>14];
foreach (['reysy','zayavki','users','sessions'] as $k) if (!isset($db[$k]) || !is_array($db[$k])) $db[$k]=[];
if (!isset($db['seq'])) $db['seq']=count($db['reysy']);
$res=$fn($db);
ftruncate($fh,0); rewind($fh);
fwrite($fh,json_encode($db,JSON_UNESCAPED_UNICODE)); fflush($fh);
flock($fh,LOCK_UN); fclose($fh);
return $res;
}
public function reysy(): array { return $this->tx(fn(&$db)=>['ok'=>1,'rows'=>$db['reysy']])['rows']; }
public function zayavkiAll(): array { return $this->tx(fn(&$db)=>['ok'=>1,'rows'=>$db['zayavki']])['rows']; }
public function zayavkiFor(string $email): array {
return $this->tx(fn(&$db)=>['ok'=>1,'rows'=>array_values(array_filter($db['zayavki'],fn($z)=>($z['email']??null)===$email))])['rows'];
}
public function findZ(string $nomer): ?array {
$r=$this->tx(function(&$db)use($nomer){ foreach($db['zayavki'] as $z) if($z['nomer']===$nomer) return ['ok'=>1,'z'=>$z]; return ['ok'=>1,'z'=>null]; });
return $r['z'];
}
public function findR(int $id): ?array {
$r=$this->tx(function(&$db)use($id){ foreach($db['reysy'] as $x) if((int)$x['id']===$id) return ['ok'=>1,'r'=>$x]; return ['ok'=>1,'r'=>null]; });
return $r['r'];
}
public function addSession(string $token, string $email, string $role): void {
$this->tx(function(&$db)use($token,$email,$role){ $db['sessions'][]=['token'=>$token,'email'=>$email,'role'=>$role,'created_at'=>nowSql()]; return ['ok'=>1]; });
}
public function findSession(string $token): ?array {
if ($token==='') return null;
$r=$this->tx(function(&$db)use($token){ foreach($db['sessions'] as $s) if($s['token']===$token) return ['ok'=>1,'s'=>$s]; return ['ok'=>1,'s'=>null]; });
return $r['s'];
}
public function delSession(string $token): void {
$this->tx(function(&$db)use($token){ $db['sessions']=array_values(array_filter($db['sessions'],fn($s)=>$s['token']!==$token)); return ['ok'=>1]; });
}
public function addUser(string $email, string $name, string $hash): array {
return $this->tx(function(&$db)use($email,$name,$hash){
foreach($db['users'] as $u) if($u['email']===$email) return ['error'=>'Такой e-mail уже зарегистрирован.'];
$db['users'][]=['email'=>$email,'name'=>$name,'pass_hash'=>$hash,'created_at'=>nowSql()];
return ['ok'=>1];
});
}
public function findUser(string $email): ?array {
$r=$this->tx(function(&$db)use($email){ foreach($db['users'] as $u) if($u['email']===$email) return ['ok'=>1,'u'=>$u]; return ['ok'=>1,'u'=>null]; });
return $r['u'];
}
public function createZ(array $z): void {
$this->tx(function(&$db)use($z){ array_unshift($db['zayavki'],$z); return ['ok'=>1]; });
}
public function reserve(string $nomer, int $rid): array {
return $this->tx(function(&$db)use($nomer,$rid){
$z=null; $r=null;
foreach($db['zayavki'] as &$x) if($x['nomer']===$nomer) $z=&$x;
foreach($db['reysy'] as &$x) if((int)$x['id']===$rid) $r=&$x;
unset($x);
if (!$z || $z['status']!=='НА РАССМОТРЕНИИ') return ['error'=>'Заявка уже обработана.'];
if (!$r || $r['napr']!==$z['napr']) return ['error'=>'Рейс не подходит по направлению.'];
if (strtotime((string)$r['data'])<=time()) return ['error'=>'Рейс уже ушёл.'];
if ((int)$z['g']>(int)$r['lim_g']-(int)$r['g'] || (int)$z['v']>(int)$r['lim_v']-(int)$r['v'])
return ['error'=>'На рейсе не хватило места — его заняли. Выберите другой рейс.'];
$r['g']=(int)$r['g']+(int)$z['g']; $r['v']=(int)$r['v']+(int)$z['v'];
$z['status']='ПОДТВЕРЖДЕНА'; $z['reys_id']=$r['id'];
return ['ok'=>1];
});
}
public function cancel(string $nomer): array {
return $this->tx(function(&$db)use($nomer){
$z=null; foreach($db['zayavki'] as &$x) if($x['nomer']===$nomer) $z=&$x; unset($x);
if (!$z || $z['status']!=='ПОДТВЕРЖДЕНА') return ['ok'=>1,'note'=>'Отменять нечего.'];
foreach($db['reysy'] as &$r) if((int)$r['id']===(int)$z['reys_id']) {
$r['g']=max(0,(int)$r['g']-(int)$z['g']); $r['v']=max(0,(int)$r['v']-(int)$z['v']);
}
unset($r);
$z['status']='ОТМЕНЕНА'; $z['reys_id']=null;
return ['ok'=>1];
});
}
public function reject(string $nomer): array {
return $this->tx(function(&$db)use($nomer){
foreach($db['zayavki'] as &$z) if($z['nomer']===$nomer && $z['status']==='НА РАССМОТРЕНИИ') $z['status']='ОТКЛОНЕНА';
unset($z); return ['ok'=>1];
});
}
public function deleteZ(string $nomer): array {
return $this->tx(function(&$db)use($nomer){
$z=null; foreach($db['zayavki'] as $x) if($x['nomer']===$nomer) $z=$x;
if (!$z) return ['error'=>'Заявка не найдена.'];
if (!in_array($z['status'],['ОТКЛОНЕНА','ОТМЕНЕНА'],true)) return ['error'=>'Удалять можно только отклонённые или отменённые заявки.'];
$db['zayavki']=array_values(array_filter($db['zayavki'],fn($x)=>$x['nomer']!==$nomer));
return ['ok'=>1];
});
}
public function addR(string $napr, string $data, string $tip, int $lg, int $lv): array {
return $this->tx(function(&$db)use($napr,$data,$tip,$lg,$lv){
$id=0; foreach($db['reysy'] as $r) $id=max($id,(int)$r['id']); $id++;
$db['reysy'][]=['id'=>$id,'napr'=>$napr,'data'=>$data,'tip'=>$tip,'g'=>0,'v'=>0,'lim_g'=>$lg,'lim_v'=>$lv];
return ['ok'=>1,'id'=>$id];
});
}
public function deleteR(int $id): array {
return $this->tx(function(&$db)use($id){
foreach($db['zayavki'] as $z) if((int)($z['reys_id']??0)===$id && $z['status']==='ПОДТВЕРЖДЕНА')
return ['error'=>'Нельзя удалить рейс с подтверждёнными заявками.'];
$db['reysy']=array_values(array_filter($db['reysy'],fn($r)=>(int)$r['id']!==$id));
return ['ok'=>1];
});
}
public function setOcc(int $id, int $g, int $v): array {
return $this->tx(function(&$db)use($id,$g,$v){
foreach($db['reysy'] as &$r) if((int)$r['id']===$id) {
$r['g']=max(0,min($g,(int)$r['lim_g'])); $r['v']=max(0,min($v,(int)$r['lim_v']));
return ['ok'=>1];
}
unset($r); return ['error'=>'Рейс не найден.'];
});
}
public function reset(): void {
$this->tx(function(&$db){ $db['reysy']=seedReysy(); $db['zayavki']=[]; $db['seq']=14; return ['ok'=>1]; });
}
public function probe(): array {
$t0=microtime(true); $tok='probe-'.rndTok();
$this->addSession($tok,'__probe__','probe');
$ok=$this->findSession($tok)!==null;
$this->delSession($tok);
return ['ok'=>$ok?1:0,'ms'=>round((microtime(true)-$t0)*1000,1),'path'=>$this->dataPath()];
}
public function forceCleanup(array $nomera, int $rid): void {
$this->tx(function(&$db)use($nomera,$rid){
$db['zayavki']=array_values(array_filter($db['zayavki'],fn($z)=>!in_array($z['nomer'],$nomera,true)));
$db['reysy']=array_values(array_filter($db['reysy'],fn($r)=>(int)$r['id']!==$rid));
return ['ok'=>1];
});
}
}
/* ------------------------------------------------------------------ */
/* Авторизация                                                         */
/* ------------------------------------------------------------------ */
function auth(Store $s, array $body, string $role=''): ?array {
$tok=(string)($body['token'] ?? '');
$sess=$s->findSession($tok);
if (!$sess) return null;
if ($role!=='' && $sess['role']!==$role) return null;
return $sess;
}
function needDisp(Store $s, array $body): void {
if (!auth($s,$body,'disp')) out(['error'=>'Требуется вход диспетчера.']);
}
/* ------------------------------------------------------------------ */
/* Обработчики команд                                                  */
/* ------------------------------------------------------------------ */
function handle(string $a, array $b, Store $s): array {
switch ($a) {
case 'state': {
$sess=auth($s,$b);
$zs=[];
if ($sess && $sess['role']==='disp') $zs=$s->zayavkiAll();
elseif ($sess && $sess['role']==='client') $zs=$s->zayavkiFor($sess['email']);
// гость видит только расписание рейсов; свои заявки — по номеру через stat
return ['engine'=>$s->engine(),'reysy'=>$s->reysy(),'zayavki'=>$zs];
}
case 'info': {
if (!empty($b['force'])) { @unlink(DATA_DIR.DIRECTORY_SEPARATOR.'mysql.off'); }
return ['engine'=>$s->engine(),'php'=>PHP_VERSION,'sapi'=>php_sapi_name(),
'host'=>$s instanceof MySQLStore ? DB_HOST.':'.DB_PORT : 'файловая БД',
'version'=>$s instanceof MySQLStore ? 'MySQL 8 / InnoDB' : 'JSON + flock',
'path'=>$s->dataPath(),'tariff_kg'=>TARIFF_KG,'tariff_m3'=>TARIFF_M3];
}
case 'register': {
$em=mb_strtolower(trim((string)($b['email']??'')));
$nm=trim((string)($b['name']??''));
$ps=(string)($b['pass']??'');
if (!filter_var($em,FILTER_VALIDATE_EMAIL)) return ['error'=>'Некорректный e-mail.'];
if (mb_strlen($nm)<2)   return ['error'=>'Укажите имя (от 2 символов).'];
if (mb_strlen($ps)<6)   return ['error'=>'Пароль от 6 символов.'];
$r=$s->addUser($em,$nm,password_hash($ps,PASSWORD_DEFAULT));
if (isset($r['error'])) return $r;
$tok=rndTok(); $s->addSession($tok,$em,'client');
return ['ok'=>1,'token'=>$tok,'user'=>['email'=>$em,'name'=>$nm,'role'=>'client']];
}
case 'login': {
$em=mb_strtolower(trim((string)($b['email']??'')));
$u=$s->findUser($em);
if (!$u || !password_verify((string)($b['pass']??''),$u['pass_hash'])) return ['error'=>'Неверный e-mail или пароль.'];
$tok=rndTok(); $s->addSession($tok,$em,'client');
return ['ok'=>1,'token'=>$tok,'user'=>['email'=>$em,'name'=>$u['name'],'role'=>'client']];
}
case 'disp_login': {
if (trim((string)($b['login']??''))!==DISP_LOGIN || (string)($b['pass']??'')!==DISP_PASS)
return ['error'=>'Неверный логин или пароль.'];
$tok=rndTok(); $s->addSession($tok,'__disp__','disp');
return ['ok'=>1,'token'=>$tok];
}
case 'logout': { $s->delSession((string)($b['token']??'')); return ['ok'=>1]; }
case 'me': {
$sess=auth($s,$b);
if (!$sess) return ['error'=>'Сессия не найдена.'];
if ($sess['role']==='disp') return ['ok'=>1,'user'=>['email'=>'__disp__','name'=>'Диспетчер','role'=>'disp']];
$u=$s->findUser($sess['email']);
if (!$u) return ['error'=>'Пользователь не найден.'];
return ['ok'=>1,'user'=>['email'=>$u['email'],'name'=>$u['name'],'role'=>'client']];
}
case 'create_zayavka': {
$sess=auth($s,$b,'client');                       // необязателен: гость тоже может оформить
$napr=(string)($b['napr']??'');
$kont=trim((string)($b['kont']??''));
$imya=trim((string)($b['imya']??'')) ?: 'не указано';
$items=is_array($b['items']??null) ? $b['items'] : [];
$calc=validateItems($items,$napr,$kont);
if (isset($calc['error'])) return $calc;
do { $nomer='ЗА-'.random_int(100000,999999); } while ($s->findZ($nomer));
$s->createZ(['nomer'=>$nomer,'reys_id'=>null,'napr'=>$napr,'imya'=>mb_substr($imya,0,120),
'kont'=>mb_substr($kont,0,120),'email'=>$sess?$sess['email']:null,
'g'=>$calc['g'],'v'=>$calc['v'],'tovary'=>$calc['tovary'],'dostavka'=>$calc['dostavka'],
'itogo'=>$calc['itogo'],'sost'=>$calc['sost'],'status'=>'НА РАССМОТРЕНИИ','created_at'=>nowSql()]);
$pred=predReys($s->reysy(),$napr,$calc['g'],$calc['v']);
return ['ok'=>1,'nomer'=>$nomer,'tovary'=>$calc['tovary'],'dostavka'=>$calc['dostavka'],
'itogo'=>$calc['itogo'],'pred_data'=>$pred?$pred['data']:null];
}
case 'stat': {
$z=$s->findZ(trim((string)($b['nomer']??'')));
if (!$z) return ['error'=>'Заявка не найдена. Проверьте номер.'];
$r=$z['reys_id'] ? $s->findR((int)$z['reys_id']) : null;
return ['ok'=>1,'zayavka'=>$z,'reys'=>$r];
}
case 'naznachit': {
needDisp($s,$b);
return $s->reserve((string)($b['nomer']??''),(int)($b['reys_id']??0));
}
case 'otklonit': { needDisp($s,$b); return $s->reject((string)($b['nomer']??'')); }
case 'otmena': { needDisp($s,$b); return $s->cancel((string)($b['nomer']??'')); }
case 'udalit_zayavku': {
$nomer=(string)($b['nomer']??'');
$z=$s->findZ($nomer);
if (!$z) return ['error'=>'Заявка не найдена.'];
$sess=auth($s,$b);
$isDisp=$sess && $sess['role']==='disp';
$isOwner=$sess && $sess['role']==='client' && ($z['email']??null)===$sess['email'];
$isGuestTrack=!$sess && in_array($z['status'],['ОТКЛОНЕНА','ОТМЕНЕНА'],true); // гость убирает свои закрытые записи по номеру
if (!$isDisp && !$isOwner && !$isGuestTrack) return ['error'=>'Нет прав на удаление этой заявки.'];
return $s->deleteZ($nomer);
}
case 'sozdat_reys': {
needDisp($s,$b);
$napr=(string)($b['napr']??''); $data=(string)($b['data']??'');
$tip=(string)($b['tip']??'зимник'); $lg=(int)($b['lim_g']??0); $lv=(int)($b['lim_v']??0);
if (!in_array($napr,DIRS,true)) return ['error'=>'Неизвестное направление.'];
$ts=strtotime($data);
if ($ts===false || $ts<=time()) return ['error'=>'Нужна будущая дата отправления.'];
if (!in_array($tip,['зимник','навигация'],true)) return ['error'=>'Тип рейса: зимник или навигация.'];
if ($lg<=0 || $lv<=0) return ['error'=>'Лимиты веса и объёма должны быть положительными.'];
return $s->addR($napr,date('Y-m-d H:i:s',$ts),$tip,$lg,$lv);
}
case 'udalit_reys': { needDisp($s,$b); return $s->deleteR((int)($b['id']??0)); }
case 'ust_zanyato': {
needDisp($s,$b);
$g=(int)($b['g']??-1); $v=(int)($b['v']??-1);
if ($g<0 || $v<0) return ['error'=>'Занятость не может быть отрицательной.'];
return $s->setOcc((int)($b['id']??0),$g,$v);
}
case 'sbros': { needDisp($s,$b); $s->reset(); return ['ok'=>1]; }
case 'diag': {
$p=$s->probe();
return ['ok'=>$p['ok'],'engine'=>$s->engine(),'ms'=>$p['ms'],'path'=>$p['path'],
'writable'=>is_writable(DATA_DIR) || $s instanceof MySQLStore];
}
case 'selftest': return selftest($s);
default: return ['error'=>'Неизвестная команда: '.$a];
}
}
/* ------------------------------------------------------------------ */
/* Приёмочная проверка (автотесты на сервере, данные-песочница)        */
/* ------------------------------------------------------------------ */
function selftest(Store $s): array {
$t=[]; $nomera=[]; $rid=0;
$add=function(string $name,bool $ok,string $detail='')use(&$t){ $t[]=['name'=>$name,'ok'=>$ok?1:0,'detail'=>$detail]; };
try {
$add('Связь с базой ('.$s->engine().')', true, $s->dataPath());
$p=$s->probe();
$add('Запись → чтение → удаление на диске', (bool)$p['ok'], $p['ms'].' мс');
$add('Тариф по весу: 40 кг × 100 ₽ = 4 000 ₽', (int)round(40*TARIFF_KG)===4000);
$add('Тариф по объёму: 0,20 м³ × 25 000 ₽ = 5 000 ₽', (int)round(0.2*TARIFF_M3)===5000);
$add('Доставка = максимум из двух: 5 000 ₽', (int)max(40*TARIFF_KG,0.2*TARIFF_M3)===5000);
$mk=function(array $over) { return array_merge(['n'=>'Тест','qty'=>1,'g'=>1000,'v'=>1000,'p'=>0,'cls'=>'бытовое','chem'=>false,'reg'=>'обычный'],$over); };
$r=validateItems([$mk(['reg'=>'охлаждённый']),$mk(['reg'=>'заморозка'])],'Верхоянск','test@mail.ru');
$add('Саннормы: охлаждённый + заморозка запрещены', isset($r['error']));
$r=validateItems([$mk(['cls'=>'продукты']),$mk(['chem'=>true])],'Верхоянск','test@mail.ru');
$add('Саннормы: продукты + бытовая химия запрещены', isset($r['error']));
$r=validateItems([$mk(['cls'=>'топливо/уголь','reg'=>'охлаждённый'])],'Верхоянск','test@mail.ru');
$add('Саннормы: топливо в охлаждении запрещено', isset($r['error']));
$r=validateItems([],'Верхоянск','test@mail.ru');
$add('Валидация: пустая заявка отклоняется', isset($r['error']));
$r=validateItems([$mk([])],'Верхоянск','123');
$add('Валидация: короткий контакт отклоняется', isset($r['error']));
// Песочница: рейс на 100 кг / 0,30 м³ через год (не мешает реальным заявкам)
$rr=$s->addR('Верхоянск',date('Y-m-d H:i:s',time()+365*86400),'зимник',100000,300000);
$rid=(int)$rr['id'];
$items=[['n'=>'Тест-груз','qty'=>1,'g'=>40000,'v'=>200000,'p'=>0,'cls'=>'бытовое','chem'=>false,'reg'=>'обычный']];
$calc=validateItems($items,'Верхоянск','test@mail.ru');
$add('Расчёт состава: 40 кг / 0,20 м³, доставка 5 000 ₽', $calc['g']===40000 && $calc['v']===200000 && $calc['dostavka']===5000);
foreach (['A','B'] as $k) {
$nomer='ТЕСТ-'.random_int(100000,999999).$k; $nomera[]=$nomer;
$s->createZ(['nomer'=>$nomer,'reys_id'=>null,'napr'=>'Верхоянск','imya'=>'Автотест','kont'=>'test@mail.ru',
'email'=>null,'g'=>$calc['g'],'v'=>$calc['v'],'tovary'=>0,'dostavka'=>$calc['dostavka'],
'itogo'=>$calc['itogo'],'sost'=>$calc['sost'],'status'=>'НА РАССМОТРЕНИИ','created_at'=>nowSql()]);
}
$r1=$s->reserve($nomera[0],$rid);
$add('Резерв: первая заявка заняла место (60 кг / 0,10 м³ свободно)', isset($r1['ok']));
$r2=$s->reserve($nomera[1],$rid);
$add('Гонка за последнее место: вторая отклонена', isset($r2['error']), $r2['error']??'');
$s->cancel($nomera[0]);
$r=$s->findR($rid);
$add('Отмена возвращает место (100 кг / 0,30 м³)', (int)$r['g']===0 && (int)$r['v']===0);
$s->cancel($nomera[0]);
$r=$s->findR($rid);
$add('Повторная отмена идемпотентна', (int)$r['g']===0 && (int)$r['v']===0);
// новая заявка C занимает место → рейс с подтверждённой заявкой удалить нельзя
$nomerC='ТЕСТ-'.random_int(100000,999999).'C'; $nomera[]=$nomerC;
$s->createZ(['nomer'=>$nomerC,'reys_id'=>null,'napr'=>'Верхоянск','imya'=>'Автотест','kont'=>'test@mail.ru',
'email'=>null,'g'=>$calc['g'],'v'=>$calc['v'],'tovary'=>0,'dostavka'=>$calc['dostavka'],
'itogo'=>$calc['itogo'],'sost'=>$calc['sost'],'status'=>'НА РАССМОТРЕНИИ','created_at'=>nowSql()]);
$rc=$s->reserve($nomerC,$rid);
$rd=$s->deleteR($rid);
$add('Рейс с подтверждёнными заявками удалить нельзя', isset($rc['ok']) && isset($rd['error']), $rd['error']??json_encode($rd,JSON_UNESCAPED_UNICODE));
$add('Персистентность: данные на диске этого ПК', is_writable(DATA_DIR) || $s instanceof MySQLStore, $s->dataPath());
} catch (Throwable $e) {
$add('Непредвиденная ошибка автотеста', false, $e->getMessage());
} finally {
if ($rid) $s->forceCleanup($nomera,$rid);
}
$ok=count(array_filter($t,fn($x)=>$x['ok']))===count($t);
return ['ok'=>$ok?1:0,'engine'=>$s->engine(),'tests'=>$t,'path'=>$s->dataPath()];
}
/* ------------------------------------------------------------------ */
/* Входная точка                                                       */
/* ------------------------------------------------------------------ */
$action=(string)($_GET['a'] ?? '');
$body=json_decode(file_get_contents('php://input')?:'[]',true);
if (!is_array($body)) $body=[];
if ($action==='' && isset($body['a'])) $action=(string)$body['a'];
try {
$pdo=mysql();
$store=$pdo ? new MySQLStore($pdo) : new FileStore();
$res=handle($action,$body,$store);
} catch (Throwable $e) {
$res=['error'=>'Серверная ошибка: '.$e->getMessage()];
}
out($res);