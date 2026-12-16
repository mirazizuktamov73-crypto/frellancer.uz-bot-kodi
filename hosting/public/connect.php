<?php
declare(strict_types=1);
ini_set('display_errors','0');
umask(0077);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$private=getenv('NUQTA_PRIVATE_DIR') ?: (is_file(dirname(__DIR__).'/private/telegram.php') ? dirname(__DIR__).'/private' : dirname(__DIR__,3).'/nuqta-private');
if(!is_file($private.'/telegram.php')) { http_response_code(503); exit('NUQTA private katalogi topilmadi.'); }
define('NUQTA_PRIVATE_DIR',$private);
require_once $private.'/telegram.php';
require_once $private.'/contra.php';
$cfg=config();
$origin=rtrim((string)($cfg['origin']??''),'/');
$base=parse_url($origin); $host=(string)($base['host']??'');
$expectedOrigin='https://'.strtolower($host).(isset($base['port'])?':'.(int)$base['port']:'');
$tls=(!empty($_SERVER['HTTPS'])&&strtolower((string)$_SERVER['HTTPS'])!=='off')||(int)($_SERVER['SERVER_PORT']??0)===443;
if(!$tls||$host===''||strcasecmp((string)($_SERVER['HTTP_HOST']??''),substr($expectedOrigin,8))!==0) { http_response_code(403); exit('NUQTA HTTPS manzilidan foydalaning.'); }
function esc(string $text): string { return htmlspecialchars($text,ENT_QUOTES,'UTF-8'); }
function linkRow(string $code): array {
    need((bool)preg_match('/^[A-Za-z0-9_-]{30,40}$/D',$code),'Ulash havolasi yaroqsiz.',400);
    $row=one('SELECT * FROM connection_links WHERE token_hash=?',[hash('sha256',$code)]);
    need($row!==null&&(int)$row['expires']>=time()&&(int)$row['used']===0,'Ulash havolasi eskirgan yoki ishlatilgan. Botdan /connect ni qayta yuboring.',403);
    return $row;
}
$code=(string)($_GET['code']??$_POST['code']??'');
$status=''; $error=''; $redirect='';
$done=(string)($_GET['done']??'');
try {
    $link=$done===''?linkRow($code):null;
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        need($link!==null,'Ulash havolasi yaroqsiz yoki ishlatilgan.',403);
        need(isset($_SERVER['HTTP_ORIGIN'])&&hash_equals($expectedOrigin,(string)$_SERVER['HTTP_ORIGIN']),'So‘rov manbasi tasdiqlanmadi.',403);
        $service=(string)($_POST['service']??''); $user=(int)$link['telegram_id'];
        if($service==='freelancer') {
            $token=trim((string)($_POST['token']??''));
            need((bool)preg_match('~^[A-Za-z0-9._+/:=\x7e-]{24,410}$~D',$token),'Freelancer token formati yaroqsiz.');
            [$httpStatus,$body]=http('GET','https://www.freelancer.com/api/projects/0.1/projects/active/?query=website&limit=1',
                ['Freelancer-OAuth-V1: '.$token,'Accept: application/json'],null,20);
            need($httpStatus===200,"Freelancer.com API tokenni qabul qilmadi (HTTP $httpStatus).",502);
            need(is_array(dec($body)['result']['projects']??null),'Freelancer.com ish ro‘yxatini qaytarmadi.',502);
            saveUserConnection($user,'freelancer',['access_token'=>$token],$cfg);
            run('UPDATE connection_links SET used=1 WHERE token_hash=?',[$link['token_hash']]);
            settingput("freelancer.$user.next_poll",'0'); settingput("freelancer.$user.last_success",'0');
            sendText($cfg,$user,'Freelancer.com akkauntingiz NUQTA’ga ulandi. Mos e’lonlarni tekshirish boshlanadi.');
            $status='Freelancer.com akkaunti ulandi. Endi Telegram’da yana bir xizmat ulash uchun /connect yuboring.';
            $token='';
        } elseif($service==='contra') {
            run('UPDATE connection_links SET used=1 WHERE token_hash=?',[$link['token_hash']]);
            $redirect=contraStartOAuth($cfg,$private,$user);
        } else throw new Fault('Ulanish xizmati yaroqsiz.',400);
    }
} catch(Fault $e) { $error=$e->getMessage(); }
catch(Throwable $e) { error_log('NUQTA user connection '.get_class($e)); $error='Ulash yakunlanmadi. Botdan /connect ni qayta yuborib, yana urinib ko‘ring.'; }
if($redirect!=='') { header('Location: '.$redirect,true,302); exit; }
?><!doctype html>
<html lang="uz"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>NUQTA akkaunt ulash</title>
<style>:root{color-scheme:dark;font:16px system-ui}body{margin:0;background:#0e1117;color:#edf2f8}main{max-width:560px;margin:6vh auto;padding:24px;background:#161c25;border:1px solid #293445;border-radius:13px}form,label{display:grid;gap:10px}form{margin:18px 0 26px}input,button{font:inherit;padding:10px;border:1px solid #415169;border-radius:7px}button{background:#76e5cf;color:#10231e;font-weight:700;cursor:pointer}.ok,a{color:#76e5cf}.error{color:#ffa9a5}small{color:#b6c2d2}@media(max-width:600px){main{margin:16px}}</style>
<body><main><h1>NUQTA akkaunt ulash</h1>
<?php if($status!==''): ?><p class="ok" role="status"><?=esc($status)?></p><?php endif; ?>
<?php if($done==='contra'): ?><p class="ok" role="status">Contra akkauntingiz NUQTA’ga ulandi. Botdan ish xabari keladi.</p><?php elseif($done==='error'): ?><p class="error" role="alert">Contra ulanishi tugamadi. Telegram botdan /connect yuborib qayta boshlang.</p><?php endif; ?>
<?php if($error!==''): ?><p class="error" role="alert"><?=esc($error)?></p><?php endif; ?>
<?php if($status===''): ?>
<p>Bu sahifa faqat sizning Telegram hisobingizdan yaratilgan, 15 daqiqalik shaxsiy havola orqali ishlaydi.</p>
<h2>Freelancer.com</h2><p>Freelancer.com API sozlamalaridan o‘zingizning Access Token’ingizni yarating va quyiga kiriting. NUQTA uni shifrlab saqlaydi.</p>
<form method="post" action="./connect.php"><input type="hidden" name="code" value="<?=esc($code)?>"><input type="hidden" name="service" value="freelancer"><label>Access Token<input type="password" name="token" required maxlength="410" autocomplete="off" spellcheck="false"></label><button>Freelancer.com’ni ulash</button></form>
<h2>Contra</h2><p>Contra akkauntingizda NUQTA’ga ish lentasini o‘qish uchun ruxsat bering.</p>
<form method="post" action="./connect.php"><input type="hidden" name="code" value="<?=esc($code)?>"><input type="hidden" name="service" value="contra"><button>Contra akkauntini ulash</button></form>
<?php endif; ?><small>Token yoki ushbu havolani hech kimga yubormang.</small></main></body></html>

