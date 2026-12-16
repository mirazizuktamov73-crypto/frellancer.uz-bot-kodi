<?php
declare(strict_types=1);
require_once __DIR__.'/integrations.php';
require_once __DIR__.'/freelancer.php';

const CONTRA_MCP_URL='https://contra.com/mcp';

function contraUrl(string $url): bool {
    $parts=parse_url($url);
    return is_array($parts)&&($parts['scheme']??'')==='https'&&!empty($parts['host'])
        &&empty($parts['user'])&&empty($parts['pass']);
}
function contraTrustedUrl(string $url): bool {
    if(!contraUrl($url)) return false;
    $host=strtolower((string)parse_url($url,PHP_URL_HOST));
    return $host==='contra.com'||str_ends_with($host,'.contra.com');
}
function contraB64(string $bytes): string { return rtrim(strtr(base64_encode($bytes),'+/','-_'),'='); }
function contraSaveConfig(string $directory,array $cfg): void {
    $temp=tempnam($directory,'nuqta-contra-');
    need($temp!==false,'Yopiq sozlama faylini yaratib bo‘lmadi.');
    try {
        $body="<?php\ndeclare(strict_types=1);\nreturn ".var_export($cfg,true).";\n";
        need(chmod($temp,0600)&&file_put_contents($temp,$body)===strlen($body)
            &&rename($temp,$directory.'/config.php'),'Yopiq sozlama fayli saqlanmadi.');
    } finally { if(is_file($temp)) unlink($temp); }
    if(function_exists('opcache_invalidate')) opcache_invalidate($directory.'/config.php',true);
}
function contraJsonResponse(string $body,string $contentType=''): array {
    $candidates=[];
    if(str_contains(strtolower($contentType),'text/event-stream')||str_starts_with(ltrim($body),'event:')) {
        foreach(preg_split('/\R\R+/',trim($body))?:[] as $event) {
            $data=[];
            foreach(preg_split('/\R/',$event)?:[] as $line) if(str_starts_with($line,'data:')) $data[]=ltrim(substr($line,5));
            if($data) $candidates[]=implode("\n",$data);
        }
    } else $candidates[]=$body;
    foreach($candidates as $candidate) {
        try { $parsed=dec($candidate); if(is_array($parsed)) return $parsed; }
        catch(Throwable $ignored) {}
    }
    throw new Fault('Contra MCP JSON javobini o‘qib bo‘lmadi.',502);
}
function contraOAuthMetadata(): array {
    $probe=['jsonrpc'=>'2.0','id'=>1,'method'=>'initialize','params'=>[
        'protocolVersion'=>'2025-03-26','capabilities'=>[],'clientInfo'=>['name'=>'NUQTA','version'=>'1.0']]];
    [$status,$body,$headers]=http('POST',CONTRA_MCP_URL,['Accept: application/json, text/event-stream','Content-Type: application/json'],enc($probe),20);
    need($status===401,'Contra MCP kirish oynasini qaytarmadi. HTTP '.$status.'.',502);
    $challenge=$headers['www-authenticate']??'';
    $resourceUrl='';
    if(preg_match('/resource_metadata="?([^", ]+)/i',$challenge,$m)) $resourceUrl=rtrim($m[1],'"');
    $requestedScope='';
    if(preg_match('/scope="?([^", ]+)/i',$challenge,$m)) $requestedScope=rtrim($m[1],'"');
    $resourceCandidates=$resourceUrl!==''?[$resourceUrl]:[
        'https://contra.com/.well-known/oauth-protected-resource/mcp',
        'https://contra.com/.well-known/oauth-protected-resource'];
    $resource=[];
    foreach($resourceCandidates as $url) {
        if(!contraTrustedUrl($url)) continue;
        [$code,$raw]=http('GET',$url,['Accept: application/json'],null,20);
        if($code===200) { try { $resource=dec($raw); if(is_array($resource)) break; } catch(Throwable $ignored) {} }
    }
    need(!empty($resource['authorization_servers'])&&is_array($resource['authorization_servers']),
        'Contra OAuth manzili avtomatik aniqlanmadi. Ulanish bekor qilindi.');
    $issuer=(string)($resource['authorization_servers'][0]??'');
    need(contraTrustedUrl($issuer),'Contra OAuth server manzili yaroqsiz.');
    $parts=parse_url($issuer); $origin=$parts['scheme'].'://'.$parts['host'].(isset($parts['port'])?':'.$parts['port']:'');
    $path=rtrim($parts['path']??'','/');
    $metaUrls=[];
    if($path==='') $metaUrls[]=$origin.'/.well-known/oauth-authorization-server';
    else $metaUrls[]=$origin.'/.well-known/oauth-authorization-server'.$path;
    $metaUrls[]=$issuer.'/.well-known/openid-configuration';
    $oauth=[];
    foreach(array_unique($metaUrls) as $url) {
        [$code,$raw]=http('GET',$url,['Accept: application/json'],null,20);
        if($code===200) { try { $oauth=dec($raw); if(is_array($oauth)) break; } catch(Throwable $ignored) {} }
    }
    need(!empty($oauth['authorization_endpoint'])&&!empty($oauth['token_endpoint'])&&!empty($oauth['registration_endpoint']),
        'Contra OAuth serveri rasmiy avtomatik ro‘yxatdan o‘tishni taqdim etmadi.');
    foreach(['authorization_endpoint','token_endpoint','registration_endpoint'] as $key)
        need(contraTrustedUrl((string)$oauth[$key]),'Contra OAuth metama’lumoti yaroqsiz.');
    return ['resource'=>$resource,'oauth'=>$oauth,'issuer'=>(string)($oauth['issuer']??$issuer),'requested_scope'=>$requestedScope];
}
function contraStartOAuth(array $cfg,string $private,?int $telegramUser=null): string {
    $redirect=rtrim((string)$cfg['origin'],'/').'/connections.php?action=contra_callback';
    need(contraUrl($redirect),'NUQTA OAuth qaytish manzili yaroqsiz.');
    $discovery=contraOAuthMetadata(); $oauth=$discovery['oauth']; $resource=$discovery['resource'];
    $clientId=(string)($cfg['contra_oauth_client_id']??'');
    if($clientId==='') {
        $registration=['client_name'=>'NUQTA Telegram bot','redirect_uris'=>[$redirect],
            'grant_types'=>['authorization_code','refresh_token'],'response_types'=>['code'],
            'token_endpoint_auth_method'=>'none'];
        [$status,$body]=http('POST',$oauth['registration_endpoint'],['Accept: application/json','Content-Type: application/json'],enc($registration),20);
        need(in_array($status,[200,201],true),'Contra OAuth ilova ro‘yxatdan o‘tmadi. HTTP '.$status.'.',502);
        $client=dec($body); $clientId=(string)($client['client_id']??'');
        need($clientId!=='','Contra OAuth client_id qaytarmadi.',502);
        $cfg['contra_oauth_client_id']=$clientId;
        contraSaveConfig($private,$cfg);
    }
    $state=contraB64(random_bytes(32)); $verifier=contraB64(random_bytes(32));
    $scopes=$resource['scopes_supported']??[];
    if(!is_array($scopes)) $scopes=[];
    $scopes=array_values(array_filter($scopes,fn($scope)=>is_string($scope)
        &&preg_match('/read|profile|job|feed|opportunit/i',$scope)
        &&!preg_match('/write|apply|send|payment|invoice|create|delete|update|manage/i',$scope)));
    if(!$scopes&&$discovery['requested_scope']!=='') $scopes=preg_split('/\s+/',$discovery['requested_scope'])?:[];
    $pending=['state'=>$state,'verifier'=>$verifier,'redirect_uri'=>$redirect,'client_id'=>$clientId,
        'token_endpoint'=>$oauth['token_endpoint'],'issuer'=>$discovery['issuer'],
        'resource'=>(string)($resource['resource']??CONTRA_MCP_URL),'scope'=>implode(' ',array_slice($scopes,0,20)),
        'expires'=>time()+900];
    if($telegramUser!==null) {
        run('DELETE FROM user_oauth_flows WHERE expires<?',[time()]);
        run('INSERT INTO user_oauth_flows(state_hash,telegram_id,payload,expires) VALUES(?,?,?,?)',
            [hash('sha256',$state),$telegramUser,connectionSeal($cfg,$pending),$pending['expires']]);
    } else settingput('contra.oauth.pending',enc($pending));
    $query=['client_id'=>$clientId,'redirect_uri'=>$redirect,'response_type'=>'code',
        'code_challenge'=>contraB64(hash('sha256',$verifier,true)),'code_challenge_method'=>'S256','state'=>$state];
    if($pending['scope']!=='') $query['scope']=$pending['scope'];
    if($pending['resource']!=='') $query['resource']=$pending['resource'];
    return $oauth['authorization_endpoint'].'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
}
function contraFinishOAuth(array $query,array $cfg,string $private): string {
    $stateValue=$query['state']??'';
    if(is_string($stateValue)&&$stateValue!=='') {
        $flow=one('SELECT * FROM user_oauth_flows WHERE state_hash=?',[hash('sha256',$stateValue)]);
        if($flow!==null) {
            run('DELETE FROM user_oauth_flows WHERE state_hash=?',[$flow['state_hash']]);
            need((int)$flow['expires']>=time(),'Contra ulanish havolasi muddati tugagan. Botdan /connect ni qayta yuboring.',400);
            return contraFinishUserOAuth($query,$cfg,$flow);
        }
    }
    $raw=setting('contra.oauth.pending'); need($raw!==null,'Contra ulanish so‘rovi muddati tugagan. Paneldan qayta boshlang.',400);
    $pending=dec($raw); settingput('contra.oauth.pending','');
    need((int)($pending['expires']??0)>=time(),'Contra ulanish so‘rovi muddati tugagan. Paneldan qayta boshlang.',400);
    if(!empty($query['error'])) throw new Fault('Contra ruxsat berilmadi: '.preg_replace('/[^A-Za-z0-9_-]/','',(string)$query['error']),400);
    need(isset($query['state'],$query['code'])&&is_string($query['state'])&&is_string($query['code'])
        &&strlen($query['code'])<=4096&&hash_equals((string)$pending['state'],$query['state']),
        'Contra OAuth state tekshiruvi o‘tmadi.',403);
    if(isset($query['iss'])) need(is_string($query['iss'])&&hash_equals((string)$pending['issuer'],$query['iss']),'Contra OAuth issuer mos kelmadi.',403);
    $body=http_build_query(['grant_type'=>'authorization_code','code'=>(string)$query['code'],
        'redirect_uri'=>$pending['redirect_uri'],'client_id'=>$pending['client_id'],'code_verifier'=>$pending['verifier'],
        'resource'=>$pending['resource']],'','&',PHP_QUERY_RFC3986);
    [$status,$rawBody]=http('POST',$pending['token_endpoint'],['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],$body,25);
    need($status>=200&&$status<300,'Contra OAuth tokeni olinmadi. HTTP '.$status.'.',502);
    $token=dec($rawBody); need(!empty($token['access_token']),'Contra access token qaytmadi.',502);
    $cfg['contra_oauth_access_token']=$token['access_token'];
    $cfg['contra_oauth_refresh_token']=$token['refresh_token']??($cfg['contra_oauth_refresh_token']??'');
    $cfg['contra_oauth_expires_at']=time()+(int)($token['expires_in']??3600);
    $cfg['contra_oauth_token_endpoint']=$pending['token_endpoint'];
    $cfg['contra_oauth_resource']=$pending['resource'];
    contraSaveConfig($private,$cfg);
    [$tools]=contraMcpTools($cfg);
    $hasFeed=false; foreach($tools as $tool) if(($tool['name']??'')==='list_job_feed') $hasFeed=true;
    need($hasFeed,'Contra ulandi, lekin akkaunt uchun ish lentasi vositasi ochilmadi. Ruxsat saqlandi; /errors orqali holatni ko‘ring.');
    settingput('contra.next_poll','0'); settingput('contra.last_success','0');
    audit('web:'.($GLOBALS['contra_auth_user']??'admin'),'integration_updated',null,'contra');
    return 'Contra ulandi. Ish lentasini keyingi cron tekshiradi.';
}
function contraFinishUserOAuth(array $query,array $cfg,array $flow): string {
    $pending=connectionOpen($cfg,(string)$flow['payload']);
    if(!empty($query['error'])) throw new Fault('Contra ruxsat berilmadi: '.preg_replace('/[^A-Za-z0-9_-]/','',(string)$query['error']),400);
    need(isset($query['state'],$query['code'])&&is_string($query['state'])&&is_string($query['code'])
        &&strlen($query['code'])<=4096&&hash_equals((string)$pending['state'],$query['state']),
        'Contra OAuth state tekshiruvi o‘tmadi.',403);
    if(isset($query['iss'])) need(is_string($query['iss'])&&hash_equals((string)$pending['issuer'],$query['iss']),'Contra OAuth issuer mos kelmadi.',403);
    $body=http_build_query(['grant_type'=>'authorization_code','code'=>(string)$query['code'],
        'redirect_uri'=>$pending['redirect_uri'],'client_id'=>$pending['client_id'],'code_verifier'=>$pending['verifier'],
        'resource'=>$pending['resource']],'','&',PHP_QUERY_RFC3986);
    [$status,$rawBody]=http('POST',$pending['token_endpoint'],['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],$body,25);
    need($status>=200&&$status<300,'Contra ruxsat tokeni olinmadi. HTTP '.$status.'.',502);
    $token=dec($rawBody); need(!empty($token['access_token']),'Contra access token qaytmadi.',502);
    $data=['contra_oauth_access_token'=>$token['access_token'],'contra_oauth_refresh_token'=>$token['refresh_token']??'',
        'contra_oauth_expires_at'=>time()+(int)($token['expires_in']??3600),'contra_oauth_token_endpoint'=>$pending['token_endpoint'],
        'contra_oauth_resource'=>$pending['resource'],'contra_oauth_client_id'=>$pending['client_id']];
    $user=(int)$flow['telegram_id']; saveUserConnection($user,'contra',$data,$cfg);
    $account=array_merge($cfg,$data); $account['_telegram_user_id']=$user;
    [$tools]=contraMcpTools($account); $hasFeed=false;
    foreach($tools as $tool) if(($tool['name']??'')==='list_job_feed') $hasFeed=true;
    need($hasFeed,'Contra ulandi, lekin ish lentasi ruxsati topilmadi. /connect orqali qayta urinib ko‘ring.');
    settingput("contra.$user.next_poll",'0'); settingput("contra.$user.last_success",'0');
    sendText($cfg,$user,'Contra akkauntingiz NUQTA’ga ulandi. Mos ishlarni cron tekshira boshlaydi.');
    audit('telegram:'.$user,'integration_updated',null,'contra');
    return 'Contra akkaunti NUQTA’ga ulandi.';
}
function contraAccessToken(array &$cfg): string {
    $token=(string)($cfg['contra_oauth_access_token']??'');
    need($token!=='','Contra OAuth hali ulanmagan. Integratsiyalar sahifasida Contra’ni ulang.');
    if((int)($cfg['contra_oauth_expires_at']??0)>time()+90) return $token;
    $refresh=(string)($cfg['contra_oauth_refresh_token']??'');
    need($refresh!==''&&!empty($cfg['contra_oauth_token_endpoint']),'Contra ruxsati tugagan. Integratsiyalar sahifasida qayta ulang.',401);
    $body=http_build_query(['grant_type'=>'refresh_token','refresh_token'=>$refresh,
        'client_id'=>$cfg['contra_oauth_client_id']??'','resource'=>$cfg['contra_oauth_resource']??CONTRA_MCP_URL],
        '','&',PHP_QUERY_RFC3986);
    [$status,$raw]=http('POST',$cfg['contra_oauth_token_endpoint'],['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],$body,25);
    need($status>=200&&$status<300,'Contra ruxsatini yangilab bo‘lmadi. Qayta ulash kerak.',401);
    $result=dec($raw); need(!empty($result['access_token']),'Contra yangi access token qaytarmadi.',502);
    $cfg['contra_oauth_access_token']=$result['access_token'];
    if(!empty($result['refresh_token'])) $cfg['contra_oauth_refresh_token']=$result['refresh_token'];
    $cfg['contra_oauth_expires_at']=time()+(int)($result['expires_in']??3600);
    $user=(int)($cfg['_telegram_user_id']??0);
    if($user>0) {
        $data=[]; foreach(['contra_oauth_access_token','contra_oauth_refresh_token','contra_oauth_expires_at','contra_oauth_token_endpoint','contra_oauth_resource','contra_oauth_client_id'] as $key) if(isset($cfg[$key])) $data[$key]=$cfg[$key];
        saveUserConnection($user,'contra',$data,$cfg);
    } else contraSaveConfig(__DIR__,$cfg);
    return $cfg['contra_oauth_access_token'];
}
function contraRpc(array &$cfg,array $request,?string $session=null,string $protocol='2025-03-26'): array {
    $token=contraAccessToken($cfg);
    $headers=['Accept: application/json, text/event-stream','Content-Type: application/json','Authorization: Bearer '.$token];
    if(($request['method']??'')!=='initialize') $headers[]='MCP-Protocol-Version: '.$protocol;
    if($session!==null) $headers[]='Mcp-Session-Id: '.$session;
    [$status,$body,$responseHeaders]=http('POST',CONTRA_MCP_URL,$headers,enc($request),30);
    need($status>=200&&$status<300,'Contra MCP HTTP '.$status.'.',502);
    if(trim($body)==='') return [[],(string)($responseHeaders['mcp-session-id']??$session??'')];
    $result=contraJsonResponse($body,(string)($responseHeaders['content-type']??''));
    need(!isset($result['error']),'Contra MCP so‘rovini bajarmadi.',502);
    return [$result,(string)($responseHeaders['mcp-session-id']??$session??''),$protocol];
}
function contraMcpTools(array &$cfg): array {
    [$initialized,$session]=contraRpc($cfg,['jsonrpc'=>'2.0','id'=>1,'method'=>'initialize','params'=>[
        'protocolVersion'=>'2025-03-26','capabilities'=>[],'clientInfo'=>['name'=>'NUQTA','version'=>'1.0']]]);
    need(isset($initialized['result']),'Contra MCP ishga tushmadi.',502);
    $protocol=(string)($initialized['result']['protocolVersion']??'2025-03-26');
    contraRpc($cfg,['jsonrpc'=>'2.0','method'=>'notifications/initialized'], $session!==''?$session:null,$protocol);
    [$reply]=contraRpc($cfg,['jsonrpc'=>'2.0','id'=>2,'method'=>'tools/list','params'=>[]],$session!==''?$session:null,$protocol);
    need(is_array($reply['result']['tools']??null),'Contra MCP vositalari kelmadi.',502);
    return [$reply['result']['tools'],$session,$protocol];
}
function contraMcpTool(array &$cfg,string $name,array $arguments,array $tools,string $session,string $protocol): array {
    $tool=null; foreach($tools as $candidate) if(($candidate['name']??'')===$name) { $tool=$candidate; break; }
    need($tool!==null,"Contra MCP $name vositasi topilmadi.",502);
    $schema=$tool['inputSchema']??[]; $properties=$schema['properties']??[];
    if(isset($properties['preset'])) {
        $enums=$properties['preset']['enum']??[];
        $arguments['preset']=in_array('FOR_YOU',$enums,true)?'FOR_YOU':(is_array($enums)&&$enums?(string)$enums[0]:'FOR_YOU');
    }
    foreach($properties as $key=>$definition) {
        if(isset($arguments[$key])) continue;
        if(isset($definition['default'])) { $arguments[$key]=$definition['default']; continue; }
        if(in_array($key,['page','pageNumber','page_number'],true)) { $arguments[$key]=1; continue; }
        if($key==='offset') { $arguments[$key]=0; continue; }
        if(in_array($key,['limit','pageSize','page_size','first','perPage','per_page'],true)) {
            $max=(int)($definition['maximum']??25); $arguments[$key]=max(1,min(25,$max?:25)); continue;
        }
    }
    foreach($schema['required']??[] as $required) if(!array_key_exists($required,$arguments)) {
        $definition=$properties[$required]??[]; $enums=$definition['enum']??[];
        if(is_array($enums)&&$enums) $arguments[$required]=(string)$enums[0];
        elseif(($definition['type']??'')==='integer'||($definition['type']??'')==='number') $arguments[$required]=1;
        elseif(($definition['type']??'')==='boolean') $arguments[$required]=false;
        elseif(($definition['type']??'')==='array') $arguments[$required]=[];
        elseif(($definition['type']??'')==='object') $arguments[$required]=[];
        elseif(in_array(strtolower((string)$required),['cursor','nextcursor','next_cursor'],true)) $arguments[$required]=null;
        else $arguments[$required]='website web development Telegram bot';
    }
    [$reply]=contraRpc($cfg,['jsonrpc'=>'2.0','id'=>3,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$arguments]],$session!==''?$session:null,$protocol);
    $result=$reply['result']??[];
    need(empty($result['isError']),'Contra ish lentasi so‘rovi xato qaytardi.',502);
    return $result;
}
function contraToolData(array $result): array {
    if(is_array($result['structuredContent']??null)) return $result['structuredContent'];
    foreach($result['content']??[] as $item) if(is_string($item['text']??null)) {
        try { $data=dec($item['text']); if(is_array($data)) return $data; } catch(Throwable $ignored) {}
    }
    return $result;
}
function contraRecords(array $data): array {
    $records=[]; $seen=[]; $stack=[$data];
    while($stack) {
        $node=array_pop($stack); if(!is_array($node)) continue;
        $title=$node['title']??$node['name']??null;
        $url=$node['publicUrl']??$node['publicURL']??null;
        $id=$node['jobId']??$node['id']??null;
        if(is_string($title)&&is_string($url)&&is_scalar($id)&&contraPublicUrl($url)) {
            $key=(string)$id;
            if(!isset($seen[$key])) { $records[]=$node; $seen[$key]=true; }
        }
        foreach($node as $value) if(is_array($value)) $stack[]=$value;
    }
    return $records;
}
function contraPublicUrl(string $url): bool {
    $p=parse_url($url); $host=strtolower((string)($p['host']??''));
    return ($p['scheme']??'')==='https'&&($host==='contra.com'||$host==='www.contra.com');
}
function contraBudget(array $job): array {
    $budget=$job['budget']??$job['budgetRange']??[]; $currency=''; $minimum=null; $maximum=null; $display='';
    if(is_array($budget)) {
        $minimum=$budget['minimum']??$budget['min']??$budget['minAmount']??$budget['low']??null;
        $maximum=$budget['maximum']??$budget['max']??$budget['maxAmount']??$budget['high']??null;
        $currency=$budget['currency']['code']??$budget['currencyCode']??$budget['currency']??'';
        if(is_array($currency)) $currency=$currency['code']??'';
        $display=(string)($budget['label']??$budget['formatted']??'');
    } elseif(is_string($budget)) $display=trim($budget);
    if($display===''&&($minimum!==null||$maximum!==null)) {
        $currency=is_string($currency)&&preg_match('/^[A-Z]{3}$/D',$currency)?$currency:'';
        $display=($minimum!==null&&$maximum!==null&&$minimum!=$maximum)?"$minimum–$maximum $currency":(string)($minimum??$maximum)." $currency";
    }
    if($display!==''&&$minimum===null&&preg_match('/(?:USD|\$)\s*([\d,]+(?:\.\d+)?)(?:\s*(?:-|–|to)\s*(?:USD|\$)?\s*([\d,]+(?:\.\d+)?))?/i',$display,$m)) {
        $minimum=(float)str_replace(',','',$m[1]); $maximum=isset($m[2])?(float)str_replace(',','',$m[2]):$minimum; $currency='USD';
    }
    return [$display,$currency,$minimum,$maximum];
}
function importContraJobs(array $jobs,int $owner): int {
    return tx(function() use($jobs,$owner) {
        if(setting('paused')==='1') return 0;
        $count=0;
        foreach($jobs as $job) {
            $title=trim((string)($job['title']??'')); $body=trim((string)($job['description']??$job['summary']??$job['details']??''));
            $url=(string)($job['publicUrl']??$job['publicURL']??''); $sourceId=$job['jobId']??$job['id']??null;
            if($title===''||!is_scalar($sourceId)||!contraPublicUrl($url)) continue;
            $text="$title\n$body";
            $telegram=preg_match('~\b(?:telegram|телеграм)\W{0,5}(?:bot|бот|mini\W*app|мини\W*приложен)|(?:bot|бот|mini\W*app)\W{0,20}(?:for\W+)?(?:telegram|телеграм)\b~iu',$text)===1;
            $web=preg_match('~\b(?:website|web\W+(?:site|design|development|app(?:lication)?)|landing\W+page|e\W?commerce|wordpress|woocommerce|shopify|веб\W?сайт|лендинг|интернет\W?магазин)\b~iu',$text)===1;
            if(!$telegram&&!$web) continue;
            [$price,$currency,$minimum]=contraBudget($job);
            $source="Contra · $url".($price!==''?"\nBudjet: $price":'');
            $description=$source."\n\n".freelancerTruncate($body,18000-strlen($source)-2);
            $sourceId='contra:'.$owner.':'.(string)$sourceId;
            $insert=run('INSERT INTO projects(source_id,title,description,kind,owner_id) VALUES(?,?,?,?,?) ON CONFLICT(source_id) DO NOTHING',
                [$sourceId,freelancerTruncate($title,600),$description,$telegram?'telegram':'web',$owner]);
            if($insert->rowCount()===0) continue;
            $project=(int)db()->lastInsertId();
            $autoAnalyze=$currency==='USD'&&$minimum!==null&&(float)$minimum>20.0;
            if($autoAnalyze) queue($project,'analyze','worker:contra:auto');
            $type=$telegram?'Telegram bot':'Veb sayt';
            notice("Contra · $type · #$project\n$title".($price!==''?"\nBudjet: $price":'')."\n$url",null,null,$owner);
            if($autoAnalyze) notice("Loyiha #$project · $20 dan yuqori USD budjet · tahlil avtomatik navbatga qo‘yildi.",null,null,$owner);
            audit('contra:'.$owner,'job_imported',$project,$sourceId); $count++;
        }
        return $count;
    });
}
function pollContra(array $cfg): void {
    foreach(connectedUsers('contra',$cfg) as $owner) {
        $connection=userConnection($owner,'contra',$cfg);
        if($connection===null && $owner===(int)($cfg['telegram_users'][0]??0)) {
            $connection=[]; foreach(['contra_oauth_access_token','contra_oauth_refresh_token','contra_oauth_expires_at','contra_oauth_token_endpoint','contra_oauth_resource','contra_oauth_client_id'] as $key) if(isset($cfg[$key])) $connection[$key]=$cfg[$key];
        }
        if(empty($connection['contra_oauth_access_token'])) continue;
        $account=array_merge($cfg,$connection); $account['_telegram_user_id']=$owner;
        pollContraAccount($account,$owner);
    }
}
function pollContraAccount(array $cfg,int $owner): void {
    $now=time();
    $nextKey="contra.$owner.next_poll"; $lastKey="contra.$owner.last_success"; $errorKey="contra.$owner.last_error";
    if(empty($cfg['contra_oauth_access_token'])||setting('paused')==='1'||(int)setting($nextKey)>$now) return;
    settingput($nextKey,(string)($now+60));
    try {
        [$tools,$session,$protocol]=contraMcpTools($cfg);
        $response=contraMcpTool($cfg,'list_job_feed',[],$tools,$session,$protocol);
        $data=contraToolData($response); $jobs=contraRecords($data);
        importContraJobs($jobs,$owner);
        settingput($errorKey,'');
        settingput($lastKey,(string)$now);
    } catch(Throwable $error) {
        $detail=$error instanceof Fault?$error->getMessage():get_class($error);
        settingput($errorKey,mbSafe($detail,240,true));
        audit('contra:'.$owner,'job_feed_failed',null,$detail);
    }
}

