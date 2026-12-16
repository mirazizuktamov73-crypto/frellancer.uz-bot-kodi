<?php
declare(strict_types=1);
ini_set('display_errors','0');
umask(0077);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$private = dirname(__DIR__,3).'/nuqta-private';
$bootstrap = $private.'/bootstrap.php';
$configFile = $private.'/config.php';
if (!is_file($bootstrap) || is_file($configFile)) { http_response_code(404); exit('NUQTA setup yakunlangan yoki mavjud emas.'); }
$install = require $bootstrap;
$host = parse_url($install['origin'],PHP_URL_HOST);
if (strtolower((string)($_SERVER['HTTP_HOST']??'')) !== $host) { http_response_code(404); exit; }
$tls = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS'])!=='off';
if (!$tls && (int)($_SERVER['SERVER_PORT']??0)!==443) {
    http_response_code(403); exit('Sozlash uchun HTTPS kerak.');
}
require_once $private.'/telegram.php';

function telegramStatus(array $cfg,string $action): array {
    [$status,$raw]=http('GET','https://api.telegram.org/bot'.$cfg['telegram_token'].'/'.$action);
    $reply=dec($raw);
    need($status===200&&!empty($reply['ok']),'Telegram holatini tasdiqlab bo‘lmadi.',502);
    return $reply['result'];
}

$result = '';
$problem = '';
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        need(($_SERVER['HTTP_ORIGIN']??'')===$install['origin'],'So‘rov manbasi noto‘g‘ri.',403);
        $setup = trim((string)($_POST['setup']??''));
        need(strlen($setup)===64 && hash_equals($install['setup_hash'],hash('sha256',$setup)),'Bir martalik sozlash kodi noto‘g‘ri.',403);
        $bot = trim((string)($_POST['bot']??''));
        $password = (string)($_POST['password']??'');
        $pat = trim((string)($_POST['pat']??''));
        $openai = trim((string)($_POST['openai']??''));
        need((bool)preg_match('/^\d{6,14}:[A-Za-z0-9_-]{30,100}$/D',$bot),'BotFather tokeni formati yaroqsiz.');
        need(strlen($password)>=20&&strlen($password)<=70,'Panel paroli 20–70 bayt bo‘lishi kerak.');
        need($pat===''||(bool)preg_match('/^github_pat_[A-Za-z0-9_]{20,220}$/D',$pat),'Runner uchun faqat jarayon bilan cheklangan GitHub fine-grained tokenidan foydalaning.');
        need($openai===''||(bool)preg_match('/^sk-[A-Za-z0-9_-]{20,400}$/D',$openai),'OpenAI API kalit formatini tekshiring.');
        $cfg=[
            'origin'=>$install['origin'],'admin_user'=>'admin','admin_password_hash'=>password_hash($password,PASSWORD_DEFAULT),
            'openai_key'=>$openai,'codex_model'=>'gpt-5.4','analysis_model'=>'gpt-4o-mini','daily_limit'=>2000000,
            'telegram_token'=>$bot,'telegram_users'=>[$install['telegram_id']],
            'telegram_webhook_secret'=>bin2hex(random_bytes(32)),
            'runner_repo'=>$install['runner_repo'],'runner_ref'=>'main','runner_dispatch_token'=>$pat,
            'runner_key'=>hash_hmac('sha256','nuqta-runner-v1',$setup),'android_enabled'=>true,
        ];
        $account=telegramStatus($cfg,'getMe');
        need(!empty($account['is_bot'])&&isset($account['username']),'BotFather botini tasdiqlab bo‘lmadi.');
        if ($pat!=='') {
            $r=gh($cfg,'GET','repos/'.$cfg['runner_repo'].'/actions/workflows/nuqta-runner.yml',null,false,'runner_dispatch_token');
            need(($r['state']??'')==='active','Runner workflow’i topilmadi yoki o‘chirilgan.');
        }
        $lock=fopen($private.'/setup.lock','c');
        need($lock!==false&&flock($lock,LOCK_EX),'Sozlash vaqtincha band.');
        try {
            need(!is_file($configFile),'Sozlash allaqachon bajarilgan.');
            $temp=tempnam($private,'nuqta-cfg-');
            need($temp!==false,'Maxfiy katalogga yozib bo‘lmadi.');
            try {
                $data="<?php\ndeclare(strict_types=1);\nreturn ".var_export($cfg,true).";\n";
                need(file_put_contents($temp,$data)===strlen($data)&&rename($temp,$configFile),'Maxfiy konfiguratsiya saqlanmadi.');
            } finally { if(is_file($temp)) unlink($temp); }
        } finally { fclose($lock); }
        try {
            $url=$cfg['origin'].'/index.php?r=telegram';
            tg($cfg,'setWebhook',['url'=>$url,'secret_token'=>$cfg['telegram_webhook_secret'],'allowed_updates'=>['message']]);
            $info=telegramStatus($cfg,'getWebhookInfo');
            need(($info['url']??'')===$url,'Webhook manzili tasdiqlanmadi.');
            settingput('telegram_webhook_verified',(string)time());
            settingput('telegram_bot_username',$account['username']);
            $result='Telegram webhook tasdiqlandi. Bot @'.$account['username'].' ga shaxsiy chatda /start yuboring.';
        } catch (Throwable $e) {
            $result='Sozlamalar saqlandi. Telegram webhook tasdiqlanmadi va qayta ro‘yxatga olish kerak.';
        }
    } catch (Fault $e) { $problem=$e->getMessage(); }
    catch (Throwable $e) { $problem='Sozlash yakunlanmadi. Xosting ulanishi yoki ruxsatlarini tekshirish kerak.'; }
}
function esc(string $s): string { return htmlspecialchars($s,ENT_QUOTES,'UTF-8'); }
?><!doctype html>
<html lang="uz">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>NUQTA — bir martalik sozlash</title>
<style>
:root{color-scheme:dark;font:16px system-ui}body{margin:0;background:#0e1117;color:#edf2f8}
main{max-width:510px;margin:7vh auto;padding:24px;background:#161c25;border:1px solid #293445;border-radius:13px}
form,label{display:grid;gap:8px} form{gap:18px} input,button{font:inherit;padding:10px;border-radius:8px;border:1px solid #415169}button{color:#10231e;background:#76e5cf;text-align:center;cursor:pointer;font-weight:700}a{color:#76e5cf}.error{color:#ffa9a5}
@media(max-width:560px){main{margin:18px}}
</style></head>
<body><main><h1>NUQTA sozlamalari</h1>
<?php if($result!==''): ?>
<p><?=esc($result)?></p><a href="./index.php">Boshqaruv panelini ochish</a>
<?php else: ?>
<p>Kalitlar faqat xostingning yopiq katalogiga saqlanadi.</p>
<?php if($problem!==''): ?><p class="error" role="alert"><?=esc($problem)?></p><?php endif; ?>
<form method="post" action="./setup.php">
<label>Bir martalik sozlash kodi<input type="password" name="setup" required maxlength="64" autocomplete="off"></label>
<label>BotFather bergan token<input type="password" name="bot" required maxlength="120" autocomplete="off"></label>
<label>NUQTA panel paroli<input type="password" name="password" required minlength="20" maxlength="70" autocomplete="new-password"></label>
<label>GitHub Actions tokeni (ixtiyoriy)<input type="password" name="pat" maxlength="240" autocomplete="off"></label>
<label>OpenAI API kaliti (ixtiyoriy)<input type="password" name="openai" maxlength="410" autocomplete="off"></label>
<button>Sozlamalarni saqlash</button>
</form>
<?php endif; ?>
</main></body></html>
