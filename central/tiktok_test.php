<?php
declare(strict_types=1);
define('BRIDGE_TEST',true);
require __DIR__.'/action.php';

function check(bool $ok,string $label): void {
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    echo "PASS $label\n";
}
function rejects(callable $call,string $label): void {
    try{$call();}catch(InvalidArgumentException $e){check(true,$label);return;}
    check(false,$label);
}
function reply(array $data): array {
    return ['code'=>200,'error'=>'','body'=>json_encode(['code'=>0,'data'=>$data],JSON_THROW_ON_ERROR)];
}
$tmp=sys_get_temp_dir().'/bridge-tiktok-'.bin2hex(random_bytes(6));
mkdir($tmp,0700);
putenv('BRIDGE_DATA='.$tmp);
file_put_contents($tmp.'/master.key',random_bytes(32));
register_shutdown_function(static function()use($tmp){
    foreach(glob($tmp.'/*') as $file)unlink($file);
    rmdir($tmp);
});
setting('accounts_migrated','1');
setting('base_url','https://bridge.example.com');
foreach(['a','b'] as $owner){
    sql('INSERT INTO users VALUES(?,?,?,?,?,?,?)',[$owner,'buyer-'.$owner,$owner,'stub','buyer',1,'epoch']);
}
$config=['app_id'=>'1234','secret'=>'TEST_APP_SECRET','revision'=>'rev'];
setting('tiktok_config',seal($config));
$_SESSION=['uid'=>'a','epoch'=>'epoch','last'=>time(),'csrf'=>'csrf-test'];
$_GET=['state'=>'correct','auth_code'=>'provider-code','id'=>'999'];
$attempt=['state'=>'correct','owner'=>'a','revision'=>'rev','expires'=>time()+600];
$_SESSION['tiktok_attempt']=$attempt;
$a='9223372036854775808';
$b='9223372036854775809';
$c='9223372036854775810';

$exchange=static function(array $ids,string $token): callable {
    return static function($url,$body,$headers)use($ids,$token){
        check($url===TIKTOK_API.'/v2.0/oauth2/access_token/','token endpoint');
        check($headers===['Content-Type: application/json'],'JSON token request');
        check(json_decode($body,true)===['app_id'=>'1234','secret'=>'TEST_APP_SECRET','auth_code'=>'provider-code','is_long_term'=>true,'return_advertiser_ids'=>true],'token request uses the verified auth_code and requests all accounts');
        return reply(['access_token'=>$token,'advertiser_ids'=>$ids]);
    };
};

$_GET['state']='wrong';
rejects(fn()=>tiktokFinish($exchange([$a],'token-one')),'wrong state rejected before exchange');
$_GET['state']='correct';
tiktokFinish($exchange([$a,$b,$a],'token-one'));
check(tiktokGrants('a',$config)===[['ids'=>[$a,$b],'token'=>'token-one']],'imports and deduplicates string IDs in one authorization');
rejects(fn()=>tiktokFinish($exchange([$a],'token-replay')),'authorization state cannot be reused');
$_SESSION['tiktok_attempt']=$attempt;
tiktokFinish($exchange([$b,$c],'token-two'));
$grants=tiktokGrants('a',$config);
check($grants===[['ids'=>[$a],'token'=>'token-one'],['ids'=>[$b,$c],'token'=>'token-two']],'adds accounts and updates overlapping grants');
check(tiktokGrants('b',$config)===[],'a separate buyer receives no grants');
check(tiktokGrants('a',['app_id'=>'5678'])===[],'other apps cannot reuse grants');
check(!str_contains(sql('SELECT data FROM tiktok_grants WHERE owner=?',['a'])->fetchColumn(),'token-two'),'stored grants are encrypted');

$fetch=static function($url,$body,$headers)use($b){
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    check($query===['advertiser_id'=>$b,'business_type'=>'LEAD_GEN','status'=>'PUBLISHED','page'=>'2','page_size'=>'50'],'form list uses a string account ID and pagination');
    check($body===null&&$headers===['Access-Token: token-two'],'correct owner grant is used for form list');
    return reply(['list'=>[['page_id'=>'9223372036854775999','title'=>'Test form']],'page_info'=>['total_page'=>3]]);
};
check(tiktokForms($grants,$b,2,$fetch)['list'][0]['page_id']==='9223372036854775999','large form ID survives intact');
rejects(fn()=>tiktokForms(tiktokGrants('b',$config),$b,2,$fetch),'foreign ID rejected before any request');
rejects(fn()=>tiktokForms($grants,$b,2,fn()=>['code'=>200,'error'=>'','body'=>'{}']),'HTTP 200 without a success envelope is rejected');
rejects(fn()=>tiktokForms($grants,$b,2,fn()=>['code'=>200,'error'=>'transport','body'=>reply([])['body']]),'transport failure is rejected');

$_SESSION['tiktok_attempt']=$attempt;
rejects(fn()=>tiktokFinish($exchange([],'unused')),'empty grant is rejected');
check(tiktokGrants('a',$config)===$grants,'failed reauthorization preserves previous grants');
check(tiktokCallbackUrl()==='https://bridge.example.com/?tiktok=callback','callback uses configured bridge origin');

$_SESSION['tiktok_attempt']=$attempt;
$diagnostic=null;
$reportId='20261201230544567890abcdef';
try{
    tiktokFinish(fn()=>['code'=>200,'error'=>'','body'=>json_encode([
        'code'=>40002,'request_id'=>$reportId,'message'=>'Invalid auth_code: provider-code, TEST_APP_SECRET'
    ])],$diagnostic);
    check(false,'TikTok parameter error rejected');
}catch(InvalidArgumentException $e){
    check($e->getMessage()==='TikTok отклонил параметры запроса. TikTok упомянул параметр auth_code.','only the recognized parameter is reported');
}
check($diagnostic['http']===200&&$diagnostic['code']===40002&&$diagnostic['request_id']===$reportId,'safe provider diagnostics retained');
check(!str_contains(json_encode($diagnostic),'provider-code')&&!str_contains(json_encode($diagnostic),'TEST_APP_SECRET'),'no authorization credentials in diagnostic');

$formDiagnostic=[];
$formDenied=fn()=>['code'=>403,'error'=>'','body'=>json_encode([
    'code'=>40001,'request_id'=>$reportId,'message'=>'Permission denied. Access token: token-two'
])];
try{
    tiktokForms($grants,$b,1,$formDenied,$formDiagnostic);
    check(false,'TikTok form permission refusal rejected');
}catch(InvalidArgumentException $e){
    check($e->getMessage()==='TikTok отказал в доступе к операции.','forms report a permission refusal');
}
check($formDiagnostic===['http'=>403,'code'=>40001,'request_id'=>$reportId],'form refusal retains only safe request metadata');

$library='9223372036854775988';
$libraryFetch=static function($url,$body,$headers)use($library){
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    check(($query['library_id']??null)===$library&&!isset($query['advertiser_id']),'library ID passed intact without advertiser filter');
    check($headers===['Access-Token: token-two'],'library read uses selected cabinet grant');
    return reply(['list'=>[['page_id'=>'9223372036854775999','title'=>'Shared form']],'page_info'=>['total_page'=>1]]);
};
check(tiktokForms($grants,$b,1,$libraryFetch,library:$library)['list'][0]['title']==='Shared form','reads published shared form');
rejects(fn()=>tiktokForms(tiktokGrants('b',$config),$b,1,$libraryFetch,library:$library),'library request requires an owned grant');
rejects(fn()=>tiktokForms($grants,$b,1,$libraryFetch,library:'bad-id'),'invalid library ID rejected before request');

$librariesFetch=static function($url,$body,$headers)use($library){
    check($url===TIKTOK_API.'/v1.3/page/library/get/?page=2&page_size=50','library discovery uses documented list and pagination');
    check($body===null&&$headers===['Access-Token: token-two'],'library discovery uses current account grant');
    return reply(['list'=>[['library_id'=>$library,'library_name'=>'Shared library']]]);
};
check(tiktokLibraries($grants,$b,2,$librariesFetch)===[['library_id'=>$library,'library_name'=>'Shared library']],'library discovery preserves long ID');
rejects(fn()=>tiktokLibraries($grants,'333333',2,$librariesFetch),'library discovery rejects foreign cabinet before calling provider');

$namesFetch=static function($url,$body,$headers)use($b,$c){
    check($body===null&&$headers===['Access-Token: token-two'],'account labels use the current grant');
    if(str_contains($url,'/advertiser/info/')){
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        check(json_decode($query['advertiser_ids'],true)===[$b,$c],'names requested only for authorized string IDs');
        return reply(['list'=>[['advertiser_id'=>$b,'name'=>'Cabinet 2'],['advertiser_id'=>'42','name'=>'Foreign']]]);
    }
    return reply(['list'=>[['advertiser_id'=>$c,'library_name'=>'Cabinet 3'],['library_name'=>'Unmapped']]]);
};
check(tiktokAccountNames($grants[1],$namesFetch)===[$b=>'Cabinet 2',$c=>'Cabinet 3'],'only authorized advertisers get labels from TikTok');

$formId='9223372036854775999';
$formFieldsFetch=static function($url,$body,$headers)use($b,$formId){
    check($url===TIKTOK_API.'/v1.3/lead/field/get/?lead_source=INSTANT_FORM&advertiser_id='.$b.'&page_id='.$formId,'form check sends exact advertiser and form IDs');
    check($body===null&&$headers===['Access-Token: token-two'],'form check is read-only and uses the selected grant');
    return reply(['fields'=>['Phone']]);
};
check(tiktokReadFormFields($grants,$b,$formId,$formFieldsFetch),'form with returned fields is readable');
check(!tiktokReadFormFields($grants,$b,$formId,fn()=>reply(['fields'=>'[]'])),'success envelope without fields does not prove access');
rejects(fn()=>tiktokReadFormFields($grants,'333333',$formId,$formFieldsFetch),'form check rejects foreign cabinet before calling provider');

check(tiktokReadFormFields($grants,$b,$formId,function($url)use($library,$formId){
    check($url===TIKTOK_API.'/v1.3/lead/field/get/?lead_source=INSTANT_FORM&library_id='.$library.'&page_id='.$formId,'shared form request uses library scope');
    return reply(['fields'=>['SECRET_FIXTURE_FIELD']]);
},library:$library),'returns shared form availability');
$logged=sql('SELECT data FROM tiktok_requests WHERE owner=? ORDER BY id DESC LIMIT 1',['a'])->fetchColumn();
check(str_contains($logged,$library)&&!str_contains($logged,'SECRET_FIXTURE_FIELD')&&!str_contains($logged,'token-two'),'journal records source without fields or credentials');
check(tiktokScopes([12010100,'9223372036854775808'])===['12010100','9223372036854775808'],'OAuth scope IDs preserve precision');

saveEntity('sim-tracker','tracker',['name'=>'Fixture Tracker','version'=>'v2','click_url'=>'https://tracker.example.test/click','api_key'=>'fixture-key']);
saveEntity('sim-partner','partner',['name'=>'Fixture Partner','type'=>'lemonad','token'=>'fixture-token']);
foreach(['route-first','route-second'] as $routeId){
    saveEntity($routeId,'route',['name'=>$routeId,'buyer'=>'buyer-a','tracker'=>'sim-tracker','partner'=>'sim-partner',
        'campaign_key'=>'campaign','offer_id'=>'123','active'=>true,'tokens'=>defaultTokens()]);
    sql('UPDATE entities SET owner=? WHERE id=?',['a',$routeId]);
}
$first=['advertiser'=>$b,'form'=>$formId,'library'=>$library,'route'=>'route-first'];
$second=['advertiser'=>$c,'form'=>$formId,'library'=>$library,'route'=>'route-second'];
tiktokSaveBinding('a','1234',$grants,$first);
tiktokSaveBinding('a','1234',$grants,$second);
check(tiktokBindings('b','1234')===[]&&tiktokBindings('a','5678')===[],'test bindings are isolated by owner and application');
rejects(fn()=>tiktokSaveBinding('b','1234',$grants,$first),'foreign route cannot be bound');
rejects(fn()=>tiktokSaveBinding('a','1234',$grants,array_replace($first,['advertiser'=>'333333'])),'foreign cabinet cannot be bound');
$leadCount=sql('SELECT count(*) FROM leads')->fetchColumn();
$report=tiktokRoutingReport('a','1234',$grants,tiktokBindings('a','1234'));
check(array_column($report['cases'],'result')===['ready','duplicate','blocked','ready','duplicate','blocked'],'both cabinets validate, identical repeat deduplicates, missing cabinet blocks');
check($report['cases'][0]['route']==='route-first'&&$report['cases'][3]['route']==='route-second','shared form resolves by exact cabinet');
check(is_string($report['cases'][0]['input']['lead_id'])&&$report['cases'][0]['input']['form_id']===$formId,'synthetic IDs export as strings');
check(sql('SELECT count(*) FROM leads')->fetchColumn()===$leadCount,'simulation does not enqueue leads');
sql('UPDATE entities SET owner=? WHERE id=?',['b','route-second']);
$report=tiktokRoutingReport('a','1234',$grants,tiktokBindings('a','1234'));
check($report['cases'][3]['result']==='blocked'&&$report['cases'][3]['route']===null,'transferred route blocks a saved test binding');

$event=json_encode(['client_key'=>'1234','content'=>json_encode([
    'advertiser_id'=>$b,'page_id'=>$formId,'lead_id'=>'9223372036854775990','phone'=>'fixture-private'
],JSON_THROW_ON_ERROR)],JSON_THROW_ON_ERROR);
$now=time();$signature='t='.$now.',s='.hash_hmac('sha256',$now.'.'.$event,'fixture-secret');
check(tiktokDeliverySigned($event,$signature,'fixture-secret',$now),'accepts valid TikTok signature');
check(!tiktokDeliverySigned($event.' ',$signature,'fixture-secret',$now),'rejects modified webhook body');
check(!tiktokDeliverySigned($event,$signature,'fixture-secret',$now+301),'rejects stale TikTok signature');
check(tiktokDeliverySignatureStatus($event,'','fixture-secret',$now)==='missing_signature','classifies missing signature');
check(tiktokDeliverySignatureStatus($event,'other-format','fixture-secret',$now)==='invalid_signature_format','classifies wrong signature format');
check(tiktokDeliverySignatureStatus($event,$signature,'fixture-secret',$now+301)==='signature_timestamp_outside_window','classifies stale timestamp');
check(tiktokDeliverySignatureStatus($event.' ',$signature,'fixture-secret',$now)==='signature_mismatch','classifies signature mismatch');
$ingressLog=$tmp.'/ingress.log';
$previousErrorLog=ini_set('error_log',$ingressLog);
tiktokDeliveryProbeLog(['HTTP_X_TT_LOGID'=>'fixture-log-id','HTTP_X_TIKTOK_SIGNATURE'=>'fixture-private'],'bridge_api','missing_bridge_header');
ini_set('error_log',$previousErrorLog);
$record=file_get_contents($ingressLog);
check(str_contains($record,'bridge_api')&&str_contains($record,'HTTP_X_TIKTOK_SIGNATURE')&&!str_contains($record,'fixture-'),'records selected handler and header presence with no values');
tiktokDeliveryRecord('1234',$event,'20261201163727F28FFD71AF3692E6E522');
tiktokDeliveryRecord('1234',$event,'20261201163727F28FFD71AF3692E6E522');
$records=sql('SELECT owner,data FROM tiktok_delivery_probe')->fetchAll();
check(count($records)===1&&$records[0]['owner']==='a','repeat webhook does not create another diagnostic');
check(str_contains($records[0]['data'],'route-first')&&!str_contains($records[0]['data'],'fixture-private'),'records only routing metadata');
tiktokDeliveryRecord('1234',json_encode(['page_id'=>$formId,'library_id'=>$library],JSON_THROW_ON_ERROR),'');
check((int)sql("SELECT count(*) FROM tiktok_delivery_probe WHERE owner=''")->fetchColumn()===1,'event without cabinet is admin-only and stays unassigned');
check(sql('SELECT count(*) FROM leads')->fetchColumn()===$leadCount,'delivery diagnostic never enqueues leads');

setting('tiktok_delivery_probe','1234');
$mockCalls=[];
$mockHttp=static function($url,$body,$headers)use(&$mockCalls,$formId,$b){
    $mockCalls[]=$url;
    if(str_contains($url,'/lead/field/get/'))return reply(['meta_data'=>['page_id'=>$formId,'page_name'=>'Lead Bridge Test']]);
    $request=json_decode($body,true,512,JSON_THROW_ON_ERROR);
    if(str_ends_with($url,'/subscription/subscribe/')){
        check($request['callback_url']==='https://bridge.example.com/action.php','subscription uses HTTPS callback without query parameters');
        check($request['subscribe_entity']==='LEAD'&&$request['subscription_detail']['page_id']===$formId
            &&$request['subscription_detail']['advertiser_id']===$b,'subscription is limited to the exact test form');
        return reply(['subscription_id'=>'9223372036854775991']);
    }
    check(str_ends_with($url,'/page/lead/mock/create/')&&$request['page_id']===$formId,'test lead is scoped to the isolated form');
    return reply(['meta_data'=>['lead_id'=>'9223372036854775992']]);
};
tiktokDeliveryRunTest('a',$config,$grants,$b,$formId,$mockHttp);
check(count($mockCalls)===3,'verifies form then creates one subscription and one test lead');
rejects(fn()=>tiktokDeliveryRunTest('a',$config,$grants,$b,$formId,$mockHttp),'duplicate test does not repeat outgoing requests');
check(count($mockCalls)===3,'test mutation replay blocked before external calls');
check(sql('SELECT state FROM tiktok_delivery_tests')->fetchColumn()==='lead_created','stores confirmed test lead state');

$sqlKey=['1234',$b,$formId];
sql("UPDATE tiktok_delivery_tests SET state='subscription_pending',subscription='',lead='' WHERE app=? AND advertiser=? AND form=?",$sqlKey);
$refusal=static function($url,$body,$headers)use($formId){
    if(str_contains($url,'/lead/field/get/'))return reply(['meta_data'=>['page_id'=>$formId,'page_name'=>'Lead Bridge Test']]);
    return ['code'=>200,'error'=>'','body'=>json_encode(['code'=>40002,'message'=>'bad callback_url hidden-info'])];
};
check(!tiktokDeliveryRejectedFirstAttempt('a',$sqlKey),'without explicit provider refusal a stale pending subscription cannot retry');
tiktokJournal(TIKTOK_API.'/v1.3/subscription/subscribe/',['app_id'=>'1234','subscription_detail'=>['advertiser_id'=>$b,'page_id'=>$formId]],[],['code'=>200],['code'=>40002],'TikTok отклонил параметры запроса.',hrtime(true));
check(tiktokDeliveryRejectedFirstAttempt('a',$sqlKey),'legacy 40002 identifies the one eligible test attempt');
rejects(fn()=>tiktokDeliveryRunTest('a',$config,$grants,$b,$formId,$refusal),'adjusted subscription refusal is visible');
check(sql('SELECT state FROM tiktok_delivery_tests')->fetchColumn()==='subscription_clean_url','adjusted attempt is persisted');
rejects(fn()=>tiktokDeliveryRunTest('a',$config,$grants,$b,$formId,$mockHttp),'adjusted request cannot run a second time');
$failureLog=sql('SELECT data FROM tiktok_requests WHERE owner=? ORDER BY id DESC LIMIT 1',['a'])->fetchColumn();
check(str_contains($failureLog,'callback_url')&&!str_contains($failureLog,'hidden-info'),'specific failed field is logged without provider text');

sql("UPDATE tiktok_delivery_tests SET state='lead_pending',subscription='9223372036854775991' WHERE app=? AND advertiser=? AND form=?",$sqlKey);
$testGrant=[['ids'=>[$b],'token'=>'fixture-test-token','scope'=>['12020100']]];
rejects(fn()=>tiktokDeliveryRunTest('a',$config,$testGrant,$b,$formId,$mockHttp),'unknown lead outcome cannot be retried');
tiktokJournal(TIKTOK_API.'/v1.3/page/lead/mock/create/',['advertiser_id'=>$b,'page_id'=>$formId],[],['code'=>200],['code'=>40001],'TikTok отказал в доступе к операции.',hrtime(true));
rejects(fn()=>tiktokDeliveryRunTest('a',$config,[['ids'=>[$b],'token'=>'fixture-old-token']],$b,$formId,$mockHttp),'current cabinet grant must contain Test Leads');
$mockCalls=[];
tiktokDeliveryRunTest('a',$config,$testGrant,$b,$formId,$mockHttp);
check(count($mockCalls)===2&&str_ends_with($mockCalls[1],'/page/lead/mock/create/'),'resumes lead creation without subscribing again');
check(sql('SELECT subscription FROM tiktok_delivery_tests')->fetchColumn()==='9223372036854775991','keeps original subscription');
rejects(fn()=>tiktokDeliveryRunTest('a',$config,$testGrant,$b,$formId,$mockHttp),'confirmed resumed lead cannot be created again');

$notificationServer=['REQUEST_METHOD'=>'POST','REQUEST_URI'=>'/action.php','CONTENT_TYPE'=>'application/json',
    'HTTP_X_TT_LOGID'=>'20261201163727F28FFD71AF3692E6E522'];
check(tiktokDeliveryNotificationRequest($notificationServer),'TikTok notification uses the diagnostic endpoint');
check(!tiktokDeliveryNotificationRequest($notificationServer+['HTTP_X_BRIDGE_SECRET'=>'fixture-secret']),'Sheets API remains on its original handler');
$notification=['data'=>['lead_id'=>'9223372036854775992','page_id'=>$formId,'phone'=>'fixture-private']];
check(!tiktokDeliveryMatchNotification('1234',['lead_id'=>'99'],$notificationServer['HTTP_X_TT_LOGID']),'unknown lead cannot be recorded without signature');
check(!tiktokDeliveryMatchNotification('1234',['lead_id'=>'9223372036854775992','advertiser_id'=>'1'],$notificationServer['HTTP_X_TT_LOGID']),'wrong cabinet cannot match a test lead');
check(tiktokDeliveryMatchNotification('1234',$notification,$notificationServer['HTTP_X_TT_LOGID']),'matches exact lead confirmed through the TikTok API');
check(tiktokDeliveryMatchNotification('1234',$notification,$notificationServer['HTTP_X_TT_LOGID']),'acknowledges identical notification retry');
$nested=['notification'=>json_encode(['details'=>[['leadId'=>'9223372036854775992']]],JSON_THROW_ON_ERROR)];
check(tiktokDeliveryMatchNotification('1234',$nested,$notificationServer['HTTP_X_TT_LOGID']),'matches exact API lead ID in a nested notification');
check(tiktokDeliveryTestLeadFields($nested,'9223372036854775992')===['leadId'],'logs the structural key of the confirmed test ID');
check(!tiktokDeliveryMatchNotification('1234',['notification'=>['leadId'=>'prefix-9223372036854775992']],$notificationServer['HTTP_X_TT_LOGID']),'substring cannot match a confirmed lead');
check(tiktokDeliveryContext([['lead_id'=>7712345678901234567]])===['lead_id'=>'7712345678901234567'],'exact integer event IDs become decimal strings');
$receipts=sql("SELECT owner,data FROM tiktok_delivery_probe WHERE json_extract(data,'$.result')=?",['Уведомление совпало с тестовым лидом, подтверждённым TikTok API'])->fetchAll();
check(count($receipts)===1&&$receipts[0]['owner']==='a'&&!str_contains($receipts[0]['data'],'fixture-private'),'records one test receipt for its owner with no form answers');
check(sql('SELECT count(*) FROM leads')->fetchColumn()===$leadCount,'unsigned diagnostics never enqueue leads');

// Handoff from a TikTok readback to the delivery worker, entirely inside the fixture database.
$claim=json_decode($receipts[0]['data'],true,32,JSON_THROW_ON_ERROR);
$readback=tiktokCall(TIKTOK_API.'/v1.3/page/lead/mock/get/?'.http_build_query([
    'advertiser_id'=>$claim['advertiser_id'],'page_id'=>$claim['page_id'],'lead_source'=>'INSTANT_FORM'
]),null,['Access-Token: '.tiktokGrantToken($grants,$claim['advertiser_id'])],
    static function($url,$body,$headers)use($claim){
        check($body===null&&$headers===['Access-Token: token-two'],'mock readback uses current cabinet grant');
        return reply([
            'meta_data'=>[
                'lead_id'=>$claim['lead_id'],'page_id'=>$claim['page_id'],
                'campaign_id'=>'12345678901234567890','ad_id'=>'31','adgroup_id'=>'34'
            ],
            'lead_data'=>json_encode(['name'=>'Fixture','phone_number'=>'+12025550123'],JSON_THROW_ON_ERROR)
        ]);
    }
);
$meta=$readback['meta_data'];
check($meta['lead_id']===$claim['lead_id']&&$meta['page_id']===$claim['page_id'],'readback matches the recorded lead and form');
$answers=json_decode($readback['lead_data'],true,32,JSON_THROW_ON_ERROR);
$input=['lead_id'=>$meta['lead_id'],'form_id'=>$meta['page_id'],'advertiser_id'=>$claim['advertiser_id'],
    'phone'=>$answers['phone_number'],'name'=>$answers['name'],'campaign_id'=>$meta['campaign_id'],
    'ad_id'=>$meta['ad_id'],'adgroup_id'=>$meta['adgroup_id']];
$resolved=tiktokResolveBinding(tiktokBindings($receipts[0]['owner'],'1234'),$input['advertiser_id'],$input['form_id']);
$routeId=$resolved['route'];
check($routeId==='route-first'&&ownerOf($routeId)===$receipts[0]['owner'],'exact cabinet and form resolve the owner’s route');
$route=entity($routeId,'route');
rejects(fn()=>enqueue($routeId,$route,array_replace($input,['phone'=>'1234'])),'invalid TikTok test phone cannot enter dispatch');

$blocked=enqueue($routeId,$route,array_replace($input,['lead_id'=>'9223372036854775993']));
$blockedCalls=[];
processLead($blocked['receipt'],static function($url,$body,$headers)use(&$blockedCalls){
    $blockedCalls[]=parse_url($url,PHP_URL_HOST);
    return ['code'=>200,'error'=>'','body'=>'{"uclick":"not-a-click-id"}'];
});
check($blockedCalls===['tracker.example.test']&&sql('SELECT state FROM leads WHERE id=?',[$blocked['receipt']])->fetchColumn()==='binom_review',
    'worker blocks partner dispatch when Binom provides only uclick');

$queued=enqueue($routeId,$route,$input);
$dispatchSteps=[];
$dispatch=static function($url,$body,$headers)use(&$dispatchSteps,$queued,$input){
    if(parse_url($url,PHP_URL_HOST)==='tracker.example.test'){
        $dispatchSteps[]='tracker';
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        check($query['lead_id']===$input['lead_id']&&$query['campaign_id']===$input['campaign_id'],'Binom receives unchanged string IDs from TikTok');
        return ['code'=>200,'error'=>'','body'=>'{"click_info":{"id":"fixture-tiktok-click"}}'];
    }
    check(str_contains($url,'sendmelead'),'only the partner endpoint follows Binom');
    $dispatchSteps[]='partner';
    $request=json_decode($body,true,32,JSON_THROW_ON_ERROR);
    $savedClick=sql('SELECT click_id FROM leads WHERE id=?',[$queued['receipt']])->fetchColumn();
    check($savedClick==='fixture-tiktok-click'&&$request['clickid']===$savedClick,'partner sends the persisted Binom click ID');
    return ['code'=>200,'error'=>'','body'=>'{"result":"ok","localClickId":"fixture-partner-lead"}'];
};
processLead($queued['receipt'],$dispatch);
$loadLead=static fn()=>result(sql('SELECT * FROM leads WHERE id=?',[$queued['receipt']])->fetch());
check($loadLead()['stage']==='sent'&&$loadLead()['partner_status']==='','partner accepted the lead before any CRM status');
$repeat=enqueue($routeId,$route,$input);
processLead($repeat['receipt'],$dispatch);
check($repeat['receipt']===$queued['receipt']&&$dispatchSteps===['tracker','partner'],'repeat TikTok Lead ID reuses the receipt without dispatching again');
$callback=['partner'=>'sim-partner','key'=>partnerPostbackKey('sim-partner'),'clickid'=>'fixture-tiktok-click',
    'status'=>'approve','leadid'=>'fixture-partner-lead'];
saveEntity('other-partner','partner',['name'=>'Other fixture partner']);
check(receivePostback(array_replace($callback,['partner'=>'other-partner','key'=>partnerPostbackKey('other-partner')]))['status']==='ignored',
    'another partner account cannot update the TikTok lead');
check(receivePostback($callback)['applied']&&$loadLead()['partner_status']==='approved'&&$loadLead()['stage']==='sent',
    'partner postback matches the original account and updates CRM status independently of delivery');

$previewCalls=0;
$previewHttp=static function($url,$body,$headers)use(&$previewCalls,$claim){
    $previewCalls++;
    check($url===TIKTOK_API.'/v1.3/page/lead/mock/get/?advertiser_id='.$claim['advertiser_id']
        .'&page_id='.$claim['page_id'].'&lead_source=INSTANT_FORM','preview fetches only the confirmed test form');
    check($body===null&&$headers===['Access-Token: token-two'],'preview uses read-only API and the owner’s current token');
    return reply(['meta_data'=>['lead_id'=>$claim['lead_id'],'page_id'=>$claim['page_id']],
        'lead_data'=>'{"name":"fixture-private-name","phone_number":"1234"}']);
};
$beforePreview=sql('SELECT count(*) FROM leads')->fetchColumn();
tiktokPreviewTick($previewHttp);
tiktokPreviewTick($previewHttp);
check($previewCalls===1,'confirmed webhook triggers one automatic preview');
$savedPreview=sql('SELECT report FROM tiktok_test_previews')->fetchColumn();
$preview=json_decode($savedPreview,true,16,JSON_THROW_ON_ERROR);
check($preview['read']==='confirmed'&&$preview['phone']==='invalid'&&$preview['routing']==='fixture_ready',
    'preview separates rejected mock phone from the route check');
check(!str_contains($savedPreview,'fixture-private-name')&&!str_contains($savedPreview,'1234'),'preview omits the answers');
rejects(fn()=>tiktokPreviewMutation('b',$config,$b,$formId,$claim['lead_id'],'',$previewHttp),'buyer cannot inspect another owner’s test');
rejects(fn()=>tiktokPreviewMutation('a',$config,$b,$formId,$claim['lead_id'],'route-second',$previewHttp),'buyer cannot select another owner’s route');
$boundBefore=tiktokBindings('a','1234');
tiktokPreviewMutation('a',$config,$b,$formId,$claim['lead_id'],'route-first',$previewHttp);
check($previewCalls===2&&tiktokBindings('a','1234')===$boundBefore,'manual preview checks the selected route without changing bindings');
check(sql('SELECT count(*) FROM leads')->fetchColumn()===$beforePreview,'both preview paths leave the dispatch queue alone');

$sourceForm='9223372036854775960';
$sourceInput=['advertiser'=>$b,'form'=>$sourceForm,'library'=>'','route'=>'route-first','name_field'=>'name','phone_field'=>'mobile'];
$sourceFields=static function($url,$body,$headers)use($sourceForm){
    check(str_contains($url,'/lead/field/get/')&&$body===null&&$headers===['Access-Token: token-two'],'source preparation checks the exact authorized form');
    return reply(['meta_data'=>['page_id'=>$sourceForm,'page_name'=>'Fixture production form'],'fields'=>['name','mobile']]);
};
rejects(fn()=>tiktokIntakeSave($config,'b',$grants,$sourceInput,$sourceFields),'buyer cannot prepare a source for another owner’s route');
rejects(fn()=>tiktokIntakeSave($config,'a',$grants,array_replace($sourceInput,['form'=>$formId]),$sourceFields),'isolated diagnostic form cannot become a working source');
tiktokIntakeSave($config,'a',$grants,$sourceInput,$sourceFields);
$sourceId=(int)sql('SELECT id FROM tiktok_sources')->fetchColumn();
$workingLead='9223372036854775961';
$workingHint=['leadPayload'=>json_encode(['advertiserId'=>$b,'pageId'=>$sourceForm,'id'=>$workingLead],JSON_THROW_ON_ERROR),'phone_number'=>'untrusted'];
check(tiktokIntakeHint('1234',$workingHint)===null,'prepared source cannot accept notifications');
$subscriptionId='9223372036854775962';
$subscribeCalls=0;
$subscribe=static function($url,$body,$headers)use($b,$sourceForm,$subscriptionId,&$subscribeCalls){
    $subscribeCalls++;
    $data=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    check(str_ends_with($url,'/subscription/subscribe/')&&$data['subscription_detail']['advertiser_id']===$b
        &&$data['subscription_detail']['page_id']===$sourceForm,'activation subscribes just the selected advertiser and form');
    return reply(['subscription_id'=>$subscriptionId]);
};
rejects(fn()=>tiktokIntakeEnable($config,'b',$sourceId,$subscribe),'another buyer cannot activate this source');
tiktokIntakeEnable($config,'a',$sourceId,$subscribe);
check($subscribeCalls===1&&tiktokIntakeSource($config,'a',$sourceId)['state']==='active','a confirmed subscription enables intake');
check(tiktokIntakeHint('1234',$workingHint+['id'=>'42'])===null,'multiple generic IDs are ambiguous');
check(tiktokIntakeHint('1234',$workingHint,'20261201163727F28FFD71AF3692E6E522',$outcome)===true&&$outcome==='received'
    &&tiktokIntakeHint('1234',$workingHint,'',$outcome)===true&&$outcome==='duplicate_webhook'
    &&(int)sql('SELECT COUNT(*) FROM tiktok_inbox')->fetchColumn()===1,'webhook deduplicates hints before API reads');
$readCalls=0;
$workingRead=static function($url,$body,$headers)use($b,$sourceForm,$workingLead,&$readCalls){
    $readCalls++;
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    check(str_contains($url,'/v1.3/lead/get/')&&$query['advertiser_id']===$b&&$query['page_id']===$sourceForm
        &&$query['lead_id']===$workingLead&&$body===null&&$headers===['Access-Token: token-two'],'intake reads exact lead using the buyer grant');
    return reply(['meta_data'=>['page_id'=>$sourceForm,'lead_id'=>$workingLead,'ad_id'=>'31','create_time'=>gmdate('Y-m-d H:i:s')],
        'lead_data'=>'{"name":"Fixture","mobile":"001 (202) 555-0123"}']);
};
tiktokIntakeTick($workingRead);
tiktokIntakeTick($workingRead);
$workingRow=sql('SELECT payload,state FROM leads WHERE external_id=?',[$workingLead])->fetch();
check($readCalls===1&&$workingRow['state']==='queued'&&unseal($workingRow['payload'])['phone']==='+12025550123',
    'intake enqueues only authenticated form answers');
$trace=sql('SELECT phase,data FROM tiktok_delivery_trace WHERE lead=? ORDER BY id',[$workingLead])->fetchAll();
check(array_column($trace,'phase')===['api','worker'],'lead read and dispatch are traced');
$apiTrace=json_decode($trace[0]['data'],true,16,JSON_THROW_ON_ERROR);
check($apiTrace['http']===200&&$apiTrace['provider_code']===0
    &&$apiTrace['webhook_request_id']==='20261201163727F28FFD71AF3692E6E522'
    &&!str_contains($trace[0]['data'],'555-0123')&&!str_contains($trace[0]['data'],'token-two'),
    'API trace links the webhook and records response status without contacts or token');
check(tiktokIntakeHint('1234',['advertiser_id'=>$b,'page_id'=>$sourceForm,'lead_id'=>$claim['lead_id']])===true,'existing Sheets-compatible ID can be received');
tiktokIntakeTick($workingRead);
check($readCalls===1&&sql('SELECT state FROM tiktok_inbox WHERE lead=?',[$claim['lead_id']])->fetchColumn()==='duplicate','existing owner lead is deduplicated across sources');
$recoveryNow=time();
$recoveryLead='9223372036854775991';
$recoveryTask='9223372036854775992';
$oldLead='9223372036854775993';
$testExportLead='9223372036854775994';
$foreignFormLead='9223372036854775995';
$wrongResponseLead='9223372036854775996';
setting('tiktok_recovery_since',(string)($recoveryNow-120));
$at=gmdate('Y-m-d H:i:s',$recoveryNow).'(UTC+00:00)';
$earlier=gmdate('Y-m-d H:i:s',$recoveryNow-121).'(UTC+00:00)';
$csv="\xEF\xBB\xBFlead_id,form_id,ad_id,created_time,Source,Phone number\n";
$csv.="$recoveryLead,$sourceForm,31,$at,Paid,+12025550129\n";
$csv.="$recoveryLead,$sourceForm,31,$at,Paid,+12025550129\n";
$csv.="$workingLead,$sourceForm,31,$at,Paid,+12025550129\n";
$csv.="$oldLead,$sourceForm,31,$earlier,Paid,+12025550129\n";
$csv.="$testExportLead,$sourceForm,31,$at,Test,+12025550129\n";
$csv.="$foreignFormLead,$formId,31,$at,Paid,+12025550129\n";
$csv.="$wrongResponseLead,$sourceForm,31,$at,Paid,+12025550129\n";
$exportCalls=[];
$export=static function($url,$body,$headers)use($b,$sourceForm,$recoveryTask,$csv,&$exportCalls){
    if(str_contains($url,'/download/')){
        parse_str(parse_url($url,PHP_URL_QUERY),$args);
        $exportCalls[]='download';
        check($body===null&&$headers===['Access-Token: token-two'],'recovery downloads with the cabinet grant');
        $result=['code'=>200,'error'=>'','body'=>$csv,'request_id'=>'20261201163727F28FFD71AF3692E6E522'];
    }else{
        $args=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        $exportCalls[]=isset($args['task_id'])?'status':'create';
        $result=reply(['task_id'=>$recoveryTask,'status'=>isset($args['task_id'])?'SUCCEED':'RUNNING','file_type'=>'csv']);
    }
    check($args['advertiser_id']===$b&&$args['page_id']===$sourceForm
        &&(!isset($args['task_id'])||$args['task_id']===$recoveryTask),'recovery stays within the exact cabinet and form');
    return $result;
};
tiktokRecoveryTick($export,$recoveryNow);
tiktokRecoveryTick($export,$recoveryNow+1);
tiktokRecoveryTick($export,$recoveryNow+15);
tiktokRecoveryTick($export,$recoveryNow+15);
check($exportCalls===['create','status','download'],'recovery respects the asynchronous export sequence');
check(sql("SELECT lead FROM tiktok_inbox WHERE state='pending' ORDER BY lead")->fetchAll(PDO::FETCH_COLUMN)===[$recoveryLead,$wrongResponseLead],
    'only new matching paid leads discovered in the export enter the intake inbox');
check(!tiktokIntakeExistingLead('a',$recoveryLead),'export does not enqueue its own contacts');
sql("UPDATE tiktok_inbox SET next_at=? WHERE state='pending' AND source=?",[time(),$sourceId]);
tiktokIntakeTick(static function($url,$body,$headers)use($sourceForm,$recoveryLead){
    parse_str(parse_url($url,PHP_URL_QUERY),$args);
    check($args['lead_id']===$recoveryLead,'recovery uses the exported lead ID for the normal API read');
    return reply(['meta_data'=>['page_id'=>$sourceForm,'lead_id'=>$recoveryLead,'ad_id'=>'31','create_time'=>gmdate('Y-m-d H:i:s')],
        'lead_data'=>['mobile'=>'+12025550130']]);
});
tiktokIntakeTick(fn()=>reply(['meta_data'=>['page_id'=>$sourceForm,'lead_id'=>$recoveryLead,'ad_id'=>'31','create_time'=>gmdate('Y-m-d H:i:s')],
    'lead_data'=>['mobile'=>'+12025550130']]));
check(tiktokIntakeExistingLead('a',$recoveryLead)&&!tiktokIntakeExistingLead('a',$wrongResponseLead)
    &&sql('SELECT state FROM tiktok_inbox WHERE lead=?',[$wrongResponseLead])->fetchColumn()==='review',
    'recovered lead must pass the usual provider validation before dispatch');
check(sql('SELECT message FROM tiktok_inbox WHERE lead=?',[$wrongResponseLead])->fetchColumn()===TIKTOK_INTAKE_ID_MISMATCH,
    'successful API response with a different Lead ID is classified separately');
$source=tiktokIntakeSource($config,'a',$sourceId);
$exportRows=iterator_to_array(tiktokRecoveryRows($csv,$sourceForm,$recoveryNow-120,$recoveryNow));
$exactRow=array_values(array_filter($exportRows,static fn($r)=>$r['lead_id']===$wrongResponseLead))[0];
tiktokRecoveryAdd($source,$config,[$wrongResponseLead=>$exactRow],$recoveryNow+16);
check(!tiktokIntakeExistingLead('a',$wrongResponseLead),'an export cannot guess custom field mappings');
sql("UPDATE tiktok_sources SET phone_field='phone_number' WHERE id=?",[$sourceId]);
tiktokRecoveryAdd($source,$config,[$wrongResponseLead=>['advertiser_id'=>'42']+$exactRow],$recoveryNow+16);
check(!tiktokIntakeExistingLead('a',$wrongResponseLead),'export with a conflicting advertiser remains in review');
sql("UPDATE tiktok_inbox SET message='TikTok не подтвердил нужную форму, кабинет или лид.' WHERE source=? AND lead=?",
    [$sourceId,$wrongResponseLead]);
tiktokRecoveryAdd($source,$config,[$wrongResponseLead=>$exactRow],$recoveryNow+16);
check(!tiktokIntakeExistingLead('a',$wrongResponseLead),'older generic reviews are not reprocessed');
sql('UPDATE tiktok_inbox SET message=? WHERE source=? AND lead=?',[TIKTOK_INTAKE_ID_MISMATCH,$sourceId,$wrongResponseLead]);
tiktokRecoveryAdd($source,$config,[$wrongResponseLead=>['name'=>'Export fixture']+$exactRow],$recoveryNow+16);
tiktokRecoveryAdd($source,$config,[$wrongResponseLead=>['name'=>'Export fixture']+$exactRow],$recoveryNow+17);
$exact=sql('SELECT payload,state FROM leads WHERE external_id=?',[$wrongResponseLead])->fetchAll();
check(count($exact)===1&&$exact[0]['state']==='queued'
    &&unseal($exact[0]['payload'])['phone']==='+12025550129','a matching export queues exactly once using its own answers');
$sameCycle='9223372036854775997';
tiktokRecoveryAdd($source,$config,[$sameCycle=>['lead_id'=>$sameCycle,'name'=>'Export fixture']+$exactRow],time());
$candidate=sql('SELECT data FROM tiktok_recovery_candidate WHERE source=? AND lead=?',[$sourceId,$sameCycle])->fetchColumn();
check(is_string($candidate)&&!str_contains($candidate,'5550129'),'exact export payload is encrypted while the API read is pending');
tiktokIntakeTick(fn()=>reply(['meta_data'=>['page_id'=>$sourceForm,'lead_id'=>$recoveryLead,'ad_id'=>'31','create_time'=>time()],
    'lead_data'=>['name'=>'Other lead','phone_number'=>'+12025550130']]));
$payload=unseal(sql('SELECT payload FROM leads WHERE external_id=?',[$sameCycle])->fetchColumn());
check($payload['lead_id']===$sameCycle&&$payload['phone']==='+12025550129'
    &&!sql('SELECT data FROM tiktok_recovery_candidate WHERE source=? AND lead=?',[$sourceId,$sameCycle])->fetchColumn(),
    'mismatched read uses only exact answers from the same export cycle and deletes temporary data');
sql("UPDATE tiktok_sources SET phone_field='mobile' WHERE id=?",[$sourceId]);
$recoveryTrace=implode(' ',sql("SELECT data FROM tiktok_delivery_trace WHERE phase='recovery' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
check(str_contains($recoveryTrace,'recovery_discovered')&&str_contains($recoveryTrace,'20261201163727F28FFD71AF3692E6E522')
    &&!str_contains($recoveryTrace,'5550129')&&!str_contains($recoveryTrace,'token-two'),'recovery traces omit contacts and credentials');
$zipFixture=base64_decode('UEsDBBQAAAAIAGVskF2ssoU2HgAAACMAAAALAAAAZml4dHVyZS5jc3bLSU1Mic9M0UnLL8oF0RBeclFqYklqSnxJZm4qFwBQSwECFAMUAAAACABlbJBdrLKFNh4AAAAjAAAACwAAAAAAAAAAAAAAgAEAAAAAZml4dHVyZS5jc3ZQSwUGAAAAAAEAAQA5AAAARwAAAAAA',true);
check(tiktokRecoveryCsvFiles($zipFixture,'zip')===["lead_id,form_id,ad_id,created_time\n"],'ZIP exports are read in memory');
rejects(fn()=>tiktokRecoveryCsvFiles('invalid','zip'),'malformed ZIP cannot enqueue leads');
check(iterator_to_array(tiktokRecoveryRows("\xEF\xBB\xBF",$sourceForm,$recoveryNow-120,$recoveryNow))===[],
    'TikTok export containing only a UTF-8 BOM counts as empty');
rejects(fn()=>iterator_to_array(tiktokRecoveryRows('unexpected',$sourceForm,$recoveryNow-120,$recoveryNow)),
    'unexpected download content still fails validation');
sql("UPDATE tiktok_sources SET state='paused' WHERE id=?",[$sourceId]);
tiktokRecoveryTick(static function(){throw new LogicException('Paused source must not start a recovery task');},$recoveryNow+2000);
check($exportCalls===['create','status','download'],'paused source does not export');
$otherForm='9223372036854775989';
sql("INSERT INTO tiktok_sources(app,owner,advertiser,form,library,route,name_field,phone_field,state,subscription)
    VALUES(?,'a',?,?,'','route-first','name','phone_number','active','2')",[$config['app_id'],$b,$otherForm]);
$otherSource=(int)db()->lastInsertId();
$claimNow=$recoveryNow+2000;$clock=$claimNow*1000;$since=$recoveryNow-120;
$first=tiktokRecoveryClaim($config,$since,$claimNow,$clock);
sql("UPDATE tiktok_sources SET state='active' WHERE id=?",[$sourceId]);
check($first['id']===$otherSource&&tiktokRecoveryClaim($config,$since,$claimNow,$clock+499)===false,
    'parallel workers share the application request budget');
$second=tiktokRecoveryClaim($config,$since,$claimNow,$clock+500);
check($second['id']===$sourceId&&tiktokRecoveryClaim($config,$since,$claimNow,$clock+1000)===false,
    'parallel workers reserve different sources and avoid a duplicate create');
check(tiktokRecoveryRetryDelay(['http'=>429,'code'=>40133])===60&&tiktokRecoveryRetryDelay(['http'=>200,'code'=>40100])===300
    &&tiktokRecoveryRetryDelay(['http'=>0])===15,'advertiser throttling and shared throttling use different backoff');
$retries=[];
$retrySource=['task'=>$recoveryTask,'export_started'=>$claimNow-10,'format'=>'csv']+$first;
check(tiktokRecoveryRetry($config,$retrySource,'download',['http'=>0],$claimNow,
    static function(...$args)use(&$retries){$retries=$args;})&&$retries===[$claimNow+15,$recoveryTask,'csv',$claimNow-10],
    'transient download failure retries the same export without starting another');
sql('DELETE FROM tiktok_recovery WHERE source=?',[$otherSource]);
sql('DELETE FROM tiktok_sources WHERE id=?',[$otherSource]);
sql("UPDATE tiktok_sources SET state='paused' WHERE id=?",[$sourceId]);
$mismatchLead='9223372036854775963';
check(tiktokIntakeHint('1234',['advertiser_id'=>$b,'page_id'=>$sourceForm,'lead_id'=>$mismatchLead])===true,'paused source keeps incoming hints');
tiktokIntakeTick($workingRead);
check($readCalls===1,'paused source does not read or enqueue');
tiktokIntakeEnable($config,'a',$sourceId,$subscribe);
check($subscribeCalls===1,'resume reuses the saved subscription');
tiktokIntakeTick(fn()=>reply(['meta_data'=>['page_id'=>$formId,'lead_id'=>$mismatchLead],'lead_data'=>['mobile'=>'+12025550123']]));
check(!sql('SELECT 1 FROM leads WHERE external_id=?',[$mismatchLead])->fetchColumn()
    &&sql('SELECT state FROM tiktok_inbox WHERE lead=?',[$mismatchLead])->fetchColumn()==='review','unconfirmed form goes to review');
$source=tiktokIntakeSource($config,'a',$sourceId);
rejects(fn()=>tiktokIntakePayload($source,$workingLead,[
    'meta_data'=>['page_id'=>$sourceForm,'lead_id'=>$workingLead,'ad_id'=>'0','create_time'=>gmdate('Y-m-d H:i:s')],
    'lead_data'=>['mobile'=>'+12025550123']
]),'mock payload cannot create a lead on a working source');
rejects(fn()=>tiktokIntakePayload($source,$workingLead,[
    'meta_data'=>['page_id'=>$sourceForm,'lead_id'=>$workingLead,'ad_id'=>'31','create_time'=>gmdate('Y-m-d H:i:s',time()-3600)],
    'lead_data'=>['mobile'=>'+12025550123']
]),'intake rejects leads created before source activation');
$shared=array_replace($source,['library'=>$library]);
$sharedHttp=static function($url,$body,$headers)use($shared,$workingLead){
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    if(str_contains($url,'/lead/get/')){
        if(isset($query['advertiser_id'])){
            check($query['advertiser_id']===$shared['advertiser'],'shared intake tries advertiser-scoped read before using library');
            return ['code'=>200,'error'=>'','body'=>'{"code":40001,"message":"denied"}'];
        }
        check($query['library_id']===$shared['library']&&!isset($query['advertiser_id']),'shared form leads are read in their library scope');
        return reply(['meta_data'=>['page_id'=>$shared['form'],'lead_id'=>$workingLead,'ad_id'=>'31','create_time'=>gmdate('Y-m-d H:i:s')],
            'lead_data'=>['mobile'=>'+12025550123']]);
    }
    check(str_contains($url,'/ad/get/')&&$query['advertiser_id']===$shared['advertiser'],'shared form verifies destination cabinet with scoped ad read');
    return reply(['list'=>[['ad_id'=>'31']]]);
};
$sharedDiag=[];
check(tiktokIntakeRead($shared,$workingLead,'token-two',$sharedHttp,$sharedDiag)['advertiser_id']===$b,'shared lead resolves only after its ad is verified');

// The same Business Center form can feed two independent cabinet routes.
$sharedForm='9223372036854775964';
$sharedRoute=entity('route-first','route');
saveEntity('shared-second','route',array_replace($sharedRoute,['name'=>'Shared second route']));
sql("UPDATE entities SET owner='a' WHERE id='shared-second'");
$sharedCases=[
    $b=>['library'=>'9223372036854775971','route'=>'route-first','lead'=>'9223372036854775965'],
    $c=>['library'=>'9223372036854775972','route'=>'shared-second','lead'=>'9223372036854775966']
];
$readSharedForm=static fn()=>reply(['meta_data'=>['page_id'=>$sharedForm,'page_name'=>'Shared fixture'],'fields'=>['name','mobile']]);
foreach($sharedCases as $cabinet=>$case){
    tiktokIntakeSave($config,'a',$grants,[
        'advertiser'=>$cabinet,'form'=>$sharedForm,'library'=>$case['library'],'route'=>$case['route'],
        'name_field'=>'name','phone_field'=>'mobile'
    ],$readSharedForm);
    $id=(int)sql('SELECT id FROM tiktok_sources WHERE app=? AND advertiser=? AND form=?',['1234',$cabinet,$sharedForm])->fetchColumn();
    tiktokIntakeEnable($config,'a',$id,static function($url,$body)use($sharedForm,$case){
        $detail=json_decode($body,true,16,JSON_THROW_ON_ERROR)['subscription_detail'];
        check($detail['page_id']===$sharedForm&&$detail['library_id']===$case['library']&&!isset($detail['advertiser_id']),
            'each shared-form subscription uses its own library and the same form ID');
        return reply(['subscription_id'=>$case['library']]);
    });
    check(tiktokIntakeHint('1234',['notification'=>['page_id'=>$sharedForm,'advertiser_id'=>$cabinet,
        'library_id'=>$case['library'],'id'=>$case['lead']]])===true,'shared-form notification matches its own source');
}
$bcForms=tiktokBcForms('a','1234',[$b=>'Cabinet A',$c=>'Cabinet B']);
$byForm=array_column($bcForms,null,'id');
check($byForm[$sharedForm]['accounts']===2&&count($byForm[$sharedForm]['routes'])===2,
    'shared form appears once across authorized cabinets with both routes');
$onlyOne=array_column(tiktokBcForms('a','1234',[$b=>'Cabinet A']),null,'id');
check($onlyOne[$sharedForm]['accounts']===1&&tiktokBcForms('b','1234',[$b=>'Cabinet A'])===[]
    &&tiktokBcForms('a','old-app',[$b=>'Cabinet A'])===[],
    'form directory is scoped to the selected cabinets, buyer and current app');
sql("UPDATE tiktok_sources SET state='paused' WHERE app='1234' AND advertiser=? AND form=?",[$b,$sharedForm]);
$withoutPaused=array_column(tiktokBcForms('a','1234',[$b=>'Cabinet A',$c=>'Cabinet B']),null,'id');
check($withoutPaused[$sharedForm]['accounts']===1,'paused subscription is not shown as receiving');
sql("UPDATE tiktok_sources SET state='active' WHERE app='1234' AND advertiser=? AND form=?",[$b,$sharedForm]);
ob_start();tiktokBcFormsCard([$byForm[$sharedForm]]);$bcMarkup=ob_get_clean();
check(substr_count($bcMarkup,'data-copy="bc-form-'.$sharedForm.'"')===1
    &&str_contains($bcMarkup,'<code id="bc-form-'.$sharedForm.'">'.$sharedForm.'</code>'),
    'autofill copy control targets only the exact Form ID string');
$sharedFixtureRead=static function($url,$body,$headers)use($sharedForm,$sharedCases){
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    $case=$sharedCases[$query['advertiser_id']];
    check($query['page_id']===$sharedForm&&$query['lead_id']===$case['lead'],'shared form readback stays in the incoming advertiser scope');
    return reply(['meta_data'=>['page_id'=>$sharedForm,'lead_id'=>$case['lead'],'ad_id'=>'31','create_time'=>gmdate('Y-m-d H:i:s')],
        'lead_data'=>['mobile'=>'+12025550123']]);
};
tiktokIntakeTick($sharedFixtureRead);
tiktokIntakeTick($sharedFixtureRead);
foreach($sharedCases as $case){
    check(sql("SELECT route FROM leads WHERE external_id=? AND state='queued'",[$case['lead']])->fetchColumn()===$case['route'],
        'each shared-form lead reaches its own route');
}

$batchForm='9223372036854775991';
$batchAdvertisers=['9223372036854775997','9223372036854775998'];
$batchLibraries=array_combine($batchAdvertisers,['9223372036854775992','9223372036854775993']);
$batchGrants=[['ids'=>$batchAdvertisers,'token'=>'token-two']];
$previousGrantList=sql("SELECT data FROM tiktok_grants WHERE owner='a'")->fetchColumn();
$stored=unseal($previousGrantList);
$stored['grants']=array_merge($stored['grants'],$batchGrants);
sql("UPDATE tiktok_grants SET data=? WHERE owner='a'",[seal($stored)]);
$batchCalls=[];
$batchHttp=static function($url,$body)use($batchForm,$batchLibraries,&$batchCalls){
    $path=parse_url($url,PHP_URL_PATH);
    parse_str(parse_url($url,PHP_URL_QUERY)??'',$query);
    $batchCalls[]=$path;
    if(str_ends_with($path,'/page/library/get/')){
        $list=[];
        foreach($batchLibraries as $advertiser=>$library)$list[]=[
            'advertiser_id'=>$advertiser,'library_id'=>$library,'library_name'=>'Account'
        ];
        return reply(['list'=>$list]);
    }
    if(str_ends_with($path,'/lead/field/get/')){
        check($query['page_id']===$batchForm&&in_array($query['library_id'],$batchLibraries,true),
            'batch validates the common form against a discovered library');
        return reply(['meta_data'=>['page_id'=>$batchForm,'page_name'=>'Bulk form'],'fields'=>['name','phone_number']]);
    }
    check(str_ends_with($path,'/subscription/subscribe/'),'batch makes no lead delivery requests');
    $detail=json_decode($body,true,16,JSON_THROW_ON_ERROR)['subscription_detail'];
    if($detail['library_id']===reset($batchLibraries))return reply(['subscription_id'=>'992']);
    return ['code'=>200,'error'=>'','body'=>'{"code":0,"data":{}}'];
};
$batchRoutes=array_combine($batchAdvertisers,['route-first','shared-second']);
$beforeBatchLeads=sql('SELECT count(*) FROM leads')->fetchColumn();
$beforeBatchInbox=sql('SELECT count(*) FROM tiktok_inbox')->fetchColumn();
$beforeBatchBindings=tiktokBindings('a',$config['app_id']);
foreach($batchLibraries as $advertiser=>$library){
    $routeId=$batchRoutes[$advertiser];
    $prepared=tiktokIntakeBatchStep($config,'a',$batchGrants,$advertiser,$batchForm,$routeId,'prepare',$batchHttp);
    check($prepared['state']==='prepared','batch prepares a cabinet without enabling delivery');
    check($prepared['routing']===['route'=>entity($routeId,'route')['name'],'repeat'=>'duplicate'],
        'one preparation checks the actual cabinet route and recognizes a repeated synthetic Lead ID');
    check(sql('SELECT library,route FROM tiktok_sources WHERE advertiser=? AND form=?',[$advertiser,$batchForm])->fetch()
        ===['library'=>$library,'route'=>$routeId], 'batch stores the matched library and the cabinet-specific route');
}
check(count($batchCalls)===4,'preparation only discovers libraries and reads fields');
check(sql('SELECT count(*) FROM leads')->fetchColumn()===$beforeBatchLeads
    &&sql('SELECT count(*) FROM tiktok_inbox')->fetchColumn()===$beforeBatchInbox
    &&tiktokBindings('a',$config['app_id'])===$beforeBatchBindings,
    'automatic routing check does not create leads, inbox entries, or saved simulation bindings');
$unexpected=static function(){throw new RuntimeException('Unexpected TikTok request');};
check(tiktokIntakeBatchStep($config,'a',$batchGrants,$batchAdvertisers[0],$batchForm,'route-first','prepare',$unexpected)['state']==='prepared',
    'repeat preparation reuses existing state without a provider request');
try{
    tiktokIntakeBatchStep($config,'a',$batchGrants,$batchAdvertisers[0],$batchForm,'shared-second','prepare',$unexpected);
    throw new RuntimeException('Expected an existing source conflict');
}catch(InvalidArgumentException $e){check(str_contains($e->getMessage(),'другой связке'),'batch refuses to move another route’s source');}
try{
    tiktokIntakeBatchStep($config,'a',$batchGrants,'998',$batchForm,'route-first','prepare',$unexpected);
    throw new RuntimeException('Expected cabinet authorization failure');
}catch(InvalidArgumentException $e){check(str_contains($e->getMessage(),'доступ'),'batch refuses an unauthorized cabinet');}
check(tiktokIntakeBatchStep($config,'a',$batchGrants,$batchAdvertisers[0],$batchForm,'route-first','enable',$batchHttp)['state']==='active',
    'batch enables only after confirmed subscription');
check(tiktokIntakeBatchStep($config,'a',$batchGrants,$batchAdvertisers[0],$batchForm,'route-first','enable',$unexpected)['state']==='active',
    'active subscription is not issued again');
check(tiktokIntakeBatchStep($config,'a',$batchGrants,$batchAdvertisers[1],$batchForm,'shared-second','enable',$batchHttp)['state']==='registering',
    'unconfirmed subscription requires review');
check(tiktokIntakeBatchStep($config,'a',$batchGrants,$batchAdvertisers[1],$batchForm,'shared-second','enable',$unexpected)['state']==='registering',
    'unconfirmed subscription is not issued again');
$nextForm='9223372036854775999';
check(tiktokIntakeBatchLibrary($config,'a',$batchGrants,$batchAdvertisers[0],$nextForm,$unexpected)
    ===$batchLibraries[$batchAdvertisers[0]],'new shared form reuses the known cabinet library even without catalog access');

$bcA='9223372036854776011';$bcB='9223372036854776012';
$bcGrants=[['token'=>'bc-token-a','ids'=>[$b]],['token'=>'bc-token-b','ids'=>[$c]]];
$bcCalls=[];
$bcHttp=static function($url,$body,$headers)use($bcA,$bcB,$b,$c,&$bcCalls){
    $path=parse_url($url,PHP_URL_PATH);
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    $token=$headers[0];
    $page=(int)$query['page'];
    $bcCalls[]=[$path,$token,$page,$query['bc_id']??''];
    if(str_ends_with($path,'/bc/get/')){
        $id=$token==='Access-Token: bc-token-a'?$bcA:$bcB;
        $total=$id===$bcA?2:1;
        if($page===2)$id=$bcB;
        return reply(['list'=>[['bc_info'=>['bc_id'=>$id,'name'=>$id===$bcA?'Alpha':'Beta']]],
            'page_info'=>['page'=>$page,'total_page'=>$total]]);
    }
    check($query['asset_type']==='ADVERTISER','BC discovery restricts assets to advertisers');
    return reply(['list'=>[['asset_id'=>$b,'asset_name'=>'Cabinet A'],['asset_id'=>$c,'asset_name'=>'Cabinet B']],
        'page_info'=>['page'=>1,'total_page'=>1]]);
};
[$bcCatalog,$ok,$errors]=tiktokBcSync([],$bcGrants,'',false,$bcHttp);
check($ok===2&&!$errors&&count($bcCalls)===3,'BC discovery follows pagination and all OAuth grants');
$bcView=tiktokBcView($bcCatalog,$bcGrants);
check(array_keys($bcView)===[$bcA,$bcB]&&!$bcView[$bcA]['loaded'],'BCs merge without pulling account inventories');
[$bcCatalog,$ok,$errors]=tiktokBcSync($bcCatalog,$bcGrants,$bcA,false,$bcHttp);
check($ok===1&&!$errors&&tiktokBcView($bcCatalog,$bcGrants)[$bcA]['accounts']===[$b=>'Cabinet A'],
    'BC accounts must have advertiser permission on the same token');
[$bcCatalog,$ok,$errors]=tiktokBcSync($bcCatalog,$bcGrants,$bcB,false,$bcHttp);
check($ok===2&&!$errors&&tiktokBcView($bcCatalog,$bcGrants)[$bcB]['accounts']===[$b=>'Cabinet A',$c=>'Cabinet B'],
    'shared BC combines advertisers authorized on their respective OAuth tokens');
[$cached,$ok,$errors]=tiktokBcSync($bcCatalog,$bcGrants,$bcA,false,$unexpected);
check($ok===0&&!$errors&&$cached===$bcCatalog,'switching to a cached center skips provider calls');
check(!isset(tiktokBcView($bcCatalog,[$bcGrants[1]])[$bcA])
    &&tiktokBcView($bcCatalog,[$bcGrants[1]])[$bcB]['accounts']===[$c=>'Cabinet B'],
    'expired or removed grants cannot expose cached centers or advertisers');
$bcDenied=static fn()=>['code'=>403,'error'=>'','body'=>'{"code":40001,"request_id":"0123456789abcdef"}'];
[$retained,$ok,$errors]=tiktokBcSync($bcCatalog,$bcGrants,$bcA,true,$bcDenied);
check($ok===0&&$retained===$bcCatalog&&str_contains($errors[0],'Request ID 0123456789abcdef'),
    'failed BC refresh preserves cache and reports the provider request ID');

[$full,$ok,$errors]=tiktokBcSync([],$bcGrants,'',true,$bcHttp);
$fullView=tiktokBcView($full,$bcGrants);
check($ok===5&&!$errors&&$fullView[$bcA]['accounts']===[$b=>'Cabinet A']
    &&$fullView[$bcB]['accounts']===[$b=>'Cabinet A',$c=>'Cabinet B'],
    'one directory refresh loads all centers and their authorized advertisers');
$partialHttp=static function($url,$body,$headers)use($bcHttp,$bcDenied,$bcA){
    return str_contains($url,'/bc/asset/get/')&&str_contains($url,'bc_id='.$bcA)
        ?$bcDenied():$bcHttp($url,$body,$headers);
};
[$partial,$ok,$errors]=tiktokBcSync($full,$bcGrants,'',true,$partialHttp);
check($ok===4&&count($errors)===1&&tiktokBcView($partial,$bcGrants)===$fullView,
    'an asset lookup failure retains that center and continues refreshing other centers');

$manualId=tiktokBcSaveManual('a',$config,'','Fixture BC',[$b,$c,$b]);
$manualGroups=tiktokBcManualGroups('a');
check($manualGroups[$manualId]['ids']===[$b,$c]&&tiktokBcManualGroups('b')===[],
    'manual BC groups are saved per owner and deduplicate exact string IDs');
check(array_keys(tiktokBcManualView($manualGroups,[['ids'=>[$b]]])[$manualId]['accounts'])===[$b],
    'manual BC selection only includes currently authorized advertisers');
try{
    tiktokBcSaveManual('a',$config,$manualId,'Wrong account',['900000000000000009']);
    throw new RuntimeException('Expected advertiser validation');
}catch(InvalidArgumentException $e){check(tiktokBcManualGroups('a')===$manualGroups,'a foreign cabinet cannot replace manual BC membership');}
check(tiktokBcSaveManual('a',$config,$manualId,'Renamed BC',[$c])===$manualId
    &&tiktokBcManualGroups('a')[$manualId]===['name'=>'Renamed BC','ids'=>[$c]],
    'buyer can rename a manual BC and change its cabinet list');

$oauthNamesFetch=static function($url,$body,$headers)use($config,$b,$c){
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    check(parse_url($url,PHP_URL_PATH)==='/open_api/v1.3/oauth2/advertiser/get/'
        &&$query===['app_id'=>$config['app_id'],'secret'=>$config['secret']]&&$body===null
        &&$headers===['Access-Token: fixture-token'],'OAuth advertiser list uses documented credentials on the provider request');
    return reply(['list'=>[
        ['advertiser_id'=>$b,'advertiser_name'=>'South cabinet'],
        ['advertiser_id'=>$c,'advertiser_name'=>'North cabinet'],
        ['advertiser_id'=>'900000000000000001','advertiser_name'=>'Unconnected cabinet'],
    ]]);
};
$nameGrants=[['ids'=>[$b,$c],'token'=>'fixture-token']];
check(tiktokAccountNames($nameGrants[0],$oauthNamesFetch,$config)===[$b=>'South cabinet',$c=>'North cabinet'],
    'authorized advertiser listing gives names independently of Business Center read access');
check(tiktokParseAccountAliases($nameGrants,$b."\tЮг\r\nСеверный цех\t".$c)===[$b=>'Юг',$c=>'Северный цех'],
    'account aliases accept either copied order and preserve long string IDs');
try{
    tiktokParseAccountAliases($nameGrants,"900000000000000001\tUnknown");
    throw new RuntimeException('Expected unauthorized alias failure');
}catch(InvalidArgumentException $e){check(str_contains($e->getMessage(),'не подключён'),'account alias cannot label a foreign advertiser');}
