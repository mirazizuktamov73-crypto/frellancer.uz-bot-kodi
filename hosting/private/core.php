<?php
declare(strict_types=1);

const KINDS = ['web','telegram','python','javascript','api','database','android'];
const MANUAL = ['proposal','contract','payment','delivery'];
const RATES = ['gpt-4o-mini'=>[0.15,0.60], 'gpt-5.4'=>[2.50,15], 'gpt-5.4-mini'=>[0.75,4.50], 'gpt-5.3-codex'=>[1.75,14]];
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
    if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < 1) {
        $pdo->exec(file_get_contents(__DIR__.'/schema.sql'));
    }
    if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < 2) {
        // v2: public job-alert subscribers of the shared bot. Additive only;
        // existing tables and rows are untouched.
        $pdo->exec("CREATE TABLE IF NOT EXISTS subscribers (chat INTEGER PRIMARY KEY, last INTEGER NOT NULL DEFAULT 0,
            created TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE IF NOT EXISTS public_notices (id INTEGER PRIMARY KEY, message TEXT NOT NULL,
            created TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
            PRAGMA user_version=2;");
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
function enabled(): void { need(setting('paused')!=='1','Navbat to‘xtatilgan.'); }
function addJob(string $title,string $description,string $kind,string $actor): int {
    $title=trim($title); $description=trim($description);
    need($title!=='' && strlen($title)<=600 && $description!=='' && strlen($description)<=18000 && in_array($kind,KINDS,true),'Loyiha tafsilotlari yaroqsiz.');
    return tx(function() use($title,$description,$kind,$actor) {
        run('INSERT INTO projects(title,description,kind) VALUES(?,?,?)',[$title,$description,$kind]);
        $id=(int)db()->lastInsertId(); audit($actor,'job_added',$id); notice("Yangi loyiha #$id · $title"); return $id;
    });
}
// Job alerts for public subscribers. Only listing data (title, budget, link)
// goes here, never approvals, money, files or internal project details.
function publicNotice(string $message): void { run('INSERT INTO public_notices(message) VALUES(?)',[$message]); }
function notice(string $message,?string $archive=null,?string $digest=null): void {
    run('INSERT INTO notices(message,archive,digest) VALUES(?,?,?)',[$message,$archive,$digest]);
}
function busy(int $id): bool {
    return one("SELECT id FROM tasks WHERE project=? AND status IN ('queued','running','dispatching','waiting')",[$id])!==null;
}
function queue(int $id,string $action,string $actor,array $payload=[]): int {
    need(!busy($id),'Loyihada faol vazifa bor.');
    run('INSERT INTO tasks(project,action,actor,payload) VALUES(?,?,?,?)',[$id,$action,$actor,enc($payload)]);
    $tid=(int)db()->lastInsertId(); audit($actor,$action.'_queued',$id,(string)$tid); return $tid;
}
function queueProject(int $id,string $action,string $actor): int {
    return tx(function() use($id,$action,$actor) {
        enabled(); $p=project($id);
        $states=['analyze'=>['new','analyzed'],'build'=>['approved','built']];
        need(in_array($p['state'],$states[$action]??[],true),'Loyiha holati bu amalga mos emas.');
        need(one("SELECT id FROM approvals WHERE project=? AND status='pending'",[$id])===null,'Avval kutayotgan tasdiqni hal qiling.');
        $payload=[];
        if($action==='build'&&$p['state']==='approved') {
            $last=one("SELECT status,detail,payload FROM tasks WHERE project=? AND action='build' ORDER BY id DESC LIMIT 1",[$id]);
            if(($last['status']??null)==='failed'&&preg_match('/HTTPS ulanishida xato|^Gemini:.*HTTP 5[0-9]{2}/u',$last['detail'])) {
                $previous=dec($last['payload']);
                if(isset($previous['previous'],$previous['log'],$previous['attempt'])) $payload=$previous;
            }
        }
        return queue($id,$action,$actor,$payload);
    });
}
function askApproval(int $id,array $b,string $actor,array $cfg): int {
    return tx(function() use($id,$b,$actor,$cfg) {
        enabled(); $p=project($id); $action=(string)($b['action']??'');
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
        $aid=(int)db()->lastInsertId(); audit($actor,$action.'_requested',$id,(string)$aid); notice("Tasdiq #$aid · #$id $action");
        return $aid;
    });
}
function decide(int $id,string $decision,string $actor): string {
    return tx(function() use($id,$decision,$actor) {
        enabled(); $a=one('SELECT * FROM approvals WHERE id=?',[$id]); need($a!==null,'Tasdiq topilmadi.',404);
        $pid=(int)$a['project']; $action=$a['action']; $payload=dec($a['payload']); $p=project($pid); $task=null;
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
    notice("#$pid · ".$t['action']." · $status\n".$detail,$archive,$digest);
}
function checkTask(int $id,string $status): array {
    enabled(); $t=one('SELECT * FROM tasks WHERE id=? AND status=?',[$id,$status]); need($t!==null,'Vazifa ushbu holatda emas.',409); return $t;
}
// Basic-auth brute-force guard: at most 10 wrong passwords per client IP in
// 15 minutes. Requests without credentials (the browser's first probe) do
// not count. State lives in the settings table, so no schema change.
function loginKey(): string { return 'login_fail:'.hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'')); }
function loginBlocked(): bool {
    $row=setting(loginKey()); if($row===null||$row==='') return false;
    [$count,$since]=array_map('intval',explode(':',$row,2)+[1=>'0']);
    return $count>=10 && $since>time()-900;
}
function loginFailed(): void {
    $row=setting(loginKey()); [$count,$since]=$row?array_map('intval',explode(':',$row,2)+[1=>'0']):[0,0];
    if($since<=time()-900) { $count=0; $since=time(); }
    settingput(loginKey(),($count+1).':'.$since);
}
function loginOk(): void { if(setting(loginKey())!==null) run('DELETE FROM settings WHERE key=?',[loginKey()]); }
