<?php
define('BRIDGE_TEST',true);
require __DIR__.'/action.php';

$dir=sys_get_temp_dir().'/bridge-queue-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
putenv('BRIDGE_DATA='.$dir);
file_put_contents($dir.'/master.key',random_bytes(32));
register_shutdown_function(static function()use($dir): void {
    foreach(glob($dir.'/*') as $file)unlink($file);
    rmdir($dir);
});
function queueCheck(bool $ok,string $label): void {
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
$now=time();
$buyer=['id'=>'alice','role'=>'buyer'];
$admin=['id'=>'admin','role'=>'admin'];
tiktokIntakeSchema();
tiktokRecoverySchema();
setting('tiktok_config',seal(['app_id'=>'123','revision'=>'abc']));
setting('tiktok_recovery_since',(string)($now-330));
setting('worker_heartbeat',(string)$now);
foreach(['alice'=>1,'bob'=>1,'disabled'=>0] as $owner=>$active){
    sql('INSERT INTO users VALUES(?,?,?,?,?,?,?)',[$owner,$owner,$owner,'unused','buyer',$active,'epoch']);
    sql('INSERT INTO entities(id,kind,data,owner) VALUES(?,?,?,?)',[$owner,'route','unused',$owner]);
}
foreach([
    [1,'alice','active','123','current'],
    [2,'bob','active','123','current'],
    [3,'alice','paused','123','current'],
    [4,'alice','active','456','current'],
    [5,'alice','active','123','future'],
    [6,'alice','active','123','old_revision'],
    [7,'disabled','active','123','current'],
] as [$id,$owner,$state,$app,$case]){
    sql("INSERT INTO tiktok_sources(id,app,owner,advertiser,form,library,route,name_field,phone_field,state,subscription)
        VALUES(?,?,?,?,'9','',?,'name','phone_number',?,'8')",[$id,$app,$owner,(string)$id,$owner,$state]);
    $due=$case==='current'?$now-300:$now+15;
    tiktokRecoverySchedule($id,$case==='old_revision'?'retired':'abc',$due);
    if($case==='current'){
        sql("INSERT INTO tiktok_inbox(source,lead,received,next_at,state) VALUES(?,'123',?,?,'pending')",[$id,$now-310,$now+60]);
        sql("INSERT INTO tiktok_inbox(source,lead,received,next_at,state) VALUES(?,'124',?,?,'review')",[$id,$now-900,$now-900]);
    }
}
foreach(['alice'=>['queued','sent','partner_review'],'bob'=>['partner_pending','click_ready']] as $owner=>$states){
    foreach($states as $state){
        sql("INSERT INTO leads(id,route,external_id,fingerprint,state,payload,snapshot,created,updated)
            VALUES(?,?,'unused','unused',?,'private','private',?,?)",
            [$owner.$state,$owner,$state,gmdate('c',$now-40),gmdate('c',$now)]);
    }
}
tiktokRecoveryBudget('123',$now*1000+500);
queueMonitorTikTokLimit('123','alice',429,0,$now-1801);
queueMonitorTikTokLimit('123','alice',200,40001,$now);
queueMonitorTikTokLimit('456','alice',429,0,$now);
queueMonitorTikTokLimit('123','bob',200,40133,$now);
$source=['app'=>'123','owner'=>'alice','lead'=>'','request_id'=>'','advertiser'=>'1','form'=>'9','library'=>'','subscription'=>'8'];
$http=static fn()=>['error'=>'','code'=>429,'body'=>'{"code":40016,"message":"PRIVATE_RESPONSE"}'];
try{
    tiktokCall(TIKTOK_API.'/v1.3/page/lead/task/status/',null,['Access-Token: PRIVATE_TOKEN'],$http,
        $diagnostic,['delivery_source'=>$source,'recovery_operation'=>'status']);
    throw new RuntimeException('TikTok must reject throttled request');
}catch(InvalidArgumentException $expected){}

$data=queueMonitorStatus($buyer,$now);
queueCheck($data['queues']===['dispatch'=>['count'=>1,'age'=>40],'intake'=>['count'=>1,'age'=>310],
    'recovery'=>['count'=>2,'age'=>324]],'queue monitor reports only actionable sources and separates pending and review');
queueCheck($data['limits']===1&&$data['cooldown']===0&&$data['worker']===null,
    'queue monitor counts one limit per API reply and ignores old/foreign limits or routine spacing');
queueCheck(count($data['messages'])===3&&!str_contains(json_encode($data),'PRIVATE_'),'queue monitor alerts on actual delay and limits without private payloads');
tiktokRecoveryBudget('123',($now+120)*1000);
$data=queueMonitorStatus($admin,$now);
queueCheck($data['queues']['dispatch']['count']===3&&$data['queues']['intake']['count']===2&&$data['queues']['recovery']['count']===3,
    'queue monitor administrator sees both owners');
queueCheck($data['limits']===2&&$data['cooldown']===120&&$data['worker']===true,'queue monitor reports shared cooldown and worker health');
queueCheck(queueMonitorStatus($buyer,$now+1805)['limits']===0,'queue monitor limit warning expires after the observation window');
