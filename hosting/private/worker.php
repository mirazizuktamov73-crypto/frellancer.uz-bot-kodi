<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/telegram.php';
require_once __DIR__.'/freelancer.php';
require_once __DIR__.'/contra.php';

$cfg=config();
if(empty($cfg['admin_password_hash'])) { fwrite(STDERR,"NUQTA config.php tayyorlanmagan.\n"); exit(1); }
db();
$lock=fopen(__DIR__.'/data/cron.lock','c');
if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) exit(0);
settingput('heartbeat',(string)time());
try {
    tx(function() {
        foreach(rows("SELECT * FROM tasks WHERE status='running'") as $t) finish($t,'interrupted','Cron oldingi safar yakunlanmagan. Tashqi natijani tekshiring.');
    });
    tick($cfg);
    pollFreelancer($cfg);
    pollContra($cfg);
    if(!empty($cfg['telegram_token']) && setting('paused')!=='1') notify($cfg);
    settingput('heartbeat',(string)time());
} catch(Throwable $e) {
    audit('worker','cron_failed',null,$e instanceof Fault ? $e->getMessage() : get_class($e));
    fwrite(STDERR,"NUQTA cron: audit jurnalini tekshiring.\n"); exit(1);
}
