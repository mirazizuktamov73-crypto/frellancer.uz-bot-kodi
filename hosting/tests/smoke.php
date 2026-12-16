<?php
declare(strict_types=1);
require __DIR__.'/../private/telegram.php';
function check(bool $value,string $name): void {
    if(!$value) throw new RuntimeException("Failed: $name"); echo "$name\n";
}
function rejects(callable $fn,string $label): void {
    try { $fn(); } catch(Fault $e) { check(true,$label); return; }
    check(false,$label);
}
$id=addJob('Test project','Build an offline web page','web','qa');
rejects(fn()=>queueProject($id,'build','qa'),'Build requires proposal approval');
$job=queueProject($id,'analyze','qa'); check($job>0,'Analysis queued');
tick([]);
check(one('SELECT status FROM tasks WHERE id=?',[$job])['status']==='failed','Missing OpenAI is recorded as failed');
$a=['estimate'=>['hours_min'=>1,'hours_max'=>2,'uzs_min'=>123,'uzs_max'=>456,'assumptions'=>[]],
    'proposal'=>['uz'=>'Taklif','ru'=>'Предложение','en'=>'Proposal']];
run("UPDATE projects SET state='analyzed',analysis=? WHERE id=?",[enc($a),$id]);
$ai=askApproval($id,['action'=>'proposal','language'=>'uz'],'qa',[]);
check(decide($ai,'approve','qa')==='approved','Explicit proposal approval');
$tid=queueProject($id,'build','qa'); check($tid>0,'Build queued');
rejects(fn()=>askApproval($id,['action'=>'github'],'qa',[]),'Busy project prevents competing approval');
$manifest=['files'=>[['path'=>'README.md','content'=>'# Test'],['path'=>'index.html','content'=>'<!doctype html>']]];
check(count(normalizeManifest($manifest))===2,'Safe manifest accepted');
rejects(fn()=>normalizeManifest(['files'=>[['path'=>'README.md','content'=>'# Test'],['path'=>'../test','content'=>'blocked']]]),'Traversal rejected');
rejects(fn()=>normalizeManifest(['files'=>[['path'=>'README.md','content'=>'# Test'],['path'=>'.github/workflows/test.yml','content'=>'blocked']]]),'Generated workflow rejected');
$nonce=str_repeat('a',40);
run("UPDATE tasks SET status='waiting' WHERE id=?",[$tid]);
run('INSERT INTO runner_jobs(task,attempt,nonce,manifest,expires) VALUES(?,?,?,?,?)',[$tid,1,$nonce,enc($manifest),time()+60]);
rejects(fn()=>runnerTake($tid,str_repeat('b',40),109834),'Wrong nonce rejected');
check(runnerTake($tid,$nonce,109834)['kind']==='web','Runner claims signed snapshot');
rejects(fn()=>runnerTake($tid,$nonce,109835),'Different runner ID rejected');
$zipPath=__DIR__.'/../private/data/test-fixture.zip';
$zip=new ZipArchive(); $zip->open($zipPath,ZipArchive::CREATE|ZipArchive::OVERWRITE);
$zip->addFromString('README.md','# Test'); $zip->addFromString('index.html','tampered'); $zip->addFromString('test-log.txt','passed'); $zip->close();
rejects(fn()=>runnerFinish($tid,$nonce,109834,$zipPath),'Modified source in result rejected');
$zip->open($zipPath,ZipArchive::CREATE|ZipArchive::OVERWRITE);
$zip->addFromString('README.md','# Test'); $zip->addFromString('index.html','<!doctype html>'); $zip->addFromString('test-log.txt','passed'); $zip->close();
$result=runnerFinish($tid,$nonce,109834,$zipPath);
check(is_file(artifact($result['archive'],$result['digest']))&&project($id)['state']==='built','Valid ZIP is stored and hashed');
$pub=askApproval($id,['action'=>'github'],'qa',[]);
check(!busy($id),'GitHub publish waits for approval');
decide($pub,'approve','qa'); check(busy($id),'Approval queues GitHub publish');
control(true,'qa');
rejects(fn()=>runnerTake($tid,$nonce,109834),'Emergency stop rejects runner callback');
check(one('SELECT status FROM approvals WHERE id=?',[$pub])['status']==='cancelled','Emergency stop cancels queued publish');
check(str_contains((string)botCommand([],'/start','','qa',777),'/resume')&&setting('paused')==='1','/start keeps emergency stop');
control(false,'qa');
require_once __DIR__.'/../private/freelancer.php';
$fl=fn(int $id,string $title,string $code,array $budget)=>['id'=>$id,'title'=>$title,'seo_url'=>"qa/p$id",'description'=>'x','currency'=>['code'=>$code],'budget'=>$budget];
check(freelancerProject($fl(1,'Need a bot in Telegram','USD',['minimum'=>50]))['kind']==='telegram','Telegram phrasing matched');
check(freelancerProject($fl(2,'Logo design','USD',['minimum'=>50]))===null,'Unrelated job skipped');
check(freelancerProject($fl(3,'WordPress website','USD',['minimum'=>20]))['auto_analyze']===false,'USD 20 not auto-analyzed');
check(freelancerProject($fl(4,'Landing page','INR',['minimum'=>5000]))['auto_analyze']===false,'Non-USD not auto-analyzed');
$batch=[$fl(5,'Shop website','USD',['minimum'=>30,'maximum'=>100]),$fl(6,'Telegram bot','EUR',['minimum'=>90])];
check(importFreelancerProjects($batch)===2&&importFreelancerProjects($batch)===0,'Freelancer duplicates skipped');
check(one("SELECT count(*) AS n FROM tasks t JOIN projects p ON p.id=t.project WHERE p.source_id LIKE 'freelancer.com:%' AND t.action='analyze'")['n']===1,'Only USD > 20 queued for analysis');
check(!function_exists('pollContra')&&!str_contains((string)file_get_contents(__DIR__.'/../private/worker.php'),'contra'),'Contra removed from worker');
$_SERVER['REMOTE_ADDR']='192.0.2.1';
for($i=0;$i<10;$i++) loginFailed();
check(loginBlocked(),'Login blocked after 10 failures'); loginOk(); check(!loginBlocked(),'Login unblocked after success');
echo "PHP smoke complete\n";
