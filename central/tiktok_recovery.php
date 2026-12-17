<?php
const TIKTOK_RECOVERY_INTERVAL=1800;
const TIKTOK_RECOVERY_WORKERS=3;
const TIKTOK_RECOVERY_SPACING_MS=500;

function tiktokRecoverySchema(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS tiktok_recovery (
        source INTEGER PRIMARY KEY REFERENCES tiktok_sources(id), next_at INTEGER NOT NULL,
        revision TEXT NOT NULL, started INTEGER NOT NULL, task TEXT NOT NULL DEFAULT '',
        format TEXT NOT NULL DEFAULT ''
    );
    CREATE TABLE IF NOT EXISTS tiktok_recovery_budget (
        app TEXT PRIMARY KEY, next_ms INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS tiktok_recovery_candidate (
        source INTEGER NOT NULL, lead TEXT NOT NULL, expires INTEGER NOT NULL,
        data TEXT NOT NULL, PRIMARY KEY(source,lead)
    );
    CREATE INDEX IF NOT EXISTS tiktok_candidate_expiry ON tiktok_recovery_candidate(expires)");
}

function tiktokRecoverySchedule(int $source,string $revision,int $due,string $task='',string $format='',int $started=0): void {
    sql('INSERT INTO tiktok_recovery VALUES(?,?,?,?,?,?) ON CONFLICT(source) DO UPDATE SET
        next_at=excluded.next_at,revision=excluded.revision,started=excluded.started,task=excluded.task,format=excluded.format',
        [$source,$due,$revision,$started,$task,$format]);
}

function tiktokRecoveryBudget(string $app,int $next): void {
    sql('INSERT INTO tiktok_recovery_budget VALUES(?,?) ON CONFLICT(app) DO UPDATE SET next_ms=MAX(next_ms,excluded.next_ms)',
        [$app,$next]);
}

function tiktokRecoveryClaim(array $config,int $since,int $now,?int $clockMs): array|false {
    // All workers reserve a source and an application-wide request slot before releasing the SQLite lock.
    // A worker waiting for the next slot has no reason to compete for SQLite's writer lock.
    if($clockMs!==null&&(int)sql('SELECT next_ms FROM tiktok_recovery_budget WHERE app=?',[$config['app_id']])->fetchColumn()>$clockMs)return false;
    db()->exec('BEGIN IMMEDIATE');
    try{
        if($clockMs!==null&&(int)sql('SELECT next_ms FROM tiktok_recovery_budget WHERE app=?',[$config['app_id']])->fetchColumn()>$clockMs){
            db()->exec('COMMIT');
            return false;
        }
        $source=sql("SELECT s.*,r.task,r.format,r.started AS export_started,
            COALESCE(r.next_at,?+(s.id % 120)) AS due FROM tiktok_sources s
            JOIN entities e ON e.id=s.route AND e.owner=s.owner
            JOIN users u ON u.id=s.owner AND u.active=1
            LEFT JOIN tiktok_recovery r ON r.source=s.id AND r.revision=?
            WHERE s.app=? AND s.state='active' AND s.subscription<>'' AND due<=CAST(? AS INTEGER)
              AND s.route NOT IN (SELECT id FROM deleted_routes)
            ORDER BY COALESCE(r.task,'')='',due,s.id LIMIT 1",[$since,$config['revision'],$config['app_id'],$now])->fetch();
        if($source){
            // An unanswered create must wait for the next cycle. Reads can keep the existing task ID after a reboot.
            $read=!empty($source['task'])&&(int)$source['export_started']+480>=$now;
            $source['claim_until']=$now+($read?120:TIKTOK_RECOVERY_INTERVAL);
            tiktokRecoverySchedule((int)$source['id'],$config['revision'],$source['claim_until'],
                $read?$source['task']:'',$read?$source['format']:'',$read?(int)$source['export_started']:0);
            if($clockMs!==null)tiktokRecoveryBudget($config['app_id'],$clockMs+TIKTOK_RECOVERY_SPACING_MS);
        }
        db()->exec('COMMIT');
        return $source;
    }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
}

function tiktokRecoveryRetryDelay(array $diagnostic): int {
    $code=$diagnostic['code']??null;
    $http=$diagnostic['http']??null;
    if($code===40133)return 60;
    if(in_array($code,[40016,40100],true)||$http===429)return 300;
    if($http===0||$http>=500)return 15;
    return 0;
}

function tiktokRecoveryRetry(array $config,array $source,string $stage,array $diagnostic,int $now,callable $save): bool {
    $delay=tiktokRecoveryRetryDelay($diagnostic);
    if(!$delay)return false;
    if($delay===300)tiktokRecoveryBudget($config['app_id'],($now+$delay)*1000);
    $task=$source['task']??'';
    $started=(int)($source['export_started']??0);
    if($task!==''&&$now+$delay<=$started+480){
        $save($now+$delay,$task,$source['format'],$started);
        return true;
    }
    // A throttled create was explicitly rejected. Leave uncertain creates at their reserved time.
    if($delay>=60&&$stage==='create'){
        $save($now+$delay);
        return true;
    }
    return false;
}

function tiktokRecoveryCsvFiles(string $body,string $format): array {
    if($format==='csv')return [$body];
    $parser=<<<'PY'
import io
import json
import resource
import sys
import zipfile

limit = 8 * 1024 * 1024
resource.setrlimit(resource.RLIMIT_CPU, (3, 3))
with zipfile.ZipFile(io.BytesIO(sys.stdin.buffer.read(1048577))) as archive:
    files = [entry for entry in archive.infolist() if not entry.is_dir()]
    if not 1 <= len(files) <= 16 or sum(entry.file_size for entry in files) > limit:
        sys.exit(1)
    if any(not entry.filename.lower().endswith(".csv") for entry in files):
        sys.exit(1)
    print(json.dumps([archive.read(entry).decode("utf-8-sig") for entry in files], ensure_ascii=False))
PY;
    $process=proc_open(['/usr/bin/python3','-I','-c',$parser],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
    if(!is_resource($process))throw new InvalidArgumentException('Не удалось открыть выгрузку TikTok.');
    try{
        $written=fwrite($pipes[0],$body);
        fclose($pipes[0]);
        $json=stream_get_contents($pipes[1],16*1024*1024);
    }finally{
        fclose($pipes[1]);
        $exit=proc_close($process);
    }
    $files=$json!==false?json_decode($json,true):null;
    if($written!==strlen($body)||$exit!==0||!is_array($files)){
        throw new InvalidArgumentException('TikTok вернул выгрузку, которую не удалось прочитать.');
    }
    return $files;
}

function tiktokRecoveryRows(string $csv,string $form,int $from,int $now): iterable {
    if(str_starts_with($csv,"\xEF\xBB\xBF"))$csv=substr($csv,3);
    // TikTok returns a BOM-only CSV when a form has no leads.
    if(trim($csv)==='')return;
    $stream=fopen('php://memory','w+');
    try{
        fwrite($stream,$csv);
        rewind($stream);
        $columns=fgetcsv($stream,0,',','"','')?:[];
        $columns=array_map(static fn($v)=>strtolower(trim((string)$v)),$columns);
        if(array_diff(['lead_id','form_id','ad_id','created_time'],$columns)||count($columns)!==count(array_unique($columns))){
            throw new InvalidArgumentException('TikTok вернул выгрузку без нужных колонок.');
        }
        while(($row=fgetcsv($stream,0,',','"',''))!==false){
            if($row===[null])continue;
            if(count($row)!==count($columns))throw new InvalidArgumentException('TikTok вернул неполную строку выгрузки.');
            $row=array_combine($columns,$row);
            if(!tiktokId($row['lead_id'])||$row['form_id']!==$form
                ||!preg_match('/^[1-9][0-9]{0,39}$/D',$row['ad_id'])||strcasecmp(trim($row['source']??''),'test')===0)continue;
            if(!preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\(UTC([+-]\d{2}:\d{2})\)$/D',$row['created_time'],$parts))continue;
            $value=$parts[1].$parts[2];
            $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:sP',$value);
            if(!$date||$date->format('Y-m-d H:i:sP')!==$value)continue;
            $created=$date->getTimestamp();
            if($created>=$from&&$created<=$now+300)yield ['_created'=>$created]+$row;
        }
    }finally{fclose($stream);}
}

function tiktokRecoveryExactPayload(array $source,array $row): array {
    if(!in_array($source['name_field'],['','name'],true)||$source['phone_field']!=='phone_number'
        ||!isset($row['phone number'])||($source['name_field']==='name'&&!isset($row['name']))
        ||!in_array($row['advertiser_id']??'',['',$source['advertiser']],true)
        ||!in_array($row['ad account']??'',['',$source['advertiser']],true)){
        throw new InvalidArgumentException('Выгрузка не подтвердила кабинет или настроенные поля формы.');
    }
    return tiktokIntakePayload($source,$row['lead_id'],[
        'meta_data'=>[
            'lead_id'=>$row['lead_id'],'page_id'=>$row['form_id'],'advertiser_id'=>$source['advertiser'],
            'ad_id'=>$row['ad_id'],'create_time'=>$row['_created'],
            'campaign_id'=>$row['campaign_id']??'','adgroup_id'=>$row['adgroup_id']??'',
            'campaign_name'=>$row['campaign_name']??'','adgroup_name'=>$row['adgroup_name']??'','ad_name'=>$row['ad_name']??''
        ],
        'lead_data'=>['name'=>$row['name']??'','phone_number'=>$row['phone number']]
    ]);
}

function tiktokRecoveryEvidence(array $source): ?array {
    $stored=sql('SELECT data FROM tiktok_recovery_candidate WHERE source=? AND lead=? AND expires>?',[$source['id'],$source['lead'],time()])->fetchColumn();
    if(!$stored)return null;
    $candidate=unseal($stored);
    if($candidate['name_field']!==$source['name_field']||$candidate['phone_field']!==$source['phone_field'])return null;
    return $candidate['payload'];
}

function tiktokRecoveryAdd(array $source,array $config,array $rows,int $now): void {
    db()->exec('BEGIN IMMEDIATE');
    try{
        if(isset($source['pause_file'])){
            clearstatcache(true,$source['pause_file']);
            if(is_file($source['pause_file'])){db()->exec('ROLLBACK');return;}
        }
        $fresh=tiktokIntakeSource($config,$source['owner'],(int)$source['id']);
        if($fresh['state']!=='active'||(tiktokConfig()['revision']??null)!==$config['revision']
            ||(isset($source['claim_until'])&&!sql('SELECT 1 FROM tiktok_recovery WHERE source=? AND revision=? AND next_at=?',
                [$source['id'],$config['revision'],$source['claim_until']])->fetchColumn())){
            db()->exec('ROLLBACK');
            return;
        }
        bridgeBackground($source['owner']);
        $route=tiktokIntakeRoute($source['owner'],$source['route']);
        sql('DELETE FROM tiktok_recovery_candidate WHERE expires<=?',[$now]);
        $pending=(int)sql("SELECT COUNT(*) FROM tiktok_inbox WHERE source=? AND state='pending'",[$source['id']])->fetchColumn();
        $added=[];$exact=[];$review=[];
        foreach($rows as $lead=>$row){
            $lead=(string)$lead;
            if($row===null)continue;
            if(tiktokIntakeExistingLead($source['owner'],$lead))continue;
            $accepted=sql('SELECT state,message FROM tiktok_inbox WHERE source=? AND lead=?',[$source['id'],$lead])->fetch();
            if(($accepted['state']??null)==='review'&&$accepted['message']===TIKTOK_INTAKE_ID_MISMATCH){
                try{
                    $payload=tiktokRecoveryExactPayload($fresh,$row);
                    $receipt=enqueueUnlocked($source['route'],$route,$payload);
                    if($receipt['stage']!=='queued')throw new RuntimeException('Unexpected TikTok export receipt');
                    sql("UPDATE tiktok_inbox SET state='queued',message='' WHERE source=? AND lead=? AND state='review'",
                        [$source['id'],$lead]);
                    $exact[]=$lead;
                }catch(InvalidArgumentException $e){$review[]=$lead;}
                continue;
            }
            if(!$accepted){
                if($pending+count($added)>=2000)continue;
                sql('INSERT INTO tiktok_inbox(source,lead,received,next_at) VALUES(?,?,?,?)',[$source['id'],$lead,$now,$now]);
                $added[]=$lead;
            }elseif($accepted['state']!=='pending')continue;
            try{
                $payload=tiktokRecoveryExactPayload($fresh,$row);
                $data=seal(['payload'=>$payload,'name_field'=>$fresh['name_field'],'phone_field'=>$fresh['phone_field']]);
                sql('INSERT INTO tiktok_recovery_candidate VALUES(?,?,?,?) ON CONFLICT(source,lead) DO UPDATE SET
                    expires=excluded.expires,data=excluded.data',[$source['id'],$lead,$now+3600,$data]);
            }catch(InvalidArgumentException $e){/* Normal API lookup still has the configured form fields. */}
        }
        db()->exec('COMMIT');
    }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
    foreach($added as $lead){
        tiktokDeliveryTrace('recovery','recovery_discovered',tiktokDeliverySourceIds(['lead'=>$lead]+$source));
    }
    foreach(['recovery_exact_export_queued'=>$exact,'recovery_exact_export_review'=>$review] as $stage=>$leads){
        foreach($leads as $lead)tiktokDeliveryTrace('recovery',$stage,tiktokDeliverySourceIds(['lead'=>$lead]+$source));
    }
}

function tiktokRecoveryTick(?callable $http=null,?int $now=null,bool $parallel=false): void {
    static $schemaReady=false;
    $config=tiktokConfig();
    if(!isset($config['app_id'],$config['revision']))return;
    $clockMs=$now===null?(int)(microtime(true)*1000):null;
    $now??=time();
    $since=(int)setting('tiktok_recovery_since');
    if(!$since){
        sql("INSERT OR IGNORE INTO settings VALUES('tiktok_recovery_since',?)",[(string)$now]);
        $since=(int)setting('tiktok_recovery_since');
    }
    if(!$schemaReady){tiktokIntakeSchema();tiktokRecoverySchema();$schemaReady=true;}
    $source=tiktokRecoveryClaim($config,$since,$now,$clockMs);
    if(!$source)return;
    $task=$source['task']??'';
    $format=$source['format']??'';
    $started=(int)($source['export_started']??0);
    $stage=$task===''?'create':($format===''?'status':'download');
    $ids=tiktokDeliverySourceIds(['lead'=>'']+$source);
    $http??=static fn($url,$body,$headers)=>httpRequest($url,$body,$headers,4);
    $save=static function(int $due,string $task='',string $format='',int $started=0)use($source,$config): void {
        sql('UPDATE tiktok_recovery SET next_at=?,task=?,format=?,started=? WHERE source=? AND revision=? AND next_at=?',
            [$due,$task,$format,$started,$source['id'],$config['revision'],$source['claim_until']]);
    };
    $diagnostic=[];
    try{
        bridgeBackground($source['owner']);
        tiktokIntakeRoute($source['owner'],$source['route']);
        $token=tiktokGrantToken(tiktokGrants($source['owner'],$config),$source['advertiser']);
        $headers=['Access-Token: '.$token];
        $params=['advertiser_id'=>$source['advertiser'],'page_id'=>$source['form']];
        $url=TIKTOK_API.'/v1.3/page/lead/task/';
        if($task!==''){
            if($started<$now-480)throw new InvalidArgumentException('Время ожидания экспорта TikTok истекло.');
            $params['task_id']=$task;
        }
        if($stage==='download'){
            $response=$http($url.'download/?'.http_build_query($params),null,$headers);
            $doc=str_starts_with(ltrim($response['body']),'{')?json_decode($response['body'],true,16):null;
            $requestId=$doc['request_id']??$response['request_id']??null;
            $metrics=['http'=>$response['code'],'provider_code'=>$doc['code']??null,
                'api_request_id'=>$requestId===$token?null:$requestId];
            queueMonitorTikTokLimit($source['app'],$source['owner'],$metrics['http'],$metrics['provider_code']);
            try{
                if($response['error']||$response['code']!==200||is_array($doc)){
                    throw new InvalidArgumentException('TikTok не подтвердил загрузку выгрузки.');
                }
                $from=max($since,(int)$source['started'],$now-86400);
                $rows=[];
                foreach(tiktokRecoveryCsvFiles($response['body'],$format) as $csv){
                    foreach(tiktokRecoveryRows($csv,$source['form'],$from,$now) as $row){
                        $lead=$row['lead_id'];
                        $rows[$lead]=array_key_exists($lead,$rows)&&$rows[$lead]!==$row?null:$row;
                    }
                }
            }catch(InvalidArgumentException $e){
                tiktokDeliveryTrace('recovery','recovery_download_failed',$ids,$metrics);
                if(tiktokRecoveryRetry($config,$source,$stage,['http'=>$metrics['http'],'code'=>$metrics['provider_code']],$now,$save)){
                    tiktokDeliveryTrace('recovery','recovery_download_retry',$ids,$metrics);
                }else $save($now+TIKTOK_RECOVERY_INTERVAL);
                return;
            }
            tiktokDeliveryTrace('recovery','recovery_download_ok',$ids,$metrics);
            if($parallel)tiktokRecoveryApply($source,$config,$rows,$now);
            else tiktokRecoveryAdd($source,$config,$rows,$now);
            $save($now+TIKTOK_RECOVERY_INTERVAL);
            return;
        }
        $data=tiktokCall($url,$params,$headers,$http,$diagnostic,
            ['delivery_source'=>['lead'=>'','request_id'=>'']+$source,'recovery_operation'=>$stage]);
        $taskId=tiktokIntakeId($data['task_id']??null);
        if($taskId===''||($task!==''&&$taskId!==$task))throw new InvalidArgumentException('TikTok вернул другой экспорт.');
        $status=$data['status']??null;
        if(in_array($status,['RUNNING','CREATED'],true)){
            $save($now+15,$taskId,'',$started?:$now);
        }elseif($status==='SUCCEED'&&in_array($data['file_type']??null,['csv','zip'],true)){
            $save($now,$taskId,$data['file_type'],$started?:$now);
        }else{
            $save($now+TIKTOK_RECOVERY_INTERVAL);
            tiktokDeliveryTrace('recovery',$status==='SUCCEED'?'recovery_format_unsupported':'recovery_task_failed',$ids);
        }
    }catch(InvalidArgumentException|BackgroundDenied $e){
        $retry=tiktokRecoveryRetry($config,$source,$stage,$diagnostic,$now,$save);
        if(!$retry)$save($now+TIKTOK_RECOVERY_INTERVAL);
        tiktokDeliveryTrace('recovery','recovery_'.$stage.($retry?'_retry':'_stopped'),$ids);
    }catch(Throwable $e){
        $save($now+TIKTOK_RECOVERY_INTERVAL);
        tiktokDeliveryTrace('recovery','recovery_'.$stage.'_error',$ids);
        error_log('Lead Bridge TikTok export: '.get_class($e));
    }
}

function tiktokRecoveryApply(array $source,array $config,array $rows,int $now): void {
    if(!$rows)return;
    // Recovery only writes the local inbox and queue. The dispatcher owns external lead delivery.
    $source['pause_file']=(getenv('BRIDGE_CONTROL')?:home()).'/deploy.pause';
    tiktokRecoveryAdd($source,$config,$rows,$now);
}

function tiktokRecoveryProcesses(array &$workers): bool {
    if(!function_exists('proc_open')||!function_exists('posix_getppid'))return false;
    $running=false;
    for($i=0;$i<TIKTOK_RECOVERY_WORKERS;$i++){
        if(isset($workers[$i])&&is_resource($workers[$i])){
            if(proc_get_status($workers[$i])['running']){$running=true;continue;}
            proc_close($workers[$i]);
            $workers[$i]=time()+15;
        }
        if(($workers[$i]??0)>time())continue;
        $process=proc_open([PHP_BINARY,__FILE__,'tiktok-recovery-worker',(string)getmypid()],
            [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR],$pipes);
        $workers[$i]=$process?:time()+15;
        if($process)$running=true;
    }
    return $running;
}

function tiktokRecoveryWorker(int $parent): void {
    if($parent<2||!function_exists('posix_getppid'))throw new InvalidArgumentException('Recovery worker requires a parent');
    $pause=(getenv('BRIDGE_CONTROL')?:home()).'/deploy.pause';
    db()->exec('PRAGMA busy_timeout=1000');
    while(posix_getppid()===$parent){
        clearstatcache(true,$pause);
        if(!is_file($pause)){
            try{tiktokRecoveryTick(parallel:true);}
            catch(Throwable $e){if(!bridgeDatabaseBusy($e))error_log('Lead Bridge TikTok recovery: '.get_class($e));sleep(2);}
        }
        usleep(250000);
    }
}
