<?php
declare(strict_types=1);
// Lead Bridge: PHP 8.2+, curl, pdo_sqlite, sodium. The only public application file.
const BRIDGE_VERSION = '1.20.21';
function home(): string { return getenv('BRIDGE_DATA') ?: '/var/lib/lead-bridge'; }
function db(): PDO {
    static $db, $pid;
    if ($db && $pid===getmypid()) return $db;
    $pid=getmypid();
    if (!is_dir(home())) throw new RuntimeException('Private storage not installed');
    $db = new PDO('sqlite:'.home().'/bridge.sqlite', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=10000; PRAGMA foreign_keys=ON');
    $db->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY,v TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS entities (id TEXT PRIMARY KEY,kind TEXT NOT NULL,data TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS deleted_routes (id TEXT PRIMARY KEY);
      CREATE TABLE IF NOT EXISTS archived_routes (id TEXT PRIMARY KEY REFERENCES entities(id),archived_at TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS leads (id TEXT PRIMARY KEY,route TEXT NOT NULL,external_id TEXT NOT NULL,fingerprint TEXT NOT NULL,state TEXT NOT NULL,payload TEXT NOT NULL,snapshot TEXT NOT NULL,click_id TEXT NOT NULL DEFAULT "",partner_id TEXT NOT NULL DEFAULT "",message TEXT NOT NULL DEFAULT "",response TEXT NOT NULL DEFAULT "",created TEXT NOT NULL,updated TEXT NOT NULL);
      CREATE INDEX IF NOT EXISTS leads_created ON leads(created);
      CREATE INDEX IF NOT EXISTS leads_state ON leads(state,created);
      CREATE INDEX IF NOT EXISTS leads_route ON leads(route,created);
      CREATE INDEX IF NOT EXISTS leads_external ON leads(external_id);
      CREATE INDEX IF NOT EXISTS leads_click_route ON leads(route,click_id);
      CREATE INDEX IF NOT EXISTS leads_click ON leads(click_id);
      CREATE TABLE IF NOT EXISTS queue_tiktok_limits (app TEXT NOT NULL,owner TEXT NOT NULL,seen INTEGER NOT NULL);
      CREATE INDEX IF NOT EXISTS queue_tiktok_limits_recent ON queue_tiktok_limits(seen,app,owner);
      CREATE TABLE IF NOT EXISTS postback_conflicts (id INTEGER PRIMARY KEY,partner TEXT NOT NULL,data TEXT NOT NULL,created TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS partner_status (lead TEXT PRIMARY KEY,status TEXT NOT NULL,partner_lead_id TEXT NOT NULL,updated TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS partner_events (id INTEGER PRIMARY KEY,lead TEXT NOT NULL,status TEXT NOT NULL,received TEXT NOT NULL,applied INTEGER NOT NULL);

      CREATE TABLE IF NOT EXISTS partner_poll (lead TEXT PRIMARY KEY,next_at INTEGER NOT NULL DEFAULT 0,partner TEXT NOT NULL DEFAULT "",checked INTEGER NOT NULL DEFAULT 0,last_ok INTEGER NOT NULL DEFAULT 0,failures INTEGER NOT NULL DEFAULT 0,error TEXT NOT NULL DEFAULT "");
      CREATE INDEX IF NOT EXISTS partner_poll_due ON partner_poll(next_at,lead);
      CREATE INDEX IF NOT EXISTS partner_poll_partner ON partner_poll(partner);
      CREATE INDEX IF NOT EXISTS partner_events_lead ON partner_events(lead,id);
      CREATE TABLE IF NOT EXISTS aff1_attempts (account TEXT NOT NULL,sent_at INTEGER NOT NULL);
      CREATE INDEX IF NOT EXISTS aff1_attempts_account ON aff1_attempts(account,sent_at);
      CREATE INDEX IF NOT EXISTS aff1_attempts_expiry ON aff1_attempts(sent_at);
      CREATE TABLE IF NOT EXISTS aff1_wait (lead TEXT PRIMARY KEY REFERENCES leads(id),next_at INTEGER NOT NULL);
      CREATE TABLE IF NOT EXISTS aff1_block (account TEXT PRIMARY KEY,until_at INTEGER NOT NULL);
      CREATE TABLE IF NOT EXISTS aff1_trace (id INTEGER PRIMARY KEY,created TEXT NOT NULL,operation TEXT NOT NULL,subject TEXT NOT NULL,result TEXT NOT NULL,http INTEGER NOT NULL,provider_code TEXT,request_id TEXT);
      CREATE TRIGGER IF NOT EXISTS partner_poll_sent AFTER UPDATE OF state ON leads WHEN NEW.state="sent" AND OLD.state<>"sent" BEGIN INSERT INTO partner_poll(lead,next_at) VALUES(NEW.id,0) ON CONFLICT(lead) DO UPDATE SET next_at=0; END;
      CREATE TABLE IF NOT EXISTS audit (id INTEGER PRIMARY KEY,created TEXT NOT NULL,event TEXT NOT NULL,subject TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS users (id TEXT PRIMARY KEY,login TEXT UNIQUE NOT NULL,name TEXT NOT NULL,password TEXT NOT NULL,role TEXT NOT NULL,active INTEGER NOT NULL,epoch TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS attempts (ip TEXT PRIMARY KEY,n INTEGER NOT NULL,until_at INTEGER NOT NULL)');
    $columns=$db->query('PRAGMA table_info(entities)')->fetchAll(PDO::FETCH_COLUMN,1);
    if(!in_array('owner',$columns,true)){
        $db->exec('BEGIN IMMEDIATE');
        try { if(!in_array('owner',$db->query('PRAGMA table_info(entities)')->fetchAll(PDO::FETCH_COLUMN,1),true))$db->exec("ALTER TABLE entities ADD COLUMN owner TEXT NOT NULL DEFAULT 'admin'");$db->exec('COMMIT'); }
        catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    if(!in_array('actor',$db->query('PRAGMA table_info(audit)')->fetchAll(PDO::FETCH_COLUMN,1),true)){
        $db->exec('BEGIN IMMEDIATE');
        try {if(!in_array('actor',$db->query('PRAGMA table_info(audit)')->fetchAll(PDO::FETCH_COLUMN,1),true))$db->exec("ALTER TABLE audit ADD COLUMN actor TEXT NOT NULL DEFAULT 'admin'");$db->exec('COMMIT');}
        catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    return $db;
}
function sql(string $s,array $p=[]): PDOStatement { $q=db()->prepare($s); $q->execute($p); return $q; }
function setting(string $k, ?string $v=null): string { if ($v!==null) sql('INSERT INTO settings VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v',[$k,$v]); return (string)(sql('SELECT v FROM settings WHERE k=?',[$k])->fetchColumn() ?: ''); }
function seal(array $a): string { $n=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); return base64_encode($n.sodium_crypto_secretbox(json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$n,file_get_contents(home().'/master.key'))); }
function unseal(string $s): array { $b=base64_decode($s,true); if ($b===false) throw new RuntimeException('Invalid encrypted data'); $v=sodium_crypto_secretbox_open(substr($b,24),substr($b,0,24),file_get_contents(home().'/master.key')); if ($v===false) throw new RuntimeException('Cannot decrypt data'); return json_decode($v,true,512,JSON_THROW_ON_ERROR); }
function entities(string $kind): array { $r=[]; foreach(sql('SELECT id,data FROM entities WHERE kind=? ORDER BY rowid DESC',[$kind]) as $v) $r[$v['id']]=unseal($v['data']); return $r; }
function entity(string $id,string $kind): array { $v=sql('SELECT data FROM entities WHERE id=? AND kind=?',[$id,$kind])->fetchColumn(); if (!$v) throw new InvalidArgumentException('Запись не найдена'); return unseal($v); }
function routeDeleted(string $id): bool {return (bool)sql('SELECT 1 FROM deleted_routes WHERE id=?',[$id])->fetchColumn();}
function routeArchivedAt(string $id): string {return (string)sql('SELECT archived_at FROM archived_routes WHERE id=?',[$id])->fetchColumn();}
function saveEntity(string $id,string $kind,array $a): void {
    $q=sql('INSERT INTO entities(id,kind,data) SELECT ?,?,? WHERE NOT EXISTS (SELECT 1 FROM deleted_routes WHERE id=?)
        AND NOT EXISTS (SELECT 1 FROM archived_routes WHERE id=?) ON CONFLICT(id) DO UPDATE SET data=excluded.data WHERE entities.kind=excluded.kind',[$id,$kind,seal($a),$id,$id]);
    if(!$q->rowCount()&&routeDeleted($id))throw new InvalidArgumentException('Связка удалена');
    if(!$q->rowCount()&&routeArchivedAt($id)!=='')throw new InvalidArgumentException('Связка в архиве. Сначала восстановите её.');
}
function setRouteArchived(string $id,bool $archive): void {
    googleSchema();
    tiktokIntakeSchema();
    db()->exec('BEGIN IMMEDIATE');
    try{
        $route=uiEntity($id,'route',true);
        $archived=routeArchivedAt($id)!=='';
        if($archive&&!$archived){
            if(!empty($route['active']))throw new InvalidArgumentException('Сначала выключите связку в её параметрах.');
            sql('INSERT INTO archived_routes VALUES(?,?)',[$id,gmdate('c')]);
            sql('UPDATE sheet_sources SET active=0 WHERE route=? AND active=1',[$id]);
            sql("UPDATE tiktok_sources SET state='paused' WHERE route=? AND state='active'",[$id]);
            audit('archive_route',$id);
        }elseif(!$archive&&$archived){
            sql('DELETE FROM archived_routes WHERE id=?',[$id]);
            audit('restore_route',$id);
        }
        opsRecheck();db()->exec('COMMIT');
    }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
}
function deleteRoute(string $id): void {
    googleSchema();db()->exec('BEGIN IMMEDIATE');
    try{
        $route=uiEntity($id,'route');$route['active']=false;saveEntity($id,'route',$route);
        sql('INSERT INTO deleted_routes VALUES(?)',[$id]);
        sql('UPDATE sheet_sources SET active=0 WHERE route=? AND active=1',[$id]);
        audit('delete_route',$id);opsRecheck();db()->exec('COMMIT');
    }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
}
function audit(string $event,string $id=''): void { sql('INSERT INTO audit(created,event,subject,actor) VALUES(?,?,?,?)',[gmdate('c'),$event,$id,$_SESSION['uid']??'system']); }
require_once __DIR__.'/accounts.php'; // __ACCOUNTS_MODULE__
require_once __DIR__.'/opsvault.php'; // __OPSVAULT_MODULE__
require_once __DIR__.'/ui.php'; // __UI_MODULE__
require_once __DIR__.'/overview.php'; // __OVERVIEW_MODULE__
require_once __DIR__.'/queue_monitor.php'; // __QUEUE_MONITOR_MODULE__
require_once __DIR__.'/partner_poll.php'; // __POLL_MODULE__
require_once __DIR__.'/aff1.php'; // __AFF1_MODULE__
require_once __DIR__.'/google_sheets.php'; // __GOOGLE_MODULE__
require_once __DIR__.'/manual_import.php'; // __MANUAL_IMPORT_MODULE__
require_once __DIR__.'/tiktok.php'; // __TIKTOK_MODULE__
require_once __DIR__.'/tiktok_bc.php'; // __TIKTOK_BC_MODULE__
require_once __DIR__.'/tiktok_routing.php'; // __TIKTOK_ROUTING_MODULE__
require_once __DIR__.'/tiktok_delivery.php'; // __TIKTOK_DELIVERY_MODULE__
require_once __DIR__.'/tiktok_preview.php'; // __TIKTOK_PREVIEW_MODULE__
require_once __DIR__.'/tiktok_intake.php'; // __TIKTOK_INTAKE_MODULE__
require_once __DIR__.'/tiktok_recovery.php'; // __TIKTOK_RECOVERY_MODULE__
function clean(mixed $v,int $max=250): string { if (!is_string($v)||strlen($v)>$max||preg_match('/[\x00-\x1F\x7F]/',$v)) throw new InvalidArgumentException('Некорректное текстовое поле'); return trim($v); }
function required(array $a,string $k,int $max=250): string { $v=clean($a[$k]??'',$max); if($v==='') throw new InvalidArgumentException('Заполните поле: '.$k); return $v; }
function publicUrl(string $url): string {
    $url=clean($url,1500); $p=parse_url($url);
    if (!$p||($p['scheme']??'')!=='https'||empty($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||!in_array($p['port']??443,[443],true)) throw new InvalidArgumentException('Нужен HTTPS URL без логина, пароля и нестандартного порта');
    return $url;
}
function httpRequest(string $url,?string $body,array $headers,int $timeout=40): array {
    publicUrl($url); $host=parse_url($url,PHP_URL_HOST);
    $ips=filter_var($host,FILTER_VALIDATE_IP)?[$host]:(gethostbynamel($host)?:[]);
    if (!$ips) return ['code'=>0,'error'=>'dns','body'=>''];
    foreach ($ips as $ip) if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) throw new RuntimeException('Tracker must resolve to a public address');
    $ch=curl_init($url); $result='';$requestId='';
    curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>min(10,$timeout),CURLOPT_TIMEOUT=>$timeout,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>[$host.':443:'.$ips[0]],CURLOPT_WRITEFUNCTION=>function($c,$chunk)use(&$result){if(strlen($result)+strlen($chunk)>1048576)return 0;$result.=$chunk;return strlen($chunk);}]);
    if($body!==null)curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body]);
    curl_setopt($ch,CURLOPT_HEADERFUNCTION,static function($c,string $header)use(&$requestId,$host): int {
        if(preg_match('/^x-tt-logid:\s*([a-f0-9]{16,64})\s*$/Di',$header,$match)
            ||($host==='api.aff1.com'&&preg_match('/^x-request-id:\s*([a-z0-9_-]{8,80})\s*$/Di',$header,$match)))$requestId=$match[1];
        return strlen($header);
    });
    curl_exec($ch); $r=['code'=>(int)curl_getinfo($ch,CURLINFO_HTTP_CODE),'error'=>curl_errno($ch)?'transport':'','body'=>$result,'request_id'=>$requestId]; curl_close($ch); return $r;
}
function normalize(array $a): array {
    $r=['lead_id'=>required($a,'lead_id',40),'phone'=>required($a,'phone',20),'name'=>clean($a['name']??'Customer',200)?:'Customer'];
    if(!preg_match('/^[0-9]{1,40}$/D',$r['lead_id']))throw new InvalidArgumentException('Lead ID должен быть строкой цифр');
    if(!preg_match('/^\+[1-9][0-9]{6,14}$/D',$r['phone']))throw new InvalidArgumentException('Телефон нужен в международном формате +...');
    foreach(['campaign_id','ad_id','adgroup_id','advertiser_id'] as $k){$r[$k]=clean($a[$k]??'',40);if($r[$k]!==''&&!preg_match('/^[0-9]+$/D',$r[$k]))throw new InvalidArgumentException('Некорректный '.$k);}
    $form=$a['form_id']??'';$r['form_id']=is_string($form)&&preg_match('/^[0-9]{1,40}$/D',trim($form))?trim($form):'';
    foreach(['placement','campaign_name','adgroup_name','ad_name','adid_v2','adid_v2_name'] as $k){if(isset($a[$k])&&$a[$k]!==''){$value=clean($a[$k],500);if($value!=='')$r[$k]=$value;}}
    if(isset($a['ip'])&&$a['ip']!==''){$r['ip']=clean($a['ip'],45);if(!filter_var($r['ip'],FILTER_VALIDATE_IP))throw new InvalidArgumentException('Некорректный IP покупателя');}
    return $r;
}
function result(array $l): array { $pp=sql('SELECT status,updated FROM partner_status WHERE lead=?',[$l['id']])->fetch();return ['partner_status'=>$pp?$pp['status']:'','partner_status_updated'=>$pp?$pp['updated']:'','status'=>$l['state']==='sent'?'success':(in_array($l['state'],['queued','click_ready','binom_pending','partner_pending'])?'processing':'review'),'stage'=>$l['state'],'lead_id'=>$l['external_id'],'click_id'=>$l['click_id'],'partner_reference_id'=>$l['partner_id'],'message'=>$l['message'],'receipt'=>$l['id']]; }
function enqueue(string $routeId,array $route,array $input,string $sourceId=''): array {
    db()->exec('BEGIN IMMEDIATE');
    try{if($sourceId!==''&&!googleSourceActive($sourceId))throw new InvalidArgumentException('Подключение таблицы остановлено');$out=enqueueUnlocked($routeId,$route,$input);db()->exec('COMMIT');return $out;}catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
}
function enqueueUnlocked(string $routeId,array $route,array $input): array {
    $p=normalize($input); $id=hash('sha256',($route['dedupe_buyer']??$route['buyer']).'|tiktok|'.$p['lead_id']);
    $fp=hash('sha256',json_encode($p,JSON_THROW_ON_ERROR));
    $old=sql('SELECT * FROM leads WHERE id=?',[$id])->fetch();
    if ($old) { if($old['route']!==$routeId)throw new InvalidArgumentException('Этот Lead ID уже принадлежит другой связке этого баера'); if($old['fingerprint']!==$fp)throw new InvalidArgumentException('Данные существующего Lead ID изменились'); return result($old); }
    // Legacy routes may have a manually chosen namespace. Account-wide lookup prevents
    // a new login-derived route bypassing their dedupe history. Serialized with insert.
    $owner=ownerOf($routeId);
    if($owner&&sql('SELECT 1 FROM leads l JOIN entities e ON e.id=l.route WHERE e.owner=? AND l.external_id=? LIMIT 1',[$owner,$p['lead_id']])->fetchColumn())throw new InvalidArgumentException('Этот Lead ID уже принят в другой связке вашего аккаунта');
    $snapshot=leadPreparation($routeId,$route,$p);
    sql('INSERT OR IGNORE INTO leads(id,route,external_id,fingerprint,state,payload,snapshot,created,updated) VALUES(?,?,?,?,?,?,?,?,?)',[$id,$routeId,$p['lead_id'],$fp,'queued',seal($p),seal($snapshot),gmdate('c'),gmdate('c')]);
    $saved=sql('SELECT * FROM leads WHERE id=?',[$id])->fetch();
    if($saved['route']!==$routeId||$saved['fingerprint']!==$fp)throw new InvalidArgumentException('Конфликт Lead ID');
    return result($saved);
}
function leadPreparation(string $routeId,array $route,array $p): array {
    if(routeDeleted($routeId))throw new InvalidArgumentException('Связка удалена');
    if(routeArchivedAt($routeId)!=='')throw new InvalidArgumentException('Связка в архиве.');
    if(empty($route['active']))throw new InvalidArgumentException('Связка приостановлена');
    $tracker=entity($route['tracker'],'tracker'); $partner=entity($route['partner'],'partner');
    $ip=partnerIpSnapshot($partner,$route,$p);$partnerPayload=$p;if($ip['ip']!=='')$partnerPayload['ip']=$ip['ip'];
    partnerRequest($partner,$route,$partnerPayload,setting('base_url'),'preflight');
    return ['route'=>$route,'tracker'=>$tracker,'partner'=>$partner,'base_url'=>setting('base_url'),'partner_ip'=>$ip];
}
function stage(string $id,string $state,array $fields=[]): void {
    $fields=array_merge($fields,['state'=>$state,'updated'=>gmdate('c')]); $set=[];$args=[];
    foreach($fields as $k=>$v){if(!in_array($k,['state','updated','message','response','click_id','partner_id'],true))throw new LogicException('Invalid state field');$set[]=$k.'=?';$args[]=$v;}$args[]=$id;
    sql('UPDATE leads SET '.implode(',',$set).' WHERE id=?',$args);
}
function extractClickId(array $data,string $version): string {
    $valid=fn($v)=>is_string($v)&&preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$v);
    if($version==='v2'){$id=$data['click_info']['id']??'';return $valid($id)?$id:'';}
    $args=[];$offer=$data['offer']['url']??'';
    if(is_string($offer))parse_str((string)parse_url($offer,PHP_URL_QUERY),$args);
    // v1 returns conversion clickid explicitly. uclick is a different identifier.
    $id=$data['clickid']??'';
    if($id!==''){
        if(!$valid($id))return '';
        foreach(['binom_click_id','clickid'] as $key)if(isset($args[$key])&&$args[$key]!==$id)return '';
        return $id;
    }
    $id=$args['binom_click_id']??'';return $valid($id)?$id:'';
}
function trackerClick(array $t,array $route,array $p,string $base,?callable $http=null): array {
    $http??='httpRequest';$tokens=[];foreach($route['tokens'] as $field=>$param)if($param!=='')$tokens[$param]=$p[$field]??'';
    $params=array_merge($tokens,['key'=>$route['campaign_key'],'api_key'=>$t['api_key']]);
    if($t['version']==='v1') {
        $params['lp_type']='click_info';$params['__capiurl']=$base.'/action.php';
        $body=http_build_query(['ClickDataHeaders'=>json_encode(['HTTP_USER_AGENT'=>'LeadBridge/1.0','HTTP_CONTENT_TYPE'=>'application/json'])]);
        $headers=['Content-Type: application/x-www-form-urlencoded'];
    }elseif($t['version']==='v2'){$params['lpbcid']='1';$body=null;$headers=['User-Agent: LeadBridge/1.0','Accept: application/json'];}
    else throw new RuntimeException('Unknown tracker adapter');
    $r=$http($t['click_url'].'?'.http_build_query($params),$body,$headers);$d=json_decode($r['body'],true,512,JSON_BIGINT_AS_STRING);$click='';
    $click=is_array($d)?extractClickId($d,$t['version']):'';
    $ok=!$r['error']&&$r['code']===200&&is_string($click)&&preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$click)&&empty($d['error'])&&empty($d['errors'])&&($d['status']??'')!=='error';
    return ['ok'=>(bool)$ok,'click_id'=>$ok?$click:'','response'=>$r];
}
function partnerAttributionId(array $route,string $field,string $value): string {
    if($value==='')return '';
    // Keyed, separated aliases preserve grouping without disclosing source IDs/names.
    return hash_hmac('sha256',json_encode(['partner-attribution-v1',$route['dedupe_buyer']??$route['buyer'],$field,$value],JSON_THROW_ON_ERROR),file_get_contents(home().'/master.key'));
}
function partnerLeadBody(array $route,array $p,string $base,string $click): array {
    if(($route['partner_meta_mode']??'legacy')==='tiktok_ids'){
        return ['offerId'=>$route['offer_id'],'name'=>$p['name'],'phone'=>$p['phone'],'clickid'=>$click,
            'utm_campaign'=>$p['campaign_id']??'','utm_medium'=>$p['ad_id']??'',
            'utm_content'=>$p['adgroup_id']??'','utm_source'=>'Iform','utm_term'=>$p['advertiser_id']??''];
    }
    $body=['offerId'=>$route['offer_id'],'name'=>$p['name'],'phone'=>$p['phone'],'clickid'=>$click,'utm_campaign'=>partnerAttributionId($route,'campaign',$p['campaign_id']??''),'utm_content'=>partnerAttributionId($route,'ad',$p['ad_id']??'')];
    if(($route['partner_meta_mode']??'legacy')!=='legacy'){
        $body['utm_medium']=partnerAttributionId($route,'buyer',$route['buyer']);
        $body['utm_term']=partnerAttributionId($route,'adgroup',$p['adgroup_id']??'');
    }
    // Legacy "all" snapshots also use aliases: never export placement/form IDs or names.
    return $body;
}

function partnerAccountType(array $partner): string {
    if(in_array($partner['type']??'lemonad',['lemonad','aff1'],true))return 'webmaster';
    $mode=$partner['account_type']??'webmaster';
    if(!in_array($mode,['webmaster','agency'],true))throw new InvalidArgumentException('Неизвестный тип аккаунта ПП');
    return $mode;
}
function partnerRouteFields(array $partner): array {return partnerAccountType($partner)==='agency'?['offer_id']:['offer_id','flow_id'];}
function partnerApiBase(string $type): string {
    return match($type){
        'skylead'=>'https://api.skylead.biz',
        'cashfactories'=>'https://cashfactories.com/api',
        'offerstore'=>'https://api.offer.store',
        default=>throw new InvalidArgumentException('Неизвестная партнёрка'),
    };
}
function partnerApiUrl(array $partner): string {
    $type=$partner['type']??'lemonad';
    if($type==='lemonad')return 'https://sendmelead.com/api/v3/lead/add';
    if($type==='aff1')return AFF1_API.'/lead.create';
    $path=partnerAccountType($partner)==='agency'?'/ext/add.json':'/wm/push.json';
    return partnerApiBase($type).$path;
}
// Derived DB-IP IP to Country Lite subset, CC BY 4.0: https://creativecommons.org/licenses/by/4.0/
// IP Geolocation by DB-IP: https://db-ip.com (modified range subset; see source metadata).
function countryIpData(): array {
    static $data;if($data!==null)return $data;
    $encoded='__COUNTRY_IP_BASE64__';
    $json=str_starts_with($encoded,'__')?file_get_contents(__DIR__.'/ip-country.json'):gzdecode(base64_decode($encoded,true));
    return $data=json_decode($json,true,512,JSON_THROW_ON_ERROR);
}
function randomCountryIp(string $country): string {
    $ranges=countryIpData()['countries'][$country]??[];
    if(!$ranges)throw new InvalidArgumentException('Для выбранной страны нет диапазонов IP');
    for($attempt=0;$attempt<100;$attempt++){
        [$lo,$hi]=$ranges[random_int(0,count($ranges)-1)];
        // Avoid interval edges when possible; never leave the source-country interval.
        $ip=long2ip(random_int($lo+($hi-$lo>2?1:0),$hi-($hi-$lo>2?1:0)));
        if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)&&!preg_match('/^(0|127|22[4-9]|23[0-9])\./',$ip))return $ip;
    }
    throw new InvalidArgumentException('Не удалось выбрать публичный IP страны');
}
function partnerIpSnapshot(array $partner,array $route,array $payload): array {
    if(($partner['type']??'lemonad')==='lemonad')return ['ip'=>'','source'=>'not_used','country'=>''];
    if(!empty($payload['ip']))return ['ip'=>$payload['ip'],'source'=>'client','country'=>$route['country']??''];
    if(($partner['type']??'')==='aff1')return ['ip'=>'','source'=>'not_used','country'=>''];
    if(($route['partner_ip_mode']??'client')==='country_random'){
        $country=$route['country']??'';
        return ['ip'=>randomCountryIp($country),'source'=>'generated','country'=>$country,'database'=>countryIpData()['release']];
    }
    return ['ip'=>'','source'=>'missing','country'=>$route['country']??''];
}
function validatePartnerLead(array $partner,array $route,array $p): void {
    partnerApiUrl($partner);
    if(($partner['type']??'lemonad')==='lemonad')return;
    if(($partner['type']??'')==='aff1'){aff1ValidateToken($partner['token']??'');aff1Fields($route);return;}
    foreach(partnerRouteFields($partner) as $field)if(!preg_match('/^[1-9][0-9]*$/D',$route[$field]??''))throw new InvalidArgumentException($field==='offer_id'?'Укажите числовой ID оффера':'Для аккаунта вебмастера укажите числовой ID потока');
    if(!filter_var($p['ip']??'',FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))throw new InvalidArgumentException('ПП требует IP покупателя. Заполните Client IP из источника; IP сервера не подставляется');
}
function partnerRequest(array $partner,array $route,array $p,string $base,string $click): array {
    if(($partner['type']??'')==='aff1')return aff1Request($partner,$route,$p,$click);
    validatePartnerLead($partner,$route,$p);$url=partnerApiUrl($partner);
    if(($partner['type']??'lemonad')==='lemonad')return [$url,json_encode(partnerLeadBody($route,$p,$base,$click),JSON_THROW_ON_ERROR),['Content-Type: application/json','X-Token: '.$partner['token']]];
    // Explicit allowlist: TikTok is allowed; raw IDs and descriptive names stay internal.
    $body=['offer'=>$route['offer_id'],'ip'=>$p['ip'],'name'=>$p['name'],'phone'=>ltrim($p['phone'],'+'),'subid'=>$click,'utm_source'=>'tiktok','utm_campaign'=>partnerAttributionId($route,'campaign',$p['campaign_id']??''),'utm_content'=>partnerAttributionId($route,'ad',$p['ad_id']??''),'utm_term'=>partnerAttributionId($route,'adgroup',$p['adgroup_id']??''),'utm_medium'=>partnerAttributionId($route,'buyer',$route['buyer']),'uuid'=>partnerAttributionId($route,'lead',$p['lead_id'])];
    if(partnerAccountType($partner)==='agency'){
        $body['extu']=agencyExternalId($route,$p['lead_id']);
        $body['exts']=partnerAttributionId($route,'buyer',$route['buyer']);
    }else $body['flow']=$route['flow_id'];
    foreach(['country','currency'] as $field)if(!empty($route[$field]))$body[$field]=$route[$field];
    return [$url.'?id='.rawurlencode($partner['token']),json_encode($body,JSON_THROW_ON_ERROR),['Content-Type: application/json']];
}
function partnerAcceptedId(array $partner,array $r): string {
    $d=json_decode($r['body'],true,512,JSON_BIGINT_AS_STRING);
    if($r['error']||$r['code']<200||$r['code']>=300||!is_array($d)||!empty($d['error'])||!empty($d['errors']))return '';
    if(($partner['type']??'lemonad')==='lemonad')return ($d['result']??'')==='ok'&&is_string($d['localClickId']??null)?$d['localClickId']:'';
    if(($partner['type']??'')==='aff1'){
        $hash=$d['data']['lead_hash']??null;
        return ($d['status']??'')==='success'&&empty($d['error_code'])&&aff1Hash($hash)?$hash:'';
    }
    $id=$d['id']??null;
    return ($d['status']??'')==='ok'&&(is_int($id)||is_string($id))&&preg_match('/^[1-9][0-9]*$/D',(string)$id)?(string)$id:'';
}
function processLead(string $id,?callable $http=null): void {
    $http??='httpRequest';
    $lock=fopen(home().'/lead-'.$id.'.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))return;
    try {
        $l=sql('SELECT * FROM leads WHERE id=?',[$id])->fetch(); if(!$l||!in_array($l['state'],['queued','click_ready'],true))return;
        // A disabled local account leaves the queue untouched; never duplicate HTTP.
        try{bridgeBackground(ownerOf($l['route']));}catch(BackgroundDenied $e){return;}
        $p=unseal($l['payload']);$s=unseal($l['snapshot']);$route=$s['route'];$t=$s['tracker'];
        $partnerPayload=$p;if(!empty($s['partner_ip']['ip']))$partnerPayload['ip']=$s['partner_ip']['ip'];
        try{partnerRequest($s['partner'],$route,$partnerPayload,$s['base_url'],'preflight');}catch(InvalidArgumentException $e){stage($id,'partner_review',['message'=>$e->getMessage().' Внешние запросы не выполнялись']);return;}
        if($l['state']==='queued') {
            bridgeBackground(ownerOf($l['route']));stage($id,'binom_pending',['message'=>'Создание клика']);
            $clickResult=trackerClick($t,$route,$p,$s['base_url'],$http);$r=$clickResult['response'];$click=$clickResult['click_id'];
            if(!$clickResult['ok']) {stage($id,'binom_review',['message'=>'Клик не подтверждён. ПП не вызывалась. HTTP '.$r['code'],'response'=>seal($r)]);return;}
            bridgeBackground(ownerOf($l['route']));stage($id,'click_ready',['click_id'=>$click,'message'=>'Клик создан','response'=>'']);$l['click_id']=$click;
        }
        bridgeBackground(ownerOf($l['route']));
        $isAff1=($s['partner']['type']??'')==='aff1';
        if($isAff1&&!aff1Reserve($id,$s['partner']['token'],time())){
            stage($id,'click_ready',['message'=>'Клик подтверждён. Ожидает свободного лимита AFF1.']);
            return;
        }
        stage($id,'partner_pending',['message'=>'Отправка в ПП']);
        [$url,$body,$headers]=partnerRequest($s['partner'],$route,$partnerPayload,$s['base_url'],$l['click_id']);
        try{$r=$http($url,$body,$headers);}
        catch(Throwable $e){
            if(!$isAff1)throw $e;
            $r=['code'=>0,'error'=>'transport','body'=>''];
        }
        $ref=partnerAcceptedId($s['partner'],$r);$ok=$ref!=='';
        $message=$ok?'ПП подтвердила приём':'Приём не подтверждён. Сверьте заявку в ПП. HTTP '.$r['code'];
        if($isAff1){
            $diagnostic=aff1Diagnostic($r,json_decode($r['body'],true,16),$s['partner']['token']);
            aff1Trace('lead.create',$id,$ok?'accepted':'review',$diagnostic);
            if($diagnostic['code']==='429')aff1Block($s['partner']['token'],time());
            if(!$ok&&$diagnostic['code']!==null)$message.=' · AFF1 '.$diagnostic['code'];
            $r=$diagnostic;
        }
        bridgeBackground(ownerOf($l['route']));
        stage($id,$ok?'sent':'partner_review',['partner_id'=>$ref,'message'=>$message,'response'=>seal($r)]);
    } catch(BackgroundDenied $e) {
        $state=sql('SELECT state FROM leads WHERE id=?',[$id])->fetchColumn();
        if(in_array($state,['binom_pending','partner_pending'],true)){
            $fields=['message'=>'Аккаунт отключён после внешнего запроса; нужна сверка','response'=>seal($r??['error'=>'Account disabled'])];
            if($state==='binom_pending'&&!empty($clickResult['ok']))$fields['click_id']=$clickResult['click_id'];
            if($state==='partner_pending'&&!empty($ref))$fields['partner_id']=$ref;
            stage($id,$state==='partner_pending'?'partner_review':'binom_review',$fields);
        }
    } catch(Throwable $e) { $state=sql('SELECT state FROM leads WHERE id=?',[$id])->fetchColumn(); stage($id,$state==='partner_pending'?'partner_review':'binom_review',['message'=>'Обработка прервана; нужна сверка','response'=>seal(['error'=>!empty($isAff1)?get_class($e):$e->getMessage()])]); }
    finally { flock($lock,LOCK_UN);fclose($lock); }
}
function bridgeDatabaseBusy(Throwable $error): bool {
    return $error instanceof PDOException&&in_array(((int)($error->errorInfo[1]??0))&255,[5,6],true);
}
function workerHeartbeat(): void {
    try{setting('worker_heartbeat',(string)time());}
    catch(PDOException $e){if(!bridgeDatabaseBusy($e))throw $e;}
}
function worker(bool $once=false): void {
    $lock=fopen(home().'/worker.lock','c');if(!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('Worker already running');
    $recoveryWorkers=[];
    // A previous process may have died after the remote service accepted its request.
    sql("UPDATE leads SET state=CASE WHEN state='partner_pending' THEN 'partner_review' ELSE 'binom_review' END,message='Процесс прервался. Сверьте результат перед повтором',updated=? WHERE state IN ('binom_pending','partner_pending')",[gmdate('c')]);
    do {$parallelRecovery=!$once&&tiktokRecoveryProcesses($recoveryWorkers);workerHeartbeat();$ids=sql("SELECT l.id FROM leads l WHERE l.state IN ('queued','click_ready')
            AND NOT EXISTS (SELECT 1 FROM aff1_wait w WHERE w.lead=l.id AND w.next_at>?)
            ORDER BY l.created LIMIT 20",[time()])->fetchAll(PDO::FETCH_COLUMN);foreach($ids as $id){if(is_file((getenv('BRIDGE_CONTROL')?:home()).'/deploy.pause'))break;$dispatch=fopen((getenv('BRIDGE_CONTROL')?:home()).'/dispatch.lock',getenv('BRIDGE_CONTROL')?'r':'c');if(!$dispatch||!flock($dispatch,LOCK_EX))throw new RuntimeException('Cannot acquire dispatch lock');try{if(!is_file((getenv('BRIDGE_CONTROL')?:home()).'/deploy.pause'))processLead($id);}finally{flock($dispatch,LOCK_UN);fclose($dispatch);}workerHeartbeat();}if(!is_file((getenv('BRIDGE_CONTROL')?:home()).'/deploy.pause')&&time()-(int)setting('partner_poll_tick')>=10){$dispatch=fopen((getenv('BRIDGE_CONTROL')?:home()).'/dispatch.lock',getenv('BRIDGE_CONTROL')?'r':'c');if(!$dispatch||!flock($dispatch,LOCK_EX))throw new RuntimeException('Cannot acquire dispatch lock');try{if(!is_file((getenv('BRIDGE_CONTROL')?:home()).'/deploy.pause')){setting('partner_poll_tick',(string)time());pollAgencyStatuses();}}catch(Throwable $e){error_log('Bridge status polling: '.get_class($e));}finally{flock($dispatch,LOCK_UN);fclose($dispatch);}workerHeartbeat();}googleWorkerTick();tiktokPreviewWorkerTick();tiktokIntakeWorkerTick(!$parallelRecovery);if(!$once)sleep(2);}while(!$once);
}
function postbackKey(string $rid,array $route): string {
    return hash_hmac('sha256','lemonad-postback|'.$rid.'|'.$route['secret'],file_get_contents(home().'/master.key'));
}
function partnerPostbackKey(string $pid): string {
    return hash_hmac('sha256','lemonad-account-postback|'.$pid,file_get_contents(home().'/master.key'));
}
function receivePostback(array $a): array {
    $key=required($a,'key',128);$pid=clean($a['partner']??'',80);$rid='';
    if($pid!==''){
        try{entity($pid,'partner');}catch(InvalidArgumentException $e){throw new InvalidArgumentException('Unauthorized',401);}
        if(!hash_equals(partnerPostbackKey($pid),$key))throw new InvalidArgumentException('Unauthorized',401);
    }else{
        $rid=required($a,'route',80);
        try{$route=entity($rid,'route');}catch(InvalidArgumentException $e){throw new InvalidArgumentException('Unauthorized',401);}
        if(!hash_equals(postbackKey($rid,$route),$key))throw new InvalidArgumentException('Unauthorized',401);
    }
    $click=clean($a['clickid']??'',200);if($pid!==''&&!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$click))return ['status'=>'ignored','message'=>'No matching bridge click'];$raw=strtolower(required($a,'status',30));$partnerLead=clean($a['leadid']??'',100);
    if(!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$click))throw new InvalidArgumentException('Invalid clickid');
    $map=['new'=>'new','lead'=>'new','approve'=>'approved','approved'=>'approved','confirmed'=>'approved','reject'=>'rejected','rejected'=>'rejected','trash'=>'trash','paid'=>'paid','payout'=>'paid'];
    $provider=clean($a['postback']??'lemonad',30);
    if(!isset(postbackProviders()[$provider]))throw new InvalidArgumentException('Unknown postback provider');
    if($provider==='aff1'){
        if(!aff1Hash($partnerLead))throw new InvalidArgumentException('Invalid AFF1 lead hash');
        $map=['lead_add'=>'new','lead_approve'=>'approved','lead_cancel'=>($a['substatus']??'')==='trashed'?'trash':'rejected'];
    }elseif($provider!=='lemonad')$map=['wait'=>'new','hold'=>'hold','approve'=>'approved','cancel'=>'rejected','trash'=>'trash'];
    if(!isset($map[$raw]))throw new InvalidArgumentException('Invalid status for selected postback provider');
    $status=$map[$raw];db()->exec('BEGIN IMMEDIATE');
    try{
        if($pid!==''){
            $leads=[];
            foreach(sql('SELECT id,snapshot FROM leads WHERE click_id=?',[$click]) as $candidate){
                $snapshot=unseal($candidate['snapshot']);
                if(($snapshot['route']['partner']??'')===$pid)$leads[]=$candidate['id'];
            }
            if(count($leads)>1){
                sql('INSERT INTO postback_conflicts(partner,data,created) VALUES(?,?,?)',[$pid,seal(['click_id'=>$click,'status'=>$status,'partner_lead_id'=>$partnerLead,'receipts'=>$leads]),gmdate('c')]);
                audit('postback_ambiguous',$pid);
            }
        }else{$leads=sql('SELECT id FROM leads WHERE route=? AND click_id=?',[$rid,$click])->fetchAll(PDO::FETCH_COLUMN);}
        if(count($leads)!==1){db()->exec('COMMIT');return ['status'=>'ignored','message'=>'No unique matching lead'];}
        if($provider==='aff1'){
            $known=sql('SELECT partner_id FROM leads WHERE id=?',[$leads[0]])->fetchColumn();
            if($known!==''&&$known!==$partnerLead)throw new InvalidArgumentException('Partner lead ID mismatch',409);
        }
        $out=applyPartnerStatus($leads[0],$status,$partnerLead);db()->exec('COMMIT');return $out;
    }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
}
function postback(): never {
    if($_SERVER['REQUEST_METHOD']!=='GET')jsonReply(['message'=>'GET required'],405);
    try{jsonReply(receivePostback($_GET));}
    catch(InvalidArgumentException $e){$code=in_array($e->getCode(),[401,409])?$e->getCode():400;jsonReply(['status'=>'error','message'=>$e->getMessage()],$code);}
    catch(Throwable $e){error_log('Bridge postback: '.get_class($e));jsonReply(['status'=>'error','message'=>'Temporary error'],503);}
}
function postbackProviders(): array {return ['lemonad'=>'Lemonad','skylead'=>'Skylead','cashfactories'=>'Cashfactories','offerstore'=>'Offerstore','aff1'=>'AFF1'];}
function partnerPostbackUrl(string $pid,string $provider): string {
    if(!isset(postbackProviders()[$provider]))throw new InvalidArgumentException('Неизвестная партнёрка');
    $tail=match($provider){
        'lemonad'=>'&clickid={clickid}&status={status}&leadid={leadid}',
        'aff1'=>'&clickid={clickid}&status={type}&substatus={substatus}&leadid={lead_hash}',
        default=>'&clickid={subid}&status={stage}&leadid={id}',
    };
    return setting('base_url').'/action.php?postback='.$provider.'&partner='.rawurlencode($pid).'&key='.partnerPostbackKey($pid).$tail;
}
function postbackGuide(string $pid): void {
    if(partnerAccountType(entity($pid,'partner'))==='agency'){agencyPollGuide($pid);return;}
    $provider=setting('postback_provider_'.$pid)?:(entity($pid,'partner')['type']??'lemonad');if(!isset(postbackProviders()[$provider]))$provider='lemonad';
    $url=partnerPostbackUrl($pid,$provider);
    echo '<div class="card"><h2>Статусы ПП → таблица → TikTok</h2><form method="post">'.csrf().'<input type="hidden" name="op" value="postback_provider"><input type="hidden" name="id" value="'.h($pid).'"><label for="postback-provider">Партнёрка для обратного постбэка<select id="postback-provider" name="postback_provider" data-postback-provider>';
    foreach(postbackProviders() as $value=>$label)echo '<option value="'.h($value).'" '.($value===$provider?'selected':'').'>'.h($label).'</option>';
    echo '</select></label><button class="secondary">Применить</button></form><p class="muted">Выбор меняет формат обратной ссылки и инструкцию. API отправки выбирается отдельно в поле «Партнёрка для отправки».</p>';
    if($provider==='lemonad')echo '<p>Добавьте GET-URL один раз в Lemonad → Global postback and API. Он обслуживает все связки этой записи партнёрки. Существующий постбэк в Binom сохраните.</p>';
    elseif($provider==='aff1')echo '<p>Bridge проверяет статусы принятых заказов по API AFF1. Для быстрых обновлений добавьте этот GET-адрес отдельным постбэком в «Инструменты → Потоки» в AFF1 и выберите события создания, подтверждения и отмены. Сохраните действующий постбэк Binom.</p>';
    else echo '<p>В '.h(postbackProviders()[$provider]).' вставьте GET-URL в глобальный «Постбек» либо в поле «Постбек» потока. Отметьте все пять галочек: Ожидает, Холд, Принят, Отмена, Треш.</p><p><strong>Поточный постбэк имеет приоритет над глобальным.</strong> Если в потоке уже стоит ссылка Binom, не заменяйте её без настройки отдельной доставки в Binom: мост сам конверсии в трекер не отправляет. Уточните возможность нескольких адресов у ПП. Для одного аккаунта используйте одну запись партнёрки в мосте и её ссылку во всех нужных потоках.</p>';
    echo '<pre id="partner-postback">'.h($url).'</pre><button type="button" data-copy="partner-postback">Скопировать URL постбэка</button>';
    if($provider==='lemonad')echo '<p>Включите все пять статусов и задайте им значения:</p><table><tr><th>Статус Lemonad</th><th>Значение</th></tr><tr><td>Новый лид</td><td>new</td></tr><tr><td>Подтверждён</td><td>approved</td></tr><tr><td>Отклонён</td><td>rejected</td></tr><tr><td>Треш</td><td>trash</td></tr><tr><td>Оплачен</td><td>paid</td></tr></table>';
    elseif($provider==='aff1')echo '<p>Оставьте макросы <code>{clickid}</code>, <code>{type}</code>, <code>{substatus}</code> и <code>{lead_hash}</code> без изменений. <a href="https://help.aff1.com/knowledge-base/postback/" target="_blank" rel="noopener noreferrer">Документация постбэков AFF1</a>.</p>';
    else echo '<p>Макросы оставьте без изменений: <code>{subid}</code> — исходный clickid Binom, <code>{stage}</code> — статус, <code>{id}</code> — ID заказа ПП. При отправке лида в ПП в subid должен попасть clickid Binom. Чужие лиды, которых нет в мосте, не появятся в таблице от одного постбэка.</p><table><tr><th>В партнёрке</th><th>{stage}</th><th>В таблице</th></tr><tr><td>Ожидает</td><td>wait</td><td>new</td></tr><tr><td>Холд</td><td>hold</td><td>hold</td></tr><tr><td>Принят</td><td>approve</td><td>approved</td></tr><tr><td>Отмена</td><td>cancel</td><td>rejected</td></tr><tr><td>Треш</td><td>trash</td><td>trash</td></tr></table><p>Холд не является апрувом. Если используете hold в Signal postback TikTok, настройте для него отдельное сопоставление. Макросы paid/currency для обновления статуса в Sheets не нужны.</p><p><a href="https://my.skylead.biz/help/wm.php#postback" target="_blank" rel="noopener noreferrer">Документация общего формата Skylead</a> · <a href="https://my.skylead.biz/help/api.php" target="_blank" rel="noopener noreferrer">API Skylead</a>. Для Cashfactories используется тот же формат постбэка. <a href="https://offer.store/help/wm.php#postback" target="_blank" rel="noopener noreferrer">Постбэки Offerstore</a> · <a href="https://offer.store/help/api.php" target="_blank" rel="noopener noreferrer">API Offerstore</a>.</p>';
    echo '<p>Постбэки по лидам, которых нет в мосте, игнорируются с ответом 200 OK. Поиск учитывает аккаунт ПП на момент отправки заявки. Неоднозначные совпадения сохраняются для проверки администратором. Ключ даёт право передавать статусы этого аккаунта: не публикуйте ссылку. Изменение кампаний и ключей связок не меняет этот URL. Старые ссылки постбэков отдельных связок также работают.</p><p>Используйте текущий Apps Script из раздела «Подключение» и выполните «Подготовить и проверить». Он добавит <code>TikTok Lead Status</code> и <code>Partner Status Updated</code>. Статусы уже отправленных заявок проверяются пакетами по 100 строк за запуск на лист; новые лиды повторно не отправляются.</p><p>В TikTok Signal postback сопоставьте Lead status → TikTok Lead Status и настройте события для этих значений. До первого обновления от партнёрки статус пустой. SENT означает только приём заявки. Старые статусы появятся после повторной отправки постбэка из ПП.</p><p class="muted">Повтор одинакового текущего статуса ничего не меняет. Запоздалые new/hold не отменяют решение; paid — окончательный статус. Для approved/rejected/trash применяется последний полученный статус, так как ПП не передаёт время события в этом шаблоне.</p><p id="copy-status" role="status" aria-live="polite"></p></div>';
}

function jsonReply(array $a,int $code=200): never { http_response_code($code);header('Content-Type: application/json; charset=utf-8');echo json_encode($a,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit; }
function api(): never {
    if(!isset($_SERVER['HTTP_X_BRIDGE_SECRET'])
        &&parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)==='/action.php'
        &&setting('tiktok_delivery_probe')!==''){
        tiktokDeliveryProbeLog($_SERVER,'bridge_api','missing_bridge_header');
    }
    if((int)($_SERVER['CONTENT_LENGTH']??0)>65536)jsonReply(['message'=>'Request too large'],413);
    try {
        $raw=file_get_contents('php://input',false,null,0,65537);if(strlen($raw)>65536)jsonReply(['message'=>'Request too large'],413);
        $a=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(!is_array($a))throw new InvalidArgumentException('JSON object required');
        $rid=clean($a['route_id']??'',80);$secret=$_SERVER['HTTP_X_BRIDGE_SECRET']??'';
        try{$r=entity($rid,'route');}catch(Throwable $e){jsonReply(['message'=>'Unauthorized'],401);}
        if(!is_string($secret)||strlen($secret)<32||!hash_equals($r['secret'],$secret))jsonReply(['message'=>'Unauthorized'],401);
        bridgeBackground(ownerOf($rid));
        if(($a['op']??'')==='check')jsonReply(['status'=>'ok','active'=>!routeDeleted($rid)&&routeArchivedAt($rid)===''&&(bool)$r['active'],'route'=>$r['name'],'version'=>BRIDGE_VERSION]);
        if(($a['op']??'')==='status') {
            $ids=$a['receipts']??[];if(!is_array($ids)||count($ids)>100)throw new InvalidArgumentException('Up to 100 receipts');$out=[];
            foreach($ids as $id){$l=sql('SELECT * FROM leads WHERE id=? AND route=?',[clean($id,64),$rid])->fetch();if($l)$out[$id]=result($l);}jsonReply(['results'=>$out]);
        }
        $res=enqueue($rid,$r,$a);jsonReply($res,$res['stage']==='sent'?200:($res['status']==='review'?409:202));
    }catch(BackgroundDenied $e){jsonReply(['status'=>'error','message'=>'Account disabled'],403);}catch(InvalidArgumentException|JsonException $e){jsonReply(['status'=>'error','message'=>$e->getMessage()],400);}catch(Throwable $e){error_log('Bridge API: '.get_class($e));jsonReply(['status'=>'error','message'=>'Server error; retry only with the same Lead ID'],503);}
}
function h(mixed $s): string {return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function csrf(): string {return '<input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'">';}
function redirect(string $url): never {header('Location: '.$url, true,303);exit;}
function input(string $name,string $label,string $value='',string $type='text',bool $req=true): void {echo '<label for="field_'.h($name).'">'.h($label).fieldHelp($name,$label).'<input id="field_'.h($name).'" type="'.h($type).'" name="'.h($name).'" value="'.h($value).'" '.($req?'required':'').' autocomplete="'.($type==='password'?'new-password':'off').'"></label>';}
function options(string $name,string $label,array $values,string $selected='',bool $required=true): void {echo '<label for="field_'.h($name).'">'.h($label).fieldHelp($name,$label).'<select id="field_'.h($name).'" name="'.h($name).'" '.($required?'required':'').'>';foreach($values as $id=>$v)echo '<option value="'.h($id).'" '.((string)$id===$selected?'selected':'').'>'.h(is_array($v)?$v['name']:$v).'</option>';echo '</select></label>';}
function defaultTokens(): array {return ['campaign_id'=>'campaign_id','adgroup_id'=>'adgroup_id','ad_id'=>'ad_id','lead_id'=>'lead_id','form_id'=>'','advertiser_id'=>'','placement'=>'','campaign_name'=>'','adgroup_name'=>'','ad_name'=>'','adid_v2'=>'','adid_v2_name'=>''];}
function buyerLogin(string $owner): string {
    $login=sql('SELECT login FROM users WHERE id=?',[$owner])->fetchColumn();if(!$login)throw new InvalidArgumentException('Владелец не найден');return (string)$login;
}
function tokenLabels(): array {return ['campaign_id'=>'Campaign ID — кампания TikTok','adgroup_id'=>'Ad Group ID — группа объявлений','ad_id'=>'Ad ID — объявление','lead_id'=>'Lead ID — лид TikTok','form_id'=>'Form ID — форма','advertiser_id'=>'Advertiser ID — рекламный аккаунт','placement'=>'Placement — размещение','campaign_name'=>'Campaign Name — название кампании','adgroup_name'=>'Ad Group Name — название группы','ad_name'=>'Ad Name — название объявления','adid_v2'=>'ADID_V2 — отдельный ID','adid_v2_name'=>'ADID_V2_NAME — отдельное название'];}
function parseMapping(array $post,string $version): array {
    $params=[];$slots=[];$max=$version==='v1'?10:30;
    foreach(defaultTokens() as $field=>$default){
        $param=clean($post['token_'.$field]??'',80);$slot=clean($post['slot_'.$field]??'',2);
        if($param!==''&&!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,79}$/D',$param))throw new InvalidArgumentException('Некорректный Parameter: '.$field);
        if(in_array(strtolower($param),['key','lp_type','api_key','__capiurl','lpbcid','bcid','lp','ttclid'],true))throw new InvalidArgumentException('Служебный параметр нельзя использовать для меток');
        if($slot!==''&&(!ctype_digit($slot)||(int)$slot<1||(int)$slot>$max))throw new InvalidArgumentException('Для Binom '.$version.' допустимы Token 1–'.$max);
        if($param===''&&$slot!=='')throw new InvalidArgumentException('Для выбранного Token заполните Parameter: '.$field);
        $params[$field]=$param;$slots[$field]=$slot===''?'':(string)(int)$slot;
    }
    foreach([$params,$slots] as $values){$nonempty=array_values(array_filter($values,fn($v)=>$v!==''));if(count($nonempty)!==count(array_unique($nonempty)))throw new InvalidArgumentException('Один Parameter или номер Token нельзя назначать нескольким полям');}
    return [$params,$slots];
}
function mappingForm(array $v,string $version='v2'): void {
    echo '<details><summary>Сопоставление меток с Binom</summary><p class="muted">Для каждого поля укажите его строку Token и точное значение колонки Parameter в Traffic Source. Регистр важен: campaign_id и CAMPAIGN_ID — разные параметры. Порядок может быть любым. Placeholder и Name копировать не нужно.</p><div class="scroll"><table><tr><th>Данные из таблицы</th><th>Строка в Binom</th><th>Parameter в Binom</th></tr>';
    foreach(tokenLabels() as $field=>$label){
        echo '<tr><td>'.h($label).'</td><td>'; $choices=[''=>'Номер не указан'];for($i=1;$i<=($version==='v1'?10:30);$i++)$choices[(string)$i]='Token '.$i;
        options('slot_'.$field,'Номер токена',$choices,(string)($v['token_slots'][$field]??''),false);
        echo '</td><td>';input('token_'.$field,'Parameter',$v['tokens'][$field]??defaultTokens()[$field],'text',false);echo '</td></tr>';
    }
    echo '</table></div><p class="muted">Например: Ad ID → Token 3 → ad_id. Если перенесли Ad ID в Token 7, укажите Token 7 и Parameter именно этой строки. Отправку определяет Parameter; номер используется для сверки. Пустой Parameter и неуказанный номер отключают поле. v1: до 10 токенов, v2: до 30.</p></details>';
}
function mappingChecks(array $route,array $sent,array $received,string $version): array {
    $checks=[];foreach($route['tokens'] as $field=>$param){if($param==='')continue;$slot=$route['token_slots'][$field]??'';
        $canCheck=$version==='v2'&&$slot!=='';$actual=$canCheck?(string)($received['token_'.$slot]??''):'';
        $checks[$field]=['parameter'=>$param,'token'=>$slot?:'не указан','result'=>$canCheck?($actual===(string)($sent[$field]??'')?'совпадает':'не совпадает'):'проверьте в отчёте Binom','expected'=>$sent[$field]??'','actual'=>$actual];
    }return $checks;
}
function diagnose(string $id): array {
    $r=uiEntity($id,'route');$t=uiEntity($r['tracker'],'tracker');
    $p=['lead_id'=>'9000000000'.time(),'campaign_id'=>'900000001','adgroup_id'=>'900000002','ad_id'=>'900000003','form_id'=>'900000004','advertiser_id'=>'900000005'];
    foreach(['placement','campaign_name','adgroup_name','ad_name','adid_v2','adid_v2_name'] as $field)$p[$field]='test_'.$field;
    $test=trackerClick($t,$r,$p,setting('base_url'));$d=json_decode($test['response']['body'],true,512,JSON_BIGINT_AS_STRING);$tokens=[];
    if($t['version']==='v2'){foreach(($d['click_info']??[]) as $k=>$v)if(str_starts_with($k,'token_')&&$v!=='')$tokens[$k]=$v;}
    else {$tokens=is_array($d)?($d['campaign']['tokens']??[]):[];}
    $out=['created_at'=>gmdate('c'),'ok'=>$test['ok'],'click_id'=>$test['click_id'],'http_code'=>$test['response']['code'],'traffic_source'=>$d['click_info']['traffic_source_name']??'','tokens'=>$tokens,'sent_values'=>$p,'message'=>$test['ok']?'Клик создан. ПП не вызывалась. Сверьте метки ниже.':'Клик не подтверждён. Проверьте URL, ключ и кампанию. ПП не вызывалась.'];
    $out['mapping_checks']=mappingChecks($r,$p,$tokens,$t['version']);
    opsRecheck();$r['diagnostic']=$out;saveEntity($id,'route',$r);audit('test_click',$id);return $out;
}
function routeCopyName(string $name,array $existing): string {
    $base=preg_replace('/ copy[1-9][0-9]*$/u','',$name);
    while(strlen($base)>230)$base=preg_replace('/.$/us','',$base);
    $last=0;foreach($existing as $value)if(preg_match('/^'.preg_quote($base,'/').' copy([1-9][0-9]*)$/u',$value,$m))$last=max($last,(int)$m[1]);
    if($last>=PHP_INT_MAX-1)throw new InvalidArgumentException('Слишком много копий');
    return $base.' copy'.($last+1);
}
function routeCopyButton(string $id,string $name): string {
    return '<form method="post" class="copy-route-form">'.csrf().'<input type="hidden" name="op" value="duplicate"><input type="hidden" name="id" value="'.h($id).'"><button type="submit" class="settings-link" aria-label="Дублировать '.h($name).'" title="Дублировать">'.uiIcon('copy').'</button></form>';
}
function mutate(): void {
    $me=requireUser();$op=$_POST['op']??'';
    if(opsMutation($op))return;
    if(!empty($me['sso_migration'])&&$op!=='logout')throw new InvalidArgumentException('Сначала свяжите аккаунт с OpsVault');
    if(in_array($op,['user_save','script_notice_publish','script_notice_withdraw','script_notice_ack'],true)){
        db()->exec('BEGIN IMMEDIATE');try{accountMutation($op);opsRecheck();db()->exec('COMMIT');}catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}return;
    }
    if(accountMutation($op))return;
    if($op==='manual_import_xlsx')manualImportMutation();
    if(googleMutation($op)||tiktokMutation($op,$me))return;
    if($op==='postback_provider'){
        $id=required($_POST,'id',80);uiEntity($id,'partner');$provider=required($_POST,'postback_provider',30);
        if(!isset(postbackProviders()[$provider]))throw new InvalidArgumentException('Неизвестная партнёрка');
        setting('postback_provider_'.$id,$provider);audit('postback_provider_'.$provider,$id);return;
    }
    if($op==='logout'){endPanelSession();redirect('?');}
    if($op==='archive_route'||$op==='restore_route'){
        $id=required($_POST,'id',80);
        setRouteArchived($id,$op==='archive_route');
        redirect($op==='archive_route'?'?page=route&archive=1':'?page=route&edit='.rawurlencode($id));
    }
    if($op==='delete_route'){
        if(($_POST['confirm_delete']??'')!=='yes')throw new InvalidArgumentException('Подтвердите удаление связки');
        deleteRoute(required($_POST,'id',80));redirect('?page=route');
    }
    if($op==='diagnose'){diagnose(required($_POST,'id'));return;}
    if($op==='save'){
        $kind=required($_POST,'kind');if(!in_array($kind,['tracker','partner','route'],true))throw new InvalidArgumentException('Invalid type');
        $id=clean($_POST['id']??'',80);$old=$id?uiEntity($id,$kind):[];
        $owner=$id?ownerOf($id):(isAdmin()?clean($_POST['owner']??$me['id'],80):$me['id']);validOwner($owner);
        if(isset($_POST['owner'])&&$_POST['owner']!==$owner)throw new InvalidArgumentException('Недопустимый владелец');
        $id=$id?:$kind.'_'.bin2hex(random_bytes(6));$v=['name'=>required($_POST,'name')];
        if($kind==='tracker'){
            $v['version']=required($_POST,'version');if(!in_array($v['version'],['v1','v2']))throw new InvalidArgumentException('Invalid version');
            $v['click_url']=publicUrl(required($_POST,'click_url',1500));if(parse_url($v['click_url'],PHP_URL_QUERY))throw new InvalidArgumentException('Click URL укажите без параметров');
            $v['api_key']=clean($_POST['api_key']??'',500)?:($old['api_key']??'');if(!$v['api_key'])throw new InvalidArgumentException('Введите API key');
        }elseif($kind==='partner'){$v['type']=clean($_POST['type']??($old['type']??'lemonad'));if(!isset(postbackProviders()[$v['type']]))throw new InvalidArgumentException('Неизвестная партнёрка');if($old&&$v['type']!==($old['type']??'lemonad'))throw new InvalidArgumentException('Для другой ПП создайте новую запись аккаунта');$v['account_type']=partnerAccountType(['type'=>$v['type'],'account_type'=>clean($_POST['account_type']??($old['account_type']??'webmaster'))]);$v['token']=clean($_POST['token']??'',500)?:($old['token']??'');if(!$v['token'])throw new InvalidArgumentException('Введите токен ПП');if($v['type']==='aff1')aff1ValidateToken($v['token']);}
        else {
            $v['buyer']=buyerLogin($owner);$v['dedupe_buyer']=$old['dedupe_buyer']??$old['buyer']??$v['buyer'];
            $v['tracker']=required($_POST,'tracker');$v['partner']=required($_POST,'partner');$t=uiEntity($v['tracker'],'tracker');uiEntity($v['partner'],'partner');
            if(ownerOf($v['tracker'])!==$owner||ownerOf($v['partner'])!==$owner)throw new InvalidArgumentException('Связка, трекер и аккаунт ПП должны принадлежать одному пользователю');
            $pp=uiEntity($v['partner'],'partner');$partnerType=$pp['type']??'lemonad';
            $v['campaign_key']=required($_POST,'campaign_key');$v['offer_id']=$partnerType==='aff1'?'':required($_POST,'offer_id');$v['active']=isset($_POST['active']);$v['partner_meta_mode']=clean($_POST['partner_meta_mode']??($old['partner_meta_mode']??'legacy'));if(!in_array($v['partner_meta_mode'],['legacy','ids','all','tiktok_ids'],true))throw new InvalidArgumentException('Некорректный режим меток ПП');
            foreach(['flow_id','country','currency'] as $field)$v[$field]=clean($_POST[$field]??($old[$field]??''),40);
            if($partnerType==='aff1'){
                foreach(['aff1_target','aff1_flow','aff1_country'] as $field)$v[$field]=clean($_POST[$field]??($old[$field]??''),40);
                $v['aff1_country']=strtoupper($v['aff1_country']);
                aff1Fields($v);
            }elseif($partnerType!=='lemonad'){foreach(partnerRouteFields($pp) as $field)if(!preg_match('/^[1-9][0-9]*$/D',$v[$field]))throw new InvalidArgumentException('Укажите числовые ID оффера и потока');foreach(['country'=>2,'currency'=>3] as $field=>$len){$v[$field]=strtoupper($v[$field]);if($v[$field]!==''&&!preg_match('/^[A-Z]{'.$len.'}$/D',$v[$field]))throw new InvalidArgumentException('Некорректный '.$field);}}
            $v['partner_ip_mode']=in_array($partnerType,['lemonad','aff1'],true)?'client':clean($_POST['partner_ip_mode']??($old['partner_ip_mode']??'client'));if(!in_array($v['partner_ip_mode'],['client','country_random'],true))throw new InvalidArgumentException('Некорректный режим IP');if(($pp['type']??'lemonad')==='lemonad')$v['partner_ip_mode']='client';if($v['partner_ip_mode']==='country_random'){if(empty(countryIpData()['countries'][$v['country']]))throw new InvalidArgumentException('Выберите страну для генерации IP');}
            if(in_array($partnerType,['lemonad','aff1'],true))foreach(['flow_id','country','currency'] as $field)$v[$field]='';
            if(partnerAccountType($pp)==='agency')$v['flow_id']='';
            $v['secret']=$old['secret']??bin2hex(random_bytes(32));[$v['tokens'],$v['token_slots']]=parseMapping($_POST,$t['version']);
        }
        saveEntity($id,$kind,$v);sql('UPDATE entities SET owner=? WHERE id=?',[$owner,$id]);audit('save_'.$kind,$id);redirect('?page='.$kind.($kind==='route'?'&edit='.$id:''));
    }
    if($op==='duplicate'){
        $id=required($_POST,'id');db()->exec('BEGIN IMMEDIATE');
        try{$r=uiEntity($id,'route');$owner=ownerOf($id);$names=[];foreach(sql('SELECT data FROM entities WHERE kind=? AND owner=?',['route',$owner]) as $row)$names[]=unseal($row['data'])['name'];
            $r['name']=routeCopyName($r['name'],$names);$r['secret']=bin2hex(random_bytes(32));$new='route_'.bin2hex(random_bytes(6));saveEntity($new,'route',$r);sql('UPDATE entities SET owner=? WHERE id=?',[$owner,$new]);audit('duplicate_route',$new);opsRecheck();db()->exec('COMMIT');
        }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}redirect('?page=route&edit='.$new);
    }
    if($op==='rotate'){$id=required($_POST,'id');$r=uiEntity($id,'route');$r['secret']=bin2hex(random_bytes(32));saveEntity($id,'route',$r);audit('rotate_secret',$id);return;}
    if($op==='reconcile'){
        $id=required($_POST,'id',64);uiLead($id);$lock=fopen(home().'/lead-'.$id.'.lock','c');if(!flock($lock,LOCK_EX|LOCK_NB))throw new InvalidArgumentException('Лид сейчас обрабатывается');
        try{$l=uiLead($id);if(!$l||!in_array($l['state'],['binom_review','partner_review']))throw new InvalidArgumentException('Недоступно для этого статуса');if(($_POST['verified']??'')!=='yes')throw new InvalidArgumentException('Нужна сверка в трекере/ПП');
            $action=required($_POST,'decision');$ref=clean($_POST['reference']??'',200);
            if($action==='sent'){if(!$l['click_id']||!$ref)throw new InvalidArgumentException('Нужны clickid и номер принятой заявки');stage($id,'sent',['partner_id'=>$ref,'message'=>'Приём подтверждён администратором']);}
            elseif($action==='resume'){if(!preg_match('/^[A-Za-z0-9_-]{1,200}$/D',$ref))throw new InvalidArgumentException('Введите проверенный clickid');stage($id,'click_ready',['click_id'=>$ref,'message'=>'Администратор подтвердил отсутствие заявки в ПП']);}
            elseif($action==='requeue'){if($l['state']!=='binom_review')throw new InvalidArgumentException('Повтор клика недоступен после вызова ПП');stage($id,'queued',['message'=>'Администратор подтвердил отсутствие клика и заявки']);}
            else throw new InvalidArgumentException('Invalid decision');audit('reconcile_'.$action,$id);
        }finally{flock($lock,LOCK_UN);fclose($lock);}return;
    }
    throw new InvalidArgumentException('Unknown operation');
}
function connectionGuide(?array $conf=null,bool $showGoogle=true): void {
    if($conf!==null){if($showGoogle)googleRouteControls($conf['ROUTE_ID']);echo '<details><summary>Прежний способ через Apps Script</summary>';}
    echo '<p><strong>Form ID необязателен.</strong> Можно не сопоставлять его в TikTok и не добавлять отдельную текстовую колонку. Если точное значение приходит, мост сохранит его. Повреждённое или неоднозначное значение исключается с предупреждением и не блокирует отправку лида. Обязательный Lead ID по-прежнему должен сохраняться точно.</p>';
    echo '<p><strong>Apps Script 1.14.1:</strong> повреждённый или неоднозначный Form ID не блокирует отправку: поле исключается из заявки, Lead ID выделяется красным, причина сохраняется в колонке <code>Bridge Warning</code>. Точный Form ID передаётся как прежде. Значения и числовые форматы исходных ячеек не меняются. Красный Lead ID означает предупреждение о Form ID, а результат доставки смотрите в <code>Webhook_Status</code>: SENT — приём ПП, не апрув. Обновите скрипт во всех таблицах и выполните «Подготовить и проверить». Старые REVIEW автоматически не отправляются: после проверки задайте RETRY только нужным строкам. Округлённый Lead ID по-прежнему блокирует отправку.</p>';
    $headers="Lead ID\tName\tPhone\tCampaign ID\tAd Group ID\tAd ID\tAdvertiser ID\tPlacement\tCampaign Name\tAd Group Name\tAd Name\tADID_V2\tADID_V2_NAME";
    echo '<h2>Подключение таблицы</h2><h3>1. Создайте таблицу и добавьте шапку</h3><p>Создайте Google-таблицу или новый лист для этой кампании. Скопируйте шапку ниже и вставьте в ячейку A1: названия распределятся по столбцам.</p><pre id="sheet-headers">'.h($headers).'</pre><button type="button" class="secondary" data-copy="sheet-headers">Скопировать шапку</button><p>Обязательные колонки — <code>Lead ID</code> и <code>Phone</code>. <code>Name</code> — имя; остальные колонки — рекламные метки. Порядок столбцов можно менять, названия должны совпадать. Вместо Lead ID поддерживается TikTok Lead ID.</p><p>Проверьте новую запись штатного экспорта TikTok: ID и телефон должны сохраняться точными строками. Если экспорт уже сохраняет их правильно, оставьте формат исходных столбцов без изменений. Настройте интеграцию TikTok на запись данных в соответствующие колонки. Дополнительные метки: Placement, Campaign Name, Ad Group Name, Ad Name, ADID_V2 и ADID_V2_NAME. Последние два поля самостоятельные и не копируются из Ad ID/Ad Name. Скрипт передаёт только полученные значения: добавление пустой колонки не заставит TikTok заполнять её. Служебные колонки статусов скрипт добавит сам. Актуальный скрипт не меняет форматы исходных столбцов, не переписывает данные TikTok и не добавляет запас строк. «Подготовить и проверить» добавляет только недостающие служебные заголовки. Открытие таблицы добавляет только меню. Перед подключением экспорта выполните «Подготовить и проверить». Ручной Form ID не нужен. Если источник передал ID уже числом, точность после записи не восстановить: получите исходное значение из TikTok; подстановка отображаемого числа не исправляет ID.</p>';
    echo '<h3>Разные кампании на разных листах</h3><p>Одна Google-таблица может содержать несколько листов для разных кампаний Binom. Для каждой кампании создайте свою связку в мосте: можно выбрать тот же оффер и аккаунт партнёрки, но другой ключ кампании. У каждого листа будет свой JSON, а <strong>Apps Script и минутный триггер — общие</strong>.</p><p>Создайте новый лист или продублируйте пустой шаблон с шапкой. Не копируйте старые лиды, квитанции и статусы. Выберите нужный лист, откройте <strong>Lead Bridge → Настроить</strong> и вставьте JSON его связки. Затем выполните <strong>Подготовить и проверить</strong> на этом листе. Повторите для каждой кампании. Новая копия листа не отправляет лиды до отдельного подключения.</p><p>В TikTok Lead export у каждой формы выберите её лист. Для обратной передачи статусов подключите соответствующий лист в Signal postback. В меню <strong>Lead Bridge → Подключённые листы</strong> можно проверить, какая связка назначена каждому листу. Переименование и перемещение листа настройки не меняют. Для смены кампании на листе с историей создайте новый пустой лист.</p>';
    echo '<p><strong>Обновление старого скрипта:</strong> замените код один раз для всей таблицы. Существующий триггер сохраните. Откройте «Подключённые листы»: ранее обработанные листы сохранят прежнюю связку, а новые и ранее не обработанные подключите через «Настроить». Выполните «Подготовить и проверить» на каждом подключённом листе.</p>';
    echo '<h3>2. Установите скрипт в Apps Script</h3><div class="actions"><button type="button" data-copy="apps-script">Скопировать скрипт</button><a class="button secondary" data-download href="?page=setup&amp;download=script">Скачать LeadBridge.gs</a></div><textarea id="apps-script" hidden>'.h(base64_decode('__SCRIPT_BASE64__')).'</textarea><p>В таблице откройте <strong>Расширения → Apps Script</strong>. В файле <strong>Код.gs / Code.gs</strong> замените стандартный код скопированным скриптом и сохраните. Если скачали файл, откройте его как текст и вставьте содержимое в редактор. Вернитесь в таблицу и обновите страницу — появится меню <strong>Lead Bridge</strong>.</p>';
    echo '<h3>3. Подключите связку через JSON</h3>';
    if($conf){echo '<pre id="bridge-json">'.h(json_encode($conf,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)).'</pre><button type="button" data-copy="bridge-json">Скопировать JSON</button><p class="muted">JSON содержит секрет отправки этой связки. Передавайте его только тем, кто подключает её таблицу.</p>';}
    else{echo '<p>Откройте <a href="?page=route">Связки</a> → нужная связка → «Подключение таблицы» и нажмите <strong>Скопировать JSON</strong>. У каждой связки свой JSON.</p>';}
    echo '<p>В самой Google-таблице <strong>выберите нужный лист</strong>, откройте <strong>Lead Bridge → Настроить</strong>, вставьте JSON целиком в появившееся окно и нажмите OK. JSON вводится в это окно, а не в код Apps Script.</p><h3>4. Проверьте подключение и включите отправку</h3><p>Откройте <strong>Lead Bridge → Подготовить и проверить</strong> и предоставьте разрешения Google, если появится запрос. Скрипт проверит подключение выбранного листа и добавит его служебные колонки. Убедитесь, что связка активна.</p><p>Перед включением удалите старые триггеры отправки этой таблицы, включая триггеры другого владельца. Затем выберите <strong>Lead Bridge → Включить отправку раз в минуту</strong>. Будет создан один минутный триггер текущего аккаунта для всех подключённых листов. Дополнительные триггеры для новых листов не нужны. Строки со статусом SENT повторно не отправляются.</p><p id="copy-status" role="status" aria-live="polite"></p>';
    if($conf!==null)echo '</details>';
}
function buyerManual(): void {
    echo <<<'HTML'
<button type="button" id="help-open" class="help-fab" aria-label="Открыть руководство баера" aria-haspopup="dialog" aria-controls="buyer-help" title="Руководство баера">?</button>
<dialog id="buyer-help" aria-labelledby="help-title">
  <div class="help-header"><div><h2 id="help-title">Руководство баера</h2><span class="muted">От подключения трекера до первого лида</span></div><button type="button" id="help-close" class="secondary" aria-label="Закрыть руководство" autofocus>✕</button></div>
  <div class="help-content">
    <fieldset class="help-modes"><legend>Источник лидов</legend>
      <label><input type="radio" name="help-source" value="sheets" aria-controls="help-sheets" checked> Google Sheets</label>
      <label><input type="radio" name="help-source" value="api" aria-controls="help-api"> TikTok API</label>
    </fieldset>
    <section id="help-sheets">
HTML;
    googleBuyerSteps();echo '<details><summary>Подробные настройки, ошибки и прежний способ</summary>';googleManual();
    echo <<<'HTML'
    <h3>Вход через OpsVault</h3><p>«Войти через OpsVault» использует активную сессию портала в этом браузере. При истечении сессии панель автоматически открывает OpsVault и запрашивает вход; после авторизации вы вернётесь в свой аккаунт. Новому пользователю с выданным доступом Lead Bridge локальная регистрация не нужна: при включённом создании аккаунтов достаточно нажать «Войти через OpsVault». Мост создаст отдельный аккаунт и сохранит его реквизиты в хранилище OpsVault. Повторный вход, в том числе после переименования в OpsVault, открывает тот же аккаунт. Если создание выключено, обратитесь к администратору Lead Bridge. Для первого подключения существующего аккаунта войдите по отдельному паролю Lead Bridge, откройте Настройки → «Связать OpsVault», проверьте текущий пароль, согласитесь сохранить реквизиты и подтвердите оба аккаунта. ID и данные сохраняются. После связи оба способа входа требуют разрешения OpsVault. Отдельный пароль доступен в его хранилище и не меняется отдельно в мосте. Проверка разрешений кешируется не более чем на 60 секунд; изменения требуют свежей проверки. При недоступности провайдера действия закрываются. «Выйти» закрывает только мост; общий OIDC-выход закрывает OpsVault на этом устройстве. Фоновые задачи требуют активного аккаунта владельца связки.</p>
    <p>Настройте трекер и аккаунт Lemonad один раз. Для каждой кампании создайте связку. Её можно подключить к отдельной таблице или отдельному листу общей таблицы. Логин для входа выдаёт администратор; Buyer ID определяется автоматически по владельцу связки.</p>
    <h3>1. Добавьте трекер</h3>
    <p>Откройте <a href="?page=tracker">Трекеры</a> → Добавить. Укажите название, версию Binom, полный Click URL и API key.</p>
    <ul><li><strong>Binom v1:</strong> ключ находится в <strong>Settings → API</strong>. Click URL возьмите из Settings → Tracking links → Click URL. Удалите всё начиная с <code>?</code>: например, <code>https://tracker.com/abc.php?lp=1</code> → <code>https://tracker.com/abc.php</code>. Если файл переименован, сохраните его настоящее имя.</li>
    <li><strong>Binom v2:</strong> откройте <strong>Settings → Click API</strong>. В показанном PHP-коде найдите <code>API_KEY</code> и <code>TRACKER_URL_TEMPLATE</code>. Вставьте их значения без кавычек; адрес обычно заканчивается на <code>/click</code>. Нужен ключ из Click API; раздел Public API / пользовательский API предназначен для других операций.</li></ul>
    <p>В поле ключа вставляйте только значение, без <code>&amp;api_key=</code>. Сохраните трекер. <a href="https://docs.binom.org/click-api.php" target="_blank" rel="noopener noreferrer">Документация Binom v1</a> · <a href="https://docs.binom.org/click-api-v2.php" target="_blank" rel="noopener noreferrer">Binom v2</a>.</p>
    <h3>2. Подключите аккаунт партнёрки</h3>
    <p>Откройте <a href="?page=partner">Партнёрки</a> → Добавить. Укажите понятное название аккаунта и <strong>Webmaster token</strong> из профиля Lemonad. Это токен аккаунта, а не ID оффера. Сохраните. Используйте эту же запись партнёрки во всех своих связках данного аккаунта.</p>
    <p><a href="https://docs.limonad.com/doc/en-webmaster-token" target="_blank" rel="noopener noreferrer">Где взять токен Lemonad</a>.</p>
    <p>Для Skylead/Cashfactories/Offerstore выберите сеть в поле «Партнёрка для отправки», вставьте API-токен из профиля и попросите менеджера активировать API. Выберите тип аккаунта: Вебмастер или Агентство. В связке укажите числовой ID оффера, страну и валюту. ID потока нужен только вебмастеру; для агентства идентификатор заявки создаётся автоматически. В связке выберите режим IP: реальный из Client IP или согласованный с ПП случайный IP страны при отсутствии реального. Для генерации обязательно выберите страну; адрес фиксируется один раз и виден в карточке лида. Действующие заявки не изменяются. <a href="https://my.skylead.biz/help/api.php#push" target="_blank" rel="noopener noreferrer">API Skylead</a> · <a href="https://cashfactories.com/help/api.en.php#push" target="_blank" rel="noopener noreferrer">API Cashfactories</a> · <a href="https://offer.store/help/api.php" target="_blank" rel="noopener noreferrer">API Offerstore</a>.</p>
    <p>Поле utm_source=tiktok передаётся в Skylead, Cashfactories и Offerstore. По умолчанию в партнёрки передаются обезличенные метки. Для Lemonad в параметрах связки можно выбрать исходные ID кампании, объявления, группы и кабинета с меткой Iform. Названия кампаний/групп/объявлений, placement, Form ID, sub1–sub5 и домен моста не передаются; прежний режим Lemonad «Все метки» передаёт только обезличенные ID без JSON. Контакты, настройки оффера и clickid Binom сохраняются. Агентский extu совместим с прежними заявками. Исходные метки сохраняются в мосте и Binom. Правило действует также для ещё не отправленных заявок со старыми snapshots; сами snapshots не меняются. Уже отправленные данные в истории ПП остаются.</p>
    <p>Проверьте названия потоков и офферов в кабинете ПП, ссылки постбэков и доступ ПП к Binom/таблицам. Lead Form можно предположить по профилю заявок, времени поступления, IP или публичной информации о сервисе; обезличивание меток не гарантирует скрытие способа сбора. Не добавляйте рекламные метки в ссылки постбэков ПП.</p>
    <h3>3. Добавьте постбэк в партнёрке</h3>
    <p>Выберите формат своей сети в карточке партнёрки и следуйте инструкции под ссылкой. Для агентства Skylead/Cashfactories/Offerstore статусы автоматически читаются через API; оставьте постбэк на Binom. Для вебмастера отметьте все пять статусов; постбэк потока имеет приоритет над глобальным. Существующую доставку конверсий в Binom нужно сохранить отдельно.</p>
    <p>В сохранённой партнёрке найдите «Статусы ПП → таблица → TikTok» и нажмите <strong>Скопировать URL постбэка</strong>. В Lemonad откройте <strong>Профиль → Global postback and API → Add postback</strong>, вставьте ссылку целиком и включите все пять статусов:</p>
    <div class="scroll"><table><tr><th>Статус Lemonad</th><th>Значение</th></tr><tr><td>Новый лид</td><td>new</td></tr><tr><td>Подтверждён</td><td>approved</td></tr><tr><td>Отклонён</td><td>rejected</td></tr><tr><td>Треш</td><td>trash</td></tr><tr><td>Оплачен</td><td>paid</td></tr></table></div>
    <p>Эта ссылка работает для всех связок, использующих выбранную запись партнёрки. Постбэки по лидам, которых нет в мосте, игнорируются. Сохраните существующий постбэк <strong>Lemonad → Binom</strong>: он нужен для зачёта конверсий в трекере. Постбэк на мост обновляет статусы в таблице. <a href="https://docs.limonad.com/doc/en-postback" target="_blank" rel="noopener noreferrer">Инструкция Lemonad</a>.</p>
    <h3>4. Создайте связку</h3>
    <p>В Binom подготовьте кампанию и выберите нужный Traffic Source. В мосте откройте <a href="?page=route">Связки</a> → Добавить, выберите трекер и партнёрку. Вставьте <strong>ключ кампании Binom</strong> — значение параметра <code>key</code> в ссылке кампании — и <strong>API Offer ID Lemonad</strong> из настроек интеграции оффера или полученный у менеджера. Число в названии оффера не заменяет API Offer ID.</p>
    <p>Раскройте «Сопоставление меток с Binom» и укажите точные названия <strong>Parameter</strong> из Traffic Source для Campaign ID, Ad Group ID, Ad ID и Lead ID. Порядок токенов может быть любым. Placeholder и Name сюда не копируются. Сохраните связку и включите «Связка активна», когда она готова к отправке.</p>
    <p>При необходимости раскройте «Проверка трекера»: кнопка создаст один технический клик, но не отправит заявку в ПП.</p>
    <p>Для AFF1 создайте аккаунт в «Партнёрки», укажите API-ключ и выберите его в связке. Укажите хеш цели или потока из вкладки API в AFF1. Код страны возьмите из настроек цели. Статусы загружаются в Bridge по API и синхронизируются с подключённым листом.</p>
    <h3>5. Подключите Google-таблицу</h3><p>Откройте «Подключение», подключите Google и выберите таблицу, лист и связку. Нажмите «Подготовить подключение». Служебные колонки появятся автоматически; отправка останется на паузе.</p><details><summary>Прежний способ через Apps Script</summary>
    <p>Form ID необязателен. Его можно не подключать в TikTok. Точное значение сохраняется, повреждённое исключается с предупреждением без блокировки лида. Отдельная текстовая колонка для подключения не требуется.</p>
    <ol><li>В карточке связки найдите «Подключение таблицы». Создайте таблицу, скопируйте шапку и вставьте в A1. Обязательны <code>Lead ID</code> (либо <code>TikTok Lead ID</code>) и <code>Phone</code>; имя — <code>Name</code>. Метки — <code>Campaign ID</code>, <code>Ad Group ID</code>, <code>Ad ID</code>, <code>Advertiser ID</code>, <code>Form ID text</code>.</li>
      <li>Проверьте, что ID поступают точными текстовыми строками, а телефон содержит код страны. Если штатный экспорт уже сохраняет ID правильно, оставьте форматы исходных столбцов без изменений.</li>
    <li>Нажмите «Скопировать скрипт» или скачайте LeadBridge.gs. В таблице откройте <strong>Расширения → Apps Script</strong>, вставьте код в Code.gs / Код.gs и сохраните. Обновите страницу таблицы.</li>
    <li>Скопируйте JSON из этой связки. В самой таблице выберите лист этой кампании, откройте <strong>Lead Bridge → Настроить</strong> и вставьте JSON в окно. Его не нужно вставлять в исходный код.</li>
    <li>Выполните <strong>Lead Bridge → Подготовить и проверить</strong>, предоставьте запрошенные разрешения Google. Скрипт добавит служебные колонки и проверит подключение.</li></ol>
    <p>Для каждой кампании можно создать свой лист в одной таблице и подключить его JSON соответствующей связки. Оффер может быть одинаковым. Дублируйте только пустой шаблон с шапкой; новый лист настройте отдельно. Apps Script и триггер общие, настройки и статусы отдельные. Меню «Подключённые листы» показывает назначенные связки.</p>
    <p>В Apps Script 1.14.1 повреждённый или неоднозначный Form ID исключается из заявки и не блокирует отправку. Lead ID выделяется красным, причина остаётся в колонке <code>Bridge Warning</code>; результат доставки смотрите в <code>Webhook_Status</code>. Точный Form ID сохраняется. Округлённый обязательный Lead ID по-прежнему блокирует отправку. После обновления выполните «Подготовить и проверить». Старые REVIEW автоматически не отправляются: проверьте причину и задайте RETRY только нужным строкам.</p>
    </details><h3>6. Подключите форму TikTok и включите отправку</h3>
    <p>В TikTok Leads Center откройте Connect CRM → Google Sheets. В <strong>Lead export</strong> выберите нужную форму, таблицу и лист; сопоставьте поля формы с колонками. В поле Lead ID должен попадать исходный ID лида TikTok.</p>
    <p>Отключите прежние триггеры отправки этой таблицы, включая триггеры другого владельца. Для автоматического подключения включите отправку в карточке листа в Lead Bridge. Если используете прежний способ через Apps Script, включайте его минутный триггер только при отключённой серверной синхронизации этого листа.</p>
    <p>Для обратных статусов настройте <strong>Signal postback</strong>: Lead status → <code>TikTok Lead Status</code>, TikTok lead ID → колонка с исходным ID TikTok. В Events Manager сопоставьте значения статусов с подходящими этапами воронки. Binom Click ID не является TikTok Click ID. <a href="https://ads.tiktok.com/resources/help/article/how-to-set-up-one-click-crm-integration-for-google-sheets?lang=en" target="_blank" rel="noopener noreferrer">Инструкция TikTok</a>.</p>
    <h3>7. Проверьте цепочку на тестовом лиде</h3>
    <p>Отправьте тест из TikTok и проверьте строку в таблице, <a href="?page=leads">журнал лидов</a>, клик в Binom и заявку в ПП. Тест действительно отправляется в партнёрку. После постбэка Lemonad и очередной синхронизации должен заполниться TikTok Lead Status. В предпросмотре формы рекламные метки могут отсутствовать.</p>
    <ul><li><strong>QUEUED</strong> — заявка сохранена, ожидает обработки.</li><li><strong>SENT</strong> — ПП подтвердила приём. Это ещё не апрув.</li><li><strong>REVIEW</strong> — нужна сверка ошибки в журнале; не создавайте новую строку с другим ID для повторной отправки.</li><li><strong>RETRY</strong> — повторная проверка с тем же Lead ID; при сохранённой квитанции проверяется уже существующая заявка.</li></ul>
    <p>Если TikTok Lead Status пустой — проверьте доставку постбэка на мост и состояние синхронизации листа. Строки SENT получают статусы ПП без повторной отправки заявки. Для старых лидов запросите повтор постбэка в ПП. Если заявка есть в ПП, а конверсии нет в Binom — проверьте отдельный постбэк ПП → Binom.</p>
    </details>
    </section>
    <section id="help-api" hidden>
      <h3>Подготовьте связку</h3>
      <p>В «Трекеры» сохраните Click URL и API key Binom. В «Партнёрки» подключите аккаунт и настройте постбэк по инструкции в его карточке. В «Связки» укажите название, трекер, партнёрку, ключ кампании Binom и API ID оффера. Отметьте «Связка активна» и сохраните. Для прямого источника таблица и Apps Script не нужны.</p>
      <p>Для AFF1 в «Партнёрки» укажите API-ключ. В связке заполните хеш цели или потока из вкладки API в AFF1. Код страны возьмите из настроек цели. AFF1 принимает лиды из форм без Client IP. Статусы доступны в журнале лидов.</p>
      <h3>Подключите кабинеты и формы</h3>
      <ol>
        <li>Администратор сохраняет App ID и App Secret в «Настройки → Приложение TikTok». В разделе «TikTok» нажмите «Подключить TikTok» и подтвердите доступ к кабинетам.</li>
        <li>Выберите кабинет, введите точный Form ID и нажмите «Проверить Form ID». Мост покажет доступность и ключи полей формы.</li>
      </ol>
      <h3>Одна форма на несколько кабинетов</h3>
      <ol>
        <li>В TikTok Business Center откройте «Assets → Forms». Выберите форму или создайте её через «Add forms». В «View details → Link accounts → Advertiser accounts» добавьте нужные кабинеты и скопируйте Form ID.</li>
        <li>В Lead Bridge откройте «TikTok → Приём заявок через TikTok API → Подключить общую форму». Вставьте Form ID, выберите общую связку и БЦ. Отметьте нужные кабинеты или нажмите «Выбрать все показанные». Для отдельного кабинета можно выбрать другую связку в его строке.</li>
        <li>Нажмите «Проверить и подготовить». Мост подберёт библиотеки и проверит поля для новых источников. По каждому кабинету вы увидите выбранную связку и результат проверки повтора Lead ID. Проверка маршрута проходит без постановки лидов в очередь.</li>
        <li>Нажмите «Включить приём для готовых кабинетов». Если библиотека не определилась однозначно или поля отличаются от стандартных, подготовьте этот кабинет отдельно через «Подготовить источник TikTok».</li>
        <li>Bridge периодически сверяет активные источники с выгрузкой TikTok API и проверяет найденные Lead ID перед отправкой. Результат отправки виден в «Журнале лидов».</li>
      </ol>
      <h3>Проверьте первый реальный лид</h3>
      <p>Проверьте первую заявку в «Журнале лидов». Если она есть в TikTok Leads Center, но её нет в Lead Bridge, передайте администратору Lead ID, Form ID, ID кабинета и время создания. По журналу доставки администратор сверит вебхук, ответ TikTok API и постановку в очередь.</p>
      <h3>Архив связок и обзор</h3>
      <p>Откройте выключенную связку и выберите «В архив». Google Sheets и TikTok для этой связки будут на паузе, история останется в журнале. Чтобы вернуть связку, откройте «Связки → Архив связок» и нажмите «Восстановить связку». Для запуска отдельно включите связку и нужные источники.</p>
      <p>В «Обзоре» следите за очередью, проверками и объёмом по источникам. Цифры за выбранный период ведут в журнал с теми же фильтрами.</p>
      <h3>Подключения отдельной связки</h3>
      <p>Откройте название в разделе «Связки» или в таблице «Подключения по связкам» на странице TikTok. В карточке связки найдите кабинет по названию или Form ID и нажмите «Открыть». Там видны последние уведомления и кнопки управления приёмом.</p>
      <h3>Включите приём из рабочей формы</h3>
      <ol>
        <li>В карточке связки нажмите «Подключить форму к этой связке». Откроется «TikTok → Приём заявок через TikTok API». Выберите кабинет, укажите Form ID и сверьте связку. Для общей формы укажите ID библиотеки этого кабинета.</li>
        <li>Для стандартной формы оставьте ключи <code>name</code> и <code>phone_number</code>. Если вы переименовали поля в настройках формы, укажите их ключи из отчёта TikTok. Нажмите «Подготовить приём».</li>
        <li>Откройте источник и выберите «Включить приём и отправку». Когда TikTok подтвердит подписку, новые лиды будут проверяться через API и появляться в «Журнале лидов». Для источника видны последние уведомления и причины отказов.</li>
        <li>Для временной остановки нажмите «Приостановить приём». Лиды, уже переданные в рабочую очередь, продолжают обрабатываться.</li>
      </ol>
      <h3>Ручное закидывание</h3>
      <p>Откройте нужную активную связку и загрузите выгрузку TikTok XLSX в разделе «Ручное закидывание». Если в файле несколько форм, Bridge сам выберет форму, когда только одна из них привязана к этой связке в TikTok API. Если Bridge попросит Form ID, укажите нужный ID и загрузите файл ещё раз. Уже принятые Lead ID и тестовые строки будут пропущены. Результат отправки можно проверить в «Журнале лидов».</p>
      <h3>Переключайтесь между Business Center</h3>
      <p>В разделе TikTok откройте «Business Center» и нажмите «Обновить БЦ и кабинеты из TikTok». Выберите БЦ и нажмите «Показать кабинеты». Этот фильтр действует в списках форм и при настройке приёма. Свои группы можно собрать через «Добавить БЦ вручную».</p>
      <p>Для автозалива выберите БЦ и откройте «Формы с включённым приёмом». Нажмите «Скопировать Form ID» рядом с нужной связкой. Общая форма отображается одной строкой, даже когда приём включён в нескольких кабинетах.</p>
      <p>Если общая форма видна, но кабинет лида не подтверждён, откройте причину в карточке источника. Для проверки объявления TikTok может потребовать разрешение на чтение объявлений. Повтор одного Lead ID в прямом источнике и Google Sheets не отправляет заявку дважды.</p>
      <p>Обратный статус партнёрки виден в журнале. Из прямого источника мост пока не отправляет статусы обратно в TikTok.</p>
    </section>
    <h3>Мониторинг очереди</h3>
    <p>В «Обзор → Мониторинг очереди» видно, сколько лидов ждут приёма и отправки, сколько сверок уже пора выполнить и были ли ответы TikTok о лимитах за последние 30 минут. При ожидании от 5 минут или ограничении TikTok панель покажет предупреждение. Данные обновляются каждые 30 секунд в открытой вкладке.</p>
  </div>
</dialog>
HTML;
}
function panel(): void {
    startPanelSession();$_SESSION['csrf']??=bin2hex(random_bytes(24));
    migrateAccounts();opsSchema();$error='';$notice='';
    try{
        $endpoint=$_GET['opsvault']??'';
        if($endpoint!==''){
            if($_SERVER['REQUEST_METHOD']!=='GET')throw new OpsDenied('Некорректный метод входа');
            if($endpoint==='login')opsBegin(reauth:($_GET['reauth']??'')==='1');elseif($endpoint==='callback')opsCallback();else throw new OpsDenied('Неизвестный маршрут входа');
        }
        // Login replaces the old session; logout closes it. Neither needs its remote grant.
        $sessionAction=$_SERVER['REQUEST_METHOD']==='POST'&&in_array($_POST['op']??'',['login','logout'],true);
        $auth=!$sessionAction&&currentUser()!==null;
    }catch(OpsLoginRequired $e){unset($_SESSION['uid'],$_SESSION['ops']);redirect('?opsvault=login&reauth=1');}
    catch(OpsDenied $e){http_response_code(403);$error=$e->getMessage();$auth=false;}
    catch(Throwable $e){http_response_code(503);$error='OpsVault временно недоступен. Действия закрыты; попробуйте позже.';$auth=false;}
    if($_SERVER['REQUEST_METHOD']==='POST'){
        try {if(!hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??'')))throw new InvalidArgumentException('Сессия формы истекла. Обновите страницу');
            if(($_POST['op']??'')==='logout'){if(isset($_COOKIE['bridge_oidc'])&&is_string($_COOKIE['bridge_oidc']))sql('DELETE FROM sso_attempts WHERE browser=?',[hash('sha256',$_COOKIE['bridge_oidc'])]);opsBrowserCookie('',time()-3600);endPanelSession();redirect('?');}
            if(($_POST['op']??'')==='login'){
                $ip=$_SERVER['REMOTE_ADDR']??'unknown';$attempt=sql('SELECT * FROM attempts WHERE ip=?',[$ip])->fetch();if($attempt&&$attempt['n']>=10&&$attempt['until_at']>time())throw new InvalidArgumentException('Слишком много попыток. Подождите 15 минут');
                $login=strtolower(clean($_POST['login']??'',50));$user=sql('SELECT * FROM users WHERE login=?',[$login])->fetch();
                $passwordOk=password_verify((string)($_POST['password']??''),$user['password']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
                if(!$user||!$user['active']||!$passwordOk){$n=($attempt&&$attempt['until_at']>time())?$attempt['n']+1:1;sql('INSERT OR REPLACE INTO attempts VALUES(?,?,?)',[$ip,$n,time()+900]);throw new InvalidArgumentException('Неверный логин или пароль');}
                $ops=opsPasswordSession($user);
                sql('DELETE FROM attempts WHERE ip=?',[$ip]);session_regenerate_id(true);$_SESSION=['uid'=>$user['id'],'epoch'=>$user['epoch'],'csrf'=>bin2hex(random_bytes(24)),'ops'=>$ops];refreshPanelSession();audit('login');redirect('?');
            }
            if(!$auth)throw new InvalidArgumentException('Войдите в панель');mutate();$notice='Сохранено';
        }catch(OpsLoginRequired $e){unset($_SESSION['uid'],$_SESSION['ops']);redirect('?opsvault=login&reauth=1');}catch(OpsDenied $e){http_response_code(403);$error=$e->getMessage();$auth=false;}catch(OpsUnavailable $e){http_response_code(503);$error='OpsVault временно недоступен. Действие не выполнено.';$auth=false;}catch(InvalidArgumentException $e){$error=$e->getMessage();}catch(Throwable $e){$error='Не удалось выполнить действие';error_log('Bridge panel: '.get_class($e));}
    }
    if(($_GET['google']??'')==='sync_status'&&$_SERVER['REQUEST_METHOD']==='GET'){
        if(!$auth)jsonReply(['status'=>'unavailable'],http_response_code()>=400?http_response_code():401);
        jsonReply(['affected'=>googleSyncIssueCount(requireUser()['id'])]);
    }
    if(($_GET['monitor']??'')==='queue'&&$_SERVER['REQUEST_METHOD']==='GET'){
        header('Cache-Control: no-store');
        if(!$auth)jsonReply(['status'=>'unavailable'],http_response_code()>=400?http_response_code():401);
        $snapshot=queueMonitorSnapshot(requireUser());
        if($snapshot===null)jsonReply(['status'=>'unavailable'],503);
        jsonReply($snapshot);
    }
    if(($_GET['google']??'')==='finish'){
        if($auth){
            try{$target=googleFinish();$_SESSION['google_connected_notice']=true;redirect($target);}
            catch(InvalidArgumentException $e){$error=$e->getMessage();}
            catch(Throwable $e){googleTrace('oauth_finish_failed',googleTraceForState($_GET['state']??null),['type'=>get_class($e)]);$error='Не удалось завершить подключение Google. Попробуйте ещё раз.';}
        }elseif(!$error){googleTrace('oauth_session_missing',googleTraceForState($_GET['state']??null));$error='Сессия Lead Bridge истекла. Войдите и начните подключение Google заново.';}
        header('Referrer-Policy: no-referrer');
    }
    if($auth&&!empty($_SESSION['google_connected_notice'])){
        unset($_SESSION['google_connected_notice']);$notice='Google подключён. Теперь можно повторить создание или подключение таблицы.';
    }
    if(($_GET['tiktok']??'')==='finish'&&$_SERVER['REQUEST_METHOD']==='GET'){
        $diagnostic=null;
        $failure='';
        try{tiktokFinish(diagnostic:$diagnostic);}
        catch(InvalidArgumentException $e){$failure=$e->getMessage();}
        catch(Throwable $e){$failure='Не удалось завершить подключение TikTok.';}
        if($auth&&$diagnostic!==null){
            if($failure!=='')$diagnostic['error']=$failure;
            setting('tiktok_diagnostic_'.$_SESSION['uid'],json_encode($diagnostic,JSON_THROW_ON_ERROR));
        }elseif($failure!=='')$_SESSION['tiktok_flash']=['error'=>$failure];
        redirect('?page=tiktok');
    }
    if(($_GET['page']??'')==='tiktok'&&isset($_SESSION['tiktok_flash'])){
        $notice=$_SESSION['tiktok_flash']['notice']??$notice;
        $error=$_SESSION['tiktok_flash']['error']??$error;
        unset($_SESSION['tiktok_flash']);
    }
    if($auth)refreshPanelSession();
    $page=$_GET['page']??'overview';$titles=['overview'=>'Обзор','route'=>'Связки','tracker'=>'Трекеры','partner'=>'Партнёрки','leads'=>'Журнал лидов','setup'=>'Подключение','tiktok'=>'TikTok','settings'=>'Настройки'];
    if($auth&&!empty(currentUser()['sso_migration']))$page='settings';
    if($auth&&isAdmin())$titles['users']='Аккаунты';
    if($auth&&$page==='users'&&!isAdmin()){http_response_code(403);echo 'Доступ запрещён';return;}
    if(!isset($titles[$page]))$page='overview';
    if($auth){try{
        if(in_array($page,['tracker','partner','route'])&&!empty($_GET['edit']))uiEntity(clean($_GET['edit'],80),$page,$page==='route');
        if($page==='leads'&&!empty($_GET['id']))uiLead(clean($_GET['id'],64));
        if($page==='leads'&&!empty($_GET['route'])){
            $routeOwner=sql("SELECT owner FROM entities WHERE id=? AND kind='route'",[clean($_GET['route'],80)])->fetchColumn();
            if(!$routeOwner||(!isAdmin()&&$routeOwner!==requireUser()['id']))throw new InvalidArgumentException('Связка недоступна');
        }
        if($page==='setup'&&!empty($_GET['route'])){uiEntity(clean($_GET['route'],80),'route');if(ownerOf($_GET['route'])!==requireUser()['id'])throw new InvalidArgumentException('Подключение выполняет владелец связки');}
    }catch(InvalidArgumentException $e){http_response_code(404);echo 'Запись не найдена или недоступна';return;}}

    if($auth&&$page==='tiktok'&&($_GET['download']??'')==='simulation'){
        $report=tiktokLastSimulation(requireUser()['id']);
        if(!$report){http_response_code(404);return;}
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="leadbridge-tiktok-simulation.json"');
        echo json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        return;
    }
    if($auth&&$page==='setup'&&($_GET['download']??'')==='script'){header('Content-Type: text/plain; charset=utf-8');header('Content-Disposition: attachment; filename="LeadBridge.gs"');echo base64_decode('__SCRIPT_BASE64__');return;}
    ?><!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Lead Bridge · <?=h($titles[$page])?></title><?=uiFavicon()?><style>
    .help-modes{display:flex;gap:12px;border:0;padding:0;margin:0 0 16px}.help-modes label{display:flex;align-items:center;gap:7px;padding:8px 14px;border:1px solid #cdd7e3;border-radius:20px;margin:0;cursor:pointer}.help-modes label:has(input:checked){background:#e8efff;border-color:#7598f2}.help-modes input{width:auto;margin:0}
    [hidden]{display:none!important}#apps-script{min-height:260px}*{box-sizing:border-box}body{margin:0;background:#f5f7fa;color:#15223a;font:15px/1.55 system-ui,-apple-system,Segoe UI,sans-serif}a{color:#285ddd;text-decoration:none}aside{position:fixed;inset:0 auto 0 0;width:228px;background:#13243c;color:#fff;padding:30px 22px}.brand{font-size:23px;font-weight:750;letter-spacing:-.7px}.brand span{color:#70d8c5}.sub{color:#9eb0c8;font-size:12px;margin:3px 0 34px}nav a{display:block;padding:11px 14px;border-radius:9px;color:#bdc9d9;margin:5px 0}nav a.active{background:#254363;color:#fff}main{margin-left:228px;padding:36px 44px;max-width:1500px}h1{font-size:30px;letter-spacing:-.8px;margin:0 0 5px}h2{font-size:19px;margin:0 0 18px}.muted{color:#718096}.top{display:flex;justify-content:space-between;align-items:center;margin-bottom:28px}.card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:24px;margin-bottom:20px}.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}.stat strong{display:block;font-size:32px;margin:8px 0}.stat{margin-bottom:24px}label{display:block;font-size:13px;font-weight:600;margin-bottom:16px}input,select,textarea{display:block;width:100%;font:inherit;color:#15223a;border:1px solid #cdd7e3;border-radius:8px;padding:11px 12px;margin-top:7px;background:white}input[type=checkbox]{display:inline;width:auto;margin:0 8px 0 0}button,.button{display:inline-block;border:0;border-radius:8px;background:#265edb;color:white;padding:11px 17px;font:600 14px system-ui;cursor:pointer}.secondary{background:#edf2fa;color:#28518b}.danger{background:#f9e4e4;color:#ab3838}table{width:100%;border-collapse:collapse;font-size:13px}td,th{text-align:left;padding:14px 10px;border-bottom:1px solid #edf0f5;vertical-align:top}th{font-size:11px;text-transform:uppercase;letter-spacing:.6px;color:#6d7e95}.badge{display:inline-block;border-radius:20px;background:#edf2f9;color:#5d6c83;padding:4px 10px;font-size:12px}.good{background:#e1f5ed;color:#147454}.warn{background:#fff1d6;color:#946418}.error{background:#ffe9e8;color:#a73333;padding:14px;border-radius:8px;margin-bottom:20px}.success{background:#e1f5ed;padding:14px;border-radius:8px;margin-bottom:20px}code,pre{font:12px/1.6 ui-monospace,Consolas,monospace}pre{white-space:pre-wrap;word-break:break-word;background:#f3f6fa;padding:16px;border-radius:8px}.scroll{overflow:auto}.login{max-width:440px;margin:12vh auto;padding:0}.login h1{margin-bottom:22px}.actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.actions form{margin:0}details{margin:12px 0}summary{cursor:pointer;color:#285ddd}.foot{font-size:12px;color:#8795a9;margin-top:30px}@media(max-width:900px){aside{position:static;width:auto;padding:18px}nav{display:flex;flex-wrap:wrap}.sub{margin:0}nav a{padding:6px 9px}main{margin:0;padding:20px}.stats,.grid{grid-template-columns:1fr 1fr}}@media(max-width:560px){.stats,.grid{grid-template-columns:1fr}.top{display:block}.card{padding:17px}}

    .google-sync-alert{display:flex;align-items:center;justify-content:space-between;gap:20px}.google-sync-alert p{margin:3px 0 0}.google-sync-alert .button{flex-shrink:0}
    .bc-select{margin-top:16px}
    .bc-accounts{border:0;padding:0;min-width:0;margin:0 0 16px}.bc-account-list{max-height:18rem;overflow:auto}.bc-account-list label{margin:0;padding:5px 0}.bc-directory li{margin:5px 0}.bc-manual form{margin-top:12px}
    .intake-batch-fields{border:0;padding:0;min-width:0;margin:0 0 16px}
    .intake-batch-fields legend{font-weight:600;margin-bottom:8px}
    .route-tiktok-filters{display:grid;grid-template-columns:2fr 1fr;gap:16px;max-width:740px}.route-tiktok-filters label{margin-bottom:0}
    .route-tiktok-source{scroll-margin-top:20px;margin-bottom:20px;padding:12px 18px 16px;border:1px solid #d6e2f5;border-radius:10px;background:#f7faff}
    #route-tiktok{scroll-margin-top:20px}#route-tiktok th[scope="row"]{text-transform:none;letter-spacing:normal;color:inherit;font-size:13px}
    #route-tiktok [aria-current="true"]{font-weight:700}
    .intake-batch-accounts{max-height:300px;overflow:auto;border:1px solid #cdd7e3;border-radius:8px}
    .intake-batch-account{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);align-items:center;gap:6px 12px;padding:8px 12px}
    .intake-batch-account+.intake-batch-account{border-top:1px solid #edf0f5}
    .intake-batch-account label{margin:0}.intake-batch-account select{margin:0;padding:6px 9px}
    .intake-batch-account [data-batch-result]{grid-column:1/-1;color:#47566c;font-size:13px}
    .intake-batch-account [data-batch-result]:empty{display:none}
    #tiktok-intake-batch button:disabled{opacity:.55;cursor:default}
    #batch-status:empty{display:none}

    .badge.source-tiktok{background:#eee7fa;color:#543383;white-space:nowrap}
    .badge.source-sheets{background:#e2f4eb;color:#175a43;white-space:nowrap}

    [data-copy],[data-download]{position:relative;isolation:isolate;transition:transform .15s ease,background-color .2s ease;white-space:nowrap}
    [data-copy]:active,[data-download]:active{transform:scale(.97)}
    [data-copy]:focus-visible,[data-download]:focus-visible{outline:3px solid #93b4fa;outline-offset:4px}
    .button-wave::before,.button-wave::after{content:"";position:absolute;inset:0;border:2px solid #5486ec;border-radius:inherit;pointer-events:none;animation:button-wave .65s ease-out both}
    .button-wave::after{animation-delay:.12s}
    .copy-done{background:#dff4e9!important;color:#176649!important}
    @keyframes button-wave{from{opacity:.55;transform:scale(1)}to{opacity:0;transform:scale(1.12,1.5)}}
    @media(prefers-reduced-motion:reduce){[data-copy],[data-download]{transition:none}[data-copy]:active,[data-download]:active{transform:none}.button-wave::before,.button-wave::after{animation:none;display:none}}

    .script-update-notice{position:fixed;z-index:65;right:24px;top:24px;width:400px;max-width:calc(100% - 48px);max-height:calc(100dvh - 48px);overflow:auto;padding:24px;background:linear-gradient(145deg,#edf5ff 0%,#fff 58%);border:1px solid #b8d0fc;border-radius:20px;box-shadow:0 18px 60px #193b7630,0 0 0 4px #ffffffaa;animation:notice-enter .3s ease-out}
    .script-update-heading{display:flex;align-items:center;gap:12px}.script-update-icon{display:grid;place-items:center;width:40px;height:40px;flex-shrink:0;border-radius:13px;background:#2862de;color:#fff;font-size:28px;box-shadow:0 4px 14px #2862de30}.script-update-eyebrow{font-size:10px;letter-spacing:1.2px;font-weight:750;color:#315f9c}.script-update-notice h2{font-size:21px;margin:18px 0 10px}.script-update-notice p{margin:0 0 12px}.script-update-detail{font-size:13px;color:#526682}.script-update-notice .actions{margin-top:18px;gap:8px}.script-update-notice .button,.script-update-notice button{font-size:13px;padding:10px 13px}.script-update-notice :focus-visible{outline:3px solid #6898f2;outline-offset:3px}
    @keyframes notice-enter{from{opacity:0;transform:translateY(-10px)}to{opacity:1;transform:translateY(0)}}
    @media(max-width:560px){.script-update-notice{right:16px;top:16px;padding:20px;max-width:calc(100% - 32px);max-height:calc(100dvh - 32px)}}
    @media(prefers-reduced-motion:reduce){.script-update-notice{animation:none}}
    .help-fab{position:fixed;right:24px;bottom:24px;z-index:50;width:52px;height:52px;padding:0;border-radius:50%;font-size:25px;box-shadow:0 5px 22px #15223a30}
    .help-fab:hover{background:#174cc3}.help-fab:focus-visible{outline:3px solid #91b5ff;outline-offset:4px}
    #buyer-help{width:min(860px,calc(100vw - 32px));max-height:86vh;max-height:86dvh;padding:0;border:1px solid #dce4ee;border-radius:18px;color:#15223a;box-shadow:0 20px 90px #0c1e3f40}
    #buyer-help::backdrop{background:rgba(12,27,48,.55)}
    .help-header{position:sticky;top:0;z-index:1;display:flex;justify-content:space-between;align-items:center;gap:16px;padding:22px 28px;background:white;border-bottom:1px solid #e2e8f0}
    .help-header h2{margin:0 0 3px}.help-header button{flex-shrink:0}.help-content{padding:8px 28px 28px}.help-content h3{margin-top:28px;color:#214f94}.help-content li{margin-bottom:10px}.help-content code{overflow-wrap:anywhere}
    body.help-visible{overflow:hidden}@media(max-width:560px){.help-fab{right:16px;bottom:16px}.help-header{padding:16px}.help-content{padding:6px 18px 22px}}

    .sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
    .sort-heading{display:inline-flex;gap:8px;align-items:center;color:inherit;white-space:nowrap}.sort-heading:hover{color:#265edb}.sort-heading span{font-size:15px;color:#8fa0b9}th[aria-sort=ascending] span,th[aria-sort=descending] span{color:#265edb}
    .row-actions{display:flex;gap:4px;align-items:center}.copy-route-form{margin:0}.copy-route-form button.settings-link{background:transparent;border:0;box-shadow:none;margin:0;cursor:pointer}.settings-link:focus-visible{outline:2px solid #265edb;outline-offset:2px}.settings-link{display:inline-flex;padding:7px;border-radius:8px;color:#5c7191}.settings-link:hover{background:#eaf0fc;color:#265edb}.settings-link svg{width:19px;height:19px}
    .field-help{display:inline-flex;vertical-align:middle;padding:2px;margin-left:4px;background:none;color:#8293ae;border-radius:50%;line-height:1}.field-help svg{width:15px;height:15px}.field-help:hover,.field-help:focus-visible{color:#265edb;background:#eaf0fc}
    #field-tooltip{position:fixed;z-index:1000;width:min(360px,calc(100vw - 24px));padding:15px 17px;background:#152b48;color:white;border-radius:12px;font:14px/1.55 system-ui;box-shadow:0 8px 28px #15223a35;pointer-events:auto}
    </style><?php if(!$auth):?><main class="login"><div class="card"><div class="brand">Lead <span>Bridge</span></div><p class="muted">Управление отправкой лидов</p><h1>Вход в панель</h1><?php if($error)echo '<div class="error">'.h($error).'</div>';?><p><a class="button secondary" href="?opsvault=login">Войти через OpsVault</a></p><form method="post"><?=csrf()?><input type="hidden" name="op" value="login"><?php input('login','Логин');input('password','Отдельный пароль Lead Bridge','','password');?><button>Войти</button></form></div></main></html><?php return;endif;?>
    <aside><div class="brand">Lead <span>Bridge</span></div><div class="sub">INSTANT FORMS · CONTROL PANEL</div><nav><?php foreach($titles as $k=>$v)echo '<a class="'.($page===$k?'active':'').'" href="?page='.$k.'">'.h($v).'</a>';?></nav><div class="foot">v<?=BRIDGE_VERSION?><br>Время — <?=h(userTimezone())?></div></aside>
    <main><div class="top"><div><h1><?=h($titles[$page])?></h1><div class="muted"><?=h(currentUser()['name'])?> · <?=isAdmin()?'Администратор':'Баер'?></div></div><form method="post"><?=csrf()?><input type="hidden" name="op" value="logout"><button class="secondary">Выйти</button></form></div>
    <?php if($error)echo '<div class="error">'.h($error).'</div>';if($notice)echo '<div class="success">'.h($notice).'</div>';
    googleSyncAlert(requireUser()['id']);
    $queueSnapshot=queueMonitorSnapshot(requireUser());
    if($page!=='overview')queueMonitorPanel(false,$queueSnapshot);
    if($page==='overview'){
        overviewPanel($queueSnapshot);
    }elseif(in_array($page,['tracker','partner','route'],true)){
        $edit=clean($_GET['edit']??'',80);
        $inArchive=$page==='route'&&($_GET['archive']??'')==='1'&&$edit===''&&!isset($_GET['new']);
        $archivedAt=$page==='route'&&$edit!==''?routeArchivedAt($edit):'';
        $v=$edit!==''?uiEntity($edit,$page,$archivedAt!==''):[];
        $form=isset($_GET['new'])||$edit!=='';
        if($archivedAt!==''){
            echo '<section class="card"><a href="?page=route&amp;archive=1">← Архив связок</a><h2>'.h($v['name']).'</h2>';
            echo '<p><span class="badge">В архиве</span> '.h(displayDate($archivedAt)).'</p>';
            echo '<p>Связка вернётся в список выключенной. Для запуска снова включите связку и нужные источники.</p>';
            echo '<div class="actions"><form method="post">'.csrf().'<input type="hidden" name="op" value="restore_route"><input type="hidden" name="id" value="'.h($edit).'"><button>Восстановить связку</button></form>';
            echo '<a class="button secondary" href="?page=leads&amp;route='.rawurlencode($edit).'">Открыть журнал лидов</a></div></section>';
        }elseif(!$form){
            $all=uiEntities($page,false,$inArchive);
            $showOwner=isAdmin();$all=sortedEntities($all,$page,$showOwner);$sortColumns=$showOwner?['name','owner','description']:['name','description'];
            echo '<div class="actions" style="margin-bottom:20px">';
            if($inArchive)echo '<a class="button secondary" href="?page=route">← Все связки</a>';
            else{
                echo '<a class="button" href="?page='.$page.'&new=1">Добавить</a>';
                if($page==='route')echo '<a class="button secondary" href="?page=route&amp;archive=1">Архив связок</a>';
            }
            echo '</div><div class="card scroll">'.($inArchive?'<h2>Архив связок</h2>':'').'<table><tr>'.sortHeading('name','Название',$sortColumns).($showOwner?sortHeading('owner','Пользователь',$sortColumns):'');
            echo $inArchive?'<th scope="col">Дата архивации</th></tr>':sortHeading('description','Параметры',$sortColumns).'<th><span class="sr-only">Настройки</span></th></tr>';
            foreach($all as $id=>$e){
                $desc=$inArchive?'В архиве с '.displayDate(routeArchivedAt($id)):entityDescription($page,$e,$id,$showOwner);
                $name=$page==='route'?'<a href="'.h($inArchive?'?page=route&edit='.rawurlencode($id):tiktokRouteUrl($id)).'">'.h($e['name']).'</a>':h($e['name']);
                echo '<tr><td>'.$name.'</td>'.($showOwner?'<td>'.h(buyerLogin(ownerOf($id))).'</td>':'').'<td>'.h($desc).'</td>';
                if(!$inArchive){
                    echo '<td><div class="row-actions">'.($page==='route'?routeCopyButton($id,$e['name']):'').'<a class="settings-link" aria-label="Настроить '.h($e['name']).'" title="Настроить" href="?page='.$page.'&edit='.h($id).'">'.uiIcon('settings').'</a></div></td>';
                }
                echo '</tr>';
            }
            if(!$all)echo '<tr><td colspan="'.(2+(int)$showOwner+(int)!$inArchive).'" class="muted">'.($inArchive?'Архив пока пуст':'Пока нет записей').'</td></tr>';
            echo '</table></div>';
        }
        else{
            $compactRoute=$page==='route'&&$edit!=='';
            if($compactRoute){
                $active=!empty($v['active']);
                echo '<div class="card"><a href="?page=route">← Все связки</a><h2>'.h($v['name']).'</h2><p>'.($active?'Связка активна':'Связка выключена. Включите её в «Параметрах связки».').'</p>';
                if(!$active){
                    echo '<details><summary>В архив</summary><p>Приём из TikTok и Google Sheets будет на паузе. Принятые заявки продолжат обработку, история сохранится.</p>';
                    echo '<form method="post">'.csrf().'<input type="hidden" name="op" value="archive_route"><input type="hidden" name="id" value="'.h($edit).'"><button class="secondary">Архивировать связку</button></form></details>';
                }
                echo '</div>';
                tiktokRouteCard($edit,$active);
                echo '<div class="card">';
                googleRouteControls($edit);
                echo '</div>';
                manualImportCard($edit,$v);
                echo '<details class="card" id="route-settings"'.(($_POST['op']??'')==='save'?' open':'').'><summary>Параметры связки</summary>';
            }
            echo '<div class="card"><h2>'.($edit?'Редактирование':'Новая запись').'</h2><form method="post">'.csrf().'<input type="hidden" name="op" value="save"><input type="hidden" name="kind" value="'.$page.'"><input type="hidden" name="id" value="'.h($edit).'">';if($page==='route')routePartnerSelect($v['partner']??'');input('name','Название',$v['name']??'');if(isAdmin()){if(!$edit)options('owner','Владелец',accountOptions(),currentUser()['id']);else echo '<p class="muted">Владелец: '.h(accountOptions()[ownerOf($edit)]??'').'</p>';}
            if($page==='tracker'){options('version','Версия',['v1'=>'Binom v1','v2'=>'Binom v2'],$v['version']??'v1');input('click_url','Полный Click URL без параметров (например https://tracker.com/click.php)',$v['click_url']??'','url');input('api_key','API key — оставьте пустым, чтобы сохранить текущий','','password',!$edit);echo '<p class="muted">Для v1: используется clickid из ответа Click API; старый параметр binom_click_id в URL оффера также поддерживается. Для v2: обычно используется /click. Ключ для v1: Settings → API; для v2: API_KEY из Settings → Click API. Проверка связки создаёт технический клик без отправки в ПП.</p>';}
            elseif($page==='partner'){options('type','Партнёрка для отправки',postbackProviders(),$v['type']??'lemonad');echo '<fieldset data-partner-account style="border:0;padding:0;min-width:0" '.(in_array($v['type']??'lemonad',['lemonad','aff1'],true)?'hidden disabled':'').'>';options('account_type','Тип аккаунта',['webmaster'=>'Вебмастер','agency'=>'Агентство'],partnerAccountType($v));echo '<p class="muted">Выберите тип, выданный вам партнёркой. Вебмастеру нужен ID потока; агентству — только ID оффера. Изменение применяется к новым заявкам всех связок этого аккаунта; уже принятые заявки сохраняют прежние настройки.</p></fieldset>';echo '<p class="muted">Адрес API выбирается автоматически по партнёрке. Сеть существующей записи менять нельзя; тип аккаунта можно изменить выше. Skylead/Cashfactories/Offerstore: токен из профиля; попросите менеджера включить отправку по API. AFF1: ключ из «Инструменты → Документация по API».</p>'; input('token','Токен аккаунта — пустое поле сохраняет текущий','','password',!$edit);}
            else{echo '<p class="muted">Buyer ID определяется автоматически по логину владельца'.($edit?': <strong>'.h(buyerLogin(ownerOf($edit))).'</strong>':' после сохранения').'.</p>';options('tracker','Трекер',uiEntities('tracker'),$v['tracker']??'');echo '<div class="grid">';input('campaign_key','Ключ кампании Binom',$v['campaign_key']??'');
                $selectedPartner=!empty($v['partner'])?uiEntity($v['partner'],'partner'):[];$selectedType=$selectedPartner['type']??'';
                echo '<fieldset data-route-offer style="border:0;padding:0;min-width:0" '.($selectedType==='aff1'?'hidden disabled':'').'>';
                input('offer_id','API ID оффера',$v['offer_id']??'');echo '</fieldset></div>';
                echo '<fieldset data-route-provider="aff1" style="border:0;padding:0;min-width:0" '.($selectedType==='aff1'?'':'hidden disabled').'><div class="grid">';
                input('aff1_target','Хеш цели AFF1',$v['aff1_target']??'','text',false);
                input('aff1_flow','Хеш потока AFF1',$v['aff1_flow']??'','text',false);
                input('aff1_country','Двухбуквенный код страны AFF1',$v['aff1_country']??'','text',false);
                echo '</div><p class="muted">Укажите один хеш из вкладки API в AFF1. Для цели с несколькими странами выберите страну из её настроек.</p></fieldset>';
                echo '<fieldset data-route-provider="sky" style="border:0;padding:0;min-width:0" '.(!in_array($selectedType,['skylead','cashfactories','offerstore'],true)?'hidden disabled':'').'><div class="grid">';
                echo '<fieldset data-webmaster-flow style="border:0;padding:0;min-width:0" '.(partnerAccountType($selectedPartner)==='agency'?'hidden disabled':'').'>';input('flow_id','ID потока',$v['flow_id']??'','text',true);echo '</fieldset>';options('partner_ip_mode','IP для партнёрки',['client'=>'Только реальный IP из таблицы','country_random'=>'Случайный IP страны, если реального нет'],$v['partner_ip_mode']??'client');options('country','Страна покупателя',countryOptions($v['country']??''),$v['country']??'',false);input('currency','Валюта ISO (например ZAR)',$v['currency']??'','text',false);
                echo '</div><p class="muted">Click ID Binom передаётся в subid. Источник tiktok сохраняется. ID заявки/рекламы и баер передаются через стабильные непрозрачные метки; исходные ID и названия не передаются. Агентство получает непрозрачный extu для сопоставления статусов. Случайный IP используется при отсутствии реального и фиксируется при приёме заявки. Геобазы ПП могут отличаться. <a href="https://db-ip.com" target="_blank" rel="noopener noreferrer">IP Geolocation by DB-IP</a>.</p></fieldset>';
                echo '<fieldset data-route-provider="lemonad" style="border:0;padding:0;min-width:0" '.($selectedType!=='lemonad'?'hidden disabled':'').'>';options('partner_meta_mode','Метки Lemonad',['legacy'=>'Обезличенные ID кампании и объявления','ids'=>'Также обезличенные ID группы и баера','all'=>'Прежний режим: теперь только обезличенные ID','tiktok_ids'=>'Исходные рекламные ID TikTok'],$v['partner_meta_mode']??'legacy');echo '<p class="muted">Режим «Исходные рекламные ID TikTok» передаёт кампанию в utm_campaign, объявление в utm_medium, группу в utm_content, кабинет в utm_term и Iform в utm_source. Другие режимы передают обезличенные метки.</p></fieldset><p class="muted">Исходные рекламные метки сохраняются в мосте и передаются в Binom согласно сопоставлению ниже.</p>';

                mappingForm($v,!empty($v['tracker'])?uiEntity($v['tracker'],'tracker')['version']:'v2');echo '<label><input type="checkbox" name="active" '.(!empty($v['active'])?'checked':'').'>Связка активна'.fieldHelp('active','Связка активна').'</label>';}
            echo '<div class="actions"><button>Сохранить</button><a href="?page='.$page.'">К списку</a></div></form></div>';if($compactRoute)echo '</details>';
            if($page==='route'&&$edit){
                echo '<details class="card"'.(($_POST['op']??'')==='delete_route'?' open':'').'><summary>Удалить связку</summary><p>Связка исчезнет из списка, приём новых заявок и чтение привязанных листов остановятся. Уже принятые заявки останутся в журнале и закончат обработку. Файлы Google сохранятся. Восстановление из панели недоступно.</p><form method="post">'.csrf().'<input type="hidden" name="op" value="delete_route"><input type="hidden" name="id" value="'.h($edit).'"><label><input type="checkbox" name="confirm_delete" value="yes" required> Подтверждаю удаление связки</label><button class="danger">Удалить связку</button></form></details>';
            }
            if($page==='partner'&&$edit)postbackGuide($edit);
            if($page==='route'&&$edit){
                echo '<details class="card"><summary>Дополнительно: диагностика и обслуживание</summary><details><summary>Проверка трекера</summary><p>Создаёт один технический клик с тестовыми метками. Заявка в партнёрку не отправляется.</p><form method="post">'.csrf().'<input type="hidden" name="op" value="diagnose"><input type="hidden" name="id" value="'.h($edit).'"><button class="secondary">Проверить: создать тестовый клик</button></form>';
                if(!empty($v['diagnostic']))echo '<pre>'.h(json_encode($v['diagnostic'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre>';echo '</details>';
                echo '<div class="card"><h2>Статусы ПП → таблица → TikTok</h2><p>Способ получения статусов указан в настройках аккаунта ПП. <a href="?page=partner&amp;edit='.h($v['partner']).'">Открыть URL и инструкцию в настройках партнёрки →</a></p></div>';$conf=['BRIDGE_URL'=>setting('base_url').'/action.php','ROUTE_ID'=>$edit,'BRIDGE_SECRET'=>$v['secret']];echo '<div class="card">';connectionGuide($conf,false);echo '<p class="muted">При изменении кампании уже принятые лиды сохраняют прежние настройки.</p><div class="actions"><form method="post">'.csrf().'<input type="hidden" name="op" value="duplicate"><input type="hidden" name="id" value="'.h($edit).'"><button class="secondary">Дублировать связку</button></form></div><details><summary>Заменить ключ отправки</summary><p>После замены обновите настройки всех подключённых к этой связке таблиц.</p><form method="post">'.csrf().'<input type="hidden" name="op" value="rotate"><input type="hidden" name="id" value="'.h($edit).'"><button class="danger">Выпустить новый секрет</button></form></details></div></details>';}
        }
    }elseif($page==='leads'){
        $id=clean($_GET['id']??'',64);
        if($id){$l=uiLead($id);if($l){$p=unseal($l['payload']);$s=unseal($l['snapshot']);echo '<div class="card"><h2>Лид '.h($l['external_id']).'</h2><p>'.h($s['route']['name']).' · <span class="badge">'.h($l['state']).'</span></p><pre>'.h(json_encode(['lead'=>$p,'partner_ip'=>$s['partner_ip']??null,'click_id'=>$l['click_id'],'partner_reference_id'=>$l['partner_id'],'partner_status'=>result($l)['partner_status'],'partner_status_updated'=>result($l)['partner_status_updated'],'status_api_check'=>agencyPollInfo($id),'message'=>$l['message'],'campaign_key'=>$s['route']['campaign_key'],'offer_id'=>$s['route']['offer_id']],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre>';if(($s['partner_ip']['source']??'')==='generated')echo '<p>IP сгенерирован для ПП · <a href="https://db-ip.com" target="_blank" rel="noopener noreferrer">IP Geolocation by DB-IP</a> · CC BY 4.0</p>';if(isAdmin()&&$l['response'])echo '<details><summary>Сохранённый ответ сервиса</summary><pre>'.h(json_encode(unseal($l['response']),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre></details>';echo '</div>';
                if(in_array($l['state'],['binom_review','partner_review'])){echo '<div class="card"><h2>Действие после сверки</h2><p>При таймауте сервис мог принять запрос. Сначала проверьте трекер и партнёрку.</p><form method="post">'.csrf().'<input type="hidden" name="op" value="reconcile"><input type="hidden" name="id" value="'.h($id).'">';$choices=['sent'=>'ПП уже приняла — указать номер заявки','resume'=>'Заявки в ПП нет — отправить с проверенным clickid'];if($l['state']==='binom_review')$choices['requeue']='Клика и заявки точно нет — начать заново';options('decision','Результат проверки',$choices);input('reference','Номер заявки или проверенный clickid','','text',false);echo '<label><input type="checkbox" name="verified" value="yes" required>Я сверил результат в трекере и ПП</label><button>Применить</button></form></div>';}}
        }else{$filter=clean($_GET['state']??'',40);$offset=max(0,(int)($_GET['offset']??0));
            $owner=isAdmin()?clean($_GET['owner']??'',80):'';
            $routes=uiEntities('route',true);
            $route=clean($_GET['route']??'',80);
            $days=in_array($_GET['days']??null,['1','7','30','90'],true)?(int)$_GET['days']:null;
            $sourceFilter=$_GET['source']??'';
            if(!is_string($sourceFilter)||!isset(leadSourceLabels()[$sourceFilter]))$sourceFilter='';
            $period=$days===null?null:overviewPeriod($days);
            $scopeQuery=http_build_query(array_filter(['owner'=>$owner,'route'=>$route,'days'=>$days,'source'=>$sourceFilter]));
            $ownerQuery=$scopeQuery!==''?'&'.$scopeQuery:'';$sortQuery=sortQuery();
            $filterLabels=[];
            if($route!=='')$filterLabels[]=$routes[$route]['name'];
            if($sourceFilter!=='')$filterLabels[]=leadSourceLabels()[$sourceFilter];
            if($period!==null)$filterLabels[]=$period[0]->format('d.m.Y').' — '.$period[1]->format('d.m.Y');
            if($filterLabels)echo '<div class="card"><strong>'.h(implode(' · ',$filterLabels)).'</strong> · <a href="?page=leads">Сбросить фильтры</a></div>';
            if(isAdmin()){
                echo '<form method="get" class="card"><input type="hidden" name="page" value="leads"><input type="hidden" name="state" value="'.h($filter).'"><input type="hidden" name="route" value="'.h($route).'"><input type="hidden" name="days" value="'.h($days).'"><input type="hidden" name="source" value="'.h($sourceFilter).'"><label>Пользователь<select name="owner" data-user-filter><option value="">Все пользователи</option>';
                $users=accountOptions();
                if($owner!==''&&!isset($users[$owner]))echo '<option value="'.h($owner).'" selected>Пользователь не найден</option>';
                foreach($users as $uid=>$label)echo '<option value="'.h($uid).'" '.($owner===$uid?'selected':'').'>'.h($label).'</option>';
                echo '</select></label>';[$sortKey,$sortDir]=tableSort(['created','external_id','route','state','click_id']);echo '<input type="hidden" name="sort" value="'.h($sortKey).'"><input type="hidden" name="dir" value="'.h($sortDir).'"><noscript><button>Показать</button></noscript></form>';
            }
            echo '<div class="actions" style="margin-bottom:20px"><a class="button secondary" href="?page=leads'.h($ownerQuery.$sortQuery).'">Все</a><a class="button secondary" href="?page=leads&state=review'.h($ownerQuery.$sortQuery).'">Нужна проверка</a><a class="button secondary" href="?page=leads&state=sent'.h($ownerQuery.$sortQuery).'">Принятые</a></div><div class="card scroll"><table><tr>';
            $columns=['created','external_id','route','state','click_id'];
            echo sortHeading('created','Время / дата · '.userTimezone(),$columns)
                .sortHeading('external_id','Lead ID',$columns)
                .'<th scope="col">Источник</th>'
                .sortHeading('route','Связка',$columns)
                .sortHeading('state','Статус',$columns)
                .sortHeading('click_id','Click ID',$columns).'</tr>';
            $where=$filter==='review'?"WHERE state IN ('binom_review','partner_review')":($filter==='sent'?"WHERE state='sent'":'');
            [$scope,$params]=leadScope();
            if($owner!==''){$scope.=" AND route IN (SELECT id FROM entities WHERE kind='route' AND owner=?)";$params[]=$owner;}
            if($route!==''){$scope.=' AND l.route=?';$params[]=$route;}
            if($period!==null){$scope.=' AND l.created>=? AND l.created<?';array_push($params,...overviewDateBounds($period));}
            $sourceSql=leadSourceSql();
            if($sourceFilter!==''){$scope.=" AND ($sourceSql)=?";$params[]=$sourceFilter;}
            $where.=($where?' AND ':'WHERE ').$scope;
            $rows=sql("SELECT l.*, $sourceSql AS source FROM leads l ".$where.' ORDER BY '.leadOrder($routes).' LIMIT 50 OFFSET '.$offset,$params)->fetchAll();
            foreach($rows as $l){
                $source=leadSourceBadge($l['source']);
                echo '<tr><td>'.h(displayDate($l['created'])).'</td><td><a href="?page=leads&id='.h($l['id']).'">'.h($l['external_id']).'</a></td><td>'.$source.'</td><td>'.h($routes[$l['route']]['name']??$l['route']).'</td><td><span class="badge '.($l['state']==='sent'?'good':(str_contains($l['state'],'review')?'warn':'')).'">'.h($l['state']).'</span></td><td>'.h($l['click_id']).'</td></tr>';
            }
            if(!$rows)echo '<tr><td colspan="6" class="muted">Лидов пока нет</td></tr>';
            echo '</table></div><div class="actions">';
            if($offset)echo '<a href="?page=leads&state='.h($filter).h($ownerQuery.$sortQuery).'&offset='.max(0,$offset-50).'">← Назад</a>';
            if(count($rows)===50)echo '<a href="?page=leads&state='.h($filter).h($ownerQuery.$sortQuery).'&offset='.($offset+50).'">Далее →</a>';
            echo '</div>';
        }
    }elseif($page==='setup'){googleSetupPage();echo '<div class="card"><h2>Как читать статусы</h2><p>QUEUED — заявка сохранена на сервере; SENT — ПП подтвердила приём; REVIEW — нужна проверка. После исправления исходной строки задайте RETRY. Уже принятые заявки повторно не отправляются. CRM-статус приходит отдельно от ПП.</p><p>Обязательные колонки: Lead ID (или TikTok Lead ID) и Phone. Form ID необязателен. ID должны сохраняться точным текстом. Мост не меняет исходные значения и форматы. Полная инструкция — по кнопке «?».</p></div>';}
    elseif($page==='tiktok'){tiktokPage();}
    elseif($page==='users'){accountsPage();}
    elseif($page==='settings'){
        opsSettings();googlePersonalSettings();googleSettings();tiktokSettings();
        if(isAdmin())scriptNoticeControls();
        echo '<div class="card"><h2>Часовой пояс</h2><p class="muted">Время в журнале лидов и последних действиях отображается в выбранном часовом поясе. Настройка действует только для вашего аккаунта.</p><form method="post">'.csrf().'<input type="hidden" name="op" value="timezone">';options('timezone','Часовой пояс',['Europe/Moscow'=>'Europe/Moscow (Москва, UTC+3)','UTC'=>'UTC (UTC+0)'],userTimezone());echo '<button>Сохранить часовой пояс</button></form></div>';

        if(!opsLink(requireUser()['id'])){echo '<div class="card"><h2>Мой пароль</h2><form method="post">'.csrf().'<input type="hidden" name="op" value="password">';input('current_password','Текущий пароль','','password');input('password','Новый пароль, 14–72 символа','','password');echo '<button>Изменить пароль</button></form></div>';}
        if(isAdmin()){echo '<div class="card"><h2>Установка</h2><p>Адрес: '.h(setting('base_url')).'</p><p class="muted">Резервные копии хранятся вне сайта. Для переноса нужны база и ключ шифрования.</p></div><div class="card scroll"><h2>Последние действия</h2><table>';foreach(sql('SELECT audit.*,coalesce(users.login,audit.actor) AS actor_login FROM audit LEFT JOIN users ON users.id=audit.actor ORDER BY audit.id DESC LIMIT 30') as $a)echo '<tr><td>'.h(displayDate($a['created'])).'</td><td>'.h($a['actor_login']).'</td><td>'.h($a['event']).'</td><td>'.h($a['subject']).'</td></tr>';echo '</table></div>';}
    }
    ?></main><div id="field-tooltip" role="tooltip" hidden></div><?php buyerManual();scriptNotice();?><script nonce="<?=h($GLOBALS['bridge_nonce'])?>">
    var tip=document.getElementById('field-tooltip'),tipOwner=null,tipTimer;
    function closeTip(){clearTimeout(tipTimer);tip.hidden=true;if(tipOwner)tipOwner.removeAttribute('aria-describedby');tipOwner=null;}
    function showTip(button){clearTimeout(tipTimer);if(tipOwner&&tipOwner!==button)tipOwner.removeAttribute('aria-describedby');tipOwner=button;tip.textContent=button.dataset.tip;tip.hidden=false;button.setAttribute('aria-describedby','field-tooltip');var r=button.getBoundingClientRect(),w=tip.offsetWidth,h=tip.offsetHeight;tip.style.left=Math.max(12,Math.min(r.left,innerWidth-w-12))+'px';tip.style.top=Math.max(12,r.bottom+h+10<innerHeight?r.bottom+8:r.top-h-8)+'px';}
    document.querySelectorAll('[data-tip]').forEach(function(button){button.addEventListener('mouseenter',function(){showTip(button);});button.addEventListener('focus',function(){showTip(button);});button.addEventListener('mouseleave',function(){tipTimer=setTimeout(closeTip,120);});button.addEventListener('blur',closeTip);button.addEventListener('click',function(event){event.preventDefault();event.stopPropagation();showTip(button);});});
    tip.addEventListener('mouseenter',function(){clearTimeout(tipTimer);});tip.addEventListener('mouseleave',closeTip);document.addEventListener('keydown',function(event){if(event.key==='Escape')closeTip();});window.addEventListener('resize',closeTip);window.addEventListener('scroll',closeTip,true);document.addEventListener('click',function(event){if(!event.target.closest('[data-tip]')&&!tip.contains(event.target))closeTip();});
    var helpDialog=document.getElementById('buyer-help'),helpOpen=document.getElementById('help-open');
    helpDialog.querySelectorAll('[name="help-source"]').forEach(function(mode){
        mode.addEventListener('change',function(){
            document.getElementById('help-sheets').hidden=mode.value!=='sheets';
            document.getElementById('help-api').hidden=mode.value!=='api';
        });
    });
    helpOpen.addEventListener('click',function(){helpDialog.showModal();helpDialog.scrollTop=0;document.body.classList.add('help-visible');});
    document.getElementById('help-close').addEventListener('click',function(){helpDialog.close();});
    helpDialog.addEventListener('close',function(){document.body.classList.remove('help-visible');helpOpen.focus();});
    helpDialog.addEventListener('click',function(event){if(event.target!==helpDialog)return;var box=helpDialog.getBoundingClientRect();if(event.clientX<box.left||event.clientX>box.right||event.clientY<box.top||event.clientY>box.bottom)helpDialog.close();});
    var partnerType=document.getElementById('field_type'),partnerAccount=document.querySelector('[data-partner-account]');if(partnerType&&partnerAccount){var updateAccount=function(){var show=['skylead','cashfactories','offerstore'].includes(partnerType.value);partnerAccount.hidden=!show;partnerAccount.disabled=!show;};partnerType.addEventListener('change',updateAccount);updateAccount();}
    var routePartner=document.querySelector('[data-route-partner]');
    if(routePartner){var updatePartnerFields=function(){var selected=routePartner.options[routePartner.selectedIndex];var type=selected?selected.dataset.provider:'';var offer=document.querySelector('[data-route-offer]');if(offer){offer.hidden=type==='aff1';offer.disabled=offer.hidden;}document.querySelectorAll('[data-route-provider]').forEach(function(group){var show=group.dataset.routeProvider===(['skylead','cashfactories','offerstore'].includes(type)?'sky':type);group.hidden=!show;group.disabled=!show;});var flow=document.querySelector('[data-webmaster-flow]');if(flow){var needFlow=(['skylead','cashfactories','offerstore'].includes(type))&&selected.dataset.accountType!=='agency';flow.hidden=!needFlow;flow.disabled=!needFlow;}var country=document.getElementById('field_country'),mode=document.getElementById('field_partner_ip_mode');if(country&&mode)country.required=(['skylead','cashfactories','offerstore'].includes(type))&&mode.value==='country_random';};routePartner.addEventListener('change',updatePartnerFields);var routeIp=document.getElementById('field_partner_ip_mode');if(routeIp)routeIp.addEventListener('change',updatePartnerFields);updatePartnerFields();}
    document.querySelectorAll('[data-postback-provider]').forEach(function(select){select.addEventListener('change',function(){select.form.requestSubmit();});});
    document.querySelectorAll('[data-user-filter]').forEach(function(select){select.addEventListener('change',function(){select.form.requestSubmit();});});
    function feedback(button,label,success){
        clearTimeout(button.feedbackTimer);
        button.textContent=label;
        button.classList.toggle('copy-done',success);
        button.feedbackTimer=setTimeout(function(){button.textContent=button.originalLabel;button.classList.remove('copy-done');},2000);
    }
    document.querySelectorAll('[data-copy],[data-download]').forEach(function(button){
        button.originalLabel=button.textContent;
        button.style.minWidth=Math.ceil(button.getBoundingClientRect().width)+'px';
        button.addEventListener('click',function(){
            button.classList.remove('button-wave');void button.offsetWidth;button.classList.add('button-wave');
            clearTimeout(button.waveTimer);button.waveTimer=setTimeout(function(){button.classList.remove('button-wave');},800);
            if(button.hasAttribute('data-download'))feedback(button,'Скачивание…',false);
        });
    });
    document.querySelectorAll('[data-copy]').forEach(function(button){
        button.addEventListener('click',async function(){
            var source=document.getElementById(button.dataset.copy), text=source.tagName==='TEXTAREA'?source.value:source.textContent;
            var status=document.getElementById('copy-status');
            try {await navigator.clipboard.writeText(text);status.textContent='Скопировано: '+button.originalLabel.replace(/^Скопировать /,'')+'.';feedback(button,'✓ Скопировано',true);}
            catch(error){source.hidden=false;if(source.tagName==='TEXTAREA'){source.focus();source.select();}else{var range=document.createRange();range.selectNodeContents(source);var selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);}feedback(button,'Нажмите Ctrl+C',false);status.textContent='Браузер не разрешил автоматическое копирование. Текст выделен — нажмите Ctrl+C (на Mac — Cmd+C).';}
        });
    });
    </script></html><?php
}
function main(): void {
    umask(0077);
    if(PHP_SAPI==='cli'){
        global $argv;$cmd=$argv[1]??'';
        if($cmd==='init'){
            if(!is_dir(home()))mkdir(home(),0700,true);if(!is_file(home().'/master.key'))file_put_contents(home().'/master.key',random_bytes(32));
            if(setting('password')||sql('SELECT count(*) FROM users')->fetchColumn())throw new RuntimeException('Already initialized');$p=getenv('BRIDGE_ADMIN_PASSWORD');if(!$p||strlen($p)<14)throw new RuntimeException('Provide BRIDGE_ADMIN_PASSWORD, 14+ characters');
            setting('password',password_hash($p,PASSWORD_DEFAULT));setting('session_epoch',bin2hex(random_bytes(16)));setting('base_url',rtrim(publicUrl(getenv('BRIDGE_URL')?:''),'/'));migrateAccounts();echo "Initialized\n";
        }elseif($cmd==='migrate'){migrateAccounts();migrateBuyerLogins();echo "Accounts ready\n";}elseif($cmd==='worker'){worker(in_array('--once',$argv,true));}elseif($cmd==='tiktok-recovery-worker'){tiktokRecoveryWorker((int)($argv[2]??0));}else{fwrite(STDERR,"Commands: init, worker [--once]\n");exit(1);}return;
    }
    $GLOBALS['bridge_nonce']=base64_encode(random_bytes(18));
    header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');header("Content-Security-Policy: default-src 'none'; script-src 'nonce-{$GLOBALS['bridge_nonce']}'; style-src 'unsafe-inline'; img-src data:; connect-src 'self'; form-action 'self' https://portalwiki.world; frame-ancestors 'none'; base-uri 'none'");header('X-Frame-Options: DENY');
    if(($_GET['page']??'')==='setup'){
        // Website-restricted Picker keys require a Referer. Send the origin only:
        // never expose query parameters, OAuth codes or a page path to Google.
        header('Referrer-Policy: strict-origin');header(googlePickerCsp());
    }
    if(($_GET['google']??'')==='callback'&&$_SERVER['REQUEST_METHOD']==='GET')googleLanding();
    if(($_GET['tiktok']??'')==='callback'&&$_SERVER['REQUEST_METHOD']==='GET')tiktokLanding();
    if(isset($_GET['postback']))postback();
    if(($_GET['tiktok']??null)==='delivery'
        ||($_SERVER['REQUEST_METHOD']==='POST'&&isset($_SERVER['HTTP_TIKTOK_SIGNATURE'])
            &&!isset($_SERVER['HTTP_X_BRIDGE_SECRET'])&&parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)==='/action.php')
        ||tiktokDeliveryNotificationRequest($_SERVER)){
        tiktokDeliveryEndpoint();
    }
    tiktokDeliveryTraceUnrecognized();
    if(isset($_GET['health']))jsonReply(['status'=>'online','version'=>BRIDGE_VERSION]);
    if($_SERVER['REQUEST_METHOD']==='POST'&&str_starts_with(strtolower($_SERVER['CONTENT_TYPE']??''),'application/json'))api();
    if(!in_array($_SERVER['REQUEST_METHOD'],['GET','POST'])){http_response_code(405);return;}panel();
}
if(!defined('BRIDGE_TEST'))main();
