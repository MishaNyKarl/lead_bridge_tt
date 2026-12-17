"""Authorization regression tests; isolated DB and localhost server, no external requests."""
import html,os,pathlib,tempfile,subprocess,socket,time,re,json,urllib.request,urllib.error,urllib.parse,sqlite3
root=pathlib.Path(__file__).resolve().parent
work=pathlib.Path(tempfile.mkdtemp(prefix='bridge-accounts-test-'))
env=dict(os.environ,BRIDGE_DATA=str(work),BRIDGE_ADMIN_PASSWORD='admin-test-password-123',BRIDGE_URL='https://bridge.example.com')
subprocess.run(['php',str(root/'action.php'),'init'],env=env,check=True,capture_output=True)
fixture=work/'fixture.php'
fixture.write_text('''<?php
define('BRIDGE_TEST',true);require $argv[1];
foreach(['a','b'] as $k){
 $uid='buyer_'.$k;sql('INSERT INTO users VALUES(?,?,?,?,?,?,?)',[$uid,'buyer-'.$k,'Buyer '.$k,password_hash('buyer-password-123',PASSWORD_DEFAULT),'buyer',1,'epoch'.$k]);
 saveEntity('tracker_'.$k,'tracker',['name'=>'TRACKER_'.$k,'version'=>'v2','click_url'=>'https://example.invalid/click','api_key'=>'SECRET_'.$k]);
 saveEntity('partner_'.$k,'partner',['name'=>'PARTNER_'.$k,'type'=>'lemonad','token'=>'TOKEN_'.$k]);
 $r=['name'=>'ROUTE_'.$k,'buyer'=>$uid,'tracker'=>'tracker_'.$k,'partner'=>'partner_'.$k,'campaign_key'=>'CAMPAIGN_'.$k,'offer_id'=>'OFFER_'.$k,'active'=>true,'secret'=>str_repeat($k,64),'tokens'=>defaultTokens()];
 saveEntity('route_'.$k,'route',$r);
 foreach(['tracker','partner','route'] as $kind)sql('UPDATE entities SET owner=? WHERE id=?',[$uid,$kind.'_'.$k]);
 $lead=enqueue('route_'.$k,$r,['lead_id'=>$k==='a'?'111111111':'222222222','phone'=>'+254700000001','name'=>'CONTACT_'.$k]);
 stage($lead['receipt'],'sent',['click_id'=>'CLICK_'.$k,'partner_id'=>'REF_'.$k,'response'=>seal(['body'=>'PRIVATE_RESPONSE_'.$k])]);
}
tiktokIntakeSchema();
setting('tiktok_config',seal(['app_id'=>'123','secret'=>'fixture-webhook-secret','revision'=>'test']));
$owner='buyer_a';
sql("INSERT INTO tiktok_sources(app,owner,advertiser,form,library,route,name_field,phone_field,state,subscription)
    VALUES('123',?,'7654256692209008661','7714724138950328584','','route_a','name','phone_number','active','7714702510124105746')",[$owner]);
foreach(['a'=>'duplicate','b'=>'queued'] as $k=>$state){
 sql("INSERT INTO tiktok_sources(app,owner,advertiser,form,library,route,name_field,phone_field,state)
      VALUES('123',?,?,'456','',?,'name','phone_number','active')",['buyer_'.$k,$k==='a'?'10':'20','route_'.$k]);
 sql('INSERT INTO tiktok_inbox(source,lead,received,next_at,state) VALUES(last_insert_rowid(),?,0,0,?)',
     [$k==='a'?'111111111':'222222222',$state]);
}
setting('tiktok_account_aliases_buyer_a',seal(['7654256692209008661'=>'Klan Norte']));
saveEntity('tracker_other','tracker',entity('tracker_a','tracker'));
saveEntity('partner_other','partner',entity('partner_a','partner'));
saveEntity('route_other','route',array_replace(entity('route_a','route'),[
 'name'=>'ROUTE_OTHER','tracker'=>'tracker_other','partner'=>'partner_other','active'=>false
]));
sql("UPDATE entities SET owner='buyer_a' WHERE id IN ('tracker_other','partner_other','route_other')");
sql("INSERT INTO tiktok_sources(id,app,owner,advertiser,form,library,route,name_field,phone_field,state,subscription) VALUES
  (91,'123','buyer_a','91','9000000000000000091','','route_a','name','phone_number','active','991'),
  (92,'123','buyer_a','92','9000000000000000092','','route_other','name','phone_number','active','993'),
  (93,'123','buyer_b','93','9000000000000000093','','route_b','name','phone_number','paused','992')");
''',encoding='utf8')
subprocess.run(['php',str(fixture),str(root/'action.php')],env=env,check=True)
sock=socket.socket();sock.bind(('127.0.0.1',0));port=sock.getsockname()[1];sock.close()
log=open(work/'server.log','w');server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(root)],env=env,stdout=log,stderr=log)
base=f'http://127.0.0.1:{port}/action.php'
class NoRedirect(urllib.request.HTTPRedirectHandler):
 def redirect_request(self,*args):return None
class Client:
 def __init__(self):self.cookie='';self.csrf='';self.cookies=[];self.opener=urllib.request.build_opener(NoRedirect)
 def req(self,path='',data=None,headers=None):
  hd={'Cookie':self.cookie};hd.update(headers or {})
  if isinstance(data,dict):data=urllib.parse.urlencode(data).encode();hd['Content-Type']='application/x-www-form-urlencoded'
  request=urllib.request.Request(base+path,data=data,headers=hd)
  try:r=self.opener.open(request,timeout=10)
  except urllib.error.HTTPError as e:r=e
  self.cookies.extend(r.headers.get_all('Set-Cookie') or [])
  if r.headers.get('Set-Cookie'):self.cookie=r.headers['Set-Cookie'].split(';')[0]
  text=r.read().decode();token=re.search(r'name="csrf" value="([^"]+)"',text)
  if token:self.csrf=token.group(1)
  if r.status==303:return self.req(r.headers['Location'].replace('/action.php',''))
  return r.status,text
 def post(self,**data):return self.req(data=dict(csrf=self.csrf,**data))
 def login(self,name,password):self.req();return self.post(op='login',login=name,password=password)
def assert_ok(ok,label):
 assert ok,label
 print('PASS',label)
try:
 for i in range(30):
  try:Client().req('?health=1');break
  except urllib.error.URLError:time.sleep(.1)
 admin=Client();a=Client();b=Client()
 assert_ok('Аккаунты' in admin.login('admin','admin-test-password-123')[1],'admin migrated login')
 assert_ok('Вход в панель' not in a.login('buyer-a','buyer-password-123')[1],'buyer login')
 with sqlite3.connect(work/'bridge.sqlite') as sheets:
  for key,owner,route,active in [('broken','buyer_a','route_a',1),('paused','buyer_a','route_a',0),
                                  ('foreign','buyer_b','route_b',1),('wrong_owner','buyer_a','route_b',1)]:
   sheets.execute('INSERT INTO sheet_sources(id,owner,spreadsheet,sheet,route,data,active,error) VALUES(?,?,?,?,?,?,?,?)',
                  (key,owner,key,'1',route,'unused',active,'PRIVATE_GOOGLE_ERROR'))
 status,body=a.req('?google=sync_status')
 assert_ok(status==200 and json.loads(body)=={'affected':1},'Google sync status counts only active sources with matching ownership')
 assert_ok(Client().req('?google=sync_status')[0]==401,'Google sync status requires authentication')
 assert_ok(json.loads(admin.req('?google=sync_status')[1])=={'affected':0},'Google warning represents the signed-in owner')
 marker='id="google-sync-alert" class="error google-sync-alert"'
 panel=a.req()[1]
 assert_ok(marker+'>' in panel and 'PRIVATE_GOOGLE_ERROR' not in panel,'Google error visible in panel with no diagnostic leakage')
 with sqlite3.connect(work/'bridge.sqlite') as sheets:
  sheets.execute("UPDATE sheet_sources SET error='' WHERE id='broken'")
 assert_ok(json.loads(a.req('?google=sync_status')[1])=={'affected':0} and marker+' hidden>' in a.req()[1],
           'successful sync clears warning while paused and unrelated errors remain')
 with sqlite3.connect(work/'bridge.sqlite') as sheets:
  sheets.execute('DELETE FROM sheet_sources')
 b.login('buyer-b','buyer-password-123')
 # Recognized webhooks and malformed header sets are recorded at the actual HTTP entry point.
 webhook=Client()
 event=json.dumps({'lead_id':'7715740789908865301','advertiser_id':'7654256692209008661',
                   'page_id':'7714724138950328584','phone':'PRIVATE_CONTACT'}).encode()
 headers={'Content-Type':'application/json','X-TT-LOGID':'20261201163727F28FFD71AF3692E6E522','CF-Ray':'a69d6b351a5ed22a-FRA'}
 assert_ok(webhook.req(data=event,headers=headers)[0]==200,'TikTok webhook reaches the intake route')
 assert_ok(webhook.req(data=event,headers=dict(headers,**{'X-TT-LOGID':'invalid','X-TT-Signature':'PRIVATE_SIGNATURE'}))[0]==401,
           'malformed webhook falls through to the existing API rejection')
 assert_ok(webhook.req(data=event,headers=dict(headers,**{'TikTok-Signature':'PRIVATE_SIGNATURE'}))[0]==401,
           'malformed signature is rejected')
 missing=event.replace(b'7714724138950328584',b'7714724138950328580')
 assert_ok(webhook.req(data=missing,headers=headers)[0]==503,'a webhook without a matching source is not acknowledged')
 assert_ok(Client().req('?monitor=queue')[0]==401,'queue monitor requires authentication')
 status,body=a.req('?monitor=queue&owner=buyer_b')
 assert_ok(status==200 and json.loads(body)['queues']['intake']['count']==1 and '7715740789908865301' not in body,
           'queue monitor ignores other owner selection and exposes only aggregates')
 assert_ok(json.loads(b.req('?monitor=queue&owner=buyer_a')[1])['queues']['intake']['count']==0,
           'queue monitor hides other owners’ inboxes')

 trace=admin.req('?page=tiktok&delivery_lead=7715740789908865301')[1]
 assert_ok('Уведомление принято' in trace and 'a69d6b351a5ed22a-FRA' in trace and 'PRIVATE_CONTACT' not in trace,
           'admin can trace exact lead and edge request without contact data')
 trace=admin.req('?page=tiktok')[1]
 assert_ok('Запрос с признаками TikTok прошёл мимо обработчика вебхуков' in trace and 'Неверный формат подписи' in trace
           and 'Источник не найден' in trace and 'PRIVATE_SIGNATURE' not in trace,
           'unrecognized and rejected requests appear without raw signatures')
 assert_ok('id="tiktok-delivery-trace"' not in a.req('?page=tiktok')[1],'buyer cannot view global webhook diagnostics')
 listing=a.req('?page=tiktok')[1]
 assert_ok('Подключения по связкам' in listing and 'edit=route_a#route-tiktok' in listing
           and '9000000000000000091' not in listing and 'edit=route_b#route-tiktok' not in listing,
           'TikTok page summarizes only visible routes without rendering individual sources')
 card=a.req('?page=route&edit=route_a')[1]
 assert_ok('Klan Norte' in card and '9000000000000000091' in card and 'data-source-search' in card
           and '9000000000000000092' not in card and '9000000000000000093' not in card
           and 'name="intake_source"' not in card,
           'route lists only its current sources and loads controls on demand')
 assert_ok(a.req('?page=route&edit=route_b&tiktok_source=93')[0]==404,
           'buyer cannot open a different owner’s route')
 assert_ok('Подключение TikTok недоступно для этой связки' in a.req('?page=route&edit=route_a&tiktok_source=92')[1],
           'even owned source ID cannot be opened inside a different route')
 detail=admin.req('?page=route&edit=route_a&tiktok_source=91')[1]
 assert_ok('id="route-tiktok-source"' in detail and 'name="intake_source"' not in detail,
           'administrator can read another owner’s source but cannot change intake from the route')
 detail=a.req('?page=route&edit=route_a&tiktok_source=91')[1]
 assert_ok('value="tiktok_intake_pause"' in detail and '9000000000000000091' in detail,
           'owner can manage the selected source from the route')
 status,detail=a.req('?page=route&edit=route_a&tiktok_source=91',data=dict(csrf=a.csrf,op='tiktok_intake_pause',intake_source=91))
 assert_ok(status==200 and 'id="route-tiktok-source"' in detail and 'value="tiktok_intake_enable"' in detail,
           'pausing a source returns to its route with the saved status')
 assert_ok('Сначала выключите связку' in a.post(op='archive_route',id='route_a')[1],'archive refuses to take a live route offline')
 assert_ok('недоступна' in b.post(op='archive_route',id='route_other')[1],'buyer cannot archive another owner’s route')
 with sqlite3.connect(work/'bridge.sqlite') as archive_db:
  archive_db.execute("INSERT INTO sheet_sources(id,owner,spreadsheet,sheet,route,data,active) VALUES('archive-sheet','buyer_a','archive-book','1','route_other','unused',1)")
  archive_db.execute("""INSERT INTO leads(id,route,external_id,fingerprint,state,payload,snapshot,created,updated)
                     VALUES('archive-history','route_other','333333333','f','sent','unused','unused',?,?)""",
                     (time.strftime('%Y-%m-%dT%H:%M:%S+00:00',time.gmtime(time.time()-1)),)*2)
 status,archive=a.post(op='archive_route',id='route_other')
 assert_ok(status==200 and 'Архив связок' in archive and 'ROUTE_OTHER' in archive and 'ROUTE_OTHER' not in a.req('?page=route')[1],
           'disabled route moves out of default list into its owner’s archive')
 assert_ok('ROUTE_OTHER' not in b.req('?page=route&archive=1')[1] and 'edit=route_other#route-tiktok' not in a.req('?page=tiktok')[1],
           'archive does not expose another owner or include archived routes in TikTok')
 with sqlite3.connect(work/'bridge.sqlite') as archive_db:
  assert_ok(archive_db.execute("SELECT active FROM sheet_sources WHERE id='archive-sheet'").fetchone()==(0,)
            and archive_db.execute('SELECT state FROM tiktok_sources WHERE id=92').fetchone()==('paused',),
            'archiving pauses both sources')
 archived_event=json.dumps({'lead_id':'7000000000000000000','advertiser_id':'92','page_id':'9000000000000000092'}).encode()
 assert_ok(webhook.req(data=archived_event,headers=headers)[0]==200,'archived webhook is acknowledged without accepting more leads')
 with sqlite3.connect(work/'bridge.sqlite') as archive_db:
  assert_ok(archive_db.execute("SELECT count(*) FROM tiktok_inbox WHERE source=92").fetchone()==(0,),
            'no inbox item for an archived webhook')
 assert_ok('333333333' in a.req('?page=leads&route=route_other&days=7&source=sheets')[1]
           and '333333333' not in a.req('?page=leads&route=route_other&days=7&source=tiktok')[1],
           'archive preserves journal history and source and period filters use the same classification')
 assert_ok(b.req('?page=leads&route=route_other')[0]==404,'journal route filter cannot expose other buyers')
 assert_ok('Восстановить связку' in a.req('?page=route&edit=route_other')[1]
           and 'недоступна' in b.post(op='restore_route',id='route_other')[1],'only route owner or admin can restore')
 assert_ok('Связка выключена' in a.post(op='restore_route',id='route_other')[1]
           and 'ROUTE_OTHER' not in a.req('?page=route&archive=1')[1],'restore keeps intake disabled')
 with sqlite3.connect(work/'bridge.sqlite') as archive_db:
  assert_ok(archive_db.execute("SELECT active FROM sheet_sources WHERE id='archive-sheet'").fetchone()==(0,)
            and archive_db.execute('SELECT state FROM tiktok_sources WHERE id=92').fetchone()==('paused',),
            'restoring does not restart sources')
  archive_db.execute("DELETE FROM sheet_sources WHERE id='archive-sheet'")
  archive_db.execute("DELETE FROM leads WHERE id='archive-history'")
 # Persistent session cookie and private storage survive inactivity and server restart.
 assert_ok(any('Max-Age=2592000' in v and 'secure' in v.lower() and 'httponly' in v.lower() and 'SameSite=Strict' in v for v in a.cookies),'persistent secure cookie has 30-day lifetime')
 saved_cookie=a.cookie
 session_file=work/'sessions'/('sess_'+saved_cookie.split('=',1)[1])
 assert_ok(session_file.exists() and (session_file.parent.stat().st_mode & 0o777)==0o700,'sessions use private application directory')
 def age_session(days):
  stamp=int(time.time())-days*86400
  session_file.write_text(re.sub(r'last\|i:\d+;',f'last|i:{stamp};',session_file.read_text()))
  os.utime(session_file,(stamp,stamp))
 age_session(2)
 server.terminate();server.wait(timeout=10)
 server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(root)],env=env,stdout=log,stderr=log)
 for i in range(30):
  try:Client().req('?health=1');break
  except urllib.error.URLError:time.sleep(.1)
 reopened=Client();reopened.cookie=saved_cookie
 assert_ok('Вход в панель' not in reopened.req()[1],'saved cookie survives two days and server restart')
 assert_ok(int(re.search(r'last\|i:(\d+);',session_file.read_text()).group(1))>=int(time.time())-5,'activity renews server session')
 assert_ok(any('Max-Age=2592000' in v for v in reopened.cookies),'activity renews browser cookie')
 age_session(31)
 assert_ok('Вход в панель' in reopened.req()[1],'30-day idle limit enforced')
 a.login('buyer-a','buyer-password-123')
 logout=Client();logout.login('buyer-a','buyer-password-123');old_cookie=logout.cookie
 logout.post(op='logout')
 assert_ok(any('Max-Age=0' in v for v in logout.cookies),'logout expires browser cookie')
 replay=Client();replay.cookie=old_cookie
 assert_ok('Вход в панель' in replay.req()[1],'logged-out cookie cannot be reused')
 for kind in ['tracker','partner','route']:
  page=a.req('?page='+kind)[1]
  assert_ok(kind.upper()+'_a' in page and kind.upper()+'_b' not in page,kind+' list scoped')
  assert_ok(a.req('?page='+kind+'&edit='+kind+'_b')[0]==404,kind+' direct foreign GET blocked')
  assert_ok(admin.req('?page='+kind+'&edit='+kind+'_b')[0]==200,'admin sees '+kind)
 assert_ok(a.req('?page=users')[0]==403,'accounts page admin only')
 assert_ok('Последние действия' not in a.req('?page=settings')[1],'global audit hidden')
 page=a.req('?page=leads&state=sent&sort=external_id&dir=asc')[1]
 assert_ok('<th scope="col">Источник</th>' in page and '>Google Sheets</span>' in page
           and '>TikTok API</span>' not in page and '222222222' not in page,
           'duplicate TikTok notification preserves Sheets source and journal ownership')
 page=b.req('?page=leads')[1]
 assert_ok('class="badge source-tiktok">TikTok API</span>' in page and '111111111' not in page,
           'TikTok worker queue entry marks lead as TikTok API in the journal')
 conn=sqlite3.connect(work/'bridge.sqlite');ids=dict(conn.execute('SELECT route,id FROM leads'))
 # Postback format is owner-scoped and must not switch outbound integration.
 assert_ok('недоступна' in a.post(op='postback_provider',id='partner_b',postback_provider='skylead')[1],'foreign postback preference blocked')
 assert_ok('Неизвестная' in a.post(op='postback_provider',id='partner_a',postback_provider='bad')[1],'postback provider allowlist')
 a.post(op='postback_provider',id='partner_a',postback_provider='skylead')
 page=a.req('?page=partner&edit=partner_a')[1]
 assert_ok('value="skylead" selected' in page and 'clickid={subid}&amp;status={stage}&amp;leadid={id}' in page,'Skylead preference saved and guide rendered')
 a.post(op='postback_provider',id='partner_a',postback_provider='cashfactories')
 assert_ok('postback=cashfactories' in a.req('?page=partner&edit=partner_a')[1],'Cashfactories guide rendered')
 a.post(op='postback_provider',id='partner_a',postback_provider='lemonad')
 assert_ok('clickid={clickid}' in a.req('?page=partner&edit=partner_a')[1],'Lemonad guide restored')
 # Outbound adapter settings: immutable type, owner enforcement, new account default callback.
 assert_ok('Неизвестная' in a.post(op='save',kind='partner',name='BAD',type='invalid',token='test')[1],'outbound provider allowlist')
 assert_ok('создайте новую' in a.post(op='save',kind='partner',id='partner_a',name='PARTNER_a',type='skylead',token='test')[1],'existing outbound type immutable')
 for provider in ['skylead','cashfactories','offerstore']:
  a.post(op='save',kind='partner',name='OUT_'+provider,type=provider,token='test-token')
  pid=conn.execute("SELECT id FROM entities WHERE kind='partner' AND owner='buyer_a' ORDER BY rowid DESC LIMIT 1").fetchone()[0]
  page=a.req('?page=partner&edit='+pid)[1]
  assert_ok('value="'+provider+'" selected' in page and 'postback='+provider in page,'new partner adapter and callback '+provider)
  assert_ok(b.req('?page=partner&edit='+pid)[0]==404,'new adapter ownership '+provider)
  invalid=a.post(op='save',kind='route',name='INVALID_FLOW',tracker='tracker_a',partner=pid,campaign_key='key',offer_id='123',flow_id='')[1]
  assert_ok('числовые ID' in invalid,'missing flow blocked '+provider)
  data=dict(op='save',kind='route',name='IP_ROUTE',tracker='tracker_a',partner=pid,campaign_key='key',offer_id='123',flow_id='456',partner_ip_mode='country_random')
  assert_ok('Выберите страну' in a.post(**data)[1],'random IP requires country '+provider)
  data['partner_ip_mode']='unknown'
  assert_ok('режим IP' in a.post(**data)[1],'IP mode allowlist '+provider)
  a.post(op='save',kind='tracker',name='IP_TEST',version='v2',click_url='https://example.invalid/click',api_key='test')
  tid=conn.execute("SELECT id FROM entities WHERE kind='tracker' AND owner='buyer_a' ORDER BY rowid DESC LIMIT 1").fetchone()[0]
  data.update(partner_ip_mode='country_random',country='ZA',tracker=tid)
  page=a.post(**data)[1]
  assert_ok('value="country_random" selected' in page and 'value="ZA" selected' in page,'random IP mode saved '+provider)
  a.post(op='save',kind='partner',id=pid,name='OUT_'+provider,type=provider,account_type='agency',token='')
  page=a.req('?page=partner&edit='+pid)[1]
  assert_ok('value="agency" selected' in page and 'Автоматическая проверка через API агентства включена' in page,'agency saved with API status guide '+provider)
  data.update(name='AGENCY_ROUTE',flow_id='')
  page=a.post(**data)[1]
  assert_ok('value="AGENCY_ROUTE"' in page and 'hidden disabled' in page and 'Укажите числовые ID' not in page,'agency route accepts no flow '+provider)
  assert_ok('value="agency" selected' in a.req('?page=partner&edit='+pid)[1],'empty token retains credentials '+provider)

 a.post(op='save',kind='partner',name='AFF1_FIXTURE',type='aff1',token='AFF1FixtureKey')
 pid=conn.execute("SELECT id FROM entities WHERE kind='partner' AND owner='buyer_a' ORDER BY rowid DESC LIMIT 1").fetchone()[0]
 page=a.req('?page=partner&edit='+pid)[1]
 assert_ok('value="aff1" selected' in page and 'status={type}&amp;substatus={substatus}&amp;leadid={lead_hash}' in page
           and 'AFF1FixtureKey' not in page,'AFF1 account saves securely and displays the documented postback')
 a.post(op='save',kind='tracker',name='AFF1_TRACKER_FIXTURE',version='v2',click_url='https://example.invalid/click',api_key='test')
 tid=conn.execute("SELECT id FROM entities WHERE kind='tracker' AND owner='buyer_a' ORDER BY rowid DESC LIMIT 1").fetchone()[0]
 data=dict(op='save',kind='route',name='AFF1_ROUTE_FIXTURE',tracker=tid,partner=pid,campaign_key='key',aff1_flow='AAAA0001',aff1_country='za')
 page=a.post(**data)[1]
 assert_ok('value="AFF1_ROUTE_FIXTURE"' in page and 'name="aff1_country" value="ZA"' in page,'AFF1 route saves with a flow hash and no numeric offer ID')
 assert_ok('Укажите один хеш AFF1' in a.post(**dict(data,aff1_target='AAAA0002'))[1],'AFF1 route rejects conflicting destination hashes')
 assert_ok(b.req('?page=partner&edit='+pid)[0]==404,'AFF1 account is owner scoped')

 # Announcements are admin-published, acknowledged per user and version, never by viewing.
 banner='id="script-update-notice"'
 assert_ok('Уведомить об обновлении Apps Script' in admin.req('?page=settings')[1],'admin has script announcement controls')
 assert_ok('Уведомить об обновлении Apps Script' not in a.req('?page=settings')[1],'buyer has no publish controls')
 assert_ok(banner in admin.req('?page=settings&preview_script_notice=1')[1],'admin preview renders notification')
 assert_ok(banner not in a.req('?preview_script_notice=1')[1],'buyer cannot force preview')
 assert_ok(conn.execute("SELECT count(*) FROM settings WHERE k='script_notice'").fetchone()[0]==0,'preview does not publish')
 assert_ok('только администратору' in a.post(op='script_notice_publish',notice_id='')[1],'buyer cannot publish')
 admin.req(data={'csrf':'wrong','op':'script_notice_publish','notice_id':''})
 assert_ok(conn.execute("SELECT count(*) FROM settings WHERE k='script_notice'").fetchone()[0]==0,'publish requires CSRF')
 admin.post(op='script_notice_publish',notice_id='')
 notice=json.loads(conn.execute("SELECT v FROM settings WHERE k='script_notice'").fetchone()[0]);first_notice=notice['id']
 assert_ok(banner in a.req()[1] and banner in b.req()[1],'publication shown to both buyers')
 assert_ok(banner not in Client().req()[1],'anonymous page hides announcement')
 admin.post(op='script_notice_publish',notice_id='')
 assert_ok(json.loads(conn.execute("SELECT v FROM settings WHERE k='script_notice'").fetchone()[0])['id']==first_notice,'refresh of publish form cannot republish')
 a.post(op='script_notice_ack',notice_id=first_notice,uid='buyer_b')
 assert_ok(banner not in a.req()[1] and banner in b.req()[1],'acknowledgement affects only signed-in user')
 admin.post(op='script_notice_publish',notice_id=first_notice)
 next_notice=json.loads(conn.execute("SELECT v FROM settings WHERE k='script_notice'").fetchone()[0])['id']
 a.post(op='script_notice_ack',notice_id=first_notice)
 assert_ok(banner in a.req()[1],'new publication reappears and old acknowledgement cannot hide it')
 a.post(op='script_notice_withdraw',notice_id=next_notice)
 assert_ok(banner in b.req()[1],'buyer cannot withdraw announcement')
 admin.post(op='script_notice_withdraw',notice_id=next_notice)
 assert_ok(banner not in a.req()[1] and banner not in b.req()[1],'admin withdrawal hides notification for everyone')
 assert_ok('Europe/Moscow (Москва' in a.req('?page=settings')[1], 'timezone settings available to buyer')
 a.post(op='timezone',timezone='UTC',id='buyer_b',owner='buyer_b')
 assert_ok(conn.execute("SELECT v FROM settings WHERE k='timezone_buyer_a'").fetchone()[0]=='UTC','timezone saved for session owner')
 assert_ok(conn.execute("SELECT v FROM settings WHERE k='timezone_buyer_b'").fetchone() is None,'timezone cannot change another user')
 assert_ok('Время — UTC' in a.req('?page=leads')[1] and 'Время — Europe/Moscow' in b.req('?page=leads')[1],'personal timezone displayed independently')
 a.post(op='timezone',timezone='Invalid/Zone')
 assert_ok(conn.execute("SELECT v FROM settings WHERE k='timezone_buyer_a'").fetchone()[0]=='UTC','invalid timezone rejected')
 a.post(op='timezone',timezone='Europe/Moscow')

 assert_ok('111111111' in a.req('?page=leads')[1] and '222222222' not in a.req('?page=leads')[1],'lead list scoped')
 assert_ok(a.req('?page=leads&id='+ids['route_b'])[0]==404,'foreign lead detail blocked')
 assert_ok('PRIVATE_RESPONSE_a' not in a.req('?page=leads&id='+ids['route_a'])[1],'raw external responses admin only')
 for op in ['duplicate','rotate','diagnose']:
  assert_ok('недоступна' in a.post(op=op,id='route_b')[1],op+' foreign route blocked')
 for kind in ['tracker','partner','route']:
  assert_ok('недоступна' in a.post(op='save',kind=kind,id=kind+'_b',name='ATTACK')[1],'foreign '+kind+' update blocked')
 assert_ok('недоступна' in a.post(op='reconcile',id=ids['route_b'],decision='sent',verified='yes',reference='attack')[1],'foreign reconcile blocked')
 assert_ok('только администратору' in a.post(op='user_save',login='hacker',name='ATTACK',role='admin',password='password-long-123',active='on')[1],'buyer cannot create admin')
 assert_ok('только администратору' in a.post(op='assign_route',id='route_b',owner='buyer_a')[1],'buyer cannot transfer route')
 assert_ok('Недопустимый владелец' in a.post(op='save',kind='tracker',id='',name='ATTACK',owner='buyer_b')[1],'forged owner rejected')
 assert_ok('недоступна' in a.post(op='save',kind='route',id='',name='ATTACK',tracker='tracker_b',partner='partner_a')[1],'foreign dependency rejected')
 # Creating own resources assigns the logged-in user even without an owner field.
 own_before=conn.execute("SELECT count(*) FROM entities WHERE owner='buyer_a' AND kind='tracker'").fetchone()[0]
 a.post(op='save',kind='tracker',name='OWN_NEW',version='v1',click_url='https://example.invalid/click.php',api_key='own-key')
 assert_ok(conn.execute("SELECT count(*) FROM entities WHERE owner='buyer_a' AND kind='tracker'").fetchone()[0]==own_before+1,'new resource assigned to session owner')
 # Administrator manages buyer accounts, preserving an omitted password on edit.
 admin.post(op='user_save',login='buyer-c',name='Buyer c',role='buyer',password='buyer-password-123',active='on')
 c=Client();assert_ok('Вход в панель' not in c.login('buyer-c','buyer-password-123')[1],'admin-created account can log in')
 uid=conn.execute("SELECT id FROM users WHERE login='buyer-c'").fetchone()[0]
 admin.post(op='user_save',id=uid,name='Buyer c renamed',role='buyer',password='',active='on')
 assert_ok('Buyer c renamed' in c.req()[1],'empty password edit preserves login')
 # Admin can move a whole isolated route; old API key and old UI access are revoked.
 admin.post(op='assign_route',id='route_a',owner=uid)
 assert_ok(a.req('?page=route&edit=route_a')[0]==404,'transfer revokes prior owner')
 assert_ok('ROUTE_a' in c.req('?page=route')[1],'transfer grants new owner')
 payload=json.dumps({'route_id':'route_a','op':'check'}).encode()
 assert_ok(Client().req(data=payload,headers={'Content-Type':'application/json','X-Bridge-Secret':'a'*64})[0]==401,'transfer rotates API secret')
 assert_ok(c.req('?page=leads&id='+ids['route_a'])[0]==200,'lead history follows route ownership')
 # Duplicating an owned route preserves configuration, increments names and isolates its secret.
 inspect=work/'inspect-route.php'
 inspect.write_text("<?php define('BRIDGE_TEST',true);require $argv[1];echo json_encode(entity($argv[2],'route'));",encoding='utf8')
 def route_data(rid):return json.loads(subprocess.check_output(['php',str(inspect),str(root/'action.php'),rid],env=env))
 source=route_data('route_a');copies=[]
 before=conn.execute("SELECT count(*) FROM entities WHERE kind='route'").fetchone()[0]
 c.req(data={'csrf':'wrong','op':'duplicate','id':'route_a'})
 assert_ok(conn.execute("SELECT count(*) FROM entities WHERE kind='route'").fetchone()[0]==before,'duplicate requires CSRF')
 c.req('?page=route')
 for n,source_id in enumerate(['route_a','route_a',None],1):
  page=c.post(op='duplicate',id=source_id or copies[-1])[1]
  rid=conn.execute("SELECT id FROM entities WHERE kind='route' AND owner=? ORDER BY rowid DESC LIMIT 1",(uid,)).fetchone()[0];copies.append(rid)
  data=route_data(rid)
  assert_ok(data['name']=='ROUTE_a copy'+str(n),'copy numbering '+str(n))
  assert_ok(data['secret']!=source['secret'] and len(data['secret'])==64,'copy has new secret')
  assert_ok({k:v for k,v in data.items() if k not in ['name','secret']}=={k:v for k,v in source.items() if k not in ['name','secret']},'copy preserves all route settings')
  assert_ok(a.req('?page=route&edit='+rid)[0]==404,'copy stays with owner')
 assert_ok(len({route_data(rid)['secret'] for rid in copies})==3,'copies have distinct secrets')
 assert_ok(conn.execute('SELECT count(*) FROM leads').fetchone()[0]==len(ids),'no leads copied or sent')
 # Password reset and disabling immediately invalidate existing sessions.
 admin.post(op='user_save',id='buyer_b',name='Buyer b',role='buyer',password='reset-password-123',active='on')
 assert_ok('Вход в панель' in b.req()[1],'password reset invalidates session')
 assert_ok('Вход в панель' not in b.login('buyer-b','reset-password-123')[1],'reset password works')
 admin.post(op='user_save',id='buyer_b',name='Buyer b',role='buyer',password='')
 assert_ok('Вход в панель' in b.req()[1],'disable invalidates session')
 assert_ok(Client().req(data=json.dumps({'route_id':'route_b','op':'check'}).encode(),headers={'Content-Type':'application/json','X-Bridge-Secret':'b'*64})[0]==403,'disabled account API blocked')
 assert_ok('Свои права' in admin.post(op='user_save',id='admin',name='Admin',role='buyer',password='')[1],'cannot remove own admin access')
 assert_ok(conn.execute('pragma integrity_check').fetchone()[0]=='ok','integrity after account operations')
 # New Google integration remains owner-scoped and protected by panel CSRF.
 assert_ok('Form ID необязателен' in c.req('?page=setup')[1],'setup explains optional Form ID')
 settings=c.req('?page=settings')[1]
 assert_ok('Мой Google-аккаунт' in settings and 'Подключить мой Google-аккаунт' in settings,'buyer sees personal Google settings before app setup')
 assert_ok('Client secret' not in settings,'buyer cannot see Google admin settings')
 c.post(op='google_config',client_id='x',client_secret='x',picker_key='x',project='123')
 assert_ok(conn.execute("SELECT count(*) FROM settings WHERE k='google_config'").fetchone()[0]==0,'buyer cannot configure Google app')
 admin.req(data={'csrf':'wrong','op':'google_config','client_id':'x','client_secret':'x','picker_key':'x','project':'123'})
 assert_ok(conn.execute("SELECT count(*) FROM settings WHERE k='google_config'").fetchone()[0]==0,'Google settings require CSRF')
 assert_ok('Подключение недоступно' in c.post(op='google_toggle',source='foreign-source')[1],'unknown Google source rejected')
 assert_ok('Подключение недоступно' in c.post(op='google_set_active',source='foreign-source',enabled='1')[1],'explicit start rejects inaccessible source')
 before=conn.execute('SELECT count(*) FROM audit').fetchone()[0]
 c.req(data={'csrf':'wrong','op':'google_set_active','source':'foreign-source','enabled':'1'})
 assert_ok(conn.execute('SELECT count(*) FROM audit').fetchone()[0]==before,'start with invalid CSRF performs no mutation')
 c.req(data={'csrf':'wrong','op':'google_create','route':'route_b'})
 assert_ok(conn.execute('SELECT count(*) FROM sheet_creations').fetchone()[0]==0,'table creation requires CSRF before external calls')
 assert_ok('Запись не найдена или недоступна' in c.post(op='google_create',route='route_b')[1],'buyer cannot create table for foreign route')
 assert_ok(conn.execute('SELECT count(*) FROM sheet_creations').fetchone()[0]==0,'foreign route creates no pending operation')
 assert_ok(c.req('?page=setup&route=route_b')[0]==404,'foreign route context rejected on setup')
 admin.post(op='google_config',client_id='test-client.apps.googleusercontent.com',client_secret='fixture-google-secret',picker_key='test-key',project='123')
 route_page='?page=route&edit='+copies[-1]
 c.req(route_page)
 status,handoff=c.req(route_page,dict(csrf=c.csrf,op='google_begin',route=copies[-1]))
 link=re.search(r'<a href="([^"]+)">Продолжить в Google</a>',handoff)
 assert_ok(status==200 and link and 'location.replace(' in handoff,'Google starts with a local document and fallback link')
 auth_url=urllib.parse.urlsplit(html.unescape(link.group(1)))
 oauth=urllib.parse.parse_qs(auth_url.query)
 assert_ok(auth_url.hostname=='accounts.google.com' and oauth['code_challenge_method']==['S256'] and oauth['prompt']==['consent select_account'],'Google handoff preserves OAuth checks')
 state=oauth['state'][0]
 callback='?'+urllib.parse.urlencode(dict(google='callback',state=state,error='access_denied'))
 _,landing=Client().req(callback)
 assert_ok('Продолжить в Lead Bridge' in landing,'Google callback landing works without a session cookie')
 _,_,finish=landing.partition('href="')
 finish=html.unescape(finish.split('"',1)[0])
 assert_ok('Доступ Google не предоставлен' in c.req(finish)[1],'buyer sees consent refusal on return')
 logs='\n'.join(line for line in (work/'server.log').read_text().splitlines() if 'Lead Bridge Google' in line)
 assert_ok('oauth_handoff' in logs and 'oauth_callback_arrived' in logs and 'oauth_provider_error' in logs and 'fixture-google-secret' not in logs and state not in logs,'Google handoff and refusal events omit the OAuth secret')

 assert_ok('Удалить связку' in c.req(route_page)[1],'delete available on route card')
 c.req(route_page,dict(csrf=c.csrf,op='delete_route',id=copies[-1]))
 a.post(op='delete_route',id=copies[-1],confirm_delete='yes')
 c.req(route_page,dict(csrf='wrong',op='delete_route',id=copies[-1],confirm_delete='yes'))
 assert_ok(conn.execute('SELECT count(*) FROM deleted_routes').fetchone()[0]==0,'delete requires confirmation, ownership and CSRF')
 conn.execute('INSERT INTO sheet_sources(id,owner,spreadsheet,sheet,route,data,active) VALUES(?,?,?,?,?,?,1)',('fixture-source',uid,'private_fixture','0','route_a','unused'))
 conn.commit()
 c.post(op='delete_route',id='route_a',confirm_delete='yes')
 assert_ok(c.req('?page=route&edit=route_a')[0]==404 and not re.search(r'[?&]edit=route_a["&]',c.req('?page=route')[1]),'deleted route disappears from working pages')
 assert_ok(conn.execute("SELECT active FROM sheet_sources WHERE id='fixture-source'").fetchone()[0]==0,'deleted route pauses its source')
 assert_ok(c.req('?page=leads&id='+ids['route_a'])[0]==200,'route owner retains historical lead visibility')
 api_headers={'Content-Type':'application/json','X-Bridge-Secret':route_data('route_a')['secret']}
 status,body=Client().req(data=json.dumps({'route_id':'route_a','op':'check'}).encode(),headers=api_headers)
 assert_ok(status==200 and json.loads(body)['active'] is False,'deleted route reports inactive')
 status,body=Client().req(data=json.dumps({'route_id':'route_a','lead_id':'999999999','phone':'+254700000001'}).encode(),headers=api_headers)
 assert_ok(status==400 and 'Связка удалена' in body and conn.execute('SELECT count(*) FROM leads').fetchone()[0]==len(ids),'deleted route cannot enqueue')
 print('ALL ACCOUNT HTTP TESTS PASSED')
finally:
 server.terminate();server.wait(timeout=10);log.close()
