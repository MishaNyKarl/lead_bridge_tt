<?php
function tiktokDeliveryUrl(): string {return rtrim(setting('base_url'),'/').'/action.php';}
function tiktokDeliveryEnabled(array $config): bool {
    return isset($config['app_id'])&&setting('tiktok_delivery_probe')===$config['app_id'];
}
function tiktokDeliveryNotificationRequest(array $server): bool {
    return ($server['REQUEST_METHOD']??'')==='POST'
        &&!isset($server['HTTP_X_BRIDGE_SECRET'])
        &&($server['REQUEST_URI']??'')==='/action.php'
        &&str_starts_with(strtolower($server['CONTENT_TYPE']??''),'application/json')
        &&preg_match('/^[a-f0-9]{16,64}$/Di',$server['HTTP_X_TT_LOGID']??'')===1;
}
function tiktokDeliverySigned(string $body,string $header,string $secret,int $now): bool {
    return tiktokDeliverySignatureStatus($body,$header,$secret,$now)==='verified';
}
function tiktokDeliverySignatureStatus(string $body,string $header,string $secret,int $now): string {
    if($header==='')return 'missing_signature';
    if(strlen($header)>200||!preg_match('/^t=([0-9]{10}),\s*s=([a-f0-9]{64})$/Di',$header,$parts))return 'invalid_signature_format';
    if(abs($now-(int)$parts[1])>300)return 'signature_timestamp_outside_window';
    return $secret!==''&&hash_equals(hash_hmac('sha256',$parts[1].'.'.$body,$secret),strtolower($parts[2]))
        ?'verified':'signature_mismatch';
}
function tiktokDeliveryProbeLog(array $server,string $handler,string $result,array $packet=[],string $testLead=''): void {
    $knownHeaders=['HTTP_TIKTOK_SIGNATURE','HTTP_X_TIKTOK_SIGNATURE','HTTP_X_TT_SIGNATURE','HTTP_X_SIGNATURE',
        'HTTP_SIGNATURE','HTTP_X_TT_LOGID','HTTP_WEBHOOK_SCHEMA_VERSION'];
    $headers=array_values(array_filter($knownHeaders,static fn($name)=>isset($server[$name])));
    $diagnostic=[
        'handler'=>$handler,'result'=>$result,'headers_present'=>$headers
    ];
    $knownFields=['event','event_type','data','content','payload','message','lead','leads','lead_id',
        'advertiser_id','page_id','form_id','meta_data','subscription_id','subscribe_entity','client_key'];
    foreach($knownFields as $field){
        if(array_key_exists($field,$packet))$diagnostic['field_types'][$field]=gettype($packet[$field]);
    }
    if($packet)$diagnostic['identifier_fields']=array_keys(tiktokIntakeContext($packet));
    if($testLead!=='')$diagnostic['test_lead_fields']=tiktokDeliveryTestLeadFields($packet,$testLead);
    error_log('Lead Bridge TikTok ingress '.json_encode($diagnostic,JSON_THROW_ON_ERROR));
}
function tiktokDeliveryTraceSchema(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS tiktok_delivery_trace (
        id INTEGER PRIMARY KEY, phase TEXT NOT NULL, received TEXT NOT NULL, lead TEXT NOT NULL, data TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS tiktok_delivery_trace_phase ON tiktok_delivery_trace(phase,id);
    CREATE INDEX IF NOT EXISTS tiktok_delivery_trace_lead ON tiktok_delivery_trace(lead,id);");
}
function tiktokDeliveryTrace(string $phase,string $result,array $ids=[],array $metrics=[],array $server=[]): void {
    try {
        $entry=['result'=>$result];
        foreach(['lead_id','advertiser_id','page_id','library_id','subscription_id'] as $key){
            $value=$ids[$key]??null;
            if(is_string($value)&&preg_match('/^[0-9]{16,40}$/D',$value))$entry[$key]=$value;
        }
        foreach(['http','provider_code'] as $key){
            if(is_int($metrics[$key]??null))$entry[$key]=$metrics[$key];
        }
        foreach(['webhook_request_id'=>$server['HTTP_X_TT_LOGID']??$metrics['webhook_request_id']??null,
                 'api_request_id'=>$metrics['api_request_id']??null] as $key=>$value){
            if(is_string($value)&&preg_match('/^[a-f0-9]{16,64}$/Di',$value))$entry[$key]=$value;
        }
        $ray=$server['HTTP_CF_RAY']??'';
        if(is_string($ray)&&preg_match('/^[a-f0-9]{16}(?:-[a-z]{3})?$/Di',$ray))$entry['cf_ray']=$ray;
        tiktokDeliveryTraceSchema();
        sql('INSERT INTO tiktok_delivery_trace(phase,received,lead,data) VALUES(?,?,?,?)',
            [$phase,gmdate('c'),$entry['lead_id']??'',json_encode($entry,JSON_THROW_ON_ERROR)]);
        sql('DELETE FROM tiktok_delivery_trace WHERE phase=? AND id<=(SELECT id FROM tiktok_delivery_trace
            WHERE phase=? ORDER BY id DESC LIMIT 1 OFFSET 1000)',[$phase,$phase]);
    }catch(Throwable $e){
        // Diagnostics must not change the webhook acknowledgement or worker state.
        error_log('Lead Bridge TikTok: не удалось записать этап доставки');
    }
}
function tiktokDeliverySourceIds(array $source): array {
    return ['lead_id'=>$source['lead'],'advertiser_id'=>$source['advertiser'],'page_id'=>$source['form'],
        'library_id'=>$source['library'],'subscription_id'=>$source['subscription']];
}
function tiktokDeliveryReply(array $response,int $http,string $result,array $packet=[]): never {
    $ids=[];
    foreach(tiktokIntakeContext($packet) as $key=>$values){
        $unique=array_unique($values,SORT_STRING);
        if(count($unique)===1)$ids[$key]=reset($unique);
    }
    $ids['page_id']??=$ids['form_id']??null;
    tiktokDeliveryTrace($http<400?'webhook':'rejected',$result,$ids,['http'=>$http],$_SERVER);
    jsonReply($response,$http);
}
function tiktokDeliveryTraceUnrecognized(): void {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||isset($_SERVER['HTTP_X_BRIDGE_SECRET'])
        ||parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)!=='/action.php')return;
    if(!isset($_SERVER['HTTP_X_TT_LOGID'])&&!isset($_SERVER['HTTP_WEBHOOK_SCHEMA_VERSION'])
        &&!isset($_SERVER['HTTP_X_TIKTOK_SIGNATURE'])&&!isset($_SERVER['HTTP_X_TT_SIGNATURE']))return;
    register_shutdown_function(static function(): void {
        tiktokDeliveryTrace('rejected','unrecognized_webhook_headers',[],['http'=>http_response_code()],$_SERVER);
    });
}
function tiktokDeliveryTestLeadFields(array $packet,string $lead,int $depth=0,string $parent=''): array {
    if($depth===8)return [];
    $keys=[];
    foreach($packet as $key=>$value){
        if((is_string($value)||is_int($value))&&(string)$value===$lead){
            $field=is_string($key)?$key:$parent;
            if(preg_match('/^[a-zA-Z_]{1,32}$/D',$field))$keys[]=$field;
            continue;
        }
        if(is_string($value)){
            $value=ltrim($value);
            if(str_starts_with($value,'{')||str_starts_with($value,'['))$value=json_decode($value,true,32,JSON_BIGINT_AS_STRING);
        }
        if(is_array($value))$keys=array_merge($keys,tiktokDeliveryTestLeadFields($value,$lead,$depth+1,is_string($key)?$key:$parent));
    }
    return array_values(array_unique($keys,SORT_STRING));
}
function tiktokDeliveryContext(array $payload): array {
    $context=[];
    foreach(['advertiser_id','library_id','page_id','form_id','lead_id','ad_id'] as $key){
        $values=[];
        foreach($payload as $part){
            $value=is_array($part)?($part[$key]??null):null;
            if(is_int($value))$value=(string)$value;
            if(tiktokId($value))$values[]=$value;
        }
        $values=array_values(array_unique($values,SORT_STRING));
        if(count($values)>1)return [];
        if($values)$context[$key]=$values[0];
    }
    if(isset($context['page_id'],$context['form_id'])&&$context['page_id']!==$context['form_id'])return [];
    return $context;
}
function tiktokDeliverySchema(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS tiktok_delivery_probe (
        receipt TEXT PRIMARY KEY, app TEXT NOT NULL, owner TEXT NOT NULL, received TEXT NOT NULL, data TEXT NOT NULL
    )');
}
function tiktokDeliveryPacket(string $body): array {
    $packet=json_decode($body,true,32,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
    if(!is_array($packet)||array_is_list($packet))throw new InvalidArgumentException('Invalid event');
    return $packet;
}
function tiktokDeliveryPacketContext(array $packet): array {
    $content=$packet['content']??null;
    $data=$packet['data']??null;
    if(is_string($content))$content=json_decode($content,true,32,JSON_BIGINT_AS_STRING);
    if(is_string($data))$data=json_decode($data,true,32,JSON_BIGINT_AS_STRING);
    if(is_array($data)&&array_is_list($data)&&count($data)===1)$data=$data[0];
    return tiktokDeliveryContext([$packet,$content,$data,$packet['meta_data']??null,$content['meta_data']??null,$data['meta_data']??null]);
}
function tiktokDeliveryNotificationIds(array $packet,int $depth=0): array {
    if($depth===8)return [];
    $ids=[];
    foreach($packet as $value){
        if(is_int($value))$value=(string)$value;
        if(tiktokId($value)){
            $ids[$value]=true;
            continue;
        }
        if(is_string($value)){
            $value=ltrim($value);
            if(str_starts_with($value,'{')||str_starts_with($value,'[')){
                $value=json_decode($value,true,32,JSON_BIGINT_AS_STRING);
            }
        }
        if(is_array($value))$ids+=tiktokDeliveryNotificationIds($value,$depth+1);
    }
    return $ids;
}
function tiktokDeliveryMatchNotification(string $app,array $packet,string $logId,?string &$matchedLead=null): bool {
    if(isset($packet['client_key'])&&$packet['client_key']!==$app)return false;
    $context=tiktokDeliveryPacketContext($packet);
    tiktokDeliveryTestSchema();
    $candidates=isset($context['lead_id'])?[$context['lead_id']=>true]:tiktokDeliveryNotificationIds($packet);
    if(!$candidates)return false;
    $tests=sql("SELECT owner,advertiser,form,lead FROM tiktok_delivery_tests
        WHERE app=? AND state='lead_created' AND subscription<>'' ORDER BY rowid DESC LIMIT 100",[$app])->fetchAll();
    $matches=array_values(array_filter($tests,static fn($test)=>isset($candidates[$test['lead']])));
    if(count($matches)!==1)return false;
    $test=$matches[0];
    if(($context['advertiser_id']??$test['advertiser'])!==$test['advertiser']
        ||($context['page_id']??$context['form_id']??$test['form'])!==$test['form'])return false;
    $receipt=['lead_id'=>$test['lead'],'advertiser_id'=>$test['advertiser'],'page_id'=>$test['form'],
        'request_id'=>$logId,'result'=>'Уведомление совпало с тестовым лидом, подтверждённым TikTok API'];
    tiktokDeliverySchema();
    sql('INSERT OR IGNORE INTO tiktok_delivery_probe VALUES(?,?,?,?,?)',[
        hash('sha256',$app.'|notification|'.$test['lead']),$app,$test['owner'],gmdate('c'),json_encode($receipt,JSON_THROW_ON_ERROR)
    ]);
    $matchedLead=$test['lead'];
    return true;
}
function tiktokDeliveryRecord(string $app,string $body,string $logId): void {
    $packet=tiktokDeliveryPacket($body);
    if(isset($packet['client_key'])&&$packet['client_key']!==$app)throw new InvalidArgumentException('Wrong app');
    $context=tiktokDeliveryPacketContext($packet);
    $form=$context['page_id']??$context['form_id']??'';
    $advertiser=$context['advertiser_id']??'';
    $library=$context['library_id']??'';
    $owner='';$result='Кабинет или форма не подтверждены';
    tiktokDeliveryTestSchema();
    $testOwners=$form===''?[]:sql("SELECT DISTINCT owner FROM tiktok_delivery_tests WHERE app=? AND form=? AND (advertiser=? OR ?='')",[$app,$form,$advertiser,$advertiser])->fetchAll(PDO::FETCH_COLUMN);
    if(count($testOwners)===1)$owner=$testOwners[0];
    tiktokRoutingSchema();
    tiktokDeliverySchema();
    if($form!==''&&$advertiser!==''){
        $matches=sql('SELECT owner,route,library FROM tiktok_bindings WHERE app=? AND advertiser=? AND form=?',[$app,$advertiser,$form])->fetchAll();
        if(count($matches)===1&&($library===''||$library===$matches[0]['library'])
            &&ownerOf($matches[0]['route'])===$matches[0]['owner']&&!routeDeleted($matches[0]['route'])){
            $owner=$matches[0]['owner'];
            $result='Кабинет и форма совпали с привязкой для проверки';
            $context['route']=$matches[0]['route'];
        }else $result='У кабинета и формы нет однозначной привязки';
    }
    $context['result']=$result;
    if(preg_match('/^[a-f0-9]{16,64}$/Di',$logId))$context['request_id']=$logId;
    // Keep only identifiers and a fixed diagnostic. Signed requests never enqueue leads.
    sql('INSERT OR IGNORE INTO tiktok_delivery_probe VALUES(?,?,?,?,?)',[
        hash('sha256',$app.'|'.$body),$app,$owner,gmdate('c'),json_encode($context,JSON_THROW_ON_ERROR)
    ]);
    sql('DELETE FROM tiktok_delivery_probe WHERE rowid IN (SELECT rowid FROM tiktok_delivery_probe WHERE app=? AND owner=? ORDER BY rowid DESC LIMIT -1 OFFSET 100)',[$app,$owner]);
}
function tiktokDeliveryEndpoint(): never {
    if($_SERVER['REQUEST_METHOD']!=='POST')tiktokDeliveryReply(['status'=>'method_not_allowed'],405,'method_not_allowed');
    $config=tiktokConfig();
    if(!$config)tiktokDeliveryReply(['status'=>'disabled'],404,'disabled');
    $probe=tiktokDeliveryEnabled($config);
    $body=file_get_contents('php://input',false,null,0,65537);
    if($body===false||strlen($body)>65536){
        tiktokDeliveryProbeLog($_SERVER,'tiktok','invalid_size');
        tiktokDeliveryReply(['status'=>'invalid_size'],413,'invalid_size');
    }
    $signature=tiktokDeliverySignatureStatus($body,$_SERVER['HTTP_TIKTOK_SIGNATURE']??'',$config['secret'],time());
    if($signature==='missing_signature'&&!isset($_SERVER['HTTP_TIKTOK_SIGNATURE'])&&tiktokDeliveryNotificationRequest($_SERVER)){
        try{$packet=tiktokDeliveryPacket($body);}
        catch(InvalidArgumentException|JsonException $e){
            tiktokDeliveryProbeLog($_SERVER,'tiktok','invalid_notification');
            tiktokDeliveryReply(['status'=>'invalid_event'],400,'invalid_event');
        }
        $matchedLead=null;
        if($probe&&tiktokDeliveryMatchNotification($config['app_id'],$packet,$_SERVER['HTTP_X_TT_LOGID'],$matchedLead)){
            tiktokDeliveryProbeLog($_SERVER,'tiktok','test_lead_matched',$packet,$matchedLead);
            tiktokDeliveryReply(['status'=>'ok'],200,'test_lead_matched',$packet);
        }
        $accepted=tiktokIntakeHint($config['app_id'],$packet,$_SERVER['HTTP_X_TT_LOGID'],$outcome);
        if($accepted===true)tiktokDeliveryReply(['status'=>'ok'],200,$outcome,$packet);
        tiktokDeliveryProbeLog($_SERVER,'tiktok','unmatched_notification',$packet);
        tiktokDeliveryReply(['status'=>'notification_not_queued'],503,$outcome,$packet);
    }
    if($signature!=='verified'){
        tiktokDeliveryProbeLog($_SERVER,'tiktok',$signature);
        tiktokDeliveryReply(['status'=>'invalid_signature'],401,$signature);
    }
    try {
        $packet=tiktokDeliveryPacket($body);
        $accepted=tiktokIntakeHint($config['app_id'],$packet,$_SERVER['HTTP_X_TT_LOGID']??'',$outcome);
        if($accepted===true)tiktokDeliveryReply(['status'=>'ok'],200,$outcome,$packet);
        if($accepted===false)tiktokDeliveryReply(['status'=>'notification_not_queued'],503,$outcome,$packet);
        if(!$probe)tiktokDeliveryReply(['status'=>'no_matching_source'],404,$outcome,$packet);
        tiktokDeliveryRecord($config['app_id'],$body,$_SERVER['HTTP_X_TT_LOGID']??'');
    }
    catch(InvalidArgumentException|JsonException $e){
        tiktokDeliveryProbeLog($_SERVER,'tiktok','invalid_event');
        tiktokDeliveryReply(['status'=>'invalid_event'],400,'invalid_event');
    }
    tiktokDeliveryProbeLog($_SERVER,'tiktok','accepted');
    tiktokDeliveryReply(['status'=>'ok'],200,'probe_only',$packet);
}
function tiktokDeliveryTraceCard(): void {
    if(!isAdmin())return;
    tiktokDeliveryTraceSchema();
    $lead=tiktokId($_GET['delivery_lead']??null)?$_GET['delivery_lead']:'';
    $rows=$lead===''
        ?sql('SELECT * FROM tiktok_delivery_trace ORDER BY id DESC LIMIT 50')
        :sql('SELECT * FROM tiktok_delivery_trace WHERE lead=? ORDER BY id DESC LIMIT 50',[$lead]);
    $phases=['webhook'=>'Входящий вебхук','rejected'=>'Отказ на входе','api'=>'Запрос к TikTok','worker'=>'Обработка лида',
        'recovery'=>'Резервная сверка'];
    $labels=[
        'received'=>'Уведомление принято','received_paused'=>'Принято, источник на паузе',
        'duplicate_webhook'=>'Повтор уведомления','test_lead_matched'=>'Получен тестовый лид',
        'probe_only'=>'Только проверка доставки','source_not_found'=>'Источник не найден',
        'ambiguous_source'=>'Найдено несколько источников','source_registering'=>'Подписка ещё не подтверждена',
        'source_archived'=>'Связка в архиве',
        'app_mismatch'=>'Другое приложение','missing_identifiers'=>'Не хватает идентификаторов',
        'conflicting_identifiers'=>'Идентификаторы противоречат друг другу','queue_full'=>'Очередь источника заполнена',
        'invalid_event'=>'Формат уведомления отклонён','invalid_size'=>'Слишком большой запрос',
        'missing_signature'=>'Нет подписи','invalid_signature_format'=>'Неверный формат подписи',
        'signature_mismatch'=>'Подпись не совпала','signature_timestamp_outside_window'=>'Время подписи вне допустимого окна',
        'unrecognized_webhook_headers'=>'Запрос с признаками TikTok прошёл мимо обработчика вебхуков',
        'dispatch_queued'=>'Лид поставлен в очередь отправки','duplicate_lead'=>'Лид уже есть в журнале',
        'source_changed'=>'Настройки источника изменились во время обработки',
        'advertiser_lead_read_ok'=>'Лид прочитан через кабинет','advertiser_lead_read_failed'=>'Чтение через кабинет завершилось ошибкой',
        'library_lead_read_ok'=>'Лид прочитан через библиотеку','library_lead_read_failed'=>'Чтение через библиотеку завершилось ошибкой',
        'ad_check_ok'=>'TikTok ответил на запрос объявления','ad_check_failed'=>'Ошибка запроса объявления',
        'lead_read_review'=>'Лид требует проверки','lead_read_retry'=>'Запланирована повторная попытка чтения',
        'authorization_review'=>'Доступ к источнику требует проверки','dispatch_queue_review'=>'Не удалось поставить лид в очередь',
        'recovery_create_ok'=>'Запрошена выгрузка лидов','recovery_create_failed'=>'Ошибка создания выгрузки',
        'recovery_status_ok'=>'TikTok вернул статус выгрузки','recovery_status_failed'=>'Ошибка проверки статуса выгрузки',
        'recovery_download_ok'=>'Выгрузка прочитана','recovery_download_failed'=>'Выгрузку прочитать не удалось',
        'recovery_discovered'=>'Lead ID найден в резервной выгрузке',
        'recovery_format_unsupported'=>'Формат выгрузки не поддерживается','recovery_task_failed'=>'TikTok не подготовил выгрузку',
        'lead_read_id_mismatch'=>'TikTok вернул другой Lead ID',
        'dispatch_queued_from_export'=>'Заявка передана в очередь по уже скачанной точной строке',
        'recovery_download_retry'=>'Запланирована повторная загрузка готовой выгрузки',
        'recovery_status_retry'=>'Запланирована повторная проверка готовности выгрузки',
        'recovery_create_retry'=>'Создание выгрузки отложено после ответа о лимите',
        'recovery_exact_export_queued'=>'Точная строка из выгрузки передана в очередь',
        'recovery_exact_export_review'=>'Точная строка требует проверки полей'
    ];
    $keys=['lead_id'=>'Lead ID','advertiser_id'=>'Кабинет','page_id'=>'Form ID','library_id'=>'Библиотека',
        'subscription_id'=>'Подписка','http'=>'HTTP','provider_code'=>'Код TikTok','webhook_request_id'=>'Request ID вебхука',
        'api_request_id'=>'Request ID API','cf_ray'=>'Cloudflare Ray ID'];
    echo '<details id="tiktok-delivery-trace"'.($lead!==''?' open':'').'><summary>Журнал доставки TikTok</summary>';
    echo '<form method="get" action="#tiktok-delivery-trace"><input type="hidden" name="page" value="tiktok">';
    input('delivery_lead','Найти по Lead ID',$lead);
    echo '<button>Найти</button> <a class="button secondary" href="?page=tiktok#tiktok-delivery-trace">Очистить поиск</a></form>';
    echo '<p class="muted">Последние 50 записей. Запросы, остановленные до Lead Bridge, здесь не видны.</p>';
    echo '<div class="scroll"><table><thead><tr><th>Время</th><th>Этап</th><th>Результат</th><th>Идентификаторы</th></tr></thead><tbody>';
    $found=false;
    foreach($rows as $row){
        $found=true;
        $event=json_decode($row['data'],true,16,JSON_THROW_ON_ERROR);
        $details=[];
        foreach($keys as $key=>$label)if(isset($event[$key]))$details[]=h($label.' '.$event[$key]);
        echo '<tr><td>'.h(displayDate($row['received'])).'</td><td>'.h($phases[$row['phase']]).'</td><td>'
            .h($labels[$event['result']]??$event['result']).'</td><td>'.implode('<br>',$details).'</td></tr>';
    }
    if(!$found)echo '<tr><td colspan="4">Подходящих записей пока нет.</td></tr>';
    echo '</tbody></table></div></details>';
}
function tiktokDeliveryCard(string $owner,array $config): void {
    $admin=isAdmin();
    $app=$config['app_id'];
    echo '<div class="card" id="tiktok-delivery"><h2>Проверка доставки TikTok</h2>';
    tiktokDeliveryTraceCard();
    echo '<p>Здесь видны подписанные события и уведомления, совпавшие с тестовым лидом из TikTok API. Тестовые события не отправляются в рабочие связки.</p>';
    if($admin){
        echo '<p>Callback URL: <code>'.h(tiktokDeliveryUrl()).'</code></p>';
        echo '<form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_delivery_probe">';
        echo tiktokDeliveryEnabled($config)?'<button name="enabled" value="0">Остановить проверку доставки</button>':'<button name="enabled" value="1">Разрешить приём для проверки</button>';
        echo '</form>';
    }
    $grants=tiktokGrants($owner,$config);
    if($grants&&tiktokDeliveryEnabled($config)){
        $ids=array_merge(...array_column($grants,'ids'));
        $names=tiktokStoredAccountNames($owner,$app);
        $labels=[];
        foreach($ids as $id)$labels[$id]=isset($names[$id])?$names[$id].' · '.$id:$id;
        natcasesort($labels);
        echo '<details><summary>Создать один тестовый лид</summary><p>Используйте отдельную форму Lead Bridge Test без рекламы и рабочих интеграций. Если TikTok отказал в создании лида с кодом 40001, проверьте разрешение Test Leads в приложении и обновите доступ к кабинету. После выдачи разрешения можно один раз продолжить тест с существующей подпиской.</p>';
        echo '<form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_run_delivery_test">';
        options('test_advertiser','Кабинет тестовой формы',$labels,tiktokId($_GET['advertiser']??null)?$_GET['advertiser']:'');
        input('test_form','Form ID тестовой формы',tiktokId($_GET['form_id']??null)?$_GET['form_id']:'');
        echo '<label><input type="checkbox" name="test_isolated" value="1" required>Форма не подключена к рекламе, Google Sheets или CRM</label><button>Подписаться и создать тестовый лид</button></form></details>';
    }
    tiktokDeliveryTestSchema();
    tiktokPreviewSchema();
    $routes=[];
    foreach(uiEntities('route') as $id=>$route){
        if(ownerOf($id)===$owner&&!routeDeleted($id))$routes[$id]=$route['name'];
    }
    $tests=$admin
        ?sql('SELECT * FROM tiktok_delivery_tests WHERE app=? ORDER BY rowid DESC LIMIT 20',[$app])
        :sql('SELECT * FROM tiktok_delivery_tests WHERE app=? AND owner=? ORDER BY rowid DESC LIMIT 20',[$app,$owner]);
    foreach($tests as $test){
        $states=['subscription_pending'=>'Подписка не подтверждена','subscription_retry'=>'Подписка не подтверждена (запрос v1.18.3)','subscription_clean_url'=>'Подписка не подтверждена (адрес без параметров)','lead_pending'=>'Тестовый лид не подтверждён','lead_retry_pending'=>'Повторный запрос тестового лида отправлен, результат не подтверждён','lead_created'=>'Тестовый лид создан'];
        echo '<p>'.h($states[$test['state']].' · Форма '.$test['form']);
        if($test['subscription']!=='')echo ' · Подписка '.h($test['subscription']);
        if($test['lead']!=='')echo ' · Lead ID '.h($test['lead']);
        echo '</p>';
        if($test['state']==='lead_created'){
            tiktokPreviewCard($test,$routes,$test['owner']===$owner&&tiktokDeliveryEnabled($config));
        }
        if($test['state']==='lead_pending'&&$test['owner']===$owner){
            $scope=tiktokDeliveryTestScope($grants,$test['advertiser']);
            echo '<p>'.match($scope){
                true=>'OAuth подтвердил Test Leads для кабинета.',
                false=>'В выданных OAuth разрешениях кабинета отсутствует Test Leads.',
                null=>'TikTok не предоставил список OAuth разрешений для кабинета.'
            }.'</p>';
        }
    }
    tiktokDeliverySchema();
    $rows=$admin
        ?sql('SELECT * FROM tiktok_delivery_probe WHERE app=? ORDER BY rowid DESC LIMIT 25',[$app])
        :sql('SELECT * FROM tiktok_delivery_probe WHERE app=? AND owner=? ORDER BY rowid DESC LIMIT 25',[$app,$owner]);
    foreach($rows as $row){
        $data=json_decode($row['data'],true,16,JSON_THROW_ON_ERROR);
        echo '<p>'.h(displayDate($row['received']).' · '.$data['result']).'</p><pre>'.h(json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)).'</pre>';
    }
    echo '</div>';
}

function tiktokDeliveryTestSchema(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS tiktok_delivery_tests (
        app TEXT NOT NULL, advertiser TEXT NOT NULL, form TEXT NOT NULL, owner TEXT NOT NULL,
        state TEXT NOT NULL, subscription TEXT NOT NULL DEFAULT "", lead TEXT NOT NULL DEFAULT "",
        PRIMARY KEY(app,advertiser,form)
    )');
}
function tiktokDeliveryRejectedFirstAttempt(string $owner,array $key,bool $urlOnly=false): bool {
    if(!sql("SELECT 1 FROM sqlite_master WHERE type='table' AND name='tiktok_requests'")->fetchColumn())return false;
    $events=sql('SELECT data FROM tiktok_requests WHERE owner=? ORDER BY id DESC LIMIT 100',[$owner]);
    foreach($events as $row){
        $event=json_decode($row['data'],true,16,JSON_THROW_ON_ERROR);
        if(($event['path']??null)!=='/open_api/v1.3/subscription/subscribe/'
            ||[$event['app_id']??null,$event['advertiser_id']??null,$event['page_id']??null]!==$key)continue;
        return ($event['code']??null)===40002
            &&($event['http']??0)>=200&&$event['http']<500
            &&str_starts_with($event['result'],'TikTok отклонил параметры запроса.')
            &&(!$urlOnly||str_contains($event['result'],'Ответ связан с адресом доставки.'));
    }
    return false;
}
function tiktokDeliveryTestScope(array $grants,string $advertiser): ?bool {
    foreach($grants as $grant){
        if(in_array($advertiser,$grant['ids'],true)){
            return isset($grant['scope'])?in_array('12020100',$grant['scope'],true):null;
        }
    }
    return null;
}
function tiktokDeliveryMayResumeLead(string $owner,array $key,array $grants): bool {
    if(tiktokDeliveryTestScope($grants,$key[1])!==true)return false;
    if(!sql("SELECT 1 FROM sqlite_master WHERE type='table' AND name='tiktok_requests'")->fetchColumn())return false;
    foreach(sql('SELECT data FROM tiktok_requests WHERE owner=? ORDER BY id DESC LIMIT 100',[$owner]) as $row){
        $event=json_decode($row['data'],true,16,JSON_THROW_ON_ERROR);
        if(($event['path']??null)!=='/open_api/v1.3/page/lead/mock/create/'
            ||[$event['app_id']??null,$event['advertiser_id']??null,$event['page_id']??null]!==$key)continue;
        return ($event['code']??null)===40001&&in_array($event['http']??null,[200,401,403],true)
            &&$event['result']==='TikTok отказал в доступе к операции.';
    }
    return false;
}
function tiktokDeliveryRunTest(string $owner,array $config,array $grants,string $advertiser,string $form,?callable $http=null): void {
    if(!tiktokId($advertiser)||!tiktokId($form))throw new InvalidArgumentException('Укажите кабинет и ID отдельной тестовой формы.');
    if(!tiktokDeliveryEnabled($config))throw new InvalidArgumentException('Администратор должен включить проверку доставки.');
    $token=tiktokGrantToken($grants,$advertiser);
    $app=$config['app_id'];
    $key=[$app,$advertiser,$form];
    $headers=['Access-Token: '.$token];
    $source=['advertiser_id'=>$advertiser,'page_id'=>$form,'lead_source'=>'INSTANT_FORM'];
    tiktokDeliveryTestSchema();
    $previous=sql('SELECT owner,state,subscription FROM tiktok_delivery_tests WHERE app=? AND advertiser=? AND form=?',$key)->fetch();
    $priorState=$previous['state']??'';
    $retry=$previous&&$previous['owner']===$owner&&in_array($priorState,['subscription_pending','subscription_retry'],true)
        &&tiktokDeliveryRejectedFirstAttempt($owner,$key,$priorState==='subscription_retry');
    $resume=$priorState==='lead_pending'&&$previous['owner']===$owner&&tiktokId($previous['subscription'])
        &&tiktokDeliveryMayResumeLead($owner,$key,$grants);
    if($previous&&!$retry&&!$resume){
        if($priorState==='lead_pending'&&$previous['owner']===$owner){
            throw new InvalidArgumentException('Подписка сохранена. Продолжение доступно после явного отказа 40001 и выдачи разрешения Test Leads этому кабинету. Проверьте журнал.');
        }
        throw new InvalidArgumentException('Тест для этой формы уже запускался. Сверьте его состояние и журнал запросов.');
    }
    $data=tiktokCall(TIKTOK_API.'/v1.3/lead/field/get/?'.http_build_query($source),null,$headers,$http);
    if(($data['meta_data']['page_id']??null)!==$form||($data['meta_data']['page_name']??null)!=='Lead Bridge Test'){
        throw new InvalidArgumentException('TikTok не подтвердил точный ID и имя отдельной формы Lead Bridge Test.');
    }
    opsRecheck();
    $current=tiktokConfig();
    if(($current['revision']??null)!==$config['revision']||!tiktokDeliveryEnabled($current)){
        throw new InvalidArgumentException('Настройки проверки изменились.');
    }
    if($resume){
        $claimed=sql("UPDATE tiktok_delivery_tests SET state='lead_retry_pending' WHERE app=? AND advertiser=? AND form=? AND owner=? AND state='lead_pending'",[...$key,$owner]);
    }else{
        $claimed=$retry
            ?sql("UPDATE tiktok_delivery_tests SET state='subscription_clean_url' WHERE app=? AND advertiser=? AND form=? AND owner=? AND state=?",[...$key,$owner,$priorState])
            :sql('INSERT OR IGNORE INTO tiktok_delivery_tests(app,advertiser,form,owner,state) VALUES(?,?,?,?,?)',[
                ...$key,$owner,'subscription_clean_url'
            ]);
    }
    if(!$claimed->rowCount())throw new InvalidArgumentException('Тест для этой формы уже запускался.');
    if(!$resume){
        $data=tiktokCall(TIKTOK_API.'/v1.3/subscription/subscribe/',[
            'app_id'=>$app,'secret'=>$config['secret'],'subscribe_entity'=>'LEAD',
            'callback_url'=>tiktokDeliveryUrl(),
            'subscription_detail'=>['advertiser_id'=>$advertiser,'page_id'=>$form,'access_token'=>$token]
        ],[],$http);
        $subscription=$data['subscription_id']??null;
        if(!tiktokId($subscription))throw new InvalidArgumentException('TikTok не подтвердил ID подписки. Проверьте журнал.');
        sql('UPDATE tiktok_delivery_tests SET state=?,subscription=? WHERE app=? AND advertiser=? AND form=?',[
            'lead_pending',$subscription,...$key
        ]);
    }
    if(!tiktokDeliveryEnabled(tiktokConfig()))throw new InvalidArgumentException('Проверочный приём выключен.');
    $data=tiktokCall(TIKTOK_API.'/v1.3/page/lead/mock/create/',$source,$headers,$http);
    $lead=$data['meta_data']['lead_id']??null;
    if(!tiktokId($lead))throw new InvalidArgumentException('TikTok не подтвердил ID тестового лида. Проверьте журнал.');
    sql('UPDATE tiktok_delivery_tests SET state=?,lead=? WHERE app=? AND advertiser=? AND form=?',[
        'lead_created',$lead,...$key
    ]);
    audit('tiktok_delivery_test',$form);
}
