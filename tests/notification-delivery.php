<?php
// No bot config, live database, Telegram or panel connections.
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
function clearSelectCache(...$args) {}
require_once __DIR__ . '/../db/notification_delivery.php';
$job = file_get_contents(__DIR__ . '/../cronbot/on_hold.php');
$start = strpos($job, 'final class OnHoldMonitor');
$end = strpos($job, '$setting = config_all(');
eval(substr($job, $start, $end - $start));

function setup(): void
{
    global $pdo, $scan, $delivery, $owner, $invoice, $transport, $attempts, $reply, $success;
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE invoice (id_invoice TEXT, id_user TEXT, username TEXT, Service_location TEXT, Status TEXT,
        time_cron TEXT, notifctions TEXT, uuid TEXT, bottype TEXT, time_sell TEXT, name_product TEXT)');
    $pdo->exec("CREATE TABLE marzban_panel (id INTEGER, name_panel TEXT, type TEXT, status TEXT)");
    $pdo->exec("INSERT INTO marzban_panel VALUES (1,'private','marzban','active'),(2,'inactive','marzban','disabled')");
    $pdo->exec("CREATE TABLE service_other (id_user TEXT, username TEXT, type TEXT)");
    $pdo->exec("CREATE TABLE user (id TEXT, status_cron INT, bottype TEXT)");
    $pdo->exec("INSERT INTO user VALUES ('7',1,NULL)");
    $pdo->prepare("INSERT INTO invoice VALUES ('one','7','private-user','private','active',?,'{}',NULL,NULL,?,'plan')")
        ->execute([time(),time()-2*86400]);
    $scan = new NotificationScan($pdo);
    $owner = $pdo->query('SELECT * FROM user')->fetch(PDO::FETCH_ASSOC);
    $invoice = currentInvoice();
    $success = $reply = ['ok'=>true,'result'=>['message_id'=>42]];
    $attempts = [];
    $transport = static function ($method, $data, $token, $fallback) {
        global $attempts, $reply;
        $attempts[] = [$method, $data['chat_id'], $token, $fallback];
        if ($reply === 'timeout') throw new RuntimeException('private');
        return $reply;
    };
    $delivery = new NotificationDelivery($scan, $transport);
}
function currentInvoice(): array
{
    return $GLOBALS['pdo']->query('SELECT * FROM invoice')->fetch(PDO::FETCH_ASSOC) + ['monitor_panel'=>1];
}
function flags(): array { return NotificationScan::flags(currentInvoice()); }
function makeDue(string $kind): void
{
    global $invoice,$scan;
    $invoice = currentInvoice();
    $flags = flags();
    $flags['delivery'][$kind]['after'] = time() - 1;
    check($scan->save($invoice, $flags), 'Advance simulated time without losing unrelated flags');
}

setup();
$stale = $invoice;
check($delivery->deliver('time', $invoice, $owner, 'test') === 'sent', 'Confirm delivery');
check($delivery->deliver('time', $stale, $owner, 'test') === 'skip', 'Overlapping workers');
check($delivery->deliver('time', $invoice, $owner, 'test') === 'skip', 'Already sent');
check($attempts === [['sendmessage','7',null,false]] && flags()['time'] && !flags()['volume'], 'One operation, no fallback');
$reply = ['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>800]];
check($delivery->deliver('volume', $invoice, $owner, 'test') === 'retry', 'Rate limit schedules retry');
check(!flags()['volume'] && flags()['time'] && flags()['delivery']['volume']['after'] >= time()+799, 'Preserve the other flag');
check(!$scan->due('test', time()+600) && $scan->due('test', time()+801), 'Schedule retry without stamping a new successful scan');
$delivery = new NotificationDelivery($scan, $transport);
check($delivery->deliver('volume', $invoice, $owner, 'test') === 'skip' && count($attempts) === 2, 'Retry delay survives restart');
makeDue('volume');
$reply = $success;
check($delivery->deliver('volume', $invoice, $owner, 'test') === 'sent' && flags()['volume'] && flags()['time'], 'Recovered retry');
foreach (['timeout', null, ['ok'=>true], ['ok'=>false,'error_code'=>503], ['ok'=>false,'description'=>'private']] as $fault) {
    setup();
    $reply = $fault;
    check($delivery->deliver('volume',$invoice,$owner,'test') === 'held' && !flags()['volume'], 'Unknown delivery held');
    $reply = $success;
    $invoice = currentInvoice();
    check($delivery->deliver('volume',$invoice,$owner,'test') === 'skip' && count($attempts) === 1, 'No replay after uncertainty');
    check(!str_contains($invoice['notifctions'], 'private'), 'No leaked response or credentials');
}
foreach ([400,403] as $code) {
    setup();
    $reply = ['ok'=>false,'error_code'=>$code];
    check($delivery->deliver('time',$invoice,$owner,'test') === 'failed' && !flags()['time'], 'Rejected delivery never confirms');
    check($delivery->deliver('time',$invoice,$owner,'test') === 'skip', 'Permanent errors do not loop');
}
setup();
$reply = ['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>60],'deferred'=>true];
for ($n=0; $n<4; ++$n) {
    $delivery = new NotificationDelivery($scan, $transport);
    check($delivery->deliver('time',$invoice,$owner,'test') === 'retry'
        && flags()['delivery']['time']['attempts'] === 0, 'Deferred requests do not consume the retry allowance');
    makeDue('time');
}
setup();
$reply = ['ok'=>false,'error_code'=>429];
foreach (['retry','retry','failed'] as $expected) {
    $delivery = new NotificationDelivery($scan, $transport);
    check($delivery->deliver('volume',$invoice,$owner,'test') === $expected, 'Bounded retry attempts');
    if ($expected === 'retry') makeDue('volume');
}
check(count($attempts) === 3 && !flags()['volume'], 'Retry cap');
setup();
foreach ([['id'=>'8'],['status_cron'=>0],['bottype'=>'private']] as $change) {
    check($delivery->deliver('time',$invoice,$change+$owner,'test') === 'skip' && !$attempts, 'Owner, bot, opt-out');
}
$pdo->exec("UPDATE marzban_panel SET status='disabled'");
check($delivery->deliver('time',$invoice,$owner,'test') === 'skip' && !$attempts, 'Disabled panel');

$path = tempnam(sys_get_temp_dir(), 'notify-health-');
try {
    $settings = ['on_hold_day'=>1,'cron_status'=>'{"on_hold":true}'];
    $fetch = static function ($name, $status) {
        if ($name !== 'private' || $status !== 'on_hold') throw new RuntimeException('Unexpected panel');
        return ['users'=>[['username'=>'private-user','status'=>'on_hold']]];
    };
    foreach (["UPDATE invoice SET Service_location='inactive'", "UPDATE user SET status_cron=0",
        "UPDATE invoice SET id_user='8'", "UPDATE invoice SET Status='removed'", "INSERT INTO invoice SELECT * FROM invoice",
        "INSERT INTO service_other VALUES ('7','private-user','change_location')"] as $change) {
        setup();
        $pdo->exec($change);
        check((new OnHoldMonitor($pdo,$transport))->run($settings,'%s %s %s',$path,$fetch) === 0 && !$attempts,'No wrong reminder');
    }
    setup();
    $monitor = new OnHoldMonitor($pdo,$transport);
    $monitor->run(['cron_status'=>'{"on_hold":false}']+$settings,'%s %s %s',$path,$fetch);
    $health = json_decode(file_get_contents($path),true);
    check(!$health['enabled'] && count($health['panels'])===1 && $health['panels'][0]['scanned']===1 && !$attempts, 'Read-only dashboard while disabled');
    $reply = ['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>900]];
    $monitor->run($settings,'%s %s %s',$path,$fetch);
    check(currentInvoice()['Status']==='active' && flags()['delivery']['on_hold']['state']==='retry', 'Rate-limited hold reminder stays pending');
    makeDue('on_hold');
    $reply = $success;
    (new OnHoldMonitor($pdo,$transport))->run($settings,'%s %s %s',$path,$fetch);
    $health = file_get_contents($path);
    check(currentInvoice()['Status']==='send_on_hold' && json_decode($health,true)['panels'][0]['sent']===1, 'Hold reminder success');
    check(!str_contains($health, 'private') && !str_contains($health, 'username'), 'No panel/customer identifiers');
    $monitor->run($settings,'%s %s %s',$path,$fetch);
    check(count($attempts)===2, 'No duplicate hold reminder');
    setup();
    $reply = 'timeout';
    $monitor = new OnHoldMonitor($pdo,$transport);
    $monitor->run($settings,'%s %s %s',$path,$fetch);
    $monitor->run($settings,'%s %s %s',$path,$fetch);
    check(currentInvoice()['Status']==='active' && count($attempts)===1 && flags()['delivery']['on_hold']['state']==='held','No blind retry after timeout');
} finally {
    unlink($path);
}
echo "notification-delivery: PASS ($count checks)\n";
