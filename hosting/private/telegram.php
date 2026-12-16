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
    if(!is_int($user)||($chat['type']??'')!=='private'||($chat['id']??0)!==$user||!is_string($str)) return;
    $admin=in_array($user,$cfg['telegram_users']??[],true);
    $str=trim($str);
    if(!$admin) { publicBot($cfg,$update,$user,$str); return; }
    $buttons=array_merge(...BOT_ADMIN_BUTTONS);
    $str=$buttons[$str]??$str;
    if(!str_starts_with($str,'/')) return;
    $updateId=$update['update_id']??null; if(!is_int($updateId)) return;
    $accept=tx(function() use($updateId) {
        run("DELETE FROM telegram_updates WHERE created<datetime('now','-2 days')");
        return run('INSERT OR IGNORE INTO telegram_updates(id) VALUES(?)',[$updateId])->rowCount()===1;
    });
    if(!$accept) return;
    [$head,$args]=array_pad(preg_split('/\s+/',trim($str),2),2,''); $cmd=explode('@',$head,2)[0];
    $actor='telegram:'.$user;
    try {
        $msg=botCommand($cfg,$cmd,$args,$actor,$user);
        if($msg!==null) sendText($cfg,$user,$msg);
    } catch(Fault $e) { sendText($cfg,$user,$e->getMessage()); }
}
// Anyone who is not in telegram_users can only subscribe to job alerts.
// They never reach botCommand(), so no approvals, money, files or /stop of NUQTA.
const PUBLIC_HELP="NUQTA · Freelancer ish e’lonlari\nSayt va Telegram bot bo‘yicha yangi ishlar (sarlavha, budjet, havola) shu yerga keladi.\n/start — obuna bo‘lish\n/stop — obunani bekor qilish\n/help — yordam";
function publicBot(array $cfg,array $update,int $user,string $str): void {
    if(!str_starts_with($str,'/')) return;
    $updateId=$update['update_id']??null; if(!is_int($updateId)) return;
    $cmd=explode('@',preg_split('/\s+/',$str,2)[0],2)[0];
    $reply=tx(function() use($updateId,$cmd,$user) {
        run("DELETE FROM telegram_updates WHERE created<datetime('now','-2 days')");
        if(run('INSERT OR IGNORE INTO telegram_updates(id) VALUES(?)',[$updateId])->rowCount()!==1) return null;
        if($cmd==='/start') {
            $fresh=run('INSERT OR IGNORE INTO subscribers(chat,last) VALUES(?,?)',
                [$user,(int)one('SELECT coalesce(max(id),0) AS n FROM public_notices')['n']])->rowCount()===1;
            if($fresh) audit('telegram','subscriber_added');
            return "Obuna yoqildi. Yangi mos ishlar shu chatga keladi.\n\n".PUBLIC_HELP;
        }
        if($cmd==='/stop') {
            if(run('DELETE FROM subscribers WHERE chat=?',[$user])->rowCount()===1) audit('telegram','subscriber_removed');
            return 'Obuna bekor qilindi. Qayta yoqish uchun /start.';
        }
        return PUBLIC_HELP;
    });
    if($reply!==null) sendText($cfg,$user,$reply);
}
function notifySubscribers(array $cfg): void {
    // Stay inside one cron minute: at most ~300 messages or 35 seconds per run.
    // Anything left is sent on the next run, since each subscriber keeps a pointer.
    $deadline=microtime(true)+35; $budget=300;
    run("DELETE FROM public_notices WHERE created<datetime('now','-7 days')");
    foreach(rows('SELECT chat,last FROM subscribers ORDER BY chat') as $s) {
        foreach(rows('SELECT id,message FROM public_notices WHERE id>? ORDER BY id LIMIT 10',[(int)$s['last']]) as $n) {
            if($budget--<=0||microtime(true)>$deadline) return;
            try { sendText($cfg,(int)$s['chat'],$n['message']); }
            catch(Fault $e) {
                // 403: the person blocked the bot or deleted the chat.
                if(str_contains($e->getMessage(),'HTTP 403')) { run('DELETE FROM subscribers WHERE chat=?',[(int)$s['chat']]); continue 2; }
                audit('telegram','subscriber_notify_failed',null,$e->getMessage()); return;
            }
            run('UPDATE subscribers SET last=? WHERE chat=?',[(int)$n['id'],(int)$s['chat']]);
        }
    }
}
function botCommand(array $cfg,string $cmd,string $arg,string $actor,int $user): ?string {
    $id=(int)$arg; $help="NUQTA\n/admin — boshqaruv paneli\n/jobs · /projects · /new web | Sarlavha | Tavsif\n/analyze 1 · /status 1 · /response 1 uz · /build 1\n/approve · /approve 1 · /reject 1 · /complete 1\n/request 1 proposal uz · /request 1 github main\n/request 1 contract tafsilot · /request 1 payment tafsilot · /request 1 delivery tafsilot\n/files 1 · /deploy 1\n/income 1000 Izoh · /expenses 500 Izoh · /server · /errors · /stop · /resume";
    switch($cmd) {
        case '/start':
            // /start only subscribes this user to notices. It must never undo an
            // emergency /stop; resuming stays an explicit /resume.
            tx(function() use($user) {
                if(setting("notice:$user")===null)
                    settingput("notice:$user",(string)one('SELECT coalesce(max(id),0) AS n FROM notices')['n']);
            });
            return setting('paused')==='1' ? "NUQTA hozir to‘xtatilgan. Qayta yoqish uchun /resume yuboring.\n\n".$help : $help;
        case '/help': return $help;
        case '/admin':
            $panel=telegramAdminPanel($cfg);
            tg($cfg,'sendMessage',['chat_id'=>$user]+$panel);
            return null;
        case '/errors':
            $items=rows("SELECT id,project,action,detail FROM tasks WHERE status='failed' ORDER BY id DESC LIMIT 3");
            return $items ? implode("\n\n",array_map(fn($item)=>"#{$item['id']} · loyiha #{$item['project']} · ".telegramLabel($item['action'])."\n".mbSafe($item['detail'],850,true),$items)) : 'Vazifalarda xato yo‘q.';
        case '/jobs':
        case '/projects':
            $filter=$cmd==='/jobs'?"WHERE state IN ('new','analyzed')":'';
            $page=max(1,min($id,1000000)); $records=rows("SELECT id,title,state FROM projects $filter ORDER BY id DESC LIMIT 16 OFFSET ?",[($page-1)*15]);
            $out=array_map(fn($p)=>"#{$p['id']} · {$p['title']} · ".telegramLabel($p['state']),array_slice($records,0,15));
            if(count($records)>15) $out[]=$cmd.' '.($page+1);
            return $out?implode("\n",$out):'Loyiha yo‘q.';
        case '/new':
            [$kind,$title,$desc]=array_pad(explode('|',$arg,3),3,'');
            return 'Loyiha #'.addJob($title,$desc,trim($kind),$actor);
        case '/analyze':
        case '/build':
            return 'Navbat #'.queueProject($id,substr($cmd,1),$actor);
        case '/status':
            $p=project($id); $out="#$id {$p['title']} · ".telegramLabel($p['state']);
            foreach(rows('SELECT action,status,detail FROM tasks WHERE project=? ORDER BY id DESC LIMIT 3',[$id]) as $t) $out.="\n".telegramLabel($t['action']).' · '.telegramLabel($t['status']).' · '.mbSafe($t['detail'],850,true);
            if($p['analysis']) { $e=dec($p['analysis'])['estimate']; $out.="\n{$e['hours_min']}–{$e['hours_max']} soat · {$e['uzs_min']}–{$e['uzs_max']} so‘m"; }
            return $out;
        case '/response':
            $lang=explode(' ',$arg,2)[1]??'uz'; $p=project($id);
            need($p['analysis']!==null&&in_array($lang,['uz','ru','en'],true),'Tahlil yoki til mavjud emas.');
            $a=dec($p['analysis']); return $a['proposal'][$lang]."\n\n".$a['response'][$lang];
        case '/request':
            [$pid,$action,$value]=array_pad(preg_split('/\s+/',trim($arg),3),3,'');
            $aid=askApproval((int)$pid,['action'=>$action,'note'=>$value,'branch'=>$value?:'main','language'=>$value?:'uz'],$actor,$cfg);
            return 'Tasdiq #'.$aid."\n".one('SELECT payload FROM approvals WHERE id=?',[$aid])['payload'];
        case '/approve':
            if($arg==='') {
                $out=array_map(fn($a)=>"#{$a['id']} · loyiha #{$a['project']} · ".telegramLabel($a['action'])."\n".mbSafe($a['payload'],1800),
                    rows("SELECT * FROM approvals WHERE status='pending' ORDER BY id LIMIT 7"));
                return implode("\n\n",$out)?:'Tasdiq kutilmayapti.';
            }
            return telegramLabel(decide($id,'approve',$actor));
        case '/reject':
        case '/complete':
            return telegramLabel(decide($id,substr($cmd,1),$actor));
        case '/files':
            $p=project($id); sendZip($cfg,$user,(string)$p['archive'],(string)$p['digest']); return null;
        case '/deploy':
            return 'Tasdiq #'.askApproval($id,['action'=>'deploy'],$actor,$cfg);
        case '/income':
        case '/expenses':
            $kind=$cmd==='/income'?'income':'expense';
            if($arg!=='') { [$amount,$note]=array_pad(preg_split('/\s+/',trim($arg),2),2,''); money(['direction'=>$kind,'amount'=>(int)$amount,'note'=>$note],$actor); }
            return one('SELECT coalesce(sum(amount),0) AS total FROM ledger WHERE direction=?',[$kind])['total'].' so‘m';
        case '/server':
            $m=metrics(); return 'Disk bo‘sh: '.$m['disk_free_mb'].' MB. Cron: '.(online()?'faol':'kutilmoqda').'. Hosting CPU/RAM ko‘rsatkichlari ispmanager’da.';
        case '/stop':
        case '/resume':
            control($cmd==='/stop',$actor); return $cmd==='/stop'?'NUQTA to‘xtatildi.':'NUQTA qayta yoqildi.';
    }
    return 'Buyruqlar uchun /help.';
}
function telegramAdminPanel(array $cfg): array {
    $build=one("SELECT COUNT(*) AS total, COUNT(CASE WHEN state IN ('built','delivered') THEN 1 END) AS done FROM projects");
    $approvals=one("SELECT COUNT(*) AS total FROM approvals WHERE status='pending'")['total'];
    $running=one("SELECT COUNT(*) AS total FROM tasks WHERE status IN ('queued','running','dispatching','waiting')")['total'];
    $ledger=array_column(rows('SELECT direction,SUM(amount) AS total FROM ledger GROUP BY direction'),'total','direction');
    $state=setting('paused')==='1'?'to‘xtatilgan':(online()?'ishlamoqda':'ishchi jarayon kutilmoqda');
    $provider=($cfg['ai_provider']??'openai')==='gemini'?'Gemini':'OpenAI';
    $text="NUQTA · Boshqaruv paneli\nTizim: $state\nSun’iy intellekt: $provider\nFaol loyihalar: ".($build['total']-$build['done'])."\nYakunlangan: {$build['done']}\nFaol vazifalar: $running\nKutilayotgan tasdiqlar: $approvals\nObunachilar: ".one('SELECT count(*) AS n FROM subscribers')['n']."\nDaromad: ".($ledger['income']??0)." so‘m\nXarajat: ".($ledger['expense']??0).' so‘m';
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
    foreach($cfg['telegram_users']??[] as $user) {
        $key="notice:$user"; $last=setting($key);
        if($last===null) continue;
        // One user's Telegram error must not block the others; their unsent
        // notices stay queued and are retried on the next cron run.
        try { notifyUser($cfg,(int)$user,$key,(int)$last); }
        catch(Throwable $e) { audit('telegram','notify_failed',null,'user '.(int)$user.': '.($e instanceof Fault?$e->getMessage():get_class($e))); }
    }
}
function notifyUser(array $cfg,int $user,string $key,int $last): void {
    foreach(rows('SELECT id,message,archive,digest FROM notices WHERE id>? ORDER BY id LIMIT 20',[$last]) as $n) {
        $message=preg_replace_callback('/^(#[0-9]+) · ([a-z]+) · ([a-z]+)\n/u',
            fn($m)=>$m[1].' · '.telegramLabel($m[2]).' · '.telegramLabel($m[3])."\n",$n['message']);
        sendText($cfg,$user,$message??$n['message']);
        if($n['archive']) {
            try { sendZip($cfg,$user,$n['archive'],$n['digest']); }
            catch(Fault $e) { sendText($cfg,$user,'ZIP avtomatik yuborilmadi. /files orqali qayta urining.'); }
        }
        settingput($key,(string)$n['id']);
    }
}
function online(): bool { return time()-(int)setting('heartbeat')<600; }
function metrics(): array {
    $free=disk_free_space(__DIR__); $total=disk_total_space(__DIR__);
    return ['cpu'=>null,'ram'=>null,'ram_mb'=>null,'disk'=>$total?round(100*(1-$free/$total),1):null,'disk_free_mb'=>$free===false?null:(int)floor($free/1048576)];
}
