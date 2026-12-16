<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/core.php';

db();
$base=__DIR__.'/data';
$folder=$base.'/backups'; if(!is_dir($folder)) mkdir($folder,0700);
$today=today(); $destination=$folder."/$today";
if(is_dir($destination)) exit(0);
$staging=$folder.'/.pending-'.bin2hex(random_bytes(8)); mkdir($staging,0700);
$files=[];
try {
    run('VACUUM INTO ?',[$staging.'/nuqta.sqlite3']);
    $snap=new PDO('sqlite:'.$staging.'/nuqta.sqlite3');
    foreach($snap->query('SELECT archive,digest FROM projects WHERE archive IS NOT NULL') as $p) {
        $src=artifact($p['archive'],$p['digest']); $out=$staging.'/'.$p['archive'];
        need(copy($src,$out),'ZIP zaxiralanmadi.'); $files[]=$out;
    }
    need(rename($staging,$destination),'Snapshot saqlanmadi.');
} finally {
    if(is_dir($staging)) {foreach($files as $f) unlink($f); if(is_file($staging.'/nuqta.sqlite3')) unlink($staging.'/nuqta.sqlite3'); rmdir($staging);}
}
$old=glob($folder.'/????-??-??',GLOB_ONLYDIR); rsort($old);
foreach(array_slice($old,3) as $outdated) {
    if(is_link($outdated)) continue;
    foreach(glob($outdated.'/*') as $f) if(is_file($f)) unlink($f);
    rmdir($outdated);
}
echo 'NUQTA snapshot '.$today."\n";
