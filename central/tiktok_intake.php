<?php
const TIKTOK_INTAKE_ID_MISMATCH='TikTok вернул другой Lead ID. Повторная сверка по выгрузке.';

function tiktokIntakeSchema(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS tiktok_sources (
        id INTEGER PRIMARY KEY, app TEXT NOT NULL, owner TEXT NOT NULL, advertiser TEXT NOT NULL,
        form TEXT NOT NULL, library TEXT NOT NULL, route TEXT NOT NULL, name_field TEXT NOT NULL,
        phone_field TEXT NOT NULL, state TEXT NOT NULL, subscription TEXT NOT NULL DEFAULT '',
        started INTEGER NOT NULL DEFAULT 0, message TEXT NOT NULL DEFAULT '',
        UNIQUE(app,advertiser,form)
    );
    CREATE TABLE IF NOT EXISTS tiktok_inbox (
        source INTEGER NOT NULL REFERENCES tiktok_sources(id), lead TEXT NOT NULL, received INTEGER NOT NULL,
        next_at INTEGER NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, state TEXT NOT NULL DEFAULT 'pending',
        message TEXT NOT NULL DEFAULT '', request_id TEXT NOT NULL DEFAULT '', PRIMARY KEY(source,lead)
    );
    CREATE INDEX IF NOT EXISTS tiktok_inbox_due ON tiktok_inbox(state,next_at,source);
    CREATE INDEX IF NOT EXISTS tiktok_inbox_queued_lead ON tiktok_inbox(lead,source) WHERE state='queued';
    CREATE INDEX IF NOT EXISTS tiktok_sources_owner ON tiktok_sources(app,owner);");
}
function tiktokIntakeSource(array $config,string $owner,int $source): array {
    tiktokIntakeSchema();
    $row=sql('SELECT * FROM tiktok_sources WHERE id=? AND app=? AND owner=?',[$source,$config['app_id']??'',$owner])->fetch();
    if(!$row)throw new InvalidArgumentException('Источник TikTok недоступен.');
    return $row;
}
function tiktokIntakeRoute(string $owner,string $id): array {
    if(ownerOf($id)!==$owner||routeDeleted($id)||routeArchivedAt($id)!=='')throw new InvalidArgumentException('Связка недоступна.');
    $route=entity($id,'route');
    if(empty($route['active']))throw new InvalidArgumentException('Сначала включите связку.');
    return $route;
}
function tiktokIntakeSave(array $config,string $owner,array $grants,array $input,?callable $http=null): int {
    if(!isset($config['app_id']))throw new InvalidArgumentException('Приложение TikTok не настроено.');
    foreach(['advertiser','form'] as $name){
        if(!tiktokId($input[$name]))throw new InvalidArgumentException('Нужны числовые ID кабинета и формы.');
    }
    if($input['library']!==''&&!tiktokId($input['library']))throw new InvalidArgumentException('Некорректный ID библиотеки.');
    $token=tiktokGrantToken($grants,$input['advertiser']);
    tiktokIntakeRoute($owner,$input['route']);
    tiktokDeliveryTestSchema();
    if(sql('SELECT 1 FROM tiktok_delivery_tests WHERE app=? AND advertiser=? AND form=?',
        [$config['app_id'],$input['advertiser'],$input['form']])->fetchColumn()){
        throw new InvalidArgumentException('Для рабочей отправки выберите отдельную форму.');
    }
    $scope=$input['library']===''?['advertiser_id'=>$input['advertiser']]:['library_id'=>$input['library']];
    $diagnostic=[];
    try{
        $data=tiktokCall(TIKTOK_API.'/v1.3/lead/field/get/?'.http_build_query(
            ['lead_source'=>'INSTANT_FORM']+$scope+['page_id'=>$input['form']]),null,['Access-Token: '.$token],$http,$diagnostic,
            ['advertiser_id'=>$input['advertiser']]);
    }catch(InvalidArgumentException $e){throw tiktokIntakeDiagnostic($e,$diagnostic);}
    if(($data['meta_data']['page_id']??null)!==$input['form']||!is_array($data['fields']??null)||!$data['fields']){
        throw new InvalidArgumentException('TikTok не подтвердил поля этой формы.');
    }
    if(($data['meta_data']['page_name']??'')==='Lead Bridge Test'){
        throw new InvalidArgumentException('Для рабочей отправки выберите отдельную форму.');
    }
    if(!in_array($input['phone_field'],$data['fields'],true)
        ||($input['name_field']!==''&&!in_array($input['name_field'],$data['fields'],true))){
        throw new InvalidArgumentException('Проверьте ключи имени и телефона через «Проверить Form ID».');
    }
    opsRecheck();bridgeBackground($owner);tiktokIntakeRoute($owner,$input['route']);
    if((tiktokConfig()['revision']??null)!==$config['revision'])throw new InvalidArgumentException('Настройки приложения изменились.');
    tiktokIntakeSchema();
    $insert=sql("INSERT OR IGNORE INTO tiktok_sources(app,owner,advertiser,form,library,route,name_field,phone_field,state)
        SELECT ?,?,?,?,?,?,?,?,'prepared' WHERE NOT EXISTS (SELECT 1 FROM archived_routes WHERE id=?)",[
        $config['app_id'],$owner,$input['advertiser'],$input['form'],$input['library'],$input['route'],$input['name_field'],$input['phone_field'],$input['route']
    ]);
    if(!$insert->rowCount())throw new InvalidArgumentException('Для этого кабинета и формы уже есть источник.');
    return (int)db()->lastInsertId();
}
function tiktokIntakeEnable(array $config,string $owner,int $sourceId,?callable $http=null): void {
    $source=tiktokIntakeSource($config,$owner,$sourceId);
    opsRecheck();
    bridgeBackground($owner);
    $route=tiktokIntakeRoute($owner,$source['route']);
    $token=tiktokGrantToken(tiktokGrants($owner,$config),$source['advertiser']);
    $sample=normalize(['lead_id'=>'1','phone'=>'+12025550123']);
    leadPreparation($source['route'],$route,$sample);
    if((tiktokConfig()['revision']??null)!==$config['revision'])throw new InvalidArgumentException('Настройки приложения изменились.');
    if($source['state']==='paused'){
        sql("UPDATE tiktok_sources SET state='active',message='' WHERE id=? AND state='paused' AND subscription<>''
            AND route NOT IN (SELECT id FROM archived_routes)",[$sourceId]);
        return;
    }
    $claim=sql("UPDATE tiktok_sources SET state='registering',started=?,message='Ответ TikTok о подписке ещё не подтверждён.'
        WHERE id=? AND state='prepared' AND route NOT IN (SELECT id FROM archived_routes)",[time(),$sourceId]);
    if(!$claim->rowCount())throw new InvalidArgumentException('Проверьте текущее состояние подписки.');
    $scope=$source['library']===''?['advertiser_id'=>$source['advertiser']]:['library_id'=>$source['library']];
    $detail=$scope+['page_id'=>$source['form'],'access_token'=>$token];
    $diagnostic=[];
    try {
        $data=tiktokCall(TIKTOK_API.'/v1.3/subscription/subscribe/',[
            'app_id'=>$config['app_id'],'secret'=>$config['secret'],'subscribe_entity'=>'LEAD',
            'callback_url'=>tiktokDeliveryUrl(),'subscription_detail'=>$detail
        ],[],$http,$diagnostic,['advertiser_id'=>$source['advertiser']]);
        $subscription=$data['subscription_id']??null;
        if(!tiktokId($subscription))throw new InvalidArgumentException('TikTok не подтвердил ID подписки.');
    }catch(InvalidArgumentException $e){
        $code=$diagnostic['code']??null;
        $httpCode=$diagnostic['http']??0;
        $definite=$httpCode>=200&&$httpCode<500&&in_array($code,[40001,40002],true);
        $message=$e->getMessage().($code?' Код TikTok '.$code.'.':'')
            .(!empty($diagnostic['request_id'])?' Request ID '.$diagnostic['request_id'].'.':'');
        sql('UPDATE tiktok_sources SET state=?,message=? WHERE id=? AND state=?',[$definite?'prepared':'registering',$message,$sourceId,'registering']);
        return;
    }
    db()->exec('BEGIN IMMEDIATE');
    try{
        $route=entity($source['route'],'route');
        $state=!empty($route['active'])&&!routeDeleted($source['route'])&&routeArchivedAt($source['route'])===''?'active':'paused';
        sql("UPDATE tiktok_sources SET state=?,subscription=?,message='' WHERE id=? AND state='registering'",[$state,$subscription,$sourceId]);
        db()->exec('COMMIT');
    }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
}
function tiktokIntakeContext(array $packet,int $depth=0): array {
    if($depth===8)return [];
    $part=[];
    $nested=[];
    $aliases=['advertiserid'=>'advertiser_id','pageid'=>'page_id','formid'=>'form_id','leadid'=>'lead_id','id'=>'generic_id',
        'libraryid'=>'library_id','subscriptionid'=>'subscription_id','adid'=>'ad_id'];
    foreach($packet as $key=>$value){
        $alias=$aliases[strtolower(str_replace(['_','-'],'',(string)$key))]??null;
        if(is_int($value))$value=(string)$value;
        if($alias!==null&&tiktokId($value)&&$value!=='0')$part[$alias][]=$value;
        if(is_string($value)){
            $value=ltrim($value);
            if(str_starts_with($value,'{')||str_starts_with($value,'['))$value=json_decode($value,true,32,JSON_BIGINT_AS_STRING);
        }
        if(is_array($value))$nested[]=tiktokIntakeContext($value,$depth+1);
    }
    $context=array_merge_recursive($part,...$nested);
    if($depth===0){
        // The observed Marketing API envelope calls the lead identifier "id".
        // Leave multiple values for the caller to reject as ambiguous.
        if(!isset($context['lead_id'])&&isset($context['generic_id']))$context['lead_id']=$context['generic_id'];
        unset($context['generic_id']);
    }
    return $context;
}
function tiktokIntakeHint(string $app,array $packet,string $logId='',?string &$outcome=null): ?bool {
    $outcome='app_mismatch';
    if(isset($packet['client_key'])&&(string)$packet['client_key']!==$app)return null;
    $outcome='conflicting_identifiers';
    $context=[];
    foreach(tiktokIntakeContext($packet) as $key=>$values){
        $values=array_values(array_unique($values,SORT_STRING));
        if(count($values)!==1)return null;
        $context[$key]=$values[0];
    }
    $lead=$context['lead_id']??'';
    $form=$context['page_id']??$context['form_id']??'';
    $advertiser=$context['advertiser_id']??'';
    $subscription=$context['subscription_id']??'';
    $library=$context['library_id']??'';
    $outcome='missing_identifiers';
    if($lead===''||($subscription===''&&$advertiser===''&&($library===''||$form==='')))return null;
    if(($context['form_id']??$form)!==$form){$outcome='conflicting_identifiers';return null;}
    $conditions=['app=?',"state IN ('active','paused','registering')"];
    $args=[$app];
    foreach(['subscription'=>$subscription,'advertiser'=>$advertiser,'form'=>$form] as $field=>$value){
        if($value!==''){$conditions[]=$field.'=?';$args[]=$value;}
    }
    if($library!==''){
        $conditions[]=$advertiser!==''?"(library='' OR library=?)":'library=?';
        $args[]=$library;
    }
    tiktokIntakeSchema();
    $sources=sql('SELECT id,state,route,EXISTS (SELECT 1 FROM archived_routes a WHERE a.id=tiktok_sources.route) AS archived
        FROM tiktok_sources WHERE '.implode(' AND ',$conditions).'
        AND route IN (SELECT e.id FROM entities e WHERE e.owner=tiktok_sources.owner AND e.kind=\'route\'
            AND e.id NOT IN (SELECT id FROM deleted_routes)) LIMIT 2',$args)->fetchAll();
    if(!$sources){$outcome='source_not_found';return null;}
    if(count($sources)!==1){$outcome='ambiguous_source';return null;}
    if($sources[0]['archived']){$outcome='source_archived';return true;}
    if($sources[0]['state']==='registering'){$outcome='source_registering';return false;}
    $source=(int)$sources[0]['id'];
    $now=time();
    $logId=preg_match('/^[a-f0-9]{16,64}$/Di',$logId)?$logId:'';
    $insert=sql("INSERT OR IGNORE INTO tiktok_inbox(source,lead,received,next_at,request_id)
        SELECT ?,?,?,?,? WHERE (SELECT COUNT(*) FROM tiktok_inbox WHERE source=? AND state='pending')<2000
        AND NOT EXISTS (SELECT 1 FROM archived_routes WHERE id=?)",
        [$source,$lead,$now,$now,$logId,$source,$sources[0]['route']]);
    if($insert->rowCount()>0){$outcome=$sources[0]['state']==='paused'?'received_paused':'received';return true;}
    if(routeArchivedAt($sources[0]['route'])!==''){$outcome='source_archived';return true;}
    $duplicate=(bool)sql('SELECT 1 FROM tiktok_inbox WHERE source=? AND lead=?',[$source,$lead])->fetchColumn();
    $outcome=$duplicate?'duplicate_webhook':'queue_full';
    return $duplicate;
}
function tiktokIntakeId(mixed $value): string {
    if(is_int($value))$value=(string)$value;
    return tiktokId($value)?$value:'';
}
function tiktokIntakePayload(array $source,string $lead,array $data): array {
    $meta=$data['meta_data']??[];
    $advertiser=tiktokIntakeId($meta['advertiser_id']??null);
    if(tiktokIntakeId($meta['lead_id']??null)!==$lead||tiktokIntakeId($meta['page_id']??null)!==$source['form']
        ||($advertiser!==''&&$advertiser!==$source['advertiser'])||($meta['lead_source']??'INSTANT_FORM')!=='INSTANT_FORM'
        ||!empty($meta['is_test'])){
        throw new InvalidArgumentException('TikTok не подтвердил нужную форму, кабинет или лид.');
    }
    if(!preg_match('/^[1-9][0-9]*$/D',tiktokIntakeId($meta['ad_id']??null))){
        throw new InvalidArgumentException('У лида нет подтверждённого ID объявления. Тестовые заявки не отправляются.');
    }
    $created=$meta['create_time']??null;
    $stamp=0;
    if((is_string($created)||is_int($created))&&preg_match('/^[0-9]{10}$/D',(string)$created))$stamp=(int)$created;
    if(is_string($created)&&preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})?$/D',$created)){
        $stamp=(new DateTimeImmutable($created,new DateTimeZone('UTC')))->getTimestamp();
    }
    if($stamp<(int)$source['started']||$stamp>time()+300)throw new InvalidArgumentException('Время создания лида не подтверждено или лид создан до включения приёма.');
    $answers=$data['lead_data']??null;
    if(is_string($answers))$answers=json_decode($answers,true,32,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
    if(!is_array($answers)||array_is_list($answers))throw new InvalidArgumentException('TikTok вернул ответы в неизвестном формате.');
    $phone=$answers[$source['phone_field']]??'';
    if(is_string($phone)&&preg_match('/^\+?[0-9][0-9 ()-]*$/D',trim($phone))){
        $phone='+'.preg_replace('/^00/','',preg_replace('/[^0-9]/','',$phone));
    }
    $payload=['lead_id'=>$lead,'form_id'=>$source['form'],'advertiser_id'=>$source['advertiser'],
        'name'=>$answers[$source['name_field']]??'','phone'=>$phone];
    foreach(['campaign_id','ad_id','adgroup_id'] as $field){
        $payload[$field]=tiktokIntakeId($meta[$field]??null);
    }
    foreach(['campaign_name','ad_name','adgroup_name'] as $field){
        if(is_string($meta[$field]??null))$payload[$field]=$meta[$field];
    }
    if(is_string($meta['ip']??null))$payload['ip']=$meta['ip'];
    return normalize($payload);
}
function tiktokIntakeExistingLead(string $owner,string $lead): bool {
    return (bool)sql('SELECT 1 FROM leads l JOIN entities e ON e.id=l.route WHERE e.owner=? AND l.external_id=? LIMIT 1',[$owner,$lead])->fetchColumn();
}
function tiktokIntakeRead(array $source,string $lead,string $token,callable $http,array &$diagnostic,bool $trace=false): array {
    $context=$trace?['delivery_source'=>$source]:[];
    $params=['lead_source'=>'INSTANT_FORM','page_id'=>$source['form'],'lead_id'=>$lead];
    $headers=['Access-Token: '.$token];
    $query=http_build_query($params+['advertiser_id'=>$source['advertiser']]);
    try {
        $data=tiktokCall(TIKTOK_API.'/v1.3/lead/get/?'.$query,null,$headers,$http,$diagnostic,$context);
        $meta=$data['meta_data']??[];
        $returned=tiktokIntakeId($meta['lead_id']??null);
        if($returned!==''&&$returned!==$lead&&tiktokIntakeId($meta['page_id']??null)===$source['form']
            &&in_array(tiktokIntakeId($meta['advertiser_id']??null),['',$source['advertiser']],true)
            &&($meta['lead_source']??'INSTANT_FORM')==='INSTANT_FORM'&&empty($meta['is_test'])){
            throw new InvalidArgumentException(TIKTOK_INTAKE_ID_MISMATCH);
        }
        return tiktokIntakePayload($source,$lead,$data);
    }catch(InvalidArgumentException $e){
        if($source['library']===''||!in_array($diagnostic['code']??null,[40001,40002],true))throw $e;
    }
    $diagnostic=[];
    $query=http_build_query($params+['library_id'=>$source['library']]);
    $data=tiktokCall(TIKTOK_API.'/v1.3/lead/get/?'.$query,null,$headers,$http,$diagnostic,$context);
    $payload=tiktokIntakePayload($source,$lead,$data);
    if(tiktokIntakeId($data['meta_data']['advertiser_id']??null)===''){
        // A library may cover multiple advertisers. Validate the returned ad in the selected cabinet.
        if($payload['ad_id']==='')throw new InvalidArgumentException('TikTok не вернул ID объявления для проверки кабинета общей формы.');
        $query=http_build_query(['advertiser_id'=>$source['advertiser'],'filtering'=>json_encode(['ad_ids'=>[$payload['ad_id']]],JSON_THROW_ON_ERROR)]);
        $ads=tiktokCall(TIKTOK_API.'/v1.3/ad/get/?'.$query,null,$headers,$http,$diagnostic,$context);
        $list=$ads['list']??null;
        if(!is_array($list))throw new InvalidArgumentException('TikTok не вернул список объявлений.');
        $matched=array_filter($list,static fn($ad)=>tiktokIntakeId($ad['ad_id']??null)===$payload['ad_id']);
        if(count($matched)!==1)throw new InvalidArgumentException('TikTok не подтвердил объявление в выбранном кабинете.');
    }
    return $payload;
}
function tiktokIntakeFinish(array $source,string $state,string $message=''): void {
    sql('UPDATE tiktok_inbox SET state=?,message=? WHERE source=? AND lead=? AND state=?',[$state,$message,$source['id'],$source['lead'],'pending']);
    sql('DELETE FROM tiktok_recovery_candidate WHERE source=? AND lead=?',[$source['id'],$source['lead']]);
}
function tiktokIntakeTick(?callable $http=null): void {
    $config=tiktokConfig();
    if(!isset($config['app_id']))return;
    tiktokIntakeSchema();
    tiktokRecoverySchema();
    $source=sql("SELECT s.*,i.lead,i.attempts,i.request_id FROM tiktok_inbox i JOIN tiktok_sources s ON s.id=i.source
        JOIN entities e ON e.id=s.route AND e.owner=s.owner JOIN users u ON u.id=s.owner AND u.active=1
        WHERE s.app=? AND s.state='active' AND i.state='pending' AND i.next_at<=?
            AND s.route NOT IN (SELECT id FROM deleted_routes)
        ORDER BY i.next_at,i.received,s.id LIMIT 1",[$config['app_id'],time()])->fetch();
    if(!$source)return;
    $diagnostic=[];
    $trace=static function(string $result)use($source): void {
        tiktokDeliveryTrace('worker',$result,tiktokDeliverySourceIds($source),['webhook_request_id'=>$source['request_id']]);
    };
    $stage='authorization';
    try {
        if(tiktokIntakeExistingLead($source['owner'],$source['lead'])){
            tiktokIntakeFinish($source,'duplicate','Лид уже принят мостом.');
            $trace('duplicate_lead');
            return;
        }
        bridgeBackground($source['owner']);
        tiktokIntakeRoute($source['owner'],$source['route']);
        $token=tiktokGrantToken(tiktokGrants($source['owner'],$config),$source['advertiser']);
        $stage='lead_read';
        $fromExport=false;
        try{
            $payload=tiktokIntakeRead($source,$source['lead'],$token,$http??static fn($url,$body,$headers)=>httpRequest($url,$body,$headers,4),$diagnostic,true);
        }catch(InvalidArgumentException $e){
            if($e->getMessage()!==TIKTOK_INTAKE_ID_MISMATCH||($payload=tiktokRecoveryEvidence($source))===null)throw $e;
            $fromExport=true;
        }
        $stage='dispatch_queue';
        $result='source_changed';
        db()->exec('BEGIN IMMEDIATE');
        try {
            $current=tiktokIntakeSource($config,$source['owner'],(int)$source['id']);
            if($current['state']==='active'&&(tiktokConfig()['revision']??null)===$config['revision']
                &&$current['phone_field']===$source['phone_field']&&$current['name_field']===$source['name_field']){
                bridgeBackground($source['owner']);
                $route=tiktokIntakeRoute($source['owner'],$source['route']);
                $duplicate=tiktokIntakeExistingLead($source['owner'],$source['lead']);
                if(!$duplicate)enqueueUnlocked($source['route'],$route,$payload);
                $result=$duplicate?'duplicate_lead':($fromExport?'dispatch_queued_from_export':'dispatch_queued');
                tiktokIntakeFinish($source,$duplicate?'duplicate':'queued',$duplicate?'Лид уже принят мостом.':'Лид передан в рабочую очередь.');
            }
            db()->exec('COMMIT');
        }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
        $trace($result);
    }catch(InvalidArgumentException|JsonException|BackgroundDenied $e){
        $httpCode=$diagnostic['http']??null;
        $code=$diagnostic['code']??null;
        $message=$e instanceof InvalidArgumentException?$e->getMessage():'Не удалось проверить лид TikTok.';
        if($httpCode&&$httpCode!==200)$message.=' HTTP '.$httpCode.'.';
        if($code)$message.=' Код TikTok '.$code.'.';
        if(!empty($diagnostic['request_id']))$message.=' Request ID '.$diagnostic['request_id'].'.';
        $attempt=(int)$source['attempts']+1;
        if($attempt<5&&($httpCode===0||$httpCode===429||$httpCode>=500)){
            sql('UPDATE tiktok_inbox SET next_at=?,attempts=?,message=? WHERE source=? AND lead=?',[
                time()+30*$attempt,$attempt,$message,$source['id'],$source['lead']
            ]);
            $trace($stage.'_retry');
        }else{
            tiktokIntakeFinish($source,'review',$message);
            $trace($message===TIKTOK_INTAKE_ID_MISMATCH?'lead_read_id_mismatch':$stage.'_review');
        }
    }catch(Throwable $e){
        $trace($stage.'_error');
        throw $e;
    }
}
function tiktokIntakeWorkerTick(bool $runRecovery=true): void {
    static $next=0,$nextRecovery=0;
    if(time()<$next)return;
    $next=time()+2;
    $control=getenv('BRIDGE_CONTROL')?:home();
    if(is_file($control.'/deploy.pause'))return;
    $lock=fopen($control.'/dispatch.lock',getenv('BRIDGE_CONTROL')?'r':'c');
    if(!$lock)return;
    try{
        if(flock($lock,LOCK_EX|LOCK_NB)&&!is_file($control.'/deploy.pause')){
            tiktokIntakeTick();
            if($runRecovery&&time()>=$nextRecovery&&!is_file($control.'/deploy.pause')){
                $nextRecovery=time()+4;
                tiktokRecoveryTick();
            }
        }
    }catch(Throwable $e){error_log('Lead Bridge TikTok intake: '.get_class($e));}
    finally{fclose($lock);}
}
function tiktokIntakeDiagnostic(InvalidArgumentException $error,array $diagnostic): InvalidArgumentException {
    $message=$error->getMessage();
    if($diagnostic['http']??null)$message.=' HTTP '.$diagnostic['http'].'.';
    if($diagnostic['code']??null)$message.=' Код TikTok '.$diagnostic['code'].'.';
    if($diagnostic['request_id']??null)$message.=' Request ID '.$diagnostic['request_id'].'.';
    return new InvalidArgumentException($message);
}

function tiktokIntakeBatchLibrary(array $config,string $owner,array $grants,string $advertiser,string $form,?callable $http): string {
    tiktokRoutingSchema();
    $known=sql('SELECT library FROM tiktok_bindings WHERE owner=? AND app=? AND advertiser=? AND form=?',
        [$owner,$config['app_id'],$advertiser,$form])->fetchColumn();
    if(tiktokId($known))return $known;

    $names=tiktokStoredAccountNames($owner,$config['app_id']);
    $name=$names[$advertiser]??'';
    $uniqueName=$name!==''&&count(array_keys($names,$name,true))===1;
    $verified=sql("SELECT DISTINCT library FROM tiktok_sources WHERE owner=? AND app=? AND advertiser=? AND library<>'' LIMIT 2",
        [$owner,$config['app_id'],$advertiser])->fetchAll(PDO::FETCH_COLUMN);
    if(count($verified)===1&&tiktokId($verified[0]))return $verified[0];

    $byAdvertiser=[];$byName=[];
    $diagnostic=[];
    try{
        for($page=1;$page<=3;$page++){
            $libraries=tiktokLibraries($grants,$advertiser,$page,$http,$diagnostic);
            foreach($libraries as $library){
                $id=$library['library_id'];
                $linked=$library['advertiser_id']??null;
                if($linked===$advertiser)$byAdvertiser[$id]=$id;
                if($linked===null&&$uniqueName&&trim($library['library_name']??'')===$name)$byName[$id]=$id;
            }
            if(count($libraries)<50)break;
        }
    }catch(InvalidArgumentException $e){throw tiktokIntakeDiagnostic($e,$diagnostic);}
    $matches=$byAdvertiser?:$byName;
    if(count($matches)!==1)throw new InvalidArgumentException(
        'Библиотека кабинета не определена однозначно. Укажите её ID через «Подготовить источник TikTok».');
    return reset($matches);
}

function tiktokIntakeBatchStep(array $config,string $owner,array $grants,string $advertiser,string $form,string $routeId,string $step,?callable $http=null): array {
    if(!isset($config['app_id']))throw new InvalidArgumentException('Приложение TikTok не настроено.');
    if(!tiktokId($advertiser)||!tiktokId($form))throw new InvalidArgumentException('Укажите числовые ID кабинета и формы.');
    if(!in_array($step,['prepare','enable'],true))throw new InvalidArgumentException('Неизвестный шаг подключения.');
    tiktokGrantToken($grants,$advertiser);
    $route=tiktokIntakeRoute($owner,$routeId);
    tiktokIntakeSchema();
    $source=sql('SELECT * FROM tiktok_sources WHERE owner=? AND app=? AND advertiser=? AND form=?',
        [$owner,$config['app_id'],$advertiser,$form])->fetch();
    if($source&&$source['route']!==$routeId)throw new InvalidArgumentException('Форма уже подключена к другой связке этого кабинета.');

    $routing=[];
    if($step==='prepare'){
        $library=$source['library']??tiktokIntakeBatchLibrary($config,$owner,$grants,$advertiser,$form,$http);
        $report=tiktokRoutingReport($owner,$config['app_id'],$grants,[
            ['advertiser'=>$advertiser,'form'=>$form,'library'=>$library,'route'=>$routeId]
        ]);
        [$first,$repeat]=$report['cases'];
        if($first['result']!=='ready')throw new InvalidArgumentException($first['detail']);
        if($repeat['result']!=='duplicate')throw new InvalidArgumentException($repeat['detail']);
        $routing=['routing'=>['route'=>$route['name'],'repeat'=>$repeat['result']]];
        if(!$source){
            tiktokIntakeSave($config,$owner,$grants,[
                'advertiser'=>$advertiser,'form'=>$form,'library'=>$library,'route'=>$routeId,
                'name_field'=>'name','phone_field'=>'phone_number'
            ],$http);
            return ['state'=>'prepared','message'=>'Поля формы проверены. Источник подготовлен.']+$routing;
        }
    }
    if(!$source)throw new InvalidArgumentException('Сначала подготовьте источник.');
    if($step==='enable'&&in_array($source['state'],['prepared','paused'],true)){
        tiktokIntakeEnable($config,$owner,(int)$source['id'],$http);
        $source=tiktokIntakeSource($config,$owner,(int)$source['id']);
    }
    $messages=['active'=>'Приём включён.','prepared'=>'Источник подготовлен.',
        'paused'=>'На паузе.','registering'=>'Подписка требует сверки.'];
    return ['state'=>$source['state'],'message'=>$source['message']?:$messages[$source['state']]]+$routing;
}

function tiktokIntakeBatchMutation(string $owner): never {
    try{
        $config=tiktokConfig();
        $result=tiktokIntakeBatchStep($config,$owner,tiktokGrants($owner,$config),
            required($_POST,'advertiser',40),required($_POST,'form',40),
            required($_POST,'route',80),required($_POST,'step',10),
            static fn($url,$body,$headers)=>httpRequest($url,$body,$headers,5));
        audit('tiktok_intake_batch_'.$_POST['step']);
        jsonReply($result);
    }catch(InvalidArgumentException $e){
        jsonReply(['state'=>'blocked','message'=>$e->getMessage()],400);
    }catch(Throwable $e){
        error_log('Lead Bridge bulk TikTok intake: '.get_class($e));
        jsonReply(['state'=>'unknown','message'=>'Результат не подтверждён. Сверьте карточку источника.'],503);
    }
}

function tiktokIntakeBatchCard(array $accounts,array $routes,string $selectedRoute,array $centers,string $selectedBc): void {
    $members=[];
    foreach($centers as $id=>$center)$members[$id]=array_map('strval',array_keys(array_intersect_key($accounts,$center['accounts'])));

    echo '<details'.($selectedRoute!==''?' open':'').'><summary>Подключить общую форму</summary>
      <form method="post" id="tiktok-intake-batch" data-batch-centers="'.h(json_encode((object)$members,JSON_THROW_ON_ERROR)).'">'.csrf().'<fieldset class="intake-batch-fields">
      <p>Выберите кабинеты, на которые расшарена форма. Мост подберёт библиотеку и проверит поля, маршрут и повтор Lead ID без отправки.</p>';
    input('batch_form','Общий Form ID',tiktokIntakeId($_GET['form_id']??null));
    options('batch_route','Общая связка для отправки',$routes,$selectedRoute);
    if($centers)options('batch_center','БЦ для группового подключения',tiktokBcOptions($centers),$selectedBc,false);
    echo '<fieldset class="intake-batch-fields"><legend>Рекламные кабинеты</legend>
      <label><input type="checkbox" id="batch-all">Выбрать все показанные</label>
      <p id="batch-empty" role="status" hidden>В этом БЦ нет доступных кабинетов. Выберите другой БЦ или обновите его кабинеты в разделе Business Center.</p>
      <div class="intake-batch-accounts" id="batch-accounts">';
    $routeOptions='';
    if(count($routes)>1){
        $routeOptions='<option value="">Общая связка</option>';
        foreach($routes as $id=>$name)$routeOptions.='<option value="'.h($id).'">'.h($name).'</option>';
    }
    foreach($accounts as $id=>$label){
        $hidden=$selectedBc!==''&&!in_array((string)$id,$members[$selectedBc],true);
        echo '<div class="intake-batch-account"'.($hidden?' hidden':'').'><label>'
            .'<input type="checkbox" name="batch_account" value="'.h($id).'">'.h($label).'</label>';
        if($routeOptions)echo '<select data-batch-route aria-label="'.h('Связка для '.$label).'" hidden>'.$routeOptions.'</select>';
        echo '<span class="muted" data-batch-result></span></div>';
    }
    echo '</div></fieldset><div class="actions"><button type="submit" disabled>Проверить и подготовить</button>
      <button type="button" class="secondary" id="batch-enable" disabled>Включить приём для готовых кабинетов</button></div>
      </fieldset><p role="status" id="batch-status"></p><noscript>Для группового подключения включите JavaScript или подготовьте источники по одному.</noscript></form></details>';
    ?>
    <script nonce="<?=h($GLOBALS['bridge_nonce'])?>">
    (() => {
        const form = document.getElementById('tiktok-intake-batch');
        const fields = form.querySelector('fieldset');
        const accounts = [...form.querySelectorAll('[name=batch_account]')];
        const all = document.getElementById('batch-all');
        const center = document.getElementById('field_batch_center');
        const members = JSON.parse(form.dataset.batchCenters);
        const empty = document.getElementById('batch-empty');
        const list = document.getElementById('batch-accounts');
        const enable = document.getElementById('batch-enable');
        const prepare = form.querySelector('[type=submit]');
        const status = document.getElementById('batch-status');
        const ready = new Map();
        const row = account => account.closest('.intake-batch-account');
        const overrides = new Map(accounts.map(account => [account, row(account).querySelector('[data-batch-route]')]));
        const outputs = new Map(accounts.map(account => [account, row(account).querySelector('[data-batch-result]')]));
        const visibleAccounts = () => accounts.filter(account => !row(account).hidden);
        function applyCenter() {
            const ids = center?.value ? new Set(members[center.value]) : null;
            for (const account of accounts) row(account).hidden = ids !== null && !ids.has(account.value);
            const hasAccounts = visibleAccounts().length > 0;
            empty.hidden = hasAccounts;
            list.hidden = !hasAccounts;
            all.disabled = prepare.disabled = !hasAccounts;
        }
        applyCenter();
        center?.addEventListener('change', () => {
            for (const account of accounts) account.checked = false;
            applyCenter();
        });
        all.addEventListener('change', () => {
            for (const account of visibleAccounts()) account.checked = all.checked;
        });
        form.addEventListener('change', () => {
            const visible = visibleAccounts();
            const count = visible.filter(account => account.checked).length;
            for (const [account, select] of overrides) {
                if (select) select.hidden = !account.checked;
            }
            all.checked = count > 0 && count === visible.length;
            all.indeterminate = count > 0 && !all.checked;
            ready.clear();
            enable.disabled = true;
            status.textContent = '';
            for (const output of outputs.values()) output.textContent = '';
        });
        async function run(step, selected) {
            if (!selected.length) {
                status.textContent = 'Отметьте хотя бы один кабинет.';
                visibleAccounts()[0]?.focus();
                return;
            }
            const values = new FormData(form);
            const params = new URLSearchParams({
                op:'tiktok_intake_batch_step', csrf:values.get('csrf'),
                form:values.get('batch_form'), step
            });
            fields.disabled = true;
            let checked = 0, active = 0, blocked = 0;
            try {
                for (const account of selected) {
                    const output = outputs.get(account);
                    output.textContent = 'Проверяем…';
                    const route = step === 'enable' ? ready.get(account) : (overrides.get(account)?.value || values.get('batch_route'));
                    params.set('advertiser', account.value);
                    params.set('route', route);
                    let result;
                    try {
                        const response = await fetch('?page=tiktok', {method:'POST', body:params});
                        result = await response.json();
                    } catch {
                        output.textContent = 'Результат не подтверждён. Сверьте карточку источника.';
                        ready.delete(account);
                        status.textContent = 'Подключение остановлено после сбоя. Проверьте карточки источников перед повтором.';
                        return;
                    }
                    if (step === 'prepare' && result.routing?.repeat === 'duplicate' && ['prepared','paused'].includes(result.state)) ready.set(account, route);
                    if (step === 'enable') ready.delete(account);
                    if (result.state === 'active') active++;
                    else if (!ready.has(account)) blocked++;
                    output.textContent = result.message;
                    if (result.routing?.repeat === 'duplicate') {
                        output.textContent += ' Связка: ' + result.routing.route + '. Повтор Lead ID распознан.';
                    }
                    status.textContent = 'Проверено '+(++checked)+' из '+selected.length
                        +'. Готовы к включению: '+ready.size+'. Приём включён: '+active+'. Требуют внимания: '+blocked+'.';
                }
            } finally {
                fields.disabled = false;
                enable.disabled = ready.size === 0;
            }
        }
        form.addEventListener('submit', event => {
            event.preventDefault();
            ready.clear();
            enable.disabled = true;
            for (const output of outputs.values()) output.textContent = '';
            run('prepare', visibleAccounts().filter(account => account.checked));
        });
        enable.addEventListener('click', () => run('enable', [...ready.keys()]));
    })();
    </script>
    <?php
}

function tiktokIntakeMutation(string $op,array $user): bool {
    if($op==='tiktok_intake_batch_step')tiktokIntakeBatchMutation($user['id']);
    if(!in_array($op,['tiktok_intake_save','tiktok_intake_enable','tiktok_intake_pause','tiktok_intake_fields','tiktok_intake_retry'],true))return false;
    $owner=$user['id'];
    $config=tiktokConfig();
    if($op==='tiktok_intake_save'){
        $input=[
            'advertiser'=>required($_POST,'intake_advertiser',40),'form'=>required($_POST,'intake_form',40),
            'library'=>clean($_POST['intake_library']??'',40),'route'=>required($_POST,'intake_route',80),
            'name_field'=>clean($_POST['intake_name']??'name',120),'phone_field'=>required($_POST,'intake_phone',120)
        ];
        $id=tiktokIntakeSave($config,$owner,tiktokGrants($owner,$config),$input);
        $route=$input['route'];
    }else{
        $id=filter_var($_POST['intake_source']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($id===false)throw new InvalidArgumentException('Некорректный источник TikTok.');
        $source=tiktokIntakeSource($config,$owner,$id);
        uiEntity($source['route'],'route');
        $route=$source['route'];
        opsRecheck();bridgeBackground($owner);
        if($op==='tiktok_intake_enable'){
            tiktokIntakeEnable($config,$owner,$id);
        }elseif($op==='tiktok_intake_pause'){
            sql("UPDATE tiktok_sources SET state='paused' WHERE id=? AND owner=? AND state='active'",[$id,$owner]);
        }elseif($op==='tiktok_intake_fields'){
            sql("UPDATE tiktok_sources SET name_field=?,phone_field=? WHERE id=? AND owner=? AND state IN ('paused','prepared')",[
                clean($_POST['intake_name']??'',120),required($_POST,'intake_phone',120),$id,$owner
            ]);
        }else{
            $lead=required($_POST,'intake_lead',40);
            if(!tiktokId($lead))throw new InvalidArgumentException('Некорректный Lead ID.');
            tiktokIntakeRoute($owner,$source['route']);
            if($source['state']!=='active')throw new InvalidArgumentException('Сначала включите приём.');
            sql("UPDATE tiktok_inbox SET state='pending',next_at=?,attempts=0,message=''
                WHERE source=? AND lead=? AND state='review'",[time(),$id,$lead]);
        }
    }
    audit($op);
    redirect(tiktokRouteUrl($route,$id));
}
function tiktokIntakeFormFields(string $name,string $phone): void {
    input('intake_name','Ключ имени',$name,req:false);
    input('intake_phone','Ключ телефона',$phone);
}
function tiktokIntakeCard(array $user,array $config,array $directory,string $selected,array $centers=[],string $selectedBc=''): void {
    $accounts=$selectedBc===''?$directory:array_intersect_key($directory,$centers[$selectedBc]['accounts']);
    tiktokIntakeSchema();
    $owner=$user['id'];
    $routes=uiEntities('route');
    $ownRoutes=[];
    foreach($routes as $id=>$route){
        if(ownerOf($id)===$owner&&!empty($route['active']))$ownRoutes[$id]=$route['name'];
    }
    echo '<div class="card" id="tiktok-intake"><h2>Приём заявок через TikTok API</h2>';
    $selectedRoute=clean($_GET['intake_route']??'',80);
    if(!isset($ownRoutes[$selectedRoute]))$selectedRoute='';
    if($directory&&$ownRoutes){
        tiktokIntakeBatchCard($directory,$ownRoutes,$selectedRoute,$centers,$selectedBc);
    }else echo '<p>Подключите кабинет TikTok и включите связку.</p>';
    if($accounts&&$ownRoutes){
        echo '<details><summary>Подготовить источник TikTok</summary><form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_intake_save">';
        options('intake_advertiser','Кабинет источника',$accounts,$selected);
        input('intake_form','Form ID источника',tiktokIntakeId($_GET['form_id']??null));
        input('intake_library','ID библиотеки (для общей формы)',tiktokIntakeId($_GET['library']??null),req:false);
        options('intake_route','Связка для отправки',$ownRoutes,$selectedRoute);
        echo '<p>По умолчанию используются ключи name и phone_number. Для других полей укажите ключи из отчёта TikTok.</p>';
        tiktokIntakeFormFields('name','phone_number');
        echo '<button>Подготовить приём</button></form></details>';
    }
    tiktokIntakeRouteIndex($user,$config['app_id'],$routes,$selectedBc===''?null:$accounts);
    echo '</div>';
}

function tiktokIntakeSourceControls(array $source,bool $canChange): void {
    $id=$source['id'];
    if($source['message']!=='')echo '<p role="status">'.h($source['message']).'</p>';
    if($source['subscription']!=='')echo '<p>Подписка '.h($source['subscription']).'</p>';
    if($canChange&&$source['state']!=='registering'){
        echo '<form method="post">'.csrf().'<input type="hidden" name="intake_source" value="'.h($id).'">';
        if($source['state']==='active'){
            echo '<button name="op" value="tiktok_intake_pause">Приостановить приём</button>';
        }else{
            echo '<p>Новые заявки из этой формы будут отправляться через указанную связку.</p><button name="op" value="tiktok_intake_enable">Включить приём и отправку</button>';
        }
        echo '</form>';
    }
    if($canChange&&in_array($source['state'],['paused','prepared'],true)){
        echo '<details><summary>Поля формы</summary><form method="post">'.csrf()
            .'<input type="hidden" name="intake_source" value="'.h($id).'">';
        echo '<label>Ключ имени <input name="intake_name" value="'.h($source['name_field']).'"></label>';
        echo '<label>Ключ телефона <input name="intake_phone" value="'.h($source['phone_field']).'" required></label>';
        echo '<button name="op" value="tiktok_intake_fields">Сохранить поля</button></form></details>';
    }
    $recent=sql('SELECT lead,received,state,message,request_id FROM tiktok_inbox WHERE source=? ORDER BY received DESC,rowid DESC LIMIT 10',[$id])->fetchAll();
    $intakeStates=['pending'=>'Ожидает чтения','queued'=>'Передан в очередь','duplicate'=>'Уже принят','review'=>'Требует проверки'];
    if($recent)echo '<h3>Последние уведомления</h3>';
    foreach($recent as $entry){
        $trace=$entry['request_id']===''?'':' · Request ID '.$entry['request_id'];
        echo '<p>'.h(displayDate(gmdate('c',(int)$entry['received'])).' · '.$entry['lead'].' · '.$intakeStates[$entry['state']].$trace.' '.$entry['message']).'</p>';
        if($canChange&&$source['state']==='active'&&$entry['state']==='review'){
            echo '<form method="post">'.csrf().'<input type="hidden" name="intake_source" value="'.h($id).'">'
                .'<input type="hidden" name="intake_lead" value="'.h($entry['lead']).'">'
                .'<button class="secondary" name="op" value="tiktok_intake_retry">Проверить лид ещё раз</button></form>';
        }
    }
}

function tiktokRouteUrl(string $route,?int $source=null): string {
    $url='?page=route&edit='.rawurlencode($route);
    return $source===null?$url.'#route-tiktok':$url.'&tiktok_source='.$source.'#route-tiktok-source';
}

function tiktokIntakeRouteIndex(array $user,string $app,array $routes,?array $accounts): void {
    $admin=$user['role']==='admin';
    $rows=sql("SELECT s.route,s.advertiser,s.state,COUNT(*) AS n FROM tiktok_sources s
        JOIN entities e ON e.id=s.route AND e.owner=s.owner AND e.kind='route'
        WHERE s.app=?".($admin?'':' AND s.owner=?').'
        GROUP BY s.route,s.advertiser,s.state',$admin?[$app]:[$app,$user['id']]);
    $counts=[];
    foreach($rows as $row){
        $route=$row['route'];
        if(!isset($routes[$route])||($accounts!==null&&!isset($accounts[$row['advertiser']])))continue;
        $counts[$route]??=['total'=>0,'active'=>0];
        $counts[$route]['total']+=(int)$row['n'];
        if($row['state']==='active')$counts[$route]['active']+=(int)$row['n'];
    }
    echo '<h3>Подключения по связкам</h3>';
    if(!$counts){
        echo '<p class="muted">'.($accounts===null?'Подключений пока нет.':'В выбранном БЦ нет подключений.').'</p>';
        return;
    }
    uksort($counts,static fn($a,$b)=>strnatcasecmp($routes[$a]['name'],$routes[$b]['name']));
    echo '<table aria-label="Подключения по связкам"><thead><tr><th scope="col">Связка</th><th scope="col">Приём включён</th><th scope="col">Всего подключений</th></tr></thead><tbody>';
    foreach($counts as $id=>$count){
        $name=$routes[$id]['name'];
        echo '<tr><th scope="row"><a href="'.h(tiktokRouteUrl($id)).'">'.h($name).'</a></th><td>'.$count['active'].'</td><td>'.$count['total'].'</td></tr>';
    }
    echo '</tbody></table>';
}

function tiktokRouteCard(string $route,bool $active): void {
    uiEntity($route,'route');
    $viewer=requireUser();
    $owner=ownerOf($route);
    $config=tiktokConfig();
    $app=$config['app_id']??'';
    $canChange=$viewer['id']===$owner;
    echo '<section class="card scroll" id="route-tiktok" aria-labelledby="route-tiktok-heading"><h2 id="route-tiktok-heading">Подключения TikTok API</h2>';
    if($app===''){
        echo '<p class="muted">Приложение TikTok ещё не настроено.</p></section>';
        return;
    }
    if($active&&$canChange){
        echo '<p><a class="button secondary" href="?page=tiktok&amp;intake_route='.rawurlencode($route).'#tiktok-intake">Подключить форму к этой связке</a></p>';
    }
    tiktokIntakeSchema();
    $sources=sql('SELECT * FROM tiktok_sources WHERE app=? AND owner=? AND route=?',[$app,$owner,$route])->fetchAll();
    if(!$sources){
        echo '<p class="muted">У этой связки пока нет подключений TikTok.</p></section>';
        return;
    }
    $grants=tiktokGrants($owner,$config);
    $centers=tiktokBcView(tiktokBcSaved($owner,$config),$grants);
    $names=tiktokDirectoryNames($owner,$app,$centers);
    $states=['active'=>'Приём включён','prepared'=>'Подготовлен','paused'=>'На паузе','registering'=>'Подписка требует сверки'];
    foreach($sources as &$source)$source['cabinet']=$names[$source['advertiser']]??'';
    unset($source);
    usort($sources,static fn($a,$b)=>strnatcasecmp($a['cabinet']?:$a['advertiser'],$b['cabinet']?:$b['advertiser'])
        ?:strcmp($a['form'],$b['form']));
    $selected=filter_var($_GET['tiktok_source']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if($selected!==false){
        $details=array_column($sources,null,'id')[$selected]??null;
        if($details===null){
            echo '<p class="error" role="status">Подключение TikTok недоступно для этой связки.</p>';
        }else{
            echo '<div class="route-tiktok-source" id="route-tiktok-source" tabindex="-1"><h3>'.h($details['cabinet']?:$details['advertiser']).' · '.tiktokIntakeBadge($details['state'],$states).'</h3>';
            echo '<p>Кабинет <code>'.h($details['advertiser']).'</code> · Form ID <code>'.h($details['form']).'</code>';
            if($details['library']!=='')echo ' · Библиотека <code>'.h($details['library']).'</code>';
            echo '</p><p><a href="'.h(tiktokRouteUrl($route)).'">Закрыть сведения</a></p>';
            tiktokIntakeSourceControls($details,$canChange);
            echo '</div>';
        }
    }
    ?>
    <div class="route-tiktok-filters" hidden>
        <label>Поиск по кабинету или Form ID <input type="search" data-source-search autocomplete="off"></label>
        <label>Статус приёма <select data-source-status>
            <option value="">Все статусы</option>
            <?php foreach($states as $state=>$label):?><option value="<?=h($state)?>"><?=h($label)?></option><?php endforeach;?>
        </select></label>
    </div>
    <p class="muted" data-source-count role="status">Подключений: <?=count($sources)?></p>
    <table aria-label="Подключения TikTok этой связки">
        <thead><tr><th scope="col">Кабинет</th><th scope="col">Form ID</th><th scope="col">Статус</th><th scope="col"><span class="sr-only">Действия</span></th></tr></thead>
        <tbody>
        <?php foreach($sources as $source):?>
            <tr data-source-state="<?=h($source['state'])?>">
                <th scope="row" data-source-cabinet><?php if($source['cabinet']!==''):?><strong><?=h($source['cabinet'])?></strong><br><?php endif;?><code><?=h($source['advertiser'])?></code></th>
                <td data-source-form><code><?=h($source['form'])?></code></td>
                <td><?=tiktokIntakeBadge($source['state'],$states)?></td>
                <td><a href="<?=h(tiktokRouteUrl($route,(int)$source['id']))?>" aria-label="<?=h('Открыть '.($source['cabinet']?:$source['advertiser']).', форма '.$source['form'])?>"<?=$selected===(int)$source['id']?' aria-current="true"':''?>>Открыть</a></td>
            </tr>
        <?php endforeach;?>
        </tbody>
    </table>
    </section>
    <script nonce="<?=h($GLOBALS['bridge_nonce'])?>">
    (() => {
        const card = document.getElementById('route-tiktok');
        const filters = card.querySelector('.route-tiktok-filters');
        const search = filters.querySelector('[data-source-search]');
        const state = filters.querySelector('select');
        const rows = [...card.querySelectorAll('[data-source-state]')];
        const count = card.querySelector('[data-source-count]');
        function filter() {
            const query = search.value.trim().toLocaleLowerCase('ru');
            let visible = 0;
            for (const row of rows) {
                const cabinet = row.querySelector('[data-source-cabinet]').textContent.toLocaleLowerCase('ru');
                const form = row.querySelector('[data-source-form]').textContent;
                row.hidden = (state.value !== '' && state.value !== row.dataset.sourceState)
                    || (!cabinet.includes(query) && !form.includes(query));
                if (!row.hidden) visible++;
            }
            count.textContent = visible === 0 ? 'Подключения не найдены.' : 'Показано ' + visible + ' из ' + rows.length;
        }
        search.addEventListener('input', filter);
        state.addEventListener('change', filter);
        filters.hidden = false;
    })();
    </script>
    <?php
}

function tiktokIntakeBadge(string $state,array $states): string {
    $color=match($state){'active'=>' good','registering'=>' warn',default=>''};
    return '<span class="badge'.$color.'">'.h($states[$state]??'Неизвестный статус').'</span>';
}
