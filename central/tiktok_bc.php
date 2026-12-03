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
        try{
            if($centerId===''){
                $found=tiktokBcList('/v1.3/bc/get/',[],$grant['token'],$http,$deadline);
                $centers=[];
                foreach($found as $id=>$name)$centers[$id]=['name'=>$name,'accounts'=>$previous[$id]['accounts']??null];
                $catalog[$key]=$centers;
            }else{
                $accounts=tiktokBcList('/v1.3/bc/asset/get/',['bc_id'=>$centerId,'asset_type'=>'ADVERTISER'],$grant['token'],$http,$deadline);
                $catalog[$key][$centerId]['accounts']=array_intersect_key($accounts,array_fill_keys($grant['ids'],true));
            }
            $finished++;
        }catch(InvalidArgumentException $e){$errors[$e->getMessage()]=$e->getMessage();}
    }
    return [$catalog,$finished,array_values($errors)];
}

function tiktokBcMutation(string $op,string $owner): never {
    $config=tiktokConfig();
    $grants=tiktokGrants($owner,$config);
    if(!$grants)throw new InvalidArgumentException('Сначала подключите рекламные кабинеты TikTok.');
    $catalog=tiktokBcSaved($owner,$config);
    $centerId=$op==='tiktok_bc_refresh'?'':clean($_POST['business_center']??'',40);
    if($op==='tiktok_bc_choose'&&$centerId===''){
        unset($_SESSION['tiktok_bc']);
        redirect('?page=tiktok#business-centers');
    }
    if($centerId!==''&&(!tiktokId($centerId)||!isset(tiktokBcView($catalog,$grants)[$centerId]))){
        throw new InvalidArgumentException('Business Center недоступен. Обновите список БЦ.');
    }
    [$catalog,$finished,$errors]=tiktokBcSync($catalog,$grants,$centerId,$op==='tiktok_bc_reload');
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
        $_SESSION['tiktok_flash']=['notice'=>$centerId===''?'Список Business Center обновлён.':'Кабинеты Business Center загружены.'];
    }
    redirect('?page=tiktok#business-centers');
}

function tiktokBcCard(array $centers,string $selected): void {
    echo '<div class="card" id="business-centers"><h2>Business Center</h2>';
    if($centers){
        $options=[''=>'Все подключённые кабинеты'];
        foreach($centers as $id=>$center)$options[$id]=($center['name']?:'Business Center').' · '.$id;
        echo '<form method="post">'.csrf();
        options('business_center','Выберите БЦ',$options,$selected,false);
        echo '<div class="actions"><button name="op" value="tiktok_bc_choose">Показать кабинеты</button><button class="secondary" name="op" value="tiktok_bc_refresh">Обновить список БЦ</button>';
        if($selected!=='')echo '<button class="secondary" name="op" value="tiktok_bc_reload">Обновить кабинеты БЦ</button>';
        echo '</div></form>';
        if($selected!==''){
            $view=$centers[$selected];
            if(!$view['loaded'])echo '<p>Список кабинетов БЦ ещё не загружен. Нажмите «Обновить кабинеты БЦ».</p>';
            elseif(!$view['accounts'])echo '<p>В этом БЦ нет кабинетов с действующим доступом Lead Bridge. При необходимости добавьте их через авторизацию TikTok.</p>';
            if($view['loaded']&&!$view['complete'])echo '<p>Показаны загруженные кабинеты. По части подключений обновите список кабинетов БЦ.</p>';
        }
    }else{
        echo '<p>Загрузите БЦ, доступные через ваши подключения TikTok. Для другого аккаунта сначала добавьте его кабинеты через TikTok.</p>
          <form method="post">'.csrf().'<button class="secondary" name="op" value="tiktok_bc_refresh">Найти мои Business Center</button></form>';
    }
    echo '</div>';
}
