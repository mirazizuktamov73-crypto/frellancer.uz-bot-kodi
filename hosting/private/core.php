<?php
declare(strict_types=1);

const KINDS = ['web','telegram','python','javascript','api','database','android'];
const MANUAL = ['proposal','contract','payment','delivery'];
const RATES = ['gpt-4o-mini'=>[0.15,0.60], 'gpt-5.4'=>[2.50,15], 'gpt-5.4-mini'=>[0.75,4.50], 'gpt-5.3-codex'=>[1.75,14],
    'claude-opus-5-5'=>[4,20], 'claude-sonnet-5-5'=>[2,10], 'claude-haiku-5-5'=>[0.10,0.50]];
const ZIP_MAX = 38 * 1024 * 1024;

class Fault extends RuntimeException {
    public function __construct(string $message, public int $status=409) { parent::__construct($message); }
}

function enc(mixed $x): string {
    return json_encode($x, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
function dec(string $x): mixed { return json_decode($x, true, 40, JSON_THROW_ON_ERROR); }
function config(): array {
    $path = __DIR__.'/config.php';
    return is_file($path) ? require $path : [];
}
function today(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Tashkent')))->format('Y-m-d');
}
function db(): PDO {
    static $pdo;
    if ($pdo) return $pdo;
    if (!extension_loaded('pdo_sqlite')) throw new Fault('pdo_sqlite extension kerak.', 503);
    $path = __DIR__.'/data';
    umask(0077);
    if (!is_dir($path) && !mkdir($path, 0700) && !is_dir($path)) throw new Fault('Data katalogi yozilmaydi.', 503);
    $pdo = new PDO('sqlite:'.$path.'/nuqta.sqlite3', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA busy_timeout=7000; PRAGMA foreign_keys=ON;');
    $version=(int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($version===0) {
        $pdo->exec(file_get_contents(__DIR__.'/schema.sql'));
        $version=2;
    } elseif ($version===1) {
        $pdo->exec(file_get_contents(__DIR__.'/migration-1-to-2.sql'));
        $version=2;
    }
    if($version>=2) {
        $users=config()['telegram_users']??[];
        foreach($users as $user) if(is_int($user)&&$user>0) {
            $q=$pdo->prepare('INSERT OR IGNORE INTO telegram_users(id) VALUES(?)'); $q->execute([$user]);
        }
        if($users) {
            $owner=(int)reset($users);
            if($owner>0) { $q=$pdo->prepare('UPDATE projects SET owner_id=? WHERE owner_id IS NULL'); $q->execute([$owner]); }
        }
        $migrated=$pdo->query("SELECT 1 FROM settings WHERE key='tenant_source_ids_v2'")->fetchColumn();
        if(!$migrated) {
            $pdo->exec("UPDATE projects SET source_id='freelancer:'||owner_id||':'||replace(source_id,'freelancer.com:','') WHERE owner_id IS NOT NULL AND source_id LIKE 'freelancer.com:%'");
            $pdo->exec("UPDATE projects SET source_id='contra:'||owner_id||':'||substr(source_id,8) WHERE owner_id IS NOT NULL AND source_id LIKE 'contra:%'");
            $pdo->exec("INSERT OR IGNORE INTO settings(key,value) VALUES('tenant_source_ids_v2','1')");
        }
    }
    return $pdo;
}
function run(string $sql, array $args=[]): PDOStatement {
    $q=db()->prepare($sql);
    foreach (array_values($args) as $i=>$arg) $q->bindValue($i + 1, $arg, is_int($arg) ? PDO::PARAM_INT : ($arg===null ? PDO::PARAM_NULL : PDO::PARAM_STR));
    $q->execute();
    return $q;
}
function one(string $sql, array $args=[]): ?array { return run($sql,$args)->fetch() ?: null; }
function rows(string $q, array $args=[]): array { return run($q,$args)->fetchAll(); }
function tx(callable $work): mixed {
    db()->exec('BEGIN IMMEDIATE');
    try { $result=$work(); db()->exec('COMMIT'); return $result; }
    catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
}
function setting(string $key): ?string { return one('SELECT value FROM settings WHERE key=?',[$key])['value'] ?? null; }
function settingput(string $key,string $val): void { run('INSERT INTO settings VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',[$key,$val]); }
function audit(string $actor,string $event,?int $pid=null,string $detail=''): void {
    run('INSERT INTO audit(actor,event,project,detail) VALUES(?,?,?,?)',[$actor,$event,$pid,$detail]);
}
function need(bool $condition, string $msg, int $status=409): void { if (!$condition) throw new Fault($msg,$status); }
function project(int $id): array { return one('SELECT * FROM projects WHERE id=?',[$id]) ?? throw new Fault('Loyiha topilmadi.',404); }
function telegramAdmin(array $cfg,int $user): bool {
    foreach($cfg['telegram_users']??[] as $admin) if(is_numeric($admin)&&(int)$admin===$user) return true;
    return false;
}
function registerTelegramUser(int $user): void {
    need($user>0,'Telegram hisob yaroqsiz.',400);
    run('INSERT INTO telegram_users(id) VALUES(?) ON CONFLICT(id) DO UPDATE SET active=1',[$user]);
}
function requireProjectOwner(int $id,?int $user,array $cfg=[]): array {
    $p=project($id);
    if($user!==null&&!telegramAdmin($cfg,$user)) need((int)($p['owner_id']??0)===$user,'Bu loyiha boshqa foydalanuvchiga tegishli.',404);
    return $p;
}
function connectionSeal(array $cfg,array $data): string {
    $seed=(string)($cfg['telegram_webhook_secret']??'');
    need(strlen($seed)>=32,'Maxfiy ulanish kaliti sozlanmagan.',503);
    need(function_exists('openssl_encrypt'),'OpenSSL kengaytmasi kerak.',503);
    $key=hash_hmac('sha256','NUQTA user connections v1',$seed,true); $nonce=random_bytes(12); $tag='';
    $cipher=openssl_encrypt(enc($data),'aes-256-gcm',$key,OPENSSL_RAW_DATA,$nonce,$tag,'nuqta-v1',16);
    need(is_string($cipher)&&strlen($tag)===16,'Ulanish ma’lumoti himoyalanmadi.',503);
    return base64_encode($nonce.$tag.$cipher);
}
function connectionOpen(array $cfg,string $sealed): array {
    $raw=base64_decode($sealed,true); need(is_string($raw)&&strlen($raw)>=29,'Ulangan akkaunt yozuvi yaroqsiz.',500);
    $seed=(string)($cfg['telegram_webhook_secret']??''); need(strlen($seed)>=32,'Maxfiy ulanish kaliti sozlanmagan.',503);
    $key=hash_hmac('sha256','NUQTA user connections v1',$seed,true);
    $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'nuqta-v1');
    need(is_string($plain),'Ulangan akkauntni ochib bo‘lmadi. Qayta ulang.',500);
    $data=dec($plain); need(is_array($data),'Ulangan akkaunt yozuvi noto‘g‘ri.',500); return $data;
}
function userConnection(int $user,string $service,array $cfg): ?array {
    $row=one('SELECT secret FROM user_connections WHERE telegram_id=? AND service=?',[$user,$service]);
    return $row?connectionOpen($cfg,$row['secret']):null;
}
function saveUserConnection(int $user,string $service,array $data,array $cfg): void {
    need(in_array($service,['freelancer','contra'],true),'Ulanish turi noto‘g‘ri.',400);
    $sealed=connectionSeal($cfg,$data);
    run('INSERT INTO user_connections(telegram_id,service,secret) VALUES(?,?,?) ON CONFLICT(telegram_id,service) DO UPDATE SET secret=excluded.secret,updated=CURRENT_TIMESTAMP',[$user,$service,$sealed]);
}
function connectedUsers(string $service,array $cfg): array {
    $out=[]; foreach(rows('SELECT telegram_id FROM user_connections WHERE service=? ORDER BY telegram_id',[$service]) as $r) $out[]=(int)$r['telegram_id'];
    if($service==='freelancer'&&!empty($cfg['freelancer_oauth_token'])&&!empty($cfg['telegram_users'][0])) { $id=(int)$cfg['telegram_users'][0]; if(!in_array($id,$out,true)) $out[]=$id; }
    if($service==='contra'&&!empty($cfg['contra_oauth_access_token'])&&!empty($cfg['telegram_users'][0])) { $id=(int)$cfg['telegram_users'][0]; if(!in_array($id,$out,true)) $out[]=$id; }
    return $out;
}
function ensureProjectOwner(int $id,int $user): void { run('UPDATE projects SET owner_id=? WHERE id=? AND owner_id IS NULL',[$user,$id]); }
function enabled(): void { need(setting('paused')!=='1','Navbat to‘xtatilgan.'); }
function addJob(string $title,string $description,string $kind,string $actor,?int $owner=null): int {
    $title=trim($title); $description=trim($description);
    need($title!=='' && strlen($title)<=600 && $description!=='' && strlen($description)<=18000 && in_array($kind,KINDS,true),'Loyiha tafsilotlari yaroqsiz.');
    return tx(function() use($title,$description,$kind,$actor,$owner) {
        run('INSERT INTO projects(title,description,kind,owner_id) VALUES(?,?,?,?)',[$title,$description,$kind,$owner]);
        $id=(int)db()->lastInsertId(); audit($actor,'job_added',$id); notice("Yangi loyiha #$id · $title",null,null,$owner); return $id;
    });
}
function notice(string $message,?string $archive=null,?string $digest=null,?int $recipient=null): void {
    run('INSERT INTO notices(message,archive,digest,recipient) VALUES(?,?,?,?)',[$message,$archive,$digest,$recipient]);
}
function busy(int $id): bool {
    return one("SELECT id FROM tasks WHERE project=? AND status IN ('queued','running','dispatching','waiting')",[$id])!==null;
}
function queue(int $id,string $action,string $actor,array $payload=[]): int {
    need(!busy($id),'Loyihada faol vazifa bor.');
    run('INSERT INTO tasks(project,action,actor,payload) VALUES(?,?,?,?)',[$id,$action,$actor,enc($payload)]);
    $tid=(int)db()->lastInsertId(); audit($actor,$action.'_queued',$id,(string)$tid); return $tid;
}
function queueProject(int $id,string $action,string $actor,?int $owner=null,array $cfg=[]): int {
    return tx(function() use($id,$action,$actor,$owner,$cfg) {
        enabled(); $p=requireProjectOwner($id,$owner,$cfg);
        $states=['analyze'=>['new','analyzed'],'build'=>['approved','built']];
        need(in_array($p['state'],$states[$action]??[],true),'Loyiha holati bu amalga mos emas.');
        need(one("SELECT id FROM approvals WHERE project=? AND status='pending'",[$id])===null,'Avval kutayotgan tasdiqni hal qiling.');
        $payload=[];
        if($action==='build'&&$p['state']==='approved') {
            $last=one("SELECT status,detail,payload FROM tasks WHERE project=? AND action='build' ORDER BY id DESC LIMIT 1",[$id]);
            if(($last['status']??null)==='failed'&&preg_match('/HTTPS ulanishida xato|^Gemini:.*HTTP 5[0-9]{2}|^Claude HTTP (?:429|5[0-9]{2})/u',$last['detail'])) {
                $previous=dec($last['payload']);
                if(isset($previous['previous'],$previous['log'],$previous['attempt'])) $payload=$previous;
            }
        }
        return queue($id,$action,$actor,$payload);
    });
}
function askApproval(int $id,array $b,string $actor,array $cfg,?int $owner=null): int {
    return tx(function() use($id,$b,$actor,$cfg,$owner) {
        enabled(); $p=requireProjectOwner($id,$owner,$cfg); $action=(string)($b['action']??'');
        $text=trim((string)($b['note']??'')); $lang=$b['language']??'uz';
        need(!busy($id),'Loyihada faol vazifa bor.');
        need(one("SELECT id FROM approvals WHERE project=? AND action=? AND status='pending'",[$id,$action])===null,'Tasdiq allaqachon kutilmoqda.');
        $payload=[];
        if ($action==='proposal') {
            need($p['state']==='analyzed' && in_array($lang,['uz','ru','en'],true),'Tahlil va til kerak.');
            $a=dec($p['analysis']); $payload=['proposal'=>$a['proposal'][$lang],'language'=>$lang,'estimate'=>$a['estimate']];
        } elseif (in_array($action,['contract','payment'],true)) {
            need(in_array($p['state'],['approved','built','delivered'],true),'Avval taklifni tasdiqlang.');
        } elseif (in_array($action,['github','deploy','delivery'],true)) {
            need($p['state']==='built' && $p['digest']!==null,'Sinovdan o‘tgan joriy ZIP kerak.');
            $payload=['archive'=>$p['archive'],'digest'=>$p['digest']];
            if ($action==='github') {
                $branch=$b['branch']??'main'; need(is_string($branch) && (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,49}$/D',$branch),'Branch nomi yaroqsiz.');
                $payload['branch']=$branch;
            } elseif ($action==='deploy') {
                need(!empty($p['commit_sha']) && !empty($cfg['deploy_repo']) && !empty($cfg['deploy_workflow']) && !empty($cfg['deploy_ref']),'GitHub commit va ishonchli deploy workflow kerak.');
                $payload+=['repo'=>$p['repo'],'commit'=>$p['commit_sha'],'target'=>[$cfg['deploy_repo'],$cfg['deploy_workflow'],$cfg['deploy_ref']]];
            }
        } else throw new Fault('Tasdiq amali yaroqsiz.');
        if (in_array($action,['contract','payment','delivery'],true)) {
            need($text!=='' && strlen($text)<=900,'Tafsilot yoki qabul qiluvchini kiriting.'); $payload['note']=$text;
        }
        run('INSERT INTO approvals(project,action,payload,actor) VALUES(?,?,?,?)',[$id,$action,enc($payload),$actor]);
        $aid=(int)db()->lastInsertId(); audit($actor,$action.'_requested',$id,(string)$aid); notice("Tasdiq #$aid · #$id $action",null,null,$p['owner_id']===null?null:(int)$p['owner_id']);
        return $aid;
    });
}
function decide(int $id,string $decision,string $actor,?int $owner=null,array $cfg=[]): string {
    return tx(function() use($id,$decision,$actor,$owner,$cfg) {
        enabled(); $a=one('SELECT a.* FROM approvals a JOIN projects p ON p.id=a.project WHERE a.id=?'.($owner!==null&&!telegramAdmin($cfg,$owner)?' AND p.owner_id=?':''),$owner!==null&&!telegramAdmin($cfg,$owner)?[$id,$owner]:[$id]); need($a!==null,'Tasdiq topilmadi.',404);
        $pid=(int)$a['project']; $action=$a['action']; $payload=dec($a['payload']); $p=requireProjectOwner($pid,$owner,$cfg); $task=null;
        if ($decision==='approve' && $a['status']==='pending') {
            need(!busy($pid),'Loyihada faol vazifa bor.');
            if (isset($payload['digest'])) need($p['digest']===$payload['digest'],'ZIP versiyasi o‘zgargan.');
            if ($action==='proposal') {
                need($p['state']==='analyzed','Taklif holati o‘zgargan.'); run("UPDATE projects SET state='approved' WHERE id=?",[$pid]);
            } elseif (in_array($action,['github','deploy'],true)) $task=queue($pid,$action,$actor,$payload);
            $status='approved';
        } elseif ($decision==='reject' && $a['status']==='pending') $status='rejected';
        elseif ($decision==='complete' && $a['status']==='approved' && in_array($action,MANUAL,true)) {
            if ($action==='delivery') {
                need(!busy($pid) && $p['state']==='built' && $p['digest']===$payload['digest'],'Yetkazish uchun joriy ZIP kerak.');
                run("UPDATE projects SET state='delivered' WHERE id=?",[$pid]);
            }
            $status='completed';
        } else throw new Fault('Bu tasdiq uchun amal bajarilmaydi.');
        run('UPDATE approvals SET status=?,task=COALESCE(?,task) WHERE id=?',[$status,$task,$id]);
        audit($actor,$action.'_'.$status,$pid,(string)$id); return $status;
    });
}
function control(bool $paused,string $actor): void {
    tx(function() use($paused,$actor) {
        settingput('paused',$paused?'1':'0');
        if ($paused) {
            run("UPDATE tasks SET status='cancelled',detail='Emergency stop' WHERE status='queued'");
            run("UPDATE tasks SET status='interrupted',detail='Emergency stop. Check external actions.' WHERE status IN ('running','dispatching','waiting')");
            run("UPDATE approvals SET status=(SELECT status FROM tasks WHERE id=approvals.task) WHERE task IN (SELECT id FROM tasks WHERE status IN ('cancelled','interrupted'))");
            run("DELETE FROM runner_jobs WHERE task IN (SELECT id FROM tasks WHERE status='interrupted')");
        }
        audit($actor,$paused?'paused':'resumed');
    });
}
function money(array $b,string $actor): void {
    $kind=$b['direction']??''; $amount=$b['amount']??0; $Note=trim((string)($b['note']??''));
    need(in_array($kind,['income','expense'],true)&&is_int($amount)&&$amount>0&&$amount<=1000000000000&&$Note!==''&&strlen($Note)<=900,'Moliya yozuvi yaroqsiz.');
    tx(function() use($kind,$amount,$Note,$actor) {
        run('INSERT INTO ledger(direction,amount,note) VALUES(?,?,?)',[$kind,$amount,$Note]); audit($actor,'ledger_'.$kind,null,(string)$amount);
    });
}
function artifact(string $name,string $digest): string {
    need((bool)preg_match('/^project-[0-9]+-[0-9]+\.zip$/D',$name),'Tayyor ZIP mavjud emas.');
    $f=__DIR__.'/data/'.$name;
    need(is_file($f) && !is_link($f) && hash_equals($digest,hash_file('sha256',$f)),'ZIP yoki SHA-256 yaroqsiz.');
    return $f;
}
function finish(array $t,string $status,string $detail,?string $archive=null,?string $digest=null): void {
    $id=(int)$t['id']; $pid=(int)$t['project'];
    run('UPDATE tasks SET status=?,detail=? WHERE id=?',[$status,$detail,$id]);
    run('UPDATE approvals SET status=? WHERE task=?',[$status==='done'?'completed':$status,$id]);
    audit('worker',$t['action'].'_'.$status,$pid,$detail);
    $p=project($pid);
    notice("#$pid · ".$t['action']." · $status\n".$detail,$archive,$digest,$p['owner_id']===null?null:(int)$p['owner_id']);
}
function checkTask(int $id,string $status): array {
    enabled(); $t=one('SELECT * FROM tasks WHERE id=? AND status=?',[$id,$status]); need($t!==null,'Vazifa ushbu holatda emas.',409); return $t;
}

