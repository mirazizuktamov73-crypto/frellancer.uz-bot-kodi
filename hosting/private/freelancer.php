<?php
declare(strict_types=1);
require_once __DIR__.'/integrations.php';

function freelancerProject(array $project): ?array {
    if (!empty($project['deleted']) || !empty($project['nonpublic'])) return null;
    $id=filter_var($project['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $title=trim(is_string($project['title']??null)?$project['title']:'');
    $slug=$project['seo_url']??null;
    if (!$id || $title==='' || !is_string($slug) || !preg_match('~^[a-z0-9_-]+(?:/[a-z0-9_-]+)?$~iD',$slug)) return null;
    $preview=$project['preview_description']??'';
    $preview=is_string($preview)?trim($preview):'';
    $body=$project['description']??'';
    $body=is_string($body)&&trim($body)!==''?trim($body):$preview;
    $text="$title\n$body";
    $telegram=preg_match('~\b(?:telegram|телеграм)\W{0,5}(?:bot|бот|mini\W*app|мини\W*приложен)|(?:bot|бот|mini\W*app)\W{0,20}(?:for\W+)?(?:telegram|телеграм)\b~iu',$text)===1;
    $web=preg_match('~\b(?:website|web\W+(?:site|design|development|app(?:lication)?)|landing\W+page|e\W?commerce\W+(?:site|store)|online\W+store|wordpress|woocommerce|shopify|веб\W?сайт|лендинг|интернет\W?магазин)\b~iu',$text)===1;
    if (!$telegram && !$web) return null;

    $url='https://www.freelancer.com/projects/'.$slug;
    $budget=$project['budget']??[];
    $currency=$project['currency']['code']??'';
    $minimum=is_numeric($budget['minimum']??null)?$budget['minimum']:null;
    $maximum=is_numeric($budget['maximum']??null)?$budget['maximum']:null;
    $price='';
    if (is_string($currency) && preg_match('/^[A-Z]{3}$/D',$currency) && ($minimum!==null || $maximum!==null)) {
        $price=($minimum!==null && $maximum!==null && $minimum!=$maximum)?"{$minimum}–$maximum $currency":($minimum??$maximum)." $currency";
        if (($project['type']??null)==='hourly') $price.='/soat';
    }
    // Only a known USD minimum above the threshold qualifies. Do not guess
    // currency conversions or treat an unknown minimum as high value.
    $autoAnalyze=is_string($currency) && $currency==='USD' && $minimum!==null && (float)$minimum>20.0;
    $source="Freelancer.com · $url".($price!==''?"\nBudjet: $price":'');
    return ['source_id'=>"freelancer.com:$id",'title'=>freelancerTruncate($title,600),
        'description'=>$source."\n\n".freelancerTruncate($body,18000-strlen($source)-2),
        'kind'=>$telegram?'telegram':'web','url'=>$url,'price'=>$price,'auto_analyze'=>$autoAnalyze];
}

function freelancerTruncate(string $value,int $bytes): string {
    if (strlen($value)<=$bytes) return $value;
    while ((ord($value[$bytes]) & 0xC0)===0x80) $bytes--;
    return substr($value,0,$bytes);
}

function importFreelancerProjects(array $projects,int $owner): int {
    return tx(function() use($projects,$owner) {
        if (setting('paused')==='1') return 0;
        $count=0;
        foreach($projects as $project) {
            if (!is_array($project) || !($job=freelancerProject($project))) continue;
            $sourceTail=preg_replace('/^freelancer\.com:/','',$job['source_id']);
            $sourceId='freelancer:'.$owner.':'.$sourceTail;
            $insert=run('INSERT INTO projects(source_id,title,description,kind,owner_id) VALUES(?,?,?,?,?) ON CONFLICT(source_id) DO NOTHING',
                [$sourceId,$job['title'],$job['description'],$job['kind'],$owner]);
            if ($insert->rowCount()===0) continue;
            $id=(int)db()->lastInsertId();
            $analysisQueued=$job['auto_analyze']?queue($id,'analyze','worker:freelancer:auto'):null;
            $type=$job['kind']==='telegram'?'Telegram bot':'Veb sayt';
            $price=$job['price']!==''?"\nBudjet: {$job['price']}":'';
            notice("Freelancer.com · $type · #$id\n{$job['title']}$price\n{$job['url']}",null,null,$owner);
            if($analysisQueued!==null) notice("Loyiha #$id · $20 dan yuqori USD budjet · tahlil avtomatik navbatga qo‘yildi.",null,null,$owner);
            audit('freelancer.com','job_imported',$id,$job['source_id']);
            $count++;
        }
        return $count;
    });
}

function pollFreelancer(array $cfg): void {
    foreach(connectedUsers('freelancer',$cfg) as $owner) {
        $connection=userConnection($owner,'freelancer',$cfg);
        $token=$connection!==null?(string)($connection['access_token']??''):(($owner===(int)($cfg['telegram_users'][0]??0))?(string)($cfg['freelancer_oauth_token']??''):'');
        if($token==='') continue;
        pollFreelancerAccount($cfg,$token,$owner);
    }
}
function pollFreelancerAccount(array $cfg,string $token,int $owner): void {
    $now=time();
    $nextKey="freelancer.$owner.next_poll"; $lastKey="freelancer.$owner.last_success";
    if (setting('paused')==='1' || (int)setting($nextKey)>$now) return;
    // Check once a minute for faster alerts. Keep one newest page per keyword
    // (four requests per minute max) and honor Retry-After on HTTP 429 below.
    settingput($nextKey,(string)($now+60));
    $last=(int)setting($lastKey);
    $since=$last>0?max(0,$last-600):$now-3600;
    $projects=[];
    try {
        need(is_string($token) && !preg_match('/[\r\n]/',$token),'Freelancer OAuth tokeni yaroqsiz.');
        foreach (['website','WordPress','Telegram bot','Telegram mini app'] as $query) {
            for ($offset=0; $offset<25; $offset+=25) {
                $params=http_build_query(['query'=>$query,'from_time'=>$since,'sort_field'=>'time_updated',
                    'limit'=>25,'offset'=>$offset],'','&',PHP_QUERY_RFC3986);
                [$status,$body,$headers]=http('GET','https://www.freelancer.com/api/projects/0.1/projects/active/?'.$params,
                    ['Freelancer-OAuth-V1: '.$token,'Accept: application/json'],null,15);
                if ($status===429) {
                    $retry=$headers['retry-after']??'';
                    $wait=ctype_digit($retry)?(int)$retry:(int)strtotime($retry)-time();
                    settingput($nextKey,(string)(time()+max(300,$wait)));
                }
                need($status===200,"Freelancer.com HTTP $status",502);
                $payload=dec($body);
                need(is_array($payload['result']['projects']??null),'Freelancer.com javobida loyihalar ro‘yxati yo‘q.',502);
                $batch=$payload['result']['projects'];
                array_push($projects,...array_values($batch));
                if (count($batch)<25) break;
            }
        }
        importFreelancerProjects($projects,$owner);
        settingput($lastKey,(string)$now);
    } catch (Throwable $error) {
        audit('freelancer.com:'.$owner,'job_feed_failed',null,$error instanceof Fault?$error->getMessage():get_class($error));
    }
}

