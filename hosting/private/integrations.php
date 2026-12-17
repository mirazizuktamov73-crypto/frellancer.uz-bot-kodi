<?php
declare(strict_types=1);
require_once __DIR__.'/core.php';

function http(string $method,string $url,array $headers=[],mixed $body=null,int $timeout=60): array {
    need(extension_loaded('curl'),'PHP curl extension kerak.',503);
    $c=curl_init($url); $headers[]='User-Agent: NUQTA-Hosting/1.0'; $buf=''; $responseHeaders=[];
    curl_setopt_array($c,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT=>12,CURLOPT_TIMEOUT=>$timeout,
        CURLOPT_WRITEFUNCTION=>function($c,string $s) use(&$buf) {
            if(strlen($buf)+strlen($s)>3000000) return 0;
            $buf.=$s; return strlen($s);
        }, CURLOPT_HEADERFUNCTION=>function($c,string $h) use(&$responseHeaders) {
            if(str_contains($h,':')) { [$k,$v]=explode(':',$h,2); $responseHeaders[strtolower($k)]=trim($v); }
            return strlen($h);
        }]);
    if($body!==null) curl_setopt($c,CURLOPT_POSTFIELDS,$body);
    $result=curl_exec($c); $status=(int)curl_getinfo($c,CURLINFO_RESPONSE_CODE);
    need($result!==false,'Tashqi xizmatga HTTPS ulanishida xato.',502);
    return [$status,$buf,$responseHeaders];
}
function gh(array $cfg,string $method,string $endpoint,?array $body=null,bool $missing=false, string $key='github_token'): ?array {
    need(!empty($cfg[$key]),"GitHub token sozlanmagan.");
    $headers=['Authorization: Bearer '.$cfg[$key], 'Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2026-03-10'];
    if($body!==null) $headers[]='Content-Type: application/json';
    [$status,$response]=http($method,'https://api.github.com/'.$endpoint,$headers,$body===null?null:enc($body));
    if($missing&&$status===404) return null;
    need($status>=200&&$status<300,"GitHub HTTP $status",502);
    return $response===''?[]:dec($response);
}
function validRepo(string $repo): bool { return (bool)preg_match('/^[A-Za-z0-9-]+\/[A-Za-z0-9_.-]+$/D',$repo); }
class TelegramFault extends Fault {
    public function __construct(string $message, public int $telegramCode) { parent::__construct($message,502); }
}
function tg(array $cfg,string $action,array $body): mixed {
    need(!empty($cfg['telegram_token']),'Telegram token sozlanmagan.');
    $headers=[];
    if($action!=='sendDocument') { $headers[]='Content-Type: application/json'; $body=enc($body); }
    $transport=$GLOBALS['nuqta_telegram_transport']??null;
    [$code,$raw]=is_callable($transport) ? $transport($action,$body)
        : http('POST','https://api.telegram.org/bot'.$cfg['telegram_token'].'/'.$action,$headers,$body);
    try { $x=dec((string)$raw); } catch(JsonException $e) { $x=null; }
    if(!($code>=200&&$code<300&&is_array($x)&&!empty($x['ok']))) throw new TelegramFault("Telegram HTTP $code",(int)$code);
    return $x['result'];
}
// Never lets a Telegram delivery failure escape: the webhook must still answer 200,
// otherwise Telegram keeps re-sending the same update and the bot looks frozen.
function safeSend(array $cfg,int $user,string $text): void {
    try { sendText($cfg,$user,$text); }
    catch(TelegramFault $e) { if($e->telegramCode===403) telegramUserGone($user,$e); else error_log('NUQTA telegram send '.$e->getMessage()); }
    catch(Fault $e) { error_log('NUQTA telegram send '.$e->getMessage()); }
}
// 403 means the user blocked the bot or deleted the account. /start re-activates them.
function telegramUserGone(int $user,TelegramFault $e): void {
    run('UPDATE telegram_users SET active=0 WHERE id=?',[$user]);
    audit('worker','telegram_user_inactive',null,"$user: ".$e->getMessage());
}
function sendText(array $cfg,int $user,string $text): void {
    $characters=preg_split('//u',$text,-1,PREG_SPLIT_NO_EMPTY);
    if(!$characters) return;
    foreach(array_chunk($characters,1600) as $chunk) tg($cfg,'sendMessage',['chat_id'=>$user,'text'=>implode('',$chunk)]);
}
function sendZip(array $cfg,int $user,string $archive,string $digest): void {
    $path=artifact($archive,$digest);
    tg($cfg,'sendDocument',['chat_id'=>$user,'document'=>new CURLFile($path,'application/zip',$archive)]);
}
function ai(array $cfg,string $kind,string $prompt,array $context,int $max): array {
    $provider=$cfg['ai_provider']??'openai';
    if($provider==='claude') return claude($cfg,$kind,$prompt,$context,$max);
    if($provider==='gemini') return gemini($cfg,$kind,$prompt,$context,$max);
    $model=($kind==='Analysis')?($cfg['analysis_model']??'gpt-4o-mini'):($cfg['codex_model']??'gpt-5.3-codex');
    need(!empty($cfg['openai_key']) && isset(RATES[$model]),'OpenAI kaliti yoki model tarifi sozlanmagan.');
    [$rin,$rout]=RATES[$model]; $schema=dec(file_get_contents(__DIR__."/$kind.json"));
    $payload=['model'=>$model,'store'=>false,'service_tier'=>'default','instructions'=>$prompt,'input'=>enc($context),
        'max_output_tokens'=>$max,'text'=>['format'=>['type'=>'json_schema','strict'=>true,'name'=>$kind,'schema'=>$schema]]];
    if($model==='gpt-5.3-codex') $payload['reasoning']=['effort'=>'low'];
    $bytes=enc($payload); need(strlen($bytes)<105000,'AI so‘rovi juda katta.');
    $reserve=(int)ceil((strlen($bytes)+4096)*$rin+$max*$rout);
    $id=tx(function() use($model,$cfg,$reserve) {
        enabled(); $day=today(); $spent=(int)one('SELECT coalesce(sum(micro_usd),0) AS money FROM ai_usage WHERE day=?',[$day])['money'];
        need($spent+$reserve<=(int)($cfg['daily_limit']??2000000),'Kunlik AI xarajat limiti yetarli emas.');
        run('INSERT INTO ai_usage(day,model,micro_usd) VALUES(?,?,?)',[$day,$model,$reserve]); return (int)db()->lastInsertId();
    });
    [$code,$raw]=http('POST','https://api.openai.com/v1/responses',['Content-Type: application/json','Authorization: Bearer '.$cfg['openai_key']],$bytes,220);
    need($code>=200&&$code<300,"OpenAI HTTP $code. Xarajat zaxirasi saqlandi.",502);
    $a=dec($raw);
    if(isset($a['usage']['input_tokens'],$a['usage']['output_tokens'])) {
        $in=(int)$a['usage']['input_tokens']; $out=(int)$a['usage']['output_tokens'];
        run("UPDATE ai_usage SET status='settled',micro_usd=?,input_tokens=?,output_tokens=? WHERE id=?",[(int)ceil($in*$rin+$out*$rout),$in,$out,$id]);
    }
    need(($a['status']??'')==='completed','OpenAI javobi yakunlanmadi.');
    $text='';
    foreach($a['output']??[] as $node) foreach($node['content']??[] as $part) if(($part['type']??'')==='output_text') $text.=$part['text'];
    need($text!=='','OpenAI javobi rad etildi yoki bo‘sh.');
    return dec($text);
}
function claude(array $cfg,string $kind,string $prompt,array $context,int $max): array {
    $key=$cfg['claude_key']??'';
    need($key!=='','Claude API kaliti sozlanmagan.');
    $model=$cfg['claude_model']??'claude-opus-5-5';
    need(isset(RATES[$model]),'Claude modeli uchun tarif core.php faylida yo‘q.');
    [$rin,$rout]=RATES[$model]; $schema=dec(file_get_contents(__DIR__."/$kind.json"));
    // Adaptive thinking shares max_tokens with the answer, so leave headroom above the answer budget.
    $limit=$max+8000;
    $payload=enc([
        'model'=>$model,'max_tokens'=>$limit,'system'=>$prompt,
        'messages'=>[['role'=>'user','content'=>enc($context)]],
        'thinking'=>['type'=>'adaptive'],
        'output_config'=>['effort'=>$kind==='Analysis'?'low':'medium','format'=>['type'=>'json_schema','schema'=>$schema]],
        'fallbacks'=>'default',
    ]);
    need(strlen($payload)<105000,'AI so‘rovi juda katta.');
    $reserve=(int)ceil((strlen($payload)+4096)*$rin+$limit*$rout);
    $id=tx(function() use($model,$cfg,$reserve) {
        enabled(); $day=today(); $spent=(int)one('SELECT coalesce(sum(micro_usd),0) AS money FROM ai_usage WHERE day=?',[$day])['money'];
        need($spent+$reserve<=(int)($cfg['daily_limit']??2000000),'Kunlik AI xarajat limiti yetarli emas.');
        run('INSERT INTO ai_usage(day,model,micro_usd) VALUES(?,?,?)',[$day,$model,$reserve]); return (int)db()->lastInsertId();
    });
    [$code,$raw]=http('POST','https://api.anthropic.com/v1/messages',['Content-Type: application/json','x-api-key: '.$key,
        'anthropic-version: 2026-10-21','anthropic-beta: server-side-fallback-2026-07-01'],$payload,300);
    if($code<200||$code>=300) {
        $type=json_decode($raw,true)['error']['type']??'';
        $detail=is_string($type)&&preg_match('/^[a-z_]{3,40}$/D',$type)?" ($type)":'';
        throw new Fault("Claude HTTP $code$detail. Xarajat zaxirasi saqlandi.",502);
    }
    $a=dec($raw);
    if(isset($a['usage']['input_tokens'],$a['usage']['output_tokens'])) {
        $in=(int)$a['usage']['input_tokens']+(int)($a['usage']['cache_creation_input_tokens']??0)+(int)($a['usage']['cache_read_input_tokens']??0);
        $out=(int)$a['usage']['output_tokens'];
        run("UPDATE ai_usage SET status='settled',model=?,micro_usd=?,input_tokens=?,output_tokens=? WHERE id=?",
            [(string)($a['model']??$model),(int)ceil($in*$rin+$out*$rout),$in,$out,$id]);
    }
    $stop=$a['stop_reason']??'';
    need($stop!=='refusal','Claude so‘rovni rad etdi.');
    need($stop==='end_turn','Claude javobi yakunlanmadi ('.preg_replace('/[^a-z_]/','',(string)$stop).').');
    $text='';
    foreach($a['content']??[] as $block) if(($block['type']??'')==='text') $text.=$block['text']??'';
    need($text!=='','Claude javobi bo‘sh.');
    return dec($text);
}
function gemini(array $cfg,string $kind,string $prompt,array $context,int $max): array {
    $key=$cfg['gemini_key']??'';
    need($key!=='','Gemini API kaliti sozlanmagan.');
    $schema=dec(file_get_contents(__DIR__."/$kind.json"));
    $payload=enc([
        'systemInstruction'=>['parts'=>[['text'=>$prompt]]],
        'contents'=>[['role'=>'user','parts'=>[['text'=>enc($context)]]]],
        'generationConfig'=>['maxOutputTokens'=>$max,'responseMimeType'=>'application/json',
            'responseJsonSchema'=>$schema,'thinkingConfig'=>['thinkingLevel'=>'MINIMAL']],
    ]);
    need(strlen($payload)<105000,'AI so‘rovi juda katta.');
    // Reserve against the shared daily limit before calling either Gemini endpoint.
    // Use the higher rate and reserve one input token per byte as a conservative upper bound.
    $reserve=(int)ceil(strlen($payload)*0.30+$max*2.50);
    $usageId=tx(function() use($cfg,$reserve) {
        enabled(); $day=today(); $spent=(int)one('SELECT coalesce(sum(micro_usd),0) AS money FROM ai_usage WHERE day=?',[$day])['money'];
        need($spent+$reserve<=(int)($cfg['daily_limit']??2000000),'Kunlik AI xarajat limiti yetarli emas.');
        run("INSERT INTO ai_usage(day,model,micro_usd,status) VALUES(?,? ,?,'reserved')",[$day,'gemini-shared',$reserve]); return (int)db()->lastInsertId();
    });
    $failures=[];
    $chosenModel='';
    foreach(['gemini-3.5-flash-lite'=>'v1','gemini-3.1-flash-lite'=>'v1beta'] as $model=>$version) {
        enabled();
        try {
            [$status,$raw]=http('POST',"https://generativelanguage.googleapis.com/$version/models/$model:generateContent",
                ['Content-Type: application/json','x-goog-api-key: '.$key],$payload,90);
        } catch(Fault $e) {
            if($e->getMessage()!=='Tashqi xizmatga HTTPS ulanishida xato.') throw $e;
            $failures[]="$model $version HTTPS ulanishida xato";
            continue;
        }
        if($status===200) { $chosenModel=$model; break; }
        $error=json_decode($raw,true)['error']??[];
        $reason=$error['status']??'';
        $detail=is_string($reason)&&preg_match('/^[A-Z_]{3,32}$/D',$reason)?" ($reason)":'';
        if(preg_match('/high demand|overload|capacity/i',(string)($error['message']??''))) $detail.=' — xizmat yuklangan';
        elseif(preg_match('/country|location|region/i',(string)($error['message']??''))) $detail.=' — hudud cheklovi';
        $failures[]="$model $version HTTP $status$detail";
        if(!in_array($status,[404,429,500,502,503,504],true)) break;
    }
    need(($status??null)===200,'Gemini: '.implode(', ',$failures).'.',502);
    $result=dec($raw);
    if(isset($result['usageMetadata'])) {
        $usage=$result['usageMetadata'];
        $rates=$chosenModel==='gemini-3.1-flash-lite'?[0.25,1.50]:[0.30,2.50];
        $in=(int)($usage['promptTokenCount']??0); $out=(int)($usage['candidatesTokenCount']??0)+(int)($usage['thoughtsTokenCount']??0);
        run("UPDATE ai_usage SET model=?,status='settled',micro_usd=?,input_tokens=?,output_tokens=? WHERE id=?",
            [$chosenModel,(int)ceil($in*$rates[0]+$out*$rates[1]),$in,$out,$usageId]);
    }
    $candidate=$result['candidates'][0]??[];
    need(($candidate['finishReason']??'')==='STOP','Gemini javobi yakunlanmadi yoki bloklandi.');
    $text='';
    foreach($candidate['content']['parts']??[] as $part) if(empty($part['thought'])) $text.=$part['text']??'';
    need($text!=='','Gemini javobi bo‘sh.');
    return dec($text);
}
function normalizeManifest(array $manifest): array {
    $files=$manifest['files']??[];
    need(count($files)>=2&&count($files)<=80,'Fayllar soni yaroqsiz.');
    $paths=[]; $folded=[]; $size=0;
    foreach($files as $file) {
        $path=$file['path']??''; $content=$file['content']??null;
        need(is_string($path)&&is_string($content)&&strlen($content)<=180000&&strlen($path)<=480,'Fayl yaroqsiz.');
        $parts=explode('/',$path); need(count($parts)<=12,'Yo‘l chuqurligi oshdi.');
        foreach($parts as $part) {
            need((bool)preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,79}$/D',$part)&&!str_ends_with($part,'.')
                &&!preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/i',$part)
                &&!in_array(strtolower($part),['nuqta-ci','app-debug.apk','test-log.txt','secrets','credentials'],true),'Fayl yo‘li yaroqsiz.');
        }
        $key=strtolower($path);
        foreach($folded as $old) need($old!==$key&&!str_starts_with($key,$old.'/')&&!str_starts_with($old,$key.'/'),'Fayl yo‘llari to‘qnashdi.');
        need(!str_contains($content,"\0")&&!preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----|\b(?:sk-(?:proj-)?[A-Za-z0-9_-]{20,}|gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|[0-9]{6,14}:[A-Za-z0-9_-]{30,})/i',$content),'Faylda maxfiy qiymatga o‘xshash matn bor.');
        $folded[]=$key; $paths[$path]=$content; $size+=strlen($content);
    }
    need($size<=450000&&!empty(trim($paths['README.md']??'')),'README yoki manba hajmi yaroqsiz.'); return $paths;
}
function publish(array $cfg,array $p,array $payload): array {
    $owner=$cfg['github_owner']??''; need((bool)preg_match('/^[A-Za-z0-9-]+$/D',$owner),'GitHub egasi sozlanmagan.');
    $me=gh($cfg,'GET','user'); need(strcasecmp($me['login'],$owner)===0,'GitHub token egasi mos kelmadi.');
    $key=tx(function() { $id=setting('installation'); if(!$id){$id=bin2hex(random_bytes(8));settingput('installation',$id);} return $id; });
    $repo='nuqta-'.$key.'-'.$p['id']; $marker="NUQTA $key project ".$p['id']; $route="repos/$owner/$repo";
    $meta=gh($cfg,'GET',$route,null,true)??gh($cfg,'POST','user/repos',['name'=>$repo,'private'=>true,'auto_init'=>true,'description'=>$marker]);
    need(!empty($meta['private'])&&$meta['description']===$marker&&strcasecmp($meta['full_name'],"$owner/$repo")===0,'GitHub repozitoriysi mos kelmadi.');
    $path=artifact($payload['archive'],$payload['digest']); $zip=new ZipArchive();
    need($zip->open($path)===true,'ZIP ochilmadi.'); $tree=[];
    try {
        for($i=0;$i<$zip->numFiles;$i++) {
            $name=$zip->getNameIndex($i);
            if(in_array($name,['app-debug.apk','test-log.txt'],true)) continue;
            $tree[]=['path'=>$name,'type'=>'blob','mode'=>'100644','content'=>$zip->getFromIndex($i)];
        }
    } finally { $zip->close(); }
    $branch=$payload['branch']; $ref="heads/$branch";
    $old=gh($cfg,'GET',"$route/git/ref/$ref",null,true);
    $base=$old??gh($cfg,'GET',"$route/git/ref/heads/".rawurlencode($meta['default_branch']));
    $parent=$base['object']['sha']; $message='NUQTA artifact '.$payload['digest'];
    if($old&&gh($cfg,'GET',"$route/git/commits/$parent")['message']===$message) return [$meta['full_name'],$branch,$parent];
    $newTree=gh($cfg,'POST',"$route/git/trees",['tree'=>$tree])['sha'];
    $commit=gh($cfg,'POST',"$route/git/commits",['parents'=>[$parent],'message'=>$message,'tree'=>$newTree])['sha'];
    if($old) gh($cfg,'PATCH',"$route/git/refs/$ref",['sha'=>$commit,'force'=>false]);
    else gh($cfg,'POST',"$route/git/refs",['ref'=>"refs/$ref",'sha'=>$commit]);
    return [$meta['full_name'],$branch,$commit];
}
function deploy(array $cfg,array $p): string {
    $target=[$cfg['deploy_repo']??'', $cfg['deploy_workflow']??'', $cfg['deploy_ref']??''];
    need($target===$p['target']&&validRepo($target[0])&&(bool)preg_match('/^[A-Za-z0-9_.-]+\.ya?ml$/D',$target[1]),'Deploy sozlamasi tasdiqdan so‘ng o‘zgargan.');
    artifact($p['archive'],$p['digest']);
    $result=gh($cfg,'POST',"repos/$target[0]/actions/workflows/$target[1]/dispatches",
        ['ref'=>$target[2],'inputs'=>['project_repo'=>$p['repo'],'project_commit'=>$p['commit'],'archive_sha256'=>$p['digest']]]);
    return 'GitHub deploy workflow yuborildi'.(!empty($result['workflow_run_id'])?' · Run '.$result['workflow_run_id']:'');
}

