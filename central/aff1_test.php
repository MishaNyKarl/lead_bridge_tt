<?php
declare(strict_types=1);
define('BRIDGE_TEST',true);
require __DIR__.'/action.php';
$work=sys_get_temp_dir().'/bridge-aff1-'.bin2hex(random_bytes(6));
mkdir($work,0700);putenv('BRIDGE_DATA='.$work);file_put_contents($work.'/master.key',random_bytes(32));

function check(bool $ok,string $label): void {
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}

function response(array $body,int $http=200): array {
    return ['code'=>$http,'error'=>'','body'=>json_encode($body,JSON_THROW_ON_ERROR),'request_id'=>'AFF1-FIXTURE-TRACE'];
}

function aff1Form(string $body,array $headers): array {
    $boundary=substr($headers[0],strlen('Content-Type: multipart/form-data; boundary='));
    $fields=[];
    foreach(explode("--$boundary",$body) as $part){
        if(preg_match('/^\r\nContent-Disposition: form-data; name="([a-z_]+)"\r\n\r\n(.*?)\r\n$/sD',$part,$m))$fields[$m[1]]=$m[2];
    }
    return $fields;
}

try{
    setting('base_url','https://bridge.example');
    sql('INSERT INTO users VALUES(?,?,?,?,?,?,?)',['admin','fixture','Fixture','unused','admin',1,'epoch']);
    $partner=['name'=>'AFF1 fixture','type'=>'aff1','token'=>'AFF1TestKey'];
    saveEntity('partner','partner',$partner);
    saveEntity('tracker','tracker',['version'=>'v2','click_url'=>'https://tracker.example/click','api_key'=>'fake']);
    $route=['name'=>'AFF1 fixture','buyer'=>'fixture','tracker'=>'tracker','partner'=>'partner',
        'campaign_key'=>'campaign','active'=>true,'tokens'=>defaultTokens(),'aff1_target'=>'AbCd1234','aff1_country'=>'ZA'];
    saveEntity('route','route',$route);
    $leadSheet='9223372036854776541';
    $row=['values'=>array_map(static fn($v)=>['userEnteredValue'=>['stringValue'=>$v],'effectiveValue'=>['stringValue'=>$v]],[$leadSheet,'Sheet fixture','+27840000001'])];
    [$payload]=googlePayload(['Lead ID','Name','Phone'],$row);
    $sheet=enqueue('route',$route,$payload);
    $requests=[];
    $send=static function(string $url,?string $body,array $headers)use(&$requests): array {
        if(str_starts_with($url,'https://tracker.example/'))return response(['click_info'=>['id'=>'click-'.(count($requests)+1)]]);
        check($url===AFF1_API.'/lead.create','AFF1 sends to the fixed destination without credentials in the URL');
        $fields=aff1Form($body,$headers);
        $requests[]=$fields;
        return response(['status'=>'success','data'=>['lead_hash'=>count($requests)===1?'HashA001':'HashB002'],
            'internal'=>'do-not-persist-provider-body']);
    };
    processLead($sheet['receipt'],$send);
    check($requests[0]===['target_hash'=>'AbCd1234','country_code'=>'ZA','api_key'=>'AFF1TestKey','phone'=>'27840000001',
        'name'=>'Sheet fixture','clickid'=>'click-1'],'Sheets sends only the documented AFF1 fields and keeps Binom click ID');
    $l=sql('SELECT state,partner_id,response FROM leads WHERE id=?',[$sheet['receipt']])->fetch();
    check($l['state']==='sent'&&$l['partner_id']==='HashA001'&&unseal($l['response'])===['http'=>200,'code'=>null,'request_id'=>'AFF1-FIXTURE-TRACE'],
        'AFF1 saves the confirmed lead hash and safe diagnostics');

    $route['aff1_target']='';$route['aff1_flow']='GhIj5678';saveEntity('route','route',$route);
    $app='1234';$form='9223372036854776544';$advertiser='9223372036854776543';$leadTikTok='9223372036854776542';
    setting('tiktok_config',seal(['app_id'=>$app,'revision'=>'test']));
    tiktokSchema();sql('INSERT INTO tiktok_grants VALUES(?,?)',['admin',seal(['app_id'=>$app,'grants'=>[['ids'=>[$advertiser],'token'=>'tt']]])]);
    tiktokIntakeSchema();
    sql("INSERT INTO tiktok_sources(app,owner,advertiser,form,library,route,name_field,phone_field,state,started)
        VALUES(?,'admin',?,?,'','route','name','phone_number','active',?)",[$app,$advertiser,$form,time()-60]);
    check(tiktokIntakeHint($app,['advertiser_id'=>$advertiser,'page_id'=>$form,'lead_id'=>$leadTikTok])===true,'TikTok webhook reaches AFF1 route intake');
    tiktokIntakeTick(static fn()=>response(['code'=>0,'data'=>['meta_data'=>[
        'lead_id'=>$leadTikTok,'page_id'=>$form,'ad_id'=>'456','create_time'=>time()],
        'lead_data'=>['name'=>'API fixture','phone_number'=>'+27840000002']]]));
    $tt=sql('SELECT id FROM leads WHERE external_id=?',[$leadTikTok])->fetchColumn();
    check(is_string($tt),'TikTok API source queues AFF1 lead without IP');
    processLead($tt,$send);
    check(($requests[1]['flow_hash']??null)==='GhIj5678'&&!isset($requests[1]['target_hash'],$requests[1]['ip'])
        &&$requests[1]['clickid']==='click-2','TikTok API uses AFF1 flow and confirmed click');
    check(partnerAcceptedId($partner,response(['status'=>'error','error_code'=>'LEAD_DOUBLE','error_fields'=>['lead_hash'=>['Other123']]]))===''
        &&partnerAcceptedId($partner,response(['status'=>'success','data'=>['lead_hash'=>'broken']]))===''
        &&partnerAcceptedId($partner,response(['status'=>'success','data'=>['lead_hash'=>'HashA001']],500))==='',
        'duplicates, malformed acceptance and HTTP failure do not confirm a new order');

    $pb=['partner'=>'partner','key'=>partnerPostbackKey('partner'),'postback'=>'aff1',
        'clickid'=>'click-1','status'=>'lead_cancel','substatus'=>'trashed','leadid'=>'HashA001'];
    check(receivePostback($pb)['applied']&&result(sql('SELECT * FROM leads WHERE id=?',[$sheet['receipt']])->fetch())['partner_status']==='trash',
        'AFF1 postback maps trash for the matching account and click');
    try{receivePostback(array_replace($pb,['leadid'=>'HashB002','status'=>'lead_approve']));throw new RuntimeException('Wrong hash accepted');}
    catch(InvalidArgumentException $e){check($e->getCode()===409,'AFF1 postback rejects a different accepted hash');}
    $polls=0;
    pollAgencyStatuses(static function($url,$body,$headers)use(&$polls){
        $polls++;
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        $hashes=explode(',',$query['hashes']??'');sort($hashes);
        check(str_starts_with($url,AFF1_API.'/lead.info?')&&$body===null&&$hashes===['HashA001','HashB002'],'AFF1 reads statuses by exact accepted hashes');
        return response(['status'=>'success','data'=>[['hash'=>'HashA001','status'=>'trashed'],['hash'=>'HashB002','status'=>'approved']]]);
    },time());
    check($polls===1&&sql('SELECT status FROM partner_status WHERE lead=?',[$tt])->fetchColumn()==='approved','AFF1 sets approved from read-only status API');

    $fakeNow=time();
    foreach([60=>20,300=>60,900=>100] as $span=>$max){
        $token='limit'.$span;
        $offset=match($span){60=>1,300=>4,900=>7};
        for($i=0;$i<$max;$i++){
            sql('INSERT INTO aff1_attempts(account,sent_at) VALUES(?,?)',[aff1ThrottleKey($token),$fakeNow-$i*$offset]);
        }
        check(!aff1Reserve($tt,$token,$fakeNow),'AFF1 rolling '.$span.' seconds limit defers the request');
    }
    $deferred=enqueue('route',$route,['lead_id'=>'9223372036854776545','phone'=>'+27840000003'])['receipt'];
    aff1Block($partner['token'],time());
    processLead($deferred,$send);
    check(count($requests)===2&&sql('SELECT state FROM leads WHERE id=?',[$deferred])->fetchColumn()==='click_ready'
        &&(int)sql('SELECT next_at FROM aff1_wait WHERE lead=?',[$deferred])->fetchColumn()>time(),
        'AFF1 block delays delivery with the existing click and no outbound order');
}finally{
    foreach(glob($work.'/*') as $file)unlink($file);
    rmdir($work);
}
