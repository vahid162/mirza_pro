<?php
// Synthetic invoices and in-memory panel responses only. No configuration or transport code is loaded.
if (PHP_SAPI !== 'cli') exit(1);
set_error_handler(static function ($level, $message, $file, $line) {
    throw new ErrorException($message, 0, $level, $file, $line);
});
$count = 0;
function check(bool $ok, string $reason): void
{
    global $count;
    ++$count;
    if (!$ok) throw new RuntimeException($reason);
}
require_once __DIR__ . '/../db/notification_delivery.php';
$source = file_get_contents(__DIR__ . '/../cronbot/NoticationsService.php');
$start = strpos($source, 'class ServiceMonitor');
$end = strpos($source, '// Execute the volume monitoring');
eval(substr($source, $start, $end - $start));

function languagechange(...$args): array
{
    return ['common'=>['labels'=>['testServiceName'=>'test']], 'keyboard'=>['renewService'=>'renew'],
        'users'=>['status'=>array_fill_keys(['active','limited','disabled','expired','on_hold','unknown'], 'label'),
            'notify'=>array_fill_keys(explode(' ', 'greeting volumeRemaining volumeActionHint volumeTitle serviceUsername serviceStatus remainingVolume greeting2 timeRemaining timeActionHint thanks timeTitle serviceUsername2 serviceStatus2 remainingDays serviceDeleted serviceDeleted2 deleteInfo volumeDeleteInfo'), 'message')]];
}
function config_get(...$args) { return 1; }
function config_all(...$args) { return $GLOBALS['settings']; }
function clearSelectCache(...$args) {}
function sendmessage(...$args) { $GLOBALS['sent'][] = $args; return ['ok'=>true]; }
function telegram(...$args)
{
    if (($args[1]['chat_id'] ?? null) === '7') $GLOBALS['sent'][] = $args;
    else $GLOBALS['reports'][] = $args;
    return ['ok'=>true, 'result'=>['message_id'=>12]];
}
function formatBytes($value) { return (string) $value; }
function select($table, $fields, $column, $id, ...$args)
{
    global $pdo;
    $stmt = $pdo->prepare("SELECT * FROM $table WHERE $column=?");
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}
class ManagePanel
{
    function DataUser($location, $name)
    {
        global $pdo, $reads, $responses, $mutate;
        $reads[] = $name;
        if ($mutate) $pdo->exec($mutate);
        $reply = $responses[$name] ?? [];
        if ($reply === 'throw') throw new RuntimeException('private panel response');
        if (!is_array($reply)) return $reply;
        return $reply + ['username'=>$name, 'status'=>'active', 'expire'=>0, 'data_limit'=>0, 'used_traffic'=>0,
            'data_limit_reset'=>'no_reset', 'uuid'=>['type'=>'original']];
    }
    function RemoveUser(...$args)
    {
        $GLOBALS['actions'][] = 'remove';
        return $GLOBALS['actionResult'];
    }
    function Modifyuser(...$args)
    {
        $GLOBALS['actions'][] = 'inbound';
        return $GLOBALS['actionResult'];
    }
}
function setupFixture(): NotificationScan
{
    global $pdo, $settings, $reads, $responses, $sent, $reports, $mutate, $actions, $actionResult;
    $reads = $responses = $sent = $reports = $actions = [];
    $mutate = null;
    $actionResult = ['status'=>'successful'];
    $settings = ['cron_status'=>'{"remove":true,"remove_volume":true,"day":true,"volume":true}',
        'daywarn'=>3, 'volumewarn'=>2, 'removedayc'=>0, 'cronvolumere'=>5, 'Channel_Report'=>42];
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE invoice (id_invoice TEXT PRIMARY KEY, id_user TEXT, username TEXT, Service_location TEXT,
        Status TEXT, name_product TEXT, time_cron TEXT, notifctions TEXT, uuid TEXT, bottype TEXT)');
    $pdo->exec('CREATE TABLE user (id TEXT PRIMARY KEY, status_cron INT)');
    $pdo->exec("INSERT INTO user VALUES ('7',1)");
    $pdo->exec('CREATE TABLE marzban_panel (id INTEGER PRIMARY KEY, name_panel TEXT, status TEXT, type TEXT, inboundstatus TEXT, version_panel TEXT, inbound_deactive TEXT)');
    $pdo->exec("INSERT INTO marzban_panel VALUES (1,'one','active','marzban','off','0','tcp*rule'),
        (2,'two','active','marzban','off','0','tcp*rule'),(3,'three','disabled','marzban','off','0','tcp*rule')");
    return new NotificationScan($pdo);
}
function invoice(string $id='first', string $location='one', $last=null, string $status='active', string $product='plan', string $owner='7'): void
{
    global $pdo;
    $pdo->prepare('INSERT INTO invoice VALUES (?,?,?,?,?,?,?,?,NULL,NULL)')->execute([$id,$owner,$id,$location,$status,$product,$last,
        '{"volume":false,"time":false,"extra":"kept"}']);
}
function row(string $id='first'): array { return select('invoice','*','id_invoice',$id); }
function runMonitor(): void { (new ServiceMonitor())->RunNotifactions(); }
$now = 1800000000;
$queue = setupFixture();
invoice('orphan','gone');
invoice('disabled','three');
invoice('not-due','one',$now - 3599);
invoice('test','one',null,'active','test');
invoice('closed','one',null,'removeTime');
invoice('owner','one',null,'active','plan','missing');
check(!$queue->due('test',$now), 'Only eligible, active, owned, non-test invoices');
$queue = setupFixture();
for ($i=0; $i<40; ++$i) invoice(sprintf('a%02d',$i));
invoice('b00','two');
invoice('b01','two');
$batch = $queue->due('test',$now);
check(count($batch) === 30 && array_slice(array_column($batch,'username'),0,5) === ['a00','b00','a01','b01','a02'], 'Deterministic bounded fair selection');
$first = $batch[0];
$stale = $first;
check($queue->begin($first,$now) && !$queue->begin($stale,$now), 'Single claim');
check($queue->due('test',$now)[0]['username'] === 'b00', 'Panel rotation after a slow failed read');
check(row('a00')['time_cron'] === null, 'Attempt preserves last success');
$queue = setupFixture();
invoice('first','one',$now-4000);
$clock = $now;
foreach ([300,600,1200,2400,3600,3600] as $seconds) {
    $next = $queue->due('test',$clock)[0];
    check($queue->begin($next,$clock), 'Retry is claimable when due');
    check(!$queue->due('test',$clock+$seconds-1) && count($queue->due('test',$clock+$seconds)) === 1, 'Bounded backoff');
    check((int) row()['time_cron'] === $now-4000, 'No false success');
    $clock += $seconds;
}
$next = $queue->due('test',$clock)[0];
check($queue->begin($next,$clock) && $queue->success($next,$clock+1), 'Successful recovery');
$flags = NotificationScan::flags(row());
check(!isset($flags['monitor']) && $flags['extra'] === 'kept' && (int) row()['time_cron'] === $clock+1, 'Remove retry data only');
check(!$queue->due('test',$clock+3600) && count($queue->due('test',$clock+3601)) === 1, 'Hourly cadence');
setupFixture();
invoice('a');
invoice('b');
invoice('c','two');
$responses['a'] = ['status'=>'Unsuccessful','msg'=>'timeout'];
runMonitor();
check($reads === ['a','c'] && row('c')['time_cron'] !== null && !isset(NotificationScan::flags(row('b'))['monitor']), 'Transport outage does not consume other panel slots or falsely mark skipped invoices');
runMonitor();
check($reads === ['a','c','b'], 'Later invoices on failed panel continue');
foreach (['throw',false,['status'=>'Unsuccessful'],['username'=>'other'],['used_traffic'=>-1],['expire'=>'bad'],['data_limit'=>INF]] as $reply) {
    setupFixture();
    invoice();
    $responses['first'] = $reply;
    runMonitor();
    check(!$actions && !$sent && row()['Status'] === 'active' && row()['time_cron'] === null, 'Failed or invalid data never deactivates');
}
foreach (["UPDATE invoice SET Service_location='two'", "UPDATE marzban_panel SET status='disabled'", "UPDATE invoice SET notifctions='{}'"] as $change) {
    setupFixture();
    invoice();
    $responses['first'] = ['status'=>'expired','expire'=>time()-86400];
    $mutate = $change;
    runMonitor();
    check(!$actions && !$sent && row()['Status'] === 'active' && row()['time_cron'] === null, 'Concurrent update wins');
}
setupFixture();
invoice();
$responses['first'] = ['expire'=>time()+86000,'data_limit'=>1024,'used_traffic'=>512];
runMonitor();
$flags = NotificationScan::flags(row());
check($flags['volume'] && $flags['time'] && $flags['extra'] === 'kept' && count($sent)===2, 'Both warning flags and unrelated metadata survive');
foreach (['failed','unknown','success'] as $mode) {
    setupFixture();
    invoice();
    $responses['first'] = ['status'=>'expired','expire'=>time()-86400];
    if ($mode !== 'success') $actionResult = ['status'=>'Unsuccessful','outcome_unknown'=>$mode==='unknown'];
    runMonitor();
    check($actions === ['remove'] && row()['Status'] === ($mode === 'success' ? 'removeTime':'active') && count($sent) === (int) ($mode === 'success'), 'Only confirmed removal changes status or sends success');
    if ($mode === 'unknown') {
        $pdo->exec("UPDATE invoice SET time_cron=NULL");
        runMonitor();
        check(count($actions) === 1 && isset(NotificationScan::flags(row())['panel_action_review']), 'No replay after ambiguous write');
    }
}
setupFixture();
invoice();
$responses['first'] = ['status'=>'limited','expire'=>time()+3600,'data_limit'=>500,'used_traffic'=>500,'online_at'=>date('c',time()-7*86400)];
runMonitor();
check(row()['Status'] === 'removevolume' && $actions === ['remove'], 'Configured volume removal only');
setupFixture();
invoice();
$pdo->exec("UPDATE marzban_panel SET inboundstatus='oninbounddisable'");
$responses['first'] = ['status'=>'limited','expire'=>time()+3600,'data_limit'=>500,'used_traffic'=>500];
$actionResult = ['status'=>true];
runMonitor();
check($actions === ['inbound'] && json_decode(row()['uuid'],true)['type'] === 'original', 'Inbound write confirmed');
echo "notifications: PASS ($count checks)\n";
