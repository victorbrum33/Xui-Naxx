<?php
// Offline SQLite catalogue and private temporary files only; no network or real XUI data.
require dirname(__DIR__) . '/xui-naxx/src/stream-link-edit-core.php';
require dirname(__DIR__) . '/xui-naxx/src/dns-edit-core.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) throw new RuntimeException('PDO SQLite is required for these offline checks.');
class NaxxDnsTestPdo extends PDO {
    public $afterCommit = null;
    public function __construct() {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->exec('CREATE TABLE streams (id INTEGER PRIMARY KEY, type INTEGER, uuid TEXT, stream_display_name TEXT, stream_source TEXT, stream_icon TEXT, category_id TEXT, bouquet TEXT, direct_source INTEGER, updated TEXT)');
    }
    public function commit(): bool {
        $ok = parent::commit();
        if ($this->afterCommit !== null) { $callback = $this->afterCommit; $this->afterCommit = null; $callback(); }
        return $ok;
    }
}

$checks = 0;
function dnsCheck($condition, $label) {
    global $checks;
    ++$checks;
    if (!$condition) throw new RuntimeException('FAILED: ' . $label);
}
function dnsError($status, callable $call, $label) {
    try { $call(); } catch (Throwable $error) { dnsCheck($error instanceof RuntimeException && $error->getCode() === $status, $label . ' status=' . $error->getCode()); return; }
    throw new RuntimeException('FAILED expected error: ' . $label);
}
function dnsInsert($db, $id, $type = 1, $name = null, $raw = null) {
    $query = $db->prepare('INSERT INTO streams VALUES (?,?,?,?,?,?,?,?,?,?)');
    $query->execute([$id,$type,'uuid-'.$id,$name === null ? 'Content '.$id : $name,
        $raw === null ? json_encode(['http://old.example/private-user/private-pass/'.$id.'?token=secret','http://old.example/reserve/'.$id]) : $raw,
        'http://old.example/logo.png','[7]','[11]',1,'before']);
}
function dnsRow($db, $id) {
    $query = $db->prepare('SELECT * FROM streams WHERE id = ?'); $query->execute([$id]); return $query->fetch(PDO::FETCH_ASSOC);
}
function dnsReady($db, $operation, $config) {
    $result = naxxDnsStart($db,$operation,$config);
    while ($result['phase'] === 'scan') $result = naxxDnsScan($db,$result['token'],$result['next_cursor'],$config);
    return $result;
}
function dnsApplyAll($db, $result, $config) {
    $cursor = 0;
    while (!$result['done']) { $result = naxxDnsApply($db,$result['token'],$cursor,$config); $cursor=$result['next_cursor']; }
    return $result;
}
function dnsMeta($token, $config) {
    return naxxLinkVerified(file_get_contents($config['dir'].DIRECTORY_SEPARATOR.$token.'.meta'),$token,$config['secret']);
}
function dnsSaveMeta($token, $meta, $config) {
    $handle=fopen($config['dir'].DIRECTORY_SEPARATOR.$token.'.lock','r+b');
    if (!flock($handle,LOCK_EX)) throw new RuntimeException('fixture lock failed');
    try { naxxLinkSaveMeta($handle,$meta,$token,$config); }
    finally { flock($handle,LOCK_UN); fclose($handle); }
}
function dnsRemoveTree($path) {
    if (is_link($path) || is_file($path)) { unlink($path); return; }
    foreach (new DirectoryIterator($path) as $entry) if (!$entry->isDot()) dnsRemoveTree($entry->getPathname());
    rmdir($path);
}

$testRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'naxx-dns-core-'.bin2hex(random_bytes(8));
if (!mkdir($testRoot,0700)) throw new RuntimeException('Cannot create temporary directory.');
$config = ['dir'=>$testRoot.DIRECTORY_SEPARATOR.'jobs','scope'=>hash('sha256','session-a'),'secret'=>hash('sha256','secret-a')];
$operation = ['find'=>'http://old.example','replace'=>'https://new.example'];
try {
    dnsCheck(naxxDnsLimits()['scan_batch']===1000 && naxxDnsLimits()['apply_batch']===250,'bounded batches');
    foreach ([[],['find'=>'','replace'=>'x'],['find'=>'x','replace'=>'x'],['find'=>str_repeat('x',4097),'replace'=>'x'],['find'=>"bad\0",'replace'=>'x']] as $bad) dnsError(422,function()use($bad){naxxDnsOperation($bad);},'invalid operation');
    foreach ([-1,true,'01','1 OR 1',4294967296,'4294967296'] as $bad) dnsError(422,function()use($bad){naxxDnsCursor($bad);},'invalid cursor');
    dnsCheck(naxxDnsCursor('4294967295')===4294967295,'unsigned native id range');
    dnsCheck(naxxDnsChange(" [\n \"http:\\/\\/old.example\\/x\" ]",$operation)['source']==='["https://new.example/x"]','decode escaped slashes before replacing full URL');
    $raw=" [ \"http:\\/\\/else.example\\/x\" ] ";
    dnsCheck(naxxDnsChange($raw,$operation)['status']==='unchanged','unmatched raw JSON untouched');
    $literal=naxxDnsChange('["http://old.example/100%_x","http://old.example/100AAx"]',['find'=>'100%_','replace'=>'200_']);
    dnsCheck($literal['count']===1 && $literal['new_sources'][1]==='http://old.example/100AAx','percent and underscore are literal');
    dnsCheck(naxxDnsChange('["http://old.example/a"]',['find'=>'http://','replace'=>'javascript:'])['status']==='invalid','unsafe resulting schemes excluded');
    foreach (['null','{"0":"http://old.example"}','[12]','broken',null] as $bad) dnsCheck(naxxDnsChange($bad,$operation)['status']==='invalid','malformed source excluded');

    $db=new NaxxDnsTestPdo();
    dnsInsert($db,1,1,''); dnsInsert($db,2,2); dnsInsert($db,3,5); dnsInsert($db,4,6);
    dnsInsert($db,5,1,'bad','broken'); dnsInsert($db,6,1,'no match',$raw);
    $before=[];for($id=1;$id<=6;++$id)$before[$id]=dnsRow($db,$id);
    $start=naxxDnsStart($db,$operation,$config);
    dnsCheck($start['phase']==='scan' && $start['cursor']==='0' && $start['max_id']==='6','start snapshot and string cursor');
    dnsError(409,function()use($db,$start,$config){naxxDnsApply($db,$start['token'],0,$config);},'apply forbidden before scan');
    dnsInsert($db,100,2);
    $ready=naxxDnsScan($db,$start['token'],'0',$config);
    dnsCheck($ready['phase']==='ready' && $ready['scan_done'] && !$ready['done'],'explicit preview before apply');
    dnsCheck($ready['summary']===['scanned'=>6,'matched'=>4,'links_changed'=>8,'unchanged'=>1,'invalid'=>1,'applied'=>0,'applied_links'=>0],'accurate row and source counts across all types');
    dnsCheck(naxxDnsScan($db,$start['token'],0,$config)===$ready,'lost scan response is exactly retryable');
    dnsError(409,function()use($db,$start,$config){naxxDnsScan($db,$start['token'],2,$config);},'stale scan cursor rejected');
    $masked=json_encode($ready['samples']);
    dnsCheck(strpos($masked,'private-user')===false && strpos($masked,'private-pass')===false && strpos($masked,'token=secret')===false,'preview credentials and path masked');
    dnsCheck(strpos(file_get_contents($config['dir'].DIRECTORY_SEPARATOR.$start['token'].'.plan'),'old.example')===false,'plan contains hashes, not URLs');
    $summary=dnsApplyAll($db,$ready,$config);
    dnsCheck($summary['phase']==='completed' && $summary['summary']['applied']===4 && $summary['summary']['applied_links']===8 && $summary['cache_pending'],'apply result confirmed');
    for($id=1;$id<=4;++$id){
        $after=dnsRow($db,$id);$expected=$before[$id];$expected['stream_source']=naxxDnsChange($expected['stream_source'],$operation)['source'];$expected['updated']=$after['updated'];
        dnsCheck($after===$expected,'only source and updated changed for type '.$after['type']);
    }
    dnsCheck(dnsRow($db,5)===$before[5] && dnsRow($db,6)===$before[6],'invalid and unmatched untouched');
    dnsCheck(strpos(dnsRow($db,100)['stream_source'],'old.example')!==false,'new ids beyond snapshot excluded');
    $changes=(int)$db->query('SELECT total_changes()')->fetchColumn();
    dnsCheck(naxxDnsApply($db,$start['token'],0,$config)===$summary,'last apply response exactly retryable');
    dnsCheck(naxxDnsApply($db,$start['token'],4,$config)['done'],'completed job safe to revisit');
    dnsCheck((int)$db->query('SELECT total_changes()')->fetchColumn()===$changes,'completed and retry perform no additional writes');
    $otherScope=$config;$otherScope['scope']=hash('sha256','session-b');
    dnsError(403,function()use($start,$otherScope){naxxDnsStatus($start['token'],$otherScope);},'cross-session job denied');
    $otherSecret=$config;$otherSecret['secret']=hash('sha256','secret-b');
    dnsError(409,function()use($start,$otherSecret){naxxDnsStatus($start['token'],$otherSecret);},'wrong signature denied');
    $meta=dnsMeta($start['token'],$config);$meta['created']=time()-1801;$meta['expires']=$meta['created']+1800;dnsSaveMeta($start['token'],$meta,$config);
    dnsError(410,function()use($start,$config){naxxDnsStatus($start['token'],$config);},'expired job denied');

    $db=new NaxxDnsTestPdo();dnsInsert($db,1);dnsInsert($db,2);
    $ready=dnsReady($db,$operation,$config);
    $original=dnsRow($db,1);$changed=dnsRow($db,2);$changed['stream_source']='["http://external.example/new"]';
    $query=$db->prepare('UPDATE streams SET stream_source=? WHERE id=2');$query->execute([$changed['stream_source']]);
    dnsError(409,function()use($db,$ready,$config){naxxDnsApply($db,$ready['token'],0,$config);},'changed source aborts whole batch');
    dnsCheck(dnsRow($db,1)===$original && dnsRow($db,2)===$changed && ! $db->inTransaction(),'no partial current-batch writes');
    $db->exec("UPDATE streams SET stream_source='".str_replace("'","''",$original['stream_source'])."',uuid='different' WHERE id=2");
    dnsError(409,function()use($db,$ready,$config){naxxDnsApply($db,$ready['token'],0,$config);},'reused identifier UUID mismatch denied');
    dnsCheck(naxxDnsDiscard($ready['token'],$config)['ok'] && naxxDnsDiscard($ready['token'],$config)['ok'],'discard safely idempotent');
    dnsError(410,function()use($ready,$config){naxxDnsStatus($ready['token'],$config);},'discarded job cannot revive');
    dnsCheck(is_file($config['dir'].DIRECTORY_SEPARATOR.$ready['token'].'.lock'),'discard retains stable lock tombstone');

    $db=new NaxxDnsTestPdo();dnsInsert($db,1);$ready=dnsReady($db,$operation,$config);
    $path=$config['dir'].DIRECTORY_SEPARATOR.$ready['token'].'.meta';
    $db->afterCommit=function()use($path){rename($path,$path.'.keep');mkdir($path,0700);};
    $previousHandler=set_error_handler(function(){return true;});
    try { dnsError(503,function()use($db,$ready,$config){naxxDnsApply($db,$ready['token'],0,$config);},'committed batch with failed metadata requires same-cursor retry'); }
    finally { restore_error_handler();rmdir($path);rename($path.'.keep',$path); }
    dnsCheck(strpos(dnsRow($db,1)['stream_source'],'new.example')!==false && dnsMeta($ready['token'],$config)['apply_cursor']===0,'database commit retained while cursor remains retryable');
    $changes=(int)$db->query('SELECT total_changes()')->fetchColumn();
    $done=naxxDnsApply($db,$ready['token'],0,$config);
    dnsCheck($done['done'] && $done['summary']['applied']===1 && (int)$db->query('SELECT total_changes()')->fetchColumn()===$changes,'desired hashes recover commit without repeating replacements');

    $db=new NaxxDnsTestPdo();for($id=1;$id<=251;++$id)dnsInsert($db,$id);
    $ready=dnsReady($db,$operation,$config);$firstApplied=naxxDnsApply($db,$ready['token'],0,$config);
    dnsCheck($firstApplied['phase']==='apply' && $firstApplied['next_cursor']===250,'apply bounded at 250');
    $db->exec("UPDATE streams SET stream_source='[\"http://external.example/later\"]' WHERE id=251");
    dnsError(409,function()use($db,$ready,$config){naxxDnsApply($db,$ready['token'],250,$config);},'later conflicting batch stops safely');
    dnsCheck((int)$db->query("SELECT COUNT(*) FROM streams WHERE stream_source LIKE '%new.example%'")->fetchColumn()===250 && naxxDnsStatus($ready['token'],$config)['summary']['applied']===250,'previous committed batches preserved after later conflict');
    dnsCheck(naxxDnsApply($db,$ready['token'],0,$config)===$firstApplied,'last confirmed batch retry survives later conflict');
    dnsCheck(naxxDnsScan($db,$ready['token'],'0',$config)['phase']==='apply','late scan response cannot revert application phase');

    $db=new NaxxDnsTestPdo();dnsInsert($db,1);dnsInsert($db,2);$ready=dnsReady($db,$operation,$config);
    $original1=dnsRow($db,1);$original2=dnsRow($db,2);
    $db->exec("CREATE TRIGGER fail_second BEFORE UPDATE ON streams WHEN NEW.id=2 BEGIN SELECT RAISE(ABORT,'synthetic update failure'); END");
    try {naxxDnsApply($db,$ready['token'],0,$config);throw new RuntimeException('Expected synthetic database failure');}
    catch (PDOException $expected) {dnsCheck(!$db->inTransaction() && dnsRow($db,1)===$original1 && dnsRow($db,2)===$original2,'database failure rolls back every write in current batch');}
    $db->exec('DROP TRIGGER fail_second');$done=dnsApplyAll($db,$ready,$config);dnsCheck($done['summary']['applied']===2,'SQL failure retry completes same plan');

    $db=new NaxxDnsTestPdo();for($id=1;$id<=1001;++$id)dnsInsert($db,$id);
    $start=naxxDnsStart($db,$operation,$config);$first=naxxDnsScan($db,$start['token'],'0',$config);
    dnsCheck($first['phase']==='scan' && $first['summary']['scanned']===1000 && $first['next_cursor']==='1000','scan bounded at 1000');
    $planPath=$config['dir'].DIRECTORY_SEPARATOR.$start['token'].'.plan';
    file_put_contents($planPath,'orphaned append before failed metadata',FILE_APPEND);
    $ready=naxxDnsScan($db,$start['token'],$first['next_cursor'],$config);
    dnsCheck($ready['phase']==='ready' && $ready['summary']['matched']===1001,'orphaned scan append truncated before continuing');
    dnsCheck(strpos(file_get_contents($planPath),'orphaned append')===false,'orphan bytes not retained in signed plan');
    $done=dnsApplyAll($db,$ready,$config);dnsCheck($done['summary']['applied']===1001,'all scan batches apply after recovery');

    $db=new NaxxDnsTestPdo();dnsInsert($db,1);$ready=dnsReady($db,$operation,$config);
    $planPath=$config['dir'].DIRECTORY_SEPARATOR.$ready['token'].'.plan';$rawPlan=file_get_contents($planPath);
    $tampered=str_replace('old_source_hash','old_source_hasi',$rawPlan);file_put_contents($planPath,$tampered);
    dnsError(409,function()use($db,$ready,$config){naxxDnsApply($db,$ready['token'],0,$config);},'signed plan tampering denied');
    dnsCheck(strpos(dnsRow($db,1)['stream_source'],'old.example')!==false,'tampered plan writes nothing');

    $db=new NaxxDnsTestPdo();dnsInsert($db,1);dnsInsert($db,2);$ready=dnsReady($db,$operation,$config);
    $planPath=$config['dir'].DIRECTORY_SEPARATOR.$ready['token'].'.plan';$lines=file($planPath);
    file_put_contents($planPath,$lines[1].$lines[0]);
    dnsError(409,function()use($db,$ready,$config){naxxDnsApply($db,$ready['token'],0,$config);},'valid signatures cannot be reordered to omit planned rows');

    $empty=new NaxxDnsTestPdo();$done=naxxDnsStart($empty,$operation,$config);
    dnsCheck($done['done'] && $done['summary']['scanned']===0,'empty catalogue completes without apply');
    dnsInsert($empty,1,1,'no match','["http://else.example/a"]');$done=dnsReady($empty,$operation,$config);
    dnsCheck($done['done'] && $done['summary']['matched']===0 && $done['summary']['unchanged']===1,'no-match catalogue completes without writes');

    $db=new NaxxDnsTestPdo();$db->beginTransaction();$insert=$db->prepare('INSERT INTO streams VALUES (?,?,?,?,?,?,?,?,?,?)');
    $large=52001;
    for($id=1;$id<=$large;++$id)$insert->execute([$id,[1,2,5,6][$id%4],'uuid-'.$id,'','["http:\\/\\/old.example\\/live\\/'.$id.'","http://old.example/backup/'.$id.'"]','logo','[1]','[2]',0,'before']);
    $db->commit();
    $ready=dnsReady($db,$operation,$config);
    dnsCheck($ready['summary']['matched']===$large && $ready['summary']['scanned']===$large && $ready['summary']['links_changed']===$large*2,'global catalogue exceeds 50000 without omission');
    dnsCheck(count($ready['samples'])===25 && $ready['samples_truncated'],'preview sample bounded independently of catalogue');
    $done=dnsApplyAll($db,$ready,$config);
    dnsCheck($done['summary']['applied']===$large && $done['summary']['applied_links']===$large*2,'all global rows and backup sources applied');
    dnsCheck((int)$db->query("SELECT COUNT(*) FROM streams WHERE stream_source LIKE '%old.example%'")->fetchColumn()===0,'zero old domains remain in valid global fixture');
    dnsCheck((int)$db->query("SELECT COUNT(*) FROM streams WHERE stream_icon='logo' AND category_id='[1]' AND bouquet='[2]' AND direct_source=0 AND stream_display_name=''")->fetchColumn()===$large,'global replacement preserves logos categories bouquets modes and empty names');

    $old=bin2hex(random_bytes(32));$base=$config['dir'].DIRECTORY_SEPARATOR.$old;
    foreach(['.plan','.meta','.lock'] as $suffix){file_put_contents($base.$suffix,'old');chmod($base.$suffix,0600);touch($base.$suffix,time()-4000);}
    $unknown=$config['dir'].DIRECTORY_SEPARATOR.'keep.unknown';file_put_contents($unknown,'keep');
    naxxLinkGc($config['dir']);
    dnsCheck(!file_exists($base.'.plan') && !file_exists($base.'.meta') && !file_exists($base.'.lock'),'bounded garbage collection removes old recognized job files');
    dnsCheck(file_get_contents($unknown)==='keep','GC preserves unrelated files');
    $busy=bin2hex(random_bytes(32));$base=$config['dir'].DIRECTORY_SEPARATOR.$busy;
    foreach(['.plan','.meta','.lock'] as $suffix){file_put_contents($base.$suffix,'old');chmod($base.$suffix,0600);touch($base.$suffix,time()-4000);}
    $held=fopen($base.'.lock','r+b');flock($held,LOCK_EX);
    try {naxxLinkGc($config['dir']);dnsCheck(is_file($base.'.plan') && is_file($base.'.meta'),'GC preserves busy jobs');}
    finally {flock($held,LOCK_UN);fclose($held);}
    echo 'OK '.$checks.' checks: global DNS replacement; '.$large.' rows; '.($large*2).' source URLs; offline SQLite only'.PHP_EOL;
} finally { dnsRemoveTree($testRoot); }
