<?php
const TIKTOK_RECOVERY_INTERVAL=1800;

function tiktokRecoverySchema(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS tiktok_recovery (
        source INTEGER PRIMARY KEY REFERENCES tiktok_sources(id), next_at INTEGER NOT NULL,
        revision TEXT NOT NULL, started INTEGER NOT NULL, task TEXT NOT NULL DEFAULT '',
        format TEXT NOT NULL DEFAULT ''
    )");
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

function tiktokRecoveryAdd(array $source,array $config,array $rows,int $now): void {
    db()->exec('BEGIN IMMEDIATE');
    try{
        $fresh=tiktokIntakeSource($config,$source['owner'],(int)$source['id']);
        if($fresh['state']!=='active'||(tiktokConfig()['revision']??null)!==$config['revision']){
            db()->exec('ROLLBACK');
            return;
        }
        bridgeBackground($source['owner']);
        $route=tiktokIntakeRoute($source['owner'],$source['route']);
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
            if($accepted||$pending+count($added)>=2000)continue;
            $insert=sql('INSERT OR IGNORE INTO tiktok_inbox(source,lead,received,next_at) VALUES(?,?,?,?)',
                [$source['id'],$lead,$now,$now]);
            if($insert->rowCount())$added[]=$lead;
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

function tiktokRecoveryTick(?callable $http=null,?int $now=null): void {
    $config=tiktokConfig();
    if(!isset($config['app_id'],$config['revision']))return;
    $now??=time();
    $since=(int)setting('tiktok_recovery_since');
    if(!$since){$since=$now;setting('tiktok_recovery_since',(string)$since);}
    tiktokIntakeSchema();
    tiktokRecoverySchema();
    $source=sql("SELECT s.*,r.task,r.format,r.started AS export_started,
        COALESCE(r.next_at,?+(s.id % 120)) AS due FROM tiktok_sources s
        JOIN entities e ON e.id=s.route AND e.owner=s.owner
        JOIN users u ON u.id=s.owner AND u.active=1
        LEFT JOIN tiktok_recovery r ON r.source=s.id AND r.revision=?
        WHERE s.app=? AND s.state='active' AND s.subscription<>'' AND due<=CAST(? AS INTEGER)
          AND s.route NOT IN (SELECT id FROM deleted_routes)
        ORDER BY COALESCE(r.task,'')='',due,s.id LIMIT 1",[$since,$config['revision'],$config['app_id'],$now])->fetch();
    if(!$source)return;
    $task=$source['task']??'';
    $format=$source['format']??'';
    $started=(int)($source['export_started']??0);
    $stage=$task===''?'create':($format===''?'status':'download');
    $ids=tiktokDeliverySourceIds(['lead'=>'']+$source);
    $http??=static fn($url,$body,$headers)=>httpRequest($url,$body,$headers,4);
    $save=static function(int $due,string $task='',string $format='',int $started=0)use($source,$config): void {
        sql('INSERT INTO tiktok_recovery VALUES(?,?,?,?,?,?) ON CONFLICT(source) DO UPDATE SET
            next_at=excluded.next_at,revision=excluded.revision,started=excluded.started,task=excluded.task,format=excluded.format',
            [$source['id'],$due,$config['revision'],$started,$task,$format]);
    };
    // Reserve the next cycle before the external call. A lost response must not trigger an immediate second create.
    $save($now+TIKTOK_RECOVERY_INTERVAL);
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
                return;
            }
            tiktokDeliveryTrace('recovery','recovery_download_ok',$ids,$metrics);
            tiktokRecoveryAdd($source,$config,$rows,$now);
            return;
        }
        $diagnostic=[];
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
            tiktokDeliveryTrace('recovery',$status==='SUCCEED'?'recovery_format_unsupported':'recovery_task_failed',$ids);
        }
    }catch(InvalidArgumentException|BackgroundDenied $e){
        tiktokDeliveryTrace('recovery','recovery_'.$stage.'_stopped',$ids);
    }catch(Throwable $e){
        tiktokDeliveryTrace('recovery','recovery_'.$stage.'_error',$ids);
        error_log('Lead Bridge TikTok export: '.get_class($e));
    }
}
