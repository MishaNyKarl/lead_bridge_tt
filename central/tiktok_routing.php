<?php
function tiktokRoutingSchema(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS tiktok_bindings (
        owner TEXT NOT NULL, app TEXT NOT NULL, advertiser TEXT NOT NULL, form TEXT NOT NULL,
        library TEXT NOT NULL, route TEXT NOT NULL, PRIMARY KEY(owner,app,advertiser,form)
    )');
}
function tiktokBindings(string $owner,string $app): array {
    tiktokRoutingSchema();
    return sql('SELECT advertiser,form,library,route FROM tiktok_bindings WHERE owner=? AND app=? ORDER BY form,advertiser',[$owner,$app])->fetchAll();
}
function tiktokSaveBinding(string $owner,string $app,array $grants,array $binding): void {
    foreach(['advertiser','form','library'] as $key){
        if(!tiktokId($binding[$key]))throw new InvalidArgumentException('Укажите числовые ID кабинета, формы и библиотеки.');
    }
    tiktokGrantToken($grants,$binding['advertiser']);
    $route=$binding['route'];
    if(ownerOf($route)!==$owner||routeDeleted($route))throw new InvalidArgumentException('Связка недоступна.');
    entity($route,'route');
    tiktokRoutingSchema();
    sql('INSERT INTO tiktok_bindings VALUES(?,?,?,?,?,?) ON CONFLICT(owner,app,advertiser,form)
        DO UPDATE SET library=excluded.library,route=excluded.route',[
        $owner,$app,$binding['advertiser'],$binding['form'],$binding['library'],$route
    ]);
}
function tiktokResolveBinding(array $bindings,string $advertiser,string $form): array {
    if(!tiktokId($advertiser)||!tiktokId($form))throw new InvalidArgumentException('Не определён кабинет или форма.');
    foreach($bindings as $binding){
        if($binding['advertiser']===$advertiser&&$binding['form']===$form)return $binding;
    }
    throw new InvalidArgumentException('Для кабинета и формы нет привязки.');
}
function tiktokRoutingReport(string $owner,string $app,array $grants,array $bindings): array {
    $cases=[];$seen=[];
    $run=function(string $scenario,array $input)use($bindings,$grants,$owner,&$seen,&$cases): void {
        $case=['scenario'=>$scenario,'input'=>$input,'route'=>null];
        try{
            $binding=tiktokResolveBinding($bindings,$input['advertiser_id'],$input['form_id']);
            tiktokGrantToken($grants,$binding['advertiser']);
            $routeId=$binding['route'];
            if(ownerOf($routeId)!==$owner||routeDeleted($routeId))throw new InvalidArgumentException('Связка недоступна.');
            $case['route']=$routeId;
            $route=entity($routeId,'route');
            $payload=normalize($input+['phone'=>'+12025550123','name'=>'Fixture']);
            $fingerprint=hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR));
            $key='lead:'.$payload['lead_id'];
            if(isset($seen[$key])){
                if($seen[$key]!==[$routeId,$fingerprint])throw new InvalidArgumentException('Тот же Lead ID поступил с другими данными или в другую связку.');
                $case+=['result'=>'duplicate','detail'=>'Повтор уже принятого синтетического события.'];
            }else{
                $case['stage']='preflight';
                leadPreparation($routeId,$route,$payload);
                $seen[$key]=[$routeId,$fingerprint];
                $case+=['result'=>'ready','detail'=>'Связка выбрана, входные данные и параметры отправки проверены.'];
            }
        }catch(InvalidArgumentException $e){$case+=['result'=>'blocked','detail'=>$e->getMessage()];}
        $cases[]=$case;
    };
    foreach($bindings as $binding){
        $leadId='990'.str_pad((string)(count($cases)+1),16,'0',STR_PAD_LEFT);
        $input=['lead_id'=>$leadId,'advertiser_id'=>$binding['advertiser'],'form_id'=>$binding['form']];
        $run('new',$input);
        $run('repeat',$input);
        $run('missing_advertiser',array_replace($input,['advertiser_id'=>'']));
    }
    return ['schema_version'=>1,'mode'=>'simulation','app_id'=>$app,'created_at'=>gmdate('c'),'bindings'=>$bindings,'cases'=>$cases];
}
function tiktokRoutingMutation(string $op,array $user): void {
    $owner=$user['id'];
    $config=tiktokConfig();
    if(!$config)throw new InvalidArgumentException('Приложение TikTok не настроено.');
    $app=$config['app_id'];
    if($op==='tiktok_bind_simulation'){
        $binding=[];
        foreach(['advertiser','form','library','route'] as $key)$binding[$key]=required($_POST,$key==='advertiser'?'routing_advertiser':$key,80);
    }
    tiktokRoutingSchema();
    opsRecheck();
    db()->exec('BEGIN IMMEDIATE');
    try{
        bridgeBackground($owner);
        if(tiktokConfig()['app_id']!==$app)throw new InvalidArgumentException('Приложение TikTok изменилось. Обновите страницу.');
        $grants=tiktokGrants($owner,$config);
        if($op==='tiktok_bind_simulation'){
            tiktokSaveBinding($owner,$app,$grants,$binding);
            audit('tiktok_bind_simulation',$binding['route']);
        }else{
            $bindings=tiktokBindings($owner,$app);
            if(!$bindings)throw new InvalidArgumentException('Добавьте хотя бы одну привязку.');
            $report=tiktokRoutingReport($owner,$app,$grants,$bindings);
            setting('tiktok_simulation_'.$owner,seal($report));
            audit('tiktok_simulation');
        }
        db()->exec('COMMIT');
    }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
    redirect('?page=tiktok#tiktok-routing');
}
function tiktokLastSimulation(string $owner): array {
    $saved=setting('tiktok_simulation_'.$owner);
    if(!$saved)return [];
    $report=unseal($saved);
    return $report['app_id']===(tiktokConfig()['app_id']??null)?$report:[];
}
function tiktokRoutingCard(string $owner,string $app,array $accounts,string $selected): void {
    $routes=[];
    foreach(uiEntities('route') as $id=>$route){
        if(ownerOf($id)===$owner)$routes[$id]=$route['name'];
    }
    $bindings=tiktokBindings($owner,$app);
    echo '<div class="card" id="tiktok-routing"><h2>Проверка маршрутизации</h2><p>Привязки в режиме проверки. Используются синтетические события, внешних запросов и постановки в очередь нет.</p>';
    if($routes){
        echo '<form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_bind_simulation">';
        options('routing_advertiser','Кабинет',$accounts,$selected);
        input('form','Form ID',tiktokId($_GET['form_id']??null)?$_GET['form_id']:'');
        input('library','ID библиотеки',tiktokId($_GET['library']??null)?$_GET['library']:'');
        options('route','Связка',$routes);
        echo '<button>Сохранить привязку для проверки</button></form>';
    }else echo '<p>Для привязки нужна связка в вашем аккаунте.</p>';
    if($bindings){
        echo '<table><thead><tr><th>Кабинет</th><th>Форма</th><th>Библиотека</th><th>Связка</th></tr></thead><tbody>';
        foreach($bindings as $binding){
            echo '<tr><td>'.h($accounts[$binding['advertiser']]??$binding['advertiser']).'</td><td>'.h($binding['form']).'</td><td>'.h($binding['library']).'</td><td>'.h($routes[$binding['route']]??'Недоступна').'</td></tr>';
        }
        echo '</tbody></table><form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_run_simulation"><button>Проверить маршрутизацию</button></form>';
    }
    $report=tiktokLastSimulation($owner);
    if($report){
        echo '<h3>Последняя проверка</h3><p>'.h(displayDate($report['created_at'])).' · <a href="?page=tiktok&amp;download=simulation">Скачать JSON</a></p>';
        echo '<table><thead><tr><th>Сценарий</th><th>Кабинет и форма</th><th>Связка</th><th>Результат</th></tr></thead><tbody>';
        $scenarios=['new'=>'Новая заявка','repeat'=>'Повтор Lead ID','missing_advertiser'=>'Кабинет не определён'];
        foreach($report['cases'] as $case){
            $input=$case['input'];
            echo '<tr><td>'.h($scenarios[$case['scenario']]).'</td><td>'.h($input['advertiser_id']).'<br>'.h($input['form_id']).'</td><td>'.h($routes[$case['route']]??$case['route']??'').'</td><td>'.h($case['detail']).'</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</div>';
}
