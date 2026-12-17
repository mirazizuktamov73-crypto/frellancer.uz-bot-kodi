<?php
declare(strict_types=1);
ini_set('display_errors','0');
umask(0077);
header("Content-Security-Policy: default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
$private = getenv('NUQTA_PRIVATE_DIR') ?: (is_file(dirname(__DIR__).'/private/telegram.php') ? dirname(__DIR__).'/private' : dirname(__DIR__,3).'/nuqta-private');
if (!is_file($private.'/telegram.php')) {
    http_response_code(503);
    header('Content-Type: application/json');
    echo '{"detail":"NUQTA private directory unavailable"}';
    exit;
}
define('NUQTA_PRIVATE_DIR', $private);
require_once NUQTA_PRIVATE_DIR.'/telegram.php';

function output(array $body,int $status=200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8'); echo enc($body); exit;
}
function input(int $max=24000): array {
    $stream=fopen('php://input','rb'); $bytes=stream_get_contents($stream,$max+1); fclose($stream);
    need(strlen($bytes)<=$max,'So‘rov hajmi chegaradan oshdi.',413);
    if($bytes==='') return [];
    try { $body=dec($bytes); } catch(JsonException $e) { throw new Fault('JSON yaroqsiz.',400); }
    need(is_array($body),'JSON obyekt kerak.',400); return $body;
}
function verifySecret(string $cfg,string $server): void {
    $actual=$_SERVER[$server]??'';
    need(strlen($cfg)>=32&&is_string($actual)&&hash_equals($cfg,$actual),'Kirish rad etildi.',403);
}
function auth(array $cfg,bool $write): string {
    $hash=$cfg['admin_password_hash']??''; need($hash!=='','NUQTA private/config.php sozlanmoqda.',503);
    $user=$_SERVER['PHP_AUTH_USER']??''; $pass=$_SERVER['PHP_AUTH_PW']??'';
    $header=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
    if($user===''&&str_starts_with($header,'Basic ')) [$user,$pass]=array_pad(explode(':',base64_decode(substr($header,6),true)?:'',2),2,'');
    if(!hash_equals($cfg['admin_user']??'admin',$user) || !password_verify($pass,$hash)) {
        header('WWW-Authenticate: Basic realm="NUQTA"'); throw new Fault('Kirish talab qilinadi.',401);
    }
    if($write) {
        $base=parse_url($cfg['origin']??''); $origin=($base['scheme']??'https').'://'.($base['host']??'').(isset($base['port'])?':'.$base['port']:'');
        need(($_SERVER['HTTP_X_NUQTA']??'')==='1' && (!isset($_SERVER['HTTP_ORIGIN'])||$_SERVER['HTTP_ORIGIN']===$origin),'So‘rov manbasi tasdiqlanmadi.',403);
    }
    return 'web:'.$user;
}
function dashboard(int $p,array $cfg): array {
    $page=max(1,min(1000000,$p));
    return [
        'projects'=>rows('SELECT id,title,kind,state,archive,repo,branch,commit_sha,created FROM projects ORDER BY id DESC LIMIT 30 OFFSET ?',[($page-1)*30]),
        'counts'=>rows('SELECT state,count(*) AS total FROM projects GROUP BY state'),
        'page'=>$page,'has_next_page'=>$page*30<(int)one('SELECT count(*) AS n FROM projects')['n'],'worker_online'=>online(),
        'approvals'=>rows("SELECT * FROM approvals WHERE status IN ('pending','approved') ORDER BY status='pending' DESC,id DESC LIMIT 50"),
        'pending_count'=>(int)one("SELECT count(*) AS n FROM approvals WHERE status='pending'")['n'],
        'tasks'=>rows('SELECT id,project,action,status,detail FROM tasks ORDER BY id DESC LIMIT 30'),
        'audit'=>rows('SELECT * FROM audit ORDER BY id DESC LIMIT 40'),
        'ledger'=>rows('SELECT direction,sum(amount) AS total FROM ledger GROUP BY direction'),
        'expenses'=>rows('SELECT * FROM ledger ORDER BY id DESC LIMIT 20'),
        'usage'=>rows('SELECT model,status,count(*) AS calls,sum(micro_usd) AS micro_usd,sum(input_tokens) AS input_tokens,sum(output_tokens) AS output_tokens FROM ai_usage WHERE day=? GROUP BY model,status',[today()]),
        'daily_limit'=>(int)($cfg['daily_limit']??2000000),'metrics'=>metrics(),'paused'=>setting('paused')==='1',
        'integrations'=>['OpenAI'=>($cfg['ai_provider']??'openai')==='openai'&&!empty($cfg['openai_key']),
            'Gemini'=>($cfg['ai_provider']??'openai')==='gemini'&&!empty($cfg['gemini_key']),
            'Claude'=>($cfg['ai_provider']??'openai')==='claude'&&!empty($cfg['claude_key']),'Telegram'=>!empty($cfg['telegram_token'])&&!empty($cfg['telegram_users']),
            'GitHub'=>!empty($cfg['github_token'])&&!empty($cfg['github_owner']),
            'Contra'=>!empty($cfg['contra_oauth_access_token'])||one("SELECT 1 FROM user_connections WHERE service='contra' LIMIT 1")!==null,
            'Freelancer.com'=>!empty($cfg['freelancer_oauth_token'])||one("SELECT 1 FROM user_connections WHERE service='freelancer' LIMIT 1")!==null,
            'Runner'=>!empty($cfg['runner_dispatch_token'])&&!empty($cfg['runner_repo'])&&!empty($cfg['runner_key']),
            'Android'=>($cfg['android_enabled']??false)===true,'Deploy'=>!empty($cfg['deploy_repo'])]
    ];
}

try {
    $method=$_SERVER['REQUEST_METHOD']??'GET'; $r=$_GET['r']??''; $cfg=config();
    need(is_string($r), 'Yo‘l yaroqsiz.',400);
    if($r==='/healthz'&&$method==='GET') {
        $ext=PHP_VERSION_ID>=80200&&extension_loaded('curl')&&extension_loaded('pdo_sqlite')&&extension_loaded('zip')&&extension_loaded('openssl');
        if($ext) db();
        output(['ok'=>$ext,'configured'=>!empty($cfg['admin_password_hash'])],$ext?200:503);
    }
    if (!empty($cfg['origin'])) {
        $base=parse_url($cfg['origin']);
        $https=!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS'])!=='off';
        $host=($base['host']??'').(isset($base['port'])?':'.$base['port']:'');
        need(($https||(int)($_SERVER['SERVER_PORT']??0)===443)
             && strcasecmp((string)($_SERVER['HTTP_HOST']??''),$host)===0,'NUQTA uchun sozlangan HTTPS manzilidan foydalaning.',403);
    }
    if($r==='telegram'&&$method==='POST') {
        verifySecret($cfg['telegram_webhook_secret']??'','HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN');
        bot($cfg,input(128000)); output(['ok'=>true]);
    }
    if(in_array($r,['runner-take','runner-fail','runner-finish'],true)&&$method==='POST') {
        verifySecret($cfg['runner_key']??'','HTTP_X_NUQTA_RUNNER');
        $task=(int)($_SERVER['HTTP_X_NUQTA_TASK']??0); $nonce=$_SERVER['HTTP_X_NUQTA_NONCE']??''; $runId=(int)($_SERVER['HTTP_X_NUQTA_RUN']??0);
        need($task>0&&$runId>0&&is_string($nonce)&&(bool)preg_match('/^[a-f0-9]{40}$/D',$nonce),'Runner headers yaroqsiz.',400);
        if($r==='runner-take') output(runnerTake($task,$nonce,$runId));
        if($r==='runner-fail') {
            $body=input(24000); runnerFail($task,$nonce,$runId,mbSafe((string)($body['log']??'Runner xatosi'),6000),($body['repair']??false)===true);
            output(['ok'=>true]);
        }
        runnerRow($task,$nonce,$runId);
        need((int)($_SERVER['CONTENT_LENGTH']??0)>0&&(int)$_SERVER['CONTENT_LENGTH']<=ZIP_MAX,'ZIP hajmi yaroqsiz.',413);
        $tmp=tempnam(NUQTA_PRIVATE_DIR.'/data','upload-');
        need(is_string($tmp),'Vaqtinchalik fayl yaratilmadi.',503);
        try {
            $from=fopen('php://input','rb'); $to=fopen($tmp,'wb');
            $size=stream_copy_to_stream($from,$to,ZIP_MAX+1); fclose($from); fclose($to);
            need($size===(int)$_SERVER['CONTENT_LENGTH'],'ZIP to‘liq yuklanmadi.');
            $result=runnerFinish($task,$nonce,$runId,$tmp);
        } finally { if(is_file($tmp)) unlink($tmp); }
        output($result);
    }
    $actor=auth($cfg,$method==='POST');
    if($method==='GET') {
        if($r==='') { header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__.'/static/index.html'); exit; }
        if(str_starts_with($r,'/api/dashboard')) {
            parse_str(parse_url($r,PHP_URL_QUERY)??'',$query); output(dashboard((int)($query['page']??1),$cfg));
        }
        if(preg_match('~^/api/projects/([0-9]+)(/files)?$~D',$r,$m)) {
            $p=project((int)$m[1]);
            if(isset($m[2])) {
                $path=artifact((string)$p['archive'],(string)$p['digest']);
                header('Content-Type: application/zip'); header('Content-Disposition: attachment; filename="'.$p['archive'].'"'); header('Content-Length: '.filesize($path));
                readfile($path); exit;
            }
            if($p['analysis']) $p['analysis']=dec($p['analysis']); output($p);
        }
    } elseif($method==='POST') {
        $b=input();
        if($r==='/api/projects') output(['id'=>addJob((string)($b['title']??''),(string)($b['description']??''),(string)($b['kind']??''),$actor,isset($cfg['telegram_users'][0])?(int)$cfg['telegram_users'][0]:null)],201);
        if(preg_match('~^/api/projects/(\d+)/tasks/(analyze|build)$~D',$r,$m)) output(['task'=>queueProject((int)$m[1],$m[2],$actor)],202);
        if(preg_match('~^/api/projects/(\d+)/approvals$~D',$r,$m)) output(['approval'=>askApproval((int)$m[1],$b,$actor,$cfg)],201);
        if(preg_match('~^/api/approvals/(\d+)$~D',$r,$m)) output(['status'=>decide((int)$m[1],(string)($b['decision']??''),$actor)]);
        if($r==='/api/ledger') { money($b,$actor); output(['ok'=>true]); }
        if(in_array($r,['/api/control/stop','/api/control/resume'],true)) {
            $stop=$r==='/api/control/stop'; control($stop,$actor); output(['paused'=>$stop]);
        }
    }
    throw new Fault('Manzil topilmadi.',404);
} catch(Fault $e) { output(['detail'=>$e->getMessage()],$e->status); }
catch(Throwable $e) { error_log('NUQTA '.get_class($e)); output(['detail'=>'Ichki xizmat xatosi.'],500); }

