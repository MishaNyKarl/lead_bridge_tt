<?php
function tiktokDeliveryEnabled(array $config): bool {
    return isset($config['app_id'])&&setting('tiktok_delivery_probe')===$config['app_id'];
}
function tiktokDeliverySigned(string $body,string $header,string $secret,int $now): bool {
    if($secret===''||strlen($header)>200||!preg_match('/^t=([0-9]{10}),\s*s=([a-f0-9]{64})$/Di',$header,$parts))return false;
    return abs($now-(int)$parts[1])<=300
        &&hash_equals(hash_hmac('sha256',$parts[1].'.'.$body,$secret),strtolower($parts[2]));
}
function tiktokDeliveryContext(array $payload): array {
    $context=[];
    foreach(['advertiser_id','library_id','page_id','form_id','lead_id','ad_id'] as $key){
        $values=[];
        foreach($payload as $part){
            if(is_array($part)&&tiktokId($part[$key]??null))$values[]=$part[$key];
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
function tiktokDeliveryRecord(string $app,string $body,string $logId): void {
    $packet=json_decode($body,true,32,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
    if(!is_array($packet)||array_is_list($packet))throw new InvalidArgumentException('Invalid event');
    if(isset($packet['client_key'])&&$packet['client_key']!==$app)throw new InvalidArgumentException('Wrong app');
    $content=$packet['content']??null;
    if(is_string($content))$content=json_decode($content,true,32,JSON_BIGINT_AS_STRING);
    $context=tiktokDeliveryContext([$packet,$content,$packet['data']??null]);
    $form=$context['page_id']??$context['form_id']??'';
    $advertiser=$context['advertiser_id']??'';
    $library=$context['library_id']??'';
    $owner='';$result='Кабинет или форма не подтверждены';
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
    if($_SERVER['REQUEST_METHOD']!=='POST')jsonReply(['status'=>'method_not_allowed'],405);
    $config=tiktokConfig();
    if(!tiktokDeliveryEnabled($config))jsonReply(['status'=>'disabled'],404);
    $body=file_get_contents('php://input',false,null,0,65537);
    if($body===false||strlen($body)>65536)jsonReply(['status'=>'invalid_size'],413);
    if(!tiktokDeliverySigned($body,$_SERVER['HTTP_TIKTOK_SIGNATURE']??'',$config['secret'],time())){
        error_log('Lead Bridge TikTok: delivery probe signature rejected');
        jsonReply(['status'=>'invalid_signature'],401);
    }
    try{tiktokDeliveryRecord($config['app_id'],$body,$_SERVER['HTTP_X_TT_LOGID']??'');}
    catch(InvalidArgumentException|JsonException $e){jsonReply(['status'=>'invalid_event'],400);}
    jsonReply(['status'=>'ok']);
}
function tiktokDeliveryCard(string $owner,array $config): void {
    $admin=isAdmin();
    $app=$config['app_id'];
    echo '<div class="card" id="tiktok-delivery"><h2>Проверка доставки TikTok</h2>';
    echo '<p>Принимаются только подписанные события. Результат виден здесь, отправка из этого режима выключена.</p>';
    if($admin){
        echo '<p>Callback URL: <code>'.h(rtrim(setting('base_url'),'/').'/?tiktok=delivery').'</code></p>';
        echo '<form method="post">'.csrf().'<input type="hidden" name="op" value="tiktok_delivery_probe">';
        echo tiktokDeliveryEnabled($config)?'<button name="enabled" value="0">Остановить проверку доставки</button>':'<button name="enabled" value="1">Разрешить приём для проверки</button>';
        echo '</form>';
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
