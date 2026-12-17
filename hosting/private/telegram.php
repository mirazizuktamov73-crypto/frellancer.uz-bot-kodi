<?php
declare(strict_types=1);
require_once __DIR__.'/tasks.php';

const BOT_ADMIN_BUTTONS = [
    ['Loyihalar'=>'/projects','Tasdiqlar'=>'/approve'],
    ['Daromad'=>'/income','Xarajatlar'=>'/expenses'],
    ['Server holati'=>'/server','Xatolar'=>'/errors'],
    ['Boshqaruv paneli'=>'/admin','Yordam'=>'/help'],
];

function bot(array $cfg,array $update): void {
    $message=$update['message']??[]; $user=$message['from']['id']??0; $chat=$message['chat']??[];
    $str=$message['text']??'';
    if(!is_int($user)||$user<1||($chat['type']??'')!=='private'||($chat['id']??0)!==$user||!is_string($str)) return;
    $str=trim($str);
    $buttons=array_merge(...BOT_ADMIN_BUTTONS);
    $str=$buttons[$str]??$str;
    if(!str_starts_with($str,'/')) return;
    [$first]=array_pad(preg_split('/\s+/',trim($str),2),1,''); $first=explode('@',$first,2)[0];
    $registered=one('SELECT active FROM telegram_users WHERE id=?',[$user]);
    if(!$registered&&$first!=='/start') { safeSend($cfg,$user,'Botdan foydalanish uchun avval /start yuboring.'); return; }
    $updateId=$update['update_id']??null; if(!is_int($updateId)) return;
    $accept=tx(function() use($updateId) {
        run("DELETE FROM telegram_updates WHERE created<datetime('now','-2 days')");
        return run('INSERT OR IGNORE INTO telegram_updates(id) VALUES(?)',[$updateId])->rowCount()===1;
    });
    if(!$accept) return;
    [$head,$args]=array_pad(preg_split('/\s+/',trim($str),2),2,''); $cmd=explode('@',$head,2)[0];
    $actor='telegram:'.$user;
    try { $msg=botCommand($cfg,$cmd,$args,$actor,$user); }
    catch(Fault $e) { $msg=$e->getMessage(); }
    catch(Throwable $e) { error_log('NUQTA bot '.get_class($e)); $msg='Ichki xato yuz berdi. Birozdan keyin qayta urinib ko‘ring.'; }
    if($msg!==null) safeSend($cfg,$user,$msg);
}
function botCommand(array $cfg,string $cmd,string $arg,string $actor,int $user): ?string {
    $id=(int)$arg; $admin=telegramAdmin($cfg,$user);
    $help="NUQTA\n/jobs · /projects · /new web | Sarlavha | Tavsif\n/analyze 1 · /status 1 · /response 1 uz · /build 1\n/approve · /approve 1 · /reject 1 · /complete 1\n/request 1 proposal uz · /request 1 contract tafsilot\n/files 1 · /connect · /disconnect freelancer|contra\n/server · /help";
    if($admin) $help.="\n\nAdmin: /admin · /errors · /stop · /resume · /income · /expenses · /request 1 github main · /deploy 1";
    switch($cmd) {
        case '/start':
            registerTelegramUser($user);
            tx(function() use($user) {
                if(setting("notice:$user")===null)
                    settingput("notice:$user",(string)one('SELECT coalesce(max(id),0) AS n FROM notices')['n']);
            });
            return "NUQTA ish qidiruvchi botga xush kelibsiz.\nBuyruqlar uchun /help yuboring.\nAlohida Freelancer.com yoki Contra akkauntingizni ulash uchun /connect yuboring.";
        case '/help': return $help;
        case '/admin':
            need($admin,'Bu buyruq faqat bot egasiga ochiq.',403);
            $panel=telegramAdminPanel($cfg);
            tg($cfg,'sendMessage',['chat_id'=>$user]+$panel);
            return null;
        case '/errors':
            need($admin,'Bu buyruq faqat bot egasiga ochiq.',403);
            $items=rows("SELECT id,project,action,detail FROM tasks WHERE status='failed' ORDER BY id DESC LIMIT 3");
            return $items ? implode("\n\n",array_map(fn($item)=>"#{$item['id']} · loyiha #{$item['project']} · ".telegramLabel($item['action'])."\n".mbSafe($item['detail'],850,true),$items)) : 'Vazifalarda xato yo‘q.';
        case '/jobs':
        case '/projects':
            $conditions=[]; $params=[];
            if(!$admin) { $conditions[]='owner_id=?'; $params[]=$user; }
            if($cmd==='/jobs') $conditions[]="state IN ('new','analyzed')";
            $filter=$conditions?'WHERE '.implode(' AND ',$conditions):'';
            $page=max(1,min($id,1000000)); $records=rows("SELECT id,title,state FROM projects $filter ORDER BY id DESC LIMIT 16 OFFSET ?",array_merge($params,[($page-1)*15]));
            $out=array_map(fn($p)=>"#{$p['id']} · {$p['title']} · ".telegramLabel($p['state']),array_slice($records,0,15));
            if(count($records)>15) $out[]=$cmd.' '.($page+1);
            return $out?implode("\n",$out):'Loyiha yo‘q.';
        case '/new':
            [$kind,$title,$desc]=array_pad(explode('|',$arg,3),3,'');
            return 'Loyiha #'.addJob($title,$desc,trim($kind),$actor,$user);
        case '/analyze':
        case '/build':
            return 'Navbat #'.queueProject($id,substr($cmd,1),$actor,$user,$cfg);
        case '/status':
            $p=requireProjectOwner($id,$user,$cfg); $out="#$id {$p['title']} · ".telegramLabel($p['state']);
            foreach(rows('SELECT action,status,detail FROM tasks WHERE project=? ORDER BY id DESC LIMIT 3',[$id]) as $t) $out.="\n".telegramLabel($t['action']).' · '.telegramLabel($t['status']).' · '.mbSafe($t['detail'],850,true);
            if($p['analysis']) { $e=dec($p['analysis'])['estimate']; $out.="\n{$e['hours_min']}–{$e['hours_max']} soat · {$e['uzs_min']}–{$e['uzs_max']} so‘m"; }
            return $out;
        case '/response':
            $lang=explode(' ',$arg,2)[1]??'uz'; $p=requireProjectOwner($id,$user,$cfg);
            need($p['analysis']!==null&&in_array($lang,['uz','ru','en'],true),'Tahlil yoki til mavjud emas.');
            $a=dec($p['analysis']); return $a['proposal'][$lang]."\n\n".$a['response'][$lang];
        case '/request':
            [$pid,$action,$value]=array_pad(preg_split('/\s+/',trim($arg),3),3,'');
            if(in_array($action,['github','deploy'],true)) need($admin,'GitHub va deploy bu buyruqlari faqat bot egasiga ochiq.',403);
            $aid=askApproval((int)$pid,['action'=>$action,'note'=>$value,'branch'=>$value?:'main','language'=>$value?:'uz'],$actor,$cfg,$user);
            return 'Tasdiq #'.$aid."\n".one('SELECT payload FROM approvals WHERE id=?',[$aid])['payload'];
        case '/approve':
            if($arg==='') {
                $out=array_map(fn($a)=>"#{$a['id']} · loyiha #{$a['project']} · ".telegramLabel($a['action'])."\n".mbSafe($a['payload'],1800),
                    rows("SELECT a.* FROM approvals a JOIN projects p ON p.id=a.project WHERE a.status='pending'".($admin?'':' AND p.owner_id=?')." ORDER BY a.id LIMIT 7",$admin?[]:[$user]));
                return implode("\n\n",$out)?:'Tasdiq kutilmayapti.';
            }
            return telegramLabel(decide($id,'approve',$actor,$user,$cfg));
        case '/reject':
        case '/complete':
            return telegramLabel(decide($id,substr($cmd,1),$actor,$user,$cfg));
        case '/files':
            $p=requireProjectOwner($id,$user,$cfg); sendZip($cfg,$user,(string)$p['archive'],(string)$p['digest']); return null;
        case '/deploy':
            need($admin,'Deploy buyrug‘i faqat bot egasiga ochiq.',403);
            return 'Tasdiq #'.askApproval($id,['action'=>'deploy'],$actor,$cfg,$user);
        case '/income':
        case '/expenses':
            need($admin,'Moliya buyruqlari faqat bot egasiga ochiq.',403);
            $kind=$cmd==='/income'?'income':'expense';
            if($arg!=='') { [$amount,$note]=array_pad(preg_split('/\s+/',trim($arg),2),2,''); money(['direction'=>$kind,'amount'=>(int)$amount,'note'=>$note],$actor); }
            return one('SELECT coalesce(sum(amount),0) AS total FROM ledger WHERE direction=?',[$kind])['total'].' so‘m';
        case '/server':
            $m=metrics(); return 'Disk bo‘sh: '.$m['disk_free_mb'].' MB. Cron: '.(online()?'faol':'kutilmoqda').'. Hosting CPU/RAM ko‘rsatkichlari ispmanager’da.';
        case '/stop':
        case '/resume':
            need($admin,'Tizim boshqaruvi faqat bot egasiga ochiq.',403);
            control($cmd==='/stop',$actor); return $cmd==='/stop'?'NUQTA to‘xtatildi.':'NUQTA qayta yoqildi.';
        case '/connect':
            if(!empty($arg)) need(in_array(trim($arg),['freelancer','contra'],true),'Ulanish turi: freelancer yoki contra.',400);
            $secret=rtrim(strtr(base64_encode(random_bytes(24)),'+/','-_'),'=');
            run('DELETE FROM connection_links WHERE expires<? OR used=1',[time()]);
            run('INSERT INTO connection_links(token_hash,telegram_id,expires) VALUES(?,?,?)',[hash('sha256',$secret),$user,time()+900]);
            $origin=rtrim((string)($cfg['origin']??''),'/');
            need((bool)preg_match('~^https://[^/]+(?:/[^?#]+)?$~D',$origin),'NUQTA HTTPS manzili sozlanmagan.',503);
            return "Shaxsiy akkaunt ulash sahifasi (15 daqiqa amal qiladi):\n$origin/connect.php?code=".rawurlencode($secret)."\n\nHavolani boshqalarga yubormang.";
        case '/disconnect':
            $service=trim($arg); need(in_array($service,['freelancer','contra'],true),'Masalan: /disconnect freelancer',400);
            $legacy=($user===(int)($cfg['telegram_users'][0]??0))&&($service==='freelancer'?!empty($cfg['freelancer_oauth_token']):!empty($cfg['contra_oauth_access_token']));
            if($legacy) saveUserConnection($user,$service,['disabled'=>true],$cfg);
            else run('DELETE FROM user_connections WHERE telegram_id=? AND service=?',[$user,$service]);
            if($service==='contra') run('DELETE FROM user_oauth_flows WHERE telegram_id=?',[$user]);
            return ucfirst($service).' akkaunti shu Telegram hisobidan uzildi.';
    }
    return 'Buyruqlar uchun /help.';
}
function telegramAdminPanel(array $cfg): array {
    $build=one("SELECT COUNT(*) AS total, COUNT(CASE WHEN state IN ('built','delivered') THEN 1 END) AS done FROM projects");
    $approvals=one("SELECT COUNT(*) AS total FROM approvals WHERE status='pending'")['total'];
    $running=one("SELECT COUNT(*) AS total FROM tasks WHERE status IN ('queued','running','dispatching','waiting')")['total'];
    $ledger=array_column(rows('SELECT direction,SUM(amount) AS total FROM ledger GROUP BY direction'),'total','direction');
    $state=setting('paused')==='1'?'to‘xtatilgan':(online()?'ishlamoqda':'ishchi jarayon kutilmoqda');
    $provider=['gemini'=>'Gemini','claude'=>'Claude'][$cfg['ai_provider']??'openai']??'OpenAI';
    $text="NUQTA · Boshqaruv paneli\nTizim: $state\nSun’iy intellekt: $provider\nFaol loyihalar: ".($build['total']-$build['done'])."\nYakunlangan: {$build['done']}\nFaol vazifalar: $running\nKutilayotgan tasdiqlar: $approvals\nDaromad: ".($ledger['income']??0)." so‘m\nXarajat: ".($ledger['expense']??0).' so‘m';
    if(!empty($cfg['origin'])) $text.="\n\nVeb panel: {$cfg['origin']}";
    return ['text'=>$text,'link_preview_options'=>['is_disabled'=>true],'reply_markup'=>[
        'keyboard'=>array_map(fn($row)=>array_map(fn($label)=>['text'=>$label],array_keys($row)),BOT_ADMIN_BUTTONS),
        'resize_keyboard'=>true,
    ]];
}
function telegramLabel(string $value): string {
    return match($value) {
        'new'=>'Yangi', 'analyzed'=>'Tahlil tayyor', 'approved'=>'Tasdiqlangan', 'built'=>'ZIP tayyor', 'delivered'=>'Yetkazilgan',
        'pending'=>'Tasdiq kutilmoqda', 'queued'=>'Navbatda', 'running'=>'Bajarilmoqda', 'dispatching'=>'Yuborilmoqda', 'waiting'=>'Natija kutilmoqda',
        'done','completed'=>'Yakunlangan', 'failed'=>'Xato', 'interrupted','cancelled'=>'To‘xtatilgan', 'rejected'=>'Rad etilgan', 'superseded'=>'Eskirgan',
        'analyze'=>'Tahlil', 'build'=>'Yig‘ish', 'github'=>'GitHub’ga yuklash', 'deploy'=>'Joylashtirish',
        'proposal'=>'Taklif', 'contract'=>'Shartnoma', 'payment'=>'To‘lov', 'delivery'=>'Yetkazish',
        default=>$value,
    };
}
function notify(array $cfg): void {
    foreach(rows('SELECT id FROM telegram_users WHERE active=1 ORDER BY id') as $registered) {
        $user=(int)$registered['id'];
        $key="notice:$user"; $last=setting($key);
        if($last===null) continue;
        // One user's failure must not stop notices for everyone else or abort the cron run.
        try {
            foreach(rows('SELECT id,message,archive,digest FROM notices WHERE id>? AND (recipient IS NULL OR recipient=?) ORDER BY id LIMIT 4',[(int)$last,$user]) as $n) {
                $message=preg_replace_callback('/^(#[0-9]+) · ([a-z]+) · ([a-z]+)\n/u',
                    fn($m)=>$m[1].' · '.telegramLabel($m[2]).' · '.telegramLabel($m[3])."\n",$n['message']);
                try { sendText($cfg,$user,$message??$n['message']); }
                catch(TelegramFault $e) {
                    if($e->telegramCode===403) { telegramUserGone($user,$e); continue 2; }
                    if($e->telegramCode!==400) throw $e;
                    audit('worker','notice_skipped',null,"$user #{$n['id']}: ".$e->getMessage());
                    settingput($key,(string)$n['id']); continue;
                }
                if($n['archive']) {
                    try { sendZip($cfg,$user,$n['archive'],$n['digest']); }
                    catch(Fault $e) { safeSend($cfg,$user,'ZIP avtomatik yuborilmadi. /files orqali qayta urining.'); }
                }
                settingput($key,(string)$n['id']);
            }
        } catch(Fault $e) {
            audit('worker','notify_failed',null,"$user: ".$e->getMessage());
        }
    }
}
function online(): bool { return time()-(int)setting('heartbeat')<600; }
function metrics(): array {
    $free=disk_free_space(__DIR__); $total=disk_total_space(__DIR__);
    return ['cpu'=>null,'ram'=>null,'ram_mb'=>null,'disk'=>$total?round(100*(1-$free/$total),1):null,'disk_free_mb'=>$free===false?null:(int)floor($free/1048576)];
}

