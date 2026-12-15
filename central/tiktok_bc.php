<?php
function tiktokBcGrants(array $grants): array {
    $out=[];
    foreach($grants as $grant){
        $key=hash('sha256',$grant['token']);
        $out[$key]??=['token'=>$grant['token'],'ids'=>[]];
        $out[$key]['ids']=array_values(array_unique(array_merge($out[$key]['ids'],$grant['ids']),SORT_STRING));
    }
    return $out;
}

function tiktokBcList(string $path,array $query,string $token,?callable $http,float $deadline): array {
    $rows=[];
    for($page=1;;$page++){
        if(microtime(true)>$deadline)throw new InvalidArgumentException('TikTok не успел вернуть полный список.');
        $diagnostic=[];
        try{
            $result=tiktokCall(TIKTOK_API.$path.'?'.http_build_query($query+['page'=>$page,'page_size'=>50]),
                null,['Access-Token: '.$token],$http,$diagnostic);
        }catch(InvalidArgumentException $e){throw tiktokIntakeDiagnostic($e,$diagnostic);}
        $total=$result['page_info']['total_page']??null;
        $list=$result['list']??null;
        if(!is_array($list)||!array_is_list($list)||!is_int($total)||$total<0||$total>100
            ||($result['page_info']['page']??null)!==$page||($total===0&&$list)){
            throw new InvalidArgumentException('TikTok вернул неполный список Business Center.');
        }
        foreach($list as $row){
            if($path==='/v1.3/bc/get/'){
                $id=$row['bc_info']['bc_id']??null;
                $name=$row['bc_info']['name']??null;
            }else{
                $id=$row['asset_id']??null;
                $name=$row['asset_name']??null;
            }
            if(!tiktokId($id)||!is_string($name))throw new InvalidArgumentException('TikTok вернул некорректные данные Business Center.');
            $rows[$id]=trim($name);
        }
        if($page>=$total)return $rows;
    }
}

function tiktokBcSaved(string $owner,array $config): array {
    $saved=setting('tiktok_bc_'.$owner);
    $catalog=$saved!==''?unseal($saved):[];
    return ($catalog['app']??null)===($config['app_id']??null)?($catalog['grants']??[]):[];
}

function tiktokBcView(array $catalog,array $grants): array {
    $centers=[];
    foreach(tiktokBcGrants($grants) as $key=>$grant){
        $allowed=array_fill_keys($grant['ids'],true);
        foreach($catalog[$key]??[] as $id=>$center){
            $centers[$id]??=['name'=>$center['name'],'accounts'=>[],'loaded'=>false,'complete'=>true];
            $view=&$centers[$id];
            if($center['accounts']===null)$view['complete']=false;
            else{
                $view['loaded']=true;
                $view['accounts']+=array_intersect_key($center['accounts'],$allowed);
            }
            unset($view);
        }
    }
    uasort($centers,static fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
    return $centers;
}

function tiktokBcSync(array $catalog,array $grants,string $centerId,bool $reload=false,?callable $http=null): array {
    $grants=tiktokBcGrants($grants);
    $catalog=array_intersect_key($catalog,$grants);
    $errors=[];$finished=0;
    $deadline=microtime(true)+18;
    $http??=static fn($url,$body,$headers)=>httpRequest($url,$body,$headers,4);
    foreach($grants as $key=>$grant){
        $previous=$catalog[$key]??[];
        if($centerId!==''&&!isset($previous[$centerId]))continue;
        if($centerId!==''&&!$reload&&$previous[$centerId]['accounts']!==null)continue;
        if($centerId===''){
            try{
                $found=tiktokBcList('/v1.3/bc/get/',[],$grant['token'],$http,$deadline);
            }catch(InvalidArgumentException $e){$errors[$e->getMessage()]=$e->getMessage();continue;}
            $centers=[];
            foreach($found as $id=>$name)$centers[$id]=['name'=>$name,'accounts'=>$previous[$id]['accounts']??null];
            $catalog[$key]=$centers;
            $finished++;
            $toLoad=$reload?array_keys($centers):[];
            // Resume with cabinets that have never been loaded before refreshing cached lists.
            usort($toLoad,static fn($a,$b)=>($centers[$b]['accounts']===null)<=>($centers[$a]['accounts']===null));
        }else $toLoad=[$centerId];
        foreach($toLoad as $id){
            try{
                $accounts=tiktokBcList('/v1.3/bc/asset/get/',['bc_id'=>(string)$id,'asset_type'=>'ADVERTISER'],$grant['token'],$http,$deadline);
                $catalog[$key][$id]['accounts']=array_intersect_key($accounts,array_fill_keys($grant['ids'],true));
                $finished++;
            }catch(InvalidArgumentException $e){$errors[$e->getMessage()]=$e->getMessage();}
        }
    }
    return [$catalog,$finished,array_values($errors)];
}

function tiktokBcManualGroups(string $owner): array {
    $saved=setting('tiktok_bc_manual_'.$owner);
    return $saved===''?[]:unseal($saved);
}

function tiktokBcManualView(array $groups,array $grants): array {
    $allowed=array_fill_keys(array_merge(...array_column($grants,'ids')),'');
    $centers=[];
    foreach($groups as $id=>$group){
        $centers[$id]=['name'=>$group['name'],'accounts'=>array_intersect_key($allowed,array_fill_keys($group['ids'],true)),
            'loaded'=>true,'complete'=>true,'manual'=>true];
    }
    uasort($centers,static fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
    return $centers;
}

function tiktokBcSaveManual(string $owner,array $config,string $groupId,string $name,mixed $ids): string {
    if(!is_array($ids)||!array_is_list($ids)||!$ids)throw new InvalidArgumentException('Отметьте хотя бы один подключённый кабинет.');
    db()->exec('BEGIN IMMEDIATE');
    try{
        if((tiktokConfig()['revision']??null)!==($config['revision']??null))throw new InvalidArgumentException('Приложение TikTok изменилось. Обновите страницу.');
        $grants=tiktokGrants($owner,$config);
        foreach($ids as $id){
            if(!tiktokId($id))throw new InvalidArgumentException('Некорректный ID кабинета.');
            tiktokGrantToken($grants,$id);
        }
        $groups=tiktokBcManualGroups($owner);
        if($groupId!==''&&!isset($groups[$groupId]))throw new InvalidArgumentException('Группа БЦ недоступна.');
        $groupId=$groupId?:'manual-'.bin2hex(random_bytes(12));
        $groups[$groupId]=['name'=>$name,'ids'=>array_values(array_unique($ids,SORT_STRING))];
        setting('tiktok_bc_manual_'.$owner,seal($groups));
        audit('tiktok_bc_manual_save',$groupId);
        db()->exec('COMMIT');
    }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
    return $groupId;
}

function tiktokBcMutation(string $op,string $owner): never {
    $config=tiktokConfig();
    $grants=tiktokGrants($owner,$config);
    if(!$grants)throw new InvalidArgumentException('Сначала подключите рекламные кабинеты TikTok.');
    if($op==='tiktok_bc_manual_save'){
        opsRecheck();bridgeBackground($owner);
        $_SESSION['tiktok_bc']=tiktokBcSaveManual($owner,$config,clean($_POST['manual_bc']??'',40),
            required($_POST,'manual_bc_name',160),$_POST['manual_bc_accounts']??[]);
        $_SESSION['tiktok_flash']=['notice'=>'Список кабинетов БЦ сохранён.'];
        redirect('?page=tiktok#business-centers');
    }
    $catalog=tiktokBcSaved($owner,$config);
    $centerId=$op==='tiktok_bc_refresh'?'':clean($_POST['business_center']??'',40);
    if($op==='tiktok_bc_choose'&&$centerId===''){
        unset($_SESSION['tiktok_bc']);
        redirect('?page=tiktok#business-centers');
    }
    if($op==='tiktok_bc_choose'&&isset(tiktokBcManualGroups($owner)[$centerId])){
        $_SESSION['tiktok_bc']=$centerId;
        redirect('?page=tiktok#business-centers');
    }
    if($centerId!==''&&(!tiktokId($centerId)||!isset(tiktokBcView($catalog,$grants)[$centerId]))){
        throw new InvalidArgumentException('Business Center недоступен. Обновите список БЦ.');
    }
    [$catalog,$finished,$errors]=tiktokBcSync($catalog,$grants,$centerId,in_array($op,['tiktok_bc_refresh','tiktok_bc_reload'],true));
    opsRecheck();bridgeBackground($owner);
    if((tiktokConfig()['revision']??null)!==$config['revision']||tiktokGrants($owner,$config)!==$grants){
        throw new InvalidArgumentException('Доступ TikTok изменился. Обновите список БЦ.');
    }
    if($finished){
        setting('tiktok_bc_'.$owner,seal(['app'=>$config['app_id'],'grants'=>$catalog]));
        audit($op,$centerId);
    }
    if($centerId!=='')$_SESSION['tiktok_bc']=$centerId;
    if($errors){
        $_SESSION['tiktok_flash']=['error'=>($finished?'Список обновлён частично. ':'').implode(' ',array_slice($errors,0,3))
            .' Если TikTok отказал в доступе, проверьте разрешения /bc/get/ и /bc/asset/get/ и обновите авторизацию.'];
    }elseif($finished){
        $_SESSION['tiktok_flash']=['notice'=>$centerId===''?'БЦ и кабинеты загружены из TikTok.':'Кабинеты Business Center загружены.'];
    }
    redirect('?page=tiktok#business-centers');
}

function tiktokBcManualEditor(array $accounts,string $id='',array $group=[]): void {
    echo '<details class="bc-manual"><summary>'.($id===''?'Добавить БЦ вручную':'Изменить состав БЦ').'</summary>
        <form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_bc_manual_save">
        <input type="hidden" name="manual_bc" value="'.h($id).'">
        <label>Название БЦ<input name="manual_bc_name" maxlength="160" value="'.h($group['name']??'').'" required></label>
        <fieldset class="bc-accounts"><legend>Подключённые кабинеты</legend><div class="bc-account-list">';
    foreach($accounts as $account=>$label){
        echo '<label><input type="checkbox" name="manual_bc_accounts[]" value="'.h($account).'"'
            .(isset($group['accounts'][$account])?' checked':'').'>'.h($label).'</label>';
    }
    echo '</div></fieldset><button>Сохранить группу БЦ</button></form></details>';
}

function tiktokBcOptions(array $centers): array {
    $options=[''=>'Все подключённые кабинеты'];
    foreach($centers as $id=>$center){
        $label=$center['name']?:'Business Center';
        $label.=!empty($center['manual'])?' · вручную':' · '.$id;
        $options[$id]=$label.($center['loaded']?' · кабинетов: '.count($center['accounts']):' · кабинеты ещё не загружены');
    }
    return $options;
}

function tiktokBcForms(string $owner,string $app,array $accounts): array {
    if(!$accounts)return [];
    tiktokIntakeSchema();
    $sources=sql("SELECT s.form,s.advertiser,s.route,e.data FROM tiktok_sources s
        JOIN entities e ON e.id=s.route AND e.owner=s.owner AND e.kind='route'
        WHERE s.owner=? AND s.app=? AND s.state='active' AND s.subscription<>''
            AND NOT EXISTS (SELECT 1 FROM deleted_routes WHERE id=s.route)
        ORDER BY s.started DESC,s.id DESC",[$owner,$app]);
    $forms=[];$routes=[];
    foreach($sources as $source){
        if(!isset($accounts[$source['advertiser']])||!tiktokId($source['form']))continue;
        $route=$source['route'];
        $routes[$route]??=unseal($source['data']);
        if(empty($routes[$route]['active']))continue;
        $id=$source['form'];
        $forms[$id]??=['id'=>$id,'accounts'=>0,'routes'=>[]];
        $forms[$id]['accounts']++;
        $forms[$id]['routes'][$route]=$routes[$route]['name'];
    }
    return array_values($forms);
}

function tiktokBcFormsCard(array $forms): void {
    echo '<h3>Формы с включённым приёмом</h3>';
    if(!$forms){
        echo '<p class="muted">В этом БЦ пока нет форм с включённым приёмом через TikTok API.</p>';
        return;
    }
    echo '<div class="scroll"><table><thead><tr><th>Form ID</th><th>Связки</th><th>Кабинетов с приёмом</th><th>Для автозалива</th></tr></thead><tbody>';
    foreach($forms as $form){
        $id=h($form['id']);
        $routes=implode('<br>',array_map('h',$form['routes']));
        echo '<tr><td><code id="bc-form-'.$id.'">'.$id.'</code></td><td>'.$routes.'</td><td>'.h($form['accounts']).'</td>'
            .'<td><button class="secondary" type="button" data-copy="bc-form-'.$id.'">Скопировать Form ID</button></td></tr>';
    }
    echo '</tbody></table></div><p id="copy-status" role="status" aria-live="polite"></p>';
}

function tiktokBcCard(array $centers,string $selected,array $accounts,array $forms): void {
    echo '<div class="card" id="business-centers"><h2>Business Center</h2>';
    echo '<form method="post" class="actions">'.csrf()
        .'<button name="op" value="tiktok_bc_refresh">Обновить БЦ и кабинеты из TikTok</button></form>';
    if($centers){
        echo '<form method="post" class="bc-select">'.csrf();
        options('business_center','Выберите БЦ',tiktokBcOptions($centers),$selected,false);
        echo '<button name="op" value="tiktok_bc_choose">Показать кабинеты</button></form>';
        if($selected!==''){
            $view=$centers[$selected];
            if($view['loaded'])tiktokBcFormsCard($forms);
            if($view['accounts']){
                echo '<details class="bc-directory" open><summary>Кабинеты · '.count($view['accounts']).'</summary><ul class="bc-account-list">';
                foreach(array_intersect_key($accounts,$view['accounts']) as $id=>$name){
                    $url='?page=tiktok&amp;pick_advertiser='.rawurlencode((string)$id).'#tiktok-forms';
                    echo '<li><a href="'.$url.'">'.h($name).'</a></li>';
                }
                echo '</ul></details>';
            }elseif($view['loaded']){
                echo '<p>В выбранном БЦ нет кабинетов с действующим доступом Lead Bridge.</p>';
            }else{
                echo '<p>Нажмите «Показать кабинеты», чтобы загрузить список.</p>';
            }
            if($view['loaded']&&!$view['complete'])echo '<p>По части подключений обновите кабинеты БЦ из TikTok.</p>';
            if(!empty($view['manual']))tiktokBcManualEditor($accounts,$selected,$view);
        }
    }else{
        echo '<p>Загрузите БЦ и кабинеты из TikTok или добавьте свою группу вручную.</p>';
    }
    tiktokBcManualEditor($accounts);
    echo '<details><summary>Подписать кабинеты вручную</summary><form method="post">'.csrf().'
        <input type="hidden" name="op" value="tiktok_account_aliases">
        <label>Две колонки — ID и название кабинета<textarea name="account_aliases" rows="4" maxlength="100000" required></textarea></label>
        <p>Скопируйте обе колонки из таблицы и вставьте сюда. Ручные названия действуют в вашем Lead Bridge.</p>
        <button>Сохранить названия</button></form></details>
        <details><summary>Дополнительные действия</summary><form method="post">'.csrf().'<div class="actions">
        <button class="secondary" name="op" value="tiktok_refresh_names">Обновить названия кабинетов</button>';
    if($selected!==''&&empty($centers[$selected]['manual'])){
        echo '<input type="hidden" name="business_center" value="'.h($selected).'"><button class="secondary" name="op" value="tiktok_bc_reload">Обновить кабинеты БЦ</button>';
    }
    echo '</div></form></details></div>';
}
