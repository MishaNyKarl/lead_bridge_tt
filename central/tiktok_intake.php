<?php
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
    CREATE INDEX IF NOT EXISTS tiktok_sources_owner ON tiktok_sources(app,owner);");
}
function tiktokIntakeSource(array $config,string $owner,int $source): array {
    tiktokIntakeSchema();
    $row=sql('SELECT * FROM tiktok_sources WHERE id=? AND app=? AND owner=?',[$source,$config['app_id']??'',$owner])->fetch();
    if(!$row)throw new InvalidArgumentException('Источник TikTok недоступен.');
    return $row;
}
function tiktokIntakeRoute(string $owner,string $id): array {
    if(ownerOf($id)!==$owner||routeDeleted($id))throw new InvalidArgumentException('Связка недоступна.');
    $route=entity($id,'route');
    if(empty($route['active']))throw new InvalidArgumentException('Сначала включите связку.');
    return $route;
}
function tiktokIntakeSave(array $config,string $owner,array $grants,array $input,?callable $http=null): void {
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
    $data=tiktokCall(TIKTOK_API.'/v1.3/lead/field/get/?'.http_build_query(
        ['lead_source'=>'INSTANT_FORM']+$scope+['page_id'=>$input['form']]),null,['Access-Token: '.$token],$http);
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
        VALUES(?,?,?,?,?,?,?,?,'prepared')",[
        $config['app_id'],$owner,$input['advertiser'],$input['form'],$input['library'],$input['route'],$input['name_field'],$input['phone_field']
    ]);
    if(!$insert->rowCount())throw new InvalidArgumentException('Для этого кабинета и формы уже есть источник.');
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
        sql("UPDATE tiktok_sources SET state='active',message='' WHERE id=? AND state='paused' AND subscription<>''",[$sourceId]);
        return;
    }
    $claim=sql("UPDATE tiktok_sources SET state='registering',started=?,message='Ответ TikTok о подписке ещё не подтверждён.'
        WHERE id=? AND state='prepared'",[time(),$sourceId]);
    if(!$claim->rowCount())throw new InvalidArgumentException('Проверьте текущее состояние подписки.');
    $scope=$source['library']===''?['advertiser_id'=>$source['advertiser']]:['library_id'=>$source['library']];
    $detail=$scope+['page_id'=>$source['form'],'access_token'=>$token];
    $diagnostic=[];
    try {
        $data=tiktokCall(TIKTOK_API.'/v1.3/subscription/subscribe/',[
            'app_id'=>$config['app_id'],'secret'=>$config['secret'],'subscribe_entity'=>'LEAD',
            'callback_url'=>tiktokDeliveryUrl(),'subscription_detail'=>$detail
        ],[],$http,$diagnostic);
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
    sql("UPDATE tiktok_sources SET state='active',subscription=?,message='' WHERE id=? AND state='registering'",[
        $subscription,$sourceId
    ]);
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
function tiktokIntakeHint(string $app,array $packet,string $logId=''): ?bool {
    if(isset($packet['client_key'])&&(string)$packet['client_key']!==$app)return null;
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
    if($lead===''||($subscription===''&&$advertiser===''&&($library===''||$form==='')))return null;
    if(($context['form_id']??$form)!==$form)return null;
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
    $sources=sql('SELECT id,state FROM tiktok_sources WHERE '.implode(' AND ',$conditions).'
        AND route IN (SELECT e.id FROM entities e WHERE e.owner=tiktok_sources.owner AND e.kind=\'route\'
            AND e.id NOT IN (SELECT id FROM deleted_routes)) LIMIT 2',$args)->fetchAll();
    if(count($sources)!==1)return null;
    if($sources[0]['state']==='registering')return false;
    $source=(int)$sources[0]['id'];
    $now=time();
    $logId=preg_match('/^[a-f0-9]{16,64}$/Di',$logId)?$logId:'';
    $insert=sql("INSERT OR IGNORE INTO tiktok_inbox(source,lead,received,next_at,request_id)
        SELECT ?,?,?,?,? WHERE (SELECT COUNT(*) FROM tiktok_inbox WHERE source=? AND state='pending')<2000",
        [$source,$lead,$now,$now,$logId,$source]);
    return $insert->rowCount()>0||(bool)sql('SELECT 1 FROM tiktok_inbox WHERE source=? AND lead=?',[$source,$lead])->fetchColumn();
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
function tiktokIntakeRead(array $source,string $lead,string $token,callable $http,array &$diagnostic): array {
    $params=['lead_source'=>'INSTANT_FORM','page_id'=>$source['form'],'lead_id'=>$lead];
    $headers=['Access-Token: '.$token];
    $query=http_build_query($params+['advertiser_id'=>$source['advertiser']]);
    try {
        $data=tiktokCall(TIKTOK_API.'/v1.3/lead/get/?'.$query,null,$headers,$http,$diagnostic);
        return tiktokIntakePayload($source,$lead,$data);
    }catch(InvalidArgumentException $e){
        if($source['library']===''||!in_array($diagnostic['code']??null,[40001,40002],true))throw $e;
    }
    $diagnostic=[];
    $query=http_build_query($params+['library_id'=>$source['library']]);
    $data=tiktokCall(TIKTOK_API.'/v1.3/lead/get/?'.$query,null,$headers,$http,$diagnostic);
    $payload=tiktokIntakePayload($source,$lead,$data);
    if(tiktokIntakeId($data['meta_data']['advertiser_id']??null)===''){
        // A library may cover multiple advertisers. Validate the returned ad in the selected cabinet.
        if($payload['ad_id']==='')throw new InvalidArgumentException('TikTok не вернул ID объявления для проверки кабинета общей формы.');
        $query=http_build_query(['advertiser_id'=>$source['advertiser'],'filtering'=>json_encode(['ad_ids'=>[$payload['ad_id']]],JSON_THROW_ON_ERROR)]);
        $ads=tiktokCall(TIKTOK_API.'/v1.3/ad/get/?'.$query,null,$headers,$http,$diagnostic);
        $list=$ads['list']??null;
        if(!is_array($list))throw new InvalidArgumentException('TikTok не вернул список объявлений.');
        $matched=array_filter($list,static fn($ad)=>tiktokIntakeId($ad['ad_id']??null)===$payload['ad_id']);
        if(count($matched)!==1)throw new InvalidArgumentException('TikTok не подтвердил объявление в выбранном кабинете.');
    }
    return $payload;
}
function tiktokIntakeFinish(array $source,string $state,string $message=''): void {
    sql('UPDATE tiktok_inbox SET state=?,message=? WHERE source=? AND lead=? AND state=?',[$state,$message,$source['id'],$source['lead'],'pending']);
}
function tiktokIntakeTick(?callable $http=null): void {
    $config=tiktokConfig();
    if(!isset($config['app_id']))return;
    tiktokIntakeSchema();
    $source=sql("SELECT s.*,i.lead,i.attempts FROM tiktok_inbox i JOIN tiktok_sources s ON s.id=i.source
        JOIN entities e ON e.id=s.route AND e.owner=s.owner JOIN users u ON u.id=s.owner AND u.active=1
        WHERE s.app=? AND s.state='active' AND i.state='pending' AND i.next_at<=?
            AND s.route NOT IN (SELECT id FROM deleted_routes)
        ORDER BY i.next_at,i.received,s.id LIMIT 1",[$config['app_id'],time()])->fetch();
    if(!$source)return;
    $diagnostic=[];
    try {
        if(tiktokIntakeExistingLead($source['owner'],$source['lead'])){
            tiktokIntakeFinish($source,'duplicate','Лид уже принят мостом.');
            return;
        }
        bridgeBackground($source['owner']);
        tiktokIntakeRoute($source['owner'],$source['route']);
        $token=tiktokGrantToken(tiktokGrants($source['owner'],$config),$source['advertiser']);
        $payload=tiktokIntakeRead($source,$source['lead'],$token,$http??static fn($url,$body,$headers)=>httpRequest($url,$body,$headers,4),$diagnostic);
        db()->exec('BEGIN IMMEDIATE');
        try {
            $current=tiktokIntakeSource($config,$source['owner'],(int)$source['id']);
            if($current['state']==='active'&&(tiktokConfig()['revision']??null)===$config['revision']
                &&$current['phone_field']===$source['phone_field']&&$current['name_field']===$source['name_field']){
                bridgeBackground($source['owner']);
                $route=tiktokIntakeRoute($source['owner'],$source['route']);
                $duplicate=tiktokIntakeExistingLead($source['owner'],$source['lead']);
                if(!$duplicate)enqueueUnlocked($source['route'],$route,$payload);
                tiktokIntakeFinish($source,$duplicate?'duplicate':'queued',$duplicate?'Лид уже принят мостом.':'Лид передан в рабочую очередь.');
            }
            db()->exec('COMMIT');
        }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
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
        }else tiktokIntakeFinish($source,'review',$message);
    }
}
function tiktokIntakeWorkerTick(): void {
    static $next=0;
    if(time()<$next)return;
    $next=time()+2;
    $control=getenv('BRIDGE_CONTROL')?:home();
    if(is_file($control.'/deploy.pause'))return;
    $lock=fopen($control.'/dispatch.lock',getenv('BRIDGE_CONTROL')?'r':'c');
    if(!$lock)return;
    try{
        if(flock($lock,LOCK_EX|LOCK_NB)&&!is_file($control.'/deploy.pause'))tiktokIntakeTick();
    }catch(Throwable $e){error_log('Lead Bridge TikTok intake: '.get_class($e));}
    finally{fclose($lock);}
}
function tiktokIntakeMutation(string $op,array $user): bool {
    if(!in_array($op,['tiktok_intake_save','tiktok_intake_enable','tiktok_intake_pause','tiktok_intake_fields','tiktok_intake_retry'],true))return false;
    $owner=$user['id'];
    $config=tiktokConfig();
    if($op==='tiktok_intake_save'){
        $input=[
            'advertiser'=>required($_POST,'intake_advertiser',40),'form'=>required($_POST,'intake_form',40),
            'library'=>clean($_POST['intake_library']??'',40),'route'=>required($_POST,'intake_route',80),
            'name_field'=>clean($_POST['intake_name']??'name',120),'phone_field'=>required($_POST,'intake_phone',120)
        ];
        tiktokIntakeSave($config,$owner,tiktokGrants($owner,$config),$input);
    }else{
        $id=filter_var($_POST['intake_source']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($id===false)throw new InvalidArgumentException('Некорректный источник TikTok.');
        $source=tiktokIntakeSource($config,$owner,$id);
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
    redirect('?page=tiktok#tiktok-intake');
}
function tiktokIntakeFormFields(string $name,string $phone): void {
    input('intake_name','Ключ имени',$name,req:false);
    input('intake_phone','Ключ телефона',$phone);
}
function tiktokIntakeCard(array $user,array $config,array $accounts,string $selected): void {
    tiktokIntakeSchema();
    $owner=$user['id'];
    $app=$config['app_id'];
    $routes=uiEntities('route');
    $ownRoutes=[];
    foreach($routes as $id=>$route){
        if(ownerOf($id)===$owner&&!empty($route['active']))$ownRoutes[$id]=$route['name'];
    }
    echo '<div class="card" id="tiktok-intake"><h2>Приём заявок через TikTok API</h2>';
    if($accounts&&$ownRoutes){
        $selectedRoute=clean($_GET['intake_route']??'',80);
        echo '<details'.($selectedRoute!==''?' open':'').'><summary>Подготовить источник TikTok</summary><form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_intake_save">';
        options('intake_advertiser','Кабинет источника',$accounts,$selected);
        input('intake_form','Form ID источника',tiktokIntakeId($_GET['form_id']??null));
        input('intake_library','ID библиотеки (для общей формы)',tiktokIntakeId($_GET['library']??null),req:false);
        options('intake_route','Связка для отправки',$ownRoutes,$selectedRoute);
        echo '<p>По умолчанию используются ключи name и phone_number. Для других полей укажите ключи из отчёта TikTok.</p>';
        tiktokIntakeFormFields('name','phone_number');
        echo '<button>Подготовить приём</button></form></details>';
    }else echo '<p>Подключите кабинет TikTok и включите связку.</p>';
    $sources=isAdmin()
        ?sql('SELECT * FROM tiktok_sources WHERE app=? ORDER BY id DESC',[$app])
        :sql('SELECT * FROM tiktok_sources WHERE app=? AND owner=? ORDER BY id DESC',[$app,$owner]);
    $states=['prepared'=>'Подготовлен','registering'=>'Подписка требует сверки','active'=>'Приём включён','paused'=>'На паузе'];
    foreach($sources as $source){
        $id=$source['id'];
        $canChange=$source['owner']===$owner;
        $route=$routes[$source['route']]['name']??'Связка недоступна';
        echo '<details><summary>'.h($route.' · '.($accounts[$source['advertiser']]??$source['advertiser']).' · '.$source['form'].' · '.$states[$source['state']]).'</summary>';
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
            // These controls are inside a labelled form but repeat across sources.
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
        echo '</details>';
    }
    echo '</div>';
}
