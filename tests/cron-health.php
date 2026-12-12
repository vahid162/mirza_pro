<?php
declare(strict_types=1);

require_once __DIR__ . '/../cronbot/config_status.php';
require_once __DIR__ . '/../cronbot/jobs.php';
error_reporting(E_ALL);
set_error_handler(static function ($level, $message, $file, $line): bool {
    if (error_reporting() & $level) throw new ErrorException($message, 0, $level, $file, $line);
    return false;
});

function checkCron(bool $condition, string $test): void
{
    if (!$condition) throw new RuntimeException($test);
    echo "PASS: $test\n";
}
function clearSelectCache(...$args): void {}

final class ManagePanel
{
    public array $reads = [];
    public array $writes = [];
    public mixed $ack = ['status'=>'successful'];
    public function DataUser(string $panel, string $username)
    {
        $item = array_shift($this->reads);
        return is_callable($item) ? $item() : $item;
    }
    public function changeStatus(array $vars)
    {
        $this->writes[] = [$vars['username'], $vars['name_panel'], $vars['DataUserOut']['status']];
        return $this->ack;
    }
}
final class PanelRegistry
{
    public static function driver($type, $manager)
    {
        return $type === 'supported' ? $manager : null;
    }
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE user(id TEXT PRIMARY KEY, checkstatus TEXT)');
$pdo->exec('CREATE TABLE invoice(id_invoice TEXT PRIMARY KEY,id_user TEXT,username TEXT,Service_location TEXT,Status TEXT)');
$pdo->exec('CREATE TABLE marzban_panel(id INTEGER PRIMARY KEY,name_panel TEXT,type TEXT,status TEXT)');
$pdo->exec("INSERT INTO user VALUES ('1','1')");
$pdo->exec("INSERT INTO invoice VALUES ('a','1','test','panel','disablebyadmin')");
function runPending(string $action, array $reads, mixed $ack = ['status'=>'successful'], bool $failure = true): ManagePanel
{
    global $pdo;
    $manager = new ManagePanel();
    $manager->reads = $reads;
    $manager->ack = $ack;
    $failed = false;
    try {
        mirzaCronSyncAccounts($pdo, $manager, $action);
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'panel sync: 1 unconfirmed') throw $e;
        $failed = true;
    }
    if ($failed !== $failure) throw new RuntimeException('Unexpected sync result');
    return $manager;
}
function hasState(string $flag, string $state): bool
{
    global $pdo;
    return $pdo->query("SELECT checkstatus FROM user WHERE id='1'")->fetchColumn() === $flag
        && $pdo->query("SELECT Status FROM invoice WHERE id_invoice='a'")->fetchColumn() === $state;
}
$active = ['username'=>'test', 'status'=>'active'];
$disabled = ['username'=>'test', 'status'=>'disabled'];
$attempt = runPending('1', [$disabled]);
checkCron(count($attempt->reads) === 1 && !$attempt->writes && hasState('1','disablebyadmin'), 'missing panel leaves request and invoice untouched');
$pdo->exec("INSERT INTO marzban_panel VALUES (1,'panel','supported','active'),(2,'panel','supported','active')");
$attempt = runPending('1', [$disabled]);
checkCron(count($attempt->reads) === 1 && !$attempt->writes, 'non-unique panels cannot be selected');
$pdo->exec('DELETE FROM marzban_panel WHERE id=2');
foreach (['1'=>'disablebyadmin','2'=>'active'] as $action => $state) {
    $action = (string) $action;
    $pdo->exec("UPDATE user SET checkstatus='$action'");
    $pdo->exec("UPDATE invoice SET Status='$state'");
    foreach ([false, null, [], ['status'=>'active'], ['status'=>'disabled', 'username'=>'other'], ['status'=>'Unsuccessful'],
        ['username'=>'test','status'=>'expired'], $active+['error'=>'unavailable'], $disabled+['outcome_unknown'=>true],
        static fn() => throw new RuntimeException('sensitive provider message')] as $invalid) {
        $attempt = runPending($action, [$invalid]);
        if ($attempt->writes || !hasState($action,$state)) throw new RuntimeException('Unverified status changed state');
    }
    checkCron(true, "missing, uncertain and mismatched responses retain pending action $action");
    $initial = $action === '1' ? $disabled : $active;
    $expected = $action === '1' ? $active : $disabled;
    foreach ([null, false, [], ['status'=>'Unsuccessful'], ['status'=>'successful','outcome_unknown'=>true]] as $ack) {
        $attempt = runPending($action, [$initial,$expected], $ack);
        if (count($attempt->writes) !== 1 || !hasState($action,$state)) throw new RuntimeException('Invalid acknowledgement accepted');
    }
    $attempt = runPending($action, [$initial,$initial]);
    checkCron(count($attempt->writes) === 1 && hasState($action,$state), "a write requires matching read-back for action $action");
    $attempt = runPending($action, [$initial,$expected], failure:false);
    checkCron($attempt->writes === [['test','panel',$initial['status']]] && hasState('0', $action === '1' ? 'active' : 'disablebyadmin'), "confirmed action $action reconciles the invoice and clears the request");
}
$pdo->exec("UPDATE user SET checkstatus='1'");
$attempt = runPending('1', [$active], failure:false);
checkCron(!$attempt->writes && hasState('0','active'), 'already active panel is never toggled');
$pdo->exec("UPDATE user SET checkstatus='2'");
$attempt = runPending('2', [static function () use ($pdo,$active) {
    $pdo->exec("UPDATE user SET checkstatus='1'");
    return $active;
}]);
checkCron(!$attempt->writes && hasState('1','active'), 'changed admin request interrupts stale write');
$pdo->exec("UPDATE user SET checkstatus='2'");
$attempt = runPending('2', [$active, static function () use ($pdo,$disabled) {
    $pdo->exec("UPDATE invoice SET Status='review'");
    return $disabled;
}]);
checkCron(count($attempt->writes) === 1 && hasState('2','review'), 'concurrent invoice update is never overwritten');
$start = 1800000000;
$summary = mirza_cron_result(['time'=>$start-1,'error'=>null], $start, $start+15, 12345678, 'failed');
checkCron($summary['duration_ms'] === 12.346 && $summary['last_success_at'] === $start-1 && $summary['last_failure_at'] === $start+15, 'elapsed time uses monotonic ticks and preserves previous success');
$summary = mirza_cron_result($summary, $start+30, $start+35, 5000000000, null);
checkCron(array_values($summary['daily']) === [['success'=>1,'failure'=>1]] && $summary['last_failure_at'] === $start+15
    && $summary['last_success_at'] === $start+35 && $summary['error'] === null, 'daily results and previous failure survive recovery');
for ($i=1; $i<=20; ++$i) {
    $now = $start + 86400*$i;
    $summary = mirza_cron_result($summary, $now, $now, 1, null);
}
checkCron(count($summary['daily']) === 14 && array_sum(array_column($summary['daily'],'failure')) === 0, 'retention limited to fourteen days');
checkCron(mirza_cron_error(new RuntimeException('contains token 123', 9)) === 'RuntimeException code=9'
    && mirza_cron_error(new RuntimeException('panel sync: 2 unconfirmed')) === 'panel sync: 2 unconfirmed', 'job errors omit raw provider content');

// Run the actual dispatcher only inside an isolated fixture with fake job scripts.
$dir = sys_get_temp_dir() . '/mirza-cron-health-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
mkdir($dir . '/cronbot', 0700);
$health = $dir . '/storage/cron_status.json';
try {
    $run = file_get_contents(__DIR__ . '/../cronbot/run.php');
    file_put_contents($dir . '/cronbot/run.php', str_replace("'/tmp/mirza-cron-slots'", "__DIR__ . '/slots'", $run));
    copy(__DIR__ . '/../cronbot/jobs.php', $dir . '/cronbot/jobs.php');
    file_put_contents($dir . '/cronbot/log_retention.php', '<?php function mirzaRotateLogs($root) {}');
    file_put_contents($dir . '/config.php', '<?php function config_all($key) { return ["scorestatus"=>0]; }');
    file_put_contents($dir . '/function.php', '<?php');
    foreach (mirza_cron_jobs() as $job) {
        if ($job['job'] !== 'disableconfig') file_put_contents($dir . '/cronbot/' . $job['job'] . '.php', '<?php');
    }
    file_put_contents($dir . '/cronbot/activeconfig.php', '<?php throw new RuntimeException("secret message");');
    $dispatch = static function () use ($dir, $health): array {
        $proc = proc_open([PHP_BINARY, '-d', "open_basedir=$dir", '-d', 'disable_functions=shell_exec,exec', $dir . '/cronbot/run.php'],
            [1=>['pipe','w'],2=>['pipe','w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($proc) !== 0 || $out !== '') throw new RuntimeException('Fixture failed: ' . $out);
        return json_decode(file_get_contents($health), true, flags:JSON_THROW_ON_ERROR);
    };
    $report = $dispatch();
    $results = $report['jobs'];
    checkCron(!empty($report['dispatcher']) && $report['pdo_mysql'] && !empty($report['php_cli'])
        && $results['activeconfig']['error'] === 'RuntimeException code=0' && $results['disableconfig']['error'] === 'missing script'
        && !empty($results['croncard']['last_success_at']) && !isset($results['lottery']), 'scheduled jobs record success, exceptions and missing scripts, excluding disabled tasks');
    checkCron(!str_contains(file_get_contents($health), 'secret message') && !file_exists($health.'.tmp'), 'atomic redacted status');
    file_put_contents($dir . '/cronbot/croncard.php', '<?php exit(0);');
    unlink($health);
    $interrupted = $dispatch();
    checkCron($interrupted['jobs']['croncard']['error'] === 'interrupted', 'interrupted job is visible before a normal dispatcher return');
} finally {
    foreach (glob($dir . '/cronbot/slots/*') as $file) unlink($file);
    if (is_dir($dir . '/cronbot/slots')) rmdir($dir . '/cronbot/slots');
    foreach ([$dir . '/cronbot/.run.lock', ...glob($dir . '/cronbot/*'), ...glob($dir . '/*.php'), ...glob($dir . '/storage/*')] as $file) {
        if (is_file($file)) unlink($file);
    }
    if (is_dir($dir . '/storage')) rmdir($dir . '/storage');
    rmdir($dir . '/cronbot');
    rmdir($dir);
}
