<?php
function tiktokPreviewSchema(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS tiktok_test_previews (
        app TEXT NOT NULL, advertiser TEXT NOT NULL, form TEXT NOT NULL, lead TEXT NOT NULL,
        owner TEXT NOT NULL, checked TEXT NOT NULL, report TEXT NOT NULL,
        PRIMARY KEY(app,advertiser,form,lead)
    )');
}
function tiktokPreviewTestQuery(): string {
    // Both the confirmed mock lead and its incoming receipt must belong to this exact account.
    return "SELECT t.* FROM tiktok_delivery_tests t
        WHERE t.app=? AND t.state='lead_created' AND t.subscription<>'' AND t.lead<>''
        AND EXISTS(SELECT 1 FROM tiktok_delivery_probe p WHERE p.app=t.app AND p.owner=t.owner
            AND json_extract(p.data,'$.lead_id')=t.lead
            AND json_extract(p.data,'$.advertiser_id')=t.advertiser
            AND COALESCE(json_extract(p.data,'$.page_id'),json_extract(p.data,'$.form_id'))=t.form)";
}
function tiktokPreviewRead(array $config,array $test,string $routeId='',?callable $http=null): array {
    $report=['read'=>'unavailable','phone'=>'unavailable','name'=>false,'route'=>$routeId,'routing'=>'unavailable'];
    $diagnostic=[];
    try {
        bridgeBackground($test['owner']);
        $token=tiktokGrantToken(tiktokGrants($test['owner'],$config),$test['advertiser']);
        $query=http_build_query([
            'advertiser_id'=>$test['advertiser'],'page_id'=>$test['form'],'lead_source'=>'INSTANT_FORM'
        ]);
        $data=tiktokCall(TIKTOK_API.'/v1.3/page/lead/mock/get/?'.$query,null,['Access-Token: '.$token],
            $http??static fn($url,$body,$headers)=>httpRequest($url,$body,$headers,4),$diagnostic);
    }catch(InvalidArgumentException|BackgroundDenied $e){
        return $report+array_intersect_key($diagnostic,array_flip(['http','code','request_id']));
    }
    $meta=$data['meta_data']??null;
    if(($meta['lead_id']??null)!==$test['lead']||($meta['page_id']??null)!==$test['form']){
        $report['read']='mismatch';
        return $report;
    }
    $answers=$data['lead_data']??null;
    if(is_string($answers))$answers=json_decode($answers,true,32,JSON_BIGINT_AS_STRING);
    if(!is_array($answers)||array_is_list($answers)){
        $report['read']='invalid_answers';
        return $report;
    }
    $phone=$answers['phone_number']??null;
    $report['read']='confirmed';
    $report['phone']=$phone===null||$phone===''?'missing':(is_string($phone)&&preg_match('/^\+[1-9][0-9]{6,14}$/D',trim($phone))?'valid':'invalid');
    $report['name']=is_string($answers['name']??null)&&trim($answers['name'])!=='';
    if($routeId===''){
        try{$routeId=tiktokResolveBinding(tiktokBindings($test['owner'],$test['app']),$test['advertiser'],$test['form'])['route'];}
        catch(InvalidArgumentException $e){$report['routing']='no_binding';return $report;}
    }
    $report['route']=$routeId;
    if(ownerOf($routeId)!==$test['owner']||routeDeleted($routeId)){
        $report['routing']='route_unavailable';
        return $report;
    }
    // Mock phone values need not be usable customer numbers. Use only a reserved fixture
    // to check the route configuration when the real mock input was rejected above.
    $fixture=$report['phone']!=='valid';
    $input=['lead_id'=>$test['lead'],'advertiser_id'=>$test['advertiser'],'form_id'=>$test['form'],
        'name'=>'Lead Bridge Test','phone'=>$fixture?'+12025550123':trim($phone)];
    foreach(['campaign_id','ad_id','adgroup_id'] as $field){
        $id=$meta[$field]??null;
        if(is_int($id))$id=(string)$id;
        if(tiktokId($id))$input[$field]=$id;
    }
    try {
        leadPreparation($routeId,entity($routeId,'route'),normalize($input));
        $report['routing']=$fixture?'fixture_ready':'ready';
    }catch(InvalidArgumentException $e){
        $report['routing']='blocked';
        $report['route_error']=$e->getMessage();
    }
    return $report;
}
function tiktokPreviewSave(array $test,array $report,bool $replace): void {
    sql('INSERT INTO tiktok_test_previews VALUES(?,?,?,?,?,?,?) ON CONFLICT(app,advertiser,form,lead) '.($replace
        ?'DO UPDATE SET checked=excluded.checked,report=excluded.report WHERE owner=excluded.owner'
        :'DO NOTHING'),[
        $test['app'],$test['advertiser'],$test['form'],$test['lead'],$test['owner'],gmdate('c'),
        json_encode($report,JSON_THROW_ON_ERROR)
    ]);
}
function tiktokPreviewTick(?callable $http=null): void {
    if(setting('tiktok_delivery_probe')==='')return;
    $config=tiktokConfig();
    if(!tiktokDeliveryEnabled($config))return;
    tiktokDeliveryTestSchema();
    tiktokDeliverySchema();
    tiktokPreviewSchema();
    $test=sql(tiktokPreviewTestQuery().'
        AND NOT EXISTS(SELECT 1 FROM tiktok_test_previews v WHERE v.app=t.app
            AND v.advertiser=t.advertiser AND v.form=t.form AND v.lead=t.lead)
        ORDER BY t.rowid LIMIT 1',[$config['app_id']])->fetch();
    if(!$test)return;
    tiktokPreviewSave($test,tiktokPreviewRead($config,$test,http:$http),false);
}
function tiktokPreviewWorkerTick(): void {
    static $next=0;
    if(time()<$next||setting('tiktok_delivery_probe')==='')return;
    $next=time()+10;
    $control=getenv('BRIDGE_CONTROL')?:home();
    if(is_file($control.'/deploy.pause'))return;
    $lock=fopen($control.'/dispatch.lock',getenv('BRIDGE_CONTROL')?'r':'c');
    if(!$lock)return;
    try {
        if(flock($lock,LOCK_EX|LOCK_NB)&&!is_file($control.'/deploy.pause'))tiktokPreviewTick();
    }catch(Throwable $e){error_log('Lead Bridge TikTok preview: '.get_class($e));}
    finally{fclose($lock);}
}
function tiktokPreviewMutation(string $owner,array $config,string $advertiser,string $form,string $lead,string $routeId,?callable $http=null): void {
    if(!tiktokDeliveryEnabled($config))throw new InvalidArgumentException('Проверка доставки выключена.');
    if(!tiktokId($advertiser)||!tiktokId($form)||!tiktokId($lead))throw new InvalidArgumentException('Некорректный ID теста.');
    if($routeId!==''&&(ownerOf($routeId)!==$owner||routeDeleted($routeId)))throw new InvalidArgumentException('Связка недоступна.');
    opsRecheck();
    tiktokDeliveryTestSchema();
    tiktokDeliverySchema();
    tiktokPreviewSchema();
    $test=sql(tiktokPreviewTestQuery().' AND t.owner=? AND t.advertiser=? AND t.form=? AND t.lead=?',[
        $config['app_id'],$owner,$advertiser,$form,$lead
    ])->fetch();
    if(!$test)throw new InvalidArgumentException('Для этого тестового лида нет подтверждённого уведомления.');
    tiktokPreviewSave($test,tiktokPreviewRead($config,$test,$routeId,$http),true);
}
function tiktokPreviewCard(array $test,array $routes,bool $canRun): void {
    $args=[$test['app'],$test['advertiser'],$test['form'],$test['lead'],$test['owner']];
    $preview=sql('SELECT checked,report FROM tiktok_test_previews WHERE app=? AND advertiser=? AND form=? AND lead=? AND owner=?',$args)->fetch();
    $report=$preview?json_decode($preview['report'],true,16,JSON_THROW_ON_ERROR):[];
    echo '<details'.($preview?' open':'').'><summary>Предварительный просмотр тестового лида</summary>';
    if($preview){
        $read=['confirmed'=>'Лид прочитан из TikTok API','mismatch'=>'TikTok вернул другой лид или форму',
            'invalid_answers'=>'TikTok вернул ответы в неизвестном формате','unavailable'=>'Данные лида недоступны'];
        $phone=['valid'=>'Телефон в международном формате','missing'=>'Телефон отсутствует в ответе',
            'invalid'=>'Тестовый телефон не прошёл проверку международного формата'];
        $routing=['ready'=>'Параметры маршрута проверены',
            'fixture_ready'=>'Параметры маршрута проверены на подставном номере',
            'no_binding'=>'У формы нет привязки. Выберите связку для проверки',
            'blocked'=>'Маршрут заблокирован','route_unavailable'=>'Связка недоступна'];
        echo '<p>'.h(displayDate($preview['checked']).' · '.$read[$report['read']]).'</p>';
        if($report['read']==='confirmed'){
            echo '<p>'.h($phone[$report['phone']].' · '.($report['name']?'Имя получено':'Имя отсутствует')).'</p>';
        }
        if(isset($routing[$report['routing']]))echo '<p>'.h($routing[$report['routing']]).'</p>';
        $routeId=$report['route'];
        if($routeId!==''&&ownerOf($routeId)===$test['owner']&&!routeDeleted($routeId)){
            echo '<p>'.h(entity($routeId,'route')['name']).'</p>';
        }
        if(isset($report['route_error']))echo '<p>'.h($report['route_error']).'</p>';
        tiktokShowRequestDetails($report);
    }else{
        echo '<p>Обновите страницу после получения и обработки уведомления.</p>';
    }
    if($canRun&&sql(tiktokPreviewTestQuery().' AND t.advertiser=? AND t.form=? AND t.lead=? AND t.owner=?',$args)->fetch()){
        echo '<form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_preview_test">';
        foreach(['advertiser','form','lead'] as $field){
            echo '<input type="hidden" name="preview_'.$field.'" value="'.h($test[$field]).'">';
        }
        echo '<label>Связка для проверки <select name="preview_route"><option value="">По привязке формы</option>';
        foreach($routes as $id=>$name){
            echo '<option value="'.h($id).'"'.(($report['route']??'')===$id?' selected':'').'>'.h($name).'</option>';
        }
        echo '</select></label><button>Проверить без отправки</button></form>';
    }
    echo '</details>';
}
