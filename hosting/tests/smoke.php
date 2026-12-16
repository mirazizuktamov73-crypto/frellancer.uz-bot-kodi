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
echo "PHP smoke complete\n";
