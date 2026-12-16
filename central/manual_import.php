<?php
const MANUAL_IMPORT_BYTES=950*1024;

function manualImportSchema(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS manual_import_leads (lead TEXT PRIMARY KEY REFERENCES leads(id))');
}

function manualImportRead(string $file): array {
    $embedded='__MANUAL_XLSX_BASE64__';
    $parser=str_starts_with($embedded,'__')?file_get_contents(__DIR__.'/manual_xlsx.py'):base64_decode($embedded,true);
    if(!$parser)throw new RuntimeException('Workbook parser unavailable');
    $process=proc_open(['/usr/bin/python3','-I','-c',$parser,$file],
        [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes,null,['LANG'=>'C.UTF-8']);
    if(!is_resource($process))throw new RuntimeException('Workbook parser unavailable');
    $json=stream_get_contents($pipes[1],16*1024*1024);
    fclose($pipes[1]);
    $exit=proc_close($process);
    $parsed=$json!==false?json_decode($json,true):null;
    if($exit===0&&is_array($parsed['rows']??null))return $parsed['rows'];
    throw new InvalidArgumentException(match($parsed['error']??''){
        'sheet'=>'В файле должен быть лист lead_generation или один лист с выгрузкой TikTok.',
        'columns'=>'В первой строке нужны колонки TikTok: lead_id, form_id, Source и Phone number.',
        'rows'=>'В одном файле можно загрузить до 2000 строк. Разбейте выгрузку на части.',
        'file_size'=>'Данные в файле слишком большие. Разбейте выгрузку на части.',
        default=>'Не удалось прочитать файл. Загрузите выгрузку TikTok в формате XLSX.'
    });
}

function manualImportSelection(array $rows,string $form,string $routeId,string $owner): string {
    if($form!==''&&!tiktokId($form))throw new InvalidArgumentException('Form ID должен состоять из цифр.');
    $forms=[];
    foreach($rows as $row){
        $p=$row['data'];
        if(strcasecmp(trim($p['source']??''),'test')===0||!tiktokId($p['form_id']??null))continue;
        $forms[$p['form_id']]=1+($forms[$p['form_id']]??0);
    }
    if($form===''){
        if(count($forms)===1)return (string)array_key_first($forms);
        if($forms){
            tiktokIntakeSchema();
            $known=sql('SELECT DISTINCT form FROM tiktok_sources WHERE owner=? AND route=?',[$owner,$routeId])->fetchAll(PDO::FETCH_COLUMN);
            $matches=array_intersect($known,array_keys($forms));
            if(count($matches)===1)return reset($matches);
            $choices=[];
            foreach(array_slice($forms,0,10,true) as $id=>$count)$choices[]=$id.' ('.$count.')';
            throw new InvalidArgumentException('В файле несколько форм. Укажите Form ID нужной формы: '.implode(', ',$choices).'.');
        }
    }
    if(!isset($forms[$form]))throw new InvalidArgumentException('В файле нет рабочих строк с нужным Form ID.');
    return $form;
}

function manualImportPayload(array $p): array {
    foreach($p as $value){
        if(!is_string($value))throw new InvalidArgumentException('Проверьте формулы и формат ячеек. Длинные ID должны быть текстом.');
    }
    $phone=preg_replace('/[\s\x{00a0}().-]+/u','',trim($p['phone']??''));
    $p['phone']=str_starts_with($phone,'00')?'+'.substr($phone,2):$phone;
    return normalize($p);
}

function manualImportEnqueue(string $routeId,string $owner,array $rows,string $form): array {
    manualImportSchema();
    $report=['queued'=>0,'duplicates'=>0,'tests'=>0,'other_forms'=>0,'invalid'=>0,'errors'=>[]];
    db()->exec('BEGIN IMMEDIATE');
    try{
        bridgeBackground($owner);
        if(ownerOf($routeId)!==$owner||routeDeleted($routeId))throw new InvalidArgumentException('Связка недоступна.');
        $route=entity($routeId,'route');
        if(empty($route['active']))throw new InvalidArgumentException('Сначала включите связку.');
        foreach($rows as $row){
            $p=$row['data'];
            if(strcasecmp(trim($p['source']??''),'test')===0){$report['tests']++;continue;}
            if(tiktokId($p['form_id']??null)&&$p['form_id']!==$form){$report['other_forms']++;continue;}
            try{
                if(!tiktokId($p['form_id']??null))throw new InvalidArgumentException('Проверьте Form ID в строке. Длинные ID должны быть текстом.');
                if(tiktokId($p['lead_id']??null)&&tiktokIntakeExistingLead($owner,$p['lead_id'])){$report['duplicates']++;continue;}
                $receipt=enqueueUnlocked($routeId,$route,manualImportPayload($p));
                if($receipt['stage']!=='queued')throw new RuntimeException('Unexpected import receipt state');
                sql('INSERT INTO manual_import_leads(lead) VALUES(?)',[$receipt['receipt']]);
                $report['queued']++;
            }catch(InvalidArgumentException $e){
                $report['invalid']++;
                if(count($report['errors'])<10)$report['errors'][]='Строка '.$row['row'].' · '.$e->getMessage();
            }
        }
        audit('manual_import_xlsx',$routeId);
        db()->exec('COMMIT');
    }catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
    return $report;
}

function manualImportMutation(): never {
    $routeId=required($_POST,'id',80);
    uiEntity($routeId,'route');
    $owner=ownerOf($routeId);
    $form=clean($_POST['manual_form_id']??'',40);
    $file=$_FILES['manual_xlsx']??null;
    $result=['route'=>$routeId,'owner'=>$owner,'form'=>$form];
    $stage='upload';
    try{
        if(($file['error']??null)!==UPLOAD_ERR_OK||($file['size']??0)>MANUAL_IMPORT_BYTES
            ||!is_uploaded_file($file['tmp_name']??'')||!preg_match('/\.xlsx$/iD',$file['name']??'')){
            throw new InvalidArgumentException('Выберите файл XLSX размером до 950 КБ.');
        }
        $stage='read';
        $rows=manualImportRead($file['tmp_name']);
        $stage='select_form';
        $result['form']=manualImportSelection($rows,$form,$routeId,$owner);
        $stage='enqueue';
        opsRecheck();
        $result['report']=manualImportEnqueue($routeId,$owner,$rows,$result['form']);
    }catch(InvalidArgumentException $e){
        audit('manual_import_xlsx_rejected_'.$stage,$routeId);
        $result['error']=$e->getMessage();
    }catch(Throwable $e){
        error_log('Bridge manual import: '.$stage.' route='.$routeId.' '.get_class($e));
        throw $e;
    }
    $_SESSION['manual_import_result']=$result;
    redirect('?page=route&edit='.rawurlencode($routeId).'#manual-import');
}

function manualImportCard(string $routeId,array $route): void {
    $result=$_SESSION['manual_import_result']??[];
    $posted=($_POST['op']??'')==='manual_import_xlsx';
    $show=($result['route']??null)===$routeId&&($result['owner']??null)===ownerOf($routeId);
    echo '<details class="card" id="manual-import"'.($show||$posted?' open':'').'><summary>Ручное закидывание</summary>';
    if($show){
        unset($_SESSION['manual_import_result']);
        if(isset($result['error']))echo '<p class="error" role="alert">'.h($result['error']).'</p>';
    }
    if($show&&isset($result['report'])){
        $r=$result['report'];
        echo '<p role="status">Form ID: '.h($result['form']).' · В очереди: '.h($r['queued']).' · Уже в журнале: '.h($r['duplicates']).' · Другие формы: '.h($r['other_forms'])
            .' · Тестовые: '.h($r['tests']).' · С ошибками: '.h($r['invalid']).'</p>';
        if($r['errors']){
            echo '<ul>';
            foreach($r['errors'] as $error)echo '<li>'.h($error).'</li>';
            echo '</ul>';
        }
        echo '<p><a href="?page=leads">Открыть журнал лидов</a></p>';
    }
    echo '<p>Загрузите выгрузку TikTok (.xlsx, до 950 КБ и 2000 строк). Новые лиды попадут в очередь этой связки.</p>';
    if(empty($route['active'])){echo '<p>Сначала включите связку.</p></details>';return;}
    echo '<form method="post" enctype="multipart/form-data" action="?page=route&amp;edit='.h(rawurlencode($routeId)).'#manual-import">'.csrf()
        .'<input type="hidden" name="op" value="manual_import_xlsx"><input type="hidden" name="id" value="'.h($routeId).'">';
    $formId=$posted?($_POST['manual_form_id']??null):($show&&isset($result['error'])?$result['form']:null);
    input('manual_form_id','Form ID (если нужно выбрать форму вручную)',tiktokId($formId)?$formId:'','text',false);
    echo '<label>Выгрузка TikTok<input type="file" name="manual_xlsx" accept=".xlsx" required></label>'
        .'<button type="submit">Загрузить и поставить в очередь</button></form></details>';
}
