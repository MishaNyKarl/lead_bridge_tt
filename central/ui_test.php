<?php
define('BRIDGE_TEST',true);require __DIR__.'/action.php';
$dir=sys_get_temp_dir().'/bridge-ui-'.bin2hex(random_bytes(6));mkdir($dir,0700);putenv('BRIDGE_DATA='.$dir);file_put_contents($dir.'/master.key',random_bytes(32));
function test($value,$label){if(!$value)throw new RuntimeException($label);echo "PASS $label\n";}
test(displayDate('2026-09-18T18:12:21+00:00','UTC')==='18:12:21 18.09.2026','date format with UTC preserved');
test(displayDate('2026-09-18T21:12:21+03:00','UTC')==='18:12:21 18.09.2026','timezone conversion explicit');
test(displayDate('2026-09-18T22:12:21+00:00')==='01:12:21 19.09.2026','Moscow default crosses midnight');
$_GET=['page'=>'leads','owner'=>'u','state'=>'sent'];$cols=['created'];
test(str_contains(sortHeading('created','Date',$cols),'dir=asc'),'first sort ascending');
$_GET['sort']='created';$_GET['dir']='asc';test(str_contains(sortHeading('created','Date',$cols),'dir=desc'),'second sort descending');
$_GET['dir']='desc';$header=sortHeading('created','Date',$cols);test(!str_contains($header,'dir=')&&str_contains($header,'owner=u'),'third sort resets and retains filters');
$_GET=['sort'=>'created; DROP TABLE leads','dir'=>'asc'];test(leadOrder([])==='created DESC,id DESC','sort allowlist');
foreach(['2','10000000000000000001','10'] as $i)sql('INSERT INTO leads(id,route,external_id,fingerprint,state,payload,snapshot,created,updated) VALUES(?,?,?,?,?,?,?,?,?)',[$i,'r',$i,'f','sent','','','2026-09-18','now']);
$_GET=['sort'=>'external_id','dir'=>'asc'];$ids=sql('SELECT external_id FROM leads ORDER BY '.leadOrder([]))->fetchAll(PDO::FETCH_COLUMN);test($ids===['2','10','10000000000000000001'],'large lead IDs sort without float precision loss');
$_GET=['page'=>'route'];test(str_contains(fieldHelp('campaign_key','Campaign'),'key='),'field instructions included');test(str_contains(uiIcon('settings'),'<svg'),'Lucide icon embedded');
$rows=['b'=>['name'=>'Бета'],'a'=>['name'=>'альфа']];$_GET=['sort'=>'name','dir'=>'asc'];test(array_keys(sortedEntities($rows,'partner',false))===['a','b'],'Cyrillic sorting');

if(countryOptions()["ZA"]!=="ЮАР"||countryOptions("AU")["AU"]!=="AU")throw new RuntimeException("Country selector must preserve existing ISO codes");

test(routeCopyName('Test',['Test copy1','Test copy3'])==='Test copy4','copy numbering uses highest suffix');
test(routeCopyName('Test copy3',['Test copy1','Test copy3'])==='Test copy4','copy of copy retains base');
test(strlen(routeCopyName(str_repeat('Я',125),[]))<=250,'long copy name remains editable');
test(str_contains(uiIcon('copy'),'<svg'),'Lucide copy icon embedded');
ob_start();buyerManual();$guide=ob_get_clean();
[$sheetsGuide,$apiGuide]=explode('<section id="help-api" hidden>',$guide,2);
test(str_contains($sheetsGuide,'id="help-sheets"')&&str_contains($sheetsGuide,'Google Sheets'),'Sheets guidance remains available in buyer help');
test(str_contains($apiGuide,'View details → Link accounts → Advertiser accounts')
    &&str_contains($apiGuide,'Проверить и подготовить')&&str_contains($apiGuide,'повтора Lead ID')
    &&str_contains($apiGuide,'Включить приём для готовых кабинетов')&&str_contains($apiGuide,'Проверьте первый реальный лид')
    &&!str_contains($apiGuide,'создать тестовый лид'),'API help covers the batch check and separate activation with a real lead');

$_SESSION['csrf']='batch-test-token';
$GLOBALS['bridge_nonce']='batch-test-nonce';
$_GET=['form_id'=>'9223372036854775808'];
ob_start();
tiktokIntakeBatchCard(['9223372036854775809'=>'Север','9223372036854775810'=>'Юг'],['route'=>'Тестовая связка','override'=>'Другая связка'],'route',[
    'manual-fixture'=>['name'=>'Северный БЦ','manual'=>true,'accounts'=>['9223372036854775809'=>'','9223372036854775811'=>'']]
],'manual-fixture');
$batchHtml=ob_get_clean();
test(str_contains($batchHtml,'БЦ для группового подключения')
    &&str_contains($batchHtml,'value="manual-fixture" selected')
    &&str_contains($batchHtml,'name="batch_form" value="9223372036854775808"'),
    'bulk form shows the saved center and retains a long Form ID');
preg_match('/data-batch-centers="([^"]+)"/',$batchHtml,$batchData);
test(json_decode(html_entity_decode($batchData[1]),true,512,JSON_THROW_ON_ERROR)
    ===['manual-fixture'=>['9223372036854775809']],
    'bulk center membership includes only available cabinet IDs as strings');

test(str_contains($batchHtml,'data-batch-route aria-label="Связка для Север"')
    &&str_contains($batchHtml,'value="override">Другая связка'),
    'selected cabinet can choose a route override using only the buyer route options');
