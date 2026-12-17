<?php
declare(strict_types=1);

ini_set('display_errors','0');
umask(0077);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
// Chromium includes the Origin on a same-origin form POST under this policy.
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$private=dirname(__DIR__,3).'/nuqta-private';
require_once $private.'/telegram.php';
require_once $private.'/contra.php';

$cfg=config();
$origin=$cfg['origin']??'';
$originParts=parse_url($origin);
$expectedOrigin='https://'.strtolower((string)($originParts['host']??'')).(isset($originParts['port'])?':'.(int)$originParts['port']:'');
$tls=(!empty($_SERVER['HTTPS'])&&strtolower((string)$_SERVER['HTTPS'])!=='off')||(int)($_SERVER['SERVER_PORT']??0)===443;
if(!$tls||$expectedOrigin!==strtolower((string)($_SERVER['HTTP_HOST']??''))) {
    http_response_code(403); exit('NUQTA HTTPS manzilidan foydalaning.');
}
$userFlow=null;
if(($_GET['action']??'')==='contra_callback'&&is_string($_GET['state']??null))
    $userFlow=one('SELECT telegram_id FROM user_oauth_flows WHERE state_hash=?',[hash('sha256',$_GET['state'])]);
if($userFlow!==null) {
    try {
        contraFinishOAuth($_GET,$cfg,$private);
        header('Location: '.rtrim($origin,'/').'/connect.php?done=contra',true,303); exit;
    } catch(Fault $e) {
        sendText($cfg,(int)$userFlow['telegram_id'],'Contra ulanishi yakunlanmadi: '.$e->getMessage().' Botdan /connect yuborib qayta urinib ko‘ring.');
        header('Location: '.rtrim($origin,'/').'/connect.php?done=error',true,303); exit;
    } catch(Throwable $e) {
        error_log('NUQTA contra user OAuth '.get_class($e));
        sendText($cfg,(int)$userFlow['telegram_id'],'Contra ulanishi yakunlanmadi. Botdan /connect yuborib qayta urinib ko‘ring.');
        header('Location: '.rtrim($origin,'/').'/connect.php?done=error',true,303); exit;
    }
}
if(empty($cfg['admin_password_hash'])) { http_response_code(403); exit('NUQTA administrator sozlanmagan.'); }
$user=$_SERVER['PHP_AUTH_USER']??'';
$pass=$_SERVER['PHP_AUTH_PW']??'';
$auth=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
if($user===''&&str_starts_with($auth,'Basic ')) [$user,$pass]=array_pad(explode(':',base64_decode(substr($auth,6),true)?:'',2),2,'');
if(!hash_equals($cfg['admin_user']??'admin',$user)||!password_verify($pass,$cfg['admin_password_hash'])) {
    header('WWW-Authenticate: Basic realm="NUQTA"');
    http_response_code(401); exit('NUQTA panel logini va parolini kiriting.');
}
unset($pass,$auth);
function h(string $s): string { return htmlspecialchars($s,ENT_QUOTES,'UTF-8'); }
function readTelegram(array $cfg,string $method): array {
    [$status,$raw]=http('GET','https://api.telegram.org/bot'.$cfg['telegram_token'].'/'.$method);
    $response=dec($raw);
    need($status===200&&!empty($response['ok']),"Telegram HTTP $status");
    return $response['result'];
}
function writeConfig(string $directory,array $cfg): void {
    $temp=tempnam($directory,'nuqta-cfg-');
    need($temp!==false,'Sozlama faylini yaratib bo‘lmadi.');
    try {
        $body="<?php\ndeclare(strict_types=1);\nreturn ".var_export($cfg,true).";\n";
        need(chmod($temp,0600)&&file_put_contents($temp,$body)===strlen($body)&&rename($temp,$directory.'/config.php'),'Yopiq sozlama fayli saqlanmadi.');
    } finally { if(is_file($temp)) unlink($temp); }
}

$status='';
$error='';
if(($_GET['action']??'')==='contra_callback') {
    try {
        $status=contraFinishOAuth($_GET,$cfg,$private);
        header('Location: ./connections.php?contra=connected',true,303); exit;
    } catch(Fault $e) { $error=$e->getMessage(); $cfg=config(); }
    catch(Throwable $e) { $error='Contra OAuth ulanishi yakunlanmadi. Qayta urinib ko‘ring.'; $cfg=config(); }
}
if(($_GET['contra']??'')==='connected') $status='Contra ulandi. Cron ish lentasini tekshiradi.';
if(($_GET['contra']??'')==='disconnected') $status='Contra NUQTA’dan uzildi.';
$contraOwner=(int)($cfg['telegram_users'][0]??0);
$contraUserConnected=$contraOwner>0&&one("SELECT 1 FROM user_connections WHERE telegram_id=? AND service='contra'",[$contraOwner])!==null;
$contraLastKey="contra.$contraOwner.last_success";
$contraErrorKey="contra.$contraOwner.last_error";
if($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        need(($_SERVER['HTTP_ORIGIN']??'')===$expectedOrigin,'So‘rov manbasi tasdiqlanmadi.',403);
        $service=(string)($_POST['service']??'');
        $token=trim((string)($_POST['token']??''));
        $redirect='';
        $lock=fopen($private.'/setup.lock','c');
        need($lock!==false&&flock($lock,LOCK_EX),'Sozlamalar hozir band.');
        try {
            if(function_exists('opcache_invalidate')) opcache_invalidate($private.'/config.php',true);
            $cfg=config();
            if($service==='contra_connect') {
                $redirect=contraStartOAuth($cfg,$private,$contraOwner>0?$contraOwner:null);
                $status='Contra ruxsat sahifasiga yo‘naltirilmoqda.';
            } elseif($service==='contra_disconnect') {
                foreach(['contra_oauth_access_token','contra_oauth_refresh_token','contra_oauth_expires_at',
                    'contra_oauth_token_endpoint','contra_oauth_resource'] as $key) unset($cfg[$key]);
                writeConfig($private,$cfg);
                settingput('contra.oauth.pending',''); settingput('contra.next_poll','0');
                if($contraOwner>0) {
                    run("DELETE FROM user_connections WHERE telegram_id=? AND service='contra'",[$contraOwner]);
                    run('DELETE FROM user_oauth_flows WHERE telegram_id=?',[$contraOwner]);
                    settingput("contra.$contraOwner.next_poll",'0');
                }
                $contraUserConnected=false;
                $status='Contra NUQTA’dan uzildi.';
            } elseif($service==='telegram') {
                need((bool)preg_match('/^\d{6,14}:[A-Za-z0-9_-]{30,100}$/D',$token),'BotFather tokeni formati yaroqsiz.');
                $updated=$cfg;
                $updated['telegram_token']=$token;
                $bot=readTelegram($updated,'getMe');
                $expected=setting('telegram_bot_username');
                need(($bot['is_bot']??false)===true&&(!$expected||strcasecmp($expected,$bot['username'])===0),'Token boshqa botga tegishli.');
                $url=$origin.'/index.php?r=telegram';
                tg($updated,'setWebhook',['url'=>$url,'secret_token'=>$updated['telegram_webhook_secret'],'allowed_updates'=>['message']]);
                need((readTelegram($updated,'getWebhookInfo')['url']??'')===$url,'Telegram webhook manzili tasdiqlanmadi.');
                writeConfig($private,$updated);
                settingput('telegram_webhook_verified',(string)time());
                settingput('telegram_bot_username',$bot['username']);
                $status='Telegram webhook tasdiqlandi. @'.$bot['username'].' ga /start yuboring.';
            } elseif($service==='github') {
                need((bool)preg_match('/^github_pat_[A-Za-z0-9_]{20,220}$/D',$token),'Ushbu runner ombori uchun fine-grained GitHub tokeni kerak.');
                $cfg['runner_dispatch_token']=$token;
                $repo=$cfg['runner_repo'];
                need(validRepo($repo),'Runner ombori sozlanmagan.');
                $workflow=gh($cfg,'GET',"repos/$repo/actions/workflows/nuqta-runner.yml",null,false,'runner_dispatch_token');
                need(($workflow['state']??'')==='active','Runner workflow faol emas.');
                writeConfig($private,$cfg);
                $status='GitHub tokeni qabul qilindi. Workflow’dan o‘qish sinovi o‘tdi. Build orqali ishga tushirish tekshiriladi.';
            } elseif($service==='openai') {
                need((bool)preg_match('/^sk-[A-Za-z0-9_-]{20,400}$/D',$token),'OpenAI API kaliti formati yaroqsiz.');
                [$code]=http('GET','https://api.openai.com/v1/models/'.rawurlencode($cfg['analysis_model']??'gpt-4o-mini'),['Authorization: Bearer '.$token],null,20);
                need($code===200,"OpenAI model tekshiruvi HTTP $code.",502);
                $cfg['openai_key']=$token;
                $cfg['ai_provider']='openai';
                writeConfig($private,$cfg);
                $status='OpenAI kaliti qabul qilindi. Modelga kirish tasdiqlandi. Jonli tahlil uchun loyiha navbatga qo‘yiladi.';
            } elseif($service==='gemini') {
                need((bool)preg_match('/^(?:AQ\.)?[A-Za-z0-9_-]{25,200}$/D',$token),'Gemini API kaliti formati yaroqsiz.');
                [$code]=http('GET','https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite',['x-goog-api-key: '.$token],null,20);
                need($code===200,"Gemini model tekshiruvi HTTP $code.",502);
                $cfg['gemini_key']=$token;
                $cfg['ai_provider']='gemini';
                writeConfig($private,$cfg);
                $status='Gemini kaliti qabul qilindi. Tahlil va kod yaratish Gemini orqali ishga tushadi.';
            } elseif($service==='claude') {
                need((bool)preg_match('/^sk-ant-[A-Za-z0-9_-]{20,400}$/D',$token),'Claude API kaliti formati yaroqsiz.');
                $model=$cfg['claude_model']??'claude-opus-5-5';
                [$code]=http('GET','https://api.anthropic.com/v1/models/'.rawurlencode($model),['x-api-key: '.$token,'anthropic-version: 2026-10-21'],null,20);
                need($code===200,"Claude model tekshiruvi HTTP $code.",502);
                $cfg['claude_key']=$token;
                $cfg['ai_provider']='claude';
                writeConfig($private,$cfg);
                $status='Claude kaliti qabul qilindi. Tahlil, javob loyihalari va kod yaratish endi Claude orqali ishlaydi.';
            } elseif($service==='freelancer') {
                need((bool)preg_match('~^[A-Za-z0-9._+/:=\x7e-]{24,410}$~D',$token),'Freelancer.com tokeni formati yaroqsiz.');
                $endpoint='https://www.freelancer.com/api/projects/0.1/projects/active/?query=website&limit=1';
                [$code,$body]=http('GET',$endpoint,['Freelancer-OAuth-V1: '.$token,'Accept: application/json'],null,20);
                need($code===200,"Freelancer.com qidiruvi HTTP $code.",502);
                need(is_array(dec($body)['result']['projects']??null),'Freelancer.com loyihalar ro‘yxatini qaytarmadi.',502);
                if($contraOwner>0) saveUserConnection($contraOwner,'freelancer',['access_token'=>$token],$cfg);
                else { $cfg['freelancer_oauth_token']=$token; writeConfig($private,$cfg); }
                if($contraOwner>0) settingput("freelancer.$contraOwner.next_poll",'0');
                else settingput('freelancer.next_poll','0');
                $status='Freelancer.com qidiruvi tasdiqlandi. Mos e’lonlar navbatdagi cron tekshiruvida olinadi.';
            } else throw new Fault('Integratsiya nomi yaroqsiz.',400);
            if(function_exists('opcache_invalidate')) opcache_invalidate($private.'/config.php',true);
            audit('web:'.$user,'integration_updated',null,$service);
        } finally { fclose($lock); }
        if($redirect!=='') { header('Location: '.$redirect,true,302); exit; }
    } catch(Fault $e) { $error=$e->getMessage(); }
    catch(Throwable $e) { $error='Ulanish yoki sozlama fayli tekshiruvida xato.'; }
}
?><!doctype html>
<html lang="uz"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>NUQTA integratsiyalari</title>
<style>
:root{color-scheme:dark;font:16px system-ui}body{margin:0;background:#0e1117;color:#edf2f8}main{max-width:555px;margin:6vh auto;padding:24px;background:#161c25;border:1px solid #293445;border-radius:13px}
form,label{display:grid;gap:8px}form{margin:16px 0 26px;gap:10px}input,button{font:inherit;padding:9px;border:1px solid #415169;border-radius:7px}button{background:#76e5cf;color:#10231e;font-weight:700;cursor:pointer}a,.ok{color:#76e5cf}.error{color:#ffa9a5}@media(max-width:600px){main{margin:16px}}
</style>
<body><main><h1>NUQTA integratsiyalari</h1>
<?php if($status!==''): ?><p class="ok" role="status"><?=h($status)?></p><?php endif; ?>
<?php if($error!==''): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<h2>Contra</h2>
<p>Contra OAuth orqali ulanadi. NUQTA ish lentasidagi mos veb-sayt va Telegram bot vazifalarini ko‘rib, sizga xabar beradi.</p>
<?php if(($last=(int)(setting($contraLastKey)??setting('contra.last_success')??0))>0): ?><small>Oxirgi tekshiruv: <?=h((new DateTimeImmutable('@'.$last))->setTimezone(new DateTimeZone('Asia/Tashkent'))->format('Y-m-d H:i'))?></small><?php endif; ?>
<?php if(($feedError=setting($contraErrorKey)??setting('contra.last_error'))): ?><p class="error">Contra ish lentasi xatosi: <?=h($feedError)?></p><?php endif; ?>
<?php if(!empty($cfg['contra_oauth_access_token'])||$contraUserConnected): ?>
<p class="ok">Contra akkaunti ulangan.</p>
<form method="post" action="./connections.php"><input type="hidden" name="service" value="contra_disconnect"><button>Contra’ni uzish</button></form>
<?php else: ?>
<form method="post" action="./connections.php"><input type="hidden" name="service" value="contra_connect"><button>Contra akkauntini ulash</button></form>
<?php endif; ?>
<small>Bepul akkauntda Contra sizga mos ishlar va oz sonli ochiq e’lonlarni ko‘rsatishi mumkin.</small>
<?php foreach(['freelancer'=>'Freelancer.com OAuth tokeni','telegram'=>'BotFather’dan yangi Telegram tokeni','github'=>'GitHub Actions uchun fine-grained token','openai'=>'OpenAI API kaliti','gemini'=>'Gemini API kaliti (Free Tier)','claude'=>'Claude API kaliti (Anthropic Console)'] as $service=>$label): ?>
<form method="post" action="./connections.php">
<input type="hidden" name="service" value="<?=h($service)?>">
<label><?=h($label)?><input type="password" name="token" required maxlength="410" autocomplete="off" spellcheck="false"></label>
<?php if($service==='gemini'): ?><small>Hisob-kitob yoqilmagan Google AI Studio loyihasining kalitidan foydalaning. Maxfiy ma’lumotlarni bepul tarif orqali yubormang.</small><?php endif; ?>
<?php if($service==='claude'): ?><small>Kalitni platform.claude.com → API Keys bo‘limida yarating. Hisobda to‘lov (kredit) yoqilgan bo‘lishi kerak.</small><?php endif; ?>
<button>Ulash va tekshirish</button>
</form>
<?php endforeach; ?>
<a href="./index.php">NUQTA boshqaruv paneli</a></main></body></html>

