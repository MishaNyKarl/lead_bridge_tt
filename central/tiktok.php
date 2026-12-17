<?php
const TIKTOK_API = 'https://business-api.tiktok.com/open_api';

function tiktokScopes(mixed $value): ?array {
    if(!is_array($value)||!array_is_list($value))return null;
    $scopes=[];
    foreach($value as $scope){
        if(!is_int($scope)&&!tiktokId($scope))return null;
        if(!tiktokId((string)$scope))return null;
        $scopes[]=(string)$scope;
    }
    return array_values(array_unique($scopes));
}
function tiktokJournal(string $url,?array $body,array $headers,array $response,mixed $data,string $outcome,int $started,array $context=[]): void {
    if(isset($context['delivery_source'])){
        $source=$context['delivery_source'];
        queueMonitorTikTokLimit($source['app']??'',$source['owner']??'',$response['code']??null,$data['code']??null);
        $path=parse_url($url,PHP_URL_PATH);
        $operation=$path==='/open_api/v1.3/ad/get/'?'ad_check':
            (str_contains($url,'&library_id=')?'library_lead_read':'advertiser_lead_read');
        $requestId=$data['request_id']??$response['request_id']??null;
        if(in_array('Access-Token: '.$requestId,$headers,true))$requestId=null;
        $phase='api';
        if(isset($context['recovery_operation'])){
            $operation='recovery_'.$context['recovery_operation'];
            $phase='recovery';
        }
        tiktokDeliveryTrace($phase,$operation.($outcome==='Ответ получен'?'_ok':'_failed'),tiktokDeliverySourceIds($source),[
            'http'=>$response['code']??null,'provider_code'=>$data['code']??null,
            'api_request_id'=>$requestId,'webhook_request_id'=>$source['request_id']
        ]);
        return;
    }
    $user=currentLocalUser();
    if(!$user)return;
    try{
        $path=parse_url($url,PHP_URL_PATH);
        parse_str(parse_url($url,PHP_URL_QUERY)??'',$query);
        foreach(['advertiser_id','library_id','page_id'] as $key){
            $value=$body[$key]??$body['subscription_detail'][$key]??null;
            if(tiktokId($value))$query[$key]=$value;
        }
        $query+=$context;
        $event=['at'=>gmdate('c'),'path'=>$path,'result'=>$outcome,'ms'=>(int)((hrtime(true)-$started)/1000000)];
        foreach(['advertiser_id','library_id','page_id','bc_id','page'] as $key){
            if(tiktokId($query[$key]??null))$event[$key]=$query[$key];
        }
        $app=$body['app_id']??tiktokConfig()['app_id']??null;
        if(tiktokId($app)){
            $event['app_id']=$app;
            queueMonitorTikTokLimit($app,$user['id'],$response['code']??null,$data['code']??null);
        }
        if(!empty($response['code']))$event['http']=(int)$response['code'];
        if(is_int($data['code']??null))$event['code']=$data['code'];
        $requestId=$data['request_id']??null;
        if(is_string($requestId)&&preg_match('/^[a-f0-9]{16,64}$/Di',$requestId)
            &&!in_array($requestId,$body??[],true)&&!in_array('Access-Token: '.$requestId,$headers,true)
            &&$requestId!==($query['secret']??null)
            &&$requestId!==($body['subscription_detail']['access_token']??null)
            &&$requestId!==($data['data']['access_token']??null)){
            $event['request_id']=$requestId;
        }
        if($path==='/open_api/v2.0/oauth2/access_token/'&&$outcome==='Ответ получен'){
            $scopes=tiktokScopes($data['data']['scope']??null);
            if($scopes!==null)$event['scope']=$scopes;
        }
        if(is_array($data['data']['list']??null))$event['rows']=count($data['data']['list']);
        if(is_array($data['data']['fields']??null))$event['fields']=count($data['data']['fields']);
        db()->exec('CREATE TABLE IF NOT EXISTS tiktok_requests (id INTEGER PRIMARY KEY,owner TEXT NOT NULL,data TEXT NOT NULL);
            CREATE INDEX IF NOT EXISTS tiktok_requests_owner ON tiktok_requests(owner,id DESC)');
        sql('INSERT INTO tiktok_requests(owner,data) VALUES(?,?)',[$user['id'],json_encode($event,JSON_THROW_ON_ERROR)]);
        sql('DELETE FROM tiktok_requests WHERE owner=? AND id IN (SELECT id FROM tiktok_requests WHERE owner=? ORDER BY id DESC LIMIT -1 OFFSET 100)',[$user['id'],$user['id']]);
    }catch(Throwable $e){error_log('Lead Bridge TikTok: не удалось записать диагностику');}
}
function tiktokCallbackUrl(): string {
    return rtrim(setting('base_url'),'/').'/?tiktok=callback';
}
function tiktokConfig(): array {
    $stored=setting('tiktok_config');
    return $stored!==''?unseal($stored):[];
}
function tiktokId(mixed $value): bool {
    return is_string($value)&&preg_match('/^[0-9]{1,40}$/D',$value)===1;
}
function tiktokSchema(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS tiktok_grants (owner TEXT PRIMARY KEY, data TEXT NOT NULL)');
}
function tiktokGrants(string $owner,array $config): array {
    tiktokSchema();
    $stored=sql('SELECT data FROM tiktok_grants WHERE owner=?',[$owner])->fetchColumn();
    if(!$stored)return [];
    $data=unseal($stored);
    return $data['app_id']===($config['app_id']??null)?$data['grants']:[];
}
function tiktokCall(string $url,?array $body,array $headers,?callable $http=null,?array &$diagnostic=null,array $context=[]): array {
    if($body!==null)$headers[]='Content-Type: application/json';
    $started=hrtime(true);
    try{$r=($http??'httpRequest')($url,$body===null?null:json_encode($body,JSON_THROW_ON_ERROR),$headers);}
    catch(Throwable $e){
        tiktokJournal($url,$body,$headers,[],null,'Ошибка выполнения запроса',$started,$context);
        throw $e;
    }
    $data=json_decode($r['body'],true,512,JSON_BIGINT_AS_STRING);
    if($r['error']||$r['code']<200||$r['code']>=300||($data['code']??null)!==0||!is_array($data['data']??null)){
        $providerCode=$data['code']??null;
        $requestId=$data['request_id']??null;
        $detail='TikTok не подтвердил запрос.';
        if($r['error'])$detail='Сетевой сбой при обращении к TikTok.';
        elseif($providerCode===40001)$detail='TikTok отказал в доступе к операции.';
        elseif($providerCode===40002){
            $detail='TikTok отклонил параметры запроса.';
            // Use known parameter names only. Provider messages may echo credentials.
            $message=$data['message']??null;
            if(is_string($message)&&preg_match('/\b(auth_code|app_id|secret|is_long_term|return_advertiser_ids|advertiser_id|business_type|page_size|callback_url|subscription_detail|subscribe_entity|access_token|lead_source|library_id|page_id)\b/i',$message,$match)){
                $detail.=' TikTok упомянул параметр '.strtolower($match[1]).'.';
            }
        }
        if(str_ends_with($url,'/subscription/subscribe/')&&is_string($data['message']??null)){
            $message=$data['message'];
            if(preg_match('/(?:callback|webhook|https|url)/i',$message))$detail.=' Ответ связан с адресом доставки.';
            elseif(preg_match('/(?:already exists|already subscribed|duplicate)/i',$message))$detail.=' TikTok сообщил о существующей подписке.';
            elseif(preg_match('/(?:permission|scope|unauthorized|not authorized)/i',$message))$detail.=' TikTok указал на разрешения.';
            elseif(preg_match('/(?:json|parse|deserialize|marshal)/i',$message))$detail.=' TikTok указал на формат запроса.';
        }
        tiktokJournal($url,$body,$headers,$r,$data,$detail,$started,$context);
        if($diagnostic===null&&is_int($providerCode)&&$providerCode!==0)$detail.=' Код TikTok '.$providerCode.'.';
        if($diagnostic!==null){
            $diagnostic['http']=$r['code'];
            $diagnostic['code']=is_int($providerCode)&&$providerCode!==0?$providerCode:null;
            $diagnostic['request_id']=is_string($requestId)&&preg_match('/^[a-f0-9]{16,64}$/Di',$requestId)
                &&!in_array($requestId,$body??[],true)&&!in_array('Access-Token: '.$requestId,$headers,true)?$requestId:null;
        }
        throw new InvalidArgumentException($detail);
    }
    tiktokJournal($url,$body,$headers,$r,$data,'Ответ получен',$started,$context);
    return $data['data'];
}
function tiktokHandoff(string $url,string $link): never {
    echo '<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Подключение TikTok</title><p><a href="'.h($url).'">'.h($link).'</a></p><script nonce="'.h($GLOBALS['bridge_nonce']).'">location.replace('.json_encode($url,JSON_HEX_TAG|JSON_HEX_AMP|JSON_THROW_ON_ERROR).')</script></html>';
    exit;
}
function tiktokBegin(array $user): never {
    $config=tiktokConfig();
    if(!$config)throw new InvalidArgumentException('Администратор ещё не настроил приложение TikTok');
    $state=bin2hex(random_bytes(32));
    $_SESSION['tiktok_attempt']=['state'=>$state,'expires'=>time()+600,'owner'=>$user['id'],'revision'=>$config['revision']];
    $url='https://business-api.tiktok.com/portal/auth?'.http_build_query([
        'app_id'=>$config['app_id'],'state'=>$state,'redirect_uri'=>tiktokCallbackUrl()
    ],'','&',PHP_QUERY_RFC3986);
    tiktokHandoff($url,'Продолжить в TikTok');
}
function tiktokLanding(): never {
    // Establish an own-origin document before returning to the Strict panel session.
    $args=['page'=>'tiktok','tiktok'=>'finish'];
    foreach(['state','auth_code','error'] as $field){
        if(is_string($_GET[$field]??null)&&strlen($_GET[$field])<=4096)$args[$field]=$_GET[$field];
    }
    tiktokHandoff('?'.http_build_query($args),'Продолжить в Lead Bridge');
}
function tiktokFinish(?callable $http=null,?array &$diagnostic=null): void {
    $user=requireUser();
    $attempt=$_SESSION['tiktok_attempt']??[];
    $state=$_GET['state']??null;
    if(($attempt['expires']??0)<time()||($attempt['owner']??null)!==$user['id']||!is_string($state)||!hash_equals($attempt['state'],$state)){
        throw new InvalidArgumentException('Подключение TikTok истекло. Начните заново.');
    }
    unset($_SESSION['tiktok_attempt']);
    $diagnostic=['at'=>gmdate('c'),'stage'=>'Возврат из TikTok'];
    if(!empty($user['sso_migration']))throw new InvalidArgumentException('Сначала свяжите аккаунт с OpsVault');
    $config=tiktokConfig();
    if(($config['revision']??null)!==$attempt['revision'])throw new InvalidArgumentException('Настройки приложения изменились. Начните подключение заново.');
    if(isset($_GET['error'])||!is_string($_GET['auth_code']??null)||$_GET['auth_code']===''){
        throw new InvalidArgumentException('TikTok не предоставил код авторизации. Начните подключение заново.');
    }
    $diagnostic['stage']='Обмен кода на токен';
    $data=tiktokCall(TIKTOK_API.'/v2.0/oauth2/access_token/',[
        'app_id'=>$config['app_id'],'secret'=>$config['secret'],'auth_code'=>required($_GET,'auth_code',4096),
        'is_long_term'=>true,'return_advertiser_ids'=>true
    ],[],$http,$diagnostic);
    $diagnostic['stage']='Проверка кабинетов в ответе TikTok';
    $token=$data['access_token']??null;
    $ids=$data['advertiser_ids']??null;
    if(!is_string($token)||preg_match('/^[!-~]{1,4096}$/D',$token)!==1||!is_array($ids)||!array_is_list($ids)){
        throw new InvalidArgumentException('TikTok вернул неполный ответ авторизации.');
    }
    foreach($ids as $id)if(!tiktokId($id))throw new InvalidArgumentException('TikTok вернул некорректный ID кабинета.');
    $ids=array_values(array_unique($ids,SORT_STRING));
    if(!$ids)throw new InvalidArgumentException('TikTok не предоставил доступ к рекламным кабинетам.');
    $diagnostic['stage']='Сохранение доступа';
    tiktokSchema();
    opsRecheck();
    db()->exec('BEGIN IMMEDIATE');
    try{
        if(tiktokConfig()['revision']!==$config['revision'])throw new InvalidArgumentException('Настройки приложения изменились. Начните подключение заново.');
        bridgeBackground($user['id']);
        $grants=[];
        foreach(tiktokGrants($user['id'],$config) as $grant){
            $grant['ids']=array_values(array_diff($grant['ids'],$ids));
            if($grant['ids'])$grants[]=$grant;
        }
        $grant=['ids'=>$ids,'token'=>$token];
        $scopes=tiktokScopes($data['scope']??null);
        if($scopes!==null)$grant['scope']=$scopes;
        $grants[]=$grant;
        sql('INSERT INTO tiktok_grants VALUES(?,?) ON CONFLICT(owner) DO UPDATE SET data=excluded.data',[
            $user['id'],seal(['app_id'=>$config['app_id'],'grants'=>$grants])
        ]);
        audit('tiktok_connect');
        db()->exec('COMMIT');
        $diagnostic['accounts']=count($ids);
    }catch(Throwable $e){
        db()->exec('ROLLBACK');
        throw $e;
    }
}
function tiktokShowDiagnostic(string $owner): void {
    $record=json_decode(setting('tiktok_diagnostic_'.$owner),true);
    if(!is_array($record))return;
    echo '<div class="card"><h2>Последняя авторизация TikTok</h2>';
    echo '<p>'.h(displayDate($record['at'])).' · '.h($record['stage']).'</p>';
    if(isset($record['accounts']))echo '<p>Доступ сохранён. Кабинетов в ответе: '.h($record['accounts']).'</p>';
    else echo '<p class="error" role="alert">'.h($record['error']).'</p>';
    tiktokShowRequestDetails($record);
    echo '</div>';
}
function tiktokShowRequestDetails(array $record): void {
    $details=[];
    if(!empty($record['http']))$details[]='HTTP '.$record['http'];
    if(isset($record['code']))$details[]='Код TikTok '.$record['code'];
    if(isset($record['request_id']))$details[]='Request ID '.$record['request_id'];
    if($details)echo '<p style="overflow-wrap:anywhere">'.h(implode(' · ',$details)).'</p>';
}
function tiktokGrantToken(array $grants,string $id): string {
    foreach($grants as $grant){
        if(in_array($id,$grant['ids'],true))return $grant['token'];
    }
    throw new InvalidArgumentException('Подключите доступ к этому рекламному кабинету.');
}
function tiktokLibraries(array $grants,string $id,int $page,?callable $http=null,?array &$diagnostic=null): array {
    $token=tiktokGrantToken($grants,$id);
    $query=http_build_query(['page'=>$page,'page_size'=>50]);
    $data=tiktokCall(TIKTOK_API.'/v1.3/page/library/get/?'.$query,null,['Access-Token: '.$token],$http,$diagnostic,['advertiser_id'=>$id]);
    if(!is_array($data['list']??null)||!array_is_list($data['list'])){
        throw new InvalidArgumentException('TikTok вернул неполный список библиотек.');
    }
    foreach($data['list'] as $library){
        if(!tiktokId($library['library_id']??null)||!is_string($library['library_name']??'')){
            throw new InvalidArgumentException('TikTok вернул некорректные данные библиотеки.');
        }
    }
    return $data['list'];
}
function tiktokForms(array $grants,string $id,int $page,?callable $http=null,?array &$diagnostic=null,string $library=''): array {
    if($library!==''&&!tiktokId($library))throw new InvalidArgumentException('Укажите числовой ID библиотеки форм.');
    $token=tiktokGrantToken($grants,$id);
    $source=$library===''?['advertiser_id'=>$id]:['library_id'=>$library];
    $data=tiktokCall(TIKTOK_API.'/v1.3/page/get/?'.http_build_query($source+[
        'business_type'=>'LEAD_GEN','status'=>'PUBLISHED','page'=>$page,'page_size'=>50
    ]),null,['Access-Token: '.$token],$http,$diagnostic);
    if(!is_array($data['list']??null)||!array_is_list($data['list'])||!is_int($data['page_info']['total_page']??null)){
        throw new InvalidArgumentException('TikTok вернул неполный список форм.');
    }
    foreach($data['list'] as $form){
        if(!tiktokId($form['page_id']??null)||!is_string($form['title']??null)){
            throw new InvalidArgumentException('TikTok вернул некорректные данные формы.');
        }
    }
    return $data;
}
function tiktokReadFormFields(array $grants,string $advertiser,string $form,?callable $http=null,?array &$diagnostic=null,string $library='',?array &$keys=null): bool {
    if(!tiktokId($form))throw new InvalidArgumentException('Укажите числовой Form ID.');
    if($library!==''&&!tiktokId($library))throw new InvalidArgumentException('Укажите числовой ID библиотеки форм.');
    $token=tiktokGrantToken($grants,$advertiser);
    $source=$library===''?['advertiser_id'=>$advertiser]:['library_id'=>$library];
    $query=http_build_query(['lead_source'=>'INSTANT_FORM']+$source+['page_id'=>$form]);
    $data=tiktokCall(TIKTOK_API.'/v1.3/lead/field/get/?'.$query,null,['Access-Token: '.$token],$http,$diagnostic);
    $fields=$data['fields']??null;
    $keys=is_array($fields)?array_values(array_filter($fields,'is_string')):[];
    return is_array($fields)&&array_is_list($fields)&&$fields!==[];
}
function tiktokOAuthAccountNames(array $config,array $grant,?callable $http=null): array {
    $query=http_build_query(['app_id'=>$config['app_id'],'secret'=>$config['secret']]);
    try{
        $data=tiktokCall(TIKTOK_API.'/v1.3/oauth2/advertiser/get/?'.$query,null,
            ['Access-Token: '.$grant['token']],$http);
    }catch(InvalidArgumentException $e){return [];}
    $labels=[];
    foreach($data['list']??[] as $account){
        $id=$account['advertiser_id']??null;
        $name=$account['advertiser_name']??null;
        if(tiktokId($id)&&in_array($id,$grant['ids'],true)&&is_string($name)&&trim($name)!==''
            &&!in_array($name,[$config['secret'],$grant['token']],true))$labels[$id]=trim($name);
    }
    return $labels;
}

function tiktokAccountNames(array $grant,?callable $http=null,array $config=[]): array {
    $labels=$config?tiktokOAuthAccountNames($config,$grant,$http):[];
    $missing=array_diff($grant['ids'],array_map('strval',array_keys($labels)));
    $headers=['Access-Token: '.$grant['token']];
    foreach(array_chunk($missing,50) as $ids){
        $query=http_build_query(['advertiser_ids'=>json_encode($ids,JSON_THROW_ON_ERROR),'fields'=>'["advertiser_id","name"]']);
        try{
            $data=tiktokCall(TIKTOK_API.'/v1.3/advertiser/info/?'.$query,null,$headers,$http);
        }catch(InvalidArgumentException $e){continue;}
        foreach($data['list']??[] as $account){
            $id=$account['advertiser_id']??null;
            $name=$account['name']??null;
            if(in_array($id,$ids,true)&&is_string($name)&&trim($name)!=='')$labels[$id]=trim($name);
        }
    }
    if(count($labels)<count($grant['ids'])){
        // Only use a library label if TikTok explicitly associates it with this advertiser.
        try{
            $data=tiktokCall(TIKTOK_API.'/v1.3/page/library/get/?page=1&page_size=50',null,$headers,$http);
        }catch(InvalidArgumentException $e){return $labels;}
        foreach($data['list']??[] as $library){
            $id=$library['advertiser_id']??null;
            $name=$library['library_name']??null;
            if(in_array($id,$grant['ids'],true)&&!isset($labels[$id])&&is_string($name)&&trim($name)!=='')$labels[$id]=trim($name);
        }
    }
    return $labels;
}
function tiktokStoredAccountNames(string $owner,string $appId): array {
    $stored=setting('tiktok_names_'.$owner);
    if($stored==='')return [];
    $data=unseal($stored);
    return $data['app_id']===$appId?$data['names']:[];
}
function tiktokAccountAliases(string $owner): array {
    $stored=setting('tiktok_account_aliases_'.$owner);
    return $stored===''?[]:unseal($stored);
}
function tiktokDirectoryNames(string $owner,string $app,array $centers): array {
    $names=tiktokAccountAliases($owner)+tiktokStoredAccountNames($owner,$app);
    foreach($centers as $center){
        $names+=array_filter($center['accounts'],static fn($name)=>$name!=='');
    }
    return $names;
}

function tiktokParseAccountAliases(array $grants,mixed $raw): array {
    if(!is_string($raw)||strlen($raw)>100000)throw new InvalidArgumentException('Список названий слишком большой.');
    $aliases=[];
    foreach(preg_split('/\r\n|\r|\n/',trim($raw)) as $index=>$line){
        if(trim($line)==='')continue;
        $columns=explode("\t",trim($line),2);
        $id=trim($columns[0]);$name=trim($columns[1]??'');
        if(!tiktokId($id)&&tiktokId($name))[$id,$name]=[$name,$id];
        $lineNumber=$index+1;
        if(!tiktokId($id)||$name===''||strlen($name)>250||preg_match('/[\x00-\x1F\x7F]/',$name)){
            throw new InvalidArgumentException('Строка '.$lineNumber.': вставьте две колонки — ID и название кабинета.');
        }
        try{tiktokGrantToken($grants,$id);}
        catch(InvalidArgumentException $e){throw new InvalidArgumentException('Строка '.$lineNumber.': кабинет не подключён к вашему аккаунту.');}
        if(isset($aliases[$id])&&$aliases[$id]!==$name)throw new InvalidArgumentException('Строка '.$lineNumber.': у одного кабинета указаны разные названия.');
        $aliases[$id]=$name;
    }
    if(!$aliases)throw new InvalidArgumentException('Добавьте хотя бы одну строку с названием кабинета.');
    return $aliases;
}

function tiktokMutation(string $op,array $user): bool {
    if(in_array($op,['tiktok_bind_simulation','tiktok_run_simulation'],true))tiktokRoutingMutation($op,$user);
    if(tiktokIntakeMutation($op,$user))return true;
    if(in_array($op,['tiktok_bc_refresh','tiktok_bc_choose','tiktok_bc_reload','tiktok_bc_manual_save'],true))tiktokBcMutation($op,$user['id']);
    if($op==='tiktok_preview_test'){
        tiktokPreviewMutation($user['id'],tiktokConfig(),required($_POST,'preview_advertiser',40),
            required($_POST,'preview_form',40),required($_POST,'preview_lead',40),clean($_POST['preview_route']??'',80));
        redirect('?page=tiktok#tiktok-delivery');
    }
    if($op==='tiktok_run_delivery_test'){
        if(($_POST['test_isolated']??null)!=='1')throw new InvalidArgumentException('Подтвердите, что форма выделена для теста.');
        $config=tiktokConfig();
        tiktokDeliveryRunTest($user['id'],$config,tiktokGrants($user['id'],$config),required($_POST,'test_advertiser',40),required($_POST,'test_form',40));
        redirect('?page=tiktok#tiktok-delivery');
    }
    if($op==='tiktok_delivery_probe'){
        requireAdmin();
        $config=tiktokConfig();
        if(!$config)throw new InvalidArgumentException('Приложение TikTok не настроено.');
        $enabled=required($_POST,'enabled',1);
        if(!in_array($enabled,['0','1'],true))throw new InvalidArgumentException('Некорректный режим проверки.');
        opsRecheck();
        setting('tiktok_delivery_probe',$enabled==='1'?$config['app_id']:'');
        audit('tiktok_delivery_probe_'.$enabled);
        redirect('?page=tiktok#tiktok-delivery');
    }
    if($op==='tiktok_config'){
        requireAdmin();
        $id=required($_POST,'tiktok_app_id',40);
        if(!tiktokId($id))throw new InvalidArgumentException('Укажите числовой App ID TikTok.');
        $old=tiktokConfig();
        $secret=clean($_POST['tiktok_secret']??'',500);
        if($secret===''&&$id===($old['app_id']??null))$secret=$old['secret'];
        if($secret==='')throw new InvalidArgumentException('Введите App Secret TikTok.');
        opsRecheck();
        setting('tiktok_config',seal(['app_id'=>$id,'secret'=>$secret,'revision'=>bin2hex(random_bytes(16))]));
        audit('tiktok_settings');
        redirect('?page=settings#tiktok-settings');
    }
    if($op==='tiktok_connect')tiktokBegin($user);
    if($op==='tiktok_account_aliases'){
        $config=tiktokConfig();
        opsRecheck();bridgeBackground($user['id']);
        db()->exec('BEGIN IMMEDIATE');
        try{
            if((tiktokConfig()['revision']??null)!==($config['revision']??null))throw new InvalidArgumentException('Приложение TikTok изменилось. Обновите страницу.');
            $aliases=tiktokParseAccountAliases(tiktokGrants($user['id'],$config),$_POST['account_aliases']??null);
            $previous=tiktokAccountAliases($user['id']);
            setting('tiktok_account_aliases_'.$user['id'],seal($aliases+$previous));
            audit('tiktok_account_aliases');
            db()->exec('COMMIT');
        }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
        $_SESSION['tiktok_flash']=['notice'=>'Сохранено названий — '.count($aliases).'.'];
        redirect('?page=tiktok#business-centers');
    }
    if($op==='tiktok_refresh_names'){
        $config=tiktokConfig();
        $grants=tiktokGrants($user['id'],$config);
        if(!$grants)throw new InvalidArgumentException('Сначала подключите рекламные кабинеты TikTok.');
        $names=[];
        $deadline=microtime(true)+18;
        // Bound latency of auxiliary name lookups while keeping existing names on failures.
        $http=static function($url,$body,$headers)use($deadline){
            return microtime(true)<$deadline?httpRequest($url,$body,$headers,4):['code'=>0,'error'=>'time_budget','body'=>''];
        };
        foreach(tiktokBcGrants($grants) as $grant){
            $names+=tiktokAccountNames($grant,$http,$config);
            if(microtime(true)>=$deadline)break;
        }
        opsRecheck();bridgeBackground($user['id']);
        if((tiktokConfig()['revision']??null)!==$config['revision']||tiktokGrants($user['id'],$config)!==$grants){
            throw new InvalidArgumentException('Доступ TikTok изменился. Повторите обновление названий.');
        }
        if($names){
            $stored=$names+tiktokStoredAccountNames($user['id'],$config['app_id']);
            setting('tiktok_names_'.$user['id'],seal(['app_id'=>$config['app_id'],'names'=>$stored]));
        }
        $_SESSION['tiktok_flash']=$names
            ?['notice'=>'TikTok вернул названия для '.count($names).' из '.count(array_merge(...array_column($grants,'ids'))).' кабинетов.']
            :['error'=>'TikTok не предоставил названия кабинетов. Их можно добавить в разделе Business Center.'];
        redirect('?page=tiktok#business-centers');
    }
    if($op==='tiktok_disconnect'){
        tiktokSchema();
        opsRecheck();
        sql('DELETE FROM tiktok_grants WHERE owner=?',[$user['id']]);
        sql('DELETE FROM settings WHERE k IN (?,?)',['tiktok_names_'.$user['id'],'tiktok_bc_'.$user['id']]);
        unset($_SESSION['tiktok_bc']);
        audit('tiktok_disconnect');
        redirect('?page=tiktok');
    }
    return false;
}
function tiktokSettings(): void {
    if(!isAdmin())return;
    $config=tiktokConfig();
    echo '<div class="card" id="tiktok-settings"><h2>Приложение TikTok</h2><form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_config">';
    input('tiktok_app_id','App ID',$config['app_id']??'');
    input('tiktok_secret','App Secret'.($config?' — пустое поле сохраняет секрет для текущего App ID':''),'','password',!$config);
    echo '<p>Advertiser redirect URL: <code style="overflow-wrap:anywhere">'.h(tiktokCallbackUrl()).'</code></p><button>Сохранить приложение TikTok</button></form></div>';
}
function tiktokPage(): void {
    $user=requireUser();
    tiktokShowDiagnostic($user['id']);
    tiktokShowJournal($user['id']);
    $config=tiktokConfig();
    echo '<div class="card"><h2>Подключение TikTok</h2>';
    if(!$config){
        echo '<p>Администратор настраивает приложение в разделе «Настройки».</p></div>';
        tiktokDeliveryTraceCard();
        return;
    }
    $grants=tiktokGrants($user['id'],$config);
    echo '<form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_connect"><button>'.($grants?'Добавить кабинеты или обновить доступ':'Подключить TikTok').'</button></form>';
    if(!$grants){
        echo '</div>';
        tiktokIntakeCard($user,$config,[],'');
        tiktokDeliveryCard($user['id'],$config);
        return;
    }
    $accounts=array_merge(...array_column($grants,'ids'));
    echo '<p>Подключённых кабинетов: '.count($accounts).'</p></div>';
    $centers=tiktokBcView(tiktokBcSaved($user['id'],$config),$grants);
    $centers+=tiktokBcManualView(tiktokBcManualGroups($user['id']),$grants);
    $selectedBc=$_SESSION['tiktok_bc']??'';
    if($selectedBc!==''&&!isset($centers[$selectedBc])){
        $selectedBc='';
        unset($_SESSION['tiktok_bc']);
    }
    $names=tiktokDirectoryNames($user['id'],$config['app_id'],$centers);
    $labels=[];
    foreach($accounts as $account)$labels[$account]=isset($names[$account])?$names[$account].' · '.$account:$account;
    natcasesort($labels);
    $selectedForms=$selectedBc===''?[]:tiktokBcForms($user['id'],$config['app_id'],$centers[$selectedBc]['accounts']);
    tiktokBcCard($centers,$selectedBc,$labels,$selectedForms);
    $directory=$labels;
    if($selectedBc!=='')$labels=array_intersect_key($labels,$centers[$selectedBc]['accounts']);
    $requested=$_GET['advertiser']??null;
    $pick=$_GET['pick_advertiser']??$requested;
    $id=tiktokId($pick)&&isset($labels[$pick])?$pick:(string)(array_key_first($labels)??'');
    echo '<div class="card" id="tiktok-forms"><h2>Формы TikTok</h2>';
    if($selectedBc!=='')echo '<p>Кабинетов в выбранном БЦ: '.count($labels).'</p>';
    if(!$labels){
        echo '<p>Выберите другой БЦ или все подключённые кабинеты.</p></div>';
        tiktokIntakeCard($user,$config,$directory,'',$centers,$selectedBc);
        tiktokDisconnectForm();
        return;
    }
    if($requested!==null&&$requested!==$id){
        echo '<p role="status">Кабинет из ссылки отсутствует в текущем списке. Выберите доступный кабинет или другой БЦ.</p>';
        $requested=null;
    }
    echo '<form method="get"><input type="hidden" name="page" value="tiktok">';
    options('advertiser','Рекламный кабинет',$labels,$id);
    $library=$_GET['library']??'';
    echo '<label>ID библиотеки форм Business Center (необязательно)<input name="library" inputmode="numeric" pattern="[0-9]{1,40}" maxlength="40" value="'.h(tiktokId($library)?$library:'').'"></label>';
    echo '<p class="muted">Для общей формы укажите ID библиотеки. Мост проверит её через доступ, сохранённый для выбранного кабинета.</p>';
    $formId=$_GET['form_id']??'';
    echo '<label>Form ID для прямой проверки (необязательно)<input name="form_id" inputmode="numeric" pattern="[0-9]{1,40}" maxlength="40" value="'.h(tiktokId($formId)?$formId:'').'"></label>';
    echo '<div class="actions"><button>Загрузить формы</button><button class="secondary" name="discover" value="1">Найти библиотеки Business Center</button><button class="secondary" name="check_form" value="1">Проверить Form ID</button></div></form></div>';
    tiktokIntakeCard($user,$config,$directory,$id,$centers,$selectedBc);
    tiktokRoutingCard($user['id'],$config['app_id'],$labels,$id);
    tiktokDeliveryCard($user['id'],$config);
    if(($_GET['check_form']??null)==='1'){
        tiktokFormCheckCard($config['app_id'],$grants,$requested,$formId,$library);
        tiktokDisconnectForm();
        return;
    }
    if(($_GET['discover']??null)==='1'){
        tiktokLibrariesCard($config['app_id'],$grants,$requested);
        tiktokDisconnectForm();
        return;
    }
    echo '<div class="card"><h2>Опубликованные формы</h2>';
    if($requested===null){
        echo '<p>Выберите кабинет и нажмите «Загрузить формы».</p>';
    }else{
        $diagnostic=[];
        try{
            if(!tiktokId($requested))throw new InvalidArgumentException('Некорректный ID кабинета.');
            $page=filter_var($_GET['form_page']??'1',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if($page===false)throw new InvalidArgumentException('Некорректный номер страницы.');
            if($library!==''&&!tiktokId($library))throw new InvalidArgumentException('Укажите числовой ID библиотеки форм.');
            $forms=tiktokForms($grants,$id,$page,diagnostic:$diagnostic,library:$library);
            if($library!=='')echo '<p style="overflow-wrap:anywhere">Библиотека '.h($library).' · Доступ через кабинет '.h($id).'</p>';
            if(!$forms['list'])echo '<p>Опубликованных форм на этой странице нет.</p>';
            else{
                echo '<ul>';
                foreach($forms['list'] as $form){
                    $prepare=http_build_query(['page'=>'tiktok','advertiser'=>$id,'library'=>$library,'form_id'=>$form['page_id']]);
                    echo '<li>'.h($form['title']).' <code>'.h($form['page_id']).'</code> <a href="?'.h($prepare).'#tiktok-intake">Подготовить приём</a></li>';
                }
                echo '</ul>';
            }
            $url='?page=tiktok&amp;advertiser='.rawurlencode($id).($library===''?'':'&amp;library='.rawurlencode($library)).'&amp;form_page=';
            if($page>1)echo '<a href="'.$url.($page-1).'">Предыдущая страница</a> ';
            if($page<$forms['page_info']['total_page'])echo '<a href="'.$url.($page+1).'">Следующая страница</a>';
        }catch(InvalidArgumentException $e){
            echo '<p role="alert">'.h($e->getMessage()).'</p>';
            if(($diagnostic['code']??null)===40001&&tiktokId($library)){
                echo '<p>Проверьте доступ пользователя к библиотеке форм в Business Center и разрешение приложения на <code>/page/get/</code>.</p>';
            }elseif(($diagnostic['code']??null)===40001){
                echo '<p>Проверьте, одобрен ли <code>/page/get/</code> в Creative management → Instant Page management у приложения TikTok. После одобрения новых прав обновите доступ к кабинету. Если отказ повторится, проверьте роль пользователя в кабинете и передайте Request ID в поддержку TikTok.</p>';
            }
            if($diagnostic){
                echo '<p style="overflow-wrap:anywhere">Приложение '.h($config['app_id']).' · Кабинет '.h($id).(tiktokId($library)?' · Библиотека '.h($library):'').' · <code>/v1.3/page/get/</code></p>';
                tiktokShowRequestDetails($diagnostic);
            }
        }
        catch(Throwable $e){echo '<p role="alert">Не удалось загрузить формы TikTok.</p>';}
    }
    echo '</div>';
    tiktokDisconnectForm();
}

function tiktokDisconnectForm(): void {
    echo '<div class="card"><form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_disconnect"><button class="secondary">Удалить мои подключения TikTok</button></form></div>';
}
function tiktokLibrariesCard(string $appId,array $grants,mixed $id): void {
    echo '<div class="card"><h2>Библиотеки форм Business Center</h2>';
    $diagnostic=[];
    try{
        if(!tiktokId($id))throw new InvalidArgumentException('Выберите рекламный кабинет.');
        $page=filter_var($_GET['library_page']??'1',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($page===false)throw new InvalidArgumentException('Некорректный номер страницы.');
        $libraries=tiktokLibraries($grants,$id,$page,diagnostic:$diagnostic);
        $url='?page=tiktok&amp;advertiser='.rawurlencode($id);
        if(!$libraries)echo '<p>TikTok не вернул библиотек на этой странице. Это не меняет доступность формы в Ads Manager.</p>';
        else{
            echo '<ul>';
            foreach($libraries as $library){
                $libraryId=$library['library_id'];
                $label=($library['library_name']??'')?:'Библиотека форм';
                echo '<li><a href="'.$url.'&amp;library='.rawurlencode($libraryId).'">'.h($label).' · '.h($libraryId).'</a></li>';
            }
            echo '</ul>';
        }
        $pages=$url.'&amp;discover=1&amp;library_page=';
        if($page>1)echo '<a href="'.$pages.($page-1).'">Предыдущая страница</a> ';
        if(count($libraries)===50&&$page<PHP_INT_MAX)echo '<a href="'.$pages.($page+1).'">Следующая страница</a>';
    }catch(InvalidArgumentException $e){
        echo '<p role="alert">'.h($e->getMessage()).'</p>';
        if(($diagnostic['code']??null)===40001)echo '<p>Проверьте доступ пользователя к библиотеке в Business Center и разрешение приложения на <code>/page/library/get/</code>.</p>';
        if($diagnostic){
            echo '<p>Приложение '.h($appId).' · Кабинет '.h($id).' · <code>/v1.3/page/library/get/</code></p>';
            tiktokShowRequestDetails($diagnostic);
        }
    }catch(Throwable $e){echo '<p role="alert">Не удалось загрузить библиотеки TikTok.</p>';}
    echo '</div>';
}

function tiktokFormCheckCard(string $appId,array $grants,mixed $advertiser,mixed $form,mixed $library): void {
    echo '<div class="card"><h2>Проверка Form ID</h2>';
    $diagnostic=[];
    try{
        if(!tiktokId($advertiser))throw new InvalidArgumentException('Выберите рекламный кабинет.');
        if(!tiktokId($form))throw new InvalidArgumentException('Укажите числовой Form ID.');
        if($library!==''&&!tiktokId($library))throw new InvalidArgumentException('Укажите числовой ID библиотеки форм.');
        $keys=[];
        $readable=tiktokReadFormFields($grants,$advertiser,$form,diagnostic:$diagnostic,library:$library,keys:$keys);
        echo '<p>'.($readable?'TikTok вернул поля формы.':'TikTok ответил успешно, но поля формы отсутствуют.').'</p>';
        if($keys)echo '<p>Ключи полей формы · '.h(implode(', ',$keys)).'</p>';
    }catch(InvalidArgumentException $e){echo '<p role="alert">'.h($e->getMessage()).'</p>';}
    catch(Throwable $e){echo '<p role="alert">Не удалось проверить Form ID.</p>';}
    if(tiktokId($advertiser)&&tiktokId($form)){
        echo '<p>Приложение '.h($appId).' · Кабинет '.h($advertiser).' · Форма '.h($form).(tiktokId($library)?' · Библиотека '.h($library):'').' · <code>/v1.3/lead/field/get/</code></p>';
        tiktokShowRequestDetails($diagnostic);
    }
    echo '</div>';
}

function tiktokShowJournal(string $owner): void {
    if(!sql("SELECT 1 FROM sqlite_master WHERE type='table' AND name='tiktok_requests'")->fetchColumn())return;
    $rows=sql('SELECT data FROM tiktok_requests WHERE owner=? ORDER BY id DESC LIMIT 100',[$owner])->fetchAll(PDO::FETCH_COLUMN);
    if(!$rows)return;
    echo '<details class="card"><summary>Журнал запросов TikTok</summary><div class="scroll"><table><thead><tr><th>Время</th><th>Запрос</th><th>Результат</th></tr></thead><tbody>';
    foreach($rows as $stored){
        $event=json_decode($stored,true,512,JSON_THROW_ON_ERROR);
        echo '<tr><td>'.h(displayDate($event['at'])).'</td><td><code>'.h($event['path']).'</code>';
        foreach(['app_id'=>'Приложение','bc_id'=>'Business Center','advertiser_id'=>'Кабинет','library_id'=>'Библиотека','page_id'=>'Форма','page'=>'Страница'] as $key=>$label){
            if(isset($event[$key]))echo '<br>'.h($label.' '.$event[$key]);
        }
        echo '</td><td>'.h($event['result'].' · '.$event['ms'].' мс');
        if(isset($event['rows']))echo '<br>Записей: '.h($event['rows']);
        if(isset($event['fields']))echo '<br>Полей: '.h($event['fields']);
        if(isset($event['scope']))echo '<br>OAuth scope: '.h(implode(', ',$event['scope']));
        tiktokShowRequestDetails($event);
        echo '</td></tr>';
    }
    echo '</tbody></table></div></details>';
}
