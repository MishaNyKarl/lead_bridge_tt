<?php
const AFF1_API='https://api.aff1.com/v3';
const AFF1_STATUSES=['new'=>'new','approved'=>'approved','cancelled'=>'rejected','trashed'=>'trash'];

function aff1Hash(mixed $value): bool {
    return is_string($value)&&preg_match('/^[A-Za-z0-9_-]{8}$/D',$value)===1;
}

function aff1Destination(array $route): array {
    $target=$route['aff1_target']??'';
    $flow=$route['aff1_flow']??'';
    if(($target==='')===($flow==='')||!aff1Hash($target!==''?$target:$flow)){
        throw new InvalidArgumentException('Укажите один хеш AFF1 из 8 символов: цели или потока.');
    }
    return $flow!==''?['flow_hash'=>$flow]:['target_hash'=>$target];
}

function aff1ValidateToken(string $token): void {
    if(!preg_match('/^[!-~]{1,16}$/D',$token))throw new InvalidArgumentException('Введите API-ключ AFF1 из кабинета (до 16 символов).');
}

function aff1Fields(array $route): array {
    $fields=aff1Destination($route);
    $country=$route['aff1_country']??'';
    if($country!==''){
        if(!preg_match('/^[A-Z]{2}$/D',$country))throw new InvalidArgumentException('Укажите двухбуквенный код страны AFF1.');
        $fields['country_code']=$country;
    }
    return $fields;
}

function aff1Request(array $partner,array $route,array $p,string $click): array {
    aff1ValidateToken($partner['token']??'');
    $fields=aff1Fields($route)+['api_key'=>$partner['token'],'phone'=>ltrim($p['phone'],'+'),'name'=>$p['name'],'clickid'=>$click];
    if(filter_var($p['ip']??'',FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))$fields['ip']=$p['ip'];
    $boundary='LeadBridge'.bin2hex(random_bytes(16));
    $body='';
    foreach($fields as $field=>$value)$body.="--$boundary\r\nContent-Disposition: form-data; name=\"$field\"\r\n\r\n$value\r\n";
    return [AFF1_API.'/lead.create',$body."--$boundary--\r\n",['Content-Type: multipart/form-data; boundary='.$boundary]];
}

function aff1Code(array $response,mixed $document): ?string {
    if(($response['code']??0)===429)return '429';
    $code=$document['error_code']??null;
    if($code===429||$code==='429')return '429';
    return in_array($code,['FORBIDDEN_ERROR','VALIDATION_ERROR','SERVER_ERROR','NOT_VALID_TARGET_HASH','CANNOT_DETECT_TARGET_GEO','LEAD_DOUBLE'],true)?$code:null;
}

function aff1Diagnostic(array $response,mixed $document,string $token): array {
    $requestId=($response['request_id']??'')?:($document['request_id']??null);
    if(!is_string($requestId)||$requestId===$token||!preg_match('/^[a-zA-Z0-9_-]{8,80}$/D',$requestId))$requestId=null;
    return ['http'=>(int)($response['code']??0),'code'=>aff1Code($response,$document),'request_id'=>$requestId];
}

function aff1Trace(string $operation,string $subject,string $result,array $diagnostic): void {
    try{
        sql('INSERT INTO aff1_trace(created,operation,subject,result,http,provider_code,request_id) VALUES(?,?,?,?,?,?,?)',
            [gmdate('c'),$operation,$subject,$result,$diagnostic['http'],$diagnostic['code'],$diagnostic['request_id']]);
        sql('DELETE FROM aff1_trace WHERE id<=(SELECT id FROM aff1_trace ORDER BY id DESC LIMIT 1 OFFSET 2000)');
    }catch(Throwable $e){error_log('Lead Bridge AFF1: не удалось записать диагностику');}
}

function aff1ThrottleKey(string $token): string {
    return hash_hmac('sha256','aff1:'.$token,file_get_contents(home().'/master.key'));
}

function aff1Reserve(string $receipt,string $token,int $now): bool {
    $key=aff1ThrottleKey($token);
    db()->exec('BEGIN IMMEDIATE');
    try{
        // Every attempted request uses capacity, including a request without a response.
        sql('DELETE FROM aff1_attempts WHERE sent_at<?',[$now-900]);
        sql('DELETE FROM aff1_block WHERE until_at<=?',[$now]);
        $due=(int)sql('SELECT until_at FROM aff1_block WHERE account=?',[$key])->fetchColumn();
        $recent=sql('SELECT sent_at FROM aff1_attempts WHERE account=? ORDER BY sent_at DESC',[$key])->fetchAll(PDO::FETCH_COLUMN);
        foreach([60=>20,300=>60,900=>100] as $seconds=>$limit){
            $oldest=$recent[$limit-1]??0;
            if($oldest>=$now-$seconds)$due=max($due,$oldest+$seconds+1);
        }
        if($due>$now){
            sql('INSERT INTO aff1_wait VALUES(?,?) ON CONFLICT(lead) DO UPDATE SET next_at=excluded.next_at',[$receipt,$due]);
        }else{
            sql('DELETE FROM aff1_wait WHERE lead=?',[$receipt]);
            sql('INSERT INTO aff1_attempts(account,sent_at) VALUES(?,?)',[$key,$now]);
        }
        db()->exec('COMMIT');
        return $due<=$now;
    }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
}

function aff1Block(string $token,int $now): void {
    sql('INSERT INTO aff1_block VALUES(?,?) ON CONFLICT(account) DO UPDATE SET until_at=MAX(until_at,excluded.until_at)',
        [aff1ThrottleKey($token),$now+3600]);
}

function aff1StatusRows(array $response,mixed $document): array {
    $data=$document['data']??null;
    if(($response['error']??'')!==''||($response['code']??0)!==200||($document['status']??null)!=='success'
        ||!is_array($data)||!array_is_list($data)||count($data)>100){
        throw new RuntimeException('AFF1 не подтвердила чтение статусов');
    }
    $rows=[];
    foreach($data as $row){
        $hash=$row['hash']??null;
        if(!aff1Hash($hash)||isset($rows[$hash])||!is_string($row['status']??null)){
            throw new RuntimeException('AFF1 вернула неоднозначные статусы');
        }
        $rows[$hash]=['stage'=>$row['status']];
    }
    return $rows;
}
