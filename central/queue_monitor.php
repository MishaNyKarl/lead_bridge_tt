<?php
const QUEUE_MONITOR_DELAY=300;
const QUEUE_MONITOR_LIMIT_WINDOW=1800;

function queueMonitorTikTokLimit(string $app,string $owner,mixed $http,mixed $code,?int $now=null): void {
    if(!in_array($http,[429,'429'],true)&&!in_array($code,[40016,40100,40133,'40016','40100','40133'],true))return;
    if($app===''||$owner==='')return;
    $now??=time();
    try{
        sql('INSERT INTO queue_tiktok_limits(app,owner,seen) VALUES(?,?,?)',[$app,$owner,$now]);
        sql('DELETE FROM queue_tiktok_limits WHERE seen<?',[$now-QUEUE_MONITOR_LIMIT_WINDOW]);
    }catch(Throwable $e){error_log('Lead Bridge: не удалось записать ограничение TikTok API');}
}

function queueMonitorStatus(array $user,?int $now=null): array {
    $now??=time();
    $owner=$user['role']==='admin'?null:$user['id'];
    $ownerArgs=$owner===null?[]:[$owner];
    $dispatch=sql("SELECT COUNT(*) AS n,MIN(l.created) AS oldest FROM leads l
        JOIN entities e ON e.id=l.route WHERE l.state IN ('queued','click_ready','binom_pending','partner_pending')"
        .($owner===null?'':' AND e.owner=?'),$ownerArgs)->fetch();
    $age=static fn($at): ?int => $at===null?null:max(0,$now-(int)$at);
    $counts=[
        'dispatch'=>['count'=>(int)$dispatch['n'],'age'=>$age($dispatch['oldest']===null?null:strtotime($dispatch['oldest']))],
        'intake'=>['count'=>0,'age'=>null],
        'recovery'=>['count'=>0,'age'=>null],
    ];
    $limits=0;
    $cooldown=0;
    $config=tiktokConfig();
    $app=$config['app_id']??'';
    if($app!==''){
        tiktokIntakeSchema();
        tiktokRecoverySchema();
        $sourceScope=" FROM tiktok_sources s
            JOIN entities e ON e.id=s.route AND e.owner=s.owner
            JOIN users u ON u.id=s.owner AND u.active=1
            WHERE s.app=? AND s.state='active' AND s.subscription<>'' AND s.route NOT IN (SELECT id FROM deleted_routes)"
            .($owner===null?'':' AND s.owner=?');
        $sourceArgs=[$app,...$ownerArgs];
        $intake=sql("WITH sources AS (SELECT s.id".$sourceScope.")
            SELECT COUNT(*) AS n,MIN(i.received) AS oldest FROM tiktok_inbox i
            JOIN sources s ON s.id=i.source WHERE i.state='pending'",$sourceArgs)->fetch();
        $counts['intake']=['count'=>(int)$intake['n'],'age'=>$age($intake['oldest'])];
        $since=(int)setting('tiktok_recovery_since');
        if($since>0){
            $recovery=sql("WITH sources AS (SELECT s.id".$sourceScope."),
                scheduled AS (SELECT COALESCE(r.next_at,?+(s.id % 120)) AS due FROM sources s
                    LEFT JOIN tiktok_recovery r ON r.source=s.id AND r.revision=?)
                SELECT COUNT(*) AS active,COUNT(CASE WHEN due<=CAST(? AS INTEGER) THEN 1 END) AS n,
                    MIN(CASE WHEN due<=CAST(? AS INTEGER) THEN due END) AS oldest FROM scheduled",
                [...$sourceArgs,$since,$config['revision']??'',$now,$now])->fetch();
            $counts['recovery']=['count'=>(int)$recovery['n'],'age'=>$age($recovery['oldest'])];
            if($recovery['active']>0){
                $next=(int)sql('SELECT next_ms FROM tiktok_recovery_budget WHERE app=?',[$app])->fetchColumn();
                // The normal shared 500 ms interval isn't a cooldown.
                if($next>($now+2)*1000)$cooldown=(int)ceil($next/1000)-$now;
            }
        }
        $limits=(int)sql('SELECT COUNT(*) FROM queue_tiktok_limits WHERE app=? AND seen>=?'
            .($owner===null?'':' AND owner=?'),[$app,$now-QUEUE_MONITOR_LIMIT_WINDOW,...$ownerArgs])->fetchColumn();
    }
    $messages=[];
    foreach(['intake'=>'Приём TikTok','recovery'=>'Сверка TikTok','dispatch'=>'Отправка в партнёрки'] as $key=>$label){
        if($counts[$key]['age']>=QUEUE_MONITOR_DELAY)$messages[]=$label.' задерживается';
    }
    if($limits>0)$messages[]='TikTok ограничивал запросы за последние 30 минут';
    if($cooldown>0)$messages[]='Сверка TikTok ждёт окончания паузы';
    $worker=$owner===null?($now-(int)setting('worker_heartbeat')<120):null;
    if($worker===false)$messages[]='Обработчик не подавал сигнал 2 минуты';
    return ['queues'=>$counts,'limits'=>$limits,'cooldown'=>$cooldown,'worker'=>$worker,'messages'=>$messages,
        'checked'=>displayDate(gmdate('c',$now))];
}

function queueMonitorSnapshot(array $user): ?array {
    try{return queueMonitorStatus($user);}
    catch(Throwable $e){error_log('Lead Bridge: не удалось прочитать мониторинг очереди');return null;}
}

function queueMonitorPanel(bool $overview,?array $initial): void {
    $age=static fn(?int $seconds): string => $seconds===null?'—':($seconds<60?'< 1 мин':intdiv($seconds,60).' мин');
    $message=$initial===null?'Не удалось обновить мониторинг очереди.':implode('. ',$initial['messages']);
    ?>
    <div id="queue-warning" class="error"<?=(!$overview&&$message!=='')?'':' hidden'?>>
        <span id="queue-warning-text" role="status"><?=h($message)?></span>
        <a href="?page=overview#queue-monitor">Открыть мониторинг очереди</a>
    </div>
    <?php if($overview):?>
    <section class="card scroll" id="queue-monitor" aria-labelledby="queue-monitor-title">
        <div class="ov-summary-actions"><h2 id="queue-monitor-title">Мониторинг очереди</h2>
            <a href="?page=tiktok">Подключения TikTok →</a>
        </div>
        <p id="queue-health" role="status"<?=($message!==''?' class="error"':'')?>><?=h($message?:'Очереди без задержек. Ответов о лимитах за последние 30 минут нет.')?></p>
        <table>
            <thead><tr><th scope="col">Этап</th><th scope="col">В очереди</th><th scope="col">Ожидание самого старого</th></tr></thead>
            <tbody>
            <?php foreach(['intake'=>'Приём TikTok','recovery'=>'Сверка TikTok (срок наступил)','dispatch'=>'Отправка в партнёрки'] as $key=>$label):?>
                <tr data-queue="<?=h($key)?>"><th scope="row"><?=h($label)?></th>
                    <td><?=h((string)($initial['queues'][$key]['count']??'—'))?></td>
                    <td><?=h($age($initial['queues'][$key]['age']??null))?></td></tr>
            <?php endforeach;?>
            </tbody>
        </table>
        <div class="ov-queue-footer">
            <span>Лимиты TikTok за 30 мин · <strong id="queue-limits"><?=h((string)($initial['limits']??'—'))?></strong></span>
            <span>Пауза сверки · <strong id="queue-cooldown"><?=h($age(($initial['cooldown']??0)?:null))?></strong></span>
            <span class="muted" id="queue-checked"><?=h(($initial['checked']??'')!==''?'Обновлено '.$initial['checked']:'Ожидаем данные')?></span>
        </div>
    </section>
    <?php endif;?>
    <script nonce="<?=h($GLOBALS['bridge_nonce'])?>">
    (() => {
        const warning = document.getElementById('queue-warning');
        const warningText = document.getElementById('queue-warning-text');
        const health = document.getElementById('queue-health');
        const setText = (node, value) => {
            if (node.textContent !== value) node.textContent = value;
        };
        const age = seconds => seconds === null ? '—' : seconds < 60 ? '< 1 мин' : Math.floor(seconds / 60) + ' мин';
        const showStatus = message => {
            if (health) {
                health.classList.toggle('error', Boolean(message));
                setText(health, message || 'Очереди без задержек. Ответов о лимитах за последние 30 минут нет.');
            } else {
                warning.hidden = !message;
                setText(warningText, message);
            }
        };
        let checking = false;
        async function check() {
            if (checking || document.hidden) return;
            checking = true;
            try {
                const response = await fetch('?monitor=queue', {cache: 'no-store', signal: AbortSignal.timeout(10000)});
                if (!response.ok) throw new Error();
                const data = await response.json();
                showStatus(data.messages.join('. '));
                if (!health) return;
                for (const row of document.querySelectorAll('[data-queue]')) {
                    const queue = data.queues[row.dataset.queue];
                    setText(row.cells[1], String(queue.count));
                    setText(row.cells[2], age(queue.age));
                }
                setText(document.getElementById('queue-limits'), String(data.limits));
                setText(document.getElementById('queue-cooldown'), age(data.cooldown || null));
                setText(document.getElementById('queue-checked'), 'Обновлено ' + data.checked);
            } catch {
                showStatus('Не удалось обновить мониторинг очереди.');
            } finally {
                checking = false;
            }
        }
        setInterval(check, 30000);
        document.addEventListener('visibilitychange', check);
    })();
    </script>
    <?php
}
