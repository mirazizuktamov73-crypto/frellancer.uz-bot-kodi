<?php
declare(strict_types=1);
// Run only in an empty test copy of the package: it creates private/data/nuqta.sqlite3.
require __DIR__.'/../private/telegram.php';
function check(bool $value,string $name): void {
    if(!$value) throw new RuntimeException("Failed: $name"); echo "$name\n";
}
$cfg=['telegram_token'=>'test','telegram_users'=>[1001]];
$sent=[]; $fail=[];
$GLOBALS['nuqta_telegram_transport']=function(string $action,mixed $body) use(&$sent,&$fail) {
    $chat=is_string($body)?dec($body)['chat_id']:$body['chat_id'];
    if(isset($fail[$chat])) return [$fail[$chat],'{"ok":false}'];
    $sent[]=[$chat,$action]; return [200,'{"ok":true,"result":{}}'];
};
foreach([1001,2002,3003] as $u) { registerTelegramUser($u); settingput("notice:$u",'0'); }
run('INSERT INTO notices(message) VALUES(?)',['Birinchi xabar']);

$fail=[1001=>403,2002=>502];
notify($cfg);
check(in_array([3003,'sendMessage'],$sent,true),'Other users still get notices when one fails');
check((int)one('SELECT active FROM telegram_users WHERE id=1001')['active']===0,'Blocked user (403) is deactivated');
check(setting('notice:2002')==='0','Temporary failure keeps the notice for retry');
check(setting('notice:3003')==='1','Delivered notice advances cursor');

$fail=[]; $sent=[];
notify($cfg);
check($sent===[[2002,'sendMessage']],'Retry delivers only to the user who missed it');

run('INSERT INTO notices(message) VALUES(?)',['Yaroqsiz xabar']);
$fail=[2002=>400];
notify($cfg);
check(setting('notice:2002')==='2','Rejected (400) notice is skipped, not retried forever');

$fail=[5005=>403];
bot($cfg,['update_id'=>1,'message'=>['from'=>['id'=>5005],'chat'=>['id'=>5005,'type'=>'private'],'text'=>'/help']]);
check(true,'Webhook survives send failure for unregistered user');
$fail=[3003=>500];
bot($cfg,['update_id'=>2,'message'=>['from'=>['id'=>3003],'chat'=>['id'=>3003,'type'=>'private'],'text'=>'/help']]);
check(true,'Webhook survives send failure for registered user');
$fail=[]; $sent=[];
bot($cfg,['update_id'=>3,'message'=>['from'=>['id'=>3003],'chat'=>['id'=>3003,'type'=>'private'],'text'=>'/start']]);
bot($cfg,['update_id'=>4,'message'=>['from'=>['id'=>1001],'chat'=>['id'=>1001,'type'=>'private'],'text'=>'/start']]);
check((int)one('SELECT active FROM telegram_users WHERE id=1001')['active']===1,'/start re-activates a user');
echo "Telegram failure tests complete\n";
