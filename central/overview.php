<?php
function overviewEmpty(): array {return ['total'=>0,'sent'=>0,'pending'=>0,'review'=>0,'approved'=>0,'rejected'=>0,'trash'=>0,'new'=>0,'hold'=>0,'unknown'=>0];}
function overviewRate(array $v): ?float {$n=$v['approved']+$v['rejected']+$v['trash'];return $n?100*$v['approved']/$n:null;}
function overviewPeriod(int $days,?DateTimeImmutable $now=null): array {
    $zone=new DateTimeZone(userTimezone());
    $end=($now??new DateTimeImmutable())->setTimezone($zone);
    return [$end->setTime(0,0)->modify('-'.($days-1).' days'),$end];
}
function overviewDateBounds(array $period): array {
    [$start,$end]=$period;
    $utc=new DateTimeZone('UTC');
    return [$start->setTimezone($utc)->format('c'),$end->modify('+1 second')->setTimezone($utc)->format('c')];
}
function overviewData(array $query,?DateTimeImmutable $now=null): array {
    $me=requireUser();$admin=isAdmin();
    $days=in_array($query['days']??'',['1','7','30','90'],true)?(int)$query['days']:1;
    [$start,$now]=overviewPeriod($days,$now);
    $owner=$admin&&is_string($query['owner']??null)?$query['owner']:($admin?'':$me['id']);
    if($admin&&$owner!==''&&!sql('SELECT 1 FROM users WHERE id=?',[$owner])->fetchColumn())throw new InvalidArgumentException('Пользователь не найден');
    $where='l.created>=? AND l.created<?';$args=overviewDateBounds([$start,$now]);
    if($owner!==''){$where.=' AND e.owner=?';$args[]=$owner;}
    $offset=$now->getTimezone()->getName()==='Europe/Moscow'?'+3 hours':'+0 hours';
    $sourceSql=leadSourceSql();
    $rows=sql("SELECT date(l.created,'$offset') day,l.route,e.owner,u.login,l.state,COALESCE(p.status,'') crm,
        $sourceSql AS source,COUNT(*) n FROM leads l JOIN entities e ON e.id=l.route AND e.kind='route'
        LEFT JOIN users u ON u.id=e.owner LEFT JOIN partner_status p ON p.lead=l.id
        WHERE $where GROUP BY day,l.route,e.owner,u.login,l.state,crm,source",$args);
    $total=overviewEmpty();$daily=[];$buyers=[];$routes=[];$sources=array_fill_keys(array_keys(leadSourceLabels()),overviewEmpty());
    for($i=0;$i<$days;$i++)$daily[$start->modify('+'.$i.' days')->format('Y-m-d')]=overviewEmpty();
    foreach($rows as $row){
        $n=(int)$row['n'];$v=overviewEmpty();$v['total']=$n;
        $state=$row['state'];$v[$state==='sent'?'sent':(in_array($state,['queued','click_ready','binom_pending','partner_pending'],true)?'pending':'review')]=$n;
        $status=$row['crm'];$v[in_array($status,['approved','paid'],true)?'approved':(in_array($status,['new','hold','rejected','trash'],true)?$status:'unknown')]=$n;
        if(!isset($buyers[$row['owner']]))$buyers[$row['owner']]=['name'=>$row['login']?:'Без пользователя']+overviewEmpty();
        if(!isset($routes[$row['route']]))$routes[$row['route']]=['owner'=>$row['owner']]+overviewEmpty();
        foreach($v as $k=>$value){$total[$k]+=$value;$daily[$row['day']][$k]+=$value;$buyers[$row['owner']][$k]+=$value;$routes[$row['route']][$k]+=$value;$sources[$row['source']][$k]+=$value;}
    }
    $entities=uiEntities('route',true);
    $archived=array_fill_keys(sql('SELECT id FROM archived_routes')->fetchAll(PDO::FETCH_COLUMN),true);
    $deleted=array_fill_keys(sql('SELECT id FROM deleted_routes')->fetchAll(PDO::FETCH_COLUMN),true);
    foreach($routes as $id=>&$route){
        $route['name']=$entities[$id]['name']??'Связка';
        $route['archived']=isset($archived[$id]);
        $route['deleted']=isset($deleted[$id]);
    }
    unset($route);
    $rank=in_array($query['rank']??'',['total','approved','review'],true)?$query['rank']:'review';
    $sort=fn($a,$b)=>($b[$rank]<=>$a[$rank])?:strcmp($a['name'],$b['name']);uasort($buyers,$sort);uasort($routes,$sort);
    return compact('admin','owner','days','start','now','total','daily','buyers','routes','sources','rank');
}
function overviewNumber(int $n): string {return number_format($n,0,',',' ');}
function overviewPercent(?float $n): string {return $n===null?'—':number_format($n,1,',',' ').'%';}
function overviewChart(array $daily): void {
    $peak=max(1,...array_column($daily,'total'));$count=count($daily);$step=800/$count;$bar=min(32,$step*.7);$x=50;
    echo '<svg class="ov-chart" viewBox="0 0 900 250" role="img" aria-labelledby="ov-chart-title"><title id="ov-chart-title">Лиды по дате поступления. Зелёный — приняты ПП, синий — в обработке, оранжевый — нужна проверка.</title>';
    for($i=0;$i<=4;$i++){$y=200-$i*42;echo '<line x1="45" x2="860" y1="'.$y.'" y2="'.$y.'" stroke="#e9eef5"/><text x="38" y="'.($y+4).'" text-anchor="end">'.overviewNumber((int)ceil($peak*$i/4)).'</text>';}
    $index=0;foreach($daily as $day=>$v){$y=200;$label=substr($day,8,2).'.'.substr($day,5,2);$tip=$label.': всего '.$v['total'].', принято '.$v['sent'].', в обработке '.$v['pending'].', проверка '.$v['review'];
        echo '<g tabindex="0" role="img" aria-label="'.h($tip).'"><title>'.h($tip).'</title>';
        foreach(['sent'=>'#23a38c','pending'=>'#477de7','review'=>'#e9a23b'] as $key=>$color){$height=168*$v[$key]/$peak;$y-=$height;echo '<rect x="'.($x+($step-$bar)/2).'" y="'.$y.'" width="'.$bar.'" height="'.$height.'" rx="2" fill="'.$color.'"/>';}
        echo '</g>';if($index%max(1,(int)ceil($count/10))===0||$index===$count-1)echo '<text x="'.($x+$step/2).'" y="224" text-anchor="middle">'.$label.'</text>';$x+=$step;$index++;
    }echo '</svg>';
}
function overviewLeadUrl(array $filters): string {
    return '?'.http_build_query(['page'=>'leads']+array_filter($filters,static fn($value)=>$value!==''));
}
function overviewTable(array $rows,bool $buyers,string $owner,int $days=1): void {
    echo '<div class="scroll"><table><thead><tr><th>'.($buyers?'Баер':'Связка').'</th><th>Лиды</th><th>Принято ПП</th><th>Апрувы</th><th>Нужна проверка</th><th>Апрув %</th></tr></thead><tbody>';
    foreach($rows as $id=>$v){
        $url=$buyers?'?'.http_build_query(['page'=>'overview','days'=>$days,'owner'=>$id,'rank'=>$_GET['rank']??'review'])
            :'?page=route&edit='.rawurlencode($id);
        $scope=$buyers?['owner'=>$id,'days'=>$days]:['owner'=>$owner,'route'=>$id,'days'=>$days];
        $name=!empty($v['deleted'])?h($v['name']):'<a href="'.h($url).'">'.h($v['name']).'</a>';
        if(!empty($v['archived']))$name.=' <span class="badge">Архив</span>';
        echo '<tr><th scope="row">'.$name.'</th><td><a href="'.h(overviewLeadUrl($scope)).'">'.overviewNumber($v['total']).'</a></td>';
        echo '<td>'.overviewNumber($v['sent']).'</td><td class="ov-green">'.overviewNumber($v['approved']).'</td>';
        echo '<td>'.($v['review']?'<a class="badge warn" aria-label="'.h('Проверить заявки · '.$v['name']).'" href="'.h(overviewLeadUrl($scope+['state'=>'review'])).'">'.overviewNumber($v['review']).'</a>':'0').'</td>';
        echo '<td>'.overviewPercent(overviewRate($v)).'</td></tr>';
    }
    if(!$rows)echo '<tr><td colspan="6" class="muted">За выбранный период лидов нет.</td></tr>';
    echo '</tbody></table></div>';
}
function overviewPanel(?array $queue=null): void {
    $d=overviewData($_GET);$v=$d['total'];
    $scope=['owner'=>$d['admin']?$d['owner']:'','days'=>$d['days']];
    ?>
    <style>
    .ov-toolbar{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));align-items:end;gap:12px}
    .ov-toolbar label{margin:0}.ov-toolbar button{justify-self:start}
    .ov-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:18px 0}
    .ov-kpi{display:block;color:inherit;background:#f5f8fc;border:1px solid #e4ebf4;border-radius:10px;padding:14px}
    .ov-kpi strong{display:block;font-size:28px;line-height:1.35}.ov-kpi small{color:#5d718d}.ov-kpi-warn{background:#fff5e3;border-color:#f1d9a8}
    a.ov-kpi:hover{border-color:#6185db}.ov-green{color:#168b74}
    .ov-sections{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:20px;margin-top:12px}
    .ov-chart{width:100%;height:auto;min-width:540px}.ov-chart text{font:11px system-ui;fill:#718096}.ov-chart g:focus{outline:2px solid #477de7}
    .ov-legend{display:flex;gap:16px;flex-wrap:wrap;font-size:12px;color:#62748c}.ov-dot{display:inline-block;width:9px;height:9px;border-radius:50%;margin-right:5px}
    .ov-status-row{display:flex;justify-content:space-between;padding:8px 0;border-bottom:1px solid #edf0f5}
    .ov-table th[scope="row"]{text-transform:none;letter-spacing:normal;color:inherit;font-size:13px}
    .ov-table .badge{white-space:nowrap}.ov-source-list th[scope="row"]{text-transform:none;letter-spacing:normal}
    .ov-summary-actions{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px}
    .ov-summary-actions h2{margin:0}.ov-kpis a:focus-visible,.ov-table a:focus-visible{outline:2px solid #265edb;outline-offset:3px}
    .ov-queue-footer{display:flex;flex-wrap:wrap;gap:8px 24px;margin-top:12px;font-size:13px}
    </style>
    <?php queueMonitorPanel(true,$queue);?>
    <section class="card" id="overview-results" aria-labelledby="overview-results-title">
        <div class="ov-summary-actions"><h2 id="overview-results-title">Лиды за период</h2>
            <a href="<?=h(overviewLeadUrl($scope))?>">Открыть журнал лидов →</a>
        </div>
        <form class="ov-toolbar" method="get" action="#overview-results">
            <input type="hidden" name="page" value="overview">
            <?php options('days','Период',['1'=>'Сегодня','7'=>'7 дней','30'=>'30 дней','90'=>'90 дней'],(string)$d['days']);
            if($d['admin'])options('owner','Пользователь',[''=>'Все пользователи']+accountOptions(),$d['owner'],false);
            options('rank','Порядок связок',['review'=>'Сначала нужна проверка','total'=>'По количеству лидов','approved'=>'По апрувам'],$d['rank']);?>
            <button type="submit">Показать</button>
        </form>
        <p class="muted"><?=$d['start']->format('d.m.Y')?> — <?=$d['now']->format('d.m.Y')?> · <?=h(userTimezone())?></p>
        <div class="ov-kpis">
            <a class="ov-kpi" href="<?=h(overviewLeadUrl($scope))?>">Поступило<strong><?=overviewNumber($v['total'])?></strong><small>За выбранный период</small></a>
            <a class="ov-kpi" href="<?=h(overviewLeadUrl($scope+['state'=>'sent']))?>">Принято ПП<strong><?=overviewNumber($v['sent'])?></strong><small>Доля от поступивших <?=overviewPercent($v['total']?100*$v['sent']/$v['total']:null)?></small></a>
            <a class="ov-kpi<?=$v['review']?' ov-kpi-warn':''?>" href="<?=h(overviewLeadUrl($scope+['state'=>'review']))?>">Нужна проверка<strong><?=overviewNumber($v['review'])?></strong><small>В обработке <?=overviewNumber($v['pending'])?></small></a>
            <div class="ov-kpi">Апрувы<strong><?=overviewNumber($v['approved'])?></strong><small>Доля по решениям ПП <?=overviewPercent(overviewRate($v))?></small></div>
        </div>
        <table class="ov-source-list"><thead><tr><th scope="col">Источник</th><th scope="col">Поступило</th><th scope="col">Принято ПП</th><th scope="col">Нужна проверка</th></tr></thead><tbody>
        <?php foreach($d['sources'] as $source=>$counts):$sourceScope=$scope+['source'=>$source];?>
            <tr><th scope="row"><?=leadSourceBadge($source)?></th>
                <td><a href="<?=h(overviewLeadUrl($sourceScope))?>"><?=overviewNumber($counts['total'])?></a></td>
                <td><?=overviewNumber($counts['sent'])?></td>
                <td><?php if($counts['review']):?><a class="badge warn" href="<?=h(overviewLeadUrl($sourceScope+['state'=>'review']))?>"><?=overviewNumber($counts['review'])?></a><?php else:?>0<?php endif;?></td>
            </tr>
        <?php endforeach;?>
        </tbody></table>
    </section>
    <section class="card ov-table">
        <div class="ov-summary-actions"><h2>Работа по связкам</h2><a href="?page=route">Открыть связки →</a></div>
        <?php overviewTable(array_slice($d['routes'],0,10,true),false,$scope['owner'],$d['days']);
        if(count($d['routes'])>10){echo '<details><summary>Остальные связки</summary>';overviewTable(array_slice($d['routes'],10,null,true),false,$scope['owner'],$d['days']);echo '</details>';}?>
    </section>
    <?php if($d['admin']):?>
        <details class="card ov-table"><summary>Результаты по баерам</summary><?php overviewTable($d['buyers'],true,$d['owner'],$d['days']);?></details>
    <?php endif;?>
    <details class="card"><summary>Динамика и статусы партнёрки</summary>
        <div class="ov-sections">
            <section><h2>Динамика лидов</h2><div class="ov-legend">
                <?php foreach(['Принято ПП'=>'#23a38c','В обработке'=>'#477de7','Нужна проверка'=>'#e9a23b'] as $label=>$color)echo '<span><i class="ov-dot" style="background:'.$color.'"></i>'.$label.'</span>';?>
                </div><div class="scroll"><?php overviewChart($d['daily']);?></div>
                <details><summary>Данные графика</summary><?php overviewTableDays($d['daily']);?></details>
            </section>
            <section><h2>Статусы партнёрки</h2>
                <?php foreach(['approved'=>'Апрув / оплачен','new'=>'Ожидание','hold'=>'Холд','rejected'=>'Отказ','trash'=>'Треш','unknown'=>'Нет статуса'] as $key=>$label){?>
                    <div class="ov-status-row"><span><?=h($label)?></span><strong><?=overviewNumber($v[$key])?></strong></div>
                <?php }?>
                <p class="muted">Апрув % считается по решениям ПП: апрувам, отказам и трешу.</p>
            </section>
        </div>
    </details>
    <?php
}
function overviewTableDays(array $daily): void {
    echo '<div class="scroll"><table><tr><th>Дата</th><th>Всего</th><th>Принято</th><th>В обработке</th><th>Проверка</th></tr>';foreach($daily as $date=>$v)echo '<tr><td>'.date('d.m.Y',strtotime($date)).'</td><td>'.$v['total'].'</td><td>'.$v['sent'].'</td><td>'.$v['pending'].'</td><td>'.$v['review'].'</td></tr>';echo '</table></div>';
}
